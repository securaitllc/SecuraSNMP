<script setup lang="ts">
import { api } from '@/composables/useApi'
import { useAuthStore } from '@/stores/auth'

/**
 * IP address management.
 *
 * Two tabs over the same derived data: the fleet's ranges grouped by site, and the
 * planner that says which /24 a new site can take. Both read from what the network
 * reports — ARP, the switch FDB, device addresses and circuit subnets — so a range
 * nobody wrote down still shows as occupied.
 */

const auth = useAuthStore()

type Range = {
  cidr: string
  kind: 'wan' | 'lan'
  label: string | null
  gateway: string | null
  isp: string | null
  lec: string | null
  circuit_type: string | null
  usable: number
  confirmed?: number
  free_max?: number
  seen: number
  answered?: number
  ever_seen?: number
  stale?: number
  unverified?: number
  pct: number
  shared_with: number[]
  state: 'ok' | 'warning' | 'critical'
  scope?: 'routed' | 'site-local'
  note: string | null
  recorded: boolean
}
type SiteGroup = {
  site_id: number
  site_number: string | null
  site_name: string
  address: string | null
  state: 'ok' | 'warning' | 'critical'
  ranges: Range[]
}
type Hold = {
  id: number
  cidr: string
  label: string | null
  holder: string | null
  planned_for: string | null
  overdue: boolean
  site_label?: string | null
  note?: string | null
  released_at?: string | null
  usable?: number
}
type Block = {
  octet: number
  cidr: string
  seen: number
  answered?: number
  unverified?: number
  pct: number
  // `reserved` is .0/.255 by convention. `planned` is a block an operator is holding
  // for a site that does not exist yet; `conflict` is one of those with live hosts
  // already in it, which is never shown as a tidy hold.
  state: 'free' | 'used' | 'busy' | 'reserved' | 'planned' | 'conflict'
  reservation?: Hold | null
}
type Row = {
  ip: string
  state: 'assigned' | 'discovered' | 'conflict' | 'free' | 'reserved' | 'unverified'
  unverified_count?: number | null
  also_on?: string | null
  mac: string | null
  vendor: string | null
  device_name: string | null
  device_role: string | null
  interface?: string | null
  switch?: string | null
  switch_port?: string | null
  switch_seen_at?: string | null
  switch_stale?: boolean
  /** A later walk of that switch did not return the MAC — it has left the table. */
  switch_absent_since?: string | null
  switch_port_down?: boolean
  /** What the gateway's own neighbour table says: reachable, stale, delay, probe. */
  neighbour_state?: string[]
  confirmed_now?: boolean
  /** The same MAC learned at ANOTHER site — never this site's port. */
  seen_elsewhere?: { site_id: number, device: string, port: string | null, last_seen_at: string | null } | null
  /** Which gateway interface(s) the ARP entry was learned on, and by which gateway. */
  learned_on?: string[]
  learned_by?: string[]
  /** At least one sighting is on a WAN uplink — upstream of the site, not inside it. */
  wan_side?: boolean
  vlan?: string | null
  hostname?: string | null
  extension?: string | null
  endpoint_model?: string | null
  endpoint_kind?: 'phone' | 'access-point' | 'camera' | 'modem' | null
  reservation?: { label: string | null, purpose: string, note: string | null } | null
  prefix_len?: number | null
  is_public?: boolean
  last_seen_at: string | null
  stale: boolean
}

const tab = ref<'ranges' | 'space'>('ranges')
const loading = ref(false)
const sites = ref<SiteGroup[]>([])
const summary = ref<Record<string, number>>({})
const space = ref<{ blocks: Block[], runs: { from: number, to: number, size: number }[], summary: Record<string, any> } | null>(null)
const search = ref('')
const kindFilter = ref<'all' | 'wan' | 'lan' | 'attn' | 'local'>('all')
const grouped = ref(true)
const expanded = ref<Set<number>>(new Set())
const siteNames = computed(() => Object.fromEntries(sites.value.map(s => [s.site_id, s.site_name])))

async function load() {
  loading.value = true
  try {
    const r = await api<{ sites: SiteGroup[], summary: Record<string, number> }>('/api/ipam/ranges')

    sites.value = r.sites
    summary.value = r.summary
  }
  finally { loading.value = false }
}

async function loadSpace() {
  if (space.value)
    return
  // Holds are fetched alongside, not derived from the blocks: the panel lists every
  // held block including any outside this supernet, and a block only carries the
  // reservation that covers it.
  const [s] = await Promise.all([api('/api/ipam/space'), loadHolds()])

  space.value = s as any
}

watch(tab, t => { if (t === 'space') void loadSpace() })
onMounted(load)

/**
 * The 32-bit value of a dotted IPv4 address, or null if it is not one.
 *
 * Typed as an address, `10.200.84.50` matched no range: the search compared it as text
 * against `10.200.84.0/24` and every other field, and text does not know that one
 * contains the other. Looking up an address is the most obvious thing to want from an
 * IPAM and there was no way to do it.
 */
function ipValue(text: string): number | null {
  const parts = text.trim().split('.')
  if (parts.length !== 4)
    return null

  let out = 0
  for (const p of parts) {
    if (!/^\d{1,3}$/.test(p))
      return null
    const n = Number(p)
    if (n > 255)
      return null
    out = out * 256 + n
  }

  return out
}

/** Does this CIDR contain that address? */
function cidrContains(cidr: string, value: number): boolean {
  const [base, len] = cidr.split('/')
  const baseValue = ipValue(base)
  const prefix = Number(len)
  if (baseValue === null || !Number.isInteger(prefix) || prefix < 0 || prefix > 32)
    return false

  // >>> 0 keeps the shift unsigned; a /0 mask would otherwise come out as -1.
  const mask = prefix === 0 ? 0 : (~0 << (32 - prefix)) >>> 0

  return (baseValue & mask) === ((value & mask) >>> 0)
}

/** A range matches the search on its own address, or on the site it belongs to. */
function matches(g: SiteGroup, r: Range) {
  const q = search.value.trim().toLowerCase()
  if (!q)
    return true

  // An address the user typed matches the range that CONTAINS it, not the range whose
  // text happens to include the same characters.
  const typed = ipValue(q)
  if (typed !== null && cidrContains(r.cidr, typed))
    return true

  return [r.cidr, r.gateway, r.label, r.isp, r.lec, g.site_name, g.site_number]
    .some(v => (v ?? '').toString().toLowerCase().includes(q))
}

const visible = computed(() => sites.value
  .map(g => ({
    ...g,
    ranges: g.ranges.filter(r => {
      if (!matches(g, r))
        return false

      // Looking up an address beats every filter. Somebody typing 10.200.84.50 wants
      // the range holding it, whichever tab they are on — and a site-local block is
      // exactly where a surprising address tends to live.
      if (ipValue(search.value.trim()) !== null)
        return true

      // Locally-significant ranges are repeated at every site rather than allocated,
      // so they are not part of the address plan and stay out of the way by default.
      const local = r.scope === 'site-local'
      if (kindFilter.value === 'local')
        return local
      if (local)
        return false

      if (kindFilter.value === 'all')
        return true
      if (kindFilter.value === 'attn')
        return r.state !== 'ok'

      return r.kind === kindFilter.value
    }),
  }))
  .filter(g => g.ranges.length))

/**
 * Site-local blocks, grouped by the block rather than by site.
 *
 * These are the same numbers reused independently behind every appliance, so listing
 * them per site is truthful and unreadable: 192.168.255.0/24 is 127 rows, and the
 * three heaviest blocks alone account for 185 of the 247. One row per block, with the
 * sites that carry it underneath — the per-site detail is still one click away and
 * still scoped to that site.
 */
