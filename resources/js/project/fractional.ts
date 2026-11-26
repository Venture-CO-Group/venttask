/**
 * The same fractional-index keys as the server (App\Modules\Platform\Domain\FractionalIndex), for
 * an optimistic move: the row lands where it was dropped at once; the server's key replaces it.
 */
const DIGITS = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz'
const BASE = 62

const value = (digit: string): number => DIGITS.indexOf(digit)

function midpoint(a: string, b: string | null): string {
  if (b !== null) {
    let n = 0
    while (n < b.length && (a[n] ?? '0') === b[n]) n++
    if (n > 0) return b.slice(0, n) + midpoint(a.slice(n), b.slice(n))
  }
  const da = a === '' ? 0 : value(a[0]!)
  const db = b === null ? BASE : value(b[0]!)
  if (db - da > 1) return DIGITS[Math.floor((da + db) / 2)]!
  if (b !== null && b.length > 1) return b[0]!
  return DIGITS[da]! + midpoint(a.slice(1), null)
}

export function keyBetween(lower: string | null, upper: string | null): string {
  if (lower !== null && upper !== null && lower >= upper) return lower + 'V'
  return midpoint(lower ?? '', upper)
}
