<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { Head, Link } from '@inertiajs/vue3'
import { VtButton, VtIcon } from '@venture-co-group/ui'
import { loadNamespace, useI18n, PSEUDO_LOCALE } from '@/i18n'
import type { WorkspaceItem } from '@/shell'

/**
 * M6.10 extra 4 — "Export… → Printable (PDF)" (Figma 156:26226): the project as a plain document for
 * the browser's print dialog (print, or save as PDF): sections, tasks with assignee, due day and done,
 * subtasks under their task, comments when asked. On paper it uses the design package's print tokens.
 */
interface PrintTask {
  id: string
  title: string
  section: string | null
  parent_id: string | null
  assignee: string | null
  /** M7.2a: every assignee's name, in order (the first is the primary). */
  assignees?: string[]
  due: string | null
  done: boolean
  comments: { author: string; text: string }[]
}
const props = defineProps<{ workspace: WorkspaceItem; project: { id: string; name: string }; tasks: PrintTask[] }>()
const { t, locale } = useI18n()
const who = (task: PrintTask): string => (task.assignees?.length ? new Intl.ListFormat(locale.value === PSEUDO_LOCALE ? 'en' : locale.value, { type: 'unit', style: 'short' }).format(task.assignees) : (task.assignee ?? ''))
const ready = ref(false)
onMounted(() =>
  void loadNamespace('projectops').catch(() => undefined).then(() => {
    ready.value = true
    // Opened from "Export…": straight to the print dialog (not under test automation).
    if (typeof navigator !== 'undefined' && !navigator.webdriver) setTimeout(() => window.print(), 300)
  }),
)

const children = computed(() => {
  const map = new Map<string, PrintTask[]>()
  for (const task of props.tasks) if (task.parent_id) map.set(task.parent_id, [...(map.get(task.parent_id) ?? []), task])
  return map
})
const sections = computed(() => {
  const out: { name: string | null; tasks: PrintTask[] }[] = []
  for (const task of props.tasks.filter((x) => !x.parent_id)) {
    const last = out.at(-1)
    if (last && last.name === task.section) last.tasks.push(task)
    else out.push({ name: task.section, tasks: [task] })
  }
  return out
})
const fmt = (day: string | null) => (day ? new Intl.DateTimeFormat(locale.value, { dateStyle: 'medium', timeZone: 'UTC' }).format(new Date(`${day}T00:00:00Z`)) : '')
const exported = new Intl.DateTimeFormat(locale.value === 'xx' ? 'en' : locale.value, { dateStyle: 'medium' }).format(new Date())
function print() {
  window.print()
}
</script>

<template>
  <Head :title="ready ? t('projectops.print.title', { project: project.name }) : project.name" />
  <div v-if="ready" class="pr" data-testid="project-print">
    <header class="pr__bar">
      <Link :href="`/w/${workspace.slug}/p/${project.id}`" class="pr__back"><VtIcon name="chevron-right" :size="14" class="pr__flip" />{{ t('projectops.print.back') }}</Link>
      <VtButton icon="download" data-testid="project-print-button" @click="print">{{ t('projectops.print.print') }}</VtButton>
    </header>
    <main id="main" class="pr__doc">
      <h1 class="pr__title">{{ project.name }}</h1>
      <p class="pr__meta">{{ workspace.name }} · {{ t('projectops.print.exported', { date: exported }) }}</p>
      <p v-if="tasks.length === 0" class="pr__meta">{{ t('projectops.print.empty') }}</p>
      <section v-for="(section, i) in sections" :key="i" class="pr__section">
        <h2 class="pr__h2">{{ section.name ?? t('projectops.print.noSection') }}</h2>
        <table class="pr__table">
          <thead>
            <tr>
              <th scope="col">{{ t('projectops.print.task') }}</th>
              <th scope="col">{{ t('projectops.print.assignee') }}</th>
              <th scope="col">{{ t('projectops.print.due') }}</th>
              <th scope="col">{{ t('projectops.print.done') }}</th>
            </tr>
          </thead>
          <tbody>
            <template v-for="task in section.tasks" :key="task.id">
              <tr>
                <td>
                  {{ task.title }}
                  <ul v-if="task.comments.length" class="pr__comments">
                    <li v-for="(c, j) in task.comments" :key="j"><strong>{{ c.author }}</strong> {{ c.text }}</li>
                  </ul>
                </td>
                <td>{{ who(task) }}</td>
                <td class="pr__num">{{ fmt(task.due) }}</td>
                <td class="pr__num"><VtIcon v-if="task.done" name="check" :size="14" :aria-label="t('projectops.print.done')" /></td>
              </tr>
              <tr v-for="sub in children.get(task.id) ?? []" :key="sub.id" class="pr__sub">
                <td>{{ sub.title }}</td>
                <td>{{ who(sub) }}</td>
                <td class="pr__num">{{ fmt(sub.due) }}</td>
                <td class="pr__num"><VtIcon v-if="sub.done" name="check" :size="14" :aria-label="t('projectops.print.done')" /></td>
              </tr>
            </template>
          </tbody>
        </table>
      </section>
    </main>
  </div>
</template>

<style scoped>
.pr {
  min-height: 100vh;
  padding: var(--vt-space-6) var(--vt-space-4);
  background: var(--vt-bg-base);
  color: var(--vt-text-primary);
}
.pr__bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--vt-space-3);
  max-width: calc(var(--vt-space-14) * 14);
  margin: 0 auto var(--vt-space-6);
}
.pr__back {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
  text-decoration: none;
}
.pr__flip {
  transform: scaleX(-1);
}
.pr__doc {
  max-width: calc(var(--vt-space-14) * 14);
  margin: 0 auto;
}
.pr__title {
  margin: 0;
  font: var(--vt-type-heading-h1);
}
.pr__meta {
  margin: var(--vt-space-2) 0 var(--vt-space-6);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.pr__section {
  margin-bottom: var(--vt-space-6);
  break-inside: avoid-page;
}
.pr__h2 {
  margin: 0 0 var(--vt-space-2);
  font: var(--vt-type-heading-h3);
}
.pr__table {
  width: 100%;
  border-collapse: collapse;
  font: var(--vt-type-body-s);
}
.pr__table th,
.pr__table td {
  padding: var(--vt-space-2);
  border-bottom: 1px solid var(--vt-border);
  text-align: left;
  vertical-align: top;
}
.pr__table th {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.pr__num {
  white-space: nowrap;
}
.pr__sub td:first-child {
  padding-left: var(--vt-space-6);
  color: var(--vt-text-secondary);
}
.pr__comments {
  margin: var(--vt-space-1) 0 0;
  padding-left: var(--vt-space-4);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
@media print {
  .pr {
    padding: 0;
    background: var(--vt-print-paper);
    color: var(--vt-print-text);
  }
  .pr__bar {
    display: none;
  }
  .pr__meta,
  .pr__table th,
  .pr__sub td:first-child,
  .pr__comments {
    color: var(--vt-print-text-secondary);
  }
  .pr__table th,
  .pr__table td {
    border-color: var(--vt-print-rule);
  }
}
</style>