const localBlocks = computed(() => {
  const byCidr = new Map<string, { cidr: string, sites: { site: SiteGroup, range: Range }[], hosts: number }>()

  for (const g of sites.value) {
    for (const r of g.ranges) {
      if (r.scope !== 'site-local' || !matches(g, r))
        continue
      const hit = byCidr.get(r.cidr) ?? { cidr: r.cidr, sites: [], hosts: 0 }
      hit.sites.push({ site: g, range: r })
      hit.hosts += r.seen
      byCidr.set(r.cidr, hit)
    }
  }

  // Busiest block first: the one with the most sites is the one an operator is most
  // likely to be asking about.
  return [...byCidr.values()].sort((a, b) => b.sites.length - a.sites.length)
})

const expandedBlocks = ref<Set<string>>(new Set())
function toggleBlock(cidr: string) {
  const next = new Set(expandedBlocks.value)
  next.has(cidr) ? next.delete(cidr) : next.add(cidr)
  expandedBlocks.value = next
}

/** Grouping off flattens to one sortable list — the same rows, worst first. */
const flat = computed(() => visible.value
  .flatMap(g => g.ranges.map(r => ({ ...r, site: g })))
  .sort((a, b) => (b.pct - a.pct)))

const counts = computed(() => {
  const all = sites.value.flatMap(g => g.ranges)

  return {
    all: new Set(all.filter(r => r.scope !== 'site-local').map(r => r.cidr)).size,
    wan: new Set(all.filter(r => r.kind === 'wan').map(r => r.cidr)).size,
    lan: new Set(all.filter(r => r.kind === 'lan' && r.scope !== 'site-local').map(r => r.cidr)).size,
    attn: new Set(all.filter(r => r.state !== 'ok' && r.scope !== 'site-local').map(r => r.cidr)).size,
    local: new Set(all.filter(r => r.scope === 'site-local').map(r => r.cidr)).size,
  }
})

function toneOf(s: string) {
  return s === 'critical' ? 'error' : s === 'warning' ? 'warning' : 'success'
}
function barColor(r: Range) {
  if (r.kind === 'wan')
    return 'rgb(var(--v-theme-secondary))'

  return r.state === 'critical'
    ? 'rgb(var(--v-theme-error))'
    : r.state === 'warning' ? 'rgb(var(--v-theme-warning))' : 'rgb(var(--v-theme-primary))'
}
function toggle(id: number) {
  const s = new Set(expanded.value)

  s.has(id) ? s.delete(id) : s.add(id)
  expanded.value = s
}
function isOpen(id: number) { return expanded.value.size === 0 || expanded.value.has(id) }

// ---- range detail ----------------------------------------------------------
const detailOpen = ref(false)
const detailCidr = ref('')
const detailSite = ref<string>('')
const detailRows = ref<Row[]>([])
const detailSummary = ref<Record<string, number>>({})
const detailLoading = ref(false)
const detailFilter = ref<'all' | 'assigned' | 'discovered' | 'conflict' | 'free' | 'reserved' | 'unverified'>('all')

async function openDetail(cidr: string, siteName: string, siteId?: number) {
  detailOpen.value = true
  detailCidr.value = cidr
  detailSite.value = siteName
  detailLoading.value = true
  detailRows.value = []
  detailFilter.value = 'all'
  try {
    const p = new URLSearchParams({ cidr })
    if (siteId)
      p.set('site_id', String(siteId))
    const r = await api<{ rows: Row[], summary: Record<string, number> }>(`/api/ipam/range?${p}`)

    detailRows.value = r.rows
    detailSummary.value = r.summary
  }
  finally { detailLoading.value = false }
}

/** Scope is a property of the range, not of each address inside it. */
const detailIsPublic = computed(() => {
  const first = detailCidr.value.split('/')[0]
  const o = first.split('.').map(Number)
  if (o.length !== 4 || o.some(Number.isNaN))
    return false

  return !(o[0] === 10
    || (o[0] === 172 && o[1] >= 16 && o[1] <= 31)
    || (o[0] === 192 && o[1] === 168)
    || o[0] === 127
    || (o[0] === 169 && o[1] === 254))
})

const detailVisible = computed(() => detailFilter.value === 'all'
  ? detailRows.value
  : detailRows.value.filter(r => r.state === detailFilter.value))

function stateColor(s: string) {
  if (s === 'conflict')
    return 'error'
  if (s === 'assigned')
    return 'primary'
  if (s === 'reserved')
    return 'warning'
  // Answered, but by a MAC blanketing the range — not a finding, not a fault.
  if (s === 'unverified')
    return 'secondary'

  return s === 'free' ? 'success' : 'info'
}

// ---- recording an address by hand -------------------------------------------
// A firewall's NAT pools and VIPs occupy real space and appear in no SNMP table,
// so they can only be written down.
const resOpen = ref(false)
const resSaving = ref(false)
const resError = ref('')
const resForm = ref({
  ip: '', prefix_len: null as number | null, site_id: null as number | null,
  device_id: null as number | null, label: '', purpose: 'nat', assignment: 'static', note: '',
})

const purposes = [
  { value: 'nat', title: 'NAT pool — outbound source NAT' },
  { value: 'vip', title: 'VIP — inbound virtual IP' },
  { value: 'host', title: 'Host' },
  { value: 'gateway', title: 'Gateway' },
  { value: 'reserved', title: 'Reserved — do not use' },
]

function openReserve(ip = '') {
  resError.value = ''
  const prefix = detailCidr.value.includes('/') ? Number(detailCidr.value.split('/')[1]) : null

  resForm.value = {
    ip, prefix_len: prefix, site_id: null, device_id: null,
    label: '', purpose: 'nat', assignment: 'static', note: '',
  }
  resOpen.value = true
}

async function saveReservation() {
  resSaving.value = true
  resError.value = ''
  try {
    await api('/api/ipam/reservations', { method: 'POST', body: resForm.value })
    resOpen.value = false
    // Re-read the range so the address stops being offered as free immediately.
    await openDetail(detailCidr.value, detailSite.value)
    space.value = null
    await load()
  }
  catch (e: any) {
    resError.value = e?.data?.errors?.ip?.[0] ?? e?.data?.message ?? 'Could not record that address.'
  }
  finally { resSaving.value = false }
}
/** What the heatmap says about one /24 on hover. */
function blockTitle(b: Block) {
  if (b.state === 'reserved')
    return `${b.cidr} — reserved by convention`
  if (b.state === 'planned')
    return `${b.cidr} — held for ${b.reservation?.holder ?? 'an upcoming site'}${b.reservation?.planned_for ? `, planned ${b.reservation.planned_for}` : ''}`
  if (b.state === 'conflict')
    return `${b.cidr} — held for ${b.reservation?.holder ?? 'an upcoming site'}, but ${b.seen} address${b.seen === 1 ? ' is' : 'es are'} already live in it`
  if (b.state === 'free')
    return `${b.cidr} — free`

  return `${b.cidr} — ${b.seen} of 254 confirmed${b.unverified ? ` · ${b.unverified} unidentified` : ''}`
}

/**
 * A free block is an invitation to hold it; anything with addresses in it opens the
 * range. `reserved` is .0/.255 and is not allocatable either way.
 */
function onBlockClick(b: Block) {
  if (b.state === 'reserved')
    return
  if (b.state === 'free') {
    if (auth.can('ipam.edit'))
      openHold(b.cidr)

    return
  }
  void openDetail(b.cidr, 'Address space')
}

// Holding a whole block for a location that has not been built.
//
// Every other signal on this page is occupancy — something answered, something is
// addressed there. A /24 allocated to a service centre whose kit has not shipped
// answers nothing at all, so no amount of polling can reveal it and the planner went
// on offering it as free. This is the one record here that states intent.
const holds = ref<Hold[]>([])
const holdOpen = ref(false)
const holdSaving = ref(false)
const holdError = ref('')
const holdEditingId = ref<number | null>(null)
const holdForm = ref({
  cidr: '', site_id: null as number | null, site_label: '',
  label: '', planned_for: '', note: '',
})

