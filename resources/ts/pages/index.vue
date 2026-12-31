<script setup lang="ts">
import L from 'leaflet'
import 'leaflet/dist/leaflet.css'
import { useTheme } from 'vuetify'
import { api } from '@/composables/useApi'
import { apiErrorMessage } from '@/composables/useApiError'
import { useAlertsStore } from '@/stores/alerts'
import { useAuthStore } from '@/stores/auth'
import type { AlertAction, DashboardAlert, DashboardSiteHealth, LumenStatus } from '@/types/models'

definePage({ meta: { layout: 'default' } })

// The NOC view: the map is the page, everything else floats over it. It reads the
// same shared poll as the header bell and the classic dashboard, so the three can
// never show different counts.
const store = useAlertsStore()
const auth = useAuthStore()
const theme = useTheme()
const isDark = computed(() => theme.global.current.value.dark)

interface Insights {
  trend_24h: number[]
  raised_24h: number
  resolved_24h: number
  mttr_minutes: number | null
  anomalies_open: number
  alerting?: { can_notify: boolean; warning: string | null }
}
interface WatchRow {
  key: string
  site: string | null
  site_id?: number | null
  entity: string
  flagged?: boolean
  lumen_status?: LumenStatus | null
  reasons: { kind: string; text: string; at: string | null }[]
  route: string
  next: string
  waiting_on: 'us' | 'lumen'
}

const insights = ref<Insights | null>(null)
const watchRows = ref<WatchRow[]>([])

async function loadSide() {
  const [i, w] = await Promise.all([
    api<Insights>('/api/dashboard/insights').catch(() => null),
    api<{ data: WatchRow[] }>('/api/watchlist').catch(() => null),
  ])

  if (i)
    insights.value = i
  if (w)
    watchRows.value = w.data ?? []
}

// ---- figures -------------------------------------------------------------
const sites = computed(() => store.sites)
const counts = computed(() => store.counts)

const siteSplit = computed(() => {
  const total = sites.value.length
  const impacted = sites.value.filter(s => s.health === 'critical').length
  const maintenance = sites.value.filter(s => s.health === 'maintenance').length

  return { total, impacted, maintenance, healthy: Math.max(0, total - impacted - maintenance) }
})

const healthPct = computed(() => {
  const s = siteSplit.value
  if (!s.total)
    return null

  // Never round an outage away: one site down out of 132 must not read 100%.
  const pct = ((s.total - s.impacted) / s.total) * 100

  return s.impacted ? Math.min(99, Math.floor(pct)) : 100
})

const openCount = computed(() => counts.value?.active_incidents ?? store.alerts.length)

interface Seg { label: string; value: number; tone: 'good' | 'bad' | 'warn' | 'mute' }
interface StatusRow { name: string; headline: string; of: string; segs: Seg[] }

const statusRows = computed<StatusRow[]>(() => {
  const c = counts.value
  const s = siteSplit.value

  const rows: StatusRow[] = [{
    name: 'Sites',
    headline: String(s.healthy),
    of: `of ${s.total} healthy`,
    segs: [
      { label: 'Healthy', value: s.healthy, tone: 'good' },
      { label: 'Impacted', value: s.impacted, tone: 'bad' },
      { label: 'Maintenance', value: s.maintenance, tone: 'mute' },
    ],
  }]

  if (!c)
    return rows

  // Whatever the poll has not measured is shown as its own grey part. Leaving it out
  // would stretch the red or the green over circuits and devices nobody has checked.
  const extra = c as Record<string, number | undefined>
  if (c.circuits_total !== undefined) {
    const up = c.circuits_up ?? 0
    const maint = extra.circuits_maintenance ?? 0
    const unmeasured = Math.max(0, c.circuits_total - up - c.circuits_down - maint)

    rows.push({
      name: 'Circuits',
      headline: String(up),
      of: `of ${c.circuits_total} up`,
      segs: [
        { label: 'Up', value: up, tone: 'good' },
        { label: 'Down', value: c.circuits_down, tone: 'bad' },
        { label: 'Maintenance', value: maint, tone: 'mute' },
        { label: 'Not measured', value: unmeasured, tone: 'mute' },
      ],
    })
  }
  if (c.devices_reachable !== undefined) {
    // "Not reachable" is what the poll says. It is not the same as an alarm: a device
    // under maintenance or with monitoring off is unreachable on purpose. Grey, never
    // red: only an alarm says a device is down, and those are in the list.
    const unmeasured = c.devices_unmeasured ?? 0
    const other = Math.max(0, c.devices - c.devices_reachable - unmeasured)

    rows.push({
      name: 'Devices',
      headline: String(c.devices_reachable),
      of: `of ${c.devices} reachable`,
      segs: [
        { label: 'Reachable', value: c.devices_reachable, tone: 'good' },
        { label: 'Not reachable', value: other, tone: 'mute' },
        { label: 'Not measured', value: unmeasured, tone: 'mute' },
      ],
    })
  }
  const tunnels = extra.tunnels_total
  if (tunnels) {
    const up = Math.max(0, tunnels - c.tunnels_down - c.tunnels_degraded)

    rows.push({
      name: 'Tunnels',
      headline: String(up),
      of: `of ${tunnels} up`,
      segs: [
        { label: 'Up', value: up, tone: 'good' },
        { label: 'Degraded', value: c.tunnels_degraded, tone: 'warn' },
        { label: 'Down', value: c.tunnels_down, tone: 'bad' },
      ],
    })
  }

  return rows
})

function segStyle(seg: Seg, row: StatusRow) {
  const total = row.segs.reduce((n, s) => n + s.value, 0) || 1

  // A segment that exists is always visible, however small its share.
  return { flex: `${Math.max(seg.value / total, 0.012)} 1 0` }
}

const trend = computed(() => {
  const t = insights.value?.trend_24h ?? []
  const max = Math.max(1, ...t)

  return t.map((v, i) => ({ v, h: Math.max(4, Math.round((v / max) * 100)), now: i === t.length - 1 }))
})

const trendPeak = computed(() => Math.max(0, ...(insights.value?.trend_24h ?? [])))

// ---- incident panel ------------------------------------------------------
type Tab = 'active' | 'watch' | 'endpoints' | 'poe' | 'contracts' | 'resolved'
const tab = ref<Tab>('active')

const now = ref(Date.now())
let clock: ReturnType<typeof setInterval> | null = null

function age(iso: string): string {
  const mins = Math.max(0, Math.floor((now.value - new Date(iso).getTime()) / 60000))
  if (mins < 60)
    return `${mins}m`
  const h = Math.floor(mins / 60)
  if (h < 48)
    return `${h}h ${mins % 60}m`

  return `${Math.floor(h / 24)}d ${h % 24}h`
}
function clockTime(iso: string): string {
  return new Date(iso).toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit', hour12: false, timeZone: 'America/New_York' })
}

// When an incident began: the time today, the date once it is older than a day.
function startLabel(iso: string): string {
  if (now.value - new Date(iso).getTime() < 86400000)
    return clockTime(iso)

  return new Date(iso).toLocaleDateString('en-US', { month: 'short', day: 'numeric', timeZone: 'America/New_York' })
}
function minutes(n: number | null): string {
  if (n === null)
    return ''
  if (n < 60)
    return `${n}m`

  return `${Math.floor(n / 60)}h ${n % 60}m`
}

