<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { VtButton, VtModal, VtSelect, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { membersApi, type Handover, type MemberRow } from './api'

/**
 * Remove member / leave (Figma 116:8457) — one of the four confirmations (rule 4): what they hold,
 * and a required choice for their open tasks: hand them to someone, or leave them unassigned.
 */
const props = defineProps<{ slug: string; workspaceName: string; member: MemberRow | null; self: boolean; others: MemberRow[] }>()
const emit = defineEmits<{ close: []; done: [] }>()
const { t } = useI18n()
const { toast } = useToast()

const workload = ref<{ open_tasks: number; project_admin: number } | null>(null)
const mode = ref<'reassign' | 'unassign' | null>(null)
const to = ref<string>('')
const busy = ref(false)
const targets = computed(() => props.others.filter((m) => m.role !== 'guest' && m.sub !== props.member?.sub).map((m) => ({ value: m.sub, label: m.name })))

watch(() => props.member, async (member) => {
  workload.value = null
  mode.value = null
  to.value = targets.value[0]?.value ?? ''
  if (!member) return
  try {
    workload.value = (await membersApi(props.slug).workload(member.sub)).data
  } catch {
    toast({ variant: 'error', title: t('members.remove.loadFailed') })
  }
}, { immediate: true })

async function confirm() {
  if (!props.member || mode.value === null) return
  const handover: Handover = mode.value === 'reassign' ? { tasks: 'reassign', to: to.value } : { tasks: 'unassign' }
  busy.value = true
  try {
    const api = membersApi(props.slug)
    await (props.self ? api.leave(handover) : api.remove(props.member.sub, handover))
    emit('done')
  } catch (error) {
    toast({ variant: 'error', title: error instanceof HttpError && error.code === 'last_owner' ? t('members.remove.lastOwner') : t('members.remove.failed') })
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <VtModal
    :open="member !== null"
    :title="self ? t('members.leave.title', { workspace: workspaceName }) : t('members.remove.title', { name: member?.name ?? '', workspace: workspaceName })"
    :close-label="t('shell.dismiss')"
    @update:open="(v) => !v && emit('close')"
  >
    <div class="rm">
      <p class="rm__lead">{{ self ? t('members.leave.lead') : t('members.remove.lead') }}</p>
      <dl class="rm__stats">
        <div class="rm__stat"><dt>{{ t('members.remove.openTasks', { count: workload?.open_tasks ?? 0 }) }}</dt><dd>{{ workload?.open_tasks ?? '–' }}</dd></div>
        <div class="rm__stat"><dt>{{ t('members.remove.projectAdmin', { count: workload?.project_admin ?? 0 }) }}</dt><dd>{{ workload?.project_admin ?? '–' }}</dd></div>
        <div class="rm__stat"><dt>{{ t('members.remove.seat', { count: member?.role === 'guest' ? 0 : 1 }) }}</dt><dd>{{ member?.role === 'guest' ? 0 : 1 }}</dd></div>
      </dl>
      <fieldset class="rm__choice">
        <legend class="rm__question">{{ t('members.remove.question', { count: workload?.open_tasks ?? 0 }) }}</legend>
        <label class="rm__option" :class="{ 'is-on': mode === 'reassign' }">
          <input v-model="mode" type="radio" name="handover" value="reassign" :disabled="targets.length === 0" />
          <span>{{ t('members.remove.reassign') }}</span>
          <VtSelect v-if="mode === 'reassign'" v-model="to" :options="targets" size="sm" :aria-label="t('members.remove.reassignTo')" />
        </label>
        <label class="rm__option" :class="{ 'is-on': mode === 'unassign' }">
          <input v-model="mode" type="radio" name="handover" value="unassign" />
          <span>{{ t('members.remove.unassign') }}</span>
          <span class="rm__hint">{{ t('members.remove.unassignHint') }}</span>
        </label>
      </fieldset>
    </div>
    <template #footer>
      <VtButton variant="ghost" @click="emit('close')">{{ t('actions.cancel') }}</VtButton>
      <VtButton variant="danger" :disabled="mode === null || (mode === 'reassign' && to === '') || busy" @click="confirm">
        {{ self ? t('members.leave.confirm') : t('members.remove.confirm') }}
      </VtButton>
    </template>
  </VtModal>
</template>

<style scoped>
.rm {
  display: grid;
  gap: var(--vt-space-4);
}
.rm__lead {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.rm__stats {
  display: grid;
  grid-template-columns: repeat(3, 1fr);
  gap: var(--vt-space-2);
  margin: 0;
}
.rm__stat {
  display: flex;
  flex-direction: column-reverse;
  padding: var(--vt-space-3);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
}
.rm__stat dd {
  margin: 0;
  font: var(--vt-type-heading-h3);
}
.rm__stat dt {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.rm__choice {
  display: grid;
  gap: var(--vt-space-2);
  margin: 0;
  padding: 0;
  border: 0;
}
.rm__question {
  margin-bottom: var(--vt-space-2);
  font: var(--vt-type-body-s-medium);
}
.rm__option {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  min-height: calc(var(--vt-space-10) + var(--vt-space-1));
  padding: 0 var(--vt-space-3);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  font: var(--vt-type-body-s);
}
.rm__option.is-on {
  border-color: var(--vt-accent);
}
.rm__option > :last-child {
  margin-left: auto;
}
.rm__hint {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
@media (max-width: 640px) {
  .rm__stats {
    grid-template-columns: 1fr;
  }
}
</style>
