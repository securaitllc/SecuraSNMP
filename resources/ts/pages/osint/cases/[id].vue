<script lang="ts" setup>
import { api } from '@/composables/useApi'
import { useSecurityReportsStore } from '@/stores/securityReports'

const route = useRoute('osint-cases-id')
const id = computed(() => route.params.id)

interface Ioc { id: number, type: string, value: string, confidence: string, source: string | null, first_seen: string | null, context?: { note?: string } | null }
interface CaseData {
  id: number
  case_number: string
  title: string
  severity: string
  status: string
  summary: string | null
  mitre: string[] | null
  owner?: { name: string } | null
  iocs: Ioc[]
  lookups: Lookup[]
  source?: string | null
  reporter?: { name: string } | null
  reported_verdict?: string | null
  mojo_ticket?: string | null
  acknowledged_at?: string | null
  created_at?: string
}
interface Lookup { id: number, kind: string, target: string, verdict: string | null, summary: string | null, result: any, created_at: string, actor?: { name: string } | null }

const kindLabel: Record<string, string> = { domain: 'Domain', email: 'Email', headers: 'Email headers', ip: 'IP', phone: 'Phone' }
const verdictColor: Record<string, string> = { malicious: 'error', suspicious: 'warning', clean: 'success' }

// Which lookup panels are open. The newest opens by itself.
const openLookups = ref<number[]>([])
let openedOnce = false

const c = ref<CaseData | null>(null)
const loading = ref(true)
async function load() {
  loading.value = true
  try {
    c.value = await api<CaseData>(`/api/osint/cases/${id.value}`)
    if (!openedOnce && c.value.lookups?.length) {
      openLookups.value = [c.value.lookups[0].id]
      openedOnce = true
    }
  }
  finally { loading.value = false }
}
onMounted(load)

const sevColor: Record<string, string> = { low: 'info', medium: 'secondary', high: 'warning', critical: 'error' }
const iocColor: Record<string, string> = { domain: 'error', host: 'error', ip: 'warning', phone: 'error', asn: 'warning', cert: 'info', url: 'error' }

// Findings: the written explanation of the case, editable by the analyst.
const editingSummary = ref(false)
const summaryDraft = ref('')
const savingSummary = ref(false)
function editSummary() {
  summaryDraft.value = c.value?.summary ?? ''
  editingSummary.value = true
}
async function saveSummary() {
  savingSummary.value = true
  try {
    await api(`/api/osint/cases/${id.value}/status`, { method: 'POST', body: { status: c.value!.status, summary: summaryDraft.value } })
    editingSummary.value = false
    await load()
  }
  finally { savingSummary.value = false }
}

// A Help Desk report keeps alerting security until someone acknowledges it.
// The Mojo ticket the report came in on; security can add or correct it.
const mojoEditing = ref(false)
const mojoDraft = ref('')
const mojoError = ref('')
async function saveMojo() {
  mojoError.value = ''
  try {
    await api(`/api/osint/cases/${id.value}/status`, { method: 'POST', body: { status: c.value!.status, mojo_ticket: mojoDraft.value } })
    mojoEditing.value = false
    await load()
  }
  catch (e: any) { mojoError.value = e?.data?.errors?.mojo_ticket?.[0] ?? 'Could not save the ticket number.' }
}

const acking = ref(false)
async function acknowledge() {
  acking.value = true
  try {
    await api(`/api/osint/cases/${id.value}/acknowledge`, { method: 'POST' })
    await load()
    useSecurityReportsStore().refresh()
  }
  finally { acking.value = false }
}

async function setStatus(status: string) {
  c.value = await api<CaseData>(`/api/osint/cases/${id.value}/status`, { method: 'POST', body: { status } })
  await load()
  useSecurityReportsStore().refresh()
}

