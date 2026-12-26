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
  mail_servers: {
    software: string, version: string | null, host: string | null, kind: string, end_of_support: string | null,
    cve_state: string | null, cve_total: number | null, cve_exploited: number | null, cve_critical: number | null, cve_note: string | null,
    top_cves: { id: string, score: number | null, exploited: boolean }[]
  }[]
  facts: { label: string, value: string, flag: 'bad' | 'warn' | null, note: string | null }[]
  domains: { role: string, domain: string, verdict: string, score: number | null, note: string | null, created_days: number | null }[]
  ips: { ip: string, role: string, owner: string | null, flags: string[], flags_checked: boolean }[]
  score: number
}

const headers = ref('')
const loading = ref(false)
const error = ref('')
const check = ref<Check | null>(null)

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
const mojo = ref('')
const sending = ref(false)
const sent = ref('')
const sentMojo = ref<string | null>(null)
const sendError = ref('')

async function send() {
  if (!check.value)
    return
  sending.value = true
  sendError.value = ''
  try {
    const r = await api<{ case_number: string, mojo_ticket: string | null }>('/api/email-check/escalate', {
      method: 'POST', body: { lookup_id: check.value.lookup_id, note: note.value || undefined, mojo_ticket: mojo.value || undefined },
    })

    sent.value = r.case_number
    sentMojo.value = r.mojo_ticket
    mojo.value = ''
    sendOpen.value = false
    note.value = ''
  }
  catch (e: any) { sendError.value = e?.data?.errors?.mojo_ticket?.[0] ?? e?.data?.message ?? 'Could not send it. Try again.' }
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

    <EmailCheckResult v-if="check" :check="check" :sent="sent" :sent-mojo="sentMojo" @send="sendOpen = true" />

    <VDialog v-model="sendOpen" transition="slide-x-reverse-transition" content-class="nodus-drawer nodus-drawer--sm">
      <VCard title="Send to security">
        <template #append>
          <VBtn icon="ri-close-line" variant="text" size="small" aria-label="Close" @click="sendOpen = false" />
        </template>
        <VCardText class="d-flex flex-column ga-3">
          <p class="text-body-2 text-medium-emphasis mb-0">
            Security receives the full analysis and the headers you pasted. Add anything they should know.
          </p>
          <VTextField
            v-model="mojo"
            label="Mojo ticket number"
            placeholder="1234567"
            variant="outlined" density="comfortable"
            hint="The Mojo ticket this email came in on, so security can find the conversation."
            persistent-hint
            class="mb-1"
          />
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
.email-check__how p { font-size: 14px; line-height: 1.6; margin-block-end: 8px; }
</style>