const active = computed(() => [...store.alerts].sort((a, b) => {
  const sev = (x: DashboardAlert) => (x.in_maintenance ? 2 : x.severity === 'critical' ? 0 : 1)

  return sev(a) - sev(b) || new Date(a.started_at).getTime() - new Date(b.started_at).getTime()
}))

// How long each incident has been open, against the oldest one on the board.
const oldestMs = computed(() => Math.max(1, ...active.value.map(a => now.value - new Date(a.started_at).getTime())))
function ageShare(a: DashboardAlert): string {
  const share = (now.value - new Date(a.started_at).getTime()) / oldestMs.value

  return `${Math.max(6, Math.min(100, Math.round(share * 100)))}%`
}
function alertTone(a: DashboardAlert): 'bad' | 'warn' | 'mute' {
  if (a.in_maintenance)
    return 'mute'

  return a.severity === 'critical' ? 'bad' : 'warn'
}
function alertState(a: DashboardAlert): string {
  if (a.in_maintenance)
    return 'Maintenance'

  return a.severity === 'critical' ? 'Down' : 'Degraded'
}
function alertRoute(a: DashboardAlert): string {
  if (a.circuit_id && a.circuit_code)
    return `/circuits?q=${encodeURIComponent(a.circuit_code)}`
  if (a.device_id)
    return `/devices/${a.device_id}`

  return '/alarms'
}

// The line under the site name: what is wrong, then what it is wrong with.
function rowWhat(a: DashboardAlert): string {
  const heading = a.site_name ?? a.device_name ?? a.title
  const parts: string[] = []
  if (a.subtitle)
    parts.push(a.subtitle)
  if (a.title !== heading)
    parts.push(a.title)
  if (a.isp_name && !a.title.includes(a.isp_name))
    parts.push(a.isp_name)

  return parts.join(' · ') || a.title
}

// ---- one incident, opened in place ---------------------------------------
const openKey = ref<string | null>(null)
const confirmClear = ref(false)
const busy = ref(false)
const actionError = ref('')

function toggleIncident(a: DashboardAlert) {
  openKey.value = openKey.value === a.key ? null : a.key
  confirmClear.value = false
  actionError.value = ''
  if (openKey.value)
    selectSite(a.site_id)
}

function facts(a: DashboardAlert): { label: string; value: string }[] {
  const rows: { label: string; value: string | null | undefined }[] = [
    { label: 'Device', value: a.device_name },
    { label: 'ISP', value: a.isp_name },
    { label: 'Circuit', value: a.circuit_code },
    { label: 'Packet loss', value: a.loss_pct ? `${a.loss_pct}%` : null },
    { label: 'ISP ticket', value: a.isp_ticket },
    { label: 'Ticket', value: a.ticket_number },
    { label: 'Earlier ticket', value: a.previous_ticket_number },
    { label: 'Acknowledged', value: a.acknowledged_at ? `${clockTime(a.acknowledged_at)}${a.acknowledged_by ? ` by ${a.acknowledged_by}` : ''}` : null },
  ]

  return rows.filter((r): r is { label: string; value: string } => !!r.value)
}

async function runAction(act?: AlertAction | null) {
  if (!act || busy.value)
    return
  busy.value = true
  actionError.value = ''
  try {
    await api(act.url, { method: 'POST', body: act.body ?? {} })
    confirmClear.value = false
    await store.refresh()
  }
  catch (e) {
    actionError.value = apiErrorMessage(e, 'That did not go through. Try again.')
  }
  finally {
    busy.value = false
  }
}

const resolved = computed(() => store.resolved?.rows ?? [])
const resolvedCount = computed(() => store.resolved?.count ?? 0)

const contracts = computed(() => store.contracts ?? [])

// Unauthorized devices on the network, and arrivals since a site was baselined.
interface EndpointAlertRow { id: number, site_name: string | null, mac: string, kind: 'unauthorized' | 'new' | 'hotspot', vendor: string | null, ip: string | null, device_name: string | null, interface_name: string | null, vlan: string | null }
const endpointAlerts = ref<EndpointAlertRow[]>([])
const endpointAlertCount = ref(0)
async function loadEndpointAlerts() {
  try {
    const r = await api<{ unauthorized: number, new: number, hotspot?: number, data: EndpointAlertRow[] }>('/api/endpoint-watch/alerts')
    endpointAlerts.value = r.data
    endpointAlertCount.value = r.unauthorized + r.new + (r.hotspot ?? 0)
    if (!r.data.length && tab.value === 'endpoints')
      tab.value = 'active'
  }
  catch { /* the dashboard still stands without this list */ }
}
// Switches with a PoE alarm, or an access point or phone the switch is not powering.
interface PoeIssueRow { device_id: number, device_name: string, site_name: string | null, worst: string, tone: string, findings: { kind: string, port: string | null, text: string }[] }
const poeIssues = ref<PoeIssueRow[]>([])
const poeState: Record<string, string> = { injection: 'Power fed into the switch', dead: 'Not delivering power', switch_alarm: 'Switch PoE alarm', two_sources: 'PoE on a switch link', external_power: 'AP or phone not powered by this switch' }
async function loadPoeIssues() {
  try {
    poeIssues.value = (await api<{ devices: PoeIssueRow[] }>('/api/poe/issues')).devices.filter(d => d.worst !== 'port_fault')
    if (!poeIssues.value.length && tab.value === 'poe')
      tab.value = 'active'
  }
  catch { /* the dashboard still stands without this list */ }
}
let endpointTimer: ReturnType<typeof setInterval> | undefined
onMounted(() => {
  loadEndpointAlerts()
  loadPoeIssues()
  endpointTimer = setInterval(() => { loadEndpointAlerts(); loadPoeIssues() }, 60000)
})
onBeforeUnmount(() => clearInterval(endpointTimer))
watch(contracts, c => {
  if (!c.length && tab.value === 'contracts')
    tab.value = 'active'
})

// Amber = something measured is off. Grey = a person or the carrier is already on it.
const watchTone = (w: WatchRow) => w.reasons.some(r => ['anomaly', 'degraded', 'quality'].includes(r.kind)) ? 'warn' : 'mute'

const tabs = computed(() => [
  { key: 'active' as Tab, label: 'Active', n: active.value.length },
  { key: 'watch' as Tab, label: 'Watch', n: watchRows.value.length },

  // Only while a device that should not be there, or a new one, is on the network.
  ...(endpointAlerts.value.length ? [{ key: 'endpoints' as Tab, label: 'Devices', n: endpointAlertCount.value }] : []),

  // Only while a switch has a PoE alarm or an access point or phone it is not powering.
  ...(poeIssues.value.length ? [{ key: 'poe' as Tab, label: 'PoE', n: poeIssues.value.length }] : []),

  // Contracts are paperwork, not an outage: the tab only exists while one is close to its end.
  ...(contracts.value.length ? [{ key: 'contracts' as Tab, label: 'Contracts', n: contracts.value.length }] : []),
  { key: 'resolved' as Tab, label: 'Resolved', n: resolvedCount.value },
])

// ---- map -----------------------------------------------------------------
const mapEl = ref<HTMLDivElement | null>(null)
const top = ref(56)
let map: L.Map | null = null
let tiles: L.TileLayer | null = null
let layer: L.LayerGroup | null = null
const pins = new Map<number, L.Marker>()
const selected = ref<DashboardSiteHealth | null>(null)
const tileVersion = ref('')
let fitted = false

