<script setup lang="ts">
import { api } from '@/composables/useApi'
import { useAuthStore } from '@/stores/auth'
import { formatDateTime } from '@/utils/datetime'

definePage({ meta: { layout: 'default' } })

type Status = 'unauthorized' | 'new' | 'unreviewed' | 'private' | 'guest' | 'known'

interface Row {
  mac: string
  ip: string | null
  site_id: number
  site_name: string | null
  vlan: string
  vendor: string | null
  device_id: number
  device_name: string | null
  interface_name: string | null
  attachment: 'wired' | 'shared' | 'crowded' | 'unconfirmed'
  private_address: boolean
  status: Status
  label: string | null
  note: string | null
  first_seen_at: string
  last_seen_at: string
  probe: { ip: string, alive: boolean, rtt_ms: number | null, hostname: string | null, open_ports: number[], guess: string | null, probed_at: string } | null
}
interface SiteCount extends Record<Status, number> {
  site_id: number
  name: string | null
  site_number: string | null
  baselined_at: string | null
}
interface Survey {
  totals: Record<Status, number>
  sites: SiteCount[]
  sites_baselined: number
  capped: boolean
  probing: { probe: boolean, sweep: boolean, last_sweep: { ranges: number, addresses: number, answered: number, at: string } | null }
  data: Row[]
}

const auth = useAuthStore()
const notify = useNotify()

const survey = ref<Survey | null>(null)
const loading = ref(false)
const siteId = ref<number>(0)

// 'open' is everything that needs a person: unauthorized, new and unreviewed.
const show = ref<'open' | Status>('open')
const selected = ref<string[]>([])

async function load() {
  loading.value = true
  try {
    const params = new URLSearchParams({ show: show.value })
    if (siteId.value)
      params.set('site_id', String(siteId.value))
    survey.value = await api<Survey>(`/api/endpoint-watch?${params}`)
    selected.value = []
  }
  finally { loading.value = false }
}
watch([siteId, show], load)
onMounted(load)

const totals = computed(() => survey.value?.totals ?? { unauthorized: 0, new: 0, unreviewed: 0, private: 0, guest: 0, known: 0 })
const rows = computed(() => survey.value?.data ?? [])
const seenAnything = computed(() => Object.values(totals.value).some(n => n > 0))

// The site list comes from the survey itself, so it only offers sites whose switches
// actually report endpoints. It is loaded once, before a site filter narrows it.
const siteOptions = ref<{ title: string, value: number }[]>([{ title: 'All sites', value: 0 }])
watch(survey, s => {
  if (s && !siteId.value) {
    siteOptions.value = [{ title: 'All sites', value: 0 }, ...s.sites
      .map(x => ({ title: x.name ?? `Site ${x.site_id}`, value: x.site_id }))
      .sort((a, b) => a.title.localeCompare(b.title))]
  }
})

const site = computed(() => siteId.value ? survey.value?.sites.find(s => s.site_id === siteId.value) ?? null : null)

const tiles: { key: Status, title: string, hint: string, tone: string }[] = [
  { key: 'unauthorized', title: 'Unauthorized', hint: 'marked as not allowed', tone: 'error' },
  { key: 'new', title: 'New', hint: 'arrived after the baseline', tone: 'warning' },
  { key: 'unreviewed', title: 'Unreviewed', hint: 'site has no baseline yet', tone: 'info' },
  { key: 'known', title: 'Known', hint: 'accepted as ours', tone: 'success' },
  { key: 'private', title: 'Private address', hint: 'randomised, cannot be recognised', tone: 'secondary' },
  { key: 'guest', title: 'Guest network', hint: 'not judged', tone: 'secondary' },
]

const statusLabel: Record<Status, string> = {
  unauthorized: 'Unauthorized', new: 'New', unreviewed: 'Unreviewed', known: 'Known', private: 'Private address', guest: 'Guest',
}
const statusTone: Record<Status, string> = {
  unauthorized: 'error', new: 'warning', unreviewed: 'info', known: 'success', private: 'secondary', guest: 'secondary',
}

const attachmentLabel: Record<Row['attachment'], string> = {
  wired: 'plugged in here',
  shared: 'behind an accepted access point or switch',
  unconfirmed: 'behind an access point nobody has accepted yet',
  crowded: 'crowded port, possible hub',
}