// ---- run a lookup without leaving the case ----------------------------------
// The investigation continues inside the case rather than back in the workspace,
// so what a pivot turns up lands on the case being worked instead of starting a
// new one.
type Mode = 'domain' | 'email' | 'headers' | 'ip' | 'phone'
const lookupModes = [
  { value: 'domain', title: 'Domain' },
  { value: 'email', title: 'Email' },
  { value: 'headers', title: 'Email headers' },
  { value: 'ip', title: 'IP' },
  { value: 'phone', title: 'Phone' },
]
const lookupOpen = ref(false)
const lookupMode = ref<Mode>('domain')
const lookupQuery = ref('')
const lookupBusy = ref(false)
const lookupError = ref('')
const lookupFound = ref<{ type: string, value: string, confidence?: string, source?: string, note?: string }[]>([])
const lookupFinding = ref('')
const lookupId = ref<number | null>(null)
const lookupNote = ref('')

const lookupPlaceholder = computed(() => ({
  domain: 'masseyservices.nowsso.com',
  email: 'first.last@example.com',
  headers: 'Paste the full email headers here',
  ip: '45.133.1.77',
  phone: '+1 (407) 555-0142',
}[lookupMode.value]))

/** Which of the results are already on this case — shown, not silently dropped. */
const alreadyOnCase = computed(() => {
  const have = new Set((c.value?.iocs ?? []).map(i => `${i.type}|${i.value}`))

  return lookupFound.value.filter(i => have.has(`${i.type}|${i.value}`)).length
})

async function runLookup() {
  if (!lookupQuery.value.trim())
    return
  lookupBusy.value = true
  lookupError.value = ''
  lookupNote.value = ''
  lookupFound.value = []
  lookupFinding.value = ''
  try {
    const res = await api<{ iocs: typeof lookupFound.value, explanation?: string, lookup_id?: number }>(`/api/osint/lookup/${lookupMode.value}`, {
      method: 'POST', body: { target: lookupQuery.value.trim() },
    })

    lookupFound.value = res.iocs ?? []
    lookupFinding.value = res.explanation ?? ''
    lookupId.value = res.lookup_id ?? null
    if (!lookupFound.value.length)
      lookupNote.value = 'Nothing new turned up for that target.'
  }
  catch (e: any) { lookupError.value = e?.data?.message ?? 'Lookup failed.' }
  finally { lookupBusy.value = false }
}

// ---- look up everything already on the case ----------------------------------
// A case made before results were saved, or one with indicators typed by hand, has
// nothing under Findings. This runs a lookup for each indicator that can be looked
// up and files the results, so the case is complete without retyping anything.
const refreshing = ref(false)
const refreshNote = ref('')
const REFRESH_LIMIT = 15

// The full investigation from a case: every address, domain and IP the email's
// headers named, not only the few the Help Desk check turned into indicators. The
// header check runs a quick, passive pass; this runs the complete console lookup on
// each one (subdomains, certificate history, reputation, hosting).
const refreshTargets = computed(() => {
  const out: { kind: string, target: string, why: string }[] = []
  const seen = new Set<string>()
  const add = (kind: string, target: string | null | undefined, why: string) => {
    const t = (target ?? '').trim().toLowerCase()
    if (!t || seen.has(`${kind}|${t}`))
      return
    seen.add(`${kind}|${t}`)
    out.push({ kind, target: t, why })
  }

  // The newest header check on the case is the source of truth for what the email named.
  const h = (c.value?.lookups ?? []).find(l => l.kind === 'headers' && l.result)?.result
  const emailDomains = new Set<string>()
  if (h) {
    const from = h.summary?.from?.address
    if (from) {
      add('email', from, 'sender')
      emailDomains.add(from.split('@')[1])
    }
    const reply = h.summary?.reply_to?.address
    if (reply && reply !== from) {
      add('email', reply, 'replies go to')
      emailDomains.add(reply.split('@')[1])
    }
    for (const d of h.related_domains ?? []) {
      if (!emailDomains.has(d.domain))
        add('domain', d.domain, (d.role ?? 'domain').toLowerCase())
    }
    add('ip', h.origin?.ip, 'sent from')
    for (const p of h.path_ips ?? [])
      add('ip', p.ip, `hop ${p.hop}`)
  }

  // Anything else already on the case.
  for (const i of c.value?.iocs ?? []) {
    if (i.type === 'email')
      add('email', i.value, 'indicator')
    else if ((i.type === 'domain' || i.type === 'host') && ![...emailDomains].some(d => i.value === d || i.value.endsWith(`.${d}`)))
      add('domain', i.value, 'indicator')
    else if (i.type === 'ip')
      add('ip', i.value, 'indicator')
    else if (i.type === 'phone')
      add('phone', i.value, 'indicator')
  }

  return out.slice(0, REFRESH_LIMIT)
})

