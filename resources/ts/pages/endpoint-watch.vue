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
  neighbour_name: string | null
  managed?: boolean
  private_address: boolean
  status: Status
  label: string | null
  note: string | null
  first_seen_at: string
  last_seen_at: string
  connected?: boolean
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

// Devices holding an address from a network that is not their site's.
interface Foreign {
  site_id: number; site_name: string | null; mac: string; ip: string; site_ip: string | null
  kind: 'hotspot' | 'served' | 'stray' | 'carried' | 'unlearned' | 'other_site'; range: string | null; devices_in_range: number | null
  private_address: boolean; vendor: string | null; device_id: number | null; device_name: string | null
  interface_name: string | null; vlan: string | null; last_seen_at: string | null
}
const foreign = ref<{ data: Foreign[]; sites_not_judged: string[]; left_out?: { other_site: number; not_on_switch: number } }>({ data: [], sites_not_judged: [] })
async function loadForeign() {
  try {
    foreign.value = await api(`/api/endpoint-watch/foreign${siteId.value ? `?site_id=${siteId.value}` : ''}`)
  }
  catch { foreign.value = { data: [], sites_not_judged: [] } }
}
watch(siteId, loadForeign)
onMounted(loadForeign)
const foreignOpen = ref(false)
// The two quiet kinds are folded away until asked for; nothing is dropped.
const foreignQuiet = ref(false)
const isQuiet = (f: Foreign) => f.kind === 'unlearned' || f.kind === 'other_site'
const foreignMain = computed(() => foreign.value.data.filter(f => foreignQuiet.value || !isQuiet(f)))
const foreignQuietCount = computed(() => foreign.value.data.filter(isQuiet).length)
const foreignShown = computed(() => foreignOpen.value ? foreignMain.value : foreignMain.value.slice(0, 5))
const foreignTone = { hotspot: 'error', served: 'error', stray: 'warning', carried: 'info', unlearned: 'secondary', other_site: 'secondary' }
const foreignState = { hotspot: 'Sharing a connection', served: 'Addresses served on site', stray: 'Not a site address', carried: 'Carried in', unlearned: 'Not on a polled switch', other_site: 'Address of another site' }
function foreignWhat(f: Foreign) {
  const from = f.range ? `the ${f.range} range` : 'a network that is not this site\'s'
  if (f.kind === 'hotspot')
    return `Answers as the gateway of ${from}. It is sharing a connection onto the LAN, a way in and out that no firewall sees. Find it and turn sharing off.`
  if (f.kind === 'served')
    return `${f.devices_in_range} devices here hold addresses from ${from}. Something on site is handing them out.`
  if (f.kind === 'other_site')
    return `Holds ${f.ip}, which belongs to another of our sites. Usually a tablet or laptop that moved between sites.`
  if (f.kind === 'unlearned')
    return `The gateway hears ${f.ip} but no switch Nodus polls has learned this device. Usually the carrier's modem; check it if you do not recognise it.`
  if (f.kind === 'carried')
    return `Also holds ${f.site_ip} from this site. It brought ${f.ip} from ${from} it was on before. Not an intrusion by itself: this device moves between our network and one nobody here controls.`

  return `Holds an address from ${from} and none from this site. Hand-set, or served by something other than the site's DHCP.`
}

const totals = computed(() => survey.value?.totals ?? { unauthorized: 0, new: 0, unreviewed: 0, private: 0, guest: 0, known: 0 })
const rows = computed(() => survey.value?.data ?? [])
// Find by address, name, hostname, maker, switch or VLAN.
const search = ref('')
const shownRows = computed(() => {
  const q = search.value.trim().toLowerCase()
  if (!q)
    return rows.value

  return rows.value.filter(r => [r.mac, r.ip, r.label, r.probe?.hostname, r.vendor, r.device_name, r.interface_name, r.vlan, r.site_name]
    .some(v => v && String(v).toLowerCase().includes(q)))
})
// Ticked rows the search has hidden must not ride along into a bulk verdict.
watch(search, () => { selected.value = [] })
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

// On a port where LLDP names an access point or switch, say which one.
function attachmentText(r: Row) {
  if (r.neighbour_name && r.attachment === 'shared')
    return `behind ${r.neighbour_name}`
  if (r.neighbour_name && r.attachment === 'unconfirmed')
    return `behind ${r.neighbour_name}, not accepted as known yet`

  return attachmentLabel[r.attachment]
}

