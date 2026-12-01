<script lang="ts" setup>
import { api } from '@/composables/useApi'

type Mode = 'domain' | 'email' | 'headers' | 'ip' | 'phone'
interface Ioc { type: string, value: string, confidence?: string, source?: string, note?: string }

const router = useRouter()
const mode = ref<Mode>('domain')
const query = ref('')
const loading = ref(false)
const error = ref('')
const result = ref<any>(null)

// What the result on screen came from. The tab can change after a search; the
// result must keep rendering as what it is.
const shown = ref<Mode>('domain')
const collected = ref<Ioc[]>([])

// The written finding of each lookup, kept beside the indicators so a case says
// why they are on it.
const findings = ref<string[]>([])

const placeholder = computed(() => ({
  domain: 'masseyservices.nowsso.com',
  email: 'first.last@example.com',
  headers: 'Paste the full email headers here, starting from the first "Received:" line',
  ip: '45.133.1.77',
  phone: '+1 (407) 555-0142',
}[mode.value]))

const verdictColor: Record<string, string> = { malicious: 'error', suspicious: 'warning', clean: 'success' }

const mailKind: Record<string, string> = {
  'mailbox': 'Mailbox service',
  'api': 'Email API (read by software)',
  'forwarding': 'Forwarding or alias service',
  'gateway': 'Mail security gateway',
  'self-hosted': 'Own mail server',
  'none': 'Does not receive mail',
}

const sevColor: Record<string, string> = { critical: 'error', warning: 'warning', info: 'secondary' }
const authColor = (v?: string | null) => (v === 'pass' ? 'success' : (v === 'fail' || v === 'softfail' ? 'error' : 'secondary'))

function delay(sec?: number | null) {
  if (sec === null || sec === undefined)
    return '—'
  if (Math.abs(sec) < 90)
    return `${sec} s`

  return `${Math.round(sec / 60)} min`
}

const day = (v?: string | null) => (v ? v.slice(0, 10) : '—')

function age(days?: number | null) {
  if (days === null || days === undefined)
    return ''
  if (days < 60)
    return `${days} days old`
  if (days < 730)
    return `${Math.round(days / 30)} months old`

  return `${Math.floor(days / 365)} years old`
}

async function run() {
  if (!query.value.trim())
    return
  loading.value = true
  error.value = ''
  result.value = null

  // An address pasted into the Domain tab is still an address.
  if (mode.value === 'domain' && query.value.includes('@'))
    mode.value = 'email'
  const kind = mode.value
  try {
    const res = await api<{ result: any, iocs: Ioc[], explanation?: string }>(`/api/osint/lookup/${kind}`, {
      method: 'POST', body: { target: query.value.trim() },
    })
    shown.value = kind
    result.value = res.result
    if (res.explanation && !findings.value.includes(res.explanation))
      findings.value.push(res.explanation)
    for (const i of res.iocs ?? []) {
      if (!collected.value.some(c => c.type === i.type && c.value === i.value))
        collected.value.push(i)
    }
  }
  catch (e: any) { error.value = e?.data?.message ?? 'Lookup failed.' }
  finally { loading.value = false }
}

function removeIoc(i: Ioc) {
  collected.value = collected.value.filter(c => !(c.type === i.type && c.value === i.value))
}

// Where the collected indicators go: a new case, or one already open.
//
// Before this, "Create case" was the only exit — so a second round of searching
// produced a second case rather than enriching the one being worked.
const openCases = ref<{ id: number, case_number: string, title: string }[]>([])
const attachOpen = ref(false)
const attachTo = ref<number | null>(null)
const attaching = ref(false)
const attachNote = ref('')

async function loadOpenCases() {
  const rows = await api<any[]>('/api/osint/cases')

  openCases.value = (Array.isArray(rows) ? rows : rows?.data ?? [])
    .filter((c: any) => c.status !== 'closed')
    .map((c: any) => ({ id: c.id, case_number: c.case_number, title: c.title }))
}

