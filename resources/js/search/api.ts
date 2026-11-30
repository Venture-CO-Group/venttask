import { requestJson } from '@/http'

/** M2.5: ⌘K across my workspaces (spec 7.6). Every hit was checked by the server. */
export interface WorkspaceLabel {
  id: string
  slug: string
  name: string
}
export interface TaskHit {
  id: string
  title: string
  workspace: WorkspaceLabel
  project: { id: string; name: string; color: string | null } | null
  due_on: string | null
  completed: boolean
}
export interface ProjectHit {
  id: string
  name: string
  color: string | null
  tasks: number
  workspace: WorkspaceLabel
}
export interface PersonHit {
  sub: string
  name: string
  workspace: WorkspaceLabel
}
/** M6.6: a project doc (wiki page) or a post, found like its project. */
export interface DocHit {
  id: string
  kind: 'doc' | 'post'
  title: string
  workspace: WorkspaceLabel
  project: { id: string; name: string }
}
export interface SearchResults {
  tasks: TaskHit[]
  projects: ProjectHit[]
  people: PersonHit[]
  docs?: DocHit[]
}

export const searchApi = {
  search: (q: string, workspace: string | 'all' = 'all') =>
    requestJson<{ data: SearchResults }>('GET', `/api/v1/search?${new URLSearchParams({ q, workspace }).toString()}`),
}
