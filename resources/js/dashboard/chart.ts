/**
 * M6.3 N9 — geometry of the hand-made SVG charts (PHASE "Dashboard-grafikonok: döntés": no chart
 * library). Pure functions, so the drawing is tested without a browser.
 */

/** A round top for the y axis: 1, 2, 5 × 10ⁿ at or above the largest value (at least 4). */
export function niceMax(value: number): number {
  if (value <= 4) return 4
  const power = 10 ** Math.floor(Math.log10(value))
  for (const step of [1, 2, 5, 10]) {
    if (step * power >= value) return step * power
  }
  return 10 * power
}

/** The polyline of a series across the width; y grows downwards (SVG). */
export function linePoints(values: number[], width: number, height: number, max: number): string {
  if (values.length === 0) return ''
  const stepX = values.length > 1 ? width / (values.length - 1) : 0
  return values.map((v, i) => `${round(i * stepX)},${round(height - (Math.max(0, v) / Math.max(max, 1)) * height)}`).join(' ')
}

/** Evenly spaced horizontal grid lines (their y), top to bottom, `count` of them. */
export function gridLines(height: number, count = 5): number[] {
  return Array.from({ length: count }, (_, i) => round((height / (count - 1)) * i))
}

const round = (n: number) => Math.round(n * 10) / 10