async function attachToCase() {
  if (!attachTo.value)
    return
  attaching.value = true
  attachNote.value = ''
  try {
    const r = await api<{ added: number, duplicates: number }>(
      `/api/osint/cases/${attachTo.value}/iocs`,
      { method: 'POST', body: { iocs: collected.value, finding: findings.value.join('\n\n') || undefined } },
    )

    // Say what actually happened — "2 added, 5 already on the case" beats a bare tick.
    attachNote.value = r.duplicates
      ? `${r.added} added · ${r.duplicates} already on the case`
      : `${r.added} added`
    collected.value = []
    findings.value = []
    attachOpen.value = false
    router.push({ name: 'osint-cases-id', params: { id: attachTo.value } })
  }
  finally { attaching.value = false }
}

// Create case
const caseDialog = ref(false)
const caseForm = ref({ title: '', severity: 'high', mitre: ['T1566'] as string[], summary: '' })
const savingCase = ref(false)
function openCase() {
  caseForm.value.title = result.value?.summary?.from?.address ? `Investigation — ${result.value.summary.from.address}` : result.value?.host ? `Investigation — ${result.value.host}` : 'OSINT investigation'
  caseForm.value.summary = findings.value.join('\n\n')
  caseDialog.value = true
}
async function createCase() {
  savingCase.value = true
  try {
    const c = await api<{ id: number }>('/api/osint/cases', {
      method: 'POST',
      body: { ...caseForm.value, iocs: collected.value },
    })
    caseDialog.value = false
    router.push({ name: 'osint-cases-id', params: { id: c.id } })
  }
  finally { savingCase.value = false }
}
</script>

