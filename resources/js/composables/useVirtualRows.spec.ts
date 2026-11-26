import { describe, expect, it } from 'vitest'
import { ref } from 'vue'
import { useVirtualRows } from './useVirtualRows'

describe('useVirtualRows', () => {
  it('renders only the rows in view (plus overscan) out of 2 000, at their offsets', () => {
    const rows = ref(Array.from({ length: 2000 }, (_, i) => ({ id: i, h: i % 10 === 0 ? 40 : 44 })))
    const { visible, total, scrollTop } = useVirtualRows(rows, (r) => r.h, ref(600), 4)

    expect(total.value).toBe(200 * 40 + 1800 * 44)
    expect(visible.value.length).toBeLessThan(30)
    expect(visible.value[0]).toMatchObject({ index: 0, top: 0 })

    // Row 1009 holds y = 44 000 (row 1000 starts at 100·40 + 900·44 = 43 600).
    scrollTop.value = 44_000
    const ids = visible.value.map((v) => v.index)
    expect(Math.min(...ids)).toBe(1009 - 4)
    expect(Math.max(...ids)).toBeLessThan(1035)
    expect(ids.length).toBeLessThan(30)
    expect(visible.value.find((v) => v.index === 1009)!.top).toBe(101 * 40 + 908 * 44)
  })

  it('tells how far to scroll to show a row', () => {
    const rows = ref(Array.from({ length: 100 }, () => ({ h: 50 })))
    const { scrollFor } = useVirtualRows(rows, (r) => r.h, ref(500))
    expect(scrollFor(3)).toBeNull()
    expect(scrollFor(20)).toBe(21 * 50 - 500)
  })
})
