<script setup lang="ts">
import NoraComposeDialog from '@/components/NoraComposeDialog.vue'
import type { LumenStatus } from '@/components/LumenTicketStatus.vue'
import { api } from '@/composables/useApi'
import { useAuthStore } from '@/stores/auth'
import { formatDateTime } from '@/utils/datetime'
import { NORA_KINDS } from '@/utils/nora'

definePage({ meta: { layout: 'default', requiresAdmin: true } })

interface Reply { id: number; from_address: string | null; authenticated: boolean; subject: string | null; received_at: string; ticket_number: string | null; body: string | null; lumen_status?: LumenStatus | null; circuit?: Req['circuit'] }
interface Req {
  id: number
  kind: string
  subject: string
  body: string
  impact: string | null
  sent_by: string | null
  sent_at: string
  ticket_number: string | null
  replied_at: string | null
  circuit: { id: number; isp_name: string | null; circuit_id: string; status: string; isp_ticket: string | null; site: { id: number; name: string } | null } | null
  replies: Reply[]
}
interface Mailbox {
  status: {
    configured: boolean
    enabled: boolean
    mailbox: string | null
    nora_address: string
    last_read_through: string | null
    read_ok_at: string | null
    read_error: { at: string; message: string } | null
    poll_seconds: number
    last_send: { at: string; ok: boolean; error?: string } | null
  }
  requests: Req[]
  unmatched: Reply[]
}

// One email as the reading pane shows it, whichever way it went.
interface Msg {
  key: string
  out: boolean
  fromName: string
  fromAddr: string
  to: string
  at: string
  subject: string
  body: string
  kind?: string
  impact?: string | null
  verified?: boolean
  unmatched?: boolean
  ticket?: string | null
  status?: LumenStatus | null

  // A status check Lumen never answered. Runs of these fold to one line.
  unanswered?: boolean
}

// A conversation: the requests that share a ticket number (or one request with no
// ticket yet), every reply to them, and any untied Lumen mail naming that ticket.
interface Thread {
  key: string
  subject: string
  kind: string | null
  circuit: Req['circuit']
  ticket: string | null
  state: 'awaiting' | 'replied' | 'notice' | 'unmatched'
  lastAt: string
  messages: Msg[]
}

const auth = useAuthStore()
const data = ref<Mailbox | null>(null)
const loading = ref(false)
const error = ref('')

// The chips report what last HAPPENED (Graph answered a read, Graph accepted a
// send), not what is configured: filled-in credentials stayed "connected" through
// an expired secret or a revoked mailbox permission.
const mailboxChip = computed(() => {
  const st = data.value?.status
  if (!st)
    return null
  if (!st.configured)
    return { color: 'error', text: 'Mailbox not configured' }
  if (!st.enabled)
    return { color: 'secondary', text: 'Mailbox not read (NORA off)' }
  const ok = st.read_ok_at ? Date.parse(st.read_ok_at) : 0
  if (st.read_error && Date.parse(st.read_error.at) > ok)
    return { color: 'error', text: 'Mailbox read failing', detail: st.read_error.message }
  if (!ok)
    return { color: 'secondary', text: 'Mailbox not read yet' }
  if (Date.now() - ok > (st.poll_seconds * 3 + 60) * 1000)
    return { color: 'error', text: `Mailbox not read since ${formatDateTime(st.read_ok_at!)}` }

  return { color: 'success', text: `Mailbox connected · read ${formatDateTime(st.read_ok_at!)}` }
})

const sendChip = computed(() => {
  const st = data.value?.status
  if (!st)
    return null
  if (!st.enabled)
    return { color: 'warning', text: 'Sending off' }
  if (!st.last_send)
    return { color: 'secondary', text: 'Sending on · nothing sent yet' }
  if (!st.last_send.ok)
    return { color: 'error', text: `Last send failed ${formatDateTime(st.last_send.at)}`, detail: st.last_send.error }

  return { color: 'success', text: `Sending on · last send accepted ${formatDateTime(st.last_send.at)}` }
})

