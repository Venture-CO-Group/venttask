<script setup lang="ts">
import { computed } from 'vue'
import { VtAvatarStack, VtTooltip } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { namesOf } from '../assignees'

/**
 * M7.2a (Figma 182:28657): the assignees of a task — at most three avatars, the primary first, then
 * "+N" whose tooltip lists the rest. The group's accessible name says who (primary and how many more).
 */
const props = withDefaults(defineProps<{ assignees: string[]; members: { sub: string; name: string }[]; max?: number }>(), { max: 3 })
const { t } = useI18n()

const people = computed(() => namesOf(props.assignees, props.members, t('lanes.formerMember')))
const hidden = computed(() => people.value.slice(props.max))
const label = computed(() =>
  people.value.length === 0 ? t('project.assignee.none') : t('project.assignees.stack', { primary: people.value[0]!.name, others: people.value.length - 1 }),
)
</script>

<template>
  <VtTooltip v-if="hidden.length > 0" placement="top" :describe="false" class="stack" data-testid="assignee-stack">
    <VtAvatarStack :people="people" :max="max" size="sm" :label="label" :overflow-label="(n: number) => t('project.assignees.more', { count: n })" />
    <template #content>
      <span class="stack__rest" data-testid="assignee-stack-rest">
        <span v-for="p in hidden" :key="p.sub">{{ p.name }}</span>
      </span>
    </template>
  </VtTooltip>
  <VtAvatarStack v-else-if="people.length > 0" class="stack" data-testid="assignee-stack" :people="people" :max="max" size="sm" :label="label" />
</template>

<style scoped>
.stack {
  display: inline-flex;
  flex: none;
}
.stack__rest {
  display: flex;
  flex-direction: column;
  white-space: nowrap;
}
</style>
