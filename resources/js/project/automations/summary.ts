import { HttpError } from '@/http'
import type { Action, Catalogue, Condition, Rule, Run, Trigger } from './api'

type Translate = (key: string, params?: Record<string, string | number | Date>) => string

/** Figma 175:27535: the readable line under a rule's name — "When … → …" (each part is its own phrase). */
export function ruleSummary(rule: Pick<Rule, 'trigger' | 'conditions' | 'actions'>, catalogue: Catalogue, t: Translate, locale: string): string {
  const when = triggerText(rule.trigger, catalogue, t)
  const list = new Intl.ListFormat(locale, { style: 'long', type: 'conjunction' })
  const then = list.format(rule.actions.map((a) => actionText(a, catalogue, t)))
  return rule.conditions.length > 0
    ? t('automations.summary.withConditions', { when, then, count: rule.conditions.length })
    : t('automations.summary.rule', { when, then })
}

export function triggerText(trigger: Trigger, catalogue: Catalogue, t: Translate): string {
  switch (trigger.type) {
    case 'task.moved_to_section':
      return t('automations.summary.trigger.moved', { section: sectionName(trigger.section_id, catalogue, t) })
    case 'field.changed':
      return t('automations.summary.trigger.field', { field: t(`automations.fields.${trigger.field ?? 'priority'}`) })
    case 'due.approaching':
      return t('automations.summary.trigger.due', { count: trigger.days ?? 0 })
    case 'task.completed':
      return t('automations.summary.trigger.completed')
    case 'comment.added':
      return t('automations.summary.trigger.comment')
    default:
      return t('automations.summary.trigger.created')
  }
}

export function actionText(action: Action, catalogue: Catalogue, t: Translate): string {
  switch (action.type) {
    case 'assign':
      return t('automations.summary.action.assign', { name: personName(action.sub, catalogue, t) })
    case 'move_to_section':
      return t('automations.summary.action.move', { section: sectionName(action.section_id, catalogue, t) })
    case 'add_label':
      return t('automations.summary.action.label', { label: catalogue.labels.find((l) => l.id === action.label_id)?.name ?? t('automations.summary.unknown') })
    case 'set_field':
      return action.field === 'priority'
        ? t('automations.summary.action.priority', { priority: t(`project.priority.${String(action.value ?? 'none')}`) })
        : t('automations.summary.action.field', { field: catalogue.fields.find((f) => f.id === action.field)?.name ?? t('automations.summary.unknown') })
    case 'set_due_relative':
      return t('automations.summary.action.due', { count: action.days ?? 0 })
    case 'complete':
      return t('automations.summary.action.complete')
    case 'add_comment':
      return t('automations.summary.action.comment')
    case 'create_subtask':
      return t('automations.summary.action.subtask', { title: action.title ?? '' })
    case 'notify':
      return ['assignees', 'followers', 'task_creator'].includes(action.to ?? '')
        ? t(`automations.summary.action.notify_${action.to}`)
        : t('automations.summary.action.notify', { name: personName(action.to, catalogue, t) })
    default:
      return ''
  }
}

function sectionName(id: string | undefined, catalogue: Catalogue, t: Translate): string {
  return catalogue.sections.find((s) => s.id === id)?.name ?? t('automations.summary.unknown')
}

function personName(sub: string | undefined, catalogue: Catalogue, t: Translate): string {
  const name = catalogue.people.find((p) => p.sub === sub)?.name
  return name && name !== '' ? name : t('automations.summary.someone')
}

/** The run log's badge (Figma 175:27984): Success / Skipped / Conflict / Failed / Stopped · depth 3. */
export function runBadge(run: Run, t: Translate): { label: string; tone: 'success' | 'neutral' | 'warning' | 'danger' } {
  switch (run.status) {
    case 'success':
      return { label: t('automations.log.status.success'), tone: 'success' }
    case 'conflict':
      return { label: t('automations.log.status.conflict'), tone: 'warning' }
    case 'failed':
      return { label: t('automations.log.status.failed'), tone: 'danger' }
    case 'stopped':
      return { label: t('automations.log.status.stopped', { depth: run.depth }), tone: 'danger' }
    default:
      return { label: t('automations.log.status.skipped'), tone: 'neutral' }
  }
}

/** The server's 422 `{ errors: { 'conditions.1.value': ['automations.errors.value'] } }` → path → key. */
export function ruleErrors(error: unknown): Record<string, string> {
  if (!(error instanceof HttpError) || error.status !== 422) return {}
  const errors = (error.body?.errors ?? {}) as Record<string, string[] | undefined>
  const out: Record<string, string> = {}
  for (const [path, messages] of Object.entries(errors)) {
    const key = messages?.[0]
    out[path] = key && key.startsWith('automations.errors.') ? key : 'automations.errors.value'
  }
  return out
}

/** What a condition needs as its value (none for is_empty / is_not_empty / overdue). */
export function needsValue(condition: Pick<Condition, 'op'>): boolean {
  return !['is_empty', 'is_not_empty', 'overdue'].includes(condition.op)
}
