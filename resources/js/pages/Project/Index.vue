<script setup lang="ts">
import { computed, ref } from 'vue'
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import { VtButton, VtField, VtIcon, VtInput, VtModal, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { requestJson } from '@/http'
import AppShell from '@/layouts/AppShell.vue'
import StatusDot from '@/status/StatusDot.vue'
import type { ShellProps, WorkspaceItem } from '@/shell'

/**
 * Projects (M5.4, Figma 122:11519): the phone's Projects tab — every project I can see in this
 * workspace with its open tasks; + starts a new one. On a wide screen the sidebar lists the same.
 */
const props = defineProps<{ workspace: WorkspaceItem }>()
const { t } = useI18n()
const { toast } = useToast()
const page = usePage()
const projects = computed(() => ((page?.props?.shell ?? null) as ShellProps | null)?.projects ?? [])
const canCreate = computed(() => props.workspace.role !== 'guest')

// A project's colour is an app identity hue name (spec 7.1); unknown names fall back to ventTask's.
const APP_HUES = ['hub', 'pay', 'sso', 'sec', 'mail', 'cookie', 'vault', 'sign', 'support', 'url', 'docs', 'studio', 'pass', 'os', 'post', 'engh', 'task']
const hue = (color: string | null) => `var(--vt-app-${color && APP_HUES.includes(color) ? color : 'task'})`

const creating = ref(false)
const name = ref('')
const busy = ref(false)
async function create() {
  if (name.value.trim() === '') return
  busy.value = true
  try {
    const created = await requestJson<{ data: { id: string } }>('POST', `/api/v1/w/${props.workspace.slug}/projects`, { name: name.value.trim() }, { 'Idempotency-Key': crypto.randomUUID() })
    creating.value = false
    router.visit(`/w/${props.workspace.slug}/p/${created.data.id}`)
  } catch {
    toast({ variant: 'error', title: t('projectsPage.createFailed') })
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Head :title="t('nav.projects')" />
  <AppShell :workspace="workspace" :title="t('nav.projects')" active="projects">
    <template #actions>
      <button v-if="canCreate" type="button" class="icon-btn" :aria-label="t('projectsPage.new')" @click="creating = true">
        <VtIcon name="plus" :size="18" />
      </button>
    </template>

    <p v-if="projects.length === 0" class="empty">{{ t('projectsPage.empty') }}</p>
    <ul v-else class="list">
      <li v-for="project in projects" :key="project.id">
        <Link :href="`/w/${workspace.slug}/p/${project.id}`" class="row">
          <span class="row__icon" :style="{ '--hue': hue(project.color) }" aria-hidden="true"><VtIcon name="layout" :size="18" /></span>
          <span class="row__text">
            <span class="row__name">{{ project.name }}</span>
            <span class="row__meta">{{ t('nav.openTasks', { count: project.open }) }}</span>
          </span>
          <StatusDot v-if="project.status" :status="project.status" />
          <span class="row__count" aria-hidden="true">{{ project.open }}</span>
        </Link>
      </li>
    </ul>

    <VtModal :open="creating" :title="t('projectsPage.new')" :close-label="t('shell.dismiss')" @update:open="(v) => (creating = v)">
      <form id="new-project" @submit.prevent="create">
        <VtField :label="t('projectsPage.name')" required>
          <VtInput id="new-project-name" v-model="name" maxlength="120" autofocus />
        </VtField>
      </form>
      <template #footer>
        <VtButton variant="ghost" @click="creating = false">{{ t('projectsPage.cancel') }}</VtButton>
        <VtButton type="submit" form="new-project" :disabled="busy || name.trim() === ''">{{ t('projectsPage.create') }}</VtButton>
      </template>
    </VtModal>
  </AppShell>
</template>

<style scoped>
.empty {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.list {
  display: grid;
  gap: var(--vt-space-2);
  margin: 0;
  padding: 0;
  list-style: none;
}
.row {
  box-sizing: border-box;
  display: flex;
  align-items: center;
  gap: var(--vt-space-3);
  width: 100%;
  padding: var(--vt-space-3);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
  color: var(--vt-text-primary);
  text-decoration: none;
}
.row:focus-visible,
.icon-btn:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.row__icon {
  display: inline-grid;
  flex: none;
  place-items: center;
  width: var(--vt-space-10);
  height: var(--vt-space-10);
  border-radius: var(--vt-radius-md);
  background: color-mix(in srgb, var(--hue) 16%, transparent);
  color: var(--hue);
}
.row__text {
  display: grid;
  flex: 1;
  min-width: 0;
}
.row__name {
  overflow: hidden;
  font: var(--vt-type-body-m-medium);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.row__meta {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.row__count {
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.icon-btn {
  display: inline-grid;
  place-items: center;
  padding: var(--vt-space-2);
  border: 0;
  border-radius: var(--vt-radius-md);
  background: transparent;
  color: var(--vt-text-secondary);
  cursor: pointer;
}
</style>
