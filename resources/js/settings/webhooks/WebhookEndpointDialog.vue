<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { VtButton, VtCheckbox, VtField, VtIcon, VtInput, VtModal, VtSelect, type VtSelectOption } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import type { EndpointInput, ProjectOption, WebhookEndpoint, WebhookEventType, WebhooksState } from './api'
import type { FieldErrors } from './format'

/**
 * M7.7 Add / edit endpoint (Figma 174:27498, 174:27583; dev note 2): the URL, the project filter (All or
 * one), the events checklist from the catalogue in three groups, at least one event to save. The
 * egress rule is the server's: its 422 shows inline under the URL (the same check runs again at every
 * delivery). Not optimistic: the dialog waits for the server (validation), keeps the input on an error.
 */
const props = defineProps<{
  open: boolean
  endpoint: WebhookEndpoint | null
  groups: WebhooksState['events']
  projects: ProjectOption[]
  busy: boolean
  /** The server's field errors (translation keys) from the last save. */
  errors: FieldErrors
}>()
const emit = defineEmits<{
  'update:open': [value: boolean]
  save: [input: EndpointInput]
  ping: []
}>()
const { t } = useI18n()

const url = ref('')
const project = ref('')
const events = ref<WebhookEventType[]>([])
const touched = ref(false)

watch(() => props.open, (open) => {
  if (!open) return
  url.value = props.endpoint?.url ?? 'https://'
  project.value = props.endpoint?.project?.id ?? ''
  events.value = props.endpoint ? [...props.endpoint.events] : ['task.created', 'task.updated', 'task.completed']
  touched.value = false
}, { immediate: true })

const groupKeys = ['tasks', 'comments', 'projects'] as const
const projectItems = computed<VtSelectOption[]>(() => [{ value: '', label: t('webhooks.allProjects') }, ...props.projects.map((p) => ({ value: p.id, label: p.name }))])
const noEvents = computed(() => touched.value && events.value.length === 0)
const urlError = computed(() => (props.errors.url ? t(props.errors.url) : undefined))
const eventsError = computed(() => (noEvents.value ? t('webhooks.errors.events_required') : props.errors.events ? t(props.errors.events) : undefined))
const projectError = computed(() => (props.errors.project_id ? t(props.errors.project_id) : undefined))
const canSave = computed(() => !props.busy && url.value.trim() !== '' && events.value.length > 0)

function toggle(event: WebhookEventType, on: boolean): void {
  touched.value = true
  events.value = on ? [...new Set([...events.value, event])] : events.value.filter((e) => e !== event)
}

function submit(): void {
  touched.value = true
  if (!canSave.value) return
  emit('save', { url: url.value.trim(), events: events.value, project_id: project.value || null })
}

</script>

<template>
  <VtModal :open="open" :title="endpoint ? t('webhooks.dialog.editTitle') : t('webhooks.dialog.addTitle')" :close-label="t('shell.dismiss')" @update:open="(v: boolean) => !busy && emit('update:open', v)">
    <form class="wd" novalidate data-testid="webhook-dialog" @submit.prevent="submit">
      <VtField :label="t('webhooks.dialog.url')" :error="urlError">
        <template #default="field">
          <VtInput
            :id="field.id"
            v-model="url"
            type="url"
            icon="external"
            inputmode="url"
            autocomplete="off"
            spellcheck="false"
            :invalid="field.invalid"
            :aria-describedby="field.describedby"
            data-testid="webhook-url"
          />
        </template>
      </VtField>
      <p v-if="urlError" class="wd__recheck">{{ t('webhooks.dialog.recheck') }}</p>

      <VtField :label="t('webhooks.dialog.project')" :error="projectError">
        <template #default="field">
          <VtSelect :id="field.id" v-model="project" :options="projectItems" data-testid="webhook-project" />
        </template>
      </VtField>

      <fieldset class="wd__events" :aria-invalid="eventsError ? 'true' : undefined" :aria-describedby="eventsError ? 'wd-events-error' : undefined">
        <legend class="wd__legend">{{ t('webhooks.dialog.events') }}</legend>
        <div class="wd__box">
          <template v-for="g in groupKeys" :key="g">
            <p class="wd__group">{{ t(`webhooks.dialog.groups.${g}`) }}</p>
            <VtCheckbox
              v-for="e in groups[g]"
              :key="e"
              :model-value="events.includes(e)"
              :data-testid="`webhook-event-${e}`"
              @update:model-value="(v: boolean) => toggle(e, v)"
            ><span class="wd__code">{{ e }}</span></VtCheckbox>
          </template>
        </div>
        <p v-if="eventsError" id="wd-events-error" class="wd__error" role="alert"><VtIcon name="alert" :size="12" />{{ eventsError }}</p>
      </fieldset>

      <p class="wd__note">{{ t('webhooks.dialog.payloadNote') }}</p>
      <p v-if="endpoint" class="wd__note">{{ t('webhooks.dialog.ownerNote') }}</p>

      <div class="wd__actions">
        <VtButton v-if="endpoint" variant="ghost" icon="send" :disabled="busy" data-testid="webhook-dialog-ping" @click="emit('ping')">{{ t('webhooks.menu.ping') }}</VtButton>
        <VtButton variant="ghost" :disabled="busy" @click="emit('update:open', false)">{{ t('actions.cancel') }}</VtButton>
        <VtButton type="submit" :disabled="!canSave" :loading="busy" data-testid="webhook-save">{{ t('webhooks.dialog.save') }}</VtButton>
      </div>
    </form>
  </VtModal>
</template>

<style scoped>
.wd {
  display: grid;
  gap: var(--vt-space-3);
  min-width: 0;
}
.wd__recheck,
.wd__note {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.wd__events {
  display: grid;
  gap: var(--vt-space-2);
  margin: 0;
  padding: 0;
  border: 0;
  min-width: 0;
}
.wd__legend {
  padding: 0;
  margin-bottom: var(--vt-space-2);
  color: var(--vt-text-primary);
  font: var(--vt-type-caption);
}
.wd__box {
  display: grid;
  gap: var(--vt-space-2);
  padding: var(--vt-space-2) var(--vt-space-3);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-2);
}
.wd__group {
  margin: var(--vt-space-1) 0 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  text-transform: uppercase;
}
.wd__code {
  font: var(--vt-type-mono-s);
  color: var(--vt-text-primary);
}
.wd__error {
  display: flex;
  align-items: flex-start;
  gap: var(--vt-space-2);
  margin: 0;
  color: var(--vt-status-danger);
  font: var(--vt-type-caption);
}
.wd__actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: var(--vt-space-2);
}
</style>