const kindLabel: Record<string, string> = {
  open_ticket: 'Open repair ticket',
  check_service: 'Service check',
  status: 'Ticket status',
  escalate: 'Escalation',
  close: 'Close ticket',
  add_note: 'Ticket note',
  open_tickets: 'Open tickets',
  utilization: 'Utilization',
  maintenance: 'Maintenance',
  info_reply: 'Information reply',
}

const t = (s: string) => Date.parse(s) || 0

const threads = computed<Thread[]>(() => {
  const d = data.value
  if (!d)
    return []
  const mailbox = d.status.mailbox || 'NOC mailbox'
  const nora = d.status.nora_address
  const byKey = new Map<string, Thread>()

  // Oldest first, so a conversation's subject is the request that opened it.
  const sorted = [...d.requests].sort((a, b) => t(a.sent_at) - t(b.sent_at))

  // One conversation per Lumen ticket. The ticket comes from the request itself, from
  // the subject Nodus wrote ("Ticket status — 35193346"), or from Lumen's verified reply.
  const ticketOf = new Map<number, string>()
  for (const r of sorted) {
    const tk = r.ticket_number
      ?? r.subject?.match(/—\s*(\d{7,9})\s*$/)?.[1]
      ?? r.replies.find(rp => rp.authenticated && rp.ticket_number)?.ticket_number

    if (tk)
      ticketOf.set(r.id, tk)
  }

  // A request sent before the ticket number was known (the first service check, a note)
  // joins the ticket on the same circuit nearest in time, within three days. Further
  // than that it is a different matter and stays a conversation about the circuit.
  const NEAR = 3 * 86400 * 1000
  const keyOf = (r: Req): string => {
    const own = ticketOf.get(r.id)
    if (own)
      return `t:${own}`
    if (!r.circuit)
      return `r:${r.id}`

    let best: string | null = null
    let gap = NEAR
    for (const o of sorted) {
      const tk = ticketOf.get(o.id)
      const g = Math.abs(t(o.sent_at) - t(r.sent_at))
      if (tk && o.circuit?.id === r.circuit.id && g <= gap) {
        best = tk
        gap = g
      }
    }

    return best ? `t:${best}` : `c:${r.circuit.id}`
  }

  for (const r of sorted) {
    const key = keyOf(r)
    let th = byKey.get(key)
    if (!th) {
      th = { key, subject: key.startsWith('t:') ? `Lumen ticket ${key.slice(2)}` : r.subject, kind: r.kind, circuit: r.circuit, ticket: key.startsWith('t:') ? key.slice(2) : null, state: 'awaiting', lastAt: r.sent_at, messages: [] }
      byKey.set(key, th)
    }
    th.kind = r.kind
    th.circuit = th.circuit ?? r.circuit
    th.messages.push({ key: `s${r.id}`, out: true, fromName: r.sent_by ? `${r.sent_by} via NOC` : 'NOC mailbox', fromAddr: mailbox, to: nora, at: r.sent_at, subject: r.subject, body: r.body, kind: r.kind, impact: r.impact, unanswered: r.kind === 'status' && !r.replies.length && !r.replied_at })
    for (const rp of r.replies) {
      if (rp.authenticated)
        th.ticket = th.ticket ?? rp.ticket_number
      th.messages.push(inbound(rp, mailbox))
    }

    // The newest request decides whether the conversation still waits on Lumen.
    th.state = r.replies.length || r.replied_at ? 'replied' : 'awaiting'
  }

  for (const rp of d.unmatched) {
    // Only verified Lumen mail may join a conversation by ticket number; anyone can
    // type a ticket number into an email, so unverified mail stays on its own.
    const tk = rp.ticket_number && rp.authenticated ? byKey.get(`t:${rp.ticket_number}`) : undefined
    if (tk) {
      tk.messages.push({ ...inbound(rp, mailbox), unmatched: true })
      continue
    }

    // A notice Lumen sent on its own (ticket updated, ticket closed, potential trouble)
    // about a circuit Nodus identified. Notices on one ticket read as one conversation.
    if (rp.authenticated && rp.circuit) {
      const nk = `n:${rp.ticket_number ?? `c${rp.circuit.id}`}`
      const nt = byKey.get(nk)
      if (nt) {
        nt.messages.push(inbound(rp, mailbox))
        continue
      }
      byKey.set(nk, { key: nk, subject: rp.subject || '(no subject)', kind: null, circuit: rp.circuit, ticket: rp.ticket_number, state: 'notice', lastAt: rp.received_at, messages: [inbound(rp, mailbox)] })
      continue
    }
    byKey.set(`u:${rp.id}`, { key: `u:${rp.id}`, subject: rp.subject || '(no subject)', kind: null, circuit: null, ticket: rp.ticket_number, state: 'unmatched', lastAt: rp.received_at, messages: [inbound(rp, mailbox)] })
  }

  const out = [...byKey.values()]
  for (const th of out) {
    th.messages.sort((a, b) => t(a.at) - t(b.at))

    const last = th.messages[th.messages.length - 1]

    th.lastAt = last.at

    // Verified Lumen wrote last (a reply, or untied mail naming the ticket): nothing is pending.
    if (th.state === 'awaiting' && !last.out && last.verified)
      th.state = 'replied'
  }

  return out.sort((a, b) => t(b.lastAt) - t(a.lastAt))
})

