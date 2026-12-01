<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { VtIcon } from '@venture-co-group/ui'
import { loadNamespace, useI18n } from '@/i18n'
import { PICKER_EMOJI, PICKER_GLYPHS, PROJECT_COLORS, emojiWords, type PickerGlyph } from './picker'
import { isGlyphIcon } from './marks'

/**
 * The icon & colour picker (M6.10, Figma 152:25740 + dev note 2 of 152:25876) — one panel used in New
 * project, the project settings and the sidebar's project menu. Emoji tab (search by the emoji's
 * words, in the person's language), Icons tab (Venture glyphs), None; below, the ten colour tokens
 * (selected: a 2 px text/primary ring). Every choice is emitted at once; the host saves it.
 */
const props = withDefaults(defineProps<{ icon?: string | null; color?: string | null }>(), { icon: null, color: null })
const emit = defineEmits<{ 'update:icon': [icon: string | null]; 'update:color': [color: string]; ready: [] }>()
const { t } = useI18n()
// The names and search words come with the picker (lang/*/iconpicker.json), not with every page.
const ready = ref(false)
onMounted(async () => {
  await loadNamespace('iconpicker').catch(() => undefined)
  ready.value = true
  emit('ready')
})

type Tab = 'emoji' | 'icons'
const tab = ref<Tab>(isGlyphIcon(props.icon) ? 'icons' : 'emoji')
const query = ref('')

const fold = (s: string) => s.normalize('NFD').replace(/\p{M}/gu, '').toLocaleLowerCase()
const emoji = computed(() =>
  PICKER_EMOJI.map(([id, char]) => {
    const words = emojiWords(t(`iconpicker.emoji.${id}`))
    return { id, char, label: words[0] ?? id, words: words.map(fold) }
  }),
)
const shownEmoji = computed(() => {
  const q = fold(query.value.trim())
  return q === '' ? emoji.value : emoji.value.filter((e) => e.words.some((w) => w.includes(q)))
})
const glyphs = computed(() => PICKER_GLYPHS.map((name) => ({ name, label: t(`iconpicker.glyph.${name}`) })))
const colours = computed(() => PROJECT_COLORS.map((token) => ({ token, label: t(`iconpicker.colours.${token}`) })))
const currentColour = computed(() => ((PROJECT_COLORS as readonly string[]).includes(props.color ?? '') ? props.color : 'task'))

function pick(icon: string | null) {
  if (icon !== props.icon) emit('update:icon', icon)
}
function pickColour(token: string) {
  if (token !== props.color) emit('update:color', token)
}

/** ← → ↑ ↓ move between the cells of a grid (8 per row), Home / End to the ends. */
function onGridKey(event: KeyboardEvent) {
  const cells = Array.from((event.currentTarget as HTMLElement).querySelectorAll<HTMLButtonElement>('button'))
  const at = cells.indexOf(document.activeElement as HTMLButtonElement)
  if (at < 0) return
  const step: Record<string, number> = { ArrowRight: 1, ArrowLeft: -1, ArrowDown: 8, ArrowUp: -8 }
  let next = at + (step[event.key] ?? 0)
  if (event.key === 'Home') next = 0
  else if (event.key === 'End') next = cells.length - 1
  else if (!(event.key in step)) return
  event.preventDefault()
  cells[Math.max(0, Math.min(cells.length - 1, next))]?.focus()
}
function onColourKey(event: KeyboardEvent, index: number) {
  const step = event.key === 'ArrowRight' || event.key === 'ArrowDown' ? 1 : event.key === 'ArrowLeft' || event.key === 'ArrowUp' ? -1 : 0
  if (step === 0) return
  event.preventDefault()
  const next = (index + step + PROJECT_COLORS.length) % PROJECT_COLORS.length
  pickColour(PROJECT_COLORS[next])
  ;((event.currentTarget as HTMLElement).parentElement?.children[next] as HTMLElement | undefined)?.focus()
}
const glyphName = (name: PickerGlyph) => name
</script>