const headers = [
  { title: 'Endpoint', key: 'mac', nowrap: true },
  { title: 'Vendor', key: 'vendor' },
  { title: 'Site', key: 'site_name' },
  { title: 'Switch · port', key: 'device_name' },
  { title: 'VLAN', key: 'vlan' },
  { title: 'Status', key: 'status', nowrap: true },
  { title: 'First seen', key: 'first_seen_at', nowrap: true },
  { title: '', key: 'actions', sortable: false, nowrap: true },
]

// Baselining accepts only the addresses on this list: they are sent with the request and
// the server accepts nothing else. So it is offered only while the list shows them all.
// Made-up addresses are never accepted in bulk. Accepting later arrivals on a baselined
// site is a separate, explicit act.
const reviewable = computed(() => show.value === 'open' && !survey.value?.capped)
function listed(status: Status) {
  return rows.value.filter(r => r.status === status && !r.private_address).map(r => r.mac)
}
async function baseline(acceptNew = false) {
  if (!site.value || !survey.value)
    return
  const macs = listed(acceptNew ? 'new' : 'unreviewed')
  const n = macs.length
  const question = acceptNew
    ? `Accept ${n} new endpoint${n === 1 ? '' : 's'} at ${site.value.name}? They will count as known at this site. Mark any that do not belong as unauthorized first.`
    : `Baseline ${site.value.name}? The ${n} unreviewed endpoint${n === 1 ? '' : 's'} listed now will count as known at this site, and anything that arrives later will be flagged as new. Endpoints marked unauthorized stay unauthorized.`
  if (!await confirmAction(question, acceptNew ? 'Accept' : 'Baseline'))
    return
  const res = await api<{ accepted: number }>('/api/endpoint-watch/baseline', {
    method: 'POST',
    body: { site_id: siteId.value, macs, accept_new: acceptNew },
  })
  notify.success(`${res.accepted} endpoint${res.accepted === 1 ? '' : 's'} accepted as known`)
  await load()
}

// Probing sends packets onto the site's LAN, so it is asked for and confirmed.
async function probeSite() {
  if (!site.value)
    return
  if (!await confirmAction(`Probe the unknown devices at ${site.value.name}? Nodus will ping each open endpoint that has an address, look up its name, and try 7 common ports on it (up to 100 endpoints). Results show here in a few minutes.`, 'Probe'))
    return
  await api('/api/endpoint-watch/probe', { method: 'POST', body: { site_id: siteId.value } })
  notify.success('Probe queued. Reload in a few minutes to see what answered.')
}

function probeLine(p: NonNullable<Row['probe']>) {
  if (!p.alive && !p.open_ports.length)
    return 'Probed: no answer'
  const parts = [p.guess ?? (p.alive ? 'answers ping' : 'no ping answer')]
  if (p.open_ports.length)
    parts.push(`ports ${p.open_ports.join(', ')}`)
  return `Probed: ${parts.join(' · ')}`
}

// Judging one endpoint or the ticked ones.
const judge = ref<{ open: boolean, macs: string[], verdict: 'known' | 'unauthorized', label: string, note: string, saving: boolean }>(
  { open: false, macs: [], verdict: 'known', label: '', note: '', saving: false },
)
const verdictOptions = [
  { title: 'Known — this is ours', value: 'known' },
  { title: 'Unauthorized — not allowed on the network', value: 'unauthorized' },
]
function openJudge(macs: string[], verdict: 'known' | 'unauthorized', row?: Row) {
  judge.value = { open: true, macs, verdict, label: row?.label ?? '', note: row?.note ?? '', saving: false }
}
async function saveJudge() {
  judge.value.saving = true
  try {
    await api('/api/endpoint-watch/verdict', {
      method: 'POST',
      body: { macs: judge.value.macs, verdict: judge.value.verdict, label: judge.value.label || null, note: judge.value.note || null },
    })
    notify.success(`${judge.value.macs.length} endpoint${judge.value.macs.length === 1 ? '' : 's'} marked ${judge.value.verdict}`)
    judge.value.open = false
    await load()
  }
  finally { judge.value.saving = false }
}
async function clearVerdict(row: Row) {
  if (!await confirmAction(`Clear the verdict on ${row.mac}? It goes back to being judged like any other endpoint.`, 'Clear'))
    return
  await api('/api/endpoint-watch/verdict', { method: 'POST', body: { macs: [row.mac], verdict: 'clear' } })
  await load()
}
</script>