// From this zoom in, street tiles replace the drawn state map.
const DEEP_ZOOM = 9
const deep = ref(false)

async function drawLand() {
  const [{ feature }, atlas] = await Promise.all([
    import('topojson-client'),
    import('us-atlas/states-10m.json'),
  ])

  if (!map)
    return
  const topo = (atlas.default ?? atlas) as unknown as import('topojson-specification').Topology
  const states = feature(topo, topo.objects.states) as GeoJSON.FeatureCollection

  map.createPane('noc-land').style.zIndex = '250'
  L.geoJSON(states, { pane: 'noc-land', interactive: false, style: () => ({ className: 'noc-state-shape' }) }).addTo(map)
}

// Admins set the street-tile key from the map (see BasemapSettings). Tiles are cached
// per key, so after a change the version is read again and the layer re-requested.
const basemapOpen = ref(false)
async function reloadTiles() {
  try {
    const r = await fetch('/map-tiles/version', { credentials: 'same-origin' })
    if (r.ok)
      tileVersion.value = (await r.json()).v ?? ''
  }
  catch {
    // Keep the tiles already shown.
  }
  tiles?.setUrl(tileUrl())
}

function tileUrl(): string {
  const base = `/map-tiles/${isDark.value ? 'dark' : 'light'}/{z}/{x}/{y}`

  return tileVersion.value ? `${base}?v=${tileVersion.value}` : base
}

// A pin takes the colour of the worst thing open at its site, so it always matches
// the row in the list: red for down, amber for degraded.
function siteTone(site: DashboardSiteHealth): 'good' | 'bad' | 'warn' | 'mute' {
  if (site.health === 'maintenance')
    return 'mute'
  const open = store.alerts.filter(a => a.site_id === site.id && !a.in_maintenance)
  if (open.some(a => a.severity === 'critical'))
    return 'bad'
  if (open.length)
    return 'warn'

  return site.health === 'critical' ? 'bad' : 'good'
}

function pinIcon(site: DashboardSiteHealth): L.DivIcon {
  const tone = siteTone(site)
  const size = tone === 'bad' || tone === 'warn' ? 30 : 14

  return L.divIcon({
    className: '',
    html: `<span class="noc-pin is-${tone}${selected.value?.id === site.id ? ' is-on' : ''}"><i></i></span>`,
    iconSize: [size, size],
    iconAnchor: [size / 2, size / 2],
  })
}

function escapeHtml(s: string): string {
  return s.replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', '\'': '&#39;' }[c] as string))
}

function tipHtml(site: DashboardSiteHealth): string {
  const state = ({ bad: 'Down', warn: 'Degraded', mute: 'Maintenance', good: 'Healthy' })[siteTone(site)]

  return `<b>${escapeHtml(site.name)}</b><span>${state} · ${site.device_count} devices · ${site.circuit_count} circuits</span>`
}

// Room for the floating panels, so no site hides behind one.
function framePadding(): { paddingTopLeft: L.PointExpression; paddingBottomRight: L.PointExpression } {
  const wide = window.innerWidth >= 1180

  return {
    paddingTopLeft: wide ? [400, 40] : [30, 30],
    paddingBottomRight: wide ? [440, 110] : [30, 30],
  }
}

function drawPins() {
  if (!map || !layer)
    return
  const plotted = sites.value.filter(s => s.latitude !== null && s.longitude !== null)
  const seen = new Set<number>()
  for (const site of plotted) {
    seen.add(site.id)

    const existing = pins.get(site.id)
    if (existing) {
      existing.setIcon(pinIcon(site))
      existing.setZIndexOffset(siteTone(site) === 'good' ? 0 : 1000)
      existing.setTooltipContent(tipHtml(site))
      continue
    }

    const m = L.marker([site.latitude as number, site.longitude as number], {
      icon: pinIcon(site),
      zIndexOffset: siteTone(site) === 'good' ? 0 : 1000,
      keyboard: false,
    })

    m.bindTooltip(tipHtml(site), { className: 'noc-tip', direction: 'top', offset: [0, -10], opacity: 1 })
    m.on('click', () => selectSite(site.id))
    m.addTo(layer)
    pins.set(site.id, m)
  }
  for (const [id, m] of pins) {
    if (!seen.has(id)) {
      layer.removeLayer(m)
      pins.delete(id)
    }
  }
  if (!fitted && plotted.length) {
    fitted = true
    fitAll(false)
  }
}

function fitAll(animate = true) {
  if (!map || !pins.size)
    return
  const bounds = L.latLngBounds([...pins.values()].map(m => m.getLatLng()))

  map.fitBounds(bounds, { ...framePadding(), maxZoom: 8, animate })
}

function showAll() {
  fitAll(true)
}

function zoom(step: number) {
  map?.setZoom(map.getZoom() + step)
}

function selectSite(id: number | null | undefined, fly = true) {
  const site = id ? sites.value.find(s => s.id === id) ?? null : null
  const before = selected.value

  selected.value = site
  for (const s of [before, site]) {
    if (s)
      pins.get(s.id)?.setIcon(pinIcon(sites.value.find(x => x.id === s.id) ?? s))
  }
  if (site && fly && map && site.latitude !== null && site.longitude !== null)
    map.flyTo([site.latitude, site.longitude], Math.max(map.getZoom(), 7), { duration: 0.8 })
}

const selectedAlerts = computed(() => selected.value
  ? active.value.filter(a => a.site_id === selected.value!.id)
  : [])

function measureTop() {
  const bars = ['.layout-navbar', '.layout-horizontal-nav']
    .map(q => document.querySelector(q)?.getBoundingClientRect().bottom ?? 0)

  top.value = Math.max(44, ...bars)
}

onMounted(async () => {
  // The view fills the window; the page behind it must not add a second scrollbar.
  document.documentElement.classList.add('noc-open')
  measureTop()
  window.addEventListener('resize', measureTop)
  store.startPolling()
  loadSide()

  // The store polls the alarm feed itself; the slower side figures refresh every 2 minutes.
  let ticks = 0
  clock = setInterval(() => {
    now.value = Date.now()
    if (++ticks % 4 === 0 && !document.hidden)
      loadSide()
  }, 30000)

  try {
    const r = await fetch('/map-tiles/version', { credentials: 'same-origin' })
    if (r.ok)
      tileVersion.value = (await r.json()).v ?? ''
  }
  catch {
    // No token only means an unversioned tile URL; the map still draws.
  }

  await nextTick()
  if (!mapEl.value)
    return

  // Zoom limits are set here on purpose: without them Leaflet takes them from the tile
  // layer, which starts at DEEP_ZOOM, and the overview could never be shown.
  map = L.map(mapEl.value, { zoomControl: false, attributionControl: false, worldCopyJump: true, zoomSnap: 0.25, minZoom: 3, maxZoom: 18 })
    .setView([33.5, -88], 5)

  // Street tiles only once zoomed in to a metro area. The overview is the drawn
  // state map below: no outside fetch, so it is instant on a slow internet path.
  tiles = L.tileLayer(tileUrl(), { minZoom: DEEP_ZOOM, maxZoom: 18 }).addTo(map)
  layer = L.layerGroup().addTo(map)
  map.on('click', () => selectSite(null))
  map.on('zoomend', () => {
    deep.value = (map?.getZoom() ?? 0) >= DEEP_ZOOM
  })
  drawPins()
  drawLand()
})

