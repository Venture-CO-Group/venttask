import { idempotencyKey, requestJson } from '@/http'

/** M6.5 T6: templates under /api/v1/w/{slug} — the gallery, saving, applying (with Undo). */
export interface TemplateCard {
  /** A template id, or "starter:{key}" for a Venture starter. */
  id: string
  kind: 'project' | 'task'
  scope: 'workspace' | 'personal' | 'starter'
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
}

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
  scope: 'workspace' | 'personal'
  include?: Partial<Record<IncludeKey, boolean>>
}

interface Undoable {
  undo_token: string
  undo_expires_at: string
}

export function templatesApi(slug: string) {
  const base = `/api/v1/w/${encodeURIComponent(slug)}`

  return {
    list: (kind: 'project' | 'task') => requestJson<{ data: TemplateCard[]; starters: TemplateCard[] }>('GET', `${base}/project-templates?kind=${kind}`),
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
    const inSource = source === 'all' || (source === 'starters' ? c.scope === 'starter' : source === 'mine' ? c.scope === 'personal' : c.scope === 'workspace')
    if (!inSource) return false
    if (q === '') return true
    return [c.name, c.description ?? '', ...c.preview.sections, ...c.preview.tasks].some((text) => text.toLocaleLowerCase().includes(q))
  })
}
