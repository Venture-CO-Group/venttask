import { idempotencyKey, requestJson } from '@/http'
import type { RichDoc } from '@/richtext/types'

/** M6.6 E4: a proofing pin on a clean image, with its thread. */
export interface ProofPin {
  id: string
  number: number
  x: number
  y: number
  resolved: boolean
  created_by: { sub: string; name: string }
  created_at: string
  /** The subtask it became; both null when the viewer may not see it. */
  subtask: { id: string | null; title: string | null } | null
  comments: { id: string; author: { sub: string; name: string }; body: RichDoc; created_at: string }[]
  can: { reply: boolean; resolve: boolean; subtask: boolean; delete: boolean }
}

/**
 * M6.10 (Figma 159:26541, dev note 5): a pin's fill — accent open, danger needs change, info a
 * question, success resolved; the number on it is always dark (bg/base). A pin is open or
 * resolved today; "needs change" and "question" have no control yet (HUMAN-QUEUE H66).
 */
export type PinTone = 'accent' | 'danger' | 'info' | 'success'
export function pinTone(pin: Pick<ProofPin, 'resolved'>): PinTone {
  return pin.resolved ? 'success' : 'accent'
}

/** M6.6 E4 (Figma 145:24140): proofing pins on an image and their threads. */
export function pinsApi(slug: string) {
  const base = `/api/v1/w/${encodeURIComponent(slug)}`
  return {
    list: (fileId: string) => requestJson<{ data: ProofPin[]; meta: { proofable: boolean; can_pin: boolean } }>('GET', `${base}/files/${fileId}/pins`),
    create: (fileId: string, x: number, y: number, body: RichDoc) => requestJson<{ data: { id: string; number: number } }>('POST', `${base}/files/${fileId}/pins`, { x, y, body }, idempotencyKey()),
    reply: (pinId: string, body: RichDoc) => requestJson<{ data: { id: string } }>('POST', `${base}/pins/${pinId}/comments`, { body }, idempotencyKey()),
    resolve: (pinId: string, on: boolean) => requestJson(on ? 'PUT' : 'DELETE', `${base}/pins/${pinId}/resolve`),
    subtask: (pinId: string) => requestJson<{ data: { id: string; title: string } }>('POST', `${base}/pins/${pinId}/subtask`),
    remove: (pinId: string) => requestJson<{ undo_token: string }>('DELETE', `${base}/pins/${pinId}`),
  }
}

/** Plain text (from a textarea) as a Tiptap document: one paragraph per line, never HTML. */
export function plainDoc(text: string): RichDoc {
  return { type: 'doc', content: text.trim().split(/\n+/).map((line) => ({ type: 'paragraph', content: [{ type: 'text', text: line }] })) } as RichDoc
}
