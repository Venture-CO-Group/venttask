import { idempotencyKey, requestJson } from '@/http'

/** M6.5 T6: templates under /api/v1/w/{slug} — the gallery, saving, applying (with Undo). */
export interface TemplateCard {
  /** A template id, or "starter:{key}" for a Venture starter. */
  id: string
  kind: 'project' | 'task'
  scope: 'workspace' | 'personal' | 'project' | 'starter'
  name: string
  description: string | null
  color: string | null
  sections: number
  tasks: number
  subtasks: number
  preview: { sections: string[]; tasks: string[] }
  /** A task template's own title and type (the "New task ▾" menu). */
  title?: string | null
  type?: 'task' | 'milestone' | 'approval' | null
  mine: boolean
  can_manage: boolean
  /** M6.10 (Figma 156:26037): a "This project" template's project; field values it sets; how often it was used. */
  project_id?: string | null
  fields?: number
  used?: number
}

/** M6.10 extra 5: a task template's content, edited as a draft task. */
export interface TemplateContent {
  title: string
  description: Record<string, unknown> | null
  subtasks: { title: string }[]
  due: number | null
}

export type TaskIncludeKey = 'description' | 'subtasks' | 'values' | 'assignee' | 'due'
export type DuplicateIncludeKey = 'tasks' | 'subtasks' | 'fields' | 'assignees' | 'dates' | 'comments'

export interface TemplateSummary {
  sections: number
  tasks: number
  subtasks: number
  last_day: number | null
  private: boolean
  can_share: boolean
}

export type IncludeKey = 'tasks' | 'subtasks' | 'dates' | 'fields' | 'card' | 'descriptions'

export interface SaveTemplateBody {
  name: string
  description?: string | null
  scope: 'workspace' | 'personal' | 'project'
  project_id?: string
  include?: Partial<Record<IncludeKey, boolean>> | Partial<Record<TaskIncludeKey, boolean>>
}

interface Undoable {
  undo_token: string
  undo_expires_at: string
}

export function templatesApi(slug: string) {
  const base = `/api/v1/w/${encodeURIComponent(slug)}`

  return {
    list: (kind: 'project' | 'task', projectId?: string | null) =>
      requestJson<{ data: TemplateCard[]; starters: TemplateCard[] }>('GET', `${base}/project-templates?kind=${kind}${projectId ? `&project=${encodeURIComponent(projectId)}` : ''}`),
    rename: (id: string, name: string) => requestJson<{ data: TemplateCard }>('PATCH', `${base}/project-templates/${id}`, { name }),
    remove: (id: string) => requestJson<Undoable>('DELETE', `${base}/project-templates/${id}`),
    duplicate: (id: string, name: string) => requestJson<{ data: TemplateCard }>('POST', `${base}/project-templates/${id}/duplicate`, { name }, idempotencyKey()),
    content: (id: string) => requestJson<{ data: TemplateContent }>('GET', `${base}/project-templates/${id}/content`),
    saveContent: (id: string, body: TemplateContent) => requestJson<{ data: TemplateCard }>('PUT', `${base}/project-templates/${id}/content`, body),
    duplicateProject: (projectId: string, body: { name: string; start_on?: string | null; include: Record<DuplicateIncludeKey, boolean> }) =>
      requestJson<{ data: { id: string; name: string } } & Undoable>('POST', `${base}/projects/${projectId}/duplicate`, body, idempotencyKey()),
    exportProject: (projectId: string, body: { format: 'csv' | 'json'; completed: boolean; subtasks: boolean; comments: boolean }) =>
      requestJson<{ data: { mode: 'direct' | 'queued'; id: string | null } }>('POST', `${base}/projects/${projectId}/exports`, body, idempotencyKey()),
    exportUrl: (projectId: string, q: { format: 'csv' | 'json'; completed: boolean; subtasks: boolean; comments: boolean }) =>
      `${base}/projects/${projectId}/export?format=${q.format}&completed=${q.completed ? 1 : 0}&subtasks=${q.subtasks ? 1 : 0}&comments=${q.comments ? 1 : 0}`,
    summary: (projectId: string) => requestJson<{ data: TemplateSummary }>('GET', `${base}/projects/${projectId}/template-summary`),
    saveProject: (projectId: string, body: SaveTemplateBody) => requestJson<{ data: TemplateCard }>('POST', `${base}/projects/${projectId}/templates`, body, idempotencyKey()),
    saveTask: (taskId: string, body: SaveTemplateBody) => requestJson<{ data: TemplateCard }>('POST', `${base}/tasks/${taskId}/templates`, body, idempotencyKey()),
    newProject: (body: { template: string; name?: string; start_on?: string | null }) =>
      requestJson<{ data: { id: string; name: string } } & Undoable>('POST', `${base}/projects/from-template`, body, idempotencyKey()),
    applyToProject: (projectId: string, templateId: string, sectionId: string | null) =>
      requestJson<{ data: { task_id: string } } & Undoable>('POST', `${base}/projects/${projectId}/apply-template`, sectionId ? { template_id: templateId, section_id: sectionId } : { template_id: templateId }, idempotencyKey()),
  }
}

/** The gallery's filter: everything, the workspace's, mine, or the Venture starters. */
export type GallerySource = 'all' | 'workspace' | 'mine' | 'starters'

export function filterTemplates(cards: TemplateCard[], source: GallerySource, query: string): TemplateCard[] {
  const q = query.trim().toLocaleLowerCase()
  return cards.filter((c) => {
    const inSource = source === 'all' || (source === 'starters' ? c.scope === 'starter' : source === 'mine' ? c.scope === 'personal' : c.scope === 'workspace' || c.scope === 'project')
    if (!inSource) return false
    if (q === '') return true
    return [c.name, c.description ?? '', ...c.preview.sections, ...c.preview.tasks].some((text) => text.toLocaleLowerCase().includes(q))
  })
}
