// Lumen NORA: the request kinds Nodus can send, and which carriers NORA handles.

export const NORA_KINDS = [
  { value: 'open_ticket', title: 'Open repair ticket' },
  { value: 'add_note', title: 'Add a note to the ticket' },
  { value: 'status', title: 'Ticket status' },
  { value: 'escalate', title: 'Escalate ticket' },
  { value: 'close', title: 'Close ticket' },
  { value: 'open_tickets', title: 'List open tickets for this circuit' },
  { value: 'check_service', title: 'Run service diagnostics' },
  { value: 'utilization', title: 'Traffic utilization (3h / 24h / 7d / 30d)' },
  { value: 'maintenance', title: 'Maintenance windows and GCRs' },
]

export function noraKindLabel(k: string) { return k === 'portal_reply' ? 'Reply to a ticket update' : (NORA_KINDS.find(x => x.value === k)?.title ?? k) }

/** Client-side mirror of config('nora.carriers') so the button only shows where it works. */
export function noraHandles(c: { isp_name?: string | null } | null | undefined): boolean {
  const n = (c?.isp_name ?? '').toLowerCase()
  return ['lumen', 'level3', 'level 3', 'centurylink'].some(x => n.includes(x))
}
