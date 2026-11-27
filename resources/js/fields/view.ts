import type { CustomField, FieldValue, ProjectExtras } from './api'

/** M3.4 (spec 7.5): narrowing and ordering a project's tasks by their labels and custom field values. */
const empty = (v: FieldValue | undefined) => v === null || v === undefined || v === '' || (Array.isArray(v) && v.length === 0)

/**
 * Tasks that carry one of the wanted labels (when any is wanted) and, for every field filter, the
 * wanted option / person — or are checked ('1').
 */
export function filterByExtras<T extends { id: string }>(tasks: T[], extras: Pick<ProjectExtras, 'labels' | 'values'> | null, labels: string[], fields: Record<string, string>): T[] {
  const byField = Object.entries(fields)
  if (labels.length === 0 && byField.length === 0) return tasks
  const taskLabels = extras?.labels ?? {}
  const values = extras?.values ?? {}
  return tasks.filter((task) => {
    if (labels.length > 0 && !(taskLabels[task.id] ?? []).some((id) => labels.includes(id))) return false
    return byField.every(([fieldId, want]) => {
      const value = values[task.id]?.[fieldId]
      return Array.isArray(value) ? value.includes(want) : want === '1' && typeof value === 'boolean' ? value : value === want
    })
  })
}

/** By a custom field's typed value; tasks without a value come last in either direction. */
export function sortByField<T extends { id: string }>(tasks: T[], field: CustomField | undefined, values: ProjectExtras['values'], dir: 'asc' | 'desc', locale: string, people: Record<string, string>): T[] {
  if (!field) return tasks
  const collator = new Intl.Collator(locale, { sensitivity: 'base', numeric: true })
  const key = (id: string): string | number | null => {
    const raw = values[id]?.[field.id]
    if (empty(raw)) return null
    switch (field.type) {
      case 'number':
        return Number(raw)
      case 'checkbox':
        return raw ? 1 : 0
      case 'date':
        return String(raw) // ISO dates order as text
      case 'person':
        return people[String(raw)] ?? ''
      case 'select':
        return field.options.findIndex((o) => o.id === raw) // the order the options were given
      default:
        return String(raw)
    }
  }
  const sign = dir === 'desc' ? -1 : 1
  return [...tasks].sort((a, b) => {
    const [x, y] = [key(a.id), key(b.id)]
    if (x === null || y === null) return x === y ? 0 : x === null ? 1 : -1
    return sign * (typeof x === 'number' && typeof y === 'number' ? x - y : collator.compare(String(x), String(y)))
  })
}