onBeforeUnmount(() => {
  document.documentElement.classList.remove('noc-open')
  window.removeEventListener('resize', measureTop)
  if (clock)
    clearInterval(clock)
  map?.remove()
  map = null
  pins.clear()
})

watch([sites, () => store.alerts], drawPins)
watch(isDark, () => tiles?.setUrl(tileUrl()))

const updated = computed(() => new Date(now.value).toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit', hour12: false, timeZone: 'America/New_York' }))
</script>

<template>
  <div
    class="noc nx-skin"
    :class="{ 'noc--light': !isDark, 'noc--deep': deep }"
    :style="{ top: `${top}px` }"
  >
    <div
      ref="mapEl"
      class="noc-map"
    />
    <div class="noc-shade" />

    <!-- left: the state of the network -->
    <aside class="noc-col noc-col--left">
      <section class="noc-card noc-hero">
        <header class="noc-card-head">
          <span>Network health</span>
          <span
            class="noc-live"
            :class="{ 'is-stale': store.error }"
          ><i />{{ store.error ? 'Reconnecting' : 'Live' }} · {{ updated }} ET</span>
        </header>
        <div class="noc-hero-figure">
          <span
            class="noc-big"
            :class="{ 'is-bad': siteSplit.impacted > 0 }"
          >{{ healthPct ?? '--' }}<small>%</small></span>
          <span class="noc-hero-sub">
            <b>{{ siteSplit.impacted ? `${siteSplit.impacted} of ${siteSplit.total} sites impacted` : 'Every site is healthy' }}</b>
            <span>{{ openCount }} open {{ openCount === 1 ? 'incident' : 'incidents' }}</span>
          </span>
        </div>
        <div
          v-if="trend.length"
          class="noc-bars"
          :title="`Alarms raised per hour, last 24 hours. Peak ${trendPeak}.`"
        >
          <i
            v-for="(b, i) in trend"
            :key="i"
            :class="{ 'is-now': b.now }"
            :style="{ height: `${b.h}%` }"
          />
        </div>
        <div
          v-if="trend.length"
          class="noc-axis"
        >
          <span>24h ago</span><span>Alarms raised per hour</span><span>Now</span>
        </div>
      </section>

      <section class="noc-card">
        <div
          v-for="row in statusRows"
          :key="row.name"
          class="noc-status"
        >
          <div class="noc-status-top">
            <span class="noc-status-name">{{ row.name }}</span>
            <span class="noc-status-fig"><b>{{ row.headline }}</b> {{ row.of }}</span>
          </div>
          <div class="noc-seg">
            <i
              v-for="seg in row.segs.filter(s => s.value > 0)"
              :key="seg.label"
              :class="`is-${seg.tone}`"
              :style="segStyle(seg, row)"
            />
          </div>
          <div class="noc-seg-legend">
            <span
              v-for="seg in row.segs.filter(s => s.value > 0 && s.tone !== 'good')"
              :key="seg.label"
              :class="`is-${seg.tone}`"
            ><i />{{ seg.value }} {{ seg.label.toLowerCase() }}</span>
          </div>
        </div>
      </section>

      <section
        v-if="insights"
        class="noc-card noc-day"
      >
        <header class="noc-card-head">
          <span>Last 24 hours</span>
        </header>
        <div class="noc-day-grid">
          <div><b>{{ insights.raised_24h }}</b><span>Raised</span></div>
          <div><b>{{ insights.resolved_24h }}</b><span>Resolved</span></div>
          <div><b>{{ insights.mttr_minutes ?? '--' }}<small v-if="insights.mttr_minutes !== null">m</small></b><span>Time to fix</span></div>
        </div>
        <RouterLink
          v-if="insights.anomalies_open"
          to="/anomalies"
          class="noc-link"
        >
          {{ insights.anomalies_open }} metrics off their normal level
          <VIcon
            icon="ri-arrow-right-up-line"
            size="14"
          />
        </RouterLink>
        <p
          v-if="insights.alerting && !insights.alerting.can_notify"
          class="noc-warn"
        >
          <VIcon
            icon="ri-notification-off-line"
            size="14"
          />
          No notification channel is on. Nobody is told when an alarm is raised.
        </p>
      </section>
    </aside>

    <!-- right: what needs a person -->
    <aside class="noc-col noc-col--right">
      <section class="noc-card noc-incidents">
        <div
          class="noc-tabs"
          :class="{ 'noc-tabs--many': tabs.length > 4 }"
          role="tablist"
        >
          <button
            v-for="t in tabs"
            :key="t.key"
            type="button"
            role="tab"
            :aria-selected="tab === t.key"
            :class="{ 'is-on': tab === t.key }"
            @click="tab = t.key"
          >
            {{ t.label }}<em v-if="t.n">{{ t.n }}</em>
          </button>
        </div>

        <div class="noc-list">
          <template v-if="tab === 'active'">
            <div
              v-if="!store.loaded"
              class="noc-empty"
            >
              Loading
            </div>
            <div
              v-else-if="!active.length"
              class="noc-empty noc-empty--clear"
            >
              <span class="noc-clear-ring"><VIcon
                icon="ri-check-line"
                size="26"
              /></span>
              <b>All clear</b>
              <span>No open incidents across {{ siteSplit.total }} sites.</span>
            </div>
            <div
              v-for="a in active"
              :key="a.key"
              class="noc-row"
              :class="[`is-${alertTone(a)}`, { 'is-on': openKey === a.key }]"
            >
              <button
                type="button"
                class="noc-row-head"
                :aria-expanded="openKey === a.key"
                @click="toggleIncident(a)"
              >
                <span class="noc-row-top">
                  <b>{{ a.site_name ?? a.device_name ?? a.title }}</b>
                  <span class="noc-state"><i />{{ alertState(a) }}</span>
                </span>
                <span class="noc-row-what">{{ rowWhat(a) }}</span>
                <span class="noc-age">
                  <span>{{ startLabel(a.started_at) }}</span>
                  <span class="noc-age-line"><i :style="{ width: ageShare(a) }" /></span>
                  <span>{{ age(a.started_at) }}</span>
                </span>
                <span
                  v-if="a.isp_ticket || a.ticket_number || (a.member_count ?? 0) > 1 || a.acknowledged_at"
                  class="noc-row-meta"
                >
                  <span v-if="a.isp_ticket">ISP ticket {{ a.isp_ticket }}</span>
                  <span v-else-if="a.ticket_number">Ticket {{ a.ticket_number }}</span>
                  <span v-if="(a.member_count ?? 0) > 1">{{ a.member_count }} signals</span>
                  <span v-if="a.acknowledged_at">Acknowledged</span>
                </span>
              </button>

              <div
                v-if="openKey === a.key"
                class="noc-detail"
              >
                <p v-if="a.detail">
                  {{ a.detail }}
                </p>
                <dl v-if="facts(a).length">
                  <template
                    v-for="f in facts(a)"
                    :key="f.label"
                  >
                    <dt>{{ f.label }}</dt>
                    <dd>{{ f.value }}</dd>
                  </template>
                </dl>
                <ul v-if="a.members?.length">
                  <li
                    v-for="m in a.members.slice(0, 6)"
                    :key="m.key"
                  >
                    <i :class="m.severity === 'critical' ? 'is-bad' : 'is-warn'" />{{ m.title }}<span v-if="m.subtitle"> · {{ m.subtitle }}</span>
                  </li>
                  <li
                    v-if="a.members.length > 6"
                    class="is-more"
                  >
                    and {{ a.members.length - 6 }} more
                  </li>
                </ul>

                <p
                  v-if="actionError"
                  class="noc-detail-error"
                >
                  {{ actionError }}
                </p>

                <div
                  v-if="confirmClear"
                  class="noc-actions"
                >
                  <span class="noc-actions-ask">Clear this incident?</span>
                  <button
                    type="button"
                    class="is-danger"
                    :disabled="busy"
                    @click="runAction(a.actions?.clear)"
                  >
                    Yes, clear it
                  </button>
                  <button
                    type="button"
                    :disabled="busy"
                    @click="confirmClear = false"
                  >
                    Keep it
                  </button>
                </div>
                <div
                  v-else
                  class="noc-actions"
                >
                  <button
                    v-if="auth.canAct && a.actions?.ack && !a.acknowledged_at"
                    type="button"
                    class="is-main"
                    :disabled="busy"
                    @click="runAction(a.actions.ack)"
                  >
                    Acknowledge
                  </button>
                  <button
                    v-if="auth.canAct && a.actions?.clear"
                    type="button"
                    :disabled="busy"
                    @click="confirmClear = true"
                  >
                    Clear
                  </button>
                  <a
                    v-if="a.support_phone"
                    :href="`tel:${a.support_phone.replace(/[^0-9+]/g, '')}`"
                  >Call ISP</a>
                  <RouterLink :to="alertRoute(a)">
                    Open
                  </RouterLink>
                </div>
              </div>
            </div>
          </template>

          <template v-else-if="tab === 'watch'">
            <div
              v-if="!watchRows.length"
              class="noc-empty"
            >
              Nothing under watch.
            </div>
            <RouterLink
              v-for="w in watchRows"
              :key="w.key"
              :to="w.route"
              class="noc-row"
              :class="`is-${watchTone(w)}`"
            >
              <span class="noc-row-top">
                <b>
                  <VIcon
                    v-if="w.flagged"
                    icon="ri-flag-2-fill"
                    size="13"
                  />
                  {{ w.site ?? w.entity }}
                </b>
                <span class="noc-state noc-state--plain">Waiting on {{ w.waiting_on === 'lumen' ? 'Lumen' : 'us' }}</span>
              </span>
              <span class="noc-row-what">{{ w.entity }}</span>
              <span
                v-for="(r, i) in w.reasons.slice(0, 3)"
                :key="i"
                class="noc-row-why"
                :title="r.text"
              >{{ r.text }}</span>
              <LumenTicketStatus
                v-if="w.lumen_status"
                :s="w.lumen_status"
                dense
              />
              <span class="noc-row-next">{{ w.next }}</span>
            </RouterLink>
          </template>

          <template v-else-if="tab === 'endpoints'">
            <RouterLink
              v-for="e in endpointAlerts"
              :key="e.id"
              to="/endpoint-watch"
              class="noc-row"
              :class="e.kind === 'new' ? 'is-warn' : 'is-bad'"
            >
              <span class="noc-row-top">
                <b>{{ e.site_name ?? 'Unknown site' }}</b>
                <span class="noc-state"><i />{{ e.kind === 'hotspot' ? 'Sharing a connection' : e.kind === 'unauthorized' ? 'Unauthorized' : 'New device' }}</span>
              </span>
              <span class="noc-row-what">{{ e.vendor ?? 'Unknown maker' }} · {{ e.mac }}<template v-if="e.ip"> · {{ e.ip }}</template></span>
              <span class="noc-row-next">{{ e.device_name ?? 'Unknown switch' }} {{ e.interface_name }}<template v-if="e.vlan"> · VLAN {{ e.vlan }}</template></span>
            </RouterLink>
          </template>

          <template v-else-if="tab === 'poe'">
            <RouterLink
              v-for="p in poeIssues"
              :key="p.device_id"
              :to="{ path: `/devices/${p.device_id}`, hash: '#poe' }"
              class="noc-row"
              :class="p.tone === 'error' ? 'is-bad' : 'is-warn'"
            >
              <span class="noc-row-top">
                <b>{{ p.site_name ?? p.device_name }}</b>
                <span class="noc-state"><i />{{ poeState[p.worst] ?? p.worst }}</span>
              </span>
              <span class="noc-row-what">{{ p.device_name }} · {{ p.findings.filter(f => f.kind !== 'port_fault').map(f => f.port).filter(Boolean).join(', ') || 'whole switch' }}</span>
              <span class="noc-row-next">{{ p.findings[0].text }}</span>
            </RouterLink>
          </template>

          <template v-else-if="tab === 'contracts'">
            <RouterLink
              v-for="c in contracts"
              :key="c.id"
              to="/circuits"
              class="noc-row"
              :class="c.status === 'expired' || c.status === 'warning' ? 'is-bad' : 'is-warn'"
            >
              <span class="noc-row-top">
                <b>{{ c.site_name ?? c.circuit_id }}</b>
                <span class="noc-state"><i />{{ c.days_to_expiry != null && c.days_to_expiry < 0 ? 'Expired' : `${c.days_to_expiry} days left` }}</span>
              </span>
              <span class="noc-row-what">{{ c.isp_name ?? 'No ISP set' }} · {{ c.circuit_id }}</span>
              <span class="noc-row-next">Contract ends {{ c.contract_end_date }}</span>
            </RouterLink>
          </template>

          <template v-else>
            <div
              v-if="!resolved.length"
              class="noc-empty"
            >
              Nothing has cleared yet today.
            </div>
            <div
              v-for="(r, i) in resolved"
              :key="i"
              class="noc-row is-good is-static"
            >
              <span class="noc-row-top">
                <b>{{ r.site_name ?? r.title }}</b>
                <span class="noc-state noc-state--plain">{{ clockTime(r.ended_at) }}</span>
              </span>
              <span class="noc-row-what">{{ r.title }}<template v-if="r.duration_min !== null"> · lasted {{ minutes(r.duration_min) }}</template></span>
            </div>
          </template>
        </div>

        <footer
          v-if="tab === 'active' && active.length"
          class="noc-list-foot"
        >
          Click a row for the details and what you can do.
        </footer>
        <footer
          v-else-if="tab === 'endpoints'"
          class="noc-list-foot"
        >
          Devices marked unauthorized, or new since their site was baselined. Click one to judge it.
        </footer>
        <footer
          v-else-if="tab === 'contracts'"
          class="noc-list-foot"
        >
          ISP contracts ending within 60 days.
        </footer>
        <footer
          v-else-if="tab === 'resolved' && resolvedCount > resolved.length"
          class="noc-list-foot"
        >
          Showing the latest {{ resolved.length }} of {{ resolvedCount }} cleared today.
        </footer>
      </section>
    </aside>

    <!-- the site picked on the map -->
    <Transition name="noc-pop">
      <section
        v-if="selected"
        class="noc-card noc-site"
      >
        <div class="noc-site-top">
          <b>{{ selected.name }}</b>
          <button
            type="button"
            class="noc-x"
            aria-label="Close"
            @click="selectSite(null)"
          >
            <VIcon
              icon="ri-close-line"
              size="16"
            />
          </button>
        </div>
        <div class="noc-site-figs">
          <span><b>{{ selected.device_count }}</b> devices</span>
          <span><b>{{ selected.circuit_count }}</b> circuits</span>
          <span :class="{ 'is-bad': selectedAlerts.length }"><b>{{ selectedAlerts.length }}</b> open {{ selectedAlerts.length === 1 ? 'incident' : 'incidents' }}</span>
        </div>
        <div class="noc-site-actions">
          <RouterLink :to="{ path: '/devices', query: { site_id: selected.id } }">
            Devices
          </RouterLink>
          <RouterLink :to="{ path: '/circuits', query: { site_id: selected.id } }">
            Circuits
          </RouterLink>
          <RouterLink :to="{ path: '/topology', query: { site: selected.id } }">
            Topology
          </RouterLink>
        </div>
      </section>
    </Transition>

    <!-- bottom: view switch and map controls -->
    <nav class="noc-dock">
      <div class="noc-switch">
        <span class="is-on">Map</span>
        <RouterLink to="/wallboard">
          Wallboard
        </RouterLink>
      </div>
      <div class="noc-zoom">
        <button
          type="button"
          aria-label="Zoom out"
          @click="zoom(-1)"
        >
          <VIcon
            icon="ri-subtract-line"
            size="16"
          />
        </button>
        <button
          type="button"
          aria-label="Show every site"
          @click="showAll"
        >
          <VIcon
            icon="ri-focus-3-line"
            size="16"
          />
        </button>
        <button
          type="button"
          aria-label="Zoom in"
          @click="zoom(1)"
        >
          <VIcon
            icon="ri-add-line"
            size="16"
          />
        </button>
        <button
          v-if="auth.isAdmin"
          type="button"
          aria-label="Basemap settings"
          title="Basemap settings: the key that removes the watermark from street tiles"
          @click="basemapOpen = true"
        >
          <VIcon
            icon="ri-settings-3-line"
            size="16"
          />
        </button>
      </div>
    </nav>
    <BasemapSettings
      v-model="basemapOpen"
      @changed="reloadTiles"
    />
  </div>
</template>

<style lang="scss">
// Not scoped: Leaflet builds the pins and tooltips outside this component's DOM.
// Every rule sits under a .noc- name, so nothing leaks into the rest of the app.
.noc {
  position: fixed;
  z-index: 5;
  inset-inline: 0;
  inset-block-end: 0;
  overflow: hidden;
  background: var(--noc-edge);
  color: var(--noc-ink);
  font-family: 'IBM Plex Sans', system-ui, sans-serif;
  font-feature-settings: 'tnum' 1;
}

html.noc-open { overflow: hidden; }

.noc-map {
  position: absolute;
  inset: 0;
  background: var(--noc-edge);

  .leaflet-tile-pane { filter: saturate(1.15) contrast(1.04); }
}

// The drawn state map. Zoomed in, it gives way to the street tiles underneath.
.noc-state-shape {
  fill: var(--noc-land);
  fill-opacity: 1;
  stroke: var(--noc-border);
  stroke-width: 1;
  transition: fill-opacity 0.3s;
}
.noc--deep .noc-state-shape { fill-opacity: 0; }

// Darkens the map behind the two columns so text on glass keeps its contrast.
.noc-shade {
  position: absolute;
  inset: 0;
  pointer-events: none;
  background:
    linear-gradient(90deg, var(--noc-edge) 0%, transparent 26%, transparent 72%, var(--noc-edge) 100%),
    linear-gradient(0deg, var(--noc-edge) 0%, transparent 16%);
  opacity: 0.72;
  z-index: 400;
}

.noc-col {
  position: absolute;
  z-index: 500;
  inset-block: 18px;
  display: flex;
  flex-direction: column;
  gap: 12px;
  pointer-events: none;

  > * { pointer-events: auto; flex: none; }

  // A short window scrolls the column instead of cutting the last card off.
  &--left { inset-inline-start: 18px; inline-size: 348px; overflow-y: auto; scrollbar-width: none; border-radius: var(--nx-radius-lg); }
  &--right { inset-inline-end: 18px; inline-size: 388px; }
}

.noc-card {
  border: 1px solid var(--noc-line);
  border-radius: var(--nx-radius-lg);
  background: var(--noc-glass);
  box-shadow: var(--noc-shadow);
  backdrop-filter: blur(22px) saturate(1.4);
  padding: 18px 20px;
}

.noc-card-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  font-size: 12.5px;
  font-weight: 500;
  color: var(--noc-ink-2);
}

