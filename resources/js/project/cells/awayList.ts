import { useAwayWarning } from '@/settings/away'
import type { Member } from '../types'

/**
 * M6.1 with M7.2a: a person newly added to the list who is out of office is assigned anyway; the
 * warning offers the person who covers — taking the absent one's place in the list (or just leaving,
 * if the cover is already on it).
 */
export function useAssigneeAwayWarning() {
  const warnAway = useAwayWarning()
  return (members: Member[], before: string[], after: string[], replace: (list: string[]) => void): void => {
    const added = after.filter((sub) => !before.includes(sub))
    if (added.length !== 1) return
    const sub = added[0]!
    warnAway(members.find((m) => m.sub === sub), (delegate) =>
      replace(after.includes(delegate) ? after.filter((s) => s !== sub) : after.map((s) => (s === sub ? delegate : s))),
    )
  }
}
