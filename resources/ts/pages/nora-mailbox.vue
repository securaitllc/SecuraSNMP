<script setup lang="ts">
import { api } from '@/composables/useApi'
import { useAuthStore } from '@/stores/auth'
import { formatDateTime } from '@/utils/datetime'

definePage({ meta: { layout: 'default', requiresAdmin: true } })

interface Reply { id: number, from_address: string | null, authenticated: boolean, subject: string | null, received_at: string, ticket_number: string | null, body: string | null }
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

const auth = useAuthStore()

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
const data = ref<Mailbox | null>(null)
const loading = ref(false)
const error = ref('')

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
}

async function load() {
  loading.value = true
  error.value = ''
  try {
    data.value = await api<Mailbox>('/api/nora/mailbox')
  }
  catch (e: any) {
    error.value = e?.data?.message ?? 'Could not load the NORA mailbox.'
  }
  finally {
    loading.value = false
  }
}

onMounted(() => {
  if (auth.isSuperAdmin)
    load()
})
</script>

<template>
  <div>
    <div class="page-head">
      <div>
        <h4 class="text-h4 mb-1">NORA Mailbox</h4>
        <p class="text-body-2 text-medium-emphasis mb-0">Every email sent to Lumen NORA and every reply, in full.</p>
      </div>
      <VBtn v-if="auth.isSuperAdmin" variant="text" icon="ri-refresh-line" :loading="loading" @click="load" />
    </div>

    <VAlert v-if="!auth.isSuperAdmin" type="info" variant="tonal">The NORA mailbox is a super administrator function.</VAlert>

    <template v-else>
      <VAlert v-if="error" type="error" variant="tonal" class="mb-4">{{ error }}</VAlert>

      <div v-if="data" class="d-flex flex-wrap align-center ga-2 mb-4">
        <VChip v-if="mailboxChip" size="small" label :color="mailboxChip.color" variant="tonal">
          {{ mailboxChip.text }}
        </VChip>
        <VChip v-if="sendChip" size="small" label :color="sendChip.color" variant="tonal">
          {{ sendChip.text }}
        </VChip>
        <span class="text-caption text-medium-emphasis">
          {{ data.status.mailbox || '—' }} ↔ {{ data.status.nora_address }}
          <template v-if="data.status.last_read_through"> · newest mail {{ formatDateTime(data.status.last_read_through) }}</template>
        </span>
      </div>
      <VAlert v-if="mailboxChip?.detail" type="error" variant="tonal" density="compact" class="mb-2">Mailbox read: {{ mailboxChip.detail }}</VAlert>
      <VAlert v-if="sendChip?.detail" type="error" variant="tonal" density="compact" class="mb-2">Last send: {{ sendChip.detail }}</VAlert>
      <p v-if="data" class="text-caption text-medium-emphasis mb-4">
        "Accepted" means Microsoft took the email for delivery. Only a reply from Lumen shows NORA acted on it.
      </p>

      <VCard v-if="data" class="mb-4">
        <VCardTitle class="text-subtitle-1">Requests</VCardTitle>
        <VCardText v-if="!data.requests.length" class="text-medium-emphasis">Nothing has been sent to NORA yet.</VCardText>
        <VExpansionPanels v-else variant="accordion" multiple>
          <VExpansionPanel v-for="r in data.requests" :key="r.id">
            <VExpansionPanelTitle>
              <div class="d-flex flex-wrap align-center ga-2 w-100">
                <span class="text-body-2 font-weight-medium">{{ kindLabel[r.kind] ?? r.kind }}</span>
                <span class="text-body-2">{{ r.circuit?.site?.name ?? '—' }}</span>
                <span class="mono text-caption text-medium-emphasis">{{ r.circuit?.isp_name }} {{ r.circuit?.circuit_id }}</span>
                <VSpacer />
                <VChip v-if="r.ticket_number" size="x-small" color="info" variant="tonal" label>#{{ r.ticket_number }}</VChip>
                <VChip v-if="r.replies.length" size="x-small" color="success" variant="tonal" label>{{ r.replies.length }} {{ r.replies.length === 1 ? 'reply' : 'replies' }}</VChip>
                <VChip v-else size="x-small" variant="tonal" label>awaiting reply</VChip>
                <span class="text-caption text-medium-emphasis">{{ r.sent_by || '—' }} · {{ formatDateTime(r.sent_at) }}</span>
              </div>
            </VExpansionPanelTitle>
            <VExpansionPanelText>
              <div class="nm-mail">
                <div class="text-caption text-medium-emphasis mb-1">Sent · {{ formatDateTime(r.sent_at) }} · impact {{ r.impact ?? '—' }}</div>
                <div class="text-body-2 font-weight-medium mb-1">{{ r.subject }}</div>
                <pre class="nm-body">{{ r.body }}</pre>
              </div>
              <div v-for="rp in r.replies" :key="rp.id" class="nm-mail nm-mail--reply">
                <div class="text-caption text-medium-emphasis mb-1">
                  Reply from {{ rp.from_address ?? '—' }} · {{ formatDateTime(rp.received_at) }}
                  <VChip size="x-small" :color="rp.authenticated ? 'success' : 'warning'" variant="tonal" label class="ms-1">{{ rp.authenticated ? 'verified Lumen' : 'not verified' }}</VChip>
                  <VChip v-if="rp.ticket_number" size="x-small" color="info" variant="tonal" label class="ms-1">#{{ rp.ticket_number }}</VChip>
                </div>
                <div class="text-body-2 font-weight-medium mb-1">{{ rp.subject }}</div>
                <pre class="nm-body">{{ rp.body }}</pre>
              </div>
            </VExpansionPanelText>
          </VExpansionPanel>
        </VExpansionPanels>
      </VCard>

      <VCard v-if="data?.unmatched.length">
        <VCardTitle class="text-subtitle-1">Lumen mail not tied to a request</VCardTitle>
        <VCardText>
          <div v-for="rp in data.unmatched" :key="rp.id" class="nm-mail">
            <div class="text-caption text-medium-emphasis mb-1">
              {{ rp.from_address ?? '—' }} · {{ formatDateTime(rp.received_at) }}
              <VChip v-if="rp.ticket_number" size="x-small" color="info" variant="tonal" label class="ms-1">#{{ rp.ticket_number }}</VChip>
            </div>
            <div class="text-body-2 font-weight-medium mb-1">{{ rp.subject }}</div>
            <pre class="nm-body">{{ rp.body }}</pre>
          </div>
        </VCardText>
      </VCard>
    </template>
  </div>
</template>

<style scoped>
.nm-mail { padding: 10px 0; border-block-start: 1px solid rgba(var(--v-theme-on-surface), .08); }
.nm-mail:first-child { border-block-start: none; }
.nm-mail--reply { padding-inline-start: 16px; border-inline-start: 2px solid rgba(var(--v-theme-success), .5); }
.nm-body { white-space: pre-wrap; font-family: inherit; font-size: .8125rem; margin: 0; opacity: .85; max-height: 420px; overflow: auto; }
</style>