// A switch table is read every 15 minutes and forgets a silent device in five, so the
// row says when the device was last heard, never just "here".
function heardText(r: Row) {
  return r.connected === false
    ? `not connected now · last heard ${formatDateTime(r.last_seen_at)}`
    : `${attachmentText(r)} · heard ${formatDateTime(r.last_seen_at)}`
}

const headers = [
  { title: 'Endpoint', key: 'mac', nowrap: true },
  { title: 'Name', key: 'label' },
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
// A search hides rows, and nothing hidden may be accepted, so it also switches baselining off.
const reviewable = computed(() => show.value === 'open' && !survey.value?.capped && !search.value?.trim())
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

// Loading somebody else's inventory (wireless controller, phone system) as known devices.
// Any pasted table works: each line with a MAC address is one device, named by the cell
// before the address.
const importer = ref({ open: false, text: '', note: '', nameColumn: -1, saving: false })
const macRe = /^(?:[0-9a-f]{2}[:-]){5}[0-9a-f]{2}$/i

// One list of cells per pasted line that holds a MAC address. Tabs, commas, semicolons
// or runs of spaces separate the columns, so a spreadsheet, a CSV or a web table all work.
const importLines = computed(() => importer.value.text.split('\n')
  .map(line => line.split(/\t|[,;]|\s{2,}/).map(c => c.trim()).filter(Boolean))
  .map(cells => ({ cells, at: cells.findIndex((c, i) => macRe.test(c) && !(i + 1 < cells.length && macRe.test(cells[i + 1]))) }))
  .filter(l => l.at >= 0))

// Which column names the device. "Automatic" takes the one before the address, else the
// one after; a help desk list with the hostname elsewhere can say which.
const nameColumns = computed(() => [
  { title: 'Automatic: the column next to the address', value: -1 },
  ...(importLines.value[0]?.cells ?? []).map((c, i) => ({ title: `Column ${i + 1}: ${c}`, value: i })),
])
const importEntries = computed(() => {
  const seen = new Map<string, string | null>()
  for (const { cells, at } of importLines.value) {
    const pick = importer.value.nameColumn
    const auto = at > 0 && !macRe.test(cells[at - 1]) ? cells[at - 1] : cells[at + 1] ?? null
    const label = pick >= 0 ? (pick !== at && cells[pick] && !macRe.test(cells[pick]) ? cells[pick] : null) : auto
    seen.set(cells[at].replace(/-/g, ':').toUpperCase(), label)
  }

  return [...seen].map(([mac, label]) => ({ mac, label }))
})
async function runImport() {
  importer.value.saving = true
  try {
    // The server takes 2000 at a time; a long list goes up in parts so any size works.
    const all = importEntries.value
    let imported = 0, left = 0, madeUp = 0
    try {
      for (let i = 0; i < all.length; i += 1000) {
        const res = await api<{ imported: number, skipped_unauthorized: string[], skipped_private: string[] }>('/api/endpoint-watch/import', {
          method: 'POST',
          body: { entries: all.slice(i, i + 1000), note: importer.value.note || null },
        })
        imported += res.imported
        left += res.skipped_unauthorized.length
        madeUp += res.skipped_private.length
      }
    }
    catch (e) {
      if (imported)
        notify.error(`Stopped part way: ${imported} of ${all.length} recorded as known. Import again to finish.`)
      await load()
      throw e
    }
    notify.success(`${imported} device${imported === 1 ? '' : 's'} recorded as known${left ? `; ${left} left unauthorized` : ''}${madeUp ? `; ${madeUp} made-up addresses skipped, judge those by hand` : ''}`)
    importer.value = { open: false, text: '', note: '', nameColumn: -1, saving: false }
    await load()
  }
  finally { importer.value.saving = false }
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
  judge.value = { open: true, macs, verdict, label: row?.label ?? row?.probe?.hostname ?? '', note: row?.note ?? '', saving: false }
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
      <div class="ew-head-actions">
        <VBtn v-if="auth.can('unknown.manage')" variant="tonal" prepend-icon="ri-upload-2-line" @click="importer.open = true">
          Import known devices
        </VBtn>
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
        <VBtn v-if="auth.can('unknown.manage') && reviewable" color="primary" prepend-icon="ri-shield-check-line" @click="baseline()">
          Baseline this site
        </VBtn>
      </div>
    </VAlert>

    <VAlert v-else-if="site?.baselined_at" type="success" variant="tonal" class="mb-4">
      <div class="d-flex align-center flex-wrap ga-3">
        <span>Baselined {{ formatDateTime(site.baselined_at) }}. Endpoints that arrive after that show as new.</span>
        <VSpacer />
        <VBtn v-if="auth.can('unknown.manage') && reviewable && listed('new').length" variant="text" @click="baseline(true)">
          Accept the {{ listed('new').length }} new
        </VBtn>
      </div>
    </VAlert>

    <VAlert v-else-if="survey" type="info" variant="tonal" class="mb-4">
      {{ survey.sites_baselined }} of {{ survey.sites.length }} sites are baselined. Pick a site to baseline it.
    </VAlert>

    <VCard v-if="foreign.data.length || foreign.sites_not_judged.length" class="mb-6">
      <VCardText>
        <h5 class="text-h5 mb-1">
          Addresses from other networks
        </h5>
        <p class="text-body-2 text-medium-emphasis mb-4">
          Devices on a site LAN that answer with an address the site did not give them, from the gateways' ARP tables over the last 7 days. Only the first two kinds raise an alert.
        </p>
        <div v-if="!foreignMain.length" class="text-body-2 text-medium-emphasis">
          None found at the sites that could be judged.
        </div>
        <VTable v-else class="nx-rows" density="compact">
          <thead>
            <tr>
              <th>Device</th>
              <th>Holds</th>
              <th>Site</th>
              <th>Switch · port</th>
              <th>Finding</th>
              <th>Last seen</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="f in foreignShown" :key="`${f.site_id}|${f.mac}`">
              <td>
                <div class="mono">
                  <CopyBtn :text="f.mac" />
                </div>
                <div class="text-caption text-medium-emphasis">
                  {{ f.vendor ?? (f.private_address ? 'Private address' : 'Unknown maker') }}
                </div>
              </td>
              <td>
                <div class="mono">
                  <CopyBtn :text="f.ip" />
                </div>
                <div v-if="f.site_ip" class="text-caption text-medium-emphasis">
                  site address <CopyBtn :text="f.site_ip" class="mono" />
                </div>
              </td>
              <td>{{ f.site_name ?? '—' }}</td>
              <td>
                <RouterLink v-if="f.device_id" :to="`/devices/${f.device_id}`">
                  {{ f.device_name }}
                </RouterLink>
                <span v-else class="text-medium-emphasis">not on a polled switch</span>
                <div v-if="f.interface_name" class="text-caption text-medium-emphasis">
                  {{ f.interface_name }}<template v-if="f.vlan">
                    · {{ f.vlan }}
                  </template>
                </div>
              </td>
              <td>
                <span class="nx-pill" :class="`nx-pill--${foreignTone[f.kind]}`">{{ foreignState[f.kind] }}</span>
                <div class="text-caption text-medium-emphasis ew-why">
                  {{ foreignWhat(f) }}
                </div>
              </td>
              <td class="text-no-wrap">
                {{ formatDateTime(f.last_seen_at) }}
              </td>
            </tr>
          </tbody>
        </VTable>
        <div v-if="foreignMain.length > 5 || foreignQuietCount" class="mt-2">
          <VBtn v-if="foreignMain.length > 5" variant="text" size="small" @click="foreignOpen = !foreignOpen">
            {{ foreignOpen ? 'Show fewer' : `Show all ${foreignMain.length}` }}
          </VBtn>
          <VBtn v-if="foreignQuietCount" variant="text" size="small" @click="foreignQuiet = !foreignQuiet">
            {{ foreignQuiet ? 'Hide' : 'Show' }} the {{ foreignQuietCount }} folded away
          </VBtn>
        </div>
        <p v-if="foreign.left_out && (foreign.left_out.other_site || foreign.left_out.not_on_switch)" class="text-caption text-medium-emphasis mt-3 mb-0">
          Folded away: <template v-if="foreign.left_out.other_site">
            {{ foreign.left_out.other_site }} holding an address from another of our sites (devices that moved between sites)<template v-if="foreign.left_out.not_on_switch">
              ;
            </template>
          </template><template v-if="foreign.left_out.not_on_switch">
            {{ foreign.left_out.not_on_switch }} that no site switch has learned (usually the carrier's modem)
          </template>.
        </p>
        <p v-if="foreign.sites_not_judged.length" class="text-caption text-medium-emphasis mt-3 mb-0" :title="foreign.sites_not_judged.join(', ')">
          {{ foreign.sites_not_judged.length }} {{ foreign.sites_not_judged.length === 1 ? 'site was' : 'sites were' }} checked for hotspot ranges only: Nodus does not know their subnets well enough to call another address foreign.
        </p>
      </VCardText>
    </VCard>

    <VCard>
      <VCardText class="pb-0">
        <VTextField
          v-model="search"
          placeholder="Search address, name, maker, switch or VLAN…"
          prepend-inner-icon="ri-search-line"
          density="compact"
          hide-details
          clearable
          class="ew-search"
        />
      </VCardText>
      <VCardText v-if="selected.length && auth.can('unknown.manage')" class="d-flex align-center ga-3">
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
        :items="shownRows"
        :loading="loading"
        item-value="mac"
        :show-select="auth.can('unknown.manage')"
        density="compact"
        :items-per-page="25"
      >
        <template #item.mac="{ item }">
          <div class="mono">
            <CopyBtn :text="item.mac" />
          </div>
          <div class="text-caption text-medium-emphasis mono">
            <CopyBtn v-if="item.ip" :text="item.ip" />
            <template v-else>
              no address seen
            </template>
          </div>
        </template>
        <template #item.label="{ item }">
          <template v-if="item.label">
            {{ item.label }}
            <div v-if="item.managed" class="text-caption text-medium-emphasis">
              managed in Nodus
            </div>
          </template>
          <span v-else-if="item.probe?.hostname" class="text-medium-emphasis" title="Name the network gives it; nobody has named it yet">{{ item.probe.hostname }}</span>
          <span v-else class="text-medium-emphasis">—</span>
        </template>
        <template #item.vendor="{ item }">
          <div>{{ item.vendor ?? (item.private_address ? 'Private address' : 'Unknown maker') }}</div>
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
            {{ item.interface_name ?? 'port not known' }} · {{ heardText(item) }}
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
          <template v-if="auth.can('unknown.manage')">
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

    <VDialog v-model="importer.open" transition="slide-x-reverse-transition" content-class="nodus-drawer">
      <VCard title="Import known devices">
        <template #append>
          <VBtn icon="ri-close-line" variant="text" size="small" aria-label="Close" @click="importer.open = false" />
        </template>
        <VCardText>
          <p class="text-body-2 text-medium-emphasis mb-4">
            Paste an inventory from a system that already knows these devices: the wireless controller's access points, the phone system's handsets.
            Every line with a MAC address becomes a known device everywhere, carrying its hostname or name. Devices marked unauthorized are left as they are, and made-up (private) addresses are skipped.
          </p>
          <VTextarea v-model="importer.text" label="Inventory" placeholder="Connected    BRANCH-AP1    00:11:22:33:44:55    AP32" rows="10" class="mono mb-4" />
          <VSelect v-model="importer.nameColumn" :items="nameColumns" label="Hostname or name is in" class="mb-4" />
          <VTextField v-model="importer.note" label="Where it came from" placeholder="Juniper Mist inventory, Dec 25" class="mb-4" />
          <div v-if="importEntries.length" class="text-body-2 mb-2">
            {{ importEntries.length }} device{{ importEntries.length === 1 ? '' : 's' }} found. First ones:
          </div>
          <div v-for="e in importEntries.slice(0, 5)" :key="e.mac" class="text-caption text-medium-emphasis">
            <span class="mono">{{ e.mac }}</span> · {{ e.label ?? 'no name' }}
          </div>
          <div class="nx-form-actions">
            <VBtn variant="text" @click="importer.open = false">
              Cancel
            </VBtn>
            <VBtn color="primary" :disabled="!importEntries.length" :loading="importer.saving" @click="runImport">
              Import {{ importEntries.length || '' }}
            </VBtn>
          </div>
        </VCardText>
      </VCard>
    </VDialog>

    <VDialog v-model="judge.open" transition="slide-x-reverse-transition" content-class="nodus-drawer nodus-drawer--sm">
      <VCard :title="judge.macs.length === 1 ? judge.macs[0] : `${judge.macs.length} endpoints`">
        <template #append>
          <VBtn icon="ri-close-line" variant="text" size="small" aria-label="Close" @click="judge.open = false" />
        </template>
        <VCardText>
          <VSelect v-model="judge.verdict" :items="verdictOptions" label="Verdict" class="mb-4" />
          <VTextField v-model="judge.label" label="Hostname or name (optional)" placeholder="FRONTDESK-PRN" class="mb-4" />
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