.noc-live {
  display: inline-flex;
  align-items: center;
  gap: 7px;
  font-family: 'IBM Plex Mono', monospace;
  font-size: 10.5px;
  letter-spacing: 0.02em;
  color: var(--noc-ink-3);

  i {
    inline-size: 6px;
    block-size: 6px;
    border-radius: 50%;
    background: var(--noc-good);
    box-shadow: 0 0 0 3px var(--noc-good-soft);
  }

  &.is-stale i { background: var(--noc-warn); box-shadow: none; }
}

// ---- hero ----
.noc-hero-figure {
  display: flex;
  align-items: flex-end;
  gap: 16px;
  margin-block: 10px 16px;
}

.noc-big {
  font-size: 68px;
  font-weight: 500;
  line-height: 0.9;
  letter-spacing: -0.045em;

  small { font-size: 26px; font-weight: 400; letter-spacing: 0; color: var(--noc-ink-3); margin-inline-start: 2px; }
  &.is-bad { color: var(--noc-bad); }
}

.noc-hero-sub {
  display: flex;
  flex-direction: column;
  gap: 2px;
  padding-block-end: 4px;
  font-size: 12.5px;
  color: var(--noc-ink-2);

  b { font-weight: 500; color: var(--noc-ink); font-size: 13.5px; }
}

