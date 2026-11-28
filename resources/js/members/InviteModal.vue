<script setup lang="ts">
import { computed, ref } from 'vue'
import { VtButton, VtModal, VtSelect, VtTextarea, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { looksLikeEmail, membersApi, splitAddresses, type InviteResult, type Seats } from './api'

/**
 * Invite people (Figma 116:7267): addresses as chips (paste a list), workspace role, the e-mail's
 * language, projects with a project role, a personal note; the seats it will use. Sending keeps
 * the dialog open on a refusal and says why (never a silent failure).
 */
const props = defineProps<{
  slug: string
  workspaceName: string
  seats: Seats
  canInviteAdmins: boolean
  projects: { id: string; name: string }[]
}>()
const open = defineModel<boolean>('open', { default: false })
const emit = defineEmits<{ sent: [result: InviteResult] }>()
const { t } = useI18n()
const { toast } = useToast()

const chips = ref<string[]>([])
const draft = ref('')
const role = ref<'member' | 'admin' | 'guest'>('member')
const locale = ref<string>('auto')
const projectIds = ref<string[]>([])
const projectRole = ref('editor')
const note = ref('')
const sending = ref(false)

const invalid = computed(() => chips.value.filter((c) => !looksLikeEmail(c)))
const valid = computed(() => chips.value.filter(looksLikeEmail))
const newSeats = computed(() => (role.value === 'guest' ? 0 : valid.value.length))

function take(text: string) {
  for (const address of splitAddresses(text)) if (!chips.value.includes(address)) chips.value.push(address)
  draft.value = ''
}
function onKey(event: KeyboardEvent) {
  if (['Enter', ',', ';', ' ', 'Tab'].includes(event.key) && draft.value.trim() !== '') {
    event.preventDefault()
    take(draft.value)
  } else if (event.key === 'Backspace' && draft.value === '') chips.value.pop()
}
function onPaste(event: ClipboardEvent) {
  const text = event.clipboardData?.getData('text') ?? ''
  if (/[\s,;]/.test(text)) {
    event.preventDefault()
    take(text)
  }
}
function toggleProject(id: string, on: boolean) {
  projectIds.value = on ? [...projectIds.value, id] : projectIds.value.filter((x) => x !== id)
}

async function send() {
  if (draft.value.trim() !== '') take(draft.value)
  if (valid.value.length === 0 || invalid.value.length > 0) return
  sending.value = true
  try {
    const { data } = await membersApi(props.slug).invite({
      emails: valid.value,
      role: role.value,
      locale: locale.value === 'auto' ? null : locale.value,
      note: note.value.trim() === '' ? null : note.value.trim(),
      projects: projectIds.value.map((id) => ({ id, role: projectRole.value })),
    })
    emit('sent', data)
    chips.value = []
    note.value = ''
    projectIds.value = []
    open.value = false
  } catch (error) {
    toast({ variant: 'error', title: error instanceof HttpError && error.status === 403 ? t('members.invite.notAllowed') : error instanceof HttpError && error.code === 'invitations_limit' ? t('members.invitations.limit') : t('members.invite.failed') })
  } finally {
    sending.value = false
  }
}

const roles = computed(() => [
  ...(props.canInviteAdmins ? [{ value: 'admin', label: t('members.role.admin') }] : []),
  { value: 'member', label: t('members.role.member') },
  ...(props.canInviteAdmins ? [{ value: 'guest', label: t('members.role.guest') }] : []),
])
const languages = computed(() => [
  { value: 'auto', label: t('members.invite.languageAuto') },
  ...['en', 'hu', 'de', 'ru', 'es'].map((l) => ({ value: l, label: t(`members.language.${l}`) })),
])
const projectRoles = computed(() => ['admin', 'editor', 'commenter', 'viewer'].map((r) => ({ value: r, label: t(`members.projectRole.${r}`) })))
</script>

<template>
  <VtModal v-model:open="open" :title="t('members.invite.title', { workspace: workspaceName })" :close-label="t('shell.dismiss')">
    <form class="inv" novalidate @submit.prevent="send">
      <p class="inv__lead">{{ t('members.invite.lead') }}</p>

      <label class="inv__label" for="invite-emails">{{ t('members.invite.emails') }}</label>
      <div class="inv__chips" :class="{ 'is-invalid': invalid.length > 0 }">
        <span v-for="chip in chips" :key="chip" class="chip" :class="{ 'chip--bad': !looksLikeEmail(chip) }">
          {{ chip }}
          <button type="button" class="chip__x" :aria-label="t('members.invite.removeAddress', { email: chip })" @click="chips = chips.filter((c) => c !== chip)">×</button>
        </span>
        <input
          id="invite-emails"
          v-model="draft"
          class="inv__input"
          type="email"
          autocomplete="off"
          :placeholder="chips.length === 0 ? t('members.invite.emailsPlaceholder') : ''"
          @keydown="onKey"
          @paste="onPaste"
          @blur="draft.trim() !== '' && take(draft)"
        />
      </div>
      <p v-if="invalid.length > 0" class="inv__error" role="alert">{{ t('members.invite.invalid', { email: invalid[0] ?? '' }) }}</p>

      <div class="inv__row">
        <label class="inv__field"><span class="inv__label">{{ t('members.invite.role') }}</span>
          <VtSelect v-model="role" :options="roles" />
        </label>
        <label class="inv__field"><span class="inv__label">{{ t('members.invite.language') }}</span>
          <VtSelect v-model="locale" :options="languages" />
        </label>
      </div>

      <fieldset v-if="projects.length > 0" class="inv__projects">
        <legend class="inv__label">{{ t('members.invite.projects') }}</legend>
        <div class="inv__project-list">
          <label v-for="project in projects" :key="project.id" class="inv__project">
            <input type="checkbox" :checked="projectIds.includes(project.id)" @change="toggleProject(project.id, ($event.target as HTMLInputElement).checked)" />
            <span>{{ project.name }}</span>
          </label>
        </div>
        <label v-if="projectIds.length > 0" class="inv__field"><span class="inv__label">{{ t('members.invite.projectRole') }}</span>
          <VtSelect v-model="projectRole" :options="projectRoles" />
        </label>
      </fieldset>

      <label class="inv__field"><span class="inv__label">{{ t('members.invite.note') }}</span>
        <VtTextarea v-model="note" :rows="2" />
      </label>

      <p class="inv__seats">{{ t('members.invite.seats', { count: newSeats, from: seats.used + seats.pending, to: seats.used + seats.pending + newSeats, max: seats.max }) }}</p>
    </form>
    <template #footer>
      <span class="inv__expiry">{{ t('members.invite.expiry') }}</span>
      <VtButton variant="ghost" @click="open = false">{{ t('actions.cancel') }}</VtButton>
      <VtButton variant="primary" icon="send" :disabled="valid.length === 0 || invalid.length > 0 || sending" @click="send">{{ t('members.invite.send', { count: valid.length }) }}</VtButton>
    </template>
  </VtModal>
</template>

<style scoped>
.inv {
  display: grid;
  gap: var(--vt-space-3);
}
.inv__lead,
.inv__seats,
.inv__expiry {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.inv__seats {
  padding: var(--vt-space-3);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
}
.inv__expiry {
  margin-right: auto;
  color: var(--vt-text-secondary);
}
.inv__label {
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s-medium);
}
.inv__chips {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-1);
  padding: var(--vt-space-2);
  border: 1px solid var(--vt-border-strong);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
}
.inv__chips.is-invalid {
  border-color: var(--vt-status-danger);
}
.inv__input {
  flex: 1;
  min-width: calc(var(--vt-space-14) * 2);
  border: 0;
  outline: none;
  background: none;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
}
.chip {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-1);
  padding: 0 var(--vt-space-2);
  border-radius: var(--vt-radius-full);
  background: var(--vt-accent-soft);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
}
.chip--bad {
  background: var(--vt-status-danger-soft);
}
.chip__x {
  border: 0;
  background: none;
  color: inherit;
  cursor: pointer;
}
.inv__error {
  margin: 0;
  color: var(--vt-status-danger);
  font: var(--vt-type-caption);
}
.inv__row {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: var(--vt-space-3);
}
.inv__field {
  display: grid;
  gap: var(--vt-space-1);
}
.inv__projects {
  display: grid;
  gap: var(--vt-space-2);
  margin: 0;
  padding: 0;
  border: 0;
}
.inv__project-list {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2) var(--vt-space-4);
}
.inv__project {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-2);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
}
@media (max-width: 640px) {
  .inv__row {
    grid-template-columns: 1fr;
  }
}
</style>
