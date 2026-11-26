/**
 * The same fractional-index keys as the server (App\Modules\Platform\Domain\FractionalIndex): an
 * integer part whose first character gives its length ('a' = 2, 'b' = 3, …; 'Z' = 2 on the negative
 * side) plus an optional fraction. Used for an optimistic move: the row lands where it was dropped
 * at once; the server's key replaces it.
 */
const DIGITS = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz'
const BASE = 62
const SMALLEST = 'A' + '0'.repeat(26)

const value = (digit: string): number => DIGITS.indexOf(digit)

function integerLength(head: string): number {
  if (head >= 'a' && head <= 'z') return head.charCodeAt(0) - 97 + 2
  if (head >= 'A' && head <= 'Z') return 90 - head.charCodeAt(0) + 2
  throw new Error('Not a position key.')
}

function integerPart(key: string): string {
  const length = integerLength(key[0]!)
  if (length > key.length) throw new Error('Not a position key.')
  return key.slice(0, length)
}

function validate(key: string): void {
  if (key === SMALLEST || !/^[0-9A-Za-z]+$/.test(key)) throw new Error('Not a position key.')
  if (key.slice(integerPart(key).length).endsWith('0')) throw new Error('Not a position key.')
}

function increment(integer: string): string | null {
  const head = integer[0]!
  const digits = integer.slice(1).split('')
  for (let i = digits.length - 1; i >= 0; i--) {
    const next = value(digits[i]!) + 1
    if (next < BASE) {
      digits[i] = DIGITS[next]!
      return head + digits.join('')
    }
    digits[i] = '0'
  }
  if (head === 'Z') return 'a0'
  if (head === 'z') return null
  const newHead = String.fromCharCode(head.charCodeAt(0) + 1)
  if (newHead > 'a') digits.push('0')
  else digits.pop()
  return newHead + digits.join('')
}

function decrement(integer: string): string | null {
  const head = integer[0]!
  const digits = integer.slice(1).split('')
  for (let i = digits.length - 1; i >= 0; i--) {
    const previous = value(digits[i]!) - 1
    if (previous >= 0) {
      digits[i] = DIGITS[previous]!
      return head + digits.join('')
    }
    digits[i] = 'z'
  }
  if (head === 'a') return 'Zz'
  if (head === 'A') return null
  const newHead = String.fromCharCode(head.charCodeAt(0) - 1)
  if (newHead < 'Z') digits.push('z')
  else digits.pop()
  return newHead + digits.join('')
}

function midpoint(a: string, b: string | null): string {
  if (b !== null) {
    let n = 0
    while (n < b.length && (a[n] ?? '0') === b[n]) n++
    if (n > 0) return b.slice(0, n) + midpoint(a.slice(n), b.slice(n))
  }
  const da = a === '' ? 0 : value(a[0]!)
  const db = b === null ? BASE : value(b[0]!)
  if (db - da > 1) return DIGITS[Math.round((da + db) / 2)]!
  if (b !== null && b.length > 1) return b[0]!
  return DIGITS[da]! + midpoint(a.slice(1), null)
}

function between(lower: string | null, upper: string | null): string {
  if (lower !== null) validate(lower)
  if (upper !== null) validate(upper)
  if (lower !== null && upper !== null && lower >= upper) throw new Error('Neighbours out of order.')
  if (lower === null) {
    if (upper === null) return 'a0'
    const integer = integerPart(upper)
    if (integer === SMALLEST) return integer + midpoint('', upper.slice(integer.length))
    if (integer < upper) return integer
    const decremented = decrement(integer)
    if (decremented === null) throw new Error('No key fits before the smallest one.')
    return decremented
  }
  const integer = integerPart(lower)
  const fraction = lower.slice(integer.length)
  if (upper === null) return increment(integer) ?? integer + midpoint(fraction, null)
  const upperInteger = integerPart(upper)
  if (integer === upperInteger) return integer + midpoint(fraction, upper.slice(upperInteger.length))
  const incremented = increment(integer)
  if (incremented !== null && incremented < upper) return incremented
  return integer + midpoint(fraction, null)
}

/**
 * A key between two neighbours. Display only — it never fails: should the neighbours be odd (out
 * of order, or not keys at all), the row still lands right after the lower one until the server's
 * key arrives.
 */
export function keyBetween(lower: string | null, upper: string | null): string {
  try {
    return between(lower, upper)
  } catch {
    return `${lower ?? ''}~` // '~' sorts after every digit: just after the lower neighbour
  }
}