.noc-bars {
  display: flex;
  align-items: flex-end;
  gap: 4px;
  block-size: 58px;

  i {
    flex: 1;
    min-block-size: 3px;
    border-radius: 3px;
    background: var(--noc-track);
    background: color-mix(in srgb, var(--noc-ink) 22%, transparent);
  }

  i.is-now { background: var(--noc-good); }
}

.noc-axis {
  display: flex;
  justify-content: space-between;
  margin-block-start: 8px;
  font-size: 10.5px;
  color: var(--noc-ink-3);
}

// ---- status rows ----
.noc-status + .noc-status { margin-block-start: 16px; }

.noc-status-top {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
}

.noc-status-name { font-size: 12.5px; color: var(--noc-ink-2); }

.noc-status-fig {
  font-size: 12px;
  color: var(--noc-ink-3);

  b { font-size: 20px; font-weight: 500; letter-spacing: -0.02em; color: var(--noc-ink); margin-inline-end: 3px; }
}

.noc-seg {
  display: flex;
  gap: 3px;
  block-size: 6px;
  margin-block-start: 8px;

  i { border-radius: 3px; min-inline-size: 5px; }
}

.noc-seg i.is-good, .noc-seg-legend .is-good i { background: var(--noc-good); }
.noc-seg i.is-bad, .noc-seg-legend .is-bad i { background: var(--noc-bad); }
.noc-seg i.is-warn, .noc-seg-legend .is-warn i { background: var(--noc-warn); }
.noc-seg i.is-mute, .noc-seg-legend .is-mute i { background: var(--noc-mute); }

