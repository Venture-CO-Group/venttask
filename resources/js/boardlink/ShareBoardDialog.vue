<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { VtButton, VtIcon, VtModal, VtToggle, useToast } from '@venture-co-group/ui'
import { loadNamespace, useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { useUndo } from '@/composables/useUndo'
import { boardLinkApi, type BoardLinkOptions, type BoardLinkState } from './api'

/**
 * M7.9 — Share “project” (Figma 167:26634: 177:27757 off, 177:27780 on, 177:27866 not available;
 * dev notes 1–3; ADR-0023). The project admin turns the read-only public link on, copies it (shown
 * again from its sealed copy), chooses what the board shows — assignees (off by default, initials
 * only), due dates, labels — regenerates it and turns it off. Regenerate and Turn off carry an Undo
 * and no confirmation dialog (rule 4: the confirm list is closed; the Figma's confirms are dropped).
 * Every change is optimistic and jumps back with an error toast (rule 6). A private project, or a
 * workspace whose admin switched public links off, or an archived project: the toggle is disabled
 * with the reason; a link left live there (archived, switched off — it would open again later) can
 * still be turned off. A project made private loses its link on the server at once.
 */
const props = defineProps<{ slug: string; project: { id: string; name: string } }>()
const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()
const { toast } = useToast()
const undo = useUndo()
const api = computed(() => boardLinkApi(props.slug, props.project.id))

const ready = ref(false)
const state = ref<BoardLinkState | null>(null)
const busy = ref<'toggle' | 'regenerate' | null>(null)

async function load(): Promise<void> {
  try {
    state.value = (await api.value.get()).data
  } catch {
    toast({ variant: 'error', title: t('boardlink.loadFailed') })
    emit('close')
  }
}
onMounted(async () => {
  await loadNamespace('boardlink').catch(() => undefined)
  ready.value = true
  await load()
})

const on = computed(() => state.value?.link != null)
const display = computed(() => {
  const url = state.value?.link?.url
  if (!url) return ''
  try {
    const u = new URL(url)
    const token = u.pathname.slice(u.pathname.lastIndexOf('/') + 1)
    return `${u.host}/b/${token.slice(0, 6)}…`
  } catch {
    return url
  }
})

function failed(error: unknown): void {
  const code = error instanceof HttpError ? error.code : null
  const known = ['board_link_private_project', 'board_link_archived', 'board_link_disabled', 'board_link_not_in_plan']
  toast({ variant: 'error', title: code && known.includes(code) ? t(`boardlink.errors.${code}`) : t('toast.saveFailed') })
}

async function setOn(value: boolean): Promise<void> {
  const s = state.value
  if (!s || busy.value || value === on.value) return
  busy.value = 'toggle'
  const before = s.link
  if (value) {
    // Optimistic: the switch is on at once; the link arrives with the answer.
    s.link = { url: '', options: { show_assignees: false, show_due: true, show_labels: true }, version: 0, created_at: '' }
    try {
      state.value = (await api.value.enable()).data
    } catch (error) {
      s.link = before
      failed(error)
    }
  } else {
    s.link = null
    try {
      const res = await api.value.disable()
      state.value = res.data
      undo.offer({ token: res.undo_token, title: t('boardlink.turnedOff'), description: t('boardlink.turnedOffBody'), onUndone: () => void load() })
    } catch (error) {
      s.link = before
      failed(error)
    }
  }
  busy.value = null
}

async function regenerate(): Promise<void> {
  if (!state.value?.link || busy.value) return
  busy.value = 'regenerate'
  try {
    const res = await api.value.regenerate()
    state.value = res.data
    undo.offer({ token: res.undo_token, title: t('boardlink.regenerated'), description: t('boardlink.regeneratedBody'), onUndone: () => void load() })
  } catch (error) {
    failed(error)
  } finally {
    busy.value = null
  }
}

// One options write at a time, each with the version the previous one returned.
let chain: Promise<void> = Promise.resolve()
function setOption(key: keyof BoardLinkOptions, value: boolean): void {
  const link = state.value?.link
  if (!link) return
  const before = link.options[key]
  link.options[key] = value
  chain = chain.then(async () => {
    const current = state.value?.link
    if (!current) return
    try {
      state.value = (await api.value.update(current.version, { [key]: value })).data
    } catch (error) {
      if (error instanceof HttpError && error.status === 409) {
        const fresh = (error.body?.current as BoardLinkState | undefined) ?? null
        if (fresh) state.value = fresh
        toast({ variant: 'info', title: t('boardlink.changedElsewhere') })
        return
      }
      if (state.value?.link) state.value.link.options[key] = before
      failed(error)
    }
  })
}

async function copy(): Promise<void> {
  try {
    const url = state.value?.link?.url
    if (!url) throw new Error('nothing to copy')
    await navigator.clipboard.writeText(url)
    toast({ variant: 'success', title: t('boardlink.copied') })
  } catch {
    toast({ variant: 'error', title: t('boardlink.copyFailed') })
  }
}

const reasonKey = computed(() => ({ private: 'private', archived: 'archived', workspace_disabled: 'workspaceOff' })[state.value?.reason ?? 'private'])

const options = computed(() => [
  { key: 'show_assignees' as const, icon: 'users' as const, label: t('boardlink.options.assignees'), hint: t('boardlink.options.assigneesHint') },
  { key: 'show_due' as const, icon: 'calendar' as const, label: t('boardlink.options.due'), hint: '' },
  { key: 'show_labels' as const, icon: 'tag' as const, label: t('boardlink.options.labels'), hint: '' },
])
</script>

<template>
  <VtModal :open="true" :title="ready ? t('boardlink.title', { name: project.name }) : ''" :close-label="t('shell.dismiss')" @update:open="(v: boolean) => !v && emit('close')">
    <div class="sb" data-testid="share-board">
      <p v-if="!ready || !state" class="sb__hint">{{ t('project.loading') }}</p>
      <template v-else>
        <div class="sb__row sb__row--main">
          <span class="sb__globe" aria-hidden="true"><VtIcon name="globe" :size="16" /></span>
          <div class="sb__text">
            <p id="sb-public" class="sb__label">{{ t('boardlink.public') }}</p>
            <p class="sb__hint">{{ t('boardlink.publicHint') }}</p>
          </div>
          <VtToggle :model-value="on" :disabled="(!state.available && !on) || busy === 'toggle'" :label="t('boardlink.public')" data-testid="share-board-toggle" @update:model-value="(v: boolean) => setOn(v)" />
        </div>

        <p v-if="state.reason" class="sb__lock" role="status" data-testid="share-board-unavailable">
          <VtIcon name="lock" :size="12" />{{ t(`boardlink.${reasonKey}`) }}
        </p>
        <!-- Review: a live link that cannot open now would work again later — its admin may turn it off for good. -->
        <template v-if="state.reason && state.link">
          <p class="sb__hint" data-testid="share-board-dormant">{{ t('boardlink.dormant') }}</p>
          <div class="sb__actions">
            <VtButton variant="ghost" size="sm" icon="ban" :disabled="busy !== null" data-testid="share-board-off-button" @click="setOn(false)">{{ t('boardlink.turnOff') }}</VtButton>
          </div>
        </template>
        <p v-else-if="!on" class="sb__hint" data-testid="share-board-off">{{ t('boardlink.offHint') }}</p>

        <template v-if="state.link && !state.reason">
          <div class="sb__url">
            <div class="sb__field" role="group" :aria-label="t('boardlink.urlLabel')" data-testid="share-board-url">
              <VtIcon name="link" :size="16" />
              <span class="sb__value">{{ display || t('project.loading') }}</span>
            </div>
            <VtButton size="sm" icon="copy" :disabled="!state.link.url" data-testid="share-board-copy" @click="copy">{{ t('boardlink.copy') }}</VtButton>
          </div>

          <p class="sb__section">{{ t('boardlink.showTitle') }}</p>
          <div v-for="o in options" :key="o.key" class="sb__row" :data-testid="`share-board-${o.key}`">
            <span class="sb__opt-icon" aria-hidden="true"><VtIcon :name="o.icon" :size="14" /></span>
            <div class="sb__text">
              <p class="sb__label">{{ o.label }}</p>
              <p v-if="o.hint" class="sb__hint">{{ o.hint }}</p>
            </div>
            <VtToggle :model-value="state.link.options[o.key]" :disabled="!state.link.url" :label="o.label" @update:model-value="(v: boolean) => setOption(o.key, v)" />
          </div>

          <div class="sb__actions">
            <VtButton variant="ghost" size="sm" icon="refresh" :loading="busy === 'regenerate'" :disabled="!state.link.url" data-testid="share-board-regenerate" @click="regenerate">{{ t('boardlink.regenerate') }}</VtButton>
            <VtButton variant="ghost" size="sm" icon="ban" :disabled="!state.link.url || busy !== null" data-testid="share-board-off-button" @click="setOn(false)">{{ t('boardlink.turnOff') }}</VtButton>
          </div>
        </template>
      </template>
    </div>
  </VtModal>
</template>

<style scoped>
.sb {
  display: grid;
  gap: var(--vt-space-3);
  min-width: 0;
}
.sb__row {
  display: flex;
  align-items: center;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  min-width: 0;
}
.sb__globe {
  display: inline-grid;
  flex: none;
  place-items: center;
  width: var(--vt-space-8);
  height: var(--vt-space-8);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-2);
  color: var(--vt-app-task);
}
.sb__opt-icon {
  display: inline-flex;
  flex: none;
  color: var(--vt-text-secondary);
}
.sb__text {
  flex: 1;
  min-width: 0;
}
.sb__label {
  margin: 0;
  font: var(--vt-type-body-s-medium);
}
.sb__hint,
.sb__lock {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.sb__lock {
  display: flex;
  align-items: center;
  gap: calc(var(--vt-space-1) + var(--vt-space-1) / 2);
}
.sb__url {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  min-width: 0;
}
.sb__field {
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
}
.sb__value {
  overflow: hidden;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.sb__section {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.sb__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
}
</style>
