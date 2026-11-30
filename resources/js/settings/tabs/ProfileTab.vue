<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import { VtAvatar, VtButton, VtIcon, VtInput, VtTextarea, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import type { WorkspaceItem } from '@/shell'
import { settingsApi, type ProfileDetails, type ProfileField } from '../api'

/**
 * Settings · Profile (M6.1, Figma 135:15751). Name, display name, job title and department belong to
 * ventSSO: saved there (the server writes ventSSO first), shown read-only with an "Edit in ventSSO"
 * link where ventSSO cannot take them yet (H42). The photo, e-mail, password, 2FA and sessions are
 * always ventSSO's own pages. "About me" is ventTask's. Autosave on blur (600 ms), If-Match on the
 * profile version; a refusal puts the field back and says so.
 */
const props = defineProps<{ workspace: WorkspaceItem }>()
const { t } = useI18n()
const { toast } = useToast()

const FIELDS: ProfileField[] = ['name', 'display_name', 'job_title', 'department']
const profile = ref<ProfileDetails | null>(null)
const draft = reactive<Record<ProfileField, string>>({ name: '', display_name: '', job_title: '', department: '', bio: '' })
const savedAt = ref<'sso' | 'local' | null>(null)
const failed = ref(false)

function fill(p: ProfileDetails) {
  profile.value = p
  for (const f of [...FIELDS, 'bio'] as ProfileField[]) draft[f] = p[f] ?? ''
}

onMounted(async () => {
  try {
    fill((await settingsApi.profile(`/w/${props.workspace.slug}/settings/profile`)).data)
  } catch {
    failed.value = true
    toast({ variant: 'error', title: t('settings.profile.loadFailed') })
  }
})

const writable = (field: ProfileField) => profile.value?.writable.includes(field) ?? false

const timers = new Map<ProfileField, ReturnType<typeof setTimeout>>()
onBeforeUnmount(() => timers.forEach((timer) => clearTimeout(timer)))
let chain: Promise<void> = Promise.resolve()

/** Blur → 600 ms → save; one save at a time, each on the version the previous one returned. */
function schedule(field: ProfileField) {
  clearTimeout(timers.get(field))
  timers.set(field, setTimeout(() => (chain = chain.then(() => save(field))), 600))
}

async function save(field: ProfileField): Promise<void> {
  const current = profile.value
  if (!current || !writable(field)) return
  const value = draft[field].trim()
  if (value === (current[field] ?? '')) return
  if (field === 'name' && value === '') {
    draft.name = current.name ?? ''
    toast({ variant: 'error', title: t('settings.profile.nameRequired') })
    return
  }
  try {
    fill((await settingsApi.saveProfile({ [field]: value === '' ? null : value }, current.version)).data)
    savedAt.value = field === 'bio' ? 'local' : 'sso'
  } catch (error) {
    // Back to what is saved; a newer version from elsewhere replaces the form.
    const latest = error instanceof HttpError && error.status === 409 ? (error.body?.current as ProfileDetails | undefined) : undefined
    if (latest) fill({ ...current, ...latest })
    else draft[field] = current[field] ?? ''
    toast({
      variant: 'error',
      title: t(error instanceof HttpError && error.status === 409 ? 'settings.profile.conflict' : field === 'bio' ? 'toast.saveFailed' : 'settings.profile.ssoFailed'),
    })
  }
}

const photo = computed(() => profile.value?.photo_url ?? undefined)
const displayName = computed(() => profile.value?.display_name ?? profile.value?.name ?? '')
const open = (url: string | undefined) => url && window.open(url, '_blank', 'noopener')
</script>

<template>
  <div class="pt" data-testid="settings-profile">
    <p v-if="failed" class="pt__muted">{{ t('settings.profile.loadFailed') }}</p>
    <template v-else-if="profile">
      <div class="pt__photo">
        <VtAvatar :src="photo" :name="displayName" size="xl" alt="" />
        <div class="pt__photo-text">
          <p class="pt__label">{{ t('settings.profile.photo') }}</p>
          <VtButton variant="secondary" size="sm" icon="external" @click="open(profile.sso.profile)">{{ t('settings.profile.editInSso') }}</VtButton>
          <p class="pt__hint">{{ t('settings.profile.photoHint') }}</p>
        </div>
      </div>

      <div class="pt__grid">
        <label v-for="field in FIELDS" :key="field" class="pt__field" :data-field="field">
          <span class="pt__label" :class="{ 'is-required': field === 'name' }">{{ t(`settings.profile.fields.${field}`) }}</span>
          <VtInput
            v-model="draft[field]"
            :disabled="!writable(field)"
            :icon="writable(field) ? undefined : 'lock'"
            :invalid="field === 'name' && draft.name.trim() === ''"
            @focusout="schedule(field)"
          />
          <span v-if="!writable(field)" class="pt__hint">
            <a :href="profile.sso.profile" target="_blank" rel="noopener" class="pt__link">{{ t('settings.profile.readOnly') }}</a>
          </span>
          <span v-else-if="field === 'display_name'" class="pt__hint">{{ t('settings.profile.displayNameHint') }}</span>
        </label>
        <label class="pt__field">
          <span class="pt__label">{{ t('settings.profile.fields.email') }}</span>
          <VtInput :model-value="profile.email ?? ''" disabled icon="lock" />
          <span class="pt__hint">{{ t('settings.profile.emailHint') }}</span>
        </label>
      </div>

      <label class="pt__field">
        <span class="pt__label">{{ t('settings.profile.fields.bio') }}</span>
        <VtTextarea v-model="draft.bio" :rows="3" @focusout="schedule('bio')" />
      </label>

      <div class="pt__status" :class="{ 'is-saved': savedAt }" role="status">
        <span v-if="savedAt" class="pt__saved"><VtIcon name="check" :size="14" />{{ t(savedAt === 'sso' ? 'settings.profile.savedSso' : 'settings.profile.saved') }}</span>
        <a :href="profile.sso.security" target="_blank" rel="noopener" class="pt__link pt__security">{{ t('settings.profile.security') }}</a>
      </div>
    </template>
    <p v-else class="pt__muted">{{ t('project.loading') }}</p>
  </div>
</template>

<style scoped>
.pt {
  display: grid;
  align-content: start;
  gap: var(--vt-space-5);
}
.pt__photo {
  display: flex;
  align-items: center;
  gap: var(--vt-space-4);
}
.pt__photo-text {
  display: grid;
  justify-items: start;
  gap: var(--vt-space-2);
}
.pt__grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, calc(var(--vt-space-14) * 5)), 1fr));
  gap: var(--vt-space-4);
}
.pt__field {
  display: grid;
  align-content: start;
  gap: var(--vt-space-2);
  min-width: 0;
}
.pt__label {
  margin: 0;
  font: var(--vt-type-body-s-medium);
}
.pt__label.is-required::after {
  content: ' *';
}
.pt__hint,
.pt__muted {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.pt__link {
  color: var(--vt-text-secondary);
  text-decoration: underline;
}
.pt__link:hover {
  color: var(--vt-text-primary);
}
.pt__status {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-3);
  padding: var(--vt-space-3) var(--vt-space-4);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
}
.pt__status.is-saved {
  background: var(--vt-status-success-soft);
}
.pt__saved {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-2);
  color: var(--vt-status-success);
  font: var(--vt-type-body-s-medium);
}
.pt__security {
  margin-left: auto;
  font: var(--vt-type-caption);
}
</style>