const holdUsable = computed(() => {
  const len = Number(holdForm.value.cidr.split('/')[1])
  if (!Number.isInteger(len) || len < 0 || len > 30)
    return null

  return len >= 31 ? 2 ** (32 - len) : 2 ** (32 - len) - 2
})

async function loadHolds() {
  try {
    holds.value = (await api<{ data: Hold[] }>('/api/ipam/subnet-reservations')).data
  }
  catch {
    holds.value = []
  }
}

function openHold(cidr = '', existing: Hold | null = null) {
  holdError.value = ''
  holdEditingId.value = existing?.id ?? null
  holdForm.value = existing
    ? {
        cidr: existing.cidr,
        site_id: null,
        site_label: existing.site_label ?? existing.holder ?? '',
        label: existing.label ?? '',
        planned_for: existing.planned_for ?? '',
        note: existing.note ?? '',
      }
    : { cidr, site_id: null, site_label: '', label: '', planned_for: '', note: '' }
  holdOpen.value = true
}

async function saveHold() {
  holdSaving.value = true
  holdError.value = ''
  try {
    const body = { ...holdForm.value, planned_for: holdForm.value.planned_for || null }

    if (holdEditingId.value)
      await api(`/api/ipam/subnet-reservations/${holdEditingId.value}`, { method: 'PUT', body })
    else
      await api('/api/ipam/subnet-reservations', { method: 'POST', body })

    holdOpen.value = false
    space.value = null
    await Promise.all([load(), loadHolds()])
  }
  catch (e: any) {
    holdError.value = e?.data?.message ?? 'Could not hold that block.'
  }
  finally { holdSaving.value = false }
}

/**
 * Hand the block back. The row survives — which blocks were claimed and released is
 * the history that makes the next allocation defensible.
 */
async function releaseHold(h: Hold) {
  if (!await confirmAction(`Release ${h.cidr}? It goes back into the free pool and can be allocated to another site.`))
    return

  await api(`/api/ipam/subnet-reservations/${h.id}/release`, { method: 'POST', body: {} })
  space.value = null
  await Promise.all([load(), loadHolds()])
}

// A LAN range's mask is the one thing on this page that cannot be discovered: ARP
// reports who answered, never what the subnet is, so every observed range is bucketed
// into the /24 it falls in. Where that is wrong — 10.11.0.0 is a /23 — an operator
// corrects it here and the addresses regroup.
const maskOpen = ref(false)
const maskSaving = ref(false)
const maskError = ref('')
const maskExistingId = ref<number | null>(null)
const maskForm = ref({ cidr: '', observed: '', site_id: null as number | null, label: '', note: '' })

const maskUsable = computed(() => {
  const len = Number(maskForm.value.cidr.split('/')[1])
  if (!Number.isInteger(len) || len < 0 || len > 30)
    return null

  return 2 ** (32 - len) - 2
})

async function openMask(r: Range, siteId: number | null) {
  maskError.value = ''
  maskExistingId.value = null
  maskForm.value = { cidr: r.cidr, observed: r.cidr, site_id: siteId, label: r.label ?? '', note: '' }

  // Editing an existing correction rather than adding a second record of one block.
  try {
    const res = await api<{ data: { id: number, cidr: string, site_id: number | null, label: string | null, note: string | null }[] }>('/api/ipam/prefixes')
    const hit = res.data.find(p => p.cidr === r.cidr)
    if (hit) {
      maskExistingId.value = hit.id
      maskForm.value = { cidr: hit.cidr, observed: r.cidr, site_id: hit.site_id, label: hit.label ?? '', note: hit.note ?? '' }
    }
  }
  catch {
    // The list is only used to pick edit-vs-create; failing to read it still leaves a
    // working form, and the server rejects a duplicate by name.
  }
  maskOpen.value = true
}

async function saveMask() {
  maskSaving.value = true
  maskError.value = ''
  try {
    const body = {
      cidr: maskForm.value.cidr,
      site_id: maskForm.value.site_id,
      label: maskForm.value.label || null,
      note: maskForm.value.note || null,
    }
    if (maskExistingId.value)
      await api(`/api/ipam/prefixes/${maskExistingId.value}`, { method: 'PUT', body })
    else
      await api('/api/ipam/prefixes', { method: 'POST', body })

    maskOpen.value = false
    space.value = null
    await load()
  }
  catch (e: any) {
    maskError.value = e?.data?.errors?.cidr?.[0] ?? e?.data?.message ?? 'Could not save that network.'
  }
  finally { maskSaving.value = false }
}

async function removeMask() {
  if (!maskExistingId.value)
    return
  maskSaving.value = true
  try {
    await api(`/api/ipam/prefixes/${maskExistingId.value}`, { method: 'DELETE' })
    maskOpen.value = false
    space.value = null
    await load()
  }
  catch (e: any) {
    maskError.value = e?.data?.message ?? 'Could not remove that correction.'
  }
  finally { maskSaving.value = false }
}

function kindIcon(k?: string | null) {
  return k === 'phone'
    ? 'ri-phone-line'
    : k === 'access-point'
      ? 'ri-wifi-line'
      : k === 'camera' ? 'ri-camera-line' : 'ri-router-line'
}
function kindLabel(k?: string | null) {
  return k === 'phone'
    ? 'IP phone'
    : k === 'access-point'
      ? 'Access point'
      : k === 'camera' ? 'Camera' : k === 'modem' ? 'Modem / CPE' : 'Endpoint'
}
function ago(iso: string | null) {
  if (!iso)
    return '—'
  const mins = Math.round((Date.now() - new Date(iso).getTime()) / 60000)
  if (mins < 60)
    return `${mins}m`
  if (mins < 1440)
    return `${Math.round(mins / 60)}h`

  return `${Math.round(mins / 1440)}d`
}
</script>

