<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import { VtButton, VtIcon, VtInput, VtModal, useToast, type VtIconName } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { useUndo } from '@/composables/useUndo'
import { useMediaQuery } from '@/composables/useMediaQuery'
import { todayIn } from '@/project/dates'
import type { WorkspaceItem } from '@/shell'
import { filterTemplates, templatesApi, type GallerySource, type TemplateCard } from '@/templates/api'
import { newProjectDialog } from '@/templates/dialogs'
import IconColourButton from '@/projects/mark/IconColourButton.vue'
import { sidebarApi, sidebarChanged } from './api'

/**
 * New project (M6.1 U6; M6.5 T6 — Figma 143:22798 + dev notes): a blank project (name, icon), or a
 * template from the gallery — the workspace's, mine, or a Venture starter (shipped, in five
 * languages). Hover or focus on a card previews its sections and first tasks; the start date maps
 * the template's day offsets. Using a template is one server Action with an Undo (the new project
 * goes to the trash). On a phone the dialog is a full-screen sheet with the sources in a row.
 */
const props = defineProps<{ workspace: WorkspaceItem; timeZone?: string }>()
const { t } = useI18n()
const { toast } = useToast()
const undo = useUndo()
const isPhone = useMediaQuery('(max-width: 767.98px)')

type Source = 'blank' | GallerySource
const source = ref<Source>('all')
const name = ref('')
const icon = ref<string | null>(null)
const color = ref<string | null>(null)
const busy = ref(false)
const query = ref('')
const cards = ref<TemplateCard[]>([])
const loaded = ref(false)
const selected = ref<string | null>(null)
const startOn = ref('')

const STARTER_HUES: Record<string, string> = { 'starter:kanban': 'task', 'starter:weekly': 'mail', 'starter:client': 'sso', 'starter:grant': 'pay' }
const APP_HUES = ['hub', 'pay', 'sso', 'sec', 'mail', 'cookie', 'vault', 'sign', 'support', 'url', 'docs', 'studio', 'pass', 'os', 'post', 'engh', 'task']
const hue = (card: TemplateCard) => `var(--vt-app-${STARTER_HUES[card.id] ?? (card.color && APP_HUES.includes(card.color) ? card.color : 'task')})`

watch(
  () => newProjectDialog.open,
  async (open) => {
    if (!open) return
    name.value = ''
    icon.value = null
    color.value = null
    query.value = ''
    startOn.value = todayIn(props.timeZone)
    source.value = props.workspace.role === 'guest' ? 'blank' : 'all'
    if (props.workspace.role === 'guest') return
    try {
      const { data, starters } = await templatesApi(props.workspace.slug).list('project')
      cards.value = [...data, ...starters]
      loaded.value = true
      selected.value = cards.value[0]?.id ?? null
    } catch {
      cards.value = []
      toast({ variant: 'error', title: t('templates.gallery.loadFailed') })
    }
  },
  { immediate: true },
)

const sources = computed<{ key: Source; label: string; icon: VtIconName }[]>(() => [
  { key: 'blank', label: t('templates.gallery.blank'), icon: 'plus' },
  { key: 'all', label: t('templates.gallery.all'), icon: 'layers' },
  { key: 'workspace', label: props.workspace.name, icon: 'users' },
  { key: 'mine', label: t('templates.gallery.mine'), icon: 'user' },
  { key: 'starters', label: t('templates.gallery.starters'), icon: 'star' },
])
const visible = computed(() => (source.value === 'blank' ? [] : filterTemplates(cards.value, source.value, query.value)))
watch(visible, (list) => {
  if (!list.some((c) => c.id === selected.value)) selected.value = list[0]?.id ?? null
})
const chosen = computed(() => cards.value.find((c) => c.id === selected.value) ?? null)
const ownerOf = (card: TemplateCard) => (card.scope === 'starter' ? t('templates.gallery.starters') : card.scope === 'personal' ? t('templates.gallery.mine') : props.workspace.name)
const meta = (card: TemplateCard) => card.description || [t('templates.gallery.tasks', { count: card.tasks + card.subtasks }), t('templates.gallery.sections', { count: card.sections })].join(' · ')