<template>
  <div>
    <div class="page-head">
      <div class="page-head__id">
        <VIcon icon="ri-search-eye-line" size="24" class="text-info" />
        <div>
          <div class="d-flex align-center flex-wrap ga-2 mb-1">
            <h4 class="text-h4 mb-0">OSINT Console</h4>
            <VChip size="small" color="warning" variant="tonal" prepend-icon="ri-lock-2-line">super-admin</VChip>
          </div>
          <p class="text-body-2 text-medium-emphasis mb-0">Investigate a domain, email address, email headers, IP or phone — collect IoCs, open a case. Every lookup is audit-logged.</p>
        </div>
      </div>
      <div class="d-flex ga-2">
        <VBtn variant="text" prepend-icon="ri-folder-shield-2-line" :to="{ name: 'osint-cases' }">Cases</VBtn>
        <VBtn variant="text" prepend-icon="ri-settings-4-line" :to="{ name: 'osint-settings' }">Integrations</VBtn>
      </div>
    </div>

    <VCard class="mb-4">
      <VCardText>
        <VTabs v-model="mode" density="comfortable" color="primary" class="mb-3">
          <VTab value="domain">Domain</VTab>
          <VTab value="email">Email</VTab>
          <VTab value="headers">Email headers</VTab>
          <VTab value="ip">IP</VTab>
          <VTab value="phone">Phone</VTab>
        </VTabs>
        <div v-if="mode === 'headers'">
          <VTextarea
            v-model="query"
            :placeholder="placeholder"
            variant="outlined"
            rows="8"
            hide-details
            class="ce-mono osint-headers"
          />
          <div class="d-flex align-center ga-3 mt-3">
            <VBtn color="primary" size="large" :loading="loading" prepend-icon="ri-search-line" @click="run">Analyze</VBtn>
            <span class="text-caption text-medium-emphasis">The sender is never contacted. The origin IP and the sender's domain are checked live.</span>
          </div>
        </div>
        <div v-else class="d-flex ga-2">
          <VTextField
            v-model="query"
            :placeholder="placeholder"
            density="comfortable"
            variant="outlined"
            hide-details
            class="ce-mono"
            @keydown.enter="run"
          />
          <VBtn color="primary" size="large" :loading="loading" prepend-icon="ri-search-line" @click="run">Investigate</VBtn>
        </div>
        <VAlert v-if="error" type="error" variant="tonal" density="compact" class="mt-3">{{ error }}</VAlert>
      </VCardText>
    </VCard>

    <!-- Domain result -->
    <template v-if="result && (shown === 'domain' || shown === 'email')">
      <VAlert
        :type="result.risk.verdict === 'clean' ? 'success' : (result.risk.verdict === 'malicious' ? 'error' : 'warning')"
        variant="tonal"
        class="mb-4"
      >
        <div class="d-flex align-center">
          <div>
            <div class="font-weight-medium text-capitalize">{{ result.risk.verdict }} — risk {{ result.risk.score }}/100</div>
            <div class="text-caption">{{ result.risk.reasons.join(' · ') || 'No strong signals' }}</div>
          </div>
        </div>
      </VAlert>

      <VCard class="mb-4">
        <VCardItem>
          <VCardTitle class="text-body-1">
            What this is
            <span class="ce-mono text-medium-emphasis ms-2">{{ result.email?.address ?? result.host }}</span>
          </VCardTitle>
        </VCardItem>
        <VCardText>
          <ul class="osint-facts">
            <li v-if="result.email?.role_account">Shared role mailbox, not a named person.</li>
            <li v-if="result.email?.plus_tag">The address carries a "+" tag — a variation of another mailbox.</li>
            <li v-for="line in result.profile" :key="line">{{ line }}</li>
          </ul>
        </VCardText>
      </VCard>

      <VRow>
        <VCol cols="12" md="4">
          <VCard height="100%">
            <VCardItem><VCardTitle class="text-body-1">WHOIS</VCardTitle></VCardItem>
            <VCardText>
              <div class="osint-kv"><span>Registrar</span><span>{{ result.whois.registrar ?? '—' }}</span></div>
              <div class="osint-kv"><span>Created</span><span :class="{ 'text-error': result.whois.created_days !== null && result.whois.created_days <= 30 }">{{ day(result.whois.created) }}<span v-if="result.whois.created_days !== null" class="text-medium-emphasis"> · {{ age(result.whois.created_days) }}</span></span></div>
              <div class="osint-kv"><span>Updated</span><span>{{ day(result.whois.updated) }}</span></div>
              <div class="osint-kv"><span>Expires</span><span>{{ day(result.whois.expires) }}</span></div>
              <div class="osint-kv"><span>Registrant</span><span>{{ result.whois.registrant_org ?? result.whois.registrant_name ?? '—' }}<VChip v-if="result.whois.privacy" size="x-small" color="secondary" variant="tonal" class="ms-1">hidden</VChip></span></div>
              <div class="osint-kv"><span>Status</span><span class="ce-mono">{{ result.whois.status?.join(', ') || '—' }}</span></div>
              <div class="osint-kv"><span>Name servers</span><span class="ce-mono">{{ result.whois.nameservers?.join(', ') || '—' }}</span></div>
            </VCardText>
          </VCard>
        </VCol>
        <VCol cols="12" md="4">
          <VCard height="100%">
            <VCardItem><VCardTitle class="text-body-1">Mail</VCardTitle></VCardItem>
            <VCardText>
              <div class="osint-kv"><span>Received by</span><span>{{ result.mail.provider ?? (result.mail.mx?.[0] || '—') }}</span></div>
              <div class="osint-kv"><span>Type</span><span>{{ mailKind[result.mail.kind] ?? result.mail.kind }}</span></div>
              <div class="osint-kv"><span>SPF</span><span class="ce-mono">{{ result.mail.spf ?? 'none' }}</span></div>
              <div class="osint-kv"><span>DMARC</span><span>{{ result.mail.dmarc ? `policy ${result.mail.dmarc_policy ?? 'unreadable'}` : 'none' }}</span></div>
              <div class="osint-kv"><span>Lists</span><span>
                <VChip v-if="result.mail.disposable" size="x-small" color="error" variant="tonal">disposable</VChip>
                <VChip v-if="result.mail.free" size="x-small" color="secondary" variant="tonal">free provider</VChip>
                <span v-if="!result.mail.disposable && !result.mail.free">not on the disposable list</span>
              </span></div>
            </VCardText>
          </VCard>
        </VCol>
        <VCol cols="12" md="4">
          <VCard height="100%">
            <VCardItem><VCardTitle class="text-body-1">Web presence</VCardTitle></VCardItem>
            <VCardText>
              <div class="osint-kv"><span>Website address</span><span>{{ result.web.has_address ? 'yes' : 'none' }}</span></div>
              <div class="osint-kv"><span>Certificates issued</span><span>{{ result.web.ct_certificates ?? 'could not check' }}</span></div>
              <div class="osint-kv"><span>First archived</span><span>{{ result.web.first_archived ?? (result.web.present === null ? 'could not check' : 'never') }}</span></div>
              <div class="osint-kv"><span>Live certificate</span><span>{{ result.tls.has_cert ? (result.tls.issuer ?? 'yes') : 'none' }}</span></div>
            </VCardText>
          </VCard>
        </VCol>
        <VCol cols="12" md="6">
          <VCard height="100%">
            <VCardItem><VCardTitle class="text-body-1">DNS</VCardTitle></VCardItem>
            <VCardText>
              <div class="osint-kv"><span>A</span><span class="ce-mono">{{ result.dns.a?.join(', ') || '—' }}</span></div>
              <div class="osint-kv"><span>MX</span><span class="ce-mono">{{ result.dns.mx?.join(', ') || '—' }}</span></div>
              <div class="osint-kv"><span>NS</span><span class="ce-mono">{{ result.dns.ns?.join(', ') || '—' }}</span></div>
              <div class="osint-kv"><span>TXT</span><span class="ce-mono text-truncate d-inline-block" style="max-width: 60%">{{ result.dns.txt?.join(' ') || '—' }}</span></div>
            </VCardText>
          </VCard>
        </VCol>
        <VCol cols="12" md="6">
          <VCard height="100%">
            <VCardItem><VCardTitle class="text-body-1">Hosting</VCardTitle></VCardItem>
            <VCardText>
              <template v-if="result.ip_enrichment?.configured">
                <div class="osint-kv"><span>IP</span><span class="ce-mono">{{ result.ip_enrichment.ip }}</span></div>
                <div class="osint-kv"><span>ASN</span><span>AS{{ result.ip_enrichment.asn }} · {{ result.ip_enrichment.org }}</span></div>
                <div class="osint-kv"><span>Geo</span><span>{{ result.ip_enrichment.city }}, {{ result.ip_enrichment.country }}</span></div>
                <div class="osint-kv"><span>Flags</span><span>
                  <VChip v-if="result.ip_enrichment.is_threat" size="x-small" color="error">threat</VChip>
                  <VChip v-if="result.ip_enrichment.is_proxy" size="x-small" color="warning">proxy</VChip>
                  <VChip v-if="result.ip_enrichment.is_tor" size="x-small" color="warning">tor</VChip>
                  <span v-if="!result.ip_enrichment.is_threat && !result.ip_enrichment.is_proxy">—</span>
                </span></div>
              </template>
              <div v-else class="text-caption text-medium-emphasis">
                <span v-if="result.ip_enrichment && !result.ip_enrichment.configured">
                  Add an ipdata key in <RouterLink :to="{ name: 'osint-settings' }">Integrations</RouterLink> to enrich the host IP.
                </span>
                <span v-else>No host IP resolved for this domain (no A record).</span>
              </div>
            </VCardText>
          </VCard>
        </VCol>
        <VCol cols="12">
          <VCard>
            <VCardItem><VCardTitle class="text-body-1">Subdomains · {{ result.subdomains.length }}</VCardTitle></VCardItem>
            <VCardText>
              <div v-if="!result.subdomains.length" class="d-flex align-center flex-wrap ga-2 mb-1">
                <span class="text-caption text-medium-emphasis">None found via CT/passive sources.</span>
                <VChip
                  v-for="(status, src) in (result.sub_sources || {})"
                  :key="src"
                  size="x-small"
                  :color="String(status).startsWith('ok') ? 'success' : 'warning'"
                  variant="tonal"
                >{{ src }}: {{ status }}</VChip>
              </div>
              <div class="d-flex flex-wrap ga-2">
                <VChip v-for="s in result.subdomains" :key="s.name" size="small" variant="tonal" class="ce-mono">
                  {{ s.name }} <span class="text-medium-emphasis ml-1">· {{ s.source }}</span>
                </VChip>
              </div>
            </VCardText>
          </VCard>
        </VCol>
      </VRow>
    </template>

    <!-- Email header result -->
    <template v-if="result && shown === 'headers'">
      <VAlert
        :type="result.risk.verdict === 'clean' ? 'success' : (result.risk.verdict === 'malicious' ? 'error' : 'warning')"
        variant="tonal"
        class="mb-4"
      >
        <div class="font-weight-medium text-capitalize">{{ result.risk.verdict }} — risk {{ result.risk.score }}/100</div>
        <div class="text-caption">From {{ result.summary.from.address ?? 'unknown sender' }}</div>
      </VAlert>

      <VCard class="mb-4">
        <VCardItem><VCardTitle class="text-body-1">Findings</VCardTitle></VCardItem>
        <VCardText>
          <div v-if="!result.findings.length" class="text-caption text-medium-emphasis">Nothing unusual in these headers.</div>
          <div v-for="(f, i) in result.findings" :key="i" class="osint-finding">
            <VChip size="x-small" variant="tonal" :color="sevColor[f.severity]">{{ f.severity }}</VChip>
            <span>{{ f.text }}</span>
          </div>
        </VCardText>
      </VCard>

      <VRow>
        <VCol cols="12" md="6">
          <VCard height="100%">
            <VCardItem><VCardTitle class="text-body-1">Message</VCardTitle></VCardItem>
            <VCardText>
              <div class="osint-kv"><span>From</span><span><span v-if="result.summary.from.display">{{ result.summary.from.display }} · </span><span class="ce-mono">{{ result.summary.from.address ?? '—' }}</span></span></div>
              <div class="osint-kv"><span>Reply-To</span><span class="ce-mono">{{ result.summary.reply_to.address ?? '—' }}</span></div>
              <div class="osint-kv"><span>Bounce address</span><span class="ce-mono">{{ result.summary.return_path.address ?? '—' }}</span></div>
              <div class="osint-kv"><span>To</span><span class="ce-mono">{{ result.summary.to ?? '—' }}</span></div>
              <div class="osint-kv"><span>Subject</span><span>{{ result.summary.subject ?? '—' }}</span></div>
              <div class="osint-kv"><span>Date</span><span>{{ result.summary.date ?? '—' }}</span></div>
              <div class="osint-kv"><span>Message-ID</span><span class="ce-mono">{{ result.summary.message_id ?? '—' }}</span></div>
              <div class="osint-kv"><span>Mail program</span><span>{{ result.summary.mailer ?? '—' }}</span></div>
            </VCardText>
          </VCard>
        </VCol>
        <VCol cols="12" md="6">
          <VCard class="mb-4">
            <VCardItem><VCardTitle class="text-body-1">Authentication</VCardTitle></VCardItem>
            <VCardText>
              <div class="osint-kv"><span>Recorded by</span><span class="ce-mono">{{ result.auth.recorded_by ?? 'not recorded' }}</span></div>
              <div class="osint-kv"><span>SPF</span><span><VChip size="x-small" variant="tonal" :color="authColor(result.auth.spf)">{{ result.auth.spf ?? 'no result' }}</VChip></span></div>
              <div class="osint-kv"><span>DKIM</span><span><VChip size="x-small" variant="tonal" :color="authColor(result.auth.dkim)">{{ result.auth.dkim ?? 'no result' }}</VChip></span></div>
              <div class="osint-kv"><span>DMARC</span><span><VChip size="x-small" variant="tonal" :color="authColor(result.auth.dmarc)">{{ result.auth.dmarc ?? 'no result' }}</VChip></span></div>
              <div v-for="d in result.dkim" :key="d.selector + d.domain" class="osint-kv">
                <span>Signed by</span>
                <span><span class="ce-mono">{{ d.domain }}</span> · key {{ d.key_published ? 'published now' : 'not published now' }}</span>
              </div>
            </VCardText>
          </VCard>
          <VCard>
            <VCardItem><VCardTitle class="text-body-1">Origin, checked now</VCardTitle></VCardItem>
            <VCardText>
              <div v-if="!result.origin" class="text-caption text-medium-emphasis">No public originating IP in these headers.</div>
              <template v-else>
                <div class="osint-kv"><span>IP</span><span class="ce-mono">{{ result.origin.ip }}</span></div>
                <div class="osint-kv"><span>Reverse DNS</span><span class="ce-mono">{{ result.origin.reverse_dns ?? 'none' }}</span></div>
                <template v-if="result.origin.configured && !result.origin.error">
                  <div class="osint-kv"><span>Network</span><span>{{ result.origin.asn }} · {{ result.origin.org }}</span></div>
                  <div class="osint-kv"><span>Location</span><span>{{ [result.origin.city, result.origin.country].filter(Boolean).join(', ') || '—' }}</span></div>
                  <div class="osint-kv"><span>Flags</span><span>
                    <VChip v-if="result.origin.is_threat" size="x-small" color="error" variant="tonal">threat</VChip>
                    <VChip v-if="result.origin.is_proxy" size="x-small" color="warning" variant="tonal">proxy</VChip>
                    <VChip v-if="result.origin.is_vpn" size="x-small" color="warning" variant="tonal">vpn</VChip>
                    <VChip v-if="result.origin.is_tor" size="x-small" color="warning" variant="tonal">tor</VChip>
                    <span v-if="!result.origin.is_threat && !result.origin.is_proxy && !result.origin.is_vpn && !result.origin.is_tor">none</span>
                  </span></div>
                </template>
                <div v-else class="text-caption text-medium-emphasis mt-1">
                  <span v-if="!result.origin.configured">Add an ipdata key in <RouterLink :to="{ name: 'osint-settings' }">Integrations</RouterLink> for network, location and threat flags.</span>
                  <span v-else>IP details could not be fetched ({{ result.origin.error }}).</span>
                </div>
              </template>
            </VCardText>
          </VCard>
        </VCol>
        <VCol cols="12">
          <VCard>
            <VCardItem><VCardTitle class="text-body-1">Path · {{ result.hops.length }} hops, first to last</VCardTitle></VCardItem>
            <VCardText>
              <VTable density="compact" class="osint-hops">
                <thead>
                  <tr><th>#</th><th>From</th><th>IP</th><th>Received by</th><th>Protocol</th><th>Time (UTC)</th><th>Wait</th></tr>
                </thead>
                <tbody>
                  <tr v-for="(h, i) in result.hops" :key="i">
                    <td>{{ i + 1 }}</td>
                    <td class="ce-mono">{{ h.from ?? '—' }}</td>
                    <td class="ce-mono">{{ h.ip ?? '—' }}</td>
                    <td class="ce-mono">{{ h.by ?? '—' }}</td>
                    <td>{{ h.with ?? '—' }}</td>
                    <td class="text-no-wrap">{{ h.time ? h.time.slice(0, 19).replace('T', ' ') : '—' }}</td>
                    <td class="text-no-wrap">{{ i === 0 ? '—' : delay(h.delay) }}</td>
                  </tr>
                </tbody>
              </VTable>
            </VCardText>
          </VCard>
        </VCol>
        <VCol v-if="result.sender_domain" cols="12">
          <VCard>
            <VCardItem>
              <VCardTitle class="text-body-1">
                Sender's domain
                <span class="ce-mono text-medium-emphasis ms-2">{{ result.sender_domain.base }}</span>
                <VChip size="x-small" variant="tonal" class="ms-2 text-capitalize" :color="verdictColor[result.sender_domain.risk.verdict]">
                  {{ result.sender_domain.risk.verdict }} · {{ result.sender_domain.risk.score }}/100
                </VChip>
              </VCardTitle>
            </VCardItem>
            <VCardText>
              <ul class="osint-facts">
                <li v-for="line in result.sender_domain.profile" :key="line">{{ line }}</li>
                <li v-if="result.sender_domain.whois.created">Registered {{ day(result.sender_domain.whois.created) }} ({{ age(result.sender_domain.whois.created_days) }}) through {{ result.sender_domain.whois.registrar ?? 'an unknown registrar' }}.</li>
              </ul>
            </VCardText>
          </VCard>
        </VCol>
      </VRow>
    </template>

    <!-- IP result -->
    <VCard v-if="result && shown === 'ip'">
      <VCardText>
        <div v-if="!result.configured" class="text-medium-emphasis">
          Add an ipdata key in <RouterLink :to="{ name: 'osint-settings' }">Integrations</RouterLink> to run IP lookups.
        </div>
        <template v-else>
          <div class="osint-kv"><span>IP</span><span class="ce-mono">{{ result.ip }}</span></div>
          <div class="osint-kv"><span>ASN</span><span>AS{{ result.asn }} · {{ result.org }}</span></div>
          <div class="osint-kv"><span>Geo</span><span>{{ result.city }}, {{ result.country }}</span></div>
          <div class="osint-kv"><span>Flags</span><span>
            <VChip v-if="result.is_threat" size="x-small" color="error">threat</VChip>
            <VChip v-if="result.is_proxy" size="x-small" color="warning">proxy</VChip>
            <VChip v-if="result.is_vpn" size="x-small" color="warning">vpn</VChip>
            <VChip v-if="result.is_tor" size="x-small" color="warning">tor</VChip>
          </span></div>
        </template>
      </VCardText>
    </VCard>

    <!-- Phone result -->
    <VCard v-if="result && shown === 'phone'">
      <VCardText>
        <div v-if="!result.configured" class="text-medium-emphasis">
          Add a reverse-phone provider key in <RouterLink :to="{ name: 'osint-settings' }">Integrations</RouterLink>.
        </div>
        <template v-else>
          <VAlert :type="result.verdict === 'clean' ? 'success' : (result.verdict === 'malicious' ? 'error' : 'warning')" variant="tonal" density="compact" class="mb-3">
            <span class="text-capitalize">{{ result.verdict }}</span> — fraud score {{ result.fraud_score }}
          </VAlert>
          <div class="osint-kv"><span>Line type</span><span :class="{ 'text-error': result.is_voip }">{{ result.line_type }}{{ result.is_voip ? ' (VoIP)' : '' }}</span></div>
          <div class="osint-kv"><span>Carrier</span><span>{{ result.carrier ?? '—' }}</span></div>
          <div class="osint-kv"><span>Region</span><span>{{ result.region }} {{ result.country }}</span></div>
          <div class="osint-kv"><span>Recent abuse</span><span :class="{ 'text-error': result.recent_abuse }">{{ result.recent_abuse ? 'yes' : 'no' }}</span></div>
        </template>
      </VCardText>
    </VCard>

    <!-- IoC tray -->
    <VDialog v-model="attachOpen" max-width="460">
      <VCard title="Add to an existing case">
        <VCardText>
          <p class="text-body-2 text-medium-emphasis mb-4">
            {{ collected.length }} indicator{{ collected.length === 1 ? '' : 's' }} will be attached.
            Anything already on the case is skipped.
          </p>
          <VSelect
            v-model="attachTo" :items="openCases" item-value="id"
            :item-title="(c: any) => `${c.case_number} · ${c.title}`"
            label="Open case" variant="outlined" density="comfortable"
            no-data-text="No open cases yet"
          />
        </VCardText>
        <VCardActions class="justify-end pa-4 pt-0">
          <VBtn variant="tonal" @click="attachOpen = false">Cancel</VBtn>
          <VBtn color="primary" :loading="attaching" :disabled="!attachTo" @click="attachToCase">Attach</VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <VCard v-if="collected.length" class="mt-4" color="surface" variant="flat">
      <VCardText class="d-flex align-center flex-wrap ga-2">
        <span class="text-caption text-uppercase text-medium-emphasis">Collected IoCs</span>
        <VChip v-for="i in collected" :key="i.type + i.value" size="small" closable class="ce-mono" @click:close="removeIoc(i)">
          {{ i.type }} · {{ i.value }}
        </VChip>
        <VSpacer />
        <VBtn
          variant="tonal" prepend-icon="ri-folder-shared-line" class="me-2"
          @click="loadOpenCases(); attachOpen = true"
        >
          Add to existing case
        </VBtn>
        <VBtn color="primary" prepend-icon="ri-folder-add-line" @click="openCase">Create case · {{ collected.length }} IoCs</VBtn>
      </VCardText>
    </VCard>

    <VDialog v-model="caseDialog" transition="slide-x-reverse-transition" content-class="nodus-drawer">
      <VCard title="Create case">
        <VCardText class="d-flex flex-column ga-3">
          <VTextField v-model="caseForm.title" label="Title" variant="outlined" density="comfortable" hide-details />
          <VSelect v-model="caseForm.severity" :items="['low', 'medium', 'high', 'critical']" label="Severity" variant="outlined" density="comfortable" hide-details />
          <VTextarea v-model="caseForm.summary" label="Findings" variant="outlined" density="comfortable" rows="9" auto-grow hide-details />
          <VCombobox v-model="caseForm.mitre" label="MITRE ATT&CK" multiple chips variant="outlined" density="comfortable" hint="e.g. T1566, T1598" persistent-hint />
          <div class="text-caption text-medium-emphasis">{{ collected.length }} IoCs will be attached.</div>
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn variant="text" @click="caseDialog = false">Cancel</VBtn>
          <VBtn color="primary" :loading="savingCase" @click="createCase">Create</VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </div>
</template>

<style scoped>
.osint-kv { display: flex; justify-content: space-between; gap: 12px; padding: 4px 0; font-size: 13px; }
.osint-kv > span:first-child { color: rgba(var(--v-theme-on-surface), 0.6); flex: 0 0 auto; }
.osint-kv > span:last-child { text-align: end; min-width: 0; overflow-wrap: anywhere; }
.osint-finding { display: flex; align-items: flex-start; gap: 10px; padding: 5px 0; font-size: 14px; line-height: 1.5; }
.osint-finding .v-chip { flex: 0 0 auto; margin-block-start: 2px; min-inline-size: 62px; justify-content: center; }
.osint-headers :deep(textarea) { font-size: 12px; line-height: 1.5; white-space: pre; overflow-x: auto; }
.osint-hops :deep(td), .osint-hops :deep(th) { font-size: 12.5px; }
.osint-hops :deep(td.ce-mono) { overflow-wrap: anywhere; }
.osint-facts { margin: 0; padding-inline-start: 18px; font-size: 14px; line-height: 1.7; }
.ce-mono :deep(input), .ce-mono { font-family: 'IBM Plex Mono', ui-monospace, monospace; }
</style>
