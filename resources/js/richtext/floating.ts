/**
 * Places a floating panel (the @ list, the link popover — M6.0 B3/B4) next to an anchor rectangle in
 * viewport coordinates, for `position: fixed`: on its preferred side, flipped to the other side when it
 * does not fit there (and fits better), and shifted to stay inside the viewport by `margin` px — so a
 * panel or a scroll container can never clip it (the same rules as VtDropdown).
 */
export interface Placement {
  top: number
  left: number
  side: 'top' | 'bottom'
}

export interface Box {
  top: number
  bottom: number
  left: number
  width?: number
}

export function placeNear(
  anchor: Box,
  panel: { width: number; height: number },
  viewport: { width: number; height: number },
  { prefer = 'top', offset = 8, margin = 8 }: { prefer?: 'top' | 'bottom'; offset?: number; margin?: number } = {},
): Placement {
  const room = { top: anchor.top - offset - margin, bottom: viewport.height - anchor.bottom - offset - margin }
  const other = prefer === 'top' ? 'bottom' : 'top'
  const side = room[prefer] >= panel.height || room[prefer] >= room[other] ? prefer : other
  const rawTop = side === 'top' ? anchor.top - offset - panel.height : anchor.bottom + offset
  const top = Math.max(margin, Math.min(rawTop, viewport.height - margin - panel.height))
  const left = Math.max(margin, Math.min(anchor.left, viewport.width - margin - panel.width))
  return { top, left, side }
}