<template>
  <div>
    <div class="page-head">
      <div>
        <h4 class="text-h4 mb-1">Unknown Devices</h4>
        <p class="text-body-2 text-medium-emphasis mb-0">
          Endpoints the switches see that nobody has said are ours. Baseline a site once, then judge what arrives.
        </p>
      </div>
      <VAutocomplete
        v-model="siteId"
        :items="siteOptions"
        prepend-inner-icon="ri-map-pin-line"
        density="comfortable"
        hide-details
        auto-select-first
        class="ew-site"
      />
    </div>

    <div class="nx-tiles">
      <button
        v-for="t in tiles"
        :key="t.key"
        type="button"
        class="nx-tile"
        :class="[`nx-tile--${t.tone}`, { 'is-on': show === t.key, 'is-zero': !totals[t.key] }]"
        @click="show = show === t.key ? 'open' : t.key"
      >
        <span><i />{{ t.title }}</span>
        <b>{{ totals[t.key] }}</b>
        <small>{{ t.hint }}</small>
      </button>
    </div>

    <VAlert v-if="survey && !seenAnything" type="info" variant="tonal" class="mb-4">
      No switch has reported an endpoint in the last 7 days{{ site ? ' at this site' : '' }}, so there is nothing to judge. This is not the same as a clean network.
    </VAlert>

    <VAlert v-else-if="site && !site.baselined_at" type="warning" variant="tonal" class="mb-4">
      <div class="d-flex align-center flex-wrap ga-3">
        <span>
          <b>{{ site.name }}</b> has no baseline, so nothing here can be called new yet.
          Look through the {{ site.unreviewed }} unreviewed endpoint{{ site.unreviewed === 1 ? '' : 's' }}, mark any that do not belong, then baseline the site.
          Made-up (private) addresses are never accepted in bulk; once the access points are known, the phones behind them drop out of this list.
        </span>
        <VSpacer />
        <VBtn v-if="auth.isAdmin && reviewable" color="primary" prepend-icon="ri-shield-check-line" @click="baseline()">
          Baseline this site
        </VBtn>
      </div>
    </VAlert>

    <VAlert v-else-if="site?.baselined_at" type="success" variant="tonal" class="mb-4">
      <div class="d-flex align-center flex-wrap ga-3">
        <span>Baselined {{ formatDateTime(site.baselined_at) }}. Endpoints that arrive after that show as new.</span>
        <VSpacer />
        <VBtn v-if="auth.isAdmin && reviewable && listed('new').length" variant="text" @click="baseline(true)">
          Accept the {{ listed('new').length }} new
        </VBtn>
      </div>
    </VAlert>

    <VAlert v-else-if="survey" type="info" variant="tonal" class="mb-4">
      {{ survey.sites_baselined }} of {{ survey.sites.length }} sites are baselined. Pick a site to baseline it.
    </VAlert>

    <VCard>
      <VCardText v-if="selected.length && auth.isAdmin" class="d-flex align-center ga-3">
        <span class="text-body-2">{{ selected.length }} selected</span>
        <VBtn size="small" variant="tonal" color="success" @click="openJudge(selected, 'known')">
          Mark known
        </VBtn>
        <VBtn size="small" variant="tonal" color="error" @click="openJudge(selected, 'unauthorized')">
          Mark unauthorized
        </VBtn>
      </VCardText>

      <VDataTable
        v-model="selected"
        class="nx-rows"
        :headers="headers"
        :items="rows"
        :loading="loading"
        item-value="mac"
        :show-select="auth.isAdmin"
        density="compact"
        :items-per-page="25"
      >
        <template #item.mac="{ item }">
          <div class="mono">
            <CopyBtn :text="item.mac" />
          </div>
          <div class="text-caption text-medium-emphasis mono">
            {{ item.ip ?? 'no address seen' }}
          </div>
          <div v-if="item.probe?.hostname" class="text-caption text-medium-emphasis">
            {{ item.probe.hostname }}
          </div>
        </template>
        <template #item.vendor="{ item }">
          <div>{{ item.vendor ?? (item.private_address ? 'Private address' : 'Unknown maker') }}</div>
          <div v-if="item.label" class="text-caption text-medium-emphasis">
            {{ item.label }}
          </div>
          <div v-if="item.probe" class="text-caption text-medium-emphasis" :title="`Probed ${formatDateTime(item.probe.probed_at)}`">
            {{ probeLine(item.probe) }}
          </div>
        </template>
        <template #item.site_name="{ item }">
          {{ item.site_name ?? '—' }}
        </template>
        <template #item.device_name="{ item }">
          <RouterLink :to="`/devices/${item.device_id}`">
            {{ item.device_name ?? '—' }}
          </RouterLink>
          <div class="text-caption text-medium-emphasis">
            {{ item.interface_name ?? 'port not known' }} · {{ attachmentLabel[item.attachment] }}
          </div>
        </template>
        <template #item.vlan="{ item }">
          {{ item.vlan || '—' }}
        </template>
        <template #item.status="{ item }">
          <span class="nx-pill" :class="`nx-pill--${statusTone[item.status]}`" :title="item.note ?? undefined">{{ statusLabel[item.status] }}</span>
        </template>
        <template #item.first_seen_at="{ item }">
          {{ formatDateTime(item.first_seen_at) }}
        </template>
        <template #item.actions="{ item }">
          <template v-if="auth.isAdmin">
            <VBtn v-if="item.status !== 'known'" size="small" variant="text" color="success" @click="openJudge([item.mac], 'known', item)">
              Known
            </VBtn>
            <VBtn v-if="item.status !== 'unauthorized'" size="small" variant="text" color="error" @click="openJudge([item.mac], 'unauthorized', item)">
              Unauthorized
            </VBtn>
            <VBtn v-if="item.status === 'known' || item.status === 'unauthorized'" size="small" variant="text" @click="clearVerdict(item)">
              Clear
            </VBtn>
          </template>
        </template>
        <template #no-data>
          <div class="pa-6 text-medium-emphasis">
            {{ show === 'open' ? 'Nothing needs a decision in this view.' : 'No endpoints with this status.' }}
          </div>
        </template>
      </VDataTable>
      <div v-if="survey" class="px-4 py-2 text-caption text-medium-emphasis d-flex align-center flex-wrap ga-3">
        <span>
          Automatic probing is {{ survey.probing.probe ? 'on: unjudged endpoints are probed once a day' : 'off: Nodus only reads what the switches report' }}.
          <template v-if="survey.probing.sweep && survey.probing.last_sweep">
            Last sweep {{ formatDateTime(survey.probing.last_sweep.at) }}: {{ survey.probing.last_sweep.answered }} of {{ survey.probing.last_sweep.addresses }} addresses answered.
          </template>
          <template v-else-if="survey.probing.sweep">
            Range sweep is on; none has finished yet.
          </template>
        </span>
        <VSpacer />
        <VBtn v-if="auth.isAdmin && site" size="small" variant="tonal" prepend-icon="ri-radar-line" @click="probeSite">
          Probe this site now
        </VBtn>
      </div>
      <div v-if="survey?.capped" class="px-4 py-2 text-caption text-medium-emphasis">
        Showing the first 1000. Pick a site to see the rest.
      </div>
    </VCard>

    <VDialog v-model="judge.open" transition="slide-x-reverse-transition" content-class="nodus-drawer nodus-drawer--sm">
      <VCard :title="judge.macs.length === 1 ? judge.macs[0] : `${judge.macs.length} endpoints`">
        <template #append>
          <VBtn icon="ri-close-line" variant="text" size="small" aria-label="Close" @click="judge.open = false" />
        </template>
        <VCardText>
          <VSelect v-model="judge.verdict" :items="verdictOptions" label="Verdict" class="mb-4" />
          <VTextField v-model="judge.label" label="What it is (optional)" placeholder="Front desk printer" class="mb-4" />
          <VTextarea v-model="judge.note" label="Note (optional)" rows="3" />
          <div class="nx-form-actions">
            <VBtn variant="text" @click="judge.open = false">
              Cancel
            </VBtn>
            <VBtn :color="judge.verdict === 'unauthorized' ? 'error' : 'primary'" :loading="judge.saving" @click="saveJudge">
              Save
            </VBtn>
          </div>
        </VCardText>
      </VCard>
    </VDialog>
  </div>
</template>
