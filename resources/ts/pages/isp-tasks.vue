<script setup lang="ts">
import { api } from '@/composables/useApi'
import { useAuthStore } from '@/stores/auth'
import type { IspTask } from '@/stores/ispTasks'
import { noraKindLabel } from '@/utils/nora'
import { useIspTasksStore } from '@/stores/ispTasks'
import { formatDateTime } from '@/utils/datetime'

definePage({ meta: { layout: 'default' } })

// What Lumen asked us to do, read off its verified NORA replies. Help Desk and up claim
// a task, do the work, and close it with a note; the note lands on the circuit's
// troubleshooting timeline and, if ticked, is sent to Lumen on the ticket.

const auth = useAuthStore()
const store = useIspTasksStore()
const tab = ref<'open' | 'done'>('open')
const tasks = ref<IspTask[]>([])
const noraEnabled = ref(false)
const noraAddress = ref('NORA@lumen.com')
// Which cards have Lumen's email open.
const openMail = ref<Record<number, boolean>>({})

// Why the task exists: which request of ours Lumen was answering.
function why(t: IspTask): string {
  const q = t.reply?.request
  if (q)
    return `${q.sent_by || 'Nodus'} asked Lumen: ${noraKindLabel(q.kind)}${q.sent_at ? ` on ${formatDateTime(q.sent_at)}` : ''}. Lumen answered${t.reply?.received_at ? ` ${formatDateTime(t.reply.received_at)}` : ''}, and this is what it wants from us.`
  if (t.reply)
    return `Lumen emailed us about this circuit${t.reply.received_at ? ` on ${formatDateTime(t.reply.received_at)}` : ''}. It was not an answer to a request sent from Nodus.`

  return 'Raised from a Lumen email.'
}

