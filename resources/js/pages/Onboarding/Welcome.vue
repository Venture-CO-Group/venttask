<script setup lang="ts">
import { computed, ref } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import { VtButton, VtIcon, VtInput, VtSelect, useToast, type VtIconName } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError, requestJson } from '@/http'
import OnboardingFrame from '@/onboarding/OnboardingFrame.vue'
import type { WorkspaceItem } from '@/shell'

/**
 * spec 12 steps 2–4 (Figma 119:8971, 119:9044, 119:9133): how to start (fresh, from Asana, from
 * another tool), a first project from a template with three tasks that teach, and the team — which
 * can be skipped. Goal: from sign-up to the first task of one's own in 60 seconds.
 */
const props = defineProps<{ workspace: WorkspaceItem }>()
const { t } = useI18n()
const { toast } = useToast()
const base = computed(() => `/api/v1/w/${props.workspace.slug}`)
const key = () => ({ 'Idempotency-Key': crypto.randomUUID() })

const step = ref(1)
type Start = 'fresh' | 'asana' | 'other'
const start = ref<Start>('fresh')
const starts: { value: Start; icon: VtIconName }[] = [
  { value: 'fresh', icon: 'file' },
  { value: 'asana', icon: 'download' },
  { value: 'other', icon: 'layers' },
]
function chooseStart() {
  if (start.value === 'fresh') step.value = 2
  else router.visit(`/w/${props.workspace.slug}/import`)
}

// Step 3: a first project.
const templates = ['kanban', 'weekly', 'client', 'grant', 'blank'] as const
type Template = (typeof templates)[number]
const icons: Record<Template, VtIconName> = { kanban: 'columns', weekly: 'calendar', client: 'briefcase', grant: 'clipboard', blank: 'file' }
const template = ref<Template>('kanban')
const name = ref('')
const project = ref<{ id: string } | null>(null)
const busy = ref(false)
const columns = computed(() => (template.value === 'blank' ? [] : (t(`onboarding.project.preview.${template.value}`) as string).split('|')))
async function createProject() {
  busy.value = true
  try {
    project.value = (await requestJson<{ data: { id: string } }>('POST', `${base.value}/projects`, { name: name.value.trim() || t(`onboarding.project.defaultName.${template.value}`), template: template.value, tutorial: true }, key())).data
    step.value = 3
  } catch {
    toast({ variant: 'error', title: t('onboarding.project.failed') })
  } finally {
    busy.value = false
  }
}

// Step 4: the team (skippable; My Day keeps a quiet reminder while one is alone).
const rows = ref([{ email: '', role: 'member' }, { email: '', role: 'member' }, { email: '', role: 'member' }])
const roles = computed(() => (['member', 'admin', 'guest'] as const).map((value) => ({ value, label: t(`members.role.${value}`) })))
const valid = (e: string) => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(e.trim())
async function invite() {
  const byRole = new Map<string, string[]>()
  for (const row of rows.value.filter((r) => valid(r.email))) byRole.set(row.role, [...(byRole.get(row.role) ?? []), row.email.trim().toLowerCase()])
  busy.value = true
  try {
    for (const [role, emails] of byRole) await requestJson('POST', `${base.value}/invitations`, { emails, role, locale: null, note: null, projects: [] }, key())
    if (byRole.size > 0) toast({ variant: 'success', title: t('onboarding.team.sent') })
    finish()
  } catch (error) {
    toast({ variant: 'error', title: error instanceof HttpError && error.code === 'invitations_limit' ? t('members.invitations.limit') : t('onboarding.team.failed') })
  } finally {
    busy.value = false
  }
}
// The workspace's link as it is (M5 review): never renewed here — a renewal would end the link already
// given out and drop its domain restriction. Only when there is none does a new one get made.
async function copyLink() {
  try {
    const existing = (await requestJson<{ data: { invite_link: { url: string | null; active: boolean } | null } }>('GET', `${base.value}/members/overview`)).data.invite_link
    const link = existing?.active && existing.url
      ? existing.url
      : existing?.active
        ? null
        : (await requestJson<{ data: { url: string | null } }>('POST', `${base.value}/invite-link`, {}, key())).data.url
    if (!link) throw new Error('no link')
    await navigator.clipboard.writeText(link)
    toast({ variant: 'success', title: t('onboarding.team.copied') })
  } catch {
    toast({ variant: 'error', title: t('onboarding.team.linkFailed') })
  }
}
function finish() {
  router.visit(project.value ? `/w/${props.workspace.slug}/p/${project.value.id}` : `/w/${props.workspace.slug}`)
}
</script>