.noc-seg-legend {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 14px;
  margin-block-start: 7px;
  font-size: 11px;
  color: var(--noc-ink-3);
  min-block-size: 4px;

  span { display: inline-flex; align-items: center; gap: 6px; }
  i { inline-size: 6px; block-size: 6px; border-radius: 50%; }
  .is-bad { color: var(--noc-bad); }
  .is-warn { color: var(--noc-warn); }
}

// ---- last 24 hours ----
.noc-day-grid {
  display: grid;
  grid-template-columns: repeat(3, 1fr);
  gap: 8px;
  margin-block-start: 12px;

  div { display: flex; flex-direction: column; gap: 3px; }
  b { font-size: 30px; font-weight: 500; line-height: 1; letter-spacing: -0.03em; }
  small { font-size: 15px; font-weight: 400; color: var(--noc-ink-3); margin-inline-start: 1px; }
  span { font-size: 11.5px; color: var(--noc-ink-3); }
}

.noc-link {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  margin-block-start: 14px;
  font-size: 12px;
  color: var(--noc-ink-2);
  text-decoration: none;

  &:hover { color: var(--noc-ink); }
}

.noc-warn {
  display: flex;
  gap: 8px;
  margin: 12px 0 0;
  padding: 9px 11px;
  border-radius: var(--nx-radius-field);
  background: color-mix(in srgb, var(--noc-warn) 13%, transparent);
  font-size: 11.5px;
  line-height: 1.4;
  color: var(--noc-warn);

  .v-icon { flex: none; margin-block-start: 1px; }
}

// ---- incidents ----
.noc-incidents {
  display: flex;
  flex-direction: column;
  flex: 0 1 auto !important;
  min-block-size: 0;
  max-block-size: 100%;
  padding: 12px;
}

.noc-tabs {
  display: flex;
  gap: 4px;
  padding: 4px;
  border-radius: var(--nx-radius-note);
  background: var(--noc-glass-2);

  button {
    flex: 1;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
    block-size: 34px;
    border: 0;
    border-radius: 11px;
    background: transparent;
    font: inherit;
    font-size: 12.5px;
    color: var(--noc-ink-2);
    cursor: pointer;
    transition: background-color 0.15s, color 0.15s;

    &:hover { color: var(--noc-ink); }
    &.is-on { background: var(--noc-ink); color: var(--noc-edge); font-weight: 500; }
    &:focus-visible { outline: 2px solid var(--noc-good); outline-offset: 1px; }
  }

  em {
    font-style: normal;
    font-family: 'IBM Plex Mono', monospace;
    font-size: 10.5px;
    opacity: 0.7;
  }

  // Five or more tabs: each takes the room its own label needs, not an equal share.
  &--many {
    gap: 2px;
    overflow-x: auto;
    scrollbar-width: none;

    button { flex: 1 0 auto; gap: 4px; padding-inline: 6px; font-size: 12px; white-space: nowrap; }
  }
}

.noc-list {
  flex: 1;
  min-block-size: 0;
  overflow-y: auto;
  margin-block-start: 6px;
  scrollbar-width: thin;
  scrollbar-color: var(--noc-line) transparent;
}

.noc-row {
  display: flex;
  flex-direction: column;
  gap: 5px;
  inline-size: 100%;
  padding: 13px 10px 13px 14px;
  border: 0;
  border-block-end: 1px solid var(--noc-line);
  border-radius: 0;
  background: transparent;
  font: inherit;
  text-align: start;
  text-decoration: none;
  color: inherit;
  cursor: pointer;
  position: relative;
  transition: background-color 0.15s;

  &:last-child { border-block-end: 0; }
  &:hover:not(.is-static), &.is-on { background: var(--noc-glass-2); border-radius: var(--nx-radius-field); }
  &.is-static, &:has(> .noc-row-head) { cursor: default; }
  &:focus-visible { outline: 2px solid var(--noc-good); outline-offset: -2px; border-radius: var(--nx-radius-field); }

  &::before {
    content: '';
    position: absolute;
    inset-block: 15px;
    inset-inline-start: 2px;
    inline-size: 3px;
    border-radius: 2px;
    background: var(--tone);
  }

  &.is-bad { --tone: var(--noc-bad); }
  &.is-warn { --tone: var(--noc-warn); }
  &.is-mute { --tone: var(--noc-mute); }
  &.is-good { --tone: var(--noc-good); }
}

.noc-row-head {
  all: unset;
  box-sizing: border-box;
  display: flex;
  flex-direction: column;
  gap: 5px;
  inline-size: 100%;
  cursor: pointer;

  &:focus-visible { outline: 2px solid var(--noc-good); outline-offset: 4px; border-radius: 8px; }
}

// An incident opened in place: what is known, then what can be done.
.noc-detail {
  margin-block-start: 8px;
  padding-block-start: 12px;
  border-block-start: 1px solid var(--noc-line);
  font-size: 12px;
  line-height: 1.45;
  color: var(--noc-ink-2);

  p { margin: 0 0 10px; }

  dl {
    display: grid;
    grid-template-columns: auto 1fr;
    gap: 5px 14px;
    margin: 0 0 10px;
  }

  dt { color: var(--noc-ink-3); }
  dd { margin: 0; color: var(--noc-ink); overflow-wrap: anywhere; }

  ul {
    margin: 0 0 10px;
    padding: 0;
    list-style: none;
    display: flex;
    flex-direction: column;
    gap: 4px;
  }

  li {
    display: flex;
    align-items: baseline;
    gap: 8px;
    color: var(--noc-ink);

    span { color: var(--noc-ink-3); }
    i { flex: none; inline-size: 6px; block-size: 6px; border-radius: 50%; translate: 0 -1px; }
    i.is-bad { background: var(--noc-bad); }
    i.is-warn { background: var(--noc-warn); }
    &.is-more { color: var(--noc-ink-3); padding-inline-start: 14px; }
  }
}

.noc-detail-error { color: var(--noc-bad); }

.noc-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;

  button, a {
    block-size: 32px;
    padding-inline: 13px;
    display: inline-grid;
    place-items: center;
    border: 1px solid var(--noc-line);
    border-radius: 10px;
    background: transparent;
    font: inherit;
    font-size: 12px;
    color: var(--noc-ink);
    text-decoration: none;
    cursor: pointer;

    &:hover:not(:disabled) { background: var(--noc-glass-2); }
    &:disabled { opacity: 0.5; cursor: default; }
    &:focus-visible { outline: 2px solid var(--noc-good); outline-offset: 1px; }
  }

  .is-main { border-color: transparent; background: var(--noc-ink); color: var(--noc-edge); font-weight: 500; }
  .is-main:hover:not(:disabled) { background: var(--noc-ink); opacity: 0.88; }
  .is-danger { border-color: transparent; background: var(--noc-bad); color: #fff; font-weight: 500; }
  .is-danger:hover:not(:disabled) { background: var(--noc-bad); opacity: 0.88; }
}

.noc-actions-ask { flex: 1 0 100%; color: var(--noc-ink); }