function inbound(rp: Reply, mailbox: string): Msg {
  return { key: `r${rp.id}`, out: false, fromName: rp.authenticated ? 'Lumen NORA' : (rp.from_address ?? 'Unknown sender'), fromAddr: rp.from_address ?? '—', to: mailbox, at: rp.received_at, subject: rp.subject || '(no subject)', body: rp.body ?? '', verified: rp.authenticated, ticket: rp.ticket_number, status: rp.lumen_status ?? null }
}

// ── List: filter + search ────────────────────────────────────────────────
const FILTERS = ['all', 'awaiting', 'replied', 'notice', 'unmatched'] as const

const FILTER_META: Record<typeof FILTERS[number], { label: string; icon: string }> = {
  all: { label: 'All mail', icon: 'ri-mail-line' },
  awaiting: { label: 'Awaiting reply', icon: 'ri-time-line' },
  replied: { label: 'Replied', icon: 'ri-reply-line' },
  notice: { label: 'Lumen notices', icon: 'ri-notification-3-line' },
  unmatched: { label: 'Unmatched', icon: 'ri-question-line' },
}

const filter = ref<typeof FILTERS[number]>('all')
const search = ref('')

const counts = computed(() => ({
  all: threads.value.length,
  awaiting: threads.value.filter(x => x.state === 'awaiting').length,
  replied: threads.value.filter(x => x.state === 'replied').length,
  notice: threads.value.filter(x => x.state === 'notice').length,
  unmatched: threads.value.filter(x => x.state === 'unmatched').length,
}))

const visible = computed(() => {
  const q = search.value.trim().toLowerCase()

  return threads.value.filter(th => {
    if (filter.value !== 'all' && th.state !== filter.value)
      return false
    if (!q)
      return true
    const hay = [th.subject, th.ticket, th.circuit?.circuit_id, th.circuit?.site?.name, th.circuit?.isp_name, ...th.messages.flatMap(m => [m.body, m.fromAddr, m.subject])].join(' ').toLowerCase()

    return hay.includes(q)
  })
})

// ── Read state (per browser) ─────────────────────────────────────────────
const SEEN_KEY = 'nodus:nora-seen'
const seen = ref<Record<string, string>>(JSON.parse(localStorage.getItem(SEEN_KEY) || '{}'))
const isUnread = (th: Thread) => !seen.value[th.key] || t(seen.value[th.key]) < t(th.lastAt)
function markSeen(th: Thread) {
  seen.value = { ...seen.value, [th.key]: th.lastAt }
  localStorage.setItem(SEEN_KEY, JSON.stringify(seen.value))
}

// ── Selection + reading pane ─────────────────────────────────────────────
const selectedKey = ref<string | null>(null)
const selected = computed(() => threads.value.find(x => x.key === selectedKey.value) ?? null)

// The conversation's current Lumen status: the newest VERIFIED reply that carries one.
const threadStatus = computed(() => [...(selected.value?.messages ?? [])].reverse().find(m => !m.out && m.verified && m.status)?.status ?? null)
const expanded = ref<Set<string>>(new Set())
const quotesShown = ref<Set<string>>(new Set())