<template>
  <Head :title="t('onboarding.title')" />
  <OnboardingFrame :step="step">
    <!-- 2 · How do you want to start? -->
    <section v-if="step === 1" class="card" aria-labelledby="ob-start">
      <h1 id="ob-start" class="title">{{ t('onboarding.start.title') }}</h1>
      <div class="choices" role="radiogroup" :aria-label="t('onboarding.start.title')">
        <label v-for="choice in starts" :key="choice.value" class="choice" :class="{ 'is-on': start === choice.value }">
          <input v-model="start" type="radio" name="start" :value="choice.value" class="sr" />
          <span class="choice__icon"><VtIcon :name="choice.icon" :size="16" /></span>
          <span class="strong">{{ t(`onboarding.start.${choice.value}.title`) }}</span>
          <span class="muted">{{ t(`onboarding.start.${choice.value}.body`) }}</span>
        </label>
      </div>
      <div class="foot">
        <span />
        <VtButton @click="chooseStart">{{ start === 'fresh' ? t('onboarding.continue') : t('onboarding.start.toImport') }}</VtButton>
      </div>
    </section>

    <!-- 3 · First project -->
    <section v-else-if="step === 2" class="card" aria-labelledby="ob-project">
      <h1 id="ob-project" class="title">{{ t('onboarding.project.title') }}</h1>
      <p class="muted">{{ t('onboarding.project.subtitle') }}</p>
      <div class="templates" role="radiogroup" :aria-label="t('onboarding.project.template')">
        <label v-for="key in templates" :key="key" class="tpl" :class="{ 'is-on': template === key }">
          <input v-model="template" type="radio" name="template" :value="key" class="sr" />
          <VtIcon :name="icons[key]" :size="16" />
          <span>{{ t(`onboarding.project.templates.${key}`) }}</span>
        </label>
      </div>
      <label class="field">
        <span class="muted">{{ t('onboarding.project.name') }}</span>
        <VtInput v-model="name" :placeholder="t(`onboarding.project.defaultName.${template}`)" />
      </label>
      <div v-if="columns.length > 0" class="preview" aria-hidden="true">
        <div v-for="column in columns" :key="column" class="preview__col">
          <span class="muted">{{ column }}</span>
          <span class="preview__bar" />
        </div>
      </div>
      <div class="foot">
        <VtButton variant="ghost" @click="step = 1">{{ t('onboarding.back') }}</VtButton>
        <VtButton :disabled="busy" @click="createProject">{{ t('onboarding.project.create') }}</VtButton>
      </div>
    </section>

    <!-- 4 · Invite the team -->
    <section v-else class="card" aria-labelledby="ob-team">
      <h1 id="ob-team" class="title">{{ t('onboarding.team.title') }}</h1>
      <p class="muted">{{ t('onboarding.team.subtitle') }}</p>
      <div v-for="(row, i) in rows" :key="i" class="invite">
        <VtInput v-model="row.email" type="email" :placeholder="t('onboarding.team.placeholder')" :aria-label="t('onboarding.team.email', { n: i + 1 })" />
        <VtSelect v-model="row.role" :options="roles" :aria-label="t('onboarding.team.role', { n: i + 1 })" />
      </div>
      <div class="share">
        <span class="muted"><VtIcon name="link" :size="14" /> {{ t('onboarding.team.share') }}</span>
        <VtButton variant="secondary" icon="copy" @click="copyLink">{{ t('onboarding.team.copy') }}</VtButton>
      </div>
      <div class="foot">
        <VtButton variant="ghost" @click="finish">{{ t('onboarding.team.skip') }}</VtButton>
        <VtButton :disabled="busy" icon="send" @click="invite">{{ t('onboarding.team.send') }}</VtButton>
      </div>
    </section>
  </OnboardingFrame>
</template>

<style scoped>
.card {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--vt-space-4);
  padding: var(--vt-space-6);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
}
.title {
  margin: 0;
  font: var(--vt-type-heading-h2-size) / 1.2 var(--vt-font-display);
}
.muted {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-1);
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.strong {
  font: var(--vt-type-body-s-medium);
}
.choices {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(calc(var(--vt-space-14) * 3), 1fr));
  gap: var(--vt-space-3);
}
.choice,
.tpl {
  display: grid;
  align-content: start;
  gap: var(--vt-space-2);
  padding: var(--vt-space-3);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
  cursor: pointer;
}
.choice.is-on,
.tpl.is-on,
.choice:focus-within,
.tpl:focus-within {
  border-color: var(--vt-accent);
}
.choice__icon {
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-8);
  height: var(--vt-space-8);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-1);
}
.templates {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(calc(var(--vt-space-14) * 1.8), 1fr));
  gap: var(--vt-space-2);
}
.tpl {
  font: var(--vt-type-body-s);
}
.field {
  display: grid;
  gap: var(--vt-space-1);
}
.preview {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(calc(var(--vt-space-14) * 1.5), 1fr));
  gap: var(--vt-space-2);
  padding: var(--vt-space-3);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
}
.preview__col {
  display: grid;
  gap: var(--vt-space-2);
  padding: var(--vt-space-2);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-2);
}
.preview__bar {
  height: var(--vt-space-3);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-1);
}
.invite {
  display: grid;
  grid-template-columns: minmax(0, 2fr) minmax(0, 1fr);
  gap: var(--vt-space-2);
}
.share {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--vt-space-2);
  padding: var(--vt-space-3);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
}
.foot {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--vt-space-3);
}
.sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip: rect(0 0 0 0);
}
</style>
