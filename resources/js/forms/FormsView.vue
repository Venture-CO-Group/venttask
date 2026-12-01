<script setup lang="ts">
import { computed, nextTick, onMounted, ref } from 'vue'
import { VtBadge, VtButton, VtCheckbox, VtEmptyState, VtIcon, VtInput, VtModal, VtSelect, VtTextarea, VtToggle, useToast } from '@venture-co-group/ui'
import type { VtIconName } from '@venture-co-group/ui'
import { loadNamespace, useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { useUndo } from '@/composables/useUndo'
import { useContextMenu, type ContextMenuItem } from '@/composables/useContextMenu'
import ListSkeleton from '@/components/ListSkeleton.vue'
import { formsApi, type FormChanges, type FormQuestion, type FormsMeta, type ProjectForm, type QuestionTarget, type TextKind } from './api'

/**
 * M6.6 E3 — a project's public forms (spec 23.6, Figma 145:23561), aligned with Figma 159:26232 in
 * M6.10 (Dev notes 159:26578). Reached from the project's ··· menu; owner, admin and project admin
 * only. The header switcher lists the forms with their response counts and "New form"; the form's
 * ··· menu: Rename (inline), Duplicate (a new link, none of the responses), Pause / resume
 * responses, Copy public link, Delete form (a confirm, then Undo). Left: the questions — the
 * selected one opens its editor (inline title, type, own options with remove and "Add option",
 * "Maps to", Required, duplicate / delete; Figma 159:26299); right: where responses go, the public
 * link (regenerate — the old one stops working at once), after submit, the guards. Every change is
 * saved at once with If-Match (rule 7): shown immediately, rolled back with an error toast. Its own chunk.
 */
const props = defineProps<{ slug: string; projectId: string; members: { sub: string; name: string }[] }>()
const { t } = useI18n()
const { toast } = useToast()
const undo = useUndo()
const contextMenu = useContextMenu()
const api = computed(() => formsApi(props.slug))

const forms = ref<ProjectForm[]>([])
const meta = ref<FormsMeta | null>(null)
const selectedId = ref<string | null>(null)
const loaded = ref(false)
const denied = ref(false)
const editing = ref<string | null>(null)
const form = computed(() => forms.value.find((f) => f.id === selectedId.value) ?? null)

async function load(): Promise<void> {
  try {
    const [res] = await Promise.all([api.value.list(props.projectId), loadNamespace('formeditor')])
    forms.value = res.data
    meta.value = res.meta
    // ?form= (the task panel's "Submitted via form" link, Figma 159:26464) picks the form.
    const wanted = typeof window === 'undefined' ? null : new URLSearchParams(window.location.search).get('form')
    if (wanted && forms.value.some((f) => f.id === wanted) && !selectedId.value) selectedId.value = wanted
    if (!forms.value.some((f) => f.id === selectedId.value)) selectedId.value = forms.value[0]?.id ?? null
  } catch (error) {
    await loadNamespace('formeditor').catch(() => undefined)
    if (error instanceof HttpError && error.status === 403) denied.value = true
    else toast({ variant: 'error', title: t('formeditor.loadFailed') })
  } finally {
    loaded.value = true
  }
}
onMounted(load)

function replace(next: ProjectForm) {
  forms.value = forms.value.map((f) => (f.id === next.id ? next : f))
}

/**
 * Optimistic save: shown at once; a refusal puts it back (409: their version, with a word). Saves
 * of one form go one after another, each with the version the one before it got back (If-Match).
 */
let queue: Promise<void> = Promise.resolve()
/** Changes shown but not yet confirmed, oldest first (re-applied over each answer until their turn). */
const waiting: { id: string; changes: FormChanges }[] = []
function save(changes: FormChanges): Promise<void> {
  const shown = form.value
  if (!shown) return Promise.resolve()
  const before = { ...shown }
  const entry = { id: shown.id, changes }
  waiting.push(entry)
  replace({ ...shown, ...changes })
  queue = queue.then(() => send(entry, before))
  return queue
}
async function send(entry: { id: string; changes: FormChanges }, before: ProjectForm): Promise<void> {
  const current = forms.value.find((f) => f.id === entry.id)
  const done = () => waiting.splice(waiting.indexOf(entry), 1)
  const later = () => Object.assign({}, ...waiting.filter((w) => w.id === entry.id).map((w) => w.changes)) as FormChanges
  if (!current) return void done()
  try {
    const { data } = await api.value.update(entry.id, current.version, entry.changes)
    done()
    replace({ ...data, ...later() })
  } catch (error) {
    done()
    if (error instanceof HttpError && error.status === 409 && error.body?.current) {
      replace({ ...(error.body.current as ProjectForm), ...later() })
      toast({ variant: 'error', title: t('formeditor.conflict') })
      return
    }
    replace({ ...before, version: current.version, ...later() })
    toast({ variant: 'error', title: t('formeditor.saveFailed') })
  }
}

async function create(): Promise<void> {
  try {
    const { data } = await api.value.create(props.projectId, t('formeditor.newFormName'))
    forms.value = [...forms.value, data]
    selectedId.value = data.id
  } catch {
    toast({ variant: 'error', title: t('formeditor.saveFailed') })
  }
}

// ---- the form's ··· menu (Figma 159:26237) --------------------------------------------------------
const renaming = ref(false)
const renameInput = ref<InstanceType<typeof VtInput> | null>(null)
const confirmDelete = ref<ProjectForm | null>(null)

function startRename() {
  renaming.value = true
  void nextTick(() => {
    const el = (renameInput.value?.$el as HTMLElement | undefined)?.querySelector('input') ?? null
    el?.focus()
    el?.select()
  })
}
function finishRename(event: Event) {
  if (!renaming.value) return
  renaming.value = false
  const name = (event.target as HTMLInputElement).value.trim().slice(0, 120)
  if (form.value && name && name !== form.value.name) void save({ name })
}

async function duplicate(): Promise<void> {
  const current = form.value
  if (!current) return
  try {
    const { data } = await api.value.duplicate(current.id, t('formeditor.copyOf', { name: current.name }).slice(0, 120))
    forms.value = [...forms.value, data]
    selectedId.value = data.id
    toast({ variant: 'success', title: t('formeditor.duplicated') })
  } catch {
    toast({ variant: 'error', title: t('formeditor.saveFailed') })
  }
}

async function remove(): Promise<void> {
  const current = confirmDelete.value
  confirmDelete.value = null
  if (!current) return
  const before = forms.value
  forms.value = forms.value.filter((f) => f.id !== current.id)
  selectedId.value = forms.value[0]?.id ?? null
  try {
    const res = await api.value.remove(current.id)
    undo.offer({ token: res.undo_token, title: t('formeditor.deleted'), onUndone: () => void load().then(() => (selectedId.value = current.id)) })
  } catch {
    forms.value = before
    selectedId.value = current.id
    toast({ variant: 'error', title: t('formeditor.saveFailed') })
  }
}

async function regenerate(): Promise<void> {
  const current = form.value
  if (!current) return
  try {
    replace((await api.value.regenerate(current.id)).data)
    toast({ variant: 'success', title: t('formeditor.linkRegenerated') })
  } catch {
    toast({ variant: 'error', title: t('formeditor.saveFailed') })
  }
}

async function copyLink(): Promise<void> {
  if (!form.value?.url) return
  try {
    await navigator.clipboard.writeText(form.value.url)
    toast({ variant: 'success', title: t('formeditor.linkCopied') })
  } catch {
    toast({ variant: 'error', title: t('formeditor.linkNotCopied') })
  }
}

const formLabel = (f: ProjectForm) => (f.enabled ? f.name : t('formeditor.pausedName', { name: f.name }))
function switcherMenu(event: MouseEvent) {
  const items: ContextMenuItem[] = [
    ...forms.value.map((f): ContextMenuItem => ({ key: f.id, label: formLabel(f), icon: 'clipboard', meta: String(f.responses), checked: f.id === selectedId.value, testid: `forms-switch-${f.id}` })),
    { key: 'new', label: t('formeditor.newForm'), icon: 'plus', divider: true, testid: 'forms-new' },
  ]
  const button = event.currentTarget as HTMLElement
  const box = button.getBoundingClientRect()
  contextMenu.openAt(box.left, box.bottom + 4, items, (item) => {
    if (item.key === 'new') void create()
    else selectedId.value = item.key
  }, button, { label: t('formeditor.list') })
}
function formMenu(event: MouseEvent) {
  const current = form.value
  if (!current) return
  const items: ContextMenuItem[] = [
    { key: 'rename', label: t('formeditor.rename'), icon: 'edit', testid: 'form-rename' },
    { key: 'duplicate', label: t('formeditor.duplicate'), icon: 'copy', testid: 'form-duplicate' },
    { key: 'pause', label: t(current.enabled ? 'formeditor.pause' : 'formeditor.resume'), icon: current.enabled ? 'pause' : 'refresh', testid: 'form-pause' },
    { key: 'copy', label: t('formeditor.copyLink'), icon: 'link', disabled: !current.url, testid: 'form-copy-link' },
    { key: 'delete', label: t('formeditor.delete'), icon: 'trash', danger: true, divider: true, testid: 'form-delete' },
  ]
  const button = event.currentTarget as HTMLElement
  const box = button.getBoundingClientRect()
  contextMenu.openAt(box.left, box.bottom + 4, items, (item) => {
    if (item.key === 'rename') startRename()
    if (item.key === 'duplicate') void duplicate()
    if (item.key === 'pause') void save({ enabled: !current.enabled })
    if (item.key === 'copy') void copyLink()
    if (item.key === 'delete') confirmDelete.value = current
  }, button, { label: t('formeditor.formMenu', { name: current.name }) })
}

// ---- questions (Figma 159:26299) ------------------------------------------------------------------
const fieldOf = (id: string | null) => meta.value?.fields.find((f) => f.id === id) ?? null
const fieldName = (id: string | null) => fieldOf(id)?.name ?? ''
const ICONS: Record<QuestionTarget, VtIconName> = { name: 'type', email: 'mail', title: 'type', description: 'list', due: 'calendar', field: 'list', text: 'type' }
const fixed = (q: FormQuestion) => q.target === 'title' || q.target === 'email'
const kindOf = (q: FormQuestion): TextKind => q.kind ?? 'long'
const choice = (q: FormQuestion) => q.target === 'text' && (kindOf(q) === 'single' || kindOf(q) === 'multi')
const mapping = (q: FormQuestion) => (q.target === 'field' ? t('formeditor.maps.field', { name: fieldName(q.field_id) }) : t(`formeditor.maps.${q.target}`))
/** The answer's shape as the type control names it: a text question's own kind, or its target's. */
function typeOf(q: FormQuestion): string {
  if (q.target === 'text') return kindOf(q)
  if (q.target === 'field') {
    const type = fieldOf(q.field_id)?.type
    return ({ text: 'short', number: 'number', date: 'date', select: 'single', multi_select: 'multi', checkbox: 'checkbox' } as Record<string, string>)[type ?? ''] ?? 'short'
  }
  return ({ name: 'short', email: 'email', title: 'short', description: 'long', due: 'date' } as Record<string, string>)[q.target] ?? 'short'
}
const kindOptions = computed(() => (['short', 'long', 'single', 'multi'] as const).map((k) => ({ value: k, label: t(`formeditor.types.${k}`) })))
/** A mapped question's options are its field's (shown, not edited here); a text choice has its own. */
const optionsOf = (q: FormQuestion) => (q.target === 'field' ? (fieldOf(q.field_id)?.options ?? []) : (q.options ?? []))
const shortUrl = computed(() => {
  const url = form.value?.url
  if (!url) return ''
  const token = url.slice(url.lastIndexOf('/') + 1)
  return `${url.slice(0, url.lastIndexOf('/') + 1).replace(/^https?:\/\//, '')}${token.slice(0, 4)}…${token.slice(-3)}`
})

function setQuestions(questions: FormQuestion[]) {
  void save({ questions })
}
function updateQuestion(key: string, patch: Partial<FormQuestion>) {
  if (!form.value) return
  setQuestions(form.value.questions.map((q) => (q.key === key ? { ...q, ...patch } : q)))
}
function newKey(taken: Set<string>, prefix = 'q'): string {
  let key = ''
  do key = `${prefix}${Math.random().toString(36).slice(2, 8)}`
  while (taken.has(key))
  return key
}
const questionKeys = () => new Set(form.value?.questions.map((q) => q.key))

function setKind(q: FormQuestion, kind: TextKind) {
  const options = kind === 'single' || kind === 'multi' ? (q.options?.length ? q.options : [{ id: newKey(new Set(), 'o'), name: t('formeditor.option', { n: 1 }) }]) : []
  updateQuestion(q.key, { kind, options })
}
function addOption(q: FormQuestion) {
  const list = q.options ?? []
  updateQuestion(q.key, { options: [...list, { id: newKey(new Set(list.map((o) => o.id)), 'o'), name: t('formeditor.option', { n: list.length + 1 }) }] })
}
function renameOption(q: FormQuestion, id: string, event: Event) {
  const name = (event.target as HTMLInputElement).value.trim().slice(0, 100)
  if (!name) return
  updateQuestion(q.key, { options: (q.options ?? []).map((o) => (o.id === id ? { ...o, name } : o)) })
}
function removeOption(q: FormQuestion, id: string) {
  updateQuestion(q.key, { options: (q.options ?? []).filter((o) => o.id !== id) })
}
function duplicateQuestion(q: FormQuestion) {
  if (!form.value || q.target !== 'text') return
  const list = form.value.questions
  const key = newKey(questionKeys())
  const at = list.findIndex((x) => x.key === q.key) + 1
  setQuestions([...list.slice(0, at), { ...q, key, label: t('formeditor.copyOfQuestion', { label: q.label }).slice(0, 200) }, ...list.slice(at)])
  editing.value = key
}
function removeQuestion(q: FormQuestion) {
  if (!form.value) return
  setQuestions(form.value.questions.filter((x) => x.key !== q.key))
  editing.value = null
}

/** "Maps to" (Figma 159:26299): an answer block, or a task field nobody else here maps to yet. */
function mapOptions(q: FormQuestion) {
  const used = new Set((form.value?.questions ?? []).filter((x) => x.key !== q.key).map((x) => (x.target === 'field' ? `field:${x.field_id}` : x.target)))
  const own = q.target === 'field' ? `field:${q.field_id}` : q.target
  const targets = ['text', 'name', 'description', 'due', ...(fixed(q) ? [q.target] : [])].filter((x) => x === 'text' || x === own || !used.has(x))
  return [
    ...targets.map((x) => ({ value: x, label: t(`formeditor.mapsTo.${x}`) })),
    ...(meta.value?.fields ?? []).filter((f) => `field:${f.id}` === own || !used.has(`field:${f.id}`)).map((f) => ({ value: `field:${f.id}`, label: t('formeditor.mapsTo.field', { name: f.name }) })),
  ]
}
function setMapping(q: FormQuestion, value: string) {
  const fieldId = value.startsWith('field:') ? value.slice(6) : null
  const target = (fieldId ? 'field' : value) as QuestionTarget
  updateQuestion(q.key, { target, field_id: fieldId, kind: target === 'text' ? (q.kind ?? 'short') : null, options: target === 'text' ? (q.options ?? []) : [] })
}

function questionMenu(event: MouseEvent, q: FormQuestion, index: number) {
  if (!form.value) return
  const list = form.value.questions
  const items: ContextMenuItem[] = [
    { key: 'edit', label: t('formeditor.edit'), icon: 'edit', testid: 'form-question-edit' },
    { key: 'up', label: t('formeditor.moveUp'), icon: 'chevron-down' as const, disabled: index === 0 },
    { key: 'down', label: t('formeditor.moveDown'), icon: 'chevron-down' as const, disabled: index === list.length - 1 },
  ]
  const button = event.currentTarget as HTMLElement
  const box = button.getBoundingClientRect()
  contextMenu.openAt(box.right, box.bottom + 4, items, (item) => {
    if (item.key === 'edit') editing.value = q.key
    if (item.key === 'up' || item.key === 'down') {
      const next = [...list]
      const to = item.key === 'up' ? index - 1 : index + 1
      ;[next[index], next[to]] = [next[to] as FormQuestion, next[index] as FormQuestion]
      setQuestions(next)
    }
  }, button, { align: 'end', label: t('formeditor.questionMenu', { label: q.label }) })
}

function addMenu(event: MouseEvent) {
  if (!form.value) return
  const used = new Set(form.value.questions.map((q) => (q.target === 'field' ? `field:${q.field_id}` : q.target)))
  const items: ContextMenuItem[] = [
    { key: 'text', label: t('formeditor.add.text'), icon: 'type', testid: 'form-add-text' },
    ...(['name', 'description', 'due'] as const).filter((x) => !used.has(x)).map((x): ContextMenuItem => ({ key: x, label: t(`formeditor.add.${x}`), icon: ICONS[x] })),
    ...(meta.value?.fields ?? []).filter((f) => !used.has(`field:${f.id}`)).map((f, i): ContextMenuItem => ({ key: `field:${f.id}`, label: t('formeditor.add.field', { name: f.name }), icon: 'list', divider: i === 0 })),
  ]
  const button = event.currentTarget as HTMLElement
  const box = button.getBoundingClientRect()
  contextMenu.openAt(box.left, box.bottom + 4, items, (item) => {
    if (!form.value) return
    const fieldId = item.key.startsWith('field:') ? item.key.slice(6) : null
    const target = (fieldId ? 'field' : item.key) as QuestionTarget
    const label = fieldId ? fieldName(fieldId) : item.key === 'text' ? t('formeditor.newQuestion') : t(`formeditor.add.${item.key}`)
    const key = newKey(questionKeys())
    setQuestions([...form.value.questions, { key, label, help: '', required: false, target, field_id: fieldId, kind: target === 'text' ? 'short' : null, options: [] }])
    editing.value = key
  }, button, { label: t('formeditor.addQuestion') })
}

const sectionOptions = computed(() => [{ value: '', label: t('formeditor.noSection') }, ...(meta.value?.sections ?? []).map((s) => ({ value: s.id, label: s.name }))])
const memberOptions = computed(() => [{ value: '', label: t('formeditor.nobody') }, ...props.members.map((m) => ({ value: m.sub, label: m.name }))])
</script>

<template>
  <section class="fm" data-testid="forms-view" :aria-label="t('formeditor.title')">
    <ListSkeleton v-if="!loaded" />
    <VtEmptyState v-else-if="denied" icon="lock" :title="t('formeditor.noAccess')" />
    <div v-else-if="!forms.length" class="fm__empty">
      <VtEmptyState icon="list" :title="t('formeditor.emptyTitle')" :text="t('formeditor.emptyBody')" />
      <VtButton icon="plus" class="fm__create" data-testid="forms-create" @click="create">{{ t('formeditor.emptyCreate') }}</VtButton>
    </div>

    <template v-else-if="form && meta">
      <!-- Figma 159:26237: the switcher (forms, response counts, New form) and the form's ··· menu. -->
      <header class="fm__head">
        <h2 class="fm__title">{{ t('formeditor.title') }}</h2>
        <VtInput
          v-if="renaming"
          ref="renameInput"
          size="sm"
          class="fm__rename"
          :model-value="form.name"
          :aria-label="t('formeditor.name')"
          data-testid="form-name"
          @keydown.enter.prevent="finishRename"
          @keydown.esc.stop.prevent="renaming = false"
          @blur="finishRename"
        />
        <button v-else type="button" class="fm__switch" aria-haspopup="menu" :aria-label="t('formeditor.switchLabel', { name: form.name })" data-testid="forms-switcher" @click="switcherMenu">
          <VtIcon name="clipboard" :size="14" /><span class="fm__switch-name">{{ form.name }}</span><VtIcon name="chevron-down" :size="14" />
        </button>
        <button type="button" class="fm__more" aria-haspopup="menu" :aria-label="t('formeditor.formMenu', { name: form.name })" data-testid="form-menu" @click="formMenu"><VtIcon name="more" :size="16" /></button>
        <VtBadge v-if="!form.enabled" tone="warning" dot data-testid="form-paused">{{ t('formeditor.paused') }}</VtBadge>
        <span class="fm__spacer" />
        <a v-if="form.url" class="fm__preview" :href="form.url" target="_blank" rel="noopener noreferrer" data-testid="form-preview"><VtIcon name="eye" :size="16" />{{ t('formeditor.preview') }}</a>
      </header>

      <div class="fm__grid">
        <div class="fm__card" data-testid="form-builder">
          <label class="fm__field">
            <span class="fm__over">{{ t('formeditor.intro') }}</span>
            <VtTextarea :model-value="form.intro" :rows="2" :placeholder="t('formeditor.introPlaceholder')" @change="(e: Event) => save({ intro: (e.target as HTMLTextAreaElement).value.slice(0, 1000) })" />
          </label>

          <p class="fm__over">{{ t('formeditor.questions') }}</p>
          <ul class="fm__questions">
            <li v-for="(q, i) in form.questions" :key="q.key" class="fm__q" :class="{ 'is-editing': editing === q.key }" :data-testid="`form-question-${q.target}`">
              <!-- Figma 159:26299: the selected question's editor. -->
              <div v-if="editing === q.key" class="fm__edit" data-testid="form-question-editor">
                <div class="fm__edit-top">
                  <VtInput
                    class="fm__edit-label"
                    :model-value="q.label"
                    :aria-label="t('formeditor.questionLabel')"
                    data-testid="form-question-label"
                    @change="(e: Event) => updateQuestion(q.key, { label: (e.target as HTMLInputElement).value.trim().slice(0, 200) || q.label })"
                  />
                  <VtSelect
                    v-if="q.target === 'text'"
                    class="fm__type"
                    icon="list"
                    size="sm"
                    :model-value="kindOf(q)"
                    :options="kindOptions"
                    :aria-label="t('formeditor.type')"
                    data-testid="form-question-type"
                    @update:model-value="(v) => setKind(q, v as TextKind)"
                  />
                  <span v-else class="fm__type-fixed" data-testid="form-question-type"><VtIcon name="list" :size="14" />{{ t(`formeditor.types.${typeOf(q)}`) }}</span>
                </div>
                <ul v-if="choice(q) || optionsOf(q).length" class="fm__options" :aria-label="t('formeditor.options')">
                  <li v-for="o in optionsOf(q)" :key="o.id" class="fm__option">
                    <span class="fm__marker" :class="{ 'is-many': typeOf(q) === 'multi' }" aria-hidden="true" />
                    <input v-if="choice(q)" class="fm__option-name" :value="o.name" maxlength="100" :aria-label="t('formeditor.optionLabel')" @change="(e) => renameOption(q, o.id, e)" />
                    <span v-else class="fm__option-name">{{ o.name }}</span>
                    <button v-if="choice(q)" type="button" class="fm__icon-btn is-small" :disabled="(q.options?.length ?? 0) < 2" :aria-label="t('formeditor.removeOption', { name: o.name })" @click="removeOption(q, o.id)"><VtIcon name="x" :size="12" /></button>
                  </li>
                </ul>
                <button v-if="choice(q)" type="button" class="fm__add-option" data-testid="form-add-option" @click="addOption(q)">{{ t('formeditor.addOption') }}</button>
                <div class="fm__edit-foot">
                  <label class="fm__maps">
                    <span class="fm__small">{{ t('formeditor.mapsLabel') }}</span>
                    <select class="fm__chip-select" :value="q.target === 'field' ? `field:${q.field_id}` : q.target" :disabled="fixed(q)" data-testid="form-question-maps" @change="(e) => setMapping(q, (e.target as HTMLSelectElement).value)">
                      <option v-for="o in mapOptions(q)" :key="o.value" :value="o.value">{{ o.label }}</option>
                    </select>
                  </label>
                  <span class="fm__spacer" />
                  <VtToggle :model-value="q.required" :disabled="fixed(q)" :label="t('formeditor.required')" data-testid="form-question-required" @update:model-value="(v: boolean) => updateQuestion(q.key, { required: v })" />
                  <button v-if="q.target === 'text'" type="button" class="fm__icon-btn" :aria-label="t('formeditor.duplicateQuestion')" :title="t('formeditor.duplicateQuestion')" data-testid="form-question-duplicate" @click="duplicateQuestion(q)"><VtIcon name="copy" :size="16" /></button>
                  <button v-if="!fixed(q)" type="button" class="fm__icon-btn is-danger" :aria-label="t('formeditor.remove')" :title="t('formeditor.remove')" data-testid="form-question-remove" @click="removeQuestion(q)"><VtIcon name="trash" :size="16" /></button>
                  <VtButton variant="ghost" size="sm" data-testid="form-question-done" @click="editing = null">{{ t('formeditor.done') }}</VtButton>
                </div>
              </div>
              <div v-else class="fm__qrow">
                <button type="button" class="fm__qopen" :aria-label="t('formeditor.editQuestion', { label: q.label })" @click="editing = q.key">
                  <VtIcon :name="ICONS[q.target]" :size="14" class="fm__qicon" />
                  <span class="fm__qtext">
                    <span class="fm__qlabel">{{ q.label }}<template v-if="q.required"> *</template></span>
                    <span class="fm__qmap">{{ mapping(q) }}</span>
                  </span>
                </button>
                <button type="button" class="fm__more" :aria-label="t('formeditor.questionMenu', { label: q.label })" aria-haspopup="menu" @click="questionMenu($event, q, i)"><VtIcon name="more" :size="14" /></button>
              </div>
            </li>
            <li v-if="form.allow_files" class="fm__q">
              <div class="fm__qrow">
                <VtIcon name="paperclip" :size="14" class="fm__qicon" />
                <span class="fm__qtext">
                  <span class="fm__qlabel">{{ t('formeditor.fileRow') }}</span>
                  <span class="fm__qmap">{{ t('formeditor.maps.files', { count: meta.limits.max_files, size: meta.limits.file_max_mb }) }}</span>
                </span>
              </div>
            </li>
          </ul>
          <VtButton variant="ghost" size="sm" icon="plus" aria-haspopup="menu" data-testid="form-add-question" @click="addMenu">{{ t('formeditor.addQuestion') }}</VtButton>
        </div>

        <div class="fm__card" data-testid="form-settings">
          <p class="fm__over">{{ t('formeditor.where') }}</p>
          <div class="fm__pair">
            <label class="fm__field">
              <span class="fm__small">{{ t('formeditor.section') }}</span>
              <VtSelect :model-value="form.section_id ?? ''" :options="sectionOptions" data-testid="form-section" @update:model-value="(v) => save({ section_id: v ? String(v) : null })" />
            </label>
            <label class="fm__field">
              <span class="fm__small">{{ t('formeditor.assignee') }}</span>
              <VtSelect :model-value="form.assignee_sub ?? ''" :options="memberOptions" data-testid="form-assignee" @update:model-value="(v) => save({ assignee_sub: v ? String(v) : null })" />
            </label>
          </div>

          <p class="fm__over">{{ t('formeditor.publicLink') }}</p>
          <div class="fm__link">
            <span class="fm__url" data-testid="form-url"><VtIcon name="lock" :size="16" /><span>{{ form.url ? shortUrl : t('formeditor.linkHidden') }}</span></span>
            <VtButton variant="ghost" size="sm" icon="refresh" data-testid="form-regenerate" @click="regenerate">{{ t('formeditor.regenerate') }}</VtButton>
          </div>
          <p class="fm__hint">{{ t('formeditor.linkHint') }}</p>

          <p class="fm__over">{{ t('formeditor.after') }}</p>
          <div class="fm__checks">
            <VtCheckbox v-if="form.receipts_available" :model-value="form.send_receipt" @update:model-value="(v: boolean) => save({ send_receipt: v })">{{ t('formeditor.receipt') }}</VtCheckbox>
            <!-- H58: ventMail's receipt template is not there yet — said, not offered as a dead control. -->
            <p v-else class="fm__pending"><VtIcon name="mail" :size="14" /><span class="fm__pending-text"><span>{{ t('formeditor.receipt') }}</span><span class="fm__hint">{{ t('formeditor.receiptPending') }}</span></span></p>
            <VtCheckbox :model-value="form.notify_followers" @update:model-value="(v: boolean) => save({ notify_followers: v })">{{ t('formeditor.notify') }}</VtCheckbox>
            <VtCheckbox :model-value="form.allow_files" data-testid="form-allow-files" @update:model-value="(v: boolean) => save({ allow_files: v })">{{ t('formeditor.files') }}</VtCheckbox>
          </div>
          <p class="fm__guard"><VtIcon name="shield" :size="14" />{{ t('formeditor.guard', { count: meta.limits.per_ip_hour }) }}</p>
        </div>
      </div>
    </template>

    <!-- Figma 159:26354: the link dies at once; the tasks stay, their source row as plain text. -->
    <VtModal :open="confirmDelete !== null" :title="t('formeditor.deleteTitle', { name: confirmDelete?.name ?? '' })" :close-label="t('formeditor.cancel')" @update:open="(v: boolean) => { if (!v) confirmDelete = null }">
      <p class="fm__confirm" data-testid="form-delete-confirm">{{ t('formeditor.deleteBody', { count: confirmDelete?.responses ?? 0 }) }}</p>
      <div class="fm__confirm-actions">
        <VtButton variant="ghost" size="sm" @click="confirmDelete = null">{{ t('formeditor.cancel') }}</VtButton>
        <VtButton variant="danger" size="sm" icon="trash" data-testid="form-delete-yes" @click="remove">{{ t('formeditor.delete') }}</VtButton>
      </div>
    </VtModal>
  </section>
</template>

<style scoped>
.fm {
  display: grid;
  gap: var(--vt-space-4);
  padding-block: var(--vt-space-2) var(--vt-space-14);
}
.fm__empty {
  display: grid;
  gap: var(--vt-space-4);
}
.fm__create {
  justify-self: center;
}
.fm__head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
}
.fm__title {
  margin: 0;
  font: var(--vt-type-heading-h2);
  font-family: var(--vt-font-display);
}
.fm__spacer {
  flex: 1;
}
.fm__preview {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-2);
  min-height: var(--vt-space-8);
  padding: 0 var(--vt-space-3);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s-medium);
  text-decoration: none;
}
.fm__preview:hover {
  background: var(--vt-surface-hover);
  color: var(--vt-text-primary);
}
.fm__grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, calc(var(--vt-space-14) * 7)), 1fr));
  align-items: start;
  gap: var(--vt-space-4);
}
.fm__card {
  display: grid;
  gap: calc(var(--vt-space-3) + var(--vt-space-1) / 2);
  min-width: 0;
  padding: var(--vt-space-4);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-bg-raised);
}
.fm__over {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  text-transform: uppercase;
}
.fm__small {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.fm__field {
  display: grid;
  gap: var(--vt-space-1);
  min-width: 0;
}
.fm__questions {
  display: grid;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  margin: 0;
  padding: 0;
  list-style: none;
}
.fm__q {
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
}
.fm__qrow {
  display: flex;
  align-items: center;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  padding: calc(var(--vt-space-2) + var(--vt-space-1) / 2) var(--vt-space-3);
}
.fm__qicon {
  color: var(--vt-text-secondary);
}
.fm__qtext {
  display: grid;
  flex: 1;
  gap: calc(var(--vt-space-1) / 2);
  min-width: 0;
}
.fm__qlabel {
  font: var(--vt-type-body-s-medium);
  overflow-wrap: anywhere;
}
.fm__qmap {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
  overflow-wrap: anywhere;
}
.fm__more {
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-8);
  height: var(--vt-space-8);
  padding: 0;
  border: 0;
  border-radius: var(--vt-radius-sm);
  background: transparent;
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.fm__more:hover,
.fm__more:focus-visible {
  background: var(--vt-surface-hover);
  color: var(--vt-text-primary);
}
.fm__pair {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, calc(var(--vt-space-14) * 3)), 1fr));
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
}
.fm__link {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
}
.fm__url {
  display: flex;
  flex: 1;
  align-items: center;
  gap: var(--vt-space-2);
  min-width: 0;
  min-height: var(--vt-space-10);
  padding: 0 var(--vt-space-3);
  border: 1px solid var(--vt-border);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.fm__url span {
  overflow: hidden;
  color: var(--vt-text-primary);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.fm__hint {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.fm__pending {
  display: flex;
  align-items: flex-start;
  gap: var(--vt-space-2);
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.fm__pending-text {
  display: grid;
  gap: calc(var(--vt-space-1) / 2);
}
.fm__checks {
  display: grid;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
}
.fm__guard {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0;
  padding: calc(var(--vt-space-2) + var(--vt-space-1) / 2) var(--vt-space-3);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
/* M6.10 (Figma 159:26237): the switcher and the inline rename. */
.fm__switch {
  display: inline-flex;
  align-items: center;
  gap: calc(var(--vt-space-1) + var(--vt-space-1) / 2);
  min-width: 0;
  max-width: 100%;
  min-height: var(--vt-space-8);
  padding: calc(var(--vt-space-1) + var(--vt-space-1) / 2) calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  border: 1px solid var(--vt-border);
  border-radius: calc(var(--vt-radius-md) - var(--vt-space-1) / 2);
  background: var(--vt-surface-1);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  cursor: pointer;
}
.fm__switch:hover {
  background: var(--vt-surface-hover);
}
.fm__switch-name {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.fm__rename {
  width: min(100%, calc(var(--vt-space-14) * 5));
}
/* Figma 159:26299: the selected question's editor. */
.fm__q.is-editing {
  background: transparent;
}
.fm__qopen {
  display: flex;
  flex: 1;
  align-items: center;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  min-width: 0;
  padding: 0;
  border: 0;
  background: transparent;
  color: inherit;
  text-align: start;
  cursor: pointer;
}
.fm__edit {
  display: grid;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  padding: calc(var(--vt-space-3) + var(--vt-space-1) / 2);
  border: 1px solid var(--vt-accent);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
}
.fm__edit-top {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
}
.fm__edit-label {
  flex: 1 1 calc(var(--vt-space-14) * 3);
  min-width: 0;
}
.fm__type {
  flex: 0 1 calc(var(--vt-space-14) * 3.25);
}
.fm__type-fixed {
  display: inline-flex;
  align-items: center;
  gap: calc(var(--vt-space-1) + var(--vt-space-1) / 2);
  min-height: var(--vt-space-8);
  padding: 0 calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  border: 1px solid var(--vt-border);
  border-radius: calc(var(--vt-radius-md) - var(--vt-space-1) / 2);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
}
.fm__options {
  display: grid;
  gap: var(--vt-space-1);
  margin: 0;
  padding: 0;
  list-style: none;
}
.fm__option {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
}
.fm__marker {
  flex: none;
  width: calc(var(--vt-space-3) + var(--vt-space-1) / 2);
  height: calc(var(--vt-space-3) + var(--vt-space-1) / 2);
  border: 1px solid var(--vt-border);
  border-radius: var(--vt-radius-full);
}
.fm__marker.is-many {
  border-radius: calc(var(--vt-radius-sm) / 2);
}
.fm__option-name {
  flex: 1;
  min-width: 0;
  padding: calc(var(--vt-space-1) / 2) var(--vt-space-1);
  border: 1px solid transparent;
  border-radius: var(--vt-radius-sm);
  background: transparent;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
  font-family: var(--vt-font-body);
}
input.fm__option-name:hover,
input.fm__option-name:focus-visible {
  border-color: var(--vt-border);
  outline: none;
}
.fm__icon-btn {
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-8);
  height: var(--vt-space-8);
  padding: 0;
  border: 0;
  border-radius: var(--vt-radius-sm);
  background: transparent;
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.fm__icon-btn.is-small {
  width: var(--vt-space-6);
  height: var(--vt-space-6);
}
.fm__icon-btn:hover,
.fm__icon-btn:focus-visible {
  background: var(--vt-surface-hover);
  color: var(--vt-text-primary);
}
.fm__icon-btn.is-danger {
  color: var(--vt-status-danger);
}
.fm__icon-btn:disabled {
  opacity: 0.4;
  cursor: default;
}
.fm__add-option {
  justify-self: start;
  padding: 0;
  border: 0;
  background: transparent;
  color: var(--vt-accent-hover);
  font: var(--vt-type-body-s-medium);
  cursor: pointer;
}
.fm__add-option::before {
  content: '+ ';
}
.fm__edit-foot {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
}
.fm__maps {
  display: inline-flex;
  align-items: center;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  min-width: 0;
}
.fm__chip-select {
  min-width: 0;
  max-width: 100%;
  min-height: var(--vt-space-6);
  padding: var(--vt-space-1) var(--vt-space-2);
  border: 0;
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-2);
  color: var(--vt-text-primary);
  font: var(--vt-type-caption);
  font-family: var(--vt-font-body);
  color-scheme: light dark;
}
.fm__chip-select:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 1px;
}
.fm__chip-select:disabled {
  opacity: 1;
}
.fm__confirm {
  margin: 0 0 var(--vt-space-4);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.fm__confirm-actions {
  display: flex;
  justify-content: flex-end;
  gap: var(--vt-space-2);
}
</style>