function close() {
  newProjectDialog.open = false
}

/** "New project in folder" (M6.10): the new project goes into that folder (owners / admins only). */
async function intoFolder(projectId: string) {
  const folderId = newProjectDialog.folderId
  if (!folderId) return
  try {
    await sidebarApi(props.workspace.slug).updateProject(projectId, { folder_id: folderId })
    sidebarChanged()
  } catch {
    toast({ variant: 'error', title: t('toast.saveFailed') }) // the project is made; only the folder failed
  }
}
async function createBlank() {
  const value = name.value.trim()
  if (value === '' || busy.value) return
  busy.value = true
  try {
    const api = sidebarApi(props.workspace.slug)
    const { data } = await api.createProject(value, icon.value, color.value)
    await intoFolder(data.id)
    close()
    router.visit(`/w/${props.workspace.slug}/p/${data.id}`)
  } catch {
    toast({ variant: 'error', title: t('projectsPage.createFailed') })
  } finally {
    busy.value = false
  }
}

async function applyTemplate() {
  const card = chosen.value
  if (!card || busy.value) return
  busy.value = true
  try {
    const res = await templatesApi(props.workspace.slug).newProject({ template: card.id, start_on: startOn.value || null })
    await intoFolder(res.data.id)
    close()
    sidebarChanged()
    undo.offer({
      token: res.undo_token,
      title: t('templates.gallery.created', { name: card.name }),
      onUndone: () => {
        sidebarChanged()
        router.visit(`/w/${props.workspace.slug}`)
      },
    })
    router.visit(`/w/${props.workspace.slug}/p/${res.data.id}`)
  } catch {
    toast({ variant: 'error', title: t('templates.gallery.failed') })
  } finally {
    busy.value = false
  }
}

function onCardKey(event: KeyboardEvent, index: number) {
  const step = event.key === 'ArrowRight' || event.key === 'ArrowDown' ? 1 : event.key === 'ArrowLeft' || event.key === 'ArrowUp' ? -1 : 0
  if (step === 0) return
  event.preventDefault()
  const next = (index + step + visible.value.length) % visible.value.length
  selected.value = visible.value[next]?.id ?? null
  const group = (event.currentTarget as HTMLElement).parentElement
  ;(group?.children[next] as HTMLElement | undefined)?.focus()
}
</script>