// The reading pane's rows. Status checks Lumen never answered say nothing new, and the
// automatic ones pile up, so each run of them folds to one line that opens on a click.
// The newest message is never folded: it is what the conversation is waiting on.
type Row = { fold: false, key: string, m: Msg } | { fold: true, key: string, msgs: Msg[] }
const unfolded = ref<Set<string>>(new Set())
const rows = computed<Row[]>(() => {
  const ms = selected.value?.messages ?? []
  const out: Row[] = []
  let run: Msg[] = []
  const flush = () => {
    if (run.length > 1 && !unfolded.value.has(run[0].key))
      out.push({ fold: true, key: `f${run[0].key}`, msgs: run })
    else
      run.forEach(m => out.push({ fold: false, key: m.key, m }))
    run = []
  }

  ms.forEach((m, i) => {
    if (m.unanswered && i < ms.length - 1) {
      run.push(m)

      return
    }
    flush()
    out.push({ fold: false, key: m.key, m })
  })
  flush()

  return out
})

function unfold(k: string) {
  unfolded.value = new Set(unfolded.value).add(k)
}

function select(th: Thread) {
  selectedKey.value = th.key

  // Like a mail client: the newest message is open, older ones fold to one line.
  expanded.value = new Set([th.messages[th.messages.length - 1].key])
  quotesShown.value = new Set()
  unfolded.value = new Set()
  markSeen(th)
}

// Takes the ref by name: a template passes refs already unwrapped.
function toggle(which: 'expanded' | 'quotes', k: string) {
  const r = which === 'expanded' ? expanded : quotesShown
  const s = new Set(r.value)

  s.has(k) ? s.delete(k) : s.add(k)
  r.value = s
}

// Split a plain-text body at the start of the quoted history so a reply reads as
// what Lumen actually wrote, with the old thread one click away.
const QUOTE = /^(>|-{2,}\s*Original Message|_{5,}|From:\s|Sent:\s.*\d|On .+wrote:\s*$)/i
function splitQuote(body: string): [string, string] {
  const lines = body.split(/\r?\n/)
  const i = lines.findIndex((l, n) => n > 0 && QUOTE.test(l.trim()))
  if (i < 0)
    return [body.trimEnd(), '']

  return [lines.slice(0, i).join('\n').trimEnd(), lines.slice(i).join('\n')]
}
function snippet(m: Msg) {
  return splitQuote(m.body)[0].replace(/\s+/g, ' ').slice(0, 140)
}
function initials(m: Msg) {
  return m.out ? 'N' : (m.verified ? 'L' : '?')
}

// Today → time, this year → "Dec 3", older → full date.
function shortWhen(iso: string) {
  const d = new Date(iso)
  const now = new Date()
  if (d.toDateString() === now.toDateString())
    return d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })
  if (d.getFullYear() === now.getFullYear())
    return d.toLocaleDateString([], { month: 'short', day: 'numeric' })

  return d.toLocaleDateString()
}

// ── Follow-up through the existing compose drawer ───────────────────────
const composeOpen = ref(false)
const composeKind = ref('status')
const composeCircuit = ref<number | null>(null)
function followUp(kind: string) {
  if (!selected.value?.circuit)
    return
  composeCircuit.value = selected.value.circuit.id
  composeKind.value = kind
  composeOpen.value = true
}
async function onSent() {
  const circuitId = composeCircuit.value

  await load()

  // A follow-up on a ticketed conversation lands in it; otherwise open the new one.
  const mine = threads.value.find(x => x.circuit?.id === circuitId)
  if (mine)
    select(mine)
}

async function load() {
  loading.value = true
  error.value = ''
  try {
    data.value = await api<Mailbox>('/api/nora/mailbox')
    if (selectedKey.value && !threads.value.some(x => x.key === selectedKey.value))
      selectedKey.value = null
  }
  catch (e: any) {
    error.value = e?.data?.message ?? 'Could not load the NORA mailbox.'
  }
  finally {
    loading.value = false
  }
}

