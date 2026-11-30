<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { VtBadge, VtButton, VtCheckbox, VtEmptyState, VtIcon, VtInput, VtSelect, VtTextarea, VtToggle, useToast } from '@venture-co-group/ui'
import type { VtIconName } from '@venture-co-group/ui'
import { loadNamespace, useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { useUndo } from '@/composables/useUndo'
import { useContextMenu, type ContextMenuItem } from '@/composables/useContextMenu'
import ListSkeleton from '@/components/ListSkeleton.vue'
import { formsApi, type FormChanges, type FormQuestion, type FormsMeta, type ProjectForm, type QuestionTarget } from './api'

/**
 * M6.6 E3 — a project's public forms (spec 23.6, Figma 145:23561 + dev notes). Reached from the
 * project's ··· menu; owner, admin and project admin only. Left: the questions, each mapped to a
 * task field (title, description, due date, a custom field) or kept as an answer block; right:
 * where responses go, the public link (copy, regenerate — the old one stops working at once), what
 * happens after a submit, and the guards (limit, honeypot, no third-party captcha). Every change is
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

async function remove(): Promise<void> {
  const current = form.value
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

// ---- questions ----------------------------------------------------------------------------------
const fieldName = (id: string | null) => meta.value?.fields.find((f) => f.id === id)?.name ?? ''
const ICONS: Record<QuestionTarget, VtIconName> = { name: 'type', email: 'mail', title: 'type', description: 'list', due: 'calendar', field: 'list', text: 'type' }
const fixed = (q: FormQuestion) => q.target === 'title' || q.target === 'email'
const mapping = (q: FormQuestion) => (q.target === 'field' ? t('formeditor.maps.field', { name: fieldName(q.field_id) }) : t(`formeditor.maps.${q.target}`))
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
function newKey(): string {
  const taken = new Set(form.value?.questions.map((q) => q.key))
  let key = ''
  do key = `q${Math.random().toString(36).slice(2, 8)}`
  while (taken.has(key))
  return key
}

function questionMenu(event: MouseEvent, q: FormQuestion, index: number) {
  if (!form.value) return
  const list = form.value.questions
  const items: ContextMenuItem[] = [
    { key: 'edit', label: t('formeditor.edit'), icon: 'edit', testid: 'form-question-edit' },
    ...(fixed(q) ? [] : [{ key: 'required', label: t('formeditor.required'), icon: 'check' as const, checked: q.required, testid: 'form-question-required' }]),
    { key: 'up', label: t('formeditor.moveUp'), icon: 'chevron-down' as const, disabled: index === 0 },
    { key: 'down', label: t('formeditor.moveDown'), icon: 'chevron-down' as const, disabled: index === list.length - 1 },
    ...(fixed(q) ? [] : [{ key: 'remove', label: t('formeditor.remove'), icon: 'trash' as const, danger: true, divider: true, testid: 'form-question-remove' }]),
  ]
  const button = event.currentTarget as HTMLElement
  const box = button.getBoundingClientRect()
  contextMenu.openAt(box.right, box.bottom + 4, items, (item) => {
    if (item.key === 'edit') editing.value = q.key
    if (item.key === 'required') updateQuestion(q.key, { required: !q.required })
    if (item.key === 'remove') setQuestions(list.filter((x) => x.key !== q.key))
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
    const key = newKey()
    setQuestions([...form.value.questions, { key, label, help: '', required: false, target, field_id: fieldId }])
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
      <header class="fm__head">
        <h2 class="fm__title">{{ t('formeditor.title') }}</h2>
        <VtBadge :tone="form.enabled ? 'success' : 'neutral'" dot>{{ t(form.enabled ? 'formeditor.badgeLive' : 'formeditor.badgePaused', { name: form.name }) }}</VtBadge>
        <span class="fm__spacer" />
        <VtToggle :model-value="form.enabled" :label="t('formeditor.accepting')" data-testid="form-enabled" @update:model-value="(v: boolean) => save({ enabled: v })" />
        <VtButton variant="secondary" size="sm" icon="link" :disabled="!form.url" data-testid="form-copy-link" @click="copyLink">{{ t('formeditor.copyLink') }}</VtButton>
        <a v-if="form.url" class="fm__preview" :href="form.url" target="_blank" rel="noopener noreferrer" data-testid="form-preview"><VtIcon name="eye" :size="16" />{{ t('formeditor.preview') }}</a>
      </header>

      <nav class="fm__list" :aria-label="t('formeditor.list')">
        <button v-for="f in forms" :key="f.id" type="button" class="fm__chip" :aria-pressed="f.id === form.id" @click="selectedId = f.id">
          {{ f.name }} <span class="fm__count">{{ t('formeditor.responses', { count: f.responses }) }}</span>
        </button>
        <VtButton variant="ghost" size="sm" icon="plus" data-testid="forms-new" @click="create">{{ t('formeditor.newForm') }}</VtButton>
      </nav>

      <div class="fm__grid">
        <div class="fm__card" data-testid="form-builder">
          <label class="fm__field">
            <span class="fm__over">{{ t('formeditor.name') }}</span>
            <VtInput :model-value="form.name" data-testid="form-name" @change="(e: Event) => save({ name: ((e.target as HTMLInputElement).value || form!.name).slice(0, 120) })" />
          </label>
          <label class="fm__field">
            <span class="fm__over">{{ t('formeditor.intro') }}</span>
            <VtTextarea :model-value="form.intro" :rows="2" :placeholder="t('formeditor.introPlaceholder')" @change="(e: Event) => save({ intro: (e.target as HTMLTextAreaElement).value.slice(0, 1000) })" />
          </label>

          <p class="fm__over">{{ t('formeditor.questions') }}</p>
          <ul class="fm__questions">
            <li v-for="(q, i) in form.questions" :key="q.key" class="fm__q" :data-testid="`form-question-${q.target}`">
              <div class="fm__qrow">
                <VtIcon :name="ICONS[q.target]" :size="14" class="fm__qicon" />
                <span class="fm__qtext">
                  <span class="fm__qlabel">{{ q.label }}<template v-if="q.required"> *</template></span>
                  <span class="fm__qmap">{{ mapping(q) }}</span>
                </span>
                <button type="button" class="fm__more" :aria-label="t('formeditor.questionMenu', { label: q.label })" aria-haspopup="menu" @click="questionMenu($event, q, i)"><VtIcon name="more" :size="14" /></button>
              </div>
              <div v-if="editing === q.key" class="fm__edit">
                <label class="fm__field">
                  <span class="fm__small">{{ t('formeditor.questionLabel') }}</span>
                  <VtInput :model-value="q.label" size="sm" data-testid="form-question-label" @change="(e: Event) => updateQuestion(q.key, { label: (e.target as HTMLInputElement).value.trim().slice(0, 200) || q.label })" />
                </label>
                <label class="fm__field">
                  <span class="fm__small">{{ t('formeditor.questionHelp') }}</span>
                  <VtInput :model-value="q.help" size="sm" @change="(e: Event) => updateQuestion(q.key, { help: (e.target as HTMLInputElement).value.slice(0, 300) })" />
                </label>
                <VtButton variant="ghost" size="sm" @click="editing = null">{{ t('formeditor.done') }}</VtButton>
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
          <VtButton variant="ghost" size="sm" icon="trash" class="fm__delete" data-testid="form-delete" @click="remove">{{ t('formeditor.delete') }}</VtButton>
        </div>
      </div>
    </template>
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
.fm__list {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
}
.fm__chip {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-2);
  min-height: var(--vt-space-8);
  padding: 0 var(--vt-space-3);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-full);
  background: var(--vt-surface-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s-medium);
  cursor: pointer;
}
.fm__chip[aria-pressed='true'] {
  border-color: var(--vt-accent-line);
  background: var(--vt-accent-soft);
  color: var(--vt-text-primary);
}
.fm__count {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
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
.fm__edit {
  display: grid;
  gap: var(--vt-space-2);
  padding: 0 var(--vt-space-3) var(--vt-space-3);
}
.fm__edit > :last-child {
  justify-self: end;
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
.fm__delete {
  justify-self: start;
}
</style>