<template>
  <div>
    <div class="page-head page-head--tall">
      <div>
        <h4 class="text-h4 mb-1">
          IP Address Management
        </h4>
        <p class="text-body-2 text-medium-emphasis mb-0" style="max-width: 78ch">
          Every range the fleet uses — the subnets the ISP allocated and the LANs behind them — built from what
          the network reports rather than from what was written down.
        </p>
      </div>
      <VBtn variant="tonal" prepend-icon="ri-refresh-line" :loading="loading" @click="space = null; load(); tab === 'space' && loadSpace()">
        Refresh
      </VBtn>
    </div>

    <VTabs v-model="tab" class="mt-4">
      <VTab value="ranges">
        Ranges
      </VTab>
      <VTab value="space">
        Address space
      </VTab>
    </VTabs>

    <VWindow v-model="tab" class="mt-4">
      <!-- ============================ RANGES ============================ -->
      <VWindowItem value="ranges">
        <div class="stat-strip mb-4">
          <div v-for="s in [
            { k: 'Sites', v: summary.sites },
            { k: 'Ranges', v: summary.ranges },
            { k: 'Addresses seen', v: summary.addresses_seen },
            { k: 'WAN', v: summary.wan },
            { k: 'LAN', v: summary.lan },
            { k: 'Not recorded', v: summary.unrecorded_lan },
          ]" :key="s.k" class="stat"
          >
            <div class="stat__v mono">
              {{ (s.v ?? 0).toLocaleString() }}
            </div>
            <div class="stat__k">
              {{ s.k }}
            </div>
          </div>
        </div>

        <div class="d-flex align-center flex-wrap ga-2 mb-3">
          <div class="list-pills">
            <button
              v-for="f in [
                { k: 'all', label: 'All ranges', n: counts.all },
                { k: 'wan', label: 'WAN', n: counts.wan },
                { k: 'lan', label: 'LAN', n: counts.lan },
                { k: 'attn', label: 'Needs attention', n: counts.attn },
                { k: 'local', label: 'Site-local', n: counts.local },
              ]"
              :key="f.k" class="list-pill" :class="{ 'list-pill--on': kindFilter === f.k }"
              @click="kindFilter = f.k as any"
            >
              {{ f.label }} <span class="mono ms-1" style="opacity:.75">{{ f.n }}</span>
            </button>
          </div>

          <VDivider vertical class="mx-1" style="height: 22px; align-self: center" />

          <button class="list-pill" :class="{ 'list-pill--on': grouped }" @click="grouped = !grouped">
            <VIcon icon="ri-list-check" size="14" class="me-1" /> Group by site
          </button>

          <VSpacer />
          <VTextField
            v-model="search" placeholder="Search an address, range, site or gateway…" density="compact"
            variant="outlined" prepend-inner-icon="ri-search-line" hide-details style="max-inline-size: 270px"
          />
        </div>

        <VCard>
          <VProgressLinear v-if="loading" indeterminate />

          <!-- Site-local: grouped by BLOCK, not by site. The same numbers are reused
               independently behind every appliance, so one row per site is truthful and
               unreadable — 192.168.255.0/24 alone is 127 of them. -->
          <template v-if="kindFilter === 'local'">
            <div v-if="!loading && !localBlocks.length" class="pa-8 text-center text-medium-emphasis">
              No site-local ranges match.
            </div>
            <div v-for="b in localBlocks" :key="b.cidr">
              <button class="grp" @click="toggleBlock(b.cidr)">
                <VIcon :icon="expandedBlocks.has(b.cidr) ? 'ri-arrow-down-s-line' : 'ri-arrow-right-s-line'" size="18" class="text-disabled" />
                <div class="flex-grow-1 text-start">
                  <div class="font-weight-medium mono">
                    {{ b.cidr }}
                  </div>
                  <div class="text-caption text-medium-emphasis">
                    Site-local — the same numbers reused behind each appliance, not allocatable
                  </div>
                </div>
                <span class="text-caption text-medium-emphasis">
                  {{ b.sites.length }} site{{ b.sites.length === 1 ? '' : 's' }} · {{ b.hosts }} host{{ b.hosts === 1 ? '' : 's' }}
                </span>
              </button>

              <template v-if="expandedBlocks.has(b.cidr)">
                <div
                  v-for="e in b.sites"
                  :key="e.site.site_id"
                  class="rng"
                  @click="openDetail(e.range.cidr, e.site.site_name, e.site.site_id)"
                >
                  <span class="rng__net">{{ e.site.site_name }}</span>
                  <VChip size="x-small" color="secondary" variant="tonal" label>
                    LOCAL
                  </VChip>
                  <span class="mono text-caption text-medium-emphasis rng__gw">{{ e.site.site_number ? `#${e.site.site_number}` : '—' }}</span>
                  <div class="rng__bar">
                    <div class="text-caption text-disabled mono">
                      {{ e.range.seen }} host{{ e.range.seen === 1 ? '' : 's' }} at this site
                      <span v-if="e.range.stale" class="ms-2">· {{ e.range.stale }} seen before, not now</span>
                    </div>
                  </div>
                  <span />
                  <span />
                </div>
              </template>
            </div>
          </template>

          <!-- grouped: site rollup, then its ranges -->
          <template v-else-if="grouped">
            <div v-for="g in visible" :key="g.site_id">
              <button class="grp" :style="{ borderInlineStartColor: `rgb(var(--v-theme-${toneOf(g.state)}))` }" @click="toggle(g.site_id)">
                <VIcon :icon="isOpen(g.site_id) ? 'ri-arrow-down-s-line' : 'ri-arrow-right-s-line'" size="18" class="text-disabled" />
                <div class="flex-grow-1 text-start">
                  <div class="font-weight-medium">
                    {{ g.site_name }}
                  </div>
                  <div class="text-caption text-disabled">
                    {{ g.address || '—' }}
                  </div>
                </div>
                <span class="text-caption text-medium-emphasis">{{ g.ranges.length }} range{{ g.ranges.length === 1 ? '' : 's' }}</span>
              </button>

              <template v-if="isOpen(g.site_id)">
                <div v-for="r in g.ranges" :key="r.cidr + g.site_id" class="rng" @click="openDetail(r.cidr, g.site_name, g.site_id)">
                  <span class="mono rng__net">{{ r.cidr }}</span>
                  <VChip size="x-small" :color="r.kind === 'wan' ? 'info' : 'primary'" variant="tonal" label>
                    {{ r.kind.toUpperCase() }}
                  </VChip>
                  <span class="mono text-caption text-medium-emphasis rng__gw">{{ r.gateway || '—' }}</span>
                  <div class="rng__bar">
                    <div class="bar">
                      <div :style="{ inlineSize: `${Math.min(100, r.pct)}%`, background: barColor(r) }" />
                    </div>
                    <div class="text-caption text-disabled mono mt-1">
                      {{ r.seen }} / {{ r.usable }} confirmed
                      <span v-if="r.unverified" class="ms-2">· {{ r.unverified }} unidentified</span>
                      <span v-if="r.stale" class="ms-2">· {{ r.stale }} seen before, not now</span>
                      <span v-if="r.note" class="ms-2">· {{ r.note }}</span>
                      <span v-if="r.kind === 'lan' && !r.recorded" class="ms-2 text-warning">· not recorded</span>
                    </div>
                  </div>
                  <span class="text-caption font-weight-medium rng__state" :class="`text-${toneOf(r.state)}`">
                    {{ r.state === 'ok' ? '' : r.state === 'warning' ? 'Filling up' : 'Nearly full' }}
                  </span>
                  <!-- The mask is assumed, not measured. This is where it gets corrected. -->
                  <VBtn
                    v-if="auth.can('ipam.edit') && r.kind === 'lan'"
                    icon="ri-edit-line" variant="text" size="x-small" class="rng__edit"
                    title="Correct this subnet mask"
                    @click.stop="openMask(r, g.site_id)"
                  />
                  <span v-else />
                </div>
              </template>
            </div>
          </template>

          <!-- flat: the same rows, most-consumed first -->
          <template v-else>
            <div v-for="r in flat" :key="r.cidr + r.site.site_id" class="rng rng--flat" @click="openDetail(r.cidr, r.site.site_name, r.site.site_id)">
              <span class="mono rng__net">{{ r.cidr }}</span>
              <VChip size="x-small" :color="r.kind === 'wan' ? 'info' : 'primary'" variant="tonal" label>
                {{ r.kind.toUpperCase() }}
              </VChip>
              <span class="text-caption text-medium-emphasis rng__site">{{ r.site.site_name }}</span>
              <div class="rng__bar">
                <div class="bar">
                  <div :style="{ inlineSize: `${Math.min(100, r.pct)}%`, background: barColor(r) }" />
                </div>
                <div class="text-caption text-disabled mono mt-1">
                  {{ r.seen }} / {{ r.usable }} confirmed
                  <!-- Reported, but never counted as capacity: one MAC answering for
                       half a /24 is a duplicate-MAC artefact, not 151 hosts. -->
                  <span v-if="r.unverified" class="ms-2">· {{ r.unverified }} unidentified</span>
                  <span v-if="r.stale" class="ms-2">· {{ r.stale }} stale</span>
                </div>
              </div>
              <span class="text-caption font-weight-medium rng__state" :class="`text-${toneOf(r.state)}`">
                {{ r.state === 'ok' ? '' : r.state === 'warning' ? 'Filling up' : 'Nearly full' }}
              </span>
              <VBtn
                v-if="auth.can('ipam.edit') && r.kind === 'lan'"
                icon="ri-edit-line" variant="text" size="x-small" class="rng__edit"
                title="Correct this subnet mask"
                @click.stop="openMask(r, r.site.site_id)"
              />
              <span v-else />
            </div>
          </template>

          <div v-if="!loading && !visible.length" class="pa-8 text-center text-medium-emphasis">
            No ranges match.
          </div>

          <VDivider />
          <div class="pa-3 text-caption text-disabled d-flex justify-space-between flex-wrap ga-2">
            <span>
            Utilisation counts addresses answering now. An address seen earlier but not since
            is listed separately — ARP history accumulates as DHCP leases move around.
          </span>
            <span>
            {{ summary.unrecorded_lan ?? 0 }} LAN range(s) are live but not recorded on their site.
            <span v-if="summary.unreadable_wan" class="text-warning">
              · {{ summary.unreadable_wan }} circuit subnet(s) are not a CIDR and could not be mapped.
            </span>
          </span>
          </div>
        </VCard>
      </VWindowItem>

      <!-- ========================= ADDRESS SPACE ========================= -->
      <VWindowItem value="space">
        <template v-if="space">
          <div class="stat-strip mb-4">
            <div v-for="s in [
              { k: 'Blocks', v: space.summary.total },
              { k: 'In use', v: space.summary.in_use },
              { k: 'Free', v: space.summary.free },
              { k: 'Held', v: space.summary.planned ?? 0 },
              { k: 'Largest free run', v: space.summary.largest_run },
            ]" :key="s.k" class="stat"
            >
              <div class="stat__v mono">
                {{ s.v }}
              </div>
              <div class="stat__k">
                {{ s.k }}
              </div>
            </div>
          </div>

          <VRow>
            <VCol cols="12" md="8">
              <VCard class="pa-4">
                <div class="d-flex justify-space-between align-center flex-wrap ga-2 mb-3">
                  <span class="sec-hd">Every /24 in {{ space.summary.total ? '10.200.0.0/16' : '' }} · .0 → .255</span>
                  <div class="d-flex ga-4 text-caption text-medium-emphasis">
                    <span><i class="sw" style="background: rgb(var(--v-theme-primary))" /> In use</span>
                    <span><i class="sw" style="background: rgb(var(--v-theme-warning))" /> Over 70%</span>
                    <span><i class="sw sw--free" /> Free</span>
                    <span><i class="sw sw--planned" /> Held</span>
                    <span><i class="sw sw--conflict" /> Held + live</span>
                    <span><i class="sw sw--res" /> Reserved</span>
                  </div>
                </div>
                <div class="grid16">
                  <div
                    v-for="b in space.blocks" :key="b.octet" class="blk" :class="`blk--${b.state}`"
                    :title="blockTitle(b)"
                    @click="onBlockClick(b)"
                  >
                    {{ b.octet }}
                  </div>
                </div>
                <div v-if="auth.can('ipam.edit')" class="text-caption text-medium-emphasis mt-3">
                  Click a free block to hold it for an upcoming location.
                </div>
              </VCard>
            </VCol>

            <VCol cols="12" md="4">
              <VCard class="pa-4 mb-4">
                <div class="d-flex align-center justify-space-between mb-3">
                  <span class="sec-hd">Held for upcoming sites</span>
                  <VBtn
                    v-if="auth.can('ipam.edit')" size="small" variant="tonal" color="primary"
                    prepend-icon="ri-add-line" @click="openHold()"
                  >
                    Hold a block
                  </VBtn>
                </div>

                <div v-if="!holds.length" class="text-caption text-medium-emphasis">
                  Nothing held. A block reserved here is taken out of the free pool and
                  never suggested, so space for a site that has not been built cannot be
                  handed to another one.
                </div>

                <div v-for="h in holds" :key="h.id" class="run">
                  <div class="min-w-0">
                    <div class="mono text-body-2 font-weight-medium">
                      {{ h.cidr }}
                    </div>
                    <div class="text-caption text-disabled text-truncate">
                      {{ h.holder || 'Unnamed' }}<template v-if="h.label"> · {{ h.label }}</template>
                    </div>
                    <div v-if="h.planned_for" class="text-caption" :class="h.overdue ? 'text-warning' : 'text-disabled'">
                      {{ h.overdue ? 'Planned ' : 'Planned ' }}{{ h.planned_for }}{{ h.overdue ? ' — date passed' : '' }}
                    </div>
                  </div>
                  <div v-if="auth.can('ipam.edit')" class="d-flex ga-1 flex-shrink-0">
                    <VBtn icon="ri-pencil-line" size="x-small" variant="text" @click="openHold(h.cidr, h)" />
                    <VBtn icon="ri-inbox-unarchive-line" size="x-small" variant="text" title="Release" @click="releaseHold(h)" />
                  </div>
                </div>
              </VCard>

              <VAlert
                v-if="space.summary.conflict" type="warning" variant="tonal"
                density="comfortable" class="mb-4"
              >
                <div class="sec-hd mb-1">
                  {{ space.summary.conflict }} held block{{ space.summary.conflict === 1 ? '' : 's' }} already in use
                </div>
                <div class="text-body-2">
                  Something is live inside a block that is spoken for. Either the hold was
                  written over occupied space, or a site was deployed into it.
                </div>
              </VAlert>

              <VCard class="pa-4 mb-4">
                <div class="sec-hd mb-3">
                  Contiguous free runs
                </div>
                <div v-for="r in space.runs" :key="r.from" class="run">
                  <div>
                    <div class="mono text-body-2 font-weight-medium">
                      10.200.{{ r.from }}.0/24 – 10.200.{{ r.to }}.0/24
                    </div>
                    <div class="text-caption text-disabled">
                      {{ r.size }} consecutive block{{ r.size === 1 ? '' : 's' }}
                    </div>
                  </div>
                </div>
              </VCard>

              <VAlert v-if="space.summary.suggested" color="primary" variant="tonal" density="comfortable">
                <div class="sec-hd mb-1">
                  Suggested next block
                </div>
                <div class="mono text-h6 mb-1">
                  {{ space.summary.suggested }}
                </div>
                <div class="text-caption">
                  The start of the largest untouched run, so a new site can grow into its neighbours later
                  without a renumber.
                </div>
              </VAlert>
            </VCol>
          </VRow>

          <VAlert color="warning" variant="tonal" density="comfortable" class="mt-4">
            Occupancy is read from the wire, so a range nobody documented still counts as taken. The third octet
            does <b>not</b> reliably match the service-centre number, and co-located centres share one LAN — a new
            site's block is a decision, not a formula.
          </VAlert>
        </template>
        <VCard v-else class="pa-8 text-center text-medium-emphasis">
          <VProgressCircular indeterminate size="22" class="me-2" /> Reading the address space…
        </VCard>
      </VWindowItem>
    </VWindow>

    <!-- range detail: right-side drawer, the house pattern -->
    <VNavigationDrawer v-model="detailOpen" temporary location="end" width="1240" class="nodus-drawer">
      <VCard flat class="d-flex flex-column" style="block-size: 100%">
        <div class="pa-5 pb-4 border-b">
          <div class="d-flex align-start justify-space-between">
            <div>
              <div class="sec-hd mb-1">
                Range detail
              </div>
              <div class="d-flex align-center ga-3">
                <span class="mono text-h5">{{ detailCidr }}</span>
                <VChip
                  :color="detailIsPublic ? 'warning' : 'secondary'" size="small"
                  variant="tonal" label
                >
                  {{ detailIsPublic ? 'Public range' : 'Private range' }}
                </VChip>
              </div>
              <div class="text-caption text-medium-emphasis mt-1">
                {{ detailSite }}
              </div>
            </div>
            <VBtn icon="ri-close-line" variant="text" size="small" @click="detailOpen = false" />
          </div>
        </div>

        <div class="pa-5 flex-grow-1 overflow-auto">
          <VProgressLinear v-if="detailLoading" indeterminate class="mb-4" />

          <div class="d-flex ga-2 mb-4 flex-wrap">
            <VChip size="small" variant="tonal">
              {{ detailSummary.usable ?? 0 }} usable
            </VChip>
            <!-- How full the range is = what is accounted for. Never usable-minus-free:
                 that spends the unidentified addresses as though they were hosts. -->
            <VChip size="small" variant="tonal">
              {{ detailSummary.confirmed ?? 0 }} in use
            </VChip>
            <VChip size="small" color="primary" variant="tonal">
              {{ detailSummary.assigned ?? 0 }} assigned
            </VChip>
            <VChip size="small" color="info" variant="tonal">
              {{ detailSummary.discovered ?? 0 }} discovered
            </VChip>
            <VChip v-if="detailSummary.unverified" size="small" color="secondary" variant="tonal">
              {{ detailSummary.unverified }} unidentified · not counted as used
            </VChip>
            <VChip v-if="detailSummary.conflict" size="small" color="error" variant="tonal">
              {{ detailSummary.conflict }} conflict
            </VChip>
            <VChip size="small" color="success" variant="tonal">
              {{ detailSummary.free ?? 0 }} free<template v-if="detailSummary.unverified">, up to {{ detailSummary.free_max ?? 0 }}</template>
            </VChip>
            <VChip v-if="detailSummary.reserved" size="small" color="warning" variant="tonal">
              {{ detailSummary.reserved }} recorded by hand
            </VChip>
            <VChip v-if="detailSummary.stale" size="small" color="warning" variant="tonal">
              {{ detailSummary.stale }} seen before, not now
            </VChip>
          </div>

          <div class="list-pills mb-3">
            <button
              v-for="f in ['all', 'free', 'assigned', 'reserved', 'discovered', 'unverified', 'conflict']" :key="f"
              class="list-pill" :class="{ 'list-pill--on': detailFilter === f }" @click="detailFilter = f as any"
            >
              {{ f.charAt(0).toUpperCase() + f.slice(1) }}
            </button>
          </div>

          <VTable density="compact" class="addr-table nx-rows">
            <thead>
              <tr>
                <th style="width: 210px">
                  Address
                </th>
                <th style="width: 122px">
                  State
                </th>
                <th style="width: 232px">
                  Device / endpoint
                </th>
                <th style="width: 210px">
                  Switch · port
                </th>
                <th style="width: 92px">
                  VLAN
                </th>
                <th>MAC / vendor</th>
                <th style="width: 68px">
                  Seen
                </th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="r in detailVisible" :key="r.ip">
                <td class="mono">
                  <CopyBtn :text="r.ip" :label="r.ip" /><span v-if="r.prefix_len" class="text-disabled">/{{ r.prefix_len }}</span>
                </td>
                <td>
                  <VChip size="x-small" :color="stateColor(r.state)" variant="tonal" label>
                    {{ r.state }}
                  </VChip>
                </td>
                <td>
                  <template v-if="r.device_name">
                    <div class="font-weight-medium">
                      {{ r.device_name }}
                    </div>
                    <div v-if="r.device_role || r.interface" class="text-caption text-disabled">
                      {{ [r.device_role, r.interface].filter(Boolean).join(' · ') }}
                    </div>
                  </template>
                  <template v-else-if="r.hostname || r.endpoint_kind">
                    <div class="d-flex align-center ga-2">
                      <VIcon v-if="r.endpoint_kind" :icon="kindIcon(r.endpoint_kind)" size="15" class="text-medium-emphasis" />
                      <span class="font-weight-medium">{{ r.hostname || kindLabel(r.endpoint_kind) }}</span>
                    </div>
                    <div class="text-caption text-disabled">
                      <span v-if="r.extension">Ext {{ r.extension }}</span>
                      <span v-if="r.extension && r.endpoint_model"> · </span>
                      <span v-if="r.endpoint_model">{{ r.endpoint_model }}</span>
                    </div>
                  </template>
                  <span v-else-if="r.also_on" class="text-medium-emphasis">
                    Answered by {{ r.also_on }}
                  </span>
                  <template v-else-if="r.state === 'reserved'">
                    <div class="font-weight-medium">
                      {{ r.reservation?.label || 'Recorded' }}
                    </div>
                    <div class="text-caption text-disabled">
                      {{ r.reservation?.purpose }}
                    </div>
                  </template>
                  <span v-else-if="r.state === 'free'" class="d-flex align-center ga-2">
                    <span class="text-success">Available</span>
                    <VBtn size="x-small" variant="text" color="primary" @click.stop="openReserve(r.ip)">
                      Record
                    </VBtn>
                  </span>
                  <template v-else-if="r.state === 'unverified'">
                    <div class="text-medium-emphasis">Unverified</div>
                    <div class="text-caption text-disabled">
                      One MAC answers for {{ r.unverified_count }} addresses here
                    </div>
                  </template>
                  <span v-else class="text-medium-emphasis">Unidentified host</span>
                  <!-- The gateway keeps a mapping long after it last confirmed it.
                       `show arp` prints STALE on those lines; so do we. -->
                  <div
                    v-if="r.neighbour_state?.length && !r.confirmed_now"
                    class="text-caption text-disabled"
                  >
                    gateway says {{ r.neighbour_state.join(', ') }} — cached, not confirmed now
                  </div>
                </td>
                <td>
                  <!-- The forwarding table was walked and no longer holds this MAC.
                       That is not "unconfirmed", it is gone: lead with the absence and
                       leave the old port as history underneath it. -->
                  <template v-if="r.switch && r.switch_absent_since">
                    <div class="text-caption text-warning">
                      Not on a port here
                    </div>
                    <div class="mono text-caption text-disabled">
                      was {{ r.switch }} · {{ r.switch_port || '—' }}, left {{ ago(r.switch_absent_since) }} ago
                    </div>
                  </template>
                  <template v-else-if="r.switch">
                    <div class="text-caption" :class="r.switch_stale ? 'text-disabled' : ''">
                      {{ r.switch }}
                    </div>
                    <div class="mono text-caption" :class="r.switch_stale ? 'text-disabled' : 'text-medium-emphasis'">
                      {{ r.switch_port || '—' }}
                    </div>
                    <!-- The switch stopped confirming this MAC on that port, so the
                         port is history. Say so — an unqualified port name reads as
                         "it is plugged in there right now". -->
                    <div v-if="r.switch_stale" class="text-caption text-warning">
                      {{ r.switch_port_down ? 'port down' : 'last seen' }} {{ ago(r.switch_seen_at) }}
                    </div>
                  </template>
                  <!-- Seen on a switch, but at a DIFFERENT site. That is not this
                       site's port and must never be printed as one. -->
                  <template v-else-if="r.seen_elsewhere">
                    <div class="text-caption text-warning">
                      Not on a switch here
                    </div>
                    <div class="mono text-caption text-disabled">
                      last seen {{ r.seen_elsewhere.device }} · {{ r.seen_elsewhere.port || '—' }} {{ ago(r.seen_elsewhere.last_seen_at) }} ago
                    </div>
                  </template>
                  <!-- No switch port. Say WHERE the gateway saw it instead of leaving
                       a dash that reads as "unknown device somewhere in the building". -->
                  <template v-else-if="r.learned_on?.length">
                    <div class="text-caption" :class="r.wan_side ? 'text-warning' : 'text-medium-emphasis'">
                      {{ r.wan_side ? 'Upstream — WAN side' : 'Gateway ARP only' }}
                    </div>
                    <div class="mono text-caption text-disabled">
                      {{ r.learned_by?.join(', ') }} · {{ r.learned_on.join(', ') }}
                    </div>
                  </template>
                  <span v-else class="text-disabled">—</span>
                </td>
                <td class="text-caption">
                  {{ r.vlan || '—' }}
                </td>
                <td>
                  <div class="mono text-caption">
                    <!-- One MAC copies on click. A conflict row holds several and is
                         left as plain text: copying a comma-joined list into a switch
                         command gives nobody anything. -->
                    <CopyBtn v-if="r.mac && !r.mac.includes(',')" :text="r.mac" :label="r.mac" />
                    <template v-else>{{ r.mac || '—' }}</template>
                  </div>
                  <div v-if="r.vendor" class="text-caption text-disabled">
                    {{ r.vendor }}
                  </div>
                </td>
                <td class="mono text-caption" :class="r.stale ? 'text-warning' : 'text-disabled'">
                  {{ ago(r.last_seen_at) }}
                </td>
              </tr>
              <tr v-if="!detailLoading && !detailVisible.length">
                <td colspan="7" class="text-center text-medium-emphasis py-6">
                  Nothing in this range yet.
                </td>
              </tr>
            </tbody>
          </VTable>
        </div>
      </VCard>
    </VNavigationDrawer>

    <!-- Recording an address: a right-side drawer, never a centered modal. -->
    <VNavigationDrawer v-model="resOpen" temporary location="end" width="460" class="nodus-drawer">
      <VCard flat class="d-flex flex-column" style="block-size: 100%">
        <div class="pa-5 pb-4 border-b d-flex align-start justify-space-between">
          <div>
            <div class="sec-hd mb-1">
              Record an address
            </div>
            <div class="text-body-2 text-medium-emphasis">
              For allocations no protocol reports — NAT pools, VIPs, anything held back.
            </div>
          </div>
          <VBtn icon="ri-close-line" variant="text" size="small" @click="resOpen = false" />
        </div>

        <div class="pa-5 flex-grow-1 overflow-auto">
          <VAlert v-if="resError" type="error" variant="tonal" density="compact" class="mb-4">
            {{ resError }}
          </VAlert>

          <VTextField
            v-model="resForm.ip" label="Address" placeholder="131.148.15.220"
            variant="outlined" density="comfortable" class="mb-4 ce-mono"
          />
          <VSelect
            v-model="resForm.purpose" :items="purposes" item-title="title" item-value="value"
            label="What is it used for" variant="outlined" density="comfortable" class="mb-4"
          />
          <VTextField
            v-model="resForm.label" label="Name" placeholder="All Default - EXT_Spectrum"
            variant="outlined" density="comfortable" class="mb-4"
          />
          <VSelect
            v-model="resForm.assignment" :items="[{ title: 'Static', value: 'static' }, { title: 'DHCP', value: 'dhcp' }]"
            item-title="title" item-value="value" label="Assignment"
            variant="outlined" density="comfortable" class="mb-4"
          />
          <VTextarea
            v-model="resForm.note" label="Note" rows="3" variant="outlined" density="comfortable"
            placeholder="Where it is configured, who owns it…"
          />
        </div>

        <div class="pa-4 border-t d-flex justify-end ga-2">
          <VBtn variant="tonal" @click="resOpen = false">
            Cancel
          </VBtn>
          <VBtn color="primary" :loading="resSaving" :disabled="!resForm.ip" @click="saveReservation">
            Record address
          </VBtn>
        </div>
      </VCard>
    </VNavigationDrawer>

    <!-- Correct a subnet mask. Everything else on this page is observed; this is the
         one value that has to be written down, because ARP never reports a mask. -->
    <VNavigationDrawer v-model="holdOpen" temporary location="end" width="460" class="nodus-drawer">
      <VCard flat class="d-flex flex-column" style="block-size: 100%">
        <div class="pa-5 pb-4 border-b d-flex align-start justify-space-between">
          <div>
            <div class="sec-hd mb-1">
              {{ holdEditingId ? 'Edit the hold' : 'Hold a block' }}
            </div>
            <div class="text-body-2 text-medium-emphasis">
              Claim a subnet for a location that has not been built. It leaves the free
              pool immediately and is never suggested.
            </div>
          </div>
          <VBtn icon="ri-close-line" variant="text" size="small" @click="holdOpen = false" />
        </div>

        <div class="pa-5 flex-grow-1 overflow-auto">
          <VAlert v-if="holdError" type="error" variant="tonal" density="compact" class="mb-4">
            {{ holdError }}
          </VAlert>

          <VTextField
            v-model="holdForm.cidr" label="Network" placeholder="10.200.180.0/24"
            variant="outlined" density="comfortable" class="mb-1 ce-mono"
            hint="The whole block, not an address inside it." persistent-hint
          />
          <div class="text-caption text-medium-emphasis mb-4 mt-2">
            <template v-if="holdUsable !== null">
              {{ holdUsable.toLocaleString() }} usable addresses held.
            </template>
            <template v-else>
              A subnet needs at least two usable addresses — record a single address as a reservation instead.
            </template>
          </div>

          <VTextField
            v-model="holdForm.site_label" label="Site" placeholder="SC220 Ocala FL"
            variant="outlined" density="comfortable" class="mb-1"
            hint="What the location will be called. The site record comes later." persistent-hint
          />
          <div class="mb-4" />

          <VTextField
            v-model="holdForm.label" label="Purpose" placeholder="Service centre LAN"
            variant="outlined" density="comfortable" class="mb-4"
          />
          <VTextField
            v-model="holdForm.planned_for" type="date" label="Planned go-live"
            variant="outlined" density="comfortable" class="mb-1"
            hint="Optional. A hold whose date has passed is flagged so it gets reviewed." persistent-hint
          />
          <div class="mb-4" />

          <VTextarea
            v-model="holdForm.note" label="Note" rows="3" variant="outlined" density="comfortable"
            placeholder="Who requested it, which project, what it depends on…"
          />
        </div>

        <div class="pa-4 border-t d-flex justify-end ga-2">
          <VBtn variant="tonal" @click="holdOpen = false">
            Cancel
          </VBtn>
          <VBtn
            color="primary" :loading="holdSaving"
            :disabled="holdUsable === null || !holdForm.site_label.trim()"
            @click="saveHold"
          >
            {{ holdEditingId ? 'Save' : 'Hold block' }}
          </VBtn>
        </div>
      </VCard>
    </VNavigationDrawer>

    <VNavigationDrawer v-model="maskOpen" temporary location="end" width="460" class="nodus-drawer">
      <VCard flat class="d-flex flex-column" style="block-size: 100%">
        <div class="pa-5 pb-4 border-b d-flex align-start justify-space-between">
          <div>
            <div class="sec-hd mb-1">
              Correct the subnet
            </div>
            <div class="text-body-2 text-medium-emphasis">
              Ranges are grouped as /24 because ARP reports who answered, never the mask. Set the real one here.
            </div>
          </div>
          <VBtn icon="ri-close-line" variant="text" size="small" @click="maskOpen = false" />
        </div>

        <div class="pa-5 flex-grow-1 overflow-auto">
          <VAlert v-if="maskError" type="error" variant="tonal" density="compact" class="mb-4">
            {{ maskError }}
          </VAlert>

          <div class="mask-observed mb-4">
            <span class="text-caption text-medium-emphasis">Currently grouped as</span>
            <span class="mono">{{ maskForm.observed }}</span>
          </div>

          <VTextField
            v-model="maskForm.cidr" label="Network" placeholder="10.11.0.0/23"
            variant="outlined" density="comfortable" class="mb-1 ce-mono"
            hint="Write the network address and its real length." persistent-hint
          />
          <div class="text-caption text-medium-emphasis mb-4 mt-2">
            <template v-if="maskUsable !== null">
              {{ maskUsable.toLocaleString() }} usable addresses. Every address inside this network groups as one range.
            </template>
            <template v-else>
              A subnet needs at least two usable addresses — record a single address as a reservation instead.
            </template>
          </div>

          <VTextField
            v-model="maskForm.label" label="Name" placeholder="Orlando HQ user LAN"
            variant="outlined" density="comfortable" class="mb-4"
          />
          <VTextarea
            v-model="maskForm.note" label="Note" rows="3" variant="outlined" density="comfortable"
            placeholder="Where the mask is configured, who confirmed it…"
          />
        </div>

        <div class="pa-4 border-t d-flex justify-end ga-2">
          <VBtn v-if="maskExistingId" variant="text" color="error" :disabled="maskSaving" @click="removeMask">
            Remove
          </VBtn>
          <VSpacer />
          <VBtn variant="tonal" @click="maskOpen = false">
            Cancel
          </VBtn>
          <VBtn color="primary" :loading="maskSaving" :disabled="maskUsable === null" @click="saveMask">
            {{ maskExistingId ? 'Save' : 'Correct subnet' }}
          </VBtn>
        </div>
      </VCard>
    </VNavigationDrawer>
  </div>