// What to do, and where the answer goes. Nothing here needs Outlook.
function how(t: IspTask): string {
  if (t.kind === 'provide_info') {
    return auth.can('carrier.send')
      ? `Press "Review & send". Nodus wrote the answer from what it has on file; fill any line marked PLEASE FILL IN. It is sent to ${noraAddress.value} inside Lumen's own email thread.`
      : `Press "Review draft" to see the answer Nodus wrote. An analyst sends it to ${noraAddress.value}.`
  }
  if (t.kind === 'potential_trouble')
    return `Check the service. If it is fine, press Dismiss: Lumen closes the potential ticket by itself. If it is affected, either convert it in the Lumen portal, or press "Ask NORA": it first asks ${noraAddress.value} which tickets are already open on this service, so a second one is not opened. Then press Done. Nodus never answers Lumen's notice itself: replies to that address are not read.`
  if (t.reply_to && t.kind !== 'provide_info' && t.kind !== 'potential_trouble') {
    return auth.can('carrier.send')
      ? `Read the email below. To answer Lumen, press "Reply to Lumen": your answer goes to ${t.reply_to.to} on this ticket and closes the task. If it needs nothing from us, press Dismiss.`
      : `Read the email below. An analyst answers Lumen with "Reply to Lumen". If you acted on it another way, press Done and write what you did.`
  }
  if (t.kind === 'review')
    return 'Nodus could not tell what Lumen wants. Read the email below. If it needs nothing from us, press Dismiss. If you acted on it, press Done and write what you did.'

  return `Do the work, then press Done and write what you did.${auth.can('carrier.send') ? ' Tick "Tell Lumen" to add your note to the ticket.' : ''}`
}
// The Lumen portal page of a potential ticket, taken from the task text. Only Lumen's
// own portal address is ever turned into a link.
function portalLink(t: IspTask): string | null {
  if (t.kind !== 'potential_trouble')
    return null

  return (t.detail ?? '').match(/https:\/\/connect\.lumen\.com\/[^\s<>"')]+/)?.[0] ?? null
}
// A potential ticket can also go to NORA, which is a different address from the notice's
// no-reply sender. The first question is always which tickets Lumen already has open on
// the service: the potential ticket is one of them, and a repair ticket opened beside it
// would be a duplicate. The request names the potential ticket so Lumen can tie them.
const askOpen = ref(false)
const askCircuit = ref<number | null>(null)
const askKind = ref('open_tickets')
const askNote = ref('')
function askNora(t: IspTask) {
  askCircuit.value = t.circuit?.id ?? null
  askKind.value = 'open_tickets'
  askNote.value = t.ticket_number ? `Lumen opened potential trouble ticket ${t.ticket_number} on this service.` : ''
  askOpen.value = true
}
const loading = ref(false)
const error = ref('')

async function load() {
  loading.value = true
  error.value = ''
  try {
    const r = await api<{ data: IspTask[], nora_enabled: boolean }>(`/api/isp-tasks${tab.value === 'done' ? '?state=done' : ''}`)
    tasks.value = r.data
    noraEnabled.value = r.nora_enabled
    noraAddress.value = (r as any).nora_address || noraAddress.value
  }
  catch (e: any) { error.value = e?.data?.message ?? 'Could not load ISP tasks.' }
  finally { loading.value = false }
}
watch(tab, load)
onMounted(() => { if (auth.can('isp_tasks')) load() })

function age(iso: string) {
  const m = Math.max(0, Math.floor((Date.now() - Date.parse(iso)) / 60000))
  if (m < 60) return `${m}m`
  if (m < 1440) return `${Math.floor(m / 60)}h ${m % 60}m`

  return `${Math.floor(m / 1440)}d`
}

async function after() {
  await load()
  store.refresh()
}

async function claim(t: IspTask) {
  try { await api(`/api/isp-tasks/${t.id}/claim`, { method: 'POST' }); await after() }
  catch (e: any) { error.value = e?.data?.message ?? 'Could not claim the task.' }
}

// ── Close (done / dismiss) drawer ───────────────────────────────────────
const closing = ref<IspTask | null>(null)
const closeMode = ref<'done' | 'dismiss'>('done')
const note = ref('')
const tellLumen = ref(true)
const saving = ref(false)
const closeError = ref('')
const drawerOpen = computed({ get: () => !!closing.value, set: (v) => { if (!v) closing.value = null } })

function openClose(t: IspTask, mode: 'done' | 'dismiss') {
  closing.value = t
  closeMode.value = mode
  note.value = ''
  tellLumen.value = false
  closeError.value = ''
}
async function saveClose() {
  if (!closing.value) return
  saving.value = true
  closeError.value = ''
  try {
    const r = await api<{ warning?: string | null }>(`/api/isp-tasks/${closing.value.id}/${closeMode.value}`, { method: 'POST', body: { note: note.value, tell_lumen: closeMode.value === 'done' && tellLumen.value } })
    if (r?.warning) error.value = r.warning
    closing.value = null
    await after()
  }
  catch (e: any) { closeError.value = e?.data?.message ?? 'Could not save.' }
  finally { saving.value = false }
}

// ── Information draft drawer (provide_info) ─────────────────────────────
const drafting = ref<IspTask | null>(null)
const subject = ref('')
const body = ref('')
const sendError = ref('')
const draftOpen = computed({ get: () => !!drafting.value, set: (v) => { if (!v) drafting.value = null } })
const blanks = computed(() => (body.value.match(/PLEASE FILL IN/g) ?? []).length)

function openDraft(t: IspTask) {
  drafting.value = t
  subject.value = t.draft_subject ?? ''
  body.value = t.draft_body ?? ''
  sendError.value = ''
}
// ── Reply to a Lumen ticket update (through the link in its email) ──────
const replying = ref<IspTask | null>(null)
const replyText = ref('')
const replyError = ref('')
const replyOpen = computed({ get: () => !!replying.value, set: (v) => { if (!v) replying.value = null } })
function openReply(t: IspTask) {
  replying.value = t
  replyText.value = ''
  replyError.value = ''
}
async function sendReply() {
  if (!replying.value) return
  saving.value = true
  replyError.value = ''
  try {
    await api(`/api/isp-tasks/${replying.value.id}/reply`, { method: 'POST', body: { body: replyText.value } })
    replying.value = null
    await after()
  }
  catch (e: any) { replyError.value = e?.data?.message ?? 'Send failed.' }
  finally { saving.value = false }
}
async function sendDraft() {
  if (!drafting.value) return
  saving.value = true
  sendError.value = ''
  try {
    await api(`/api/isp-tasks/${drafting.value.id}/send`, { method: 'POST', body: { subject: subject.value, body: body.value } })
    drafting.value = null
    await after()
  }
  catch (e: any) { sendError.value = e?.data?.message ?? 'Send failed.' }
  finally { saving.value = false }
}
</script>

<template>
  <div>
    <div class="page-head">
      <div>
        <h4 class="text-h4 mb-1">ISP Tasks</h4>
        <p class="text-body-2 text-medium-emphasis mb-0">What Lumen asked us to do in its email replies. Claim it, do it, close it with a note.</p>
      </div>
      <VBtn variant="text" icon="ri-refresh-line" :loading="loading" @click="load" />
    </div>

    <VAlert v-if="!auth.can('isp_tasks')" type="info" variant="tonal">ISP tasks are for Help Desk and up.</VAlert>

    <template v-else>
      <VAlert v-if="error" type="warning" variant="tonal" density="compact" class="mb-3" closable @click:close="error = ''">{{ error }}</VAlert>

      <div class="list-pills mb-3">
        <VBtn size="small" :variant="tab === 'open' ? 'flat' : 'text'" :color="tab === 'open' ? 'primary' : undefined" @click="tab = 'open'">
          Open <span class="mono ms-1">{{ store.open }}</span>
        </VBtn>
        <VBtn size="small" :variant="tab === 'done' ? 'flat' : 'text'" :color="tab === 'done' ? 'primary' : undefined" @click="tab = 'done'">Closed</VBtn>
      </div>

      <div class="it-list">
        <div v-if="!tasks.length" class="pa-6 text-medium-emphasis text-body-2">
          {{ tab === 'open' ? 'Nothing Lumen is waiting on us for.' : 'No closed tasks yet.' }}
        </div>

        <div v-for="t in tasks" :key="t.id" class="it-row" :class="`it-row--${t.status}`">
          <div class="it-main">
            <div class="d-flex flex-wrap align-center ga-2">
              <strong class="it-title">{{ t.title }}</strong>
              <VChip v-if="t.status === 'claimed'" size="x-small" label variant="tonal" color="info">{{ t.claimer?.name ?? 'someone' }} on it</VChip>
              <VChip v-if="t.status === 'done'" size="x-small" label variant="tonal" color="success">done</VChip>
              <VChip v-if="t.status === 'dismissed'" size="x-small" label variant="tonal">dismissed</VChip>
            </div>
            <div v-if="t.detail" class="it-quote">“{{ t.detail }}”</div>
            <template v-if="tab === 'open'">
              <div class="it-why"><span class="it-tag">Why</span>{{ why(t) }}</div>
              <div class="it-why"><span class="it-tag it-tag--do">Do</span>{{ how(t) }}</div>
            </template>
            <div v-if="t.reply?.body" class="it-mail">
              <a href="#" class="it-mail-toggle" @click.prevent="openMail[t.id] = !openMail[t.id]">
                <VIcon :icon="openMail[t.id] ? 'ri-arrow-down-s-line' : 'ri-arrow-right-s-line'" size="16" />
                {{ openMail[t.id] ? 'Hide' : 'Read' }} Lumen's email<span v-if="t.reply.request"> and what we sent</span>
              </a>
              <template v-if="openMail[t.id]">
                <div class="it-mail-head">Lumen · {{ t.reply.from_address ?? 'lumen.com' }} · {{ formatDateTime(t.reply.received_at) }}<span v-if="t.reply.subject"> · {{ t.reply.subject }}</span></div>
                <pre class="it-mail-body">{{ t.reply.body }}</pre>
                <template v-if="t.reply.request?.body">
                  <div class="it-mail-head">What we sent · {{ t.reply.request.sent_by ?? 'Nodus' }}<span v-if="t.reply.request.sent_at"> · {{ formatDateTime(t.reply.request.sent_at) }}</span></div>
                  <pre class="it-mail-body">{{ t.reply.request.body }}</pre>
                </template>
              </template>
            </div>
            <div class="it-meta">
              <template v-if="t.circuit">
                <RouterLink :to="`/circuits?circuit=${t.circuit.id}`">{{ t.circuit.site?.name ?? '—' }}</RouterLink>
                · <span class="mono">{{ t.circuit.isp_name }} {{ t.circuit.circuit_id }}</span>
              </template>
              <template v-if="t.circuit"> · circuit is <strong :class="t.circuit.status === 'up' ? 'text-success' : 'text-error'">{{ t.circuit.status }}</strong> now</template>
              <template v-if="t.ticket_number"> · ticket <span class="mono">#{{ t.ticket_number }}</span></template>
              · asked {{ formatDateTime(t.created_at) }}<template v-if="tab === 'open'"> ({{ age(t.created_at) }} ago)</template>
            </div>
            <div v-if="t.done_note" class="it-done">
              {{ t.done_by_name ?? '—' }} · {{ t.done_at ? formatDateTime(t.done_at) : '' }} — {{ t.done_note }}
            </div>
          </div>

          <div v-if="tab === 'open'" class="it-actions">
            <VBtn v-if="t.status === 'open'" size="small" variant="tonal" color="primary" @click="claim(t)">Claim</VBtn>
            <VBtn v-if="t.kind === 'provide_info'" size="small" variant="flat" color="primary" prepend-icon="ri-mail-send-line" @click="openDraft(t)">{{ auth.can('carrier.send') ? 'Review &amp; send' : 'Review draft' }}</VBtn>
            <VBtn v-else size="small" variant="flat" color="primary" prepend-icon="ri-check-line" @click="openClose(t, 'done')">Done</VBtn>
            <VBtn v-if="t.reply_to && t.kind !== 'provide_info' && t.kind !== 'potential_trouble' && auth.can('carrier.send')" size="small" variant="tonal" color="primary" prepend-icon="ri-reply-line" @click="openReply(t)">Reply to Lumen</VBtn>
            <VBtn v-if="t.kind === 'potential_trouble' && auth.can('carrier.send') && t.circuit" size="small" variant="tonal" prepend-icon="ri-mail-send-line" @click="askNora(t)">Ask NORA</VBtn>
            <VBtn v-if="portalLink(t)" size="small" variant="tonal" prepend-icon="ri-external-link-line" :href="portalLink(t)!" target="_blank" rel="noopener">Lumen portal</VBtn>
            <VBtn size="small" variant="text" @click="openClose(t, 'dismiss')">Dismiss</VBtn>
          </div>
        </div>
      </div>
    </template>

    <!-- Close a task -->
    <VDialog v-model="drawerOpen" transition="slide-x-reverse-transition" content-class="nodus-drawer">
      <VCard v-if="closing">
        <VCardTitle class="d-flex align-center ga-2">
          <span>{{ closeMode === 'done' ? 'Close task' : 'Dismiss task' }}</span>
          <VSpacer />
          <VBtn icon="ri-close-line" variant="text" size="small" @click="closing = null" />
        </VCardTitle>
        <VCardText>
          <div class="text-body-2 font-weight-medium mb-1">{{ closing.title }}</div>
          <div v-if="closing.detail" class="it-quote mb-4">“{{ closing.detail }}”</div>
          <!-- Proof before answering: measured from the site's own appliance. -->
          <LossTest
            v-if="closeMode === 'done' && closing.circuit?.id" :circuit-id="closing.circuit.id" insertable class="mb-4"
            @insert="t => note = (note ? note.trimEnd() + '\n\n' : '') + t"
          />
          <VTextarea
            v-model="note"
            :label="closeMode === 'done' ? 'What was done' : 'Why it does not apply'"
            :placeholder="closeMode === 'done' ? 'Rebooted the cable modem at 12:40, all lights green, site back online.' : 'Lumen did this remotely.'"
            rows="4" auto-grow counter="2000" maxlength="2000"
          />
          <template v-if="closeMode === 'done'">
            <VCheckbox v-if="auth.can('carrier.send') && (closing.ticket_number || closing.circuit?.isp_ticket)" v-model="tellLumen" :disabled="!noraEnabled" hide-details density="compact" :label="`Also email this note to Lumen, for ticket ${closing.ticket_number || closing.circuit?.isp_ticket}`" />
            <div v-else-if="auth.can('carrier.send')" class="text-caption text-medium-emphasis">Nothing is sent to Lumen: there is no ticket to add a note to.</div>
            <div v-if="auth.can('carrier.send') && !noraEnabled" class="text-caption text-medium-emphasis">NORA sending is off, so nothing goes to Lumen.</div>
          </template>
          <p class="text-caption text-medium-emphasis mt-3 mb-0">The note goes on the circuit's troubleshooting timeline.</p>
          <VAlert v-if="closeError" type="error" variant="tonal" density="compact" class="mt-3">{{ closeError }}</VAlert>
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn variant="text" @click="closing = null">Cancel</VBtn>
          <VBtn color="primary" variant="flat" :loading="saving" :disabled="!note.trim()" @click="saveClose">{{ closeMode === 'done' ? 'Close task' : 'Dismiss' }}</VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- Send the information Lumen asked for -->
    <VDialog v-model="draftOpen" transition="slide-x-reverse-transition" content-class="nodus-drawer">
      <VCard v-if="drafting">
        <VCardTitle class="d-flex align-center ga-2">
          <VIcon icon="ri-mail-send-line" size="18" />
          <span>Send Lumen the information</span>
          <VSpacer />
          <VBtn icon="ri-close-line" variant="text" size="small" @click="drafting = null" />
        </VCardTitle>
        <VCardText>
          <div v-if="drafting.detail" class="it-quote mb-3">{{ drafting.detail }}</div>
          <VAlert v-if="blanks" type="warning" variant="tonal" density="compact" class="mb-3">
            Fill in {{ blanks }} line{{ blanks === 1 ? '' : 's' }} marked PLEASE FILL IN. Nodus did not have that on file.
          </VAlert>
          <VAlert v-if="!noraEnabled" type="warning" variant="tonal" density="compact" class="mb-3">NORA sending is off. You can review the draft, but it cannot be sent.</VAlert>
          <div class="text-caption text-medium-emphasis mb-3">Goes to <strong>{{ noraAddress }}</strong>, as a reply inside Lumen's own email thread. Lumen reads it as the answer to its question.</div>
          <VTextField v-model="subject" label="Subject" class="mb-3" />
          <VTextarea v-model="body" label="Message" rows="12" auto-grow class="mono-area" />
          <LossTest
            v-if="drafting.circuit?.id" :circuit-id="drafting.circuit.id" insertable class="mt-3"
            @insert="t => body = body.trimEnd() + '\n\n' + t"
          />
          <VAlert v-if="sendError" type="error" variant="tonal" density="compact" class="mt-3">{{ sendError }}</VAlert>
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn variant="text" @click="drafting = null">Cancel</VBtn>
          <span v-if="!auth.can('carrier.send')" class="text-caption text-medium-emphasis me-2">An analyst sends this to Lumen.</span>
          <VBtn v-else color="primary" variant="flat" prepend-icon="ri-send-plane-line" :loading="saving" :disabled="!!blanks || !noraEnabled || !subject.trim() || !body.trim()" @click="sendDraft">Send to NORA</VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
    <!-- Answer a Lumen ticket update -->
    <VDialog v-model="replyOpen" transition="slide-x-reverse-transition" content-class="nodus-drawer">
      <VCard v-if="replying">
        <VCardTitle class="d-flex align-center ga-2">
          <VIcon icon="ri-reply-line" size="18" />
          <span>Reply to Lumen</span>
          <VSpacer />
          <VBtn icon="ri-close-line" variant="text" size="small" @click="replying = null" />
        </VCardTitle>
        <VCardText>
          <div v-if="replying.detail" class="it-quote mb-3">{{ replying.detail }}</div>
          <VAlert v-if="!noraEnabled" type="warning" variant="tonal" density="compact" class="mb-3">NORA sending is off. The reply cannot be sent.</VAlert>
          <div class="text-caption text-medium-emphasis mb-3">
            Goes to <strong>{{ replying.reply_to?.to }}</strong> as <strong>{{ replying.reply_to?.subject }}</strong>. Lumen shows it on the ticket and in its portal. Your name is added under the text.
          </div>
          <VTextarea v-model="replyText" label="Your answer" rows="8" auto-grow autofocus />
          <VAlert v-if="replyError" type="error" variant="tonal" density="compact" class="mt-3">{{ replyError }}</VAlert>
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn variant="text" @click="replying = null">Cancel</VBtn>
          <VBtn color="primary" variant="flat" prepend-icon="ri-send-plane-line" :loading="saving" :disabled="!noraEnabled || !replyText.trim()" @click="sendReply">Send to Lumen</VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
    <NoraComposeDialog v-model="askOpen" :circuit-id="askCircuit" :kind="askKind" :note="askNote" @sent="load" />
  </div>
</template>

<style scoped>
.it-list { border: 1px solid var(--nodus-rule); }
.it-row { display: flex; gap: 16px; align-items: flex-start; padding: 12px 16px; border-block-end: 1px solid var(--nodus-rule); border-inline-start: 3px solid rgb(var(--v-theme-warning)); }
.it-row:last-child { border-block-end: none; }
.it-row--claimed { border-inline-start-color: rgb(var(--v-theme-info)); }
.it-row--done { border-inline-start-color: rgb(var(--v-theme-success)); }
.it-row--dismissed { border-inline-start-color: var(--nodus-rule); }
.it-main { flex: 1; min-width: 0; }
.it-title { font-size: 13px; }
.it-quote { margin-block-start: 4px; font-size: 12.5px; line-height: 1.5; padding-inline-start: 10px; border-inline-start: 2px solid var(--nodus-rule); white-space: pre-wrap; }
.it-meta { margin-block-start: 6px; font-size: 11.5px; color: var(--nodus-ink-dim); }
.it-done { margin-block-start: 6px; font-size: 12px; }
.it-actions { display: flex; flex-wrap: wrap; gap: 6px; justify-content: flex-end; flex-shrink: 0; }
.mono-area :deep(textarea) { font-family: 'IBM Plex Mono', ui-monospace, monospace; font-size: 12px; }
@media (max-width: 700px) {
  .it-row { flex-direction: column; }
  .it-actions { justify-content: flex-start; }
}
.it-why { font-size: 12.5px; margin-top: 4px; line-height: 1.45; }
.it-tag { display: inline-block; min-width: 34px; margin-inline-end: 8px; font-size: 10px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: rgba(var(--v-theme-on-surface), .55); }
.it-tag--do { color: rgb(var(--v-theme-primary)); }
.it-mail { margin-top: 6px; }
.it-mail-toggle { font-size: 12.5px; text-decoration: none; display: inline-flex; align-items: center; gap: 2px; }
.it-mail-head { margin-top: 8px; font-size: 11px; font-weight: 600; letter-spacing: .04em; color: rgba(var(--v-theme-on-surface), .6); }
.it-mail-body { margin: 4px 0 0; padding: 10px 12px; max-height: 360px; overflow: auto; white-space: pre-wrap; word-break: break-word; font-family: 'IBM Plex Mono', ui-monospace, monospace; font-size: 12px; line-height: 1.5; background: rgba(var(--v-theme-on-surface), .05); border-inline-start: 2px solid rgba(var(--v-theme-on-surface), .25); }

/* Next-generation look. */
.it-list { border-color: var(--noc-line); border-radius: var(--nx-radius-panel); background: var(--noc-card); overflow: hidden; }
.it-row { padding: 16px 20px; border-block-end-color: var(--noc-line); }
.it-title { font-size: 14px; }
</style>