.noc-row-top {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  gap: 10px;

  b {
    font-size: 14.5px;
    font-weight: 500;
    letter-spacing: -0.005em;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
}

.noc-state {
  flex: none;
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 11.5px;
  color: var(--tone);

  i { inline-size: 6px; block-size: 6px; border-radius: 50%; background: var(--tone); }
  &--plain { color: var(--noc-ink-3); font-family: 'IBM Plex Mono', monospace; font-size: 10.5px; }
}

.noc-row-what, .noc-row-why, .noc-row-next {
  font-size: 12px;
  line-height: 1.4;
  color: var(--noc-ink-2);
}
.noc-row-why { color: var(--tone, var(--noc-warn)); }
.noc-row-next { color: var(--noc-ink-3); }

.noc-age {
  display: flex;
  align-items: center;
  gap: 9px;
  font-family: 'IBM Plex Mono', monospace;
  font-size: 10.5px;
  color: var(--noc-ink-3);

  span:last-child { color: var(--noc-ink-2); }
}

.noc-age-line {
  flex: 1;
  block-size: 2px;
  border-radius: 1px;
  background: var(--noc-track);

  i { display: block; block-size: 100%; border-radius: 1px; background: var(--tone); }
}

.noc-row-meta {
  display: flex;
  gap: 12px;
  font-family: 'IBM Plex Mono', monospace;
  font-size: 10.5px;
  color: var(--noc-ink-3);
}

.noc-list-foot {
  padding: 10px 8px 2px;
  border-block-start: 1px solid var(--noc-line);
  font-size: 11px;
  color: var(--noc-ink-3);
  text-align: center;
}

.noc-empty {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 4px;
  padding: 34px 16px;
  font-size: 12.5px;
  color: var(--noc-ink-3);
  text-align: center;

  b { font-size: 17px; font-weight: 500; color: var(--noc-ink); margin-block-start: 10px; }
}

.noc-clear-ring {
  display: grid;
  place-items: center;
  inline-size: 58px;
  block-size: 58px;
  border-radius: 50%;
  background: var(--noc-good-soft);
  color: var(--noc-good);
}

// ---- picked site ----
.noc-site {
  position: absolute;
  z-index: 520;
  inset-block-end: 84px;
  inset-inline-start: 50%;
  translate: -50% 0;
  inline-size: min(420px, calc(100vw - 36px));
  padding: 16px 18px;
}

.noc-site-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;

  b { font-size: 16px; font-weight: 500; }
}

.noc-x {
  display: grid;
  place-items: center;
  inline-size: 26px;
  block-size: 26px;
  border: 0;
  border-radius: 50%;
  background: var(--noc-glass-2);
  color: var(--noc-ink-2);
  cursor: pointer;
}

.noc-site-figs {
  display: flex;
  gap: 18px;
  margin-block: 8px 14px;
  font-size: 12px;
  color: var(--noc-ink-3);

  b { font-size: 15px; font-weight: 500; color: var(--noc-ink); margin-inline-end: 2px; }
  .is-bad, .is-bad b { color: var(--noc-bad); }
}

.noc-site-actions {
  display: flex;
  gap: 6px;

  a {
    flex: 1;
    block-size: 34px;
    display: grid;
    place-items: center;
    border-radius: 11px;
    background: var(--noc-glass-2);
    font-size: 12.5px;
    color: var(--noc-ink);
    text-decoration: none;

    &:hover { background: var(--noc-ink); color: var(--noc-edge); }
  }
}

.noc-pop-enter-active, .noc-pop-leave-active { transition: opacity 0.18s, translate 0.18s; }
.noc-pop-enter-from, .noc-pop-leave-to { opacity: 0; translate: -50% 8px; }

// ---- dock ----
.noc-dock {
  position: absolute;
  z-index: 510;
  inset-block-end: 20px;
  inset-inline-start: 50%;
  translate: -50% 0;
  display: flex;
  gap: 8px;
}

.noc-switch, .noc-zoom {
  display: flex;
  gap: 3px;
  padding: 4px;
  border: 1px solid var(--noc-line);
  border-radius: 15px;
  background: var(--noc-glass);
  box-shadow: var(--noc-shadow);
  backdrop-filter: blur(22px) saturate(1.4);
}

.noc-switch {
  a, span {
    display: grid;
    place-items: center;
    block-size: 34px;
    padding-inline: 16px;
    border-radius: 11px;
    font-size: 12.5px;
    color: var(--noc-ink-2);
    text-decoration: none;
  }

  a:hover { color: var(--noc-ink); background: var(--noc-glass-2); }
  .is-on { background: var(--noc-ink); color: var(--noc-edge); font-weight: 500; }
}

.noc-zoom button {
  display: grid;
  place-items: center;
  inline-size: 34px;
  block-size: 34px;
  border: 0;
  border-radius: 11px;
  background: transparent;
  color: var(--noc-ink-2);
  cursor: pointer;

  &:hover { color: var(--noc-ink); background: var(--noc-glass-2); }
}

// ---- pins (drawn by Leaflet, outside the component) ----
.noc-pin {
  display: grid;
  place-items: center;
  inline-size: 100%;
  block-size: 100%;
  border-radius: 50%;
  position: relative;
  --pin: #b9f03c;
  background: color-mix(in srgb, var(--pin) 14%, transparent);
  border: 1px solid color-mix(in srgb, var(--pin) 30%, transparent);
  transition: scale 0.15s;

  i {
    inline-size: 5px;
    block-size: 5px;
    border-radius: 50%;
    background: var(--pin);
    box-shadow: 0 0 8px var(--pin);
  }

  &:hover, &.is-on { scale: 1.35; }
  &.is-on { border-color: #fff; }
  &.is-mute { --pin: #8b95a6; }
  &.is-warn { --pin: #ffb224; i { inline-size: 10px; block-size: 10px; } }

  &.is-bad {
    --pin: #ff5a60;

    i { inline-size: 10px; block-size: 10px; }

    &::after {
      content: '';
      position: absolute;
      inset: -1px;
      border-radius: 50%;
      border: 2px solid var(--pin);
      animation: noc-pulse 1.8s ease-out infinite;
    }
  }
}

.noc--light .noc-pin { --pin: #4f9a12; }
.noc--light .noc-pin.is-bad { --pin: #d93a40; }
.noc--light .noc-pin.is-warn { --pin: #c27a06; }
.noc--light .noc-pin.is-mute { --pin: #7d8798; }
.noc--light .noc-pin i { box-shadow: none; }

@keyframes noc-pulse {
  from { scale: 1; opacity: 0.9; }
  to { scale: 2.6; opacity: 0; }
}

.leaflet-tooltip.noc-tip {
  padding: 9px 12px;
  border: 1px solid rgba(255, 255, 255, 0.1);
  border-radius: var(--nx-radius-field);
  background: rgba(15, 19, 27, 0.92);
  box-shadow: 0 12px 30px -10px rgba(0, 0, 0, 0.7);
  color: #f2f5f9;
  font-family: 'IBM Plex Sans', system-ui, sans-serif;

  &::before { display: none; }
  b { display: block; font-size: 13px; font-weight: 500; }
  span { font-size: 11px; color: rgba(226, 232, 242, 0.62); }
}

// ---- narrow screens: the map on top, the panels below it ----
@media (max-width: 1179px) {
  .noc { overflow-y: auto; }
  .noc-map { position: sticky; inset-block-start: 0; block-size: 46vh; }
  .noc-shade { display: none; }
  .noc-col { position: static; inline-size: auto !important; padding: 12px; }
  .noc-incidents { max-block-size: none; }
  .noc-dock { position: fixed; }
  .noc-site { position: fixed; }
}

@media (prefers-reduced-motion: reduce) {
  .noc-pin.is-bad::after { animation: none; opacity: 0.5; }
  .noc-pin, .noc-row, .noc-tabs button { transition: none; }
}
</style>