</template>

<style scoped lang="scss">
.rng__edit { justify-self: end; opacity: .55; }
.rng:hover .rng__edit { opacity: 1; }
.mask-observed {
  display: flex; align-items: center; justify-content: space-between; gap: 10px;
  padding: 9px 12px;
  border-inline-start: 3px solid rgba(var(--v-theme-on-surface), 0.3);
  background: rgba(var(--v-theme-on-surface), 0.04);

  .mono { font-size: 13px; }
}
.mono { font-family: 'IBM Plex Mono', ui-monospace, monospace; }

/**
 * A large range enumerates every address, so the detail table is long AND was wider
 * than the drawer — which pushed its horizontal scrollbar to the very bottom of 254
 * rows, where it could not be reached while reading. Fixing the layout and letting
 * long values truncate removes the sideways scroll entirely; the header stays put so
 * the columns remain identifiable however far down you are.
 */
.addr-table {
  :deep(table) {
    inline-size: 100%;
    table-layout: fixed;
  }

  :deep(th) {
    position: sticky;
    z-index: 1;
    background: rgb(var(--v-theme-surface));
    inset-block-start: 0;
  }

  :deep(td) {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  /* The state chip is a fixed word, not free text — "assigned" was losing its last
     letter to the column's ellipsis. It gets the room it needs and never truncates. */
  :deep(td:nth-child(2)) {
    overflow: visible;
  }

  :deep(td:nth-child(2) .v-chip) {
    overflow: visible;
  }

  :deep(td:nth-child(2) .v-chip__content) {
    overflow: visible;
    text-overflow: clip;
  }

  // The address is the reason the row exists — it is never allowed to truncate.
  // It must NOT overflow either: letting it spill put a chip on top of the next
  // column. The column is simply wide enough for an address and its prefix.
  :deep(td:first-child) {
    overflow: hidden;
    white-space: nowrap;
  }

  // The device and interface names are the ones that overflow; let them wrap to a
  // second line rather than truncating an identifier someone needs to read in full.
  :deep(td:nth-child(3)),
  :deep(td:nth-child(4)),
  :deep(td:nth-child(6)) {
    white-space: normal;
    word-break: break-word;
  }
}

.sec-hd {
  color: rgba(var(--v-theme-on-surface), .55);
  font-size: .62rem;
  font-weight: 600;
  letter-spacing: .1em;
  text-transform: uppercase;
}

.stat-strip {
  display: grid;
  overflow: hidden;
  border: 1px solid rgba(var(--v-theme-on-surface), .1);
  border-radius: 8px;
  background: rgba(var(--v-theme-on-surface), .1);
  gap: 1px;
  grid-template-columns: repeat(auto-fit, minmax(130px, 1fr));
}
.stat { background: rgb(var(--v-theme-surface)); padding: 13px 16px; }
.stat__v { font-size: 20px; font-weight: 600; }
.stat__k {
  color: rgba(var(--v-theme-on-surface), .55);
  font-size: .62rem;
  font-weight: 600;
  letter-spacing: .1em;
  margin-block-start: 2px;
  text-transform: uppercase;
}

.grp {
  display: flex;
  align-items: center;
  border-block-end: 1px solid rgba(var(--v-theme-on-surface), .07);
  border-inline-start: 3px solid transparent;
  background: rgba(var(--v-theme-on-surface), .022);
  cursor: pointer;
  font: inherit;
  gap: 9px;
  inline-size: 100%;
  padding: 11px 16px;
}

.rng {
  display: grid;
  align-items: center;
  border-block-end: 1px solid rgba(var(--v-theme-on-surface), .055);
  cursor: pointer;
  gap: 14px;
  /* Last column is the mask-correction button; it holds its width whether or not the
     button is rendered, so admin and viewer rows stay on the same grid. */
  grid-template-columns: 210px 62px 1fr 240px 110px 28px;
  padding-block: 10px;
  padding-inline: 16px 16px;

  &:hover { background: rgba(var(--v-theme-on-surface), .03); }
  &--flat { grid-template-columns: 210px 62px 1fr 240px 110px 28px; }
}
.rng__net { padding-inline-start: 34px; font-size: 12.5px; font-weight: 500; }
.rng--flat .rng__net { padding-inline-start: 0; }
.rng__state { text-align: end; }

.bar {
  display: flex;
  overflow: hidden;
  border-radius: 999px;
  background: rgba(var(--v-theme-on-surface), .09);
  block-size: 6px;
}

.grid16 { display: grid; gap: 4px; grid-template-columns: repeat(16, 1fr); }
.blk {
  display: grid;
  border-radius: 3px;
  aspect-ratio: 1;
  font-family: 'IBM Plex Mono', monospace;
  font-size: 8.5px;
  font-weight: 600;
  place-items: center;

  &--used { background: rgb(var(--v-theme-primary)); color: #fff; }
  &--busy { background: rgb(var(--v-theme-warning)); color: #5c4208; }
  &--free { background: rgba(var(--v-theme-on-surface), .11); color: rgba(var(--v-theme-on-surface), .45); }
  &--reserved {
    background: repeating-linear-gradient(45deg, rgba(var(--v-theme-on-surface), .22) 0 3px, rgba(var(--v-theme-on-surface), .06) 3px 6px);
    color: rgba(var(--v-theme-on-surface), .5);
  }
  // Held for a site that does not exist yet: clearly spoken for, clearly not live.
  &--planned {
    border: 1px dashed rgb(var(--v-theme-primary));
    background: rgba(var(--v-theme-primary), .16);
    color: rgb(var(--v-theme-primary));
  }
  // Held AND occupied. Never shown as a tidy hold — that is the collision.
  &--conflict {
    background: rgb(var(--v-theme-error));
    color: #fff;
  }
  &--used, &--busy, &--planned, &--conflict { cursor: pointer; }
  &--free { cursor: pointer; }
}

.sw { display: inline-block; border-radius: 2px; block-size: 8px; inline-size: 8px; margin-inline-end: 5px; }
.sw--free { background: rgba(var(--v-theme-on-surface), .14); }
.sw--res { background: repeating-linear-gradient(45deg, rgba(var(--v-theme-on-surface), .3) 0 2px, transparent 2px 4px); }
.sw--planned { border: 1px dashed rgb(var(--v-theme-primary)); background: rgba(var(--v-theme-primary), .16); }
.sw--conflict { background: rgb(var(--v-theme-error)); }
.min-w-0 { min-inline-size: 0; }

.run {
  display: flex;
  align-items: center;
  border-block-end: 1px solid rgba(var(--v-theme-on-surface), .07);
  justify-content: space-between;
  padding-block: 9px;

  &:last-child { border-block-end: 0; }
}
.border-b { border-block-end: 1px solid rgba(var(--v-theme-on-surface), .1); }
.border-t { border-block-start: 1px solid rgba(var(--v-theme-on-surface), .1); }

/* Next-generation look: labels and column heads in sentence case. */
.sec-hd,
.stat__k { text-transform: none; letter-spacing: 0; font-size: 12px; font-weight: 500; }
</style>
