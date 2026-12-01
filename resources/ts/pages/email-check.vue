<script lang="ts" setup>
import { api } from '@/composables/useApi'

definePage({
  meta: {
    layout: 'default',
    requiresEmailCheck: true,
  },
})

interface Check {
  lookup_id: number
  verdict: 'safe' | 'suspicious' | 'dangerous' | 'incomplete'
  advice: string[]
  reasons: { severity: string, text: string }[]
  message: { from: string | null, from_name: string | null, reply_to: string | null, subject: string | null, date: string | null, sent_from: string | null }
  checks: { spf: string | null, dkim: string | null, dmarc: string | null }
  facts: { label: string, value: string, flag: 'bad' | 'warn' | null, note: string | null }[]
  domains: { role: string, domain: string, verdict: string, score: number | null, note: string | null, created_days: number | null }[]
  ips: { ip: string, role: string, owner: string | null, flags: string[], flags_checked: boolean }[]
  score: number
}

const headers = ref('')
const loading = ref(false)
const error = ref('')
const check = ref<Check | null>(null)

const verdictLine: Record<string, string> = {
  safe: 'Nothing wrong was found in how this email was sent.',
  suspicious: 'Be careful with this email.',
  dangerous: 'Do not act on this email.',
  incomplete: 'The headers are incomplete, so this email could not be checked.',
}

// Red flags first; plain details stay folded so the list reads as a decision.
const grouped = computed(() => {
  const r = check.value?.reasons ?? []

  return {
    critical: r.filter(x => x.severity === 'critical'),
    warning: r.filter(x => x.severity === 'warning'),
    info: r.filter(x => x.severity === 'info'),
  }
})
const showDetails = ref(false)

const domainColor: Record<string, string> = { clean: 'success', suspicious: 'warning', malicious: 'error', unregistered: 'warning' }

function domainAge(days: number | null) {
  if (days === null)
    return ''
  if (days < 60)
    return `registered ${days} days ago`
  if (days < 730)
    return `registered ${Math.round(days / 30)} months ago`

  return `registered ${Math.floor(days / 365)} years ago`
}



// A whole email pasted with its attachments can be several megabytes, which locks
// the page while the browser lays it out. Headers are at the top, so only the start
// of an oversized paste is kept.
const PASTE_LIMIT = 150000
const pasteNote = ref('')
function onPaste(e: ClipboardEvent) {
  const text = e.clipboardData?.getData('text') ?? ''

  pasteNote.value = ''
  if (text.length <= PASTE_LIMIT)
    return
  e.preventDefault()
  headers.value = text.slice(0, PASTE_LIMIT)
  pasteNote.value = `That paste was ${(text.length / 1048576).toFixed(1)} MB, more than headers ever are. Only the first part was kept, which is where the headers are.`
}

async function run() {
  if (!headers.value.trim())
    return
  loading.value = true
  error.value = ''
  check.value = null
  sent.value = ''
  try {
    // Several live lookups run one after another; allow them the time.
    check.value = await api<Check>('/api/email-check/analyze', { method: 'POST', body: { target: headers.value }, timeout: 150000 })
  }
  catch (e: any) { error.value = e?.data?.message ?? 'The check failed. Try again.' }
  finally { loading.value = false }
}

function reset() {
  pasteNote.value = ''
  headers.value = ''
  check.value = null
  error.value = ''
  sent.value = ''
}

// Send to security
const sendOpen = ref(false)
const note = ref('')
const sending = ref(false)
const sent = ref('')
const sendError = ref('')

async function send() {
  if (!check.value)
    return
  sending.value = true
  sendError.value = ''
  try {
    const r = await api<{ case_number: string }>('/api/email-check/escalate', {
      method: 'POST', body: { lookup_id: check.value.lookup_id, note: note.value || undefined },
    })

    sent.value = r.case_number
    sendOpen.value = false
    note.value = ''
  }
  catch (e: any) { sendError.value = e?.data?.message ?? 'Could not send it. Try again.' }
  finally { sending.value = false }
}
</script>

