<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { VtButton, VtInput, VtModal } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import type { ProjectApi } from '@/project/api'
import type { BoardTask } from '@/project/types'

/**
 * "Convert to → Subtask" (spec 23.2): its new parent, a task of the same project (the server
 * refuses any other with parent_not_shared). Searchable by title.
 */
const open = defineModel<boolean>('open', { default: false })
const props = defineProps<{ api: ProjectApi; projectId: string; taskId: string }>()
const emit = defineEmits<{ pick: [parentId: string] }>()
const { t } = useI18n()
const tasks = ref<BoardTask[]>([])
const query = ref('')
const loading = ref(false)
const failed = ref(false)
watch(open, async (isOpen) => {
  if (!isOpen) return
  query.value = ''
  loading.value = true
  failed.value = false
  try {
    tasks.value = (await props.api.board(props.projectId)).tasks.filter((x) => x.id !== props.taskId)
  } catch {
    failed.value = true
  } finally {
    loading.value = false
  }
})
const shown = computed(() => {
  const q = query.value.trim().toLocaleLowerCase()
  return tasks.value.filter((x) => q === '' || x.title.toLocaleLowerCase().includes(q)).slice(0, 50)
})
</script>

<template>
  <VtModal :open="open" :title="t('tasklevel.convert.pickParent')" :close-label="t('shell.dismiss')" @update:open="(v: boolean) => (open = v)">
    <div class="pp" data-testid="parent-picker">
      <VtInput v-model="query" :placeholder="t('tasklevel.convert.searchParent')" :aria-label="t('tasklevel.convert.searchParent')" autofocus />
      <p v-if="loading" class="pp__state">{{ t('project.loading') }}</p>
      <p v-else-if="failed" class="pp__state">{{ t('project.toast.loadFailed') }}</p>
      <p v-else-if="shown.length === 0" class="pp__state">{{ t('tasklevel.convert.noParent') }}</p>
      <ul v-else class="pp__list">
        <li v-for="x in shown" :key="x.id"><button type="button" class="pp__item" @click="emit('pick', x.id)">{{ x.title }}</button></li>
      </ul>
    </div>
    <template #footer>
      <VtButton variant="ghost" @click="open = false">{{ t('actions.cancel') }}</VtButton>
    </template>
  </VtModal>
</template>

<style scoped>
.pp {
  display: grid;
  gap: var(--vt-space-3);
}
.pp__state {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.pp__list {
  display: grid;
  max-height: calc(var(--vt-space-14) * 5);
  margin: 0;
  padding: 0;
  overflow-y: auto;
  list-style: none;
}
.pp__item {
  all: unset;
  display: block;
  box-sizing: border-box;
  width: 100%;
  padding: var(--vt-space-2) var(--vt-space-3);
  overflow: hidden;
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
  text-overflow: ellipsis;
  white-space: nowrap;
  cursor: pointer;
}
.pp__item:hover,
.pp__item:focus-visible {
  background: var(--vt-surface-hover);
}
.pp__item:focus-visible {
  outline: 2px solid var(--vt-accent);
}
</style>