async function refreshFindings() {
  refreshing.value = true
  refreshNote.value = ''
  const ids: number[] = []
  const found: any[] = []
  let failed = 0
  try {
    const targets = refreshTargets.value
    for (const [n, t] of targets.entries()) {
      refreshNote.value = `Investigating ${n + 1} of ${targets.length}: ${t.target} (${t.why})`
      try {
        const res = await api<{ iocs: any[], lookup_id?: number }>(`/api/osint/lookup/${t.kind}`, { method: 'POST', body: { target: t.target } })
        if (res.lookup_id)
          ids.push(res.lookup_id)
        found.push(...(res.iocs ?? []))
      }
      catch { failed++ }
    }
    if (found.length)
      await api(`/api/osint/cases/${id.value}/iocs`, { method: 'POST', body: { iocs: found.slice(0, 500), lookup_ids: ids } })
    refreshNote.value = `Full investigation done: ${ids.length} result${ids.length === 1 ? '' : 's'} saved to this case${failed ? ` · ${failed} could not be checked` : ''}`
    await load()
    if (ids.length)
      openLookups.value = [ids[ids.length - 1]]
  }
  finally { refreshing.value = false }
}

async function attachFound() {
  lookupBusy.value = true
  try {
    const r = await api<{ added: number, duplicates: number }>(`/api/osint/cases/${id.value}/iocs`, {
      method: 'POST', body: { iocs: lookupFound.value, lookup_ids: lookupId.value ? [lookupId.value] : [] },
    })

    lookupNote.value = r.duplicates
      ? `${r.added} added · ${r.duplicates} already on the case`
      : `${r.added} added`
    const added = lookupId.value
    lookupFound.value = []
    lookupFinding.value = ''
    lookupId.value = null
    lookupQuery.value = ''
    lookupOpen.value = false
    await load()
    if (added)
      openLookups.value = [added]
  }
  finally { lookupBusy.value = false }
}

// Add IoC
const addOpen = ref(false)
const newIoc = ref({ type: 'domain', value: '', confidence: 'medium' })
async function addIoc() {
  await api(`/api/osint/cases/${id.value}/iocs`, { method: 'POST', body: newIoc.value })
  addOpen.value = false
  newIoc.value = { type: 'domain', value: '', confidence: 'medium' }
  await load()
}

function exportUrl(format: string) {
  return `/api/osint/cases/${id.value}/export${format === 'stix' ? '?format=stix' : ''}`
}
</script>