<template>
  <VtModal :open="newProjectDialog.open" :title="t('templates.gallery.title')" :close-label="t('shell.dismiss')" @update:open="(v: boolean) => !v && close()">
    <div class="np" :class="{ 'is-phone': isPhone }" data-testid="new-project">
      <nav class="np__nav" :aria-label="t('templates.gallery.sources')">
        <h2 class="np__title">{{ t('templates.gallery.title') }}</h2>
        <button
          v-for="s in sources"
          :key="s.key"
          type="button"
          class="np__source"
          :aria-pressed="source === s.key"
          :disabled="s.key !== 'blank' && workspace.role === 'guest'"
          :data-testid="`new-project-source-${s.key}`"
          @click="source = s.key"
        >
          <VtIcon :name="s.icon" :size="16" />
          <span>{{ s.label }}</span>
        </button>
      </nav>

      <form v-if="source === 'blank'" class="np__pane np__blank" @submit.prevent="createBlank">
        <label class="np__field"
          ><span>{{ t('projectsPage.name') }}</span>
          <VtInput v-model="name" autofocus maxlength="120" data-testid="new-project-name" />
        </label>
        <div class="np__field">
          <span>{{ t('projectSettings.general.icon') }}</span>
          <IconColourButton :icon="icon" :color="color" @update:icon="(v) => (icon = v)" @update:color="(v) => (color = v)" />
        </div>
        <div class="np__actions">
          <VtButton variant="ghost" @click="close">{{ t('actions.cancel') }}</VtButton>
          <VtButton type="submit" :loading="busy" :disabled="name.trim() === ''" data-testid="new-project-create">{{ t('projectsPage.create') }}</VtButton>
        </div>
      </form>

      <section v-else class="np__pane" :aria-label="sources.find((s) => s.key === source)?.label">
        <label class="np__search">
          <VtIcon name="search" :size="14" />
          <input v-model="query" type="search" class="np__query" :placeholder="t('templates.gallery.search')" :aria-label="t('templates.gallery.search')" data-testid="template-search" />
        </label>
        <div v-if="visible.length" class="np__grid" role="radiogroup" :aria-label="t('templates.gallery.all')">
          <button
            v-for="(card, i) in visible"
            :key="card.id"
            type="button"
            role="radio"
            class="np__card"
            :aria-checked="selected === card.id"
            :tabindex="selected === card.id ? 0 : -1"
            :data-testid="`template-card-${card.id}`"
            @click="selected = card.id"
            @dblclick="applyTemplate"
            @keydown="onCardKey($event, i)"
          >
            <span class="np__thumb" :style="{ '--hue': hue(card) }">
              <span class="np__bar" aria-hidden="true" />
              <span class="np__preview" data-testid="template-preview">
                <span v-if="card.preview.sections.length" class="np__ptitle">{{ t('templates.gallery.previewSections') }}</span>
                <span v-if="card.preview.sections.length" class="np__pline">{{ card.preview.sections.join(' · ') }}</span>
                <span v-if="card.preview.tasks.length" class="np__ptitle">{{ t('templates.gallery.previewTasks') }}</span>
                <span v-for="task in card.preview.tasks.slice(0, 3)" :key="task" class="np__pline">{{ task }}</span>
              </span>
            </span>
            <span class="np__name">{{ card.name }}</span>
            <span class="np__meta">{{ meta(card) }}</span>
            <span class="np__owner">{{ ownerOf(card) }}</span>
          </button>
        </div>
        <p v-else-if="loaded" class="np__empty" data-testid="template-empty">{{ query.trim() ? t('templates.gallery.empty') : t('templates.gallery.noTemplates') }}</p>
        <div class="np__footer">
          <label class="np__date"
            ><span>{{ t('templates.gallery.startDate') }}</span>
            <VtInput v-model="startOn" type="date" data-testid="template-start" />
          </label>
          <span class="np__spacer" />
          <VtButton variant="ghost" @click="close">{{ t('actions.cancel') }}</VtButton>
          <VtButton :loading="busy" :disabled="!chosen" data-testid="template-use" @click="applyTemplate">{{ t('templates.gallery.use') }}</VtButton>
        </div>
      </section>
    </div>
  </VtModal>
</template>

