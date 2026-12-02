<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { Head, Link } from '@inertiajs/vue3'
import { VtButton, VtIcon, VtToggle, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { publicBoardSettingsApi, type PublicBoardSettings } from '@/boardlink/api'
import AppShell from '@/layouts/AppShell.vue'
import SettingsNav from '@/settings/SettingsNav.vue'
import DeleteWorkspaceDialog from '@/settings/DeleteWorkspaceDialog.vue'
import type { WorkspaceItem } from '@/shell'

/**
 * Settings · General (Figma 116:8766): what the workspace is — its name, mirrored from
 * its ventSSO organisation — and, for the owner only, the Danger zone card at the bottom
 * (M6.12: "Delete workspace…", 30-day export window, then erased). Others do not see the card at all.
 */
const props = defineProps<{ workspace: WorkspaceItem; retentionDays: number }>()
const { t } = useI18n()
const isOwner = computed(() => props.workspace.role === 'owner')
const confirming = ref(false)

// M7.9 (Figma 167:26634, 177:27987): "Allow public board links" — owners and admins switch it (off:
// every existing link answers 404 at once); members read it. Optimistic, jumps back with a toast.
const { toast } = useToast()
const boards = ref<PublicBoardSettings | null>(null)
onMounted(async () => {
  if (props.workspace.role === 'guest') return
  try {
    boards.value = (await publicBoardSettingsApi(props.workspace.slug).get()).data
  } catch {
    toast({ variant: 'error', title: t('workspaceGeneral.publicBoards.loadFailed') })
  }
})
async function setBoards(enabled: boolean): Promise<void> {
  const b = boards.value
  if (!b) return
  const before = b.enabled
  b.enabled = enabled
  try {
    boards.value = (await publicBoardSettingsApi(props.workspace.slug).set(enabled)).data
  } catch {
    b.enabled = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}
</script>

<template>
  <Head :title="t('settings.nav.general')" />
  <AppShell :workspace="workspace" :title="t('settings.nav.general')" active="settings">
    <div class="st">
      <SettingsNav :workspace="workspace" active="general" />
      <section class="st__main">
        <header>
          <h2 class="gn__title">{{ t('workspaceGeneral.title') }}</h2>
          <p class="gn__sub">{{ t('workspaceGeneral.subtitle', { name: workspace.name }) }}</p>
        </header>

        <div class="card gn__fields">
          <div class="gn__field">
            <span class="gn__label">{{ t('workspaceGeneral.name') }}</span>
            <span class="gn__value">{{ workspace.name }}</span>
          </div>
        </div>

        <div class="card gn__setting">
          <p class="gn__name">{{ t('workspaceGeneral.sso.title') }}</p>
          <p class="gn__sub">{{ t('workspaceGeneral.sso.text', { name: workspace.name }) }}</p>
        </div>

        <section v-if="boards" class="card gn__boards" data-testid="public-boards-setting" aria-labelledby="gn-boards">
          <span class="gn__boards-icon" aria-hidden="true"><VtIcon name="globe" :size="14" /></span>
          <div class="gn__boards-text">
            <p id="gn-boards" class="gn__boards-name">{{ t('workspaceGeneral.publicBoards.title') }}</p>
            <p class="gn__hint">{{ t('workspaceGeneral.publicBoards.body') }}</p>
            <p v-if="!boards.can_manage" class="gn__hint" data-testid="public-boards-readonly">{{ t('workspaceGeneral.publicBoards.readOnly') }}</p>
          </div>
          <VtToggle :model-value="boards.enabled" :disabled="!boards.can_manage" :label="t('workspaceGeneral.publicBoards.toggle')" data-testid="public-boards-toggle" @update:model-value="(v: boolean) => setBoards(v)" />
        </section>

        <section v-if="isOwner" class="card gn__danger" data-testid="danger-zone" :aria-label="t('workspaceGeneral.danger.title')">
          <div class="gn__danger-text">
            <p class="gn__danger-title">{{ t('workspaceGeneral.danger.title') }}</p>
            <p class="gn__hint">{{ t('workspaceGeneral.danger.text', { days: retentionDays }) }}</p>
          </div>
          <div class="gn__danger-actions">
            <Link :href="`/w/${workspace.slug}/settings/members`" class="gn__link-button">{{ t('workspaceGeneral.danger.transfer') }}</Link>
            <VtButton variant="danger" size="sm" data-testid="delete-workspace" @click="confirming = true">{{ t('workspaceGeneral.danger.delete') }}</VtButton>
          </div>
        </section>
      </section>
    </div>
    <DeleteWorkspaceDialog v-if="isOwner" v-model:open="confirming" :workspace="workspace" :days="retentionDays" />
  </AppShell>
</template>

<style scoped>
.st {
  display: grid;
  grid-template-columns: calc(var(--vt-space-14) * 3.5) minmax(0, 1fr);
  gap: var(--vt-space-6);
}
.st__main {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  align-content: start;
  gap: var(--vt-space-5);
  min-width: 0;
}
.gn__title {
  margin: 0 0 var(--vt-space-1);
  font: var(--vt-type-heading-h2-size) / 1.2 var(--vt-font-display);
}
.gn__sub,
.gn__hint {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.gn__hint {
  color: var(--vt-text-tertiary);
  font: var(--vt-type-caption);
}
.card {
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
}
.gn__fields {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(calc(var(--vt-space-14) * 4), 1fr));
  gap: var(--vt-space-4);
  padding: var(--vt-space-5);
}
.gn__field {
  display: grid;
  gap: var(--vt-space-1);
  min-width: 0;
}
.gn__label {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.gn__value {
  overflow-wrap: anywhere;
  font: var(--vt-type-body-s);
}
.gn__setting {
  display: grid;
  gap: var(--vt-space-1);
  padding: var(--vt-space-4);
}
.gn__name {
  margin: 0;
  font: var(--vt-type-body-m-medium);
}
.gn__boards {
  display: flex;
  align-items: center;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  padding: var(--vt-space-4);
}
.gn__boards-icon {
  display: inline-flex;
  color: var(--vt-text-secondary);
}
.gn__boards-text {
  display: grid;
  flex: 1;
  min-width: 0;
}
.gn__boards-name {
  margin: 0;
  font: var(--vt-type-body-s-medium);
}
.gn__danger {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-3);
  padding: var(--vt-space-4);
  border-color: var(--vt-status-danger);
}
.gn__danger-text {
  display: grid;
  flex: 1 1 calc(var(--vt-space-14) * 4);
  min-width: 0;
}
.gn__danger-title {
  margin: 0;
  color: var(--vt-status-danger);
  font: var(--vt-type-body-s-medium);
}
.gn__danger-actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
}
.gn__link-button {
  display: inline-flex;
  align-items: center;
  padding: var(--vt-space-1) var(--vt-space-3);
  border: 1px solid var(--vt-border-strong);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-2);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  text-decoration: none;
}
@media (max-width: 1023.98px) {
  .st {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
