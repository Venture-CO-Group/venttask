import { computed, ref, type Ref } from 'vue'

/**
 * Windowing for rows of known heights (M1.2: 2 000 rows stay smooth): only the rows in view, plus
 * an overscan, are rendered; each sits at its offset. Fixed heights keep it O(log n) and jank-free.
 */
export function useVirtualRows<T>(rows: Ref<T[]>, heightOf: (row: T) => number, viewport: Ref<number>, overscan = 8) {
  const scrollTop = ref(0)

  const offsets = computed(() => {
    const result = new Array<number>(rows.value.length + 1)
    result[0] = 0
    rows.value.forEach((row, i) => (result[i + 1] = result[i]! + heightOf(row)))
    return result
  })
  const total = computed(() => offsets.value[rows.value.length] ?? 0)

  /** First row whose bottom is below y (binary search). */
  function indexAt(y: number): number {
    let lo = 0
    let hi = rows.value.length - 1
    while (lo < hi) {
      const mid = (lo + hi) >> 1
      if (offsets.value[mid + 1]! <= y) lo = mid + 1
      else hi = mid
    }
    return Math.max(0, lo)
  }

  const visible = computed(() => {
    if (rows.value.length === 0) return []
    const first = Math.max(0, indexAt(scrollTop.value) - overscan)
    const last = Math.min(rows.value.length - 1, indexAt(scrollTop.value + viewport.value) + overscan)
    const out: { row: T; index: number; top: number }[] = []
    for (let i = first; i <= last; i++) out.push({ row: rows.value[i]!, index: i, top: offsets.value[i]! })
    return out
  })

  const onScroll = (event: Event) => (scrollTop.value = (event.target as HTMLElement).scrollTop)

  /** The scroll position that brings row `index` into view (or null when it already is). */
  function scrollFor(index: number): number | null {
    const top = offsets.value[index] ?? 0
    const bottom = offsets.value[index + 1] ?? top
    if (top < scrollTop.value) return top
    if (bottom > scrollTop.value + viewport.value) return bottom - viewport.value
    return null
  }

  return { visible, total, onScroll, scrollTop, scrollFor }
}
