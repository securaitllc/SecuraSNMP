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

// The lookups run in this session. A case takes them with it, so it shows each
// result as it looked here.
const lookupIds = ref<number[]>([])

const placeholder = computed(() => ({
  domain: 'masseyservices.nowsso.com',
  email: 'first.last@example.com',
  headers: 'Paste the full email headers here, starting from the first "Received:" line',
  ip: '45.133.1.77',
  phone: '+1 (407) 555-0142',
}[mode.value]))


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
  query.value = text.slice(0, PASTE_LIMIT)
  pasteNote.value = `That paste was ${(text.length / 1048576).toFixed(1)} MB, more than headers ever are. Only the first part was kept, which is where the headers are.`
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
    const res = await api<{ result: any, iocs: Ioc[], lookup_id?: number }>(`/api/osint/lookup/${kind}`, {
      method: 'POST', body: { target: query.value.trim() }, timeout: 150000,
    })
    shown.value = kind
    result.value = res.result
    if (res.lookup_id)
      lookupIds.value.push(res.lookup_id)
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
      { method: 'POST', body: { iocs: collected.value, lookup_ids: lookupIds.value } },
    )

    // Say what actually happened — "2 added, 5 already on the case" beats a bare tick.
    attachNote.value = r.duplicates
      ? `${r.added} added · ${r.duplicates} already on the case`
      : `${r.added} added`
    collected.value = []
    lookupIds.value = []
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
  caseForm.value.summary = ''

  // Start from what the lookup concluded; the analyst can still change it.
  const verdict = result.value?.risk?.verdict
  caseForm.value.severity = verdict === 'malicious' ? 'high' : (verdict === 'suspicious' ? 'medium' : 'low')
  caseDialog.value = true
}
async function createCase() {
  savingCase.value = true
  try {
    const c = await api<{ id: number }>('/api/osint/cases', {
      method: 'POST',
      body: { ...caseForm.value, iocs: collected.value, lookup_ids: lookupIds.value },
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
            @paste="onPaste"
          />
          <VAlert v-if="pasteNote" type="info" variant="tonal" density="compact" class="mt-3">{{ pasteNote }}</VAlert>
          <div class="d-flex align-center ga-3 mt-3">
            <VBtn color="primary" size="large" :loading="loading" prepend-icon="ri-search-line" @click="run">Analyze</VBtn>
            <span class="text-caption text-medium-emphasis">{{ loading ? 'Checking the domains, addresses and mail servers live. This can take up to a minute.' : 'The sender is never contacted. The origin IP and the sender\'s domain are checked live.' }}</span>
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

    <OsintResult v-if="result" :kind="shown" :result="result" />

    <!-- IoC tray -->
    <VDialog v-model="attachOpen" transition="slide-x-reverse-transition" content-class="nodus-drawer nodus-drawer--sm">
      <VCard title="Add to an existing case">
        <template #append>
          <VBtn icon="ri-close-line" variant="text" size="small" aria-label="Close" @click="attachOpen = false" />
        </template>
        <VCardText>
          <p class="text-body-2 text-medium-emphasis mb-4">
            {{ collected.length }} indicator{{ collected.length === 1 ? '' : 's' }} and {{ lookupIds.length }} lookup result{{ lookupIds.length === 1 ? '' : 's' }} will be attached.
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
        <template #append>
          <VBtn icon="ri-close-line" variant="text" size="small" aria-label="Close" @click="caseDialog = false" />
        </template>
        <VCardText class="d-flex flex-column ga-3">
          <VTextField v-model="caseForm.title" label="Title" variant="outlined" density="comfortable" hide-details />
          <VSelect v-model="caseForm.severity" :items="['low', 'medium', 'high', 'critical']" label="Severity" variant="outlined" density="comfortable" hide-details />
          <VTextarea v-model="caseForm.summary" label="Your notes (optional)" variant="outlined" density="comfortable" rows="4" auto-grow hide-details />
          <VCombobox v-model="caseForm.mitre" label="MITRE ATT&CK" multiple chips variant="outlined" density="comfortable" hint="e.g. T1566, T1598" persistent-hint />
          <div class="text-caption text-medium-emphasis">
            {{ collected.length }} IoCs and {{ lookupIds.length }} lookup result{{ lookupIds.length === 1 ? '' : 's' }} will be saved on the case.
          </div>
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
.ce-mono :deep(input), .ce-mono { font-family: 'IBM Plex Mono', ui-monospace, monospace; }
.osint-headers :deep(textarea) { font-size: 12px; line-height: 1.5; white-space: pre; overflow-x: auto; }
</style>