<template>
  <div class="email-check">
    <div class="page-head">
      <div class="page-head__id">
        <VIcon icon="ri-mail-check-line" size="24" class="text-info" />
        <div>
          <h4 class="text-h4 mb-1">Email check</h4>
          <p class="text-body-2 text-medium-emphasis mb-0">
            Paste the headers of a reported email to see whether it is safe. The sender is never contacted.
          </p>
        </div>
      </div>
    </div>

    <VCard class="mb-4">
      <VCardText>
        <VTextarea
          v-model="headers"
          placeholder="Paste the full email headers here, starting from the first &quot;Received:&quot; line"
          variant="outlined"
          rows="9"
          hide-details
          class="email-check__input"
          @paste="onPaste"
        />
        <VAlert v-if="pasteNote" type="info" variant="tonal" density="compact" class="mt-3">{{ pasteNote }}</VAlert>
        <div class="d-flex align-center flex-wrap ga-3 mt-3">
          <VBtn color="primary" size="large" :loading="loading" prepend-icon="ri-search-line" @click="run">Check this email</VBtn>
          <VBtn v-if="check || headers" variant="text" @click="reset">Clear</VBtn>
        </div>
        <div v-if="loading" class="mt-3">
          <VProgressLinear indeterminate color="primary" class="mb-2" />
          <div class="text-body-2 text-medium-emphasis">
            Checking the sender's domain, the reply address and every server the message passed through. This usually takes 15 to 40 seconds. Please wait, the page is working.
          </div>
        </div>
        <VAlert v-if="error" type="error" variant="tonal" density="compact" class="mt-3">{{ error }}</VAlert>

        <VExpansionPanels class="mt-4">
          <VExpansionPanel title="How do I get the headers?">
            <VExpansionPanelText>
              <div class="email-check__how">
                <p><b>Outlook (desktop):</b> open the email in its own window, then File → Properties. Copy everything in the "Internet headers" box.</p>
                <p><b>Outlook on the web:</b> open the email, click the three dots (…) → View → View message details. Copy all of it.</p>
                <p><b>Gmail:</b> open the email, click the three dots → Show original → Copy to clipboard.</p>
                <p class="mb-0">Ask the person to forward the email <b>as an attachment</b> if they cannot do this. A normal forward loses the original headers.</p>
              </div>
            </VExpansionPanelText>
          </VExpansionPanel>
        </VExpansionPanels>
      </VCardText>
    </VCard>

    <template v-if="check">
      <VerdictBanner
        class="mb-4"
        :verdict="check.verdict"
        :score="check.verdict === 'incomplete' ? null : check.score"
        :title="verdictLine[check.verdict]"
        :subtitle="`From ${check.message.from ?? 'unknown sender'}${check.message.subject ? ` · ${check.message.subject}` : ''}`"
      />

      <VRow>
        <VCol cols="12" md="7">
          <VCard class="mb-4">
            <VCardItem><VCardTitle class="text-body-1">Key facts</VCardTitle></VCardItem>
            <div class="facts">
              <div v-for="f in check.facts" :key="f.label" class="fact" :class="f.flag ? `fact--${f.flag}` : ''">
                <div class="fact__label">
                  {{ f.label }}
                  <span v-if="f.flag" class="fact__tag">{{ f.flag === 'bad' ? 'Problem' : 'Check' }}</span>
                </div>
                <div class="fact__body">
                  <div class="fact__value">{{ f.value }}</div>
                  <div v-if="f.note" class="fact__note">{{ f.note }}</div>
                </div>
              </div>
              <div v-if="check.message.date" class="fact">
                <div class="fact__label">Date</div>
                <div class="fact__body"><div class="fact__value fact__value--plain">{{ check.message.date }}</div></div>
              </div>
            </div>
          </VCard>

          <VCard>
            <VCardItem><VCardTitle class="text-body-1">Why</VCardTitle></VCardItem>
            <VCardText>
              <div v-if="!check.reasons.length" class="text-body-2 text-medium-emphasis">Nothing unusual was found in how this message was sent.</div>
              <template v-if="grouped.critical.length">
                <div class="why__head why__head--bad">Red flags · {{ grouped.critical.length }}</div>
                <div v-for="(r, i) in grouped.critical" :key="`c${i}`" class="why__row why__row--bad">{{ r.text }}</div>
              </template>
              <template v-if="grouped.warning.length">
                <div class="why__head why__head--warn">Warnings · {{ grouped.warning.length }}</div>
                <div v-for="(r, i) in grouped.warning" :key="`w${i}`" class="why__row why__row--warn">{{ r.text }}</div>
              </template>
              <template v-if="grouped.info.length">
                <button type="button" class="why__toggle" @click="showDetails = !showDetails">
                  {{ showDetails ? 'Hide' : 'Show' }} details · {{ grouped.info.length }}
                </button>
                <template v-if="showDetails">
                  <div v-for="(r, i) in grouped.info" :key="`i${i}`" class="why__row">{{ r.text }}</div>
                </template>
              </template>
            </VCardText>
          </VCard>
        </VCol>

        <VCol cols="12" md="5">
          <VCard class="mb-4 todo" :class="`todo--${check.verdict}`">
            <VCardItem><VCardTitle class="text-body-1">What to do</VCardTitle></VCardItem>
            <VCardText>
              <ol class="email-check__steps">
                <li v-for="a in check.advice" :key="a">{{ a }}</li>
              </ol>
              <div v-if="sent" class="sent mt-4">
                Sent to security as <b>{{ sent }}</b>. Give that number to anyone who asks about this email.
              </div>
              <VBtn
                v-else
                class="mt-4"
                block
                :color="check.verdict === 'safe' ? undefined : 'primary'"
                :variant="check.verdict === 'safe' ? 'outlined' : 'flat'"
                @click="sendOpen = true"
              >
                Send to security
              </VBtn>
            </VCardText>
          </VCard>

          <VCard>
            <VCardItem><VCardTitle class="text-body-1">Checked just now</VCardTitle></VCardItem>
            <VCardText>
              <div v-if="!check.domains.length && !check.ips.length" class="text-body-2 text-medium-emphasis">
                No domain or address could be read from these headers.
              </div>
              <div v-for="d in check.domains" :key="d.role + d.domain" class="email-check__item">
                <div class="d-flex align-center flex-wrap ga-2">
                  <span class="text-medium-emphasis">{{ d.role }}</span>
                  <span class="email-check__mono">{{ d.domain }}</span>
                  <VChip size="x-small" variant="tonal" class="text-capitalize" :color="domainColor[d.verdict] ?? 'secondary'">{{ d.verdict }}</VChip>
                </div>
                <div class="text-caption text-medium-emphasis">
                  {{ [domainAge(d.created_days), d.note].filter(Boolean).join(' · ') || 'No details available.' }}
                </div>
              </div>
              <div v-for="i in check.ips" :key="i.ip" class="email-check__item">
                <div class="d-flex align-center flex-wrap ga-2">
                  <span class="text-medium-emphasis">{{ i.role }}</span>
                  <span class="email-check__mono">{{ i.ip }}</span>
                  <VChip v-for="f in i.flags" :key="f" size="x-small" variant="tonal" color="error">{{ f }}</VChip>
                  <VChip v-if="!i.flags.length" size="x-small" variant="tonal" :color="i.flags_checked ? 'success' : 'secondary'">
                    {{ i.flags_checked ? 'no threat flags' : 'threat flags not checked' }}
                  </VChip>
                </div>
                <div class="text-caption text-medium-emphasis">{{ i.owner ?? 'Owner unknown' }}</div>
              </div>
            </VCardText>
          </VCard>
        </VCol>
      </VRow>
    </template>

    <VDialog v-model="sendOpen" transition="slide-x-reverse-transition" content-class="nodus-drawer nodus-drawer--sm">
      <VCard title="Send to security">
        <VCardText class="d-flex flex-column ga-3">
          <p class="text-body-2 text-medium-emphasis mb-0">
            Security receives the full analysis and the headers you pasted. Add anything they should know.
          </p>
          <VTextarea
            v-model="note"
            label="Note (optional)"
            placeholder="Who received it, what they did, anything odd about it"
            variant="outlined" density="comfortable" rows="5" hide-details
          />
          <VAlert v-if="sendError" type="error" variant="tonal" density="compact">{{ sendError }}</VAlert>
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn variant="text" @click="sendOpen = false">Cancel</VBtn>
          <VBtn color="primary" :loading="sending" @click="send">Send</VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </div>
