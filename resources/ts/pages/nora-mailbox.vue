<script setup lang="ts">
import NoraComposeDialog from '@/components/NoraComposeDialog.vue'
import type { LumenStatus } from '@/components/LumenTicketStatus.vue'
import { api } from '@/composables/useApi'
import { useAuthStore } from '@/stores/auth'
import { formatDateTime } from '@/utils/datetime'
import { NORA_KINDS } from '@/utils/nora'

definePage({ meta: { layout: 'default', requiresAdmin: true } })

interface Reply { id: number, from_address: string | null, authenticated: boolean, subject: string | null, received_at: string, ticket_number: string | null, body: string | null, lumen_status?: LumenStatus | null }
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
  circuit: { id: number, isp_name: string | null, circuit_id: string, status: string, isp_ticket: string | null, site: { id: number, name: string } | null } | null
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
    read_error: { at: string, message: string } | null
    poll_seconds: number
    last_send: { at: string, ok: boolean, error?: string } | null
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
}
// A conversation: the requests that share a ticket number (or one request with no
// ticket yet), every reply to them, and any untied Lumen mail naming that ticket.
interface Thread {
  key: string
  subject: string
  kind: string | null
  circuit: Req['circuit']
  ticket: string | null
  state: 'awaiting' | 'replied' | 'unmatched'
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
  if (!st) return null
  if (!st.configured) return { color: 'error', text: 'Mailbox not configured' }
  if (!st.enabled) return { color: 'secondary', text: 'Mailbox not read (NORA off)' }
  const ok = st.read_ok_at ? Date.parse(st.read_ok_at) : 0
  if (st.read_error && Date.parse(st.read_error.at) > ok) return { color: 'error', text: 'Mailbox read failing', detail: st.read_error.message }
  if (!ok) return { color: 'secondary', text: 'Mailbox not read yet' }
  if (Date.now() - ok > (st.poll_seconds * 3 + 60) * 1000) return { color: 'error', text: `Mailbox not read since ${formatDateTime(st.read_ok_at!)}` }

  return { color: 'success', text: `Mailbox connected · read ${formatDateTime(st.read_ok_at!)}` }
})

