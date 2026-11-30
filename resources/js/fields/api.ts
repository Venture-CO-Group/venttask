import { requestJson } from '@/http'

/** M3.4: workspace labels and a project's custom fields (spec 4, 8.3). */
export interface Label {
  id: string
  name: string
  color: string
  tasks: number
  created_by: { sub: string; name: string }
}
export type FieldType = 'text' | 'number' | 'select' | 'multi_select' | 'date' | 'person' | 'checkbox'
export const FIELD_TYPES: FieldType[] = ['text', 'number', 'select', 'multi_select', 'date', 'person', 'checkbox']
export interface FieldOption {
  id: string
  name: string
  color: string
}
export interface CustomField {
  id: string
  project_id: string
  name: string
  type: FieldType
  show_on_cards: boolean
  options: FieldOption[]
}
export type FieldValue = string | number | boolean | string[] | null
export interface ProjectExtras {
  fields: CustomField[]
  values: Record<string, Record<string, FieldValue>>
  labels: Record<string, string[]>
  editable: boolean
}
export interface TaskExtrasPayload {
  fields: CustomField[]
  values: Record<string, FieldValue>
  labels: string[]
  editable: boolean
}

/** The identity hues a label or an option may take (design tokens --vt-app-*). */
export const HUES = ['task', 'mail', 'studio', 'pay', 'support', 'sso', 'vault', 'sec'] as const
export const hueVar = (color: string | null | undefined) => `var(--vt-app-${color && (HUES as readonly string[]).includes(color) ? color : 'task'})`

const key = () => ({ 'Idempotency-Key': crypto.randomUUID() })
type Undo = { undo_token: string }

export function fieldsApi(slug: string) {
  const base = `/api/v1/w/${slug}`
  return {
    labels: () => requestJson<{ data: Label[] }>('GET', `${base}/labels`),
    createLabel: (name: string, color: string) => requestJson<{ data: { id: string; name: string; color: string } }>('POST', `${base}/labels`, { name, color }, key()),
    updateLabel: (id: string, changes: { name?: string; color?: string }) => requestJson('PATCH', `${base}/labels/${id}`, changes),
    deleteLabel: (id: string) => requestJson<Undo>('DELETE', `${base}/labels/${id}`),
    mergeLabel: (id: string, into: string) => requestJson<{ data: { tasks: number } }>('POST', `${base}/labels/${id}/merge`, { into }),
    projectExtras: (projectId: string) => requestJson<{ data: ProjectExtras }>('GET', `${base}/projects/${projectId}/extras`),
    taskExtras: (taskId: string) => requestJson<{ data: TaskExtrasPayload }>('GET', `${base}/tasks/${taskId}/extras`),
    // Rule 7 (M6.3): the app always sends the task's version (If-Match → 409 with the task as it is
    // now); the answer carries the task's new version — a label or field change bumps it.
    setLabels: (taskId: string, ids: string[], version: number) =>
      requestJson<{ data: { id: string; name: string; color: string }[]; meta: { version: number } }>('PUT', `${base}/tasks/${taskId}/labels`, { label_ids: ids }, { 'If-Match': `"${version}"` }),
    setValue: (taskId: string, fieldId: string, value: FieldValue, version: number) =>
      requestJson<{ data: { value: FieldValue; version: number } }>('PUT', `${base}/tasks/${taskId}/fields/${fieldId}`, { value }, { 'If-Match': `"${version}"` }),
    createField: (projectId: string, body: { name: string; type: FieldType; options?: { name: string; color?: string }[]; show_on_cards?: boolean }) =>
      requestJson<{ data: { id: string } }>('POST', `${base}/projects/${projectId}/fields`, body, key()),
    updateField: (id: string, changes: { name?: string; show_on_cards?: boolean; options?: { id?: string | null; name: string; color?: string }[] }) => requestJson('PATCH', `${base}/fields/${id}`, changes),
    deleteField: (id: string) => requestJson<Undo>('DELETE', `${base}/fields/${id}`),
    copyField: (id: string, projectId: string) => requestJson('POST', `${base}/fields/${id}/copy`, { project_id: projectId }, key()),
  }
}

/** An answer that is not shaped as promised (a proxy's page, a stub) reads as "nothing", never as a crash. */
export const listOf = <T>(value: unknown): T[] => (Array.isArray(value) ? (value as T[]) : [])
const mapOf = <T>(value: unknown): Record<string, T> => (value && typeof value === 'object' && !Array.isArray(value) ? (value as Record<string, T>) : {})
export function projectExtrasOf(data: Partial<ProjectExtras> | null | undefined): ProjectExtras {
  return { fields: listOf(data?.fields), values: mapOf(data?.values), labels: mapOf(data?.labels), editable: data?.editable === true }
}
export function taskExtrasOf(data: Partial<TaskExtrasPayload> | null | undefined): TaskExtrasPayload {
  return { fields: listOf(data?.fields), values: mapOf(data?.values), labels: listOf(data?.labels), editable: data?.editable === true }
}

/** What a value reads as in a chip or a cell (dates and numbers in the person's locale). */
export function displayValue(field: CustomField, value: FieldValue | undefined, locale: string, people: Record<string, string>): string {
  if (value === null || value === undefined || value === '' || (Array.isArray(value) && value.length === 0)) return ''
  switch (field.type) {
    case 'number':
      return new Intl.NumberFormat(locale, { maximumFractionDigits: 6 }).format(Number(value))
    case 'date':
      return new Intl.DateTimeFormat(locale, { month: 'short', day: 'numeric', year: 'numeric', timeZone: 'UTC' }).format(new Date(`${String(value)}T00:00:00Z`))
    case 'checkbox':
      return value ? '✓' : ''
    case 'person':
      return people[String(value)] ?? ''
    case 'select':
      return field.options.find((o) => o.id === value)?.name ?? ''
    case 'multi_select':
      return (value as string[]).map((id) => field.options.find((o) => o.id === id)?.name).filter(Boolean).join(', ')
    default:
      return String(value)
  }
}