</template>

<style scoped>
.email-check__input :deep(textarea) { font-family: 'IBM Plex Mono', ui-monospace, monospace; font-size: 12px; line-height: 1.5; white-space: pre; overflow-x: auto; }
.email-check__mono { font-family: 'IBM Plex Mono', ui-monospace, monospace; }
.email-check__how p { font-size: 14px; line-height: 1.6; margin-block-end: 8px; }
.email-check__steps { margin: 0; padding-inline-start: 20px; font-size: 15px; line-height: 1.7; }
.facts { border-block-start: 1px solid rgba(var(--v-theme-on-surface), 0.08); }
.fact { display: grid; grid-template-columns: 170px 1fr; gap: 16px; padding: 11px 20px; border-block-end: 1px solid rgba(var(--v-theme-on-surface), 0.08); border-inline-start: 4px solid transparent; }
.fact:last-child { border-block-end: 0; }
.fact__label { font-size: 13px; color: rgba(var(--v-theme-on-surface), 0.62); display: flex; flex-direction: column; align-items: flex-start; gap: 4px; }
.fact__tag { font-size: 10.5px; font-weight: 700; letter-spacing: 0.08em; text-transform: uppercase; padding: 1px 6px; }
.fact__value { font-family: 'IBM Plex Mono', ui-monospace, monospace; font-size: 13.5px; overflow-wrap: anywhere; }
.fact__value--plain { font-family: inherit; }
.fact__note { margin-block-start: 3px; font-size: 12.5px; line-height: 1.45; color: rgba(var(--v-theme-on-surface), 0.75); }
.fact--bad { border-inline-start-color: rgb(var(--v-theme-error)); background: rgba(var(--v-theme-error), 0.07); }
.fact--bad .fact__value { color: rgb(var(--v-theme-error)); font-weight: 600; }
.fact--bad .fact__tag { color: rgb(var(--v-theme-error)); border: 1px solid rgba(var(--v-theme-error), 0.6); }
.fact--warn { border-inline-start-color: rgb(var(--v-theme-warning)); background: rgba(var(--v-theme-warning), 0.06); }
.fact--warn .fact__value { font-weight: 600; }
.fact--warn .fact__tag { color: rgb(var(--v-theme-warning)); border: 1px solid rgba(var(--v-theme-warning), 0.6); }
.why__head { margin-block: 4px 6px; font-size: 11px; font-weight: 700; letter-spacing: 0.08em; text-transform: uppercase; }
.why__head--bad { color: rgb(var(--v-theme-error)); }
.why__head--warn { color: rgb(var(--v-theme-warning)); margin-block-start: 14px; }
.why__row { padding: 7px 10px; margin-block-end: 4px; font-size: 14px; line-height: 1.5; border-inline-start: 3px solid rgba(var(--v-theme-on-surface), 0.2); }
.why__row--bad { border-inline-start-color: rgb(var(--v-theme-error)); background: rgba(var(--v-theme-error), 0.05); }
.why__row--warn { border-inline-start-color: rgb(var(--v-theme-warning)); }
.why__toggle { margin-block: 14px 6px; font-size: 12px; font-weight: 600; letter-spacing: 0.04em; color: rgb(var(--v-theme-primary)); background: none; border: 0; padding: 0; cursor: pointer; }
.why__toggle:focus-visible { outline: 2px solid rgb(var(--v-theme-primary)); outline-offset: 2px; }
.todo--dangerous { border: 1px solid rgba(var(--v-theme-error), 0.5); }
.todo--suspicious, .todo--incomplete { border: 1px solid rgba(var(--v-theme-warning), 0.5); }
.sent { padding: 10px 12px; font-size: 14px; border-inline-start: 4px solid rgb(var(--v-theme-success)); background: rgba(var(--v-theme-success), 0.08); }
@media (max-width: 600px) { .fact { grid-template-columns: 1fr; gap: 4px; } }
.email-check__item { padding-block: 7px; border-block-end: 1px solid rgba(var(--v-theme-on-surface), 0.08); font-size: 13px; }
.email-check__item:last-child { border-block-end: 0; }
.email-check__kv { display: flex; justify-content: space-between; gap: 12px; padding: 5px 0; font-size: 13px; }
.email-check__kv > span:first-child { color: rgba(var(--v-theme-on-surface), 0.6); flex: 0 0 auto; }
.email-check__kv > span:last-child { text-align: end; min-width: 0; overflow-wrap: anywhere; }
</style>