let timer: ReturnType<typeof setInterval> | undefined
onMounted(() => {
  if (!auth.isSuperAdmin)
    return
  load()
  timer = setInterval(() => {
    if (!document.hidden && !composeOpen.value)
      load()
  }, 60_000)
})
onBeforeUnmount(() => clearInterval(timer))
</script>

<template>
  <div class="nm">
    <VAlert
      v-if="!auth.isSuperAdmin"
      type="info"
      variant="tonal"
    >
      The NORA mailbox is a super administrator function.
    </VAlert>

    <template v-else>
      <VAlert
        v-if="error"
        type="error"
        variant="tonal"
        class="mb-4"
      >
        {{ error }}
      </VAlert>
      <VAlert
        v-if="mailboxChip?.detail"
        type="error"
        variant="tonal"
        density="compact"
        class="mb-2"
      >
        Mailbox read: {{ mailboxChip.detail }}
      </VAlert>
      <VAlert
        v-if="sendChip?.detail"
        type="error"
        variant="tonal"
        density="compact"
        class="mb-2"
      >
        Last send: {{ sendChip.detail }}
      </VAlert>

      <div
        v-if="data"
        class="nm-client"
        :class="{ 'nm-client--reading': selected }"
      >
        <!-- Folders -->
        <nav
          class="nm-rail"
          aria-label="Mail filters"
        >
          <button
            v-for="f in FILTERS"
            :key="f"
            type="button"
            class="nm-rail__btn"
            :class="{ 'is-on': filter === f }"
            :title="`${FILTER_META[f].label} · ${counts[f]}`"
            @click="filter = f"
          >
            <VIcon
              :icon="FILTER_META[f].icon"
              size="20"
            />
            <span
              v-if="counts[f] && f !== 'all'"
              class="nm-rail__n"
            >{{ counts[f] }}</span>
          </button>
        </nav>

        <!-- Conversation list -->
        <section class="nm-list">
          <div class="nm-list__tools">
            <div class="nm-list__title">
              <div>
                <h1>{{ filter === 'all' ? 'NORA mailbox' : FILTER_META[filter].label }}</h1>
                <p>{{ visible.length }} {{ visible.length === 1 ? 'conversation' : 'conversations' }}</p>
              </div>
              <VBtn
                class="nm-tool"
                variant="text"
                icon="ri-refresh-line"
                size="small"
                :loading="loading"
                title="Read the mailbox again"
                @click="load"
              />
              <VMenu location="bottom end">
                <template #activator="{ props: p }">
                  <VBtn
                    v-bind="p"
                    class="nm-tool"
                    variant="text"
                    icon="ri-more-2-line"
                    size="small"
                    title="Mailbox details"
                  />
                </template>
                <div class="nm-about">
                  <div><span>Mailbox</span><b class="mono">{{ data.status.mailbox || '—' }}</b></div>
                  <div><span>NORA address</span><b class="mono">{{ data.status.nora_address }}</b></div>
                  <div v-if="data.status.last_read_through">
                    <span>Newest mail</span><b>{{ formatDateTime(data.status.last_read_through) }}</b>
                  </div>
                  <p>"Accepted" means Microsoft took the email. Only a Lumen reply shows NORA acted on it.</p>
                </div>
              </VMenu>
            </div>
            <label class="nm-search">
              <VIcon
                icon="ri-search-line"
                size="18"
              />
              <input
                v-model="search"
                type="search"
                placeholder="Search mail, ticket, site, circuit"
              >
            </label>
          </div>

          <div class="nm-rows">
            <div
              v-if="!visible.length"
              class="nm-none"
            >
              {{ threads.length ? 'No conversation matches.' : 'Nothing has been sent to NORA yet.' }}
            </div>

            <button
              v-for="th in visible"
              :key="th.key"
              type="button"
              class="nm-row"
              :class="{ 'nm-row--active': th.key === selectedKey, 'nm-row--unread': isUnread(th) }"
              @click="select(th)"
            >
              <div class="nm-row__top">
                <span class="nm-row__who">{{ th.circuit?.site?.name ?? (th.messages[th.messages.length - 1].out ? 'To NORA' : th.messages[th.messages.length - 1].fromName) }}</span>
                <span
                  v-if="th.messages.length > 1"
                  class="nm-row__count"
                >{{ th.messages.length }}</span>
                <span class="nm-row__when">{{ shortWhen(th.lastAt) }}</span>
              </div>
              <div class="nm-row__subject">
                {{ th.kind ? (kindLabel[th.kind] ?? th.kind) : th.subject }}
              </div>
              <div class="nm-row__snippet">
                {{ snippet(th.messages[th.messages.length - 1]) }}
              </div>
              <div class="nm-row__chips">
                <span
                  v-if="th.circuit"
                  class="nm-tag mono"
                >{{ th.circuit.circuit_id }}</span>
                <span
                  v-else
                  class="nm-tag"
                >Circuit not identified</span>
                <span
                  v-if="th.state === 'notice'"
                  class="nm-tag"
                >Lumen notice</span>
                <span
                  v-if="th.ticket"
                  class="nm-tag mono"
                >#{{ th.ticket }}</span>
                <span
                  v-if="th.state === 'awaiting'"
                  class="nm-tag nm-tag--warn"
                >Awaiting reply</span>
                <span
                  v-if="th.messages.some(m => !m.out && !m.verified)"
                  class="nm-tag nm-tag--warn"
                >Not verified</span>
              </div>
            </button>
          </div>

          <footer class="nm-health">
            <div
              v-if="mailboxChip"
              :class="`is-${mailboxChip.color}`"
            >
              <i />{{ mailboxChip.text }}
            </div>
            <div
              v-if="sendChip"
              :class="`is-${sendChip.color}`"
            >
              <i />{{ sendChip.text }}
            </div>
          </footer>
        </section>

        <!-- Reading pane -->
        <section class="nm-read">
          <div
            v-if="!selected"
            class="nm-read__empty"
          >
            <VIcon
              icon="ri-mail-open-line"
              size="36"
              class="mb-2"
            />
            <div>Select a conversation to read it.</div>
          </div>

          <template v-else>
            <header class="nm-read__head">
              <VBtn
                class="nm-back"
                variant="text"
                size="small"
                prepend-icon="ri-arrow-left-line"
                @click="selectedKey = null"
              >
                Back
              </VBtn>
              <div class="nm-crumbs">
                <template v-if="selected.circuit">
                  <RouterLink
                    v-if="selected.circuit.site"
                    :to="`/sites?q=${encodeURIComponent(selected.circuit.site.name)}`"
                  >
                    {{ selected.circuit.site.name }}
                  </RouterLink>
                  <VIcon
                    v-if="selected.circuit.site"
                    icon="ri-arrow-right-s-line"
                    size="16"
                  />
                  <RouterLink :to="`/circuits?circuit=${selected.circuit.id}`">
                    {{ selected.circuit.isp_name }} <span class="mono">{{ selected.circuit.circuit_id }}</span>
                  </RouterLink>
                  <span
                    class="nm-tag"
                    :class="selected.circuit.status === 'up' ? 'nm-tag--good' : selected.circuit.status === 'down' ? 'nm-tag--bad' : 'nm-tag--warn'"
                  >Circuit {{ selected.circuit.status }}</span>
                </template>
                <span v-else>Lumen mail that no request matched</span>
                <span
                  v-if="selected.ticket"
                  class="nm-tag mono"
                >Lumen #{{ selected.ticket }}</span>
              </div>
              <div class="nm-read__title">
                <h2>{{ selected.subject }}</h2>
                <VMenu
                  v-if="selected.circuit"
                  location="bottom end"
                >
                  <template #activator="{ props: p }">
                    <VBtn
                      v-bind="p"
                      color="primary"
                      variant="flat"
                      prepend-icon="ri-reply-line"
                      append-icon="ri-arrow-down-s-line"
                    >
                      Follow up
                    </VBtn>
                  </template>
                  <VList density="compact">
                    <VListItem
                      v-for="k in NORA_KINDS"
                      :key="k.value"
                      :title="k.title"
                      @click="followUp(k.value)"
                    />
                  </VList>
                </VMenu>
              </div>
              <LumenTicketStatus
                v-if="threadStatus"
                :s="threadStatus"
                class="mt-3"
              />
            </header>

            <template
              v-for="row in rows"
              :key="row.key"
            >
              <div
                v-if="row.fold"
                class="nm-fold"
                role="button"
                tabindex="0"
                @click="unfold(row.msgs[0].key)"
                @keydown.enter="unfold(row.msgs[0].key)"
              >
                <VIcon
                  icon="ri-arrow-down-s-line"
                  size="18"
                />
                {{ row.msgs.length }} status checks with no answer from Lumen · {{ formatDateTime(row.msgs[0].at) }} to {{ formatDateTime(row.msgs[row.msgs.length - 1].at) }}
              </div>
            <article
              v-for="m in (row.fold ? [] : [row.m])"
              :key="m.key"
              class="nm-msg"
              :class="{ 'nm-msg--open': expanded.has(m.key) }"
            >
              <div
                class="nm-msg__head"
                role="button"
                tabindex="0"
                @click="toggle('expanded', m.key)"
                @keydown.enter="toggle('expanded', m.key)"
              >
                <span
                  class="nm-avatar"
                  :class="m.out ? 'nm-avatar--out' : (m.verified ? 'nm-avatar--in' : 'nm-avatar--warn')"
                >{{ initials(m) }}</span>
                <div class="nm-msg__who">
                  <div class="nm-msg__name">
                    {{ m.fromName }}
                    <VIcon
                      v-if="!m.out && m.verified"
                      icon="ri-checkbox-circle-fill"
                      size="18"
                      class="nm-ok"
                      title="Verified Lumen sender"
                    />
                    <span
                      v-else-if="!m.out"
                      class="nm-tag nm-tag--warn"
                    >Not verified</span>
                    <span
                      v-if="m.unmatched"
                      class="nm-tag"
                    >Matched by ticket</span>
                  </div>
                  <div
                    v-if="expanded.has(m.key)"
                    class="nm-msg__from"
                  >
                    From: <b class="mono">{{ m.fromAddr }}</b> · to <span class="mono">{{ m.to }}</span>
                    <template v-if="m.kind">
                      · {{ kindLabel[m.kind] ?? m.kind }}
                    </template>
                    <template v-if="m.impact">
                      · impact {{ m.impact }}
                    </template>
                  </div>
                  <div
                    v-else
                    class="nm-msg__snippet"
                  >
                    {{ snippet(m) }}
                  </div>
                </div>
                <span class="nm-msg__when">{{ formatDateTime(m.at) }}</span>
              </div>

              <div
                v-if="expanded.has(m.key)"
                class="nm-msg__body"
              >
                <div
                  v-if="m.subject !== selected.subject"
                  class="nm-msg__subject"
                >
                  {{ m.subject }}
                </div>
                <div
                  v-if="m.status"
                  class="nm-status"
                >
                  <span>{{ m.verified ? 'Status Lumen reported' : 'Status in this mail (not verified Lumen)' }}</span>
                  <div>
                    <strong>{{ m.status.status }}</strong><template v-if="m.status.escalation">
                      · {{ m.status.escalation }}
                    </template><template v-if="m.status.team">
                      · {{ m.status.team }}
                    </template>
                  </div>
                </div>
                <pre class="nm-text">{{ splitQuote(m.body)[0] || '(empty message)' }}</pre>
                <template v-if="splitQuote(m.body)[1]">
                  <VBtn
                    size="x-small"
                    variant="tonal"
                    class="mt-3"
                    @click="toggle('quotes', m.key)"
                  >
                    {{ quotesShown.has(m.key) ? 'Hide quoted text' : 'Show quoted text' }}
                  </VBtn>
                  <pre
                    v-if="quotesShown.has(m.key)"
                    class="nm-text nm-text--quote"
                  >{{ splitQuote(m.body)[1] }}</pre>
                </template>
              </div>
            </article>
            </template>
          </template>
        </section>
      </div>
    </template>

    <NoraComposeDialog
      v-model="composeOpen"
      :circuit-id="composeCircuit"
      :kind="composeKind"
      @sent="onSent"
    />
  </div>
</template>
