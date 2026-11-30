<script setup lang="ts">
import { nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from '@/i18n'
import IconColourPicker from './IconColourPicker.vue'

/**
 * The icon & colour picker as a floating panel next to a row (M6.10, Figma 152:25740: the sidebar's
 * project menu → "Icon & colour"). Opens beside `anchor`, kept inside the viewport; Esc or a click
 * outside closes it and focus goes back to `origin`. A dialog (non-modal) on the shared menu surface.
 */
const props = defineProps<{ open: boolean; anchor: DOMRect | null; origin: HTMLElement | null; icon: string | null; color: string | null }>()
const emit = defineEmits<{ close: []; 'update:icon': [icon: string | null]; 'update:color': [color: string] }>()
const { t } = useI18n()
const panel = ref<HTMLElement | null>(null)
const pos = ref({ left: 0, top: 0 })

function place() {
  const el = panel.value
  const a = props.anchor
  if (!el || !a) return
  const w = el.offsetWidth
  const h = el.offsetHeight
  const gap = 8
  let left = a.right + gap
  if (left + w > window.innerWidth - gap) left = Math.max(gap, a.left - w - gap)
  if (left + w > window.innerWidth - gap) left = Math.max(gap, window.innerWidth - w - gap)
  const top = Math.max(gap, Math.min(a.top, window.innerHeight - h - gap))
  pos.value = { left, top }
}
/** The picker's messages arrived and it rendered: place it again (its real size) and focus its tab. */
async function onReady() {
  await nextTick()
  place()
  panel.value?.querySelector<HTMLElement>('[role="tab"][aria-selected="true"]')?.focus()
}
function close() {
  emit('close')
  props.origin?.focus()
}
function onKey(event: KeyboardEvent) {
  if (event.key === 'Escape') {
    event.preventDefault()
    event.stopPropagation()
    close()
  }
}
function onPointer(event: PointerEvent) {
  if (panel.value && !panel.value.contains(event.target as Node)) close()
}
watch(
  () => props.open,
  async (open) => {
    document.removeEventListener('pointerdown', onPointer, true)
    if (!open) return
    await nextTick()
    place()
    document.addEventListener('pointerdown', onPointer, true)
  },
  { immediate: true },
)
onBeforeUnmount(() => document.removeEventListener('pointerdown', onPointer, true))
</script>

<template>
  <Teleport to="body">
    <div
      v-if="open"
      ref="panel"
      class="menu-surface fip"
      role="dialog"
      :aria-label="t('sidebar.menu.icon')"
      :style="{ left: `${pos.left}px`, top: `${pos.top}px` }"
      data-testid="floating-icon-picker"
      @keydown="onKey"
    >
      <IconColourPicker :icon="icon" :color="color" @ready="onReady" @update:icon="(v) => emit('update:icon', v)" @update:color="(v) => emit('update:color', v)" />
    </div>
  </Teleport>
</template>

<style scoped>
.fip {
  position: fixed;
  z-index: var(--vt-z-dropdown);
  padding: 0;
  max-width: calc(100vw - var(--vt-space-4));
}
</style>