<template>
  <div v-if="ready" class="icp" data-testid="icon-colour-picker">
    <div class="icp__tabs" role="tablist" :aria-label="t('projectSettings.general.icon')">
      <button type="button" role="tab" class="icp__chip" :aria-selected="tab === 'emoji'" data-testid="icp-tab-emoji" @click="tab = 'emoji'">{{ t('iconpicker.tabs.emoji') }}</button>
      <button type="button" role="tab" class="icp__chip" :aria-selected="tab === 'icons'" data-testid="icp-tab-icons" @click="tab = 'icons'">{{ t('iconpicker.tabs.icons') }}</button>
      <button type="button" class="icp__chip" :aria-pressed="icon === null" data-testid="icp-none" @click="pick(null)">{{ t('iconpicker.none') }}</button>
    </div>

    <template v-if="tab === 'emoji'">
      <label class="icp__search">
        <VtIcon name="search" :size="14" />
        <input v-model="query" type="search" class="icp__query" :placeholder="t('iconpicker.search')" :aria-label="t('iconpicker.search')" data-testid="icp-search" />
      </label>
      <div v-if="shownEmoji.length" class="icp__grid" role="group" :aria-label="t('iconpicker.emojiGroup')" @keydown="onGridKey">
        <button
          v-for="e in shownEmoji"
          :key="e.id"
          type="button"
          class="icp__cell"
          :aria-pressed="icon === e.char"
          :aria-label="e.label"
          :title="e.label"
          :data-testid="`icp-emoji-${e.id}`"
          @click="pick(e.char)"
        >
          <span aria-hidden="true">{{ e.char }}</span>
        </button>
      </div>
      <p v-else class="icp__empty" role="status">{{ t('iconpicker.noMatch') }}</p>
    </template>
    <div v-else class="icp__grid" role="group" :aria-label="t('iconpicker.iconGroup')" @keydown="onGridKey">
      <button
        v-for="g in glyphs"
        :key="g.name"
        type="button"
        class="icp__cell"
        :aria-pressed="icon === g.name"
        :aria-label="g.label"
        :title="g.label"
        :data-testid="`icp-glyph-${g.name}`"
        @click="pick(g.name)"
      >
        <VtIcon :name="glyphName(g.name)" :size="16" />
      </button>
    </div>

    <p id="icp-colour" class="icp__overline">{{ t('iconpicker.colour') }}</p>
    <div class="icp__colours" role="radiogroup" aria-labelledby="icp-colour">
      <button
        v-for="(c, i) in colours"
        :key="c.token"
        type="button"
        role="radio"
        class="icp__swatch"
        :style="{ background: `var(--vt-app-${c.token})` }"
        :aria-checked="currentColour === c.token"
        :tabindex="currentColour === c.token ? 0 : -1"
        :aria-label="c.label"
        :title="c.label"
        :data-testid="`icp-colour-${c.token}`"
        @click="pickColour(c.token)"
        @keydown="onColourKey($event, i)"
      />
    </div>
  </div>
</template>

<style scoped>
.icp {
  display: flex;
  flex-direction: column;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  width: calc(var(--vt-space-10) * 8);
  max-width: 100%;
  box-sizing: border-box;
  padding: var(--vt-space-3);
}
.icp__tabs {
  display: flex;
  gap: calc(var(--vt-space-1) + var(--vt-space-1) / 2);
}
.icp__chip {
  all: unset;
  box-sizing: border-box;
  display: inline-flex;
  align-items: center;
  height: var(--vt-space-8);
  padding: 0 var(--vt-space-3);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-full);
  background: var(--vt-surface-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s-medium);
  cursor: pointer;
}
.icp__chip[aria-selected='true'],
.icp__chip[aria-pressed='true'] {
  border-color: var(--vt-accent-line);
  background: var(--vt-accent-soft);
  color: var(--vt-text-primary);
}
.icp__search {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  padding: calc(var(--vt-space-1) + var(--vt-space-1) / 2) calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  border: 1px solid var(--vt-border);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-2);
  color: var(--vt-text-tertiary);
}
.icp__search:focus-within {
  border-color: var(--vt-accent);
}
.icp__query {
  all: unset;
  flex: 1;
  min-width: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
}
.icp__query::placeholder {
  color: var(--vt-text-tertiary);
}
.icp__grid {
  display: grid;
  grid-template-columns: repeat(8, var(--vt-space-8));
  justify-content: space-between;
  gap: var(--vt-space-1);
}
.icp__cell {
  all: unset;
  box-sizing: border-box;
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-8);
  height: var(--vt-space-8);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-m);
  cursor: pointer;
}
.icp__cell:hover,
.icp__cell[aria-pressed='true'] {
  background: var(--vt-surface-hover);
}
.icp__cell[aria-pressed='true'] {
  box-shadow: inset 0 0 0 1px var(--vt-accent-line);
}
.icp__empty {
  margin: 0;
  padding: var(--vt-space-2) 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.icp__overline {
  margin: 0;
  /* H43: text/tertiary in Figma; secondary keeps AA on surface/1. */
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  letter-spacing: var(--vt-type-overline-tracking);
  text-transform: uppercase;
}
.icp__colours {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
}
.icp__swatch {
  all: unset;
  box-sizing: border-box;
  width: var(--vt-space-6);
  height: var(--vt-space-6);
  border-radius: var(--vt-radius-full);
  cursor: pointer;
}
.icp__swatch[aria-checked='true'] {
  border: 2px solid var(--vt-text-primary);
}
.icp__chip:focus-visible,
.icp__cell:focus-visible,
.icp__swatch:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
</style>