const sendChip = computed(() => {
  const st = data.value?.status
  if (!st) return null
  if (!st.enabled) return { color: 'warning', text: 'Sending off' }
  if (!st.last_send) return { color: 'secondary', text: 'Sending on · nothing sent yet' }
  if (!st.last_send.ok) return { color: 'error', text: `Last send failed ${formatDateTime(st.last_send.at)}`, detail: st.last_send.error }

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
  if (!d) return []
  const mailbox = d.status.mailbox || 'NOC mailbox'
  const nora = d.status.nora_address
  const byKey = new Map<string, Thread>()

  // Oldest first, so a conversation's subject is the request that opened it.
  for (const r of [...d.requests].sort((a, b) => t(a.sent_at) - t(b.sent_at))) {
    const key = r.ticket_number ? `t:${r.ticket_number}` : `r:${r.id}`
    let th = byKey.get(key)
    if (!th) {
      th = { key, subject: r.subject, kind: r.kind, circuit: r.circuit, ticket: r.ticket_number, state: 'awaiting', lastAt: r.sent_at, messages: [] }
      byKey.set(key, th)
    }
    th.kind = r.kind
    th.circuit = th.circuit ?? r.circuit
    th.messages.push({ key: `s${r.id}`, out: true, fromName: r.sent_by ? `${r.sent_by} via NOC` : 'NOC mailbox', fromAddr: mailbox, to: nora, at: r.sent_at, subject: r.subject, body: r.body, kind: r.kind, impact: r.impact })
    for (const rp of r.replies) {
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
    byKey.set(`u:${rp.id}`, { key: `u:${rp.id}`, subject: rp.subject || '(no subject)', kind: null, circuit: null, ticket: rp.ticket_number, state: 'unmatched', lastAt: rp.received_at, messages: [inbound(rp, mailbox)] })
  }

  const out = [...byKey.values()]
  for (const th of out) {
    th.messages.sort((a, b) => t(a.at) - t(b.at))
    const last = th.messages[th.messages.length - 1]
    th.lastAt = last.at
    // Verified Lumen wrote last (a reply, or untied mail naming the ticket): nothing is pending.
    if (th.state === 'awaiting' && !last.out && last.verified) th.state = 'replied'
  }

  return out.sort((a, b) => t(b.lastAt) - t(a.lastAt))
})

function inbound(rp: Reply, mailbox: string): Msg {
  return { key: `r${rp.id}`, out: false, fromName: rp.authenticated ? 'Lumen NORA' : (rp.from_address ?? 'Unknown sender'), fromAddr: rp.from_address ?? '—', to: mailbox, at: rp.received_at, subject: rp.subject || '(no subject)', body: rp.body ?? '', verified: rp.authenticated, ticket: rp.ticket_number, status: rp.lumen_status ?? null }
}

// ── List: filter + search ────────────────────────────────────────────────
const FILTERS = ['all', 'awaiting', 'replied', 'unmatched'] as const
const filter = ref<typeof FILTERS[number]>('all')
const search = ref('')
const counts = computed(() => ({
  all: threads.value.length,
  awaiting: threads.value.filter(x => x.state === 'awaiting').length,
  replied: threads.value.filter(x => x.state === 'replied').length,
  unmatched: threads.value.filter(x => x.state === 'unmatched').length,
}))
const visible = computed(() => {
  const q = search.value.trim().toLowerCase()

  return threads.value.filter((th) => {
    if (filter.value !== 'all' && th.state !== filter.value) return false
    if (!q) return true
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

function select(th: Thread) {
  selectedKey.value = th.key
  // Like a mail client: the newest message is open, older ones fold to one line.
  expanded.value = new Set([th.messages[th.messages.length - 1].key])
  quotesShown.value = new Set()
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
  if (i < 0) return [body.trimEnd(), '']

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
  if (d.toDateString() === now.toDateString()) return d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })
  if (d.getFullYear() === now.getFullYear()) return d.toLocaleDateString([], { month: 'short', day: 'numeric' })

  return d.toLocaleDateString()
}

// ── Follow-up through the existing compose drawer ───────────────────────
const composeOpen = ref(false)
const composeKind = ref('status')
const composeCircuit = ref<number | null>(null)
function followUp(kind: string) {
  if (!selected.value?.circuit) return
  composeCircuit.value = selected.value.circuit.id
  composeKind.value = kind
  composeOpen.value = true
}
async function onSent() {
  const circuitId = composeCircuit.value
  await load()
  // A follow-up on a ticketed conversation lands in it; otherwise open the new one.
  const mine = threads.value.find(x => x.circuit?.id === circuitId)
  if (mine) select(mine)
}

async function load() {
  loading.value = true
  error.value = ''
  try {
    data.value = await api<Mailbox>('/api/nora/mailbox')
    if (selectedKey.value && !threads.value.some(x => x.key === selectedKey.value)) selectedKey.value = null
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
  if (!auth.isSuperAdmin) return
  load()
  timer = setInterval(() => { if (!document.hidden && !composeOpen.value) load() }, 60_000)
})
onBeforeUnmount(() => clearInterval(timer))
</script>

<template>
  <div class="nm">
    <div class="page-head">
      <div>
        <h4 class="text-h4 mb-1">NORA Mailbox</h4>
        <p class="text-body-2 text-medium-emphasis mb-0">Every email sent to Lumen NORA and every reply, as conversations.</p>
      </div>
      <VBtn v-if="auth.isSuperAdmin" variant="text" icon="ri-refresh-line" :loading="loading" @click="load" />
    </div>

    <VAlert v-if="!auth.isSuperAdmin" type="info" variant="tonal">The NORA mailbox is a super administrator function.</VAlert>

    <template v-else>
      <VAlert v-if="error" type="error" variant="tonal" class="mb-4">{{ error }}</VAlert>

      <div v-if="data" class="d-flex flex-wrap align-center ga-2 mb-2">
        <VChip v-if="mailboxChip" size="small" label :color="mailboxChip.color" variant="tonal">{{ mailboxChip.text }}</VChip>
        <VChip v-if="sendChip" size="small" label :color="sendChip.color" variant="tonal">{{ sendChip.text }}</VChip>
        <span class="text-caption text-medium-emphasis">
          <span class="mono">{{ data.status.mailbox || '—' }}</span> ↔ <span class="mono">{{ data.status.nora_address }}</span>
          <template v-if="data.status.last_read_through"> · newest mail {{ formatDateTime(data.status.last_read_through) }}</template>
          · "Accepted" means Microsoft took the email; only a Lumen reply shows NORA acted on it.
        </span>
      </div>
      <VAlert v-if="mailboxChip?.detail" type="error" variant="tonal" density="compact" class="mb-2">Mailbox read: {{ mailboxChip.detail }}</VAlert>
      <VAlert v-if="sendChip?.detail" type="error" variant="tonal" density="compact" class="mb-2">Last send: {{ sendChip.detail }}</VAlert>

      <div v-if="data" class="nm-client" :class="{ 'nm-client--reading': selected }">
        <!-- Conversation list -->
        <section class="nm-list">
          <div class="nm-list__tools">
            <VTextField v-model="search" density="compact" variant="outlined" hide-details clearable prepend-inner-icon="ri-search-line" placeholder="Search mail, ticket, site, circuit" />
            <div class="list-pills mt-2">
              <VBtn v-for="f in FILTERS" :key="f" size="x-small" :variant="filter === f ? 'flat' : 'text'" :color="filter === f ? 'primary' : undefined" @click="filter = f">
                {{ f === 'all' ? 'All' : f === 'awaiting' ? 'Awaiting' : f === 'replied' ? 'Replied' : 'Unmatched' }}
                <span class="mono ms-1 text-medium-emphasis">{{ counts[f] }}</span>
              </VBtn>
            </div>
          </div>

          <div v-if="!visible.length" class="pa-4 text-medium-emphasis text-body-2">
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
              <span class="nm-row__who">{{ th.messages[th.messages.length - 1].out ? `To NORA` : th.messages[th.messages.length - 1].fromName }}</span>
              <span v-if="th.messages.length > 1" class="mono text-medium-emphasis">({{ th.messages.length }})</span>
              <VSpacer />
              <span class="mono nm-row__when">{{ shortWhen(th.lastAt) }}</span>
            </div>
            <div class="nm-row__subject">{{ th.kind ? (kindLabel[th.kind] ?? th.kind) : th.subject }}</div>
            <div class="nm-row__meta">
              <span v-if="th.circuit">{{ th.circuit.site?.name ?? '—' }} · <span class="mono">{{ th.circuit.circuit_id }}</span></span>
              <span v-else>Not tied to a request</span>
            </div>
            <div class="nm-row__snippet">{{ snippet(th.messages[th.messages.length - 1]) }}</div>
            <div class="nm-row__chips">
              <VChip v-if="th.ticket" size="x-small" color="info" variant="tonal" label class="mono">#{{ th.ticket }}</VChip>
              <VChip v-if="th.state === 'awaiting'" size="x-small" color="warning" variant="tonal" label>awaiting reply</VChip>
              <VChip v-else-if="th.state === 'unmatched'" size="x-small" variant="tonal" label>unmatched</VChip>
              <VChip v-if="th.messages.some(m => !m.out && !m.verified)" size="x-small" color="warning" variant="tonal" label>not verified</VChip>
            </div>
          </button>
        </section>

        <!-- Reading pane -->
        <section class="nm-read">
          <div v-if="!selected" class="nm-read__empty">
            <VIcon icon="ri-mail-open-line" size="36" class="mb-2" />
            <div>Select a conversation to read it.</div>
          </div>

          <template v-else>
            <header class="nm-read__head">
              <VBtn class="nm-back" variant="text" size="small" prepend-icon="ri-arrow-left-line" @click="selectedKey = null">Back</VBtn>
              <div class="d-flex align-start ga-2 flex-wrap">
                <h5 class="text-h6 nm-read__subject">{{ selected.subject }}</h5>
                <VSpacer />
                <VMenu v-if="selected.circuit" location="bottom end">
                  <template #activator="{ props: p }">
                    <VBtn v-bind="p" size="small" color="primary" variant="flat" prepend-icon="ri-reply-line" append-icon="ri-arrow-down-s-line">Follow up</VBtn>
                  </template>
                  <VList density="compact">
                    <VListItem v-for="k in NORA_KINDS" :key="k.value" :title="k.title" @click="followUp(k.value)" />
                  </VList>
                </VMenu>
              </div>
              <div class="d-flex flex-wrap align-center ga-2 mt-1 text-body-2">
                <template v-if="selected.circuit">
                  <RouterLink v-if="selected.circuit.site" :to="`/sites?q=${encodeURIComponent(selected.circuit.site.name)}`">{{ selected.circuit.site.name }}</RouterLink>
                  <RouterLink :to="`/circuits?circuit=${selected.circuit.id}`" class="mono">{{ selected.circuit.isp_name }} {{ selected.circuit.circuit_id }}</RouterLink>
                  <VChip size="x-small" label variant="tonal" :color="selected.circuit.status === 'up' ? 'success' : selected.circuit.status === 'down' ? 'error' : 'warning'">circuit {{ selected.circuit.status }}</VChip>
                </template>
                <VChip v-if="selected.ticket" size="x-small" color="info" variant="tonal" label class="mono">Lumen #{{ selected.ticket }}</VChip>
                <span v-if="!selected.circuit" class="text-medium-emphasis">Lumen mail that no request matched.</span>
              </div>
              <LumenTicketStatus v-if="threadStatus" :s="threadStatus" class="mt-2" />
            </header>

            <article v-for="m in selected.messages" :key="m.key" class="nm-msg" :class="{ 'nm-msg--open': expanded.has(m.key) }">
              <div class="nm-msg__head" role="button" tabindex="0" @click="toggle('expanded', m.key)" @keydown.enter="toggle('expanded', m.key)">
                <span class="nm-avatar" :class="m.out ? 'nm-avatar--out' : (m.verified ? 'nm-avatar--in' : 'nm-avatar--warn')">{{ initials(m) }}</span>
                <div class="nm-msg__who">
                  <div>
                    <strong>{{ m.fromName }}</strong>
                    <span class="mono text-medium-emphasis ms-1">&lt;{{ m.fromAddr }}&gt;</span>
                  </div>
                  <div v-if="expanded.has(m.key)" class="text-caption text-medium-emphasis">
                    to <span class="mono">{{ m.to }}</span>
                    <template v-if="m.kind"> · {{ kindLabel[m.kind] ?? m.kind }}</template>
                    <template v-if="m.impact"> · impact {{ m.impact }}</template>
                  </div>
                  <div v-else class="nm-msg__snippet">{{ snippet(m) }}</div>
                </div>
                <div class="nm-msg__when">
                  <VChip v-if="!m.out" size="x-small" label variant="tonal" :color="m.verified ? 'success' : 'warning'">{{ m.verified ? 'verified Lumen' : 'not verified' }}</VChip>
                  <VChip v-if="m.unmatched" size="x-small" label variant="tonal">matched by ticket</VChip>
                  <span class="mono text-caption">{{ formatDateTime(m.at) }}</span>
                </div>
              </div>

              <div v-if="expanded.has(m.key)" class="nm-msg__body">
                <div v-if="m.subject !== selected.subject" class="text-body-2 font-weight-medium mb-2">{{ m.subject }}</div>
                <div v-if="m.status" class="nm-status">
                  <span class="cap">{{ m.verified ? 'Status Lumen reported' : 'Status in this mail (not verified Lumen)' }}</span>
                  <div><strong>{{ m.status.status }}</strong><template v-if="m.status.escalation"> · {{ m.status.escalation }}</template><template v-if="m.status.team"> · {{ m.status.team }}</template></div>
                </div>
                <pre class="nm-text">{{ splitQuote(m.body)[0] || '(empty message)' }}</pre>
                <template v-if="splitQuote(m.body)[1]">
                  <VBtn size="x-small" variant="tonal" class="mt-2" @click="toggle('quotes', m.key)">
                    {{ quotesShown.has(m.key) ? 'Hide quoted text' : '··· Show quoted text' }}
                  </VBtn>
                  <pre v-if="quotesShown.has(m.key)" class="nm-text nm-text--quote">{{ splitQuote(m.body)[1] }}</pre>
                </template>
              </div>
            </article>
          </template>
        </section>
      </div>
    </template>

    <NoraComposeDialog v-model="composeOpen" :circuit-id="composeCircuit" :kind="composeKind" @sent="onSent" />
  </div>
</template>

<style scoped>
.nm-client {
  display: grid;
  grid-template-columns: minmax(300px, 380px) 1fr;
  height: calc(100vh - 230px);
  min-height: 480px;
  border: 1px solid var(--nodus-rule);
}
.nm-list { border-inline-end: 1px solid var(--nodus-rule); overflow-y: auto; display: flex; flex-direction: column; }
.nm-list__tools { position: sticky; top: 0; z-index: 1; padding: 10px; background: rgb(var(--v-theme-surface)); border-block-end: 1px solid var(--nodus-rule); }

.nm-row {
  display: block; width: 100%; text-align: start; padding: 10px 12px 10px 10px;
  border-block-end: 1px solid var(--nodus-rule); border-inline-start: 3px solid transparent;
  background: none; color: inherit; cursor: pointer;
}
.nm-row:hover { background: rgba(var(--v-theme-on-surface), .04); }
.nm-row--active { background: rgba(var(--v-theme-primary), .10) !important; border-inline-start-color: rgb(var(--v-theme-primary)); }
.nm-row__top { display: flex; align-items: center; gap: 6px; font-size: 12px; }
.nm-row__who { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.nm-row__when { font-size: 11px; color: var(--nodus-ink-dim); white-space: nowrap; }
.nm-row__subject { font-size: 13px; margin-block-start: 2px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.nm-row__meta, .nm-row__snippet { font-size: 11px; color: var(--nodus-ink-dim); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.nm-row__chips { display: flex; flex-wrap: wrap; gap: 4px; margin-block-start: 6px; }
.nm-row__chips:empty { display: none; }
.nm-row--unread .nm-row__who, .nm-row--unread .nm-row__subject { font-weight: 600; }
.nm-row--unread .nm-row__when { color: rgb(var(--v-theme-primary)); }

.nm-read { overflow-y: auto; }
.nm-read__empty { height: 100%; display: flex; flex-direction: column; align-items: center; justify-content: center; color: var(--nodus-ink-dim); }
.nm-read__head { position: sticky; top: 0; z-index: 1; padding: 14px 18px 12px; background: rgb(var(--v-theme-surface)); border-block-end: 1px solid var(--nodus-rule); }
.nm-read__subject { margin: 0; word-break: break-word; }
.nm-back { display: none; margin-inline-start: -8px; margin-block-end: 4px; }

.nm-msg { border-block-end: 1px solid var(--nodus-rule); }
.nm-msg__head { display: flex; align-items: flex-start; gap: 10px; padding: 12px 18px; cursor: pointer; }
.nm-msg__head:hover { background: rgba(var(--v-theme-on-surface), .03); }
.nm-msg__who { flex: 1; min-width: 0; }
.nm-msg__snippet { font-size: 12px; color: var(--nodus-ink-dim); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.nm-msg__when { display: flex; align-items: center; gap: 6px; flex-shrink: 0; color: var(--nodus-ink-dim); }
.nm-msg__body { padding: 0 18px 16px 58px; }

.nm-avatar {
  width: 30px; height: 30px; flex-shrink: 0; display: inline-flex; align-items: center; justify-content: center;
  font-weight: 600; font-size: 13px; border: 1px solid currentColor;
}
.nm-avatar--out { color: rgb(var(--v-theme-primary)); }
.nm-avatar--in { color: rgb(var(--v-theme-success)); }
.nm-avatar--warn { color: rgb(var(--v-theme-warning)); }

.nm-status { margin-block-end: 10px; padding: 6px 10px; border-inline-start: 2px solid var(--nodus-rule); }
.nm-text { white-space: pre-wrap; word-break: break-word; font-family: inherit; font-size: 13px; line-height: 1.55; margin: 0; }
.nm-text--quote { margin-block-start: 8px; padding-inline-start: 10px; border-inline-start: 2px solid var(--nodus-rule); color: var(--nodus-ink-dim); font-size: 12px; }

@media (max-width: 959px) {
  .nm-client { grid-template-columns: 1fr; height: auto; min-height: 0; }
  .nm-list { border-inline-end: none; }
  .nm-client--reading .nm-list { display: none; }
  .nm-client:not(.nm-client--reading) .nm-read { display: none; }
  .nm-back { display: inline-flex; }
  .nm-msg__body { padding-inline-start: 18px; }
  .nm-msg__head { flex-wrap: wrap; }
  .nm-msg__when { flex-basis: 100%; flex-wrap: wrap; padding-inline-start: 40px; }
}
</style>
