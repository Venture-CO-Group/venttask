import { usePage } from '@inertiajs/vue3'
import type { ShellProps } from '@/shell'

/**
 * M7.11 (ADR-0024): whether the task description is edited together here — the server's flag
 * (venttask.features.crdt, off by default) shared with the shell, for the workspace open in the
 * page. No Yjs here: the CRDT chunk loads only when this says yes. Outside an Inertia page (tests,
 * widgets) it is off, and the classic editor stays.
 */
export function crdtWorkspace(slug: string): { id: string; slug: string } | null {
  try {
    const shell = usePage<{ shell: ShellProps | null }>().props.shell
    if (!shell?.crdt) return null
    const workspace = shell.workspaces.find((w) => w.slug === slug)
    return workspace ? { id: workspace.id, slug } : null
  } catch {
    return null
  }
}
