<script setup lang="ts">
import { ref, watch } from 'vue'
import { VtBadge, VtButton, VtCheckbox, VtIcon } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'

/**
 * Spec 11.1 B (Figma 118:7908 right card; 287:28735, 287:29113, 287:29505 with monday.com): a token of another service, then what to bring from it.
 * The token is kept in its field only until the service accepted it: after "try again" it must not be lost.
 */
export interface TokenChoice {
  id: string
  name: string
  note: string | null
}
const props = defineProps<{
  service: 'asana' | 'monday'
  title: string
  brings: string
  placeholder: string
  available: boolean
  connected: string | null
  list: string
  items: TokenChoice[]
  chosen: Set<string>
  chooseLabel: string
  max: number
  busy: boolean
  error?: string | null
}>()
const emit = defineEmits<{ connect: [token: string]; toggle: [id: string, on: boolean]; choose: [] }>()
const { t } = useI18n()
const token = ref('')
watch(
  () => props.connected,
  (name) => {
    if (name !== null) token.value = ''
  },
)
</script>

<template>
  <section class="card" :aria-labelledby="`im-token-${service}`" :data-testid="`token-${service}`">
    <div class="card__head">
      <h2 :id="`im-token-${service}`" class="card__title"><VtIcon name="key" :size="18" />{{ title }}</h2>
      <VtBadge tone="success">{{ t('import.api.complete') }}</VtBadge>
    </div>
    <p class="muted">{{ brings }}</p>
    <p v-if="!available" class="muted" role="note">{{ t('import.api.unavailable') }}</p>
    <template v-else-if="connected === null">
      <label class="field">
        <span class="muted">{{ t('import.api.token') }}</span>
        <span class="row">
          <input v-model="token" class="input" type="password" autocomplete="off" spellcheck="false" :placeholder="placeholder" />
          <VtButton :disabled="busy || token.trim().length < 10" @click="emit('connect', token)">{{ t('import.api.connect') }}</VtButton>
        </span>
      </label>
    </template>
    <template v-else>
      <p class="ok"><VtIcon name="check" :size="16" />{{ t('import.api.connected', { name: connected }) }}</p>
      <slot />
      <div class="list">
        <p class="list__head"><span>{{ list }} · {{ items.length }}</span><span class="muted" role="status">{{ t('import.api.selected', { count: chosen.size }) }}</span></p>
        <ul class="list__rows" :aria-label="list">
          <li v-for="item in items" :key="item.id" class="list__row">
            <VtCheckbox :model-value="chosen.has(item.id)" @update:model-value="(v: boolean) => emit('toggle', item.id, v)">{{ item.name }}</VtCheckbox>
            <span v-if="item.note" class="muted">{{ item.note }}</span>
          </li>
        </ul>
      </div>
      <p v-if="chosen.size > max" class="muted" role="alert">{{ t('import.api.tooMany', { max }) }}</p>
      <VtButton :disabled="busy || chosen.size === 0 || chosen.size > max" @click="emit('choose')">{{ chooseLabel }}</VtButton>
    </template>
    <p v-if="error" class="muted error" role="alert"><VtIcon name="info" :size="14" />{{ error }}</p>
    <p class="muted"><VtIcon name="shield" :size="14" />{{ t('import.api.safety') }}</p>
  </section>
</template>

<style scoped>
.card {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  align-content: start;
  gap: var(--vt-space-3);
  padding: var(--vt-space-5);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
}
.card__head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--vt-space-2);
}
.card__title {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0;
  font: var(--vt-type-heading-h3-size) / 1.3 var(--vt-font-display);
}
.muted {
  display: flex;
  align-items: center;
  gap: var(--vt-space-1);
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.field {
  display: grid;
  gap: var(--vt-space-1);
}
.row {
  display: flex;
  gap: var(--vt-space-2);
}
.input {
  flex: 1;
  min-width: 0;
  padding: var(--vt-space-2) var(--vt-space-3);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
}
.ok {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0;
  color: var(--vt-status-success);
  font: var(--vt-type-body-s-medium);
}
.error {
  color: var(--vt-status-danger);
}
.list {
  overflow: hidden;
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
}
.list__head,
.list__row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--vt-space-2);
  padding: var(--vt-space-2) var(--vt-space-3);
}
.list__head {
  margin: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
}
.list__rows {
  max-height: calc(var(--vt-space-14) * 5);
  margin: 0;
  padding: 0;
  overflow-y: auto;
  list-style: none;
}
.list__row {
  border-top: 1px solid var(--vt-border-subtle);
}
</style>