<style scoped>
/* The dialog's own header is replaced by the left column's title (the modal title still names it). */
:global(.vt-modal__panel:has(.np)) {
  max-width: calc(var(--vt-space-14) * 19.3);
  overflow: hidden;
}
:global(.vt-modal__panel:has(.np) > .vt-modal__header) {
  display: none;
}
:global(.vt-modal__panel:has(.np) > .vt-modal__body) {
  padding: 0;
}
:global(.vt-modal__panel:has(.np.is-phone)) {
  max-width: none;
  height: 100vh;
  max-height: none;
  border-radius: 0;
}
:global(.vt-modal:has(.np.is-phone)) {
  padding: 0;
}
.np {
  box-sizing: border-box;
  display: grid;
  grid-template-columns: calc(var(--vt-space-14) * 3.93) minmax(0, 1fr);
  min-height: min(calc(var(--vt-space-14) * 11.4), calc(100vh - var(--vt-space-12)));
}
.np.is-phone {
  grid-template-columns: minmax(0, 1fr);
  grid-template-rows: auto minmax(0, 1fr);
  height: 100vh;
}
.np__nav {
  display: flex;
  flex-direction: column;
  gap: calc(var(--vt-space-1) / 2);
  padding: var(--vt-space-6) var(--vt-space-3);
  background: var(--vt-bg-raised);
}
.np.is-phone .np__nav {
  flex-direction: row;
  flex-wrap: wrap;
  padding: var(--vt-space-4);
}
.np__title {
  margin: 0 0 var(--vt-space-3);
  padding: 0 var(--vt-space-3);
  color: var(--vt-text-primary);
  font: var(--vt-type-heading-h2);
}
.np.is-phone .np__title {
  flex-basis: 100%;
}
.np__source {
  all: unset;
  box-sizing: border-box;
  display: flex;
  align-items: center;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  min-height: calc(var(--vt-space-8) + var(--vt-space-1));
  padding: 0 var(--vt-space-3);
  border-radius: var(--vt-radius-md);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s-medium);
  cursor: pointer;
}
.np__source span {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.np__source:hover,
.np__source[aria-pressed='true'] {
  background: var(--vt-surface-hover);
  color: var(--vt-text-primary);
}
.np__source:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: -2px;
}
.np__source:disabled {
  cursor: default;
  opacity: 0.5;
}
.np__pane {
  box-sizing: border-box;
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-4);
  min-width: 0;
  padding: var(--vt-space-6);
  overflow-y: auto;
}
.np__blank {
  max-width: calc(var(--vt-space-14) * 9);
}
.np__field {
  display: grid;
  gap: var(--vt-space-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s-medium);
}
.np__actions {
  display: flex;
  justify-content: flex-end;
  gap: var(--vt-space-2);
}
.np__search {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  padding: var(--vt-space-2) var(--vt-space-3);
  border: 1px solid var(--vt-border);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
  color: var(--vt-text-secondary);
}
.np__query {
  all: unset;
  flex: 1;
  min-width: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
}
.np__query::placeholder {
  color: var(--vt-text-secondary);
}
.np__search:focus-within {
  border-color: var(--vt-accent);
}
.np__grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(calc(var(--vt-space-14) * 4.5), 1fr));
  gap: calc(var(--vt-space-3) + var(--vt-space-1) / 2);
}
.np__card {
  all: unset;
  box-sizing: border-box;
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-2);
  padding: var(--vt-space-3);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-bg-raised);
  cursor: pointer;
}
.np__card[aria-checked='true'] {
  border: 2px solid var(--vt-accent);
  padding: calc(var(--vt-space-3) - 1px);
}
.np__card:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.np__thumb {
  position: relative;
  display: block;
  box-sizing: border-box;
  min-height: calc(var(--vt-space-14) * 1.6);
  padding: var(--vt-space-3);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
  overflow: hidden;
}
.np__bar {
  display: block;
  width: calc(var(--vt-space-14) * 1.07);
  height: calc(var(--vt-space-1) * 1.5);
  border-radius: var(--vt-radius-full);
  background: var(--hue);
}
/* Hover / focus (and the chosen card): the sections and the first tasks instead of the bars (dev note 1). */
.np__preview {
  display: none;
  flex-direction: column;
  gap: calc(var(--vt-space-1) / 2);
  margin-top: var(--vt-space-2);
}
.np__card:hover .np__preview,
.np__card:focus-visible .np__preview,
.np__card[aria-checked='true'] .np__preview {
  display: flex;
}
.np__ptitle {
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  text-transform: uppercase;
}
.np__pline {
  overflow: hidden;
  color: var(--vt-text-primary);
  font: var(--vt-type-caption);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.np__name {
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
}
.np__meta {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.np__owner {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.np__empty {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.np__footer {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
  margin-top: auto;
}
.np__date {
  display: flex;
  white-space: nowrap;
  align-items: center;
  gap: var(--vt-space-2);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
}
.np__spacer {
  flex: 1;
}
</style>