<template>
  <div v-if="c">
    <div class="d-flex align-center flex-wrap ga-2 mb-1">
      <VBtn icon="ri-arrow-left-line" variant="text" size="small" :to="{ name: 'osint-cases' }" />
      <span class="ce-mono text-medium-emphasis">{{ c.case_number }}</span>
      <VChip size="small" :color="sevColor[c.severity]" variant="tonal">{{ c.severity }}</VChip>
      <VChip size="small" variant="tonal">{{ c.status }}</VChip>
      <VSpacer />
      <VBtn variant="tonal" size="small" :href="exportUrl('csv')" target="_blank" prepend-icon="ri-file-download-line">CSV</VBtn>
      <VBtn variant="tonal" size="small" :href="exportUrl('stix')" target="_blank" prepend-icon="ri-code-box-line">STIX</VBtn>
    </div>
    <h4 class="text-h4 mb-1">{{ c.title }}</h4>
    <div class="d-flex flex-wrap ga-1 mb-2">
      <VChip v-for="m in (c.mitre ?? [])" :key="m" size="x-small" variant="tonal">MITRE {{ m }}</VChip>
      <span class="text-caption text-medium-emphasis">Owner: {{ c.owner?.name ?? '—' }}</span>
    </div>
    <div class="d-flex align-center flex-wrap ga-2 mb-4">
      <span class="text-body-2">Mojo ticket</span>
      <template v-if="!mojoEditing">
        <b v-if="c.mojo_ticket" class="ce-mono">{{ c.mojo_ticket }}</b>
        <span v-else class="text-medium-emphasis">not given</span>
        <VBtn size="x-small" variant="text" @click="mojoDraft = c.mojo_ticket ?? ''; mojoError = ''; mojoEditing = true">{{ c.mojo_ticket ? 'Change' : 'Add' }}</VBtn>
      </template>
      <template v-else>
        <VTextField v-model="mojoDraft" placeholder="1234567" density="compact" variant="outlined" hide-details style="max-inline-size: 180px" class="ce-mono" @keyup.enter="saveMojo" />
        <VBtn size="small" color="primary" @click="saveMojo">Save</VBtn>
        <VBtn size="small" variant="text" @click="mojoEditing = false">Cancel</VBtn>
        <span v-if="mojoError" class="text-caption text-error">{{ mojoError }}</span>
      </template>
    </div>

    <div v-if="c.source === 'email_check'" class="reported mb-4" :class="{ 'reported--open': !c.acknowledged_at }">
      <div>
        <div class="reported__word">{{ c.acknowledged_at ? 'Help Desk report' : 'Help Desk report — not acknowledged' }}</div>
        <div class="text-body-2">
          Sent to security by <b>{{ c.reporter?.name ?? 'unknown' }}</b> through the email check
          <span v-if="c.created_at"> on {{ c.created_at.slice(0, 16).replace('T', ' ') }} UTC</span>.
          <span v-if="c.acknowledged_at"> Acknowledged {{ c.acknowledged_at.slice(0, 16).replace('T', ' ') }} UTC.</span>
          <span v-else> It keeps showing in the reports badge, the dashboard and the browser tab until acknowledged.</span>
        </div>
      </div>
      <VBtn v-if="!c.acknowledged_at" color="primary" :loading="acking" @click="acknowledge">Acknowledge</VBtn>
    </div>

    <div class="d-flex align-center flex-wrap ga-2 mb-4">
      <span class="text-caption text-uppercase text-medium-emphasis me-1">Status</span>
      <VSelect
        :model-value="c.status" :items="['open', 'investigating', 'contained', 'closed']"
        variant="outlined" density="compact" hide-details style="max-inline-size: 180px"
        @update:model-value="setStatus"
      />
      <VSpacer />
      <span v-if="refreshNote" class="text-caption text-medium-emphasis">{{ refreshNote }}</span>
      <VBtn
        v-if="refreshTargets.length" variant="tonal" prepend-icon="ri-refresh-line"
        :title="refreshTargets.map(t => `${t.kind}: ${t.target} (${t.why})`).join('\n')"
        :loading="refreshing" @click="refreshFindings"
      >
        Run full investigation ({{ refreshTargets.length }})
      </VBtn>
      <VBtn variant="tonal" prepend-icon="ri-search-line" @click="lookupOpen = true">Run lookup</VBtn>
    </div>

    <div class="d-flex align-center mb-2">
      <span class="text-body-1 font-weight-medium">Findings · {{ c.lookups?.length ?? 0 }} lookup{{ c.lookups?.length === 1 ? '' : 's' }}</span>
    </div>
    <VCard v-if="!c.lookups?.length" class="mb-4">
      <VCardText class="text-body-2 text-medium-emphasis">
        No lookup results are saved on this case yet. "Run full investigation" runs the complete lookup on every address, domain and IP the email named and saves the results here. "Run lookup" adds a single one.
      </VCardText>
    </VCard>
    <VExpansionPanels v-else v-model="openLookups" multiple class="mb-4 case-lookups">
      <VExpansionPanel v-for="l in c.lookups" :key="l.id" :value="l.id">
        <VExpansionPanelTitle>
          <div class="d-flex align-center flex-wrap ga-2">
            <VChip size="x-small" variant="tonal" color="secondary">{{ kindLabel[l.kind] ?? l.kind }}</VChip>
            <span class="ce-mono">{{ l.target }}</span>
            <VChip v-if="l.verdict" size="x-small" variant="tonal" class="text-capitalize" :color="verdictColor[l.verdict] ?? 'secondary'">{{ l.verdict }}</VChip>
            <span class="text-caption text-medium-emphasis">{{ l.created_at.slice(0, 16).replace('T', ' ') }} UTC · {{ l.actor?.name ?? 'unknown' }}</span>
          </div>
        </VExpansionPanelTitle>
        <VExpansionPanelText>
          <OsintResult v-if="l.result" :kind="l.kind" :result="l.result" />
          <div v-else class="text-caption text-medium-emphasis">{{ l.summary ?? 'No detail was stored for this lookup.' }}</div>
        </VExpansionPanelText>
      </VExpansionPanel>
    </VExpansionPanels>

    <VCard class="mb-4">
      <VCardItem>
        <VCardTitle class="text-body-1 d-flex align-center">
          Analyst notes
          <VSpacer />
          <VBtn v-if="!editingSummary" size="small" variant="tonal" prepend-icon="ri-edit-line" @click="editSummary">Edit</VBtn>
        </VCardTitle>
      </VCardItem>
      <VCardText>
        <template v-if="editingSummary">
          <VTextarea v-model="summaryDraft" variant="outlined" rows="6" auto-grow hide-details />
          <div class="d-flex justify-end ga-2 mt-3">
            <VBtn variant="tonal" @click="editingSummary = false">Cancel</VBtn>
            <VBtn color="primary" :loading="savingSummary" @click="saveSummary">Save</VBtn>
          </div>
        </template>
        <div v-else-if="c.summary" class="case-findings">{{ c.summary }}</div>
        <div v-else class="text-caption text-medium-emphasis">No notes yet.</div>
      </VCardText>
    </VCard>

    <VCard>
      <VCardItem>
        <VCardTitle class="text-body-1 d-flex align-center">
          Indicators of Compromise · {{ c.iocs.length }}
          <VSpacer />
          <VBtn size="small" variant="tonal" prepend-icon="ri-add-line" @click="addOpen = true">Add IoC</VBtn>
        </VCardTitle>
      </VCardItem>
      <VTable class="nx-rows">
        <thead><tr><th>Type</th><th>Value</th><th>Why it is here</th><th>Confidence</th><th>Source</th></tr></thead>
        <tbody>
          <tr v-for="i in c.iocs" :key="i.id">
            <td><VChip size="x-small" :color="iocColor[i.type] ?? 'secondary'" variant="tonal">{{ i.type }}</VChip></td>
            <td class="ce-mono">{{ i.value }}</td>
            <td class="case-why">{{ i.context?.note ?? '—' }}</td>
            <td>{{ i.confidence }}</td>
            <td class="text-medium-emphasis">{{ i.source ?? '—' }}</td>
          </tr>
          <tr v-if="!c.iocs.length"><td colspan="5" class="text-center text-medium-emphasis py-4">No IoCs.</td></tr>
        </tbody>
      </VTable>
    </VCard>

    <VDialog v-model="lookupOpen" transition="slide-x-reverse-transition" content-class="nodus-drawer">
      <VCard title="Run a lookup on this case">
        <template #append>
          <VBtn icon="ri-close-line" variant="text" size="small" aria-label="Close" @click="lookupOpen = false" />
        </template>
        <VCardText>
          <p class="text-body-2 text-medium-emphasis mb-4">
            Anything found is attached to <b>{{ c?.case_number }}</b>. Indicators already on
            the case are skipped rather than duplicated.
          </p>
          <div class="d-flex ga-2 mb-3">
            <VSelect
              v-model="lookupMode" :items="lookupModes"
              variant="outlined" density="compact" hide-details style="max-inline-size: 170px"
            />
            <VTextField
              v-if="lookupMode !== 'headers'"
              v-model="lookupQuery" :placeholder="lookupPlaceholder" variant="outlined"
              density="compact" hide-details class="ce-mono" @keyup.enter="runLookup"
            />
            <VSpacer v-else />
            <VBtn color="primary" :loading="lookupBusy" @click="runLookup">Search</VBtn>
          </div>
          <VTextarea
            v-if="lookupMode === 'headers'"
            v-model="lookupQuery" :placeholder="lookupPlaceholder" variant="outlined"
            rows="7" hide-details class="ce-mono case-headers mb-3"
          />

          <VAlert v-if="lookupError" type="error" variant="tonal" density="compact" class="mb-3">
            {{ lookupError }}
          </VAlert>
          <VAlert v-else-if="lookupNote" type="info" variant="tonal" density="compact" class="mb-3">
            {{ lookupNote }}
          </VAlert>

          <div v-if="lookupFound.length">
            <div class="text-caption text-medium-emphasis mb-2">
              {{ lookupFound.length }} found<span v-if="alreadyOnCase"> · {{ alreadyOnCase }} already on this case</span>
            </div>
            <div class="d-flex flex-wrap ga-2">
              <VChip v-for="i in lookupFound" :key="i.type + i.value" size="small" class="ce-mono">
                {{ i.type }}: {{ i.value }}
              </VChip>
            </div>
            <div v-if="lookupFinding" class="case-findings mt-3">{{ lookupFinding }}</div>
          </div>
        </VCardText>
        <VCardActions class="justify-end pa-4 pt-0">
          <VBtn variant="tonal" @click="lookupOpen = false">Close</VBtn>
          <VBtn color="primary" :disabled="!lookupFound.length" :loading="lookupBusy" @click="attachFound">
            Attach {{ lookupFound.length || '' }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <VDialog v-model="addOpen" transition="slide-x-reverse-transition" content-class="nodus-drawer nodus-drawer--sm">
      <VCard title="Add IoC">
        <template #append>
          <VBtn icon="ri-close-line" variant="text" size="small" aria-label="Close" @click="addOpen = false" />
        </template>
        <VCardText class="d-flex flex-column ga-3">
          <VSelect v-model="newIoc.type" :items="['domain', 'host', 'ip', 'url', 'email', 'phone', 'asn', 'cert', 'hash']" label="Type" variant="outlined" density="comfortable" hide-details />
          <VTextField v-model="newIoc.value" label="Value" variant="outlined" density="comfortable" hide-details class="ce-mono" />
          <VSelect v-model="newIoc.confidence" :items="['low', 'medium', 'high']" label="Confidence" variant="outlined" density="comfortable" hide-details />
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn variant="text" @click="addOpen = false">Cancel</VBtn>
          <VBtn color="primary" :disabled="!newIoc.value" @click="addIoc">Add</VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </div>
  <VProgressLinear v-else-if="loading" indeterminate color="primary" />
</template>

<style scoped>
.ce-mono { font-family: 'IBM Plex Mono', ui-monospace, monospace; }
.reported { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px; padding: 14px 18px; border: 1px solid rgba(var(--v-theme-on-surface), 0.15); border-inline-start: 6px solid rgba(var(--v-theme-on-surface), 0.35); }
.reported--open { border-color: rgba(var(--v-theme-warning), 0.5); border-inline-start-color: rgb(var(--v-theme-warning)); background: rgba(var(--v-theme-warning), 0.08); }
.reported__word { font-weight: 700; letter-spacing: 0.04em; text-transform: uppercase; font-size: 13px; margin-block-end: 2px; }
.reported--open .reported__word { color: rgb(var(--v-theme-warning)); }
.case-findings { white-space: pre-wrap; font-size: 14px; line-height: 1.6; overflow-wrap: anywhere; }
.case-why { font-size: 13px; line-height: 1.45; min-inline-size: 220px; padding-block: 8px !important; white-space: normal; }
.case-lookups :deep(.v-expansion-panel-text__wrapper) { padding: 16px; }
.case-headers :deep(textarea) { font-size: 12px; line-height: 1.5; white-space: pre; overflow-x: auto; }
</style>
