import { onBeforeUnmount, onMounted, watch, type Ref } from 'vue'

/** Which part of a range a day is: an end, inside, or not in it. */
export function rangePart(iso: string, from: string | null, to: string | null): 'end' | 'in' | null {
  if (!from || !to || from > to) return iso === from || iso === to ? 'end' : null
  if (iso === from || iso === to) return 'end'
  return iso > from && iso < to ? 'in' : null
}

/**
 * M6.10 (Figma 153:25953, dev note 5): the start → due range over the design system's date picker,
 * which has no range of its own (docs/handoff/venture-ui-datepicker-range.md): the days get
 * `data-range` (end / in) and `data-preview` (the range the next click would make) — the look is
 * the wrapper's, from tokens. Kept in step with the picker's own re-renders (month changes).
 */
export function useRangeHighlight(root: Ref<HTMLElement | undefined>, range: () => [string | null, string | null], preview: () => [string | null, string | null]) {
  function paint() {
    const [from, to] = range()
    const [pFrom, pTo] = preview()
    root.value?.querySelectorAll<HTMLElement>('[data-iso]').forEach((day) => {
      const iso = day.dataset.iso ?? ''
      const part = rangePart(iso, from, to)
      const next = pFrom && pTo ? rangePart(iso, pFrom, pTo) : null
      if (part) day.dataset.range = part
      else delete day.dataset.range
      if (next) day.dataset.preview = next
      else delete day.dataset.preview
    })
  }
  let observer: MutationObserver | undefined
  onMounted(() => {
    paint()
    if (root.value && typeof MutationObserver !== 'undefined') {
      observer = new MutationObserver(paint)
      observer.observe(root.value, { subtree: true, childList: true, attributeFilter: ['data-iso'] })
    }
  })
  onBeforeUnmount(() => observer?.disconnect())
  watch([range, preview], paint, { flush: 'post' })
}
