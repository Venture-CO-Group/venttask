<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import { VtButton, VtIcon, VtInput, VtSelect, VtTabs, VtToggle, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import AppShell from '@/layouts/AppShell.vue'
import { useUndo } from '@/composables/useUndo'
import FieldsEditor from '@/fields/FieldsEditor.vue'
import IconColourButton from '@/projects/mark/IconColourButton.vue'
import CardDefaultsSettings from '@/project/CardDefaultsSettings.vue'
import AutomationsPanel from '@/project/automations/AutomationsPanel.vue'
import { sidebarChanged } from '@/sidebar/api'
import { projectSettingsApi, type ProjectInvitation, type ProjectMember, type SettingsSection } from '@/project/settingsApi'
import type { ProjectSummary } from '@/project/types'
import type { ShellProps, WorkspaceItem } from '@/shell'

/**
 * Project settings (spec 5.2, Figma 115:5565 / 115:5864 / 115:6271): general (saved as you go),
 * members and their project roles, sections (done column, WIP limit), archive and delete. Every
 * change shows at once and jumps back with a toast if the server refuses; removals are undoable.
 */
const props = defineProps<{ workspace: WorkspaceItem; project: ProjectSummary }>()
const { t, locale } = useI18n()
const { toast } = useToast()
const undo = useUndo()
const api = computed(() => projectSettingsApi(props.workspace.slug, props.project.id))
const page = usePage()
const otherProjects = computed(() => ((page.props as { shell?: ShellProps }).shell?.projects ?? []).map((p) => ({ id: p.id, name: p.name })))

const tab = ref('general')
const tabs = computed(() => ['general', 'members', 'sections', 'automations', 'danger'].map((id) => ({ id, label: t(`projectSettings.tabs.${id}`) })))
const project = ref<ProjectSummary>({ ...props.project })
// What the server last confirmed (its version is the If-Match of the next save).
let server: ProjectSummary = { ...props.project }
const saved = ref(false)

// Saves run one after another: each needs the version the previous one produced (If-Match), so two
// quick changes never refuse each other.
let queue: Promise<void> = Promise.resolve()
function save(changes: Partial<ProjectSummary> & { archived?: boolean }): Promise<void> {
  const shown = { ...project.value }
  project.value = { ...project.value, ...changes }
  saved.value = false
  queue = queue.then(async () => {
    try {
      const fresh = (await api.value.update(server.version, changes)).data
      server = fresh
      project.value = { ...project.value, version: fresh.version, archived: fresh.archived }
      saved.value = true
    } catch (error) {
      const conflict = error instanceof HttpError && error.status === 409
      toast({ variant: 'error', title: conflict ? t('projectSettings.conflict') : t('toast.saveFailed') })
      try {
        server = conflict ? (await api.value.project()).data : server
      } catch {
        // keep what we had; the next save will tell
      }
      project.value = conflict ? { ...server } : { ...shown, version: server.version }
    }
  })
  return queue
}
const views = computed(() => ['list', 'board', 'calendar'].map((v) => ({ value: v, label: t(`project.views.${v}`) })))
// Closing review (security #3): a copy of a private project offers only "Private" (the API refuses the other).
const visibilities = computed(() => (project.value.stays_private ? ['private'] : ['workspace', 'private']).map((v) => ({ value: v, label: t(`projectSettings.visibility.${v}`, { workspace: props.workspace.name }) })))
const joinRoles = computed(() => ['editor', 'commenter', 'viewer'].map((r) => ({ value: r, label: t(`members.projectRole.${r}`) })))
const projectRoles = computed(() => ['admin', 'editor', 'commenter', 'viewer'].map((r) => ({ value: r, label: t(`members.projectRole.${r}`) })))

// ---- members ------------------------------------------------------------------------------------
const members = ref<ProjectMember[] | null>(null)
const pending = ref<ProjectInvitation[]>([])
const people = ref<{ sub: string; name: string; role: string }[]>([])
const who = ref('')
const addRole = ref('editor')
async function loadMembers() {
  try {
    const res = await api.value.members()
    members.value = res.data
    pending.value = res.invitations
    people.value = (await api.value.workspaceMembers()).data
  } catch {
    toast({ variant: 'error', title: t('projectSettings.members.loadFailed') })
  }
}
const candidates = computed(() => {
  const inside = new Set((members.value ?? []).map((m) => m.sub))
  const needle = who.value.trim().toLocaleLowerCase(locale.value)
  return people.value.filter((p) => !inside.has(p.sub) && p.role !== 'owner' && p.role !== 'admin' && needle !== '' && p.name.toLocaleLowerCase(locale.value).includes(needle)).slice(0, 6)
})
const isEmail = computed(() => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(who.value.trim()))
async function add(sub: string) {
  try {
    await api.value.setMember(sub, addRole.value)
    who.value = ''
    await loadMembers()
  } catch {
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}
async function inviteGuest() {
  try {
    await api.value.inviteGuest(who.value.trim(), addRole.value === 'admin' ? 'editor' : addRole.value)
    toast({ variant: 'success', title: t('projectSettings.members.invited', { email: who.value.trim() }) })
    who.value = ''
    await loadMembers()
  } catch {
    toast({ variant: 'error', title: t('members.invite.failed') })
  }
}
async function setRole(member: ProjectMember, role: string) {
  const before = member.role
  member.role = role as ProjectMember['role']
  try {
    await api.value.setMember(member.sub, role)
  } catch {
    member.role = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}
async function removeMember(member: ProjectMember) {
  const before = members.value
  members.value = (members.value ?? []).filter((m) => m.sub !== member.sub)
  try {
    const res = await api.value.removeMember(member.sub)
    undo.offer({ token: res.undo_token, title: t('projectSettings.members.removed', { name: member.name }), onUndone: loadMembers })
  } catch {
    members.value = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}
const dates = computed(() => new Intl.DateTimeFormat(locale.value, { month: 'short', day: 'numeric' }))

// ---- sections -----------------------------------------------------------------------------------
const sections = ref<SettingsSection[] | null>(null)
const newSection = ref('')
async function loadSections() {
  try {
    sections.value = (await api.value.sections()).sections
  } catch {
    toast({ variant: 'error', title: t('projectSettings.sections.loadFailed') })
  }
}
async function updateSection(section: SettingsSection, changes: Partial<SettingsSection>) {
  const before = { ...section }
  Object.assign(section, changes)
  try {
    Object.assign(section, (await api.value.updateSection(section.id, changes)).data)
  } catch {
    Object.assign(section, before)
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}
async function addSection() {
  const name = newSection.value.trim()
  if (name === '') return
  newSection.value = ''
  try {
    sections.value = [...(sections.value ?? []), (await api.value.createSection(name)).data]
  } catch {
    newSection.value = name
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}
async function deleteSection(section: SettingsSection) {
  const before = sections.value
  sections.value = (sections.value ?? []).filter((s) => s.id !== section.id)
  try {
    const res = await api.value.deleteSection(section.id)
    undo.offer({ token: res.undo_token, title: t('projectSettings.sections.deleted', { name: section.name }), onUndone: loadSections })
  } catch {
    sections.value = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}

// ---- danger zone --------------------------------------------------------------------------------
async function deleteProject() {
  try {
    const res = await api.value.remove()
    undo.offer({ token: res.undo_token, title: t('projectSettings.danger.deleted', { name: project.value.name }), onUndone: () => router.visit(`/w/${props.workspace.slug}/p/${props.project.id}/settings`) })
    router.visit(`/w/${props.workspace.slug}`)
  } catch {
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}

onMounted(() => {
  void loadMembers()
  void loadSections()
})
</script>

<template>
  <Head :title="t('projectSettings.title', { name: project.name })" />
  <AppShell :workspace="workspace" :title="t('projectSettings.title', { name: project.name })" :active-project="project.id">
    <header class="ps__head">
      <div>
        <p class="ps__overline">{{ t('projectSettings.overline') }}</p>
        <h2 class="ps__title">{{ project.name }}</h2>
        <p class="ps__sub">{{ t('projectSettings.youAreAdmin') }}</p>
      </div>
      <Link :href="`/w/${workspace.slug}/p/${project.id}`" class="ps__back"><VtIcon name="chevron-right" :size="16" />{{ t('projectSettings.back') }}</Link>
    </header>
    <VtTabs v-model="tab" :tabs="tabs" :label="t('projectSettings.overline')" />

    <section v-if="tab === 'general'" class="ps__grid">
      <div class="card">
        <div class="card__row">
          <label class="field"><span>{{ t('projectSettings.general.name') }}</span>
            <VtInput :model-value="project.name" @change="(e: Event) => { const v = (e.target as HTMLInputElement).value.trim(); if (v && v !== project.name) save({ name: v }) }" />
          </label>
          <label class="field"><span>{{ t('projectSettings.general.defaultView') }}</span>
            <VtSelect :model-value="project.default_view" :options="views" @update:model-value="(v) => save({ default_view: String(v) })" />
          </label>
        </div>
        <div class="field">
          <span>{{ t('projectSettings.general.icon') }}</span>
          <IconColourButton :icon="project.icon" :color="project.color" @update:icon="(v) => save({ icon: v }).then(sidebarChanged)" @update:color="(v) => save({ color: v }).then(sidebarChanged)" />
        </div>
        <label class="field"><span>{{ t('projectSettings.general.description') }}</span>
          <VtInput :model-value="project.description ?? ''" @change="(e: Event) => save({ description: (e.target as HTMLInputElement).value.trim() || null })" />
        </label>
        <div class="card__row">
          <label class="field"><span>{{ t('projectSettings.general.visibility') }}</span>
            <VtSelect :model-value="project.visibility" :options="visibilities" @update:model-value="(v) => save({ visibility: v as 'workspace' | 'private' })" />
            <span v-if="project.stays_private" class="ps__hint" data-testid="visibility-copy-private">{{ t('projectSettings.general.visibilityCopy') }}</span>
          </label>
          <label class="field"><span>{{ t('projectSettings.general.joinRole') }}</span>
            <VtSelect :model-value="project.member_default_role ?? 'editor'" :options="joinRoles" @update:model-value="(v) => save({ member_default_role: v as 'editor' })" />
          </label>
        </div>
        <!-- M6.3 N6 (dev note 2): the weekly "post a status update" reminder to this project's admins. -->
        <div class="field ps__switch">
          <div>
            <span>{{ t('projectSettings.general.statusReminders') }}</span>
            <p class="ps__hint">{{ t('projectSettings.general.statusRemindersHint') }}</p>
          </div>
          <VtToggle :model-value="project.status_reminders !== false" :label="t('projectSettings.general.statusReminders')" data-testid="status-reminders" @update:model-value="(v: boolean) => save({ status_reminders: v })" />
        </div>
      </div>
      <!-- M6.10 (Figma 154:25786): the card appearance default for everyone in the project. -->
      <div class="card">
        <CardDefaultsSettings :slug="workspace.slug" :project-id="project.id" :defaults="project.card_defaults" @save="(card) => save({ card_defaults: card })" />
      </div>
      <p class="ps__saved" aria-live="polite">{{ saved ? t('projectSettings.general.saved') : t('projectSettings.general.autosave') }}</p>
    </section>

    <section v-else-if="tab === 'members'" class="ps__stack">
      <div class="add">
        <label class="field add__who"><span>{{ t('projectSettings.members.add') }}</span>
          <VtInput v-model="who" icon="search" :placeholder="t('projectSettings.members.addPlaceholder')" />
        </label>
        <VtSelect v-model="addRole" :options="projectRoles" :aria-label="t('members.invite.projectRole')" />
        <VtButton v-if="isEmail" variant="primary" icon="send" @click="inviteGuest">{{ t('projectSettings.members.inviteGuest') }}</VtButton>
      </div>
      <ul v-if="candidates.length > 0" class="cands" :aria-label="t('projectSettings.members.add')">
        <li v-for="c in candidates" :key="c.sub"><button type="button" class="cand" @click="add(c.sub)"><VtIcon name="plus" :size="14" />{{ c.name }}</button></li>
      </ul>
      <div class="tbl" role="table" :aria-label="t('projectSettings.tabs.members')">
        <div class="tbl__row tbl__row--head" role="row">
          <span role="columnheader">{{ t('projectSettings.members.member') }}</span>
          <span role="columnheader" class="tbl__opt">{{ t('projectSettings.members.workspaceRole') }}</span>
          <span role="columnheader">{{ t('projectSettings.members.projectRole') }}</span>
          <span role="columnheader" class="tbl__opt">{{ t('projectSettings.members.added') }}</span>
          <span role="columnheader"><span class="sr">{{ t('members.columns.actions') }}</span></span>
        </div>
        <div v-for="m in members ?? []" :key="m.sub" class="tbl__row" role="row">
          <span role="cell" class="who"><span class="who__name">{{ m.name }}</span><span class="who__mail">{{ m.email }}</span></span>
          <span role="cell" class="tbl__opt"><span class="pill">{{ t(`members.role.${m.workspace_role}`) }}</span></span>
          <span role="cell">
            <span v-if="m.locked" class="locked"><VtIcon name="lock" :size="12" />{{ t('members.projectRole.admin') }}</span>
            <VtSelect v-else :model-value="m.role" :options="projectRoles" size="sm" :aria-label="t('members.roleOf', { name: m.name })" @update:model-value="(v) => setRole(m, String(v))" />
          </span>
          <span role="cell" class="tbl__opt muted">{{ m.added_at ? dates.format(new Date(m.added_at)) : '—' }}</span>
          <span role="cell" class="end">
            <VtButton v-if="!m.locked" variant="ghost" size="sm" icon="x" :aria-label="t('projectSettings.members.remove', { name: m.name })" @click="removeMember(m)">{{ t('projectSettings.members.removeShort') }}</VtButton>
          </span>
        </div>
        <div v-for="inv in pending" :key="inv.id" class="tbl__row" role="row">
          <span role="cell" class="who"><span class="who__name">{{ inv.email }}</span><span class="who__mail">{{ t('projectSettings.members.pending') }}</span></span>
          <span role="cell" class="tbl__opt"><span class="pill">{{ t(`members.role.${inv.role}`) }}</span></span>
          <span role="cell" class="muted">{{ t(`members.projectRole.${inv.project_role}`) }}</span>
          <span role="cell" class="tbl__opt muted">—</span>
          <span role="cell"></span>
        </div>
      </div>
      <dl class="legend">
        <div v-for="r in ['admin', 'editor', 'commenter', 'viewer']" :key="r"><dt>{{ t(`members.projectRole.${r}`) }}</dt><dd>{{ t(`projectSettings.members.can.${r}`) }}</dd></div>
      </dl>
    </section>

    <section v-else-if="tab === 'sections'" class="ps__stack">
      <FieldsEditor :slug="workspace.slug" :project-id="project.id" :projects="otherProjects" />
      <div class="tbl" role="table" :aria-label="t('projectSettings.tabs.sections')">
        <div class="tbl__row tbl__row--sec tbl__row--head" role="row">
          <span role="columnheader">{{ t('projectSettings.sections.name') }}</span>
          <span role="columnheader">{{ t('projectSettings.sections.done') }}</span>
          <span role="columnheader">{{ t('projectSettings.sections.wip') }}</span>
          <span role="columnheader"><span class="sr">{{ t('members.columns.actions') }}</span></span>
        </div>
        <div v-for="s in sections ?? []" :key="s.id" class="tbl__row tbl__row--sec" role="row">
          <span role="cell"><VtInput :model-value="s.name" size="sm" :aria-label="t('projectSettings.sections.name')" @change="(e: Event) => { const v = (e.target as HTMLInputElement).value.trim(); if (v && v !== s.name) updateSection(s, { name: v }) }" /></span>
          <span role="cell"><VtToggle :model-value="s.is_done_column" :label="t('projectSettings.sections.doneOf', { name: s.name })" @update:model-value="(v) => updateSection(s, { is_done_column: v })" /></span>
          <span role="cell"><VtInput :model-value="s.wip_limit ?? ''" type="number" size="sm" :placeholder="t('projectSettings.sections.noLimit')" :aria-label="t('projectSettings.sections.wipOf', { name: s.name })" @change="(e: Event) => { const v = (e.target as HTMLInputElement).value; updateSection(s, { wip_limit: v === '' ? null : Math.max(1, Math.min(999, Number(v))) }) }" /></span>
          <span role="cell" class="end"><VtButton variant="ghost" size="sm" icon="x" :aria-label="t('projectSettings.sections.delete', { name: s.name })" @click="deleteSection(s)">{{ t('projectSettings.members.removeShort') }}</VtButton></span>
        </div>
      </div>
      <form class="add" @submit.prevent="addSection">
        <VtInput v-model="newSection" :placeholder="t('project.addSection')" :aria-label="t('project.addSection')" />
        <VtButton type="submit" variant="secondary" icon="plus">{{ t('project.addSection') }}</VtButton>
      </form>
    </section>

    <!-- M7.8 (ADR-0022, Figma 175:27535): the project's automation rules. -->
    <section v-else-if="tab === 'automations'" class="ps__stack">
      <AutomationsPanel :slug="workspace.slug" :project-id="project.id" />
    </section>

    <section v-else class="danger" :aria-label="t('projectSettings.tabs.danger')">
      <div class="danger__row">
        <div><h3 class="danger__title">{{ project.archived ? t('projectSettings.danger.restore') : t('projectSettings.danger.archive') }}</h3><p class="danger__text">{{ t('projectSettings.danger.archiveText') }}</p></div>
        <VtButton variant="secondary" icon="archive" @click="save({ archived: !project.archived })">{{ project.archived ? t('projectSettings.danger.restoreButton') : t('projectSettings.danger.archiveButton') }}</VtButton>
      </div>
      <div class="danger__row">
        <div><h3 class="danger__title">{{ t('projectSettings.danger.delete') }}</h3><p class="danger__text">{{ t('projectSettings.danger.deleteText') }}</p></div>
        <VtButton variant="danger" icon="trash" @click="deleteProject">{{ t('projectSettings.danger.deleteButton') }}</VtButton>
      </div>
    </section>
  </AppShell>
</template>

<style scoped>
.ps__head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--vt-space-4);
}
.ps__overline {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  text-transform: uppercase;
}
.ps__title {
  margin: var(--vt-space-1) 0;
  font: var(--vt-type-heading-h2-size) / 1.2 var(--vt-font-display);
}
.ps__sub,
.ps__saved,
.muted {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.ps__back {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-1);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
  text-decoration: none;
}
.ps__grid,
.ps__stack {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--vt-space-4);
}
.card,
.danger {
  display: grid;
  gap: var(--vt-space-3);
  padding: var(--vt-space-4);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
}
.danger {
  border-color: var(--vt-status-danger);
}
.card__row {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: var(--vt-space-3);
}
.field {
  display: grid;
  gap: var(--vt-space-1);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.add {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-end;
  gap: var(--vt-space-2);
}
.add__who {
  flex: 1;
  min-width: calc(var(--vt-space-14) * 4);
}
.cands {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
  margin: 0;
  padding: 0;
  list-style: none;
}
.cand {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-1);
  padding: var(--vt-space-1) var(--vt-space-3);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-full);
  background: var(--vt-surface-2);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
  cursor: pointer;
}
.tbl {
  overflow: hidden;
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
}
.tbl__row {
  display: grid;
  grid-template-columns: minmax(0, 2fr) minmax(0, 1fr) minmax(0, 1.4fr) minmax(0, 0.8fr) auto;
  align-items: center;
  gap: var(--vt-space-3);
  padding: var(--vt-space-2) var(--vt-space-4);
  border-bottom: 1px solid var(--vt-border-subtle);
}
.tbl__row--sec {
  grid-template-columns: minmax(0, 2fr) minmax(0, 1fr) minmax(0, 1fr) auto;
}
.tbl__row:last-child {
  border-bottom: 0;
}
.tbl__row--head {
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  text-transform: uppercase;
}
.who {
  display: grid;
  min-width: 0;
}
.who__name {
  overflow: hidden;
  font: var(--vt-type-body-s-medium);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.who__mail {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.pill {
  padding: 0 var(--vt-space-2);
  border-radius: var(--vt-radius-full);
  background: var(--vt-surface-3);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.locked {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-1);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.end {
  display: flex;
  justify-content: flex-end;
}
.legend {
  display: grid;
  grid-template-columns: repeat(4, 1fr);
  gap: var(--vt-space-3);
  margin: 0;
}
.legend dt {
  font: var(--vt-type-body-s-medium);
}
.legend dd {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.danger__row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--vt-space-4);
}
.danger__title {
  margin: 0;
  font: var(--vt-type-body-s-medium);
}
.danger__text {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip: rect(0 0 0 0);
}
@media (max-width: 1023.98px) {
  .card__row,
  .legend {
    grid-template-columns: 1fr;
  }
  .tbl__opt {
    display: none;
  }
  .tbl__row {
    grid-template-columns: minmax(0, 2fr) minmax(0, 1.4fr) auto;
  }
}
.ps__switch {
  display: flex;
  flex-direction: row;
  align-items: center;
  justify-content: space-between;
  gap: var(--vt-space-3);
}
.ps__hint {
  margin: var(--vt-space-1) 0 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
</style>
