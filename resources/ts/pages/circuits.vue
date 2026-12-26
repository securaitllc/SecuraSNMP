<script setup lang="ts">
import NoraComposeDialog from '@/components/NoraComposeDialog.vue'
import { noraHandles, noraKindLabel } from '@/utils/nora'
import { stackedCellProps } from '@/utils/stackedTable'
import { api } from '@/composables/useApi'
import { lastKnown, rememberLast } from '@/composables/useLastKnown'
import { useChartMode } from '@/composables/useChartTheme'
import { useAuthStore } from '@/stores/auth'
import { easternChartMs, formatDateTime } from '@/utils/datetime'
import CircuitHistoryDialog from '@/components/CircuitHistoryDialog.vue'
import type { Circuit, CircuitAlert, CircuitMetric, CircuitPathProbe, CircuitRenewal, IspProvider, LossEpisode, Site } from '@/types/models'

definePage({
  meta: {
    layout: 'default',
  },
})

const auth = useAuthStore()

const route = useRoute()
const search = ref('')
const circuits = ref<Circuit[]>([])
const downCircuits = computed(() => circuits.value.filter(c => c.status === 'down'))
const sites = ref<Site[]>([])

// Expandable per-circuit detail: lazy-load the outage/ticket history on expand.
const expanded = ref<number[]>([])
const circuitAlerts = ref<Record<number, CircuitAlert[] | 'loading'>>({})

async function loadCircuitAlerts(id: number) {
  if (circuitAlerts.value[id] && circuitAlerts.value[id] !== 'loading')
    return
  circuitAlerts.value[id] = 'loading'
  try {
    circuitAlerts.value[id] = await api<CircuitAlert[]>(`/api/circuits/${id}/alerts`)
  }
  catch {
    delete circuitAlerts.value[id]
  }
}

// Contract renewal history — lazy-loaded alongside the outage history on expand.
const renewalsByCircuit = ref<Record<number, CircuitRenewal[]>>({})
async function loadRenewals(id: number) {
  if (renewalsByCircuit.value[id])
    return
  try {
    renewalsByCircuit.value[id] = await api<CircuitRenewal[]>(`/api/circuits/${id}/renewals`)
  }
  catch { /* leave unset — retried on next expand */ }
}

// Baseline-deviation anomalies for this circuit (latency / packet loss) — lazy-loaded on
// expand, and the deep-link target for a dashboard anomaly click.
interface CircuitAnomaly {
  id: number; metric: string; metric_key: string; direction: string
  baseline: number | null; observed: number | null; z_score: number
  series?: (number | null)[]; detected_at: string | null
}
const circuitAnomalies = ref<Record<number, CircuitAnomaly[]>>({})
const focusedAnomalyId = ref<number | null>(null)
async function loadCircuitAnomalies(id: number) {
  if (circuitAnomalies.value[id])
    return
  try {
    circuitAnomalies.value[id] = (await api<{ data: CircuitAnomaly[] }>(`/api/anomalies?circuit=${id}`)).data
  }
  catch { /* leave unset — retried on next expand */ }
}
function anomsFor(id: number): CircuitAnomaly[] {
  return circuitAnomalies.value[id] ?? []
}
function zColor(z: number): string {
  return Math.abs(z) >= 5 ? 'rgb(var(--v-theme-error))' : Math.abs(z) >= 3 ? 'rgb(var(--v-theme-warning))' : 'rgb(var(--v-theme-info))'
}

watch(expanded, ids => ids.forEach(id => {
  loadCircuitAlerts(id)
  loadRenewals(id)
  loadCircuitAnomalies(id)
}))

// Renew-contract dialog (admin): a new end date, or a term to compute it, + a note.
const isRenewOpen = ref(false)
const isRenewing = ref(false)
const renewCircuit = ref<Circuit | null>(null)
const renewForm = ref({ new_end_date: '', term_months: null as number | null, note: '' })

function openRenew(circuit: Circuit) {
  renewCircuit.value = circuit
  renewForm.value = { new_end_date: '', term_months: circuit.contract_term_months ?? null, note: '' }
  isRenewOpen.value = true
}
async function submitRenew() {
  if (!renewCircuit.value)
    return
  isRenewing.value = true
  try {
    await api(`/api/circuits/${renewCircuit.value.id}/renew`, {
      method: 'POST',
      body: {
        new_end_date: renewForm.value.new_end_date || null,
        term_months: renewForm.value.term_months || null,
        note: renewForm.value.note || null,
      },
    })
    isRenewOpen.value = false
    delete renewalsByCircuit.value[renewCircuit.value.id]
    await loadData()
    await loadRenewals(renewCircuit.value.id)
  }
  finally { isRenewing.value = false }
}

const contractMeta: Record<string, { color: string; label: string }> = {
  expired: { color: 'error', label: 'Expired' },
  warning: { color: 'error', label: 'Expiring ≤30d' },
  notice: { color: 'warning', label: 'Expiring ≤60d' },
  ok: { color: 'success', label: 'Active' },
  none: { color: 'secondary', label: 'No contract' },
}

function alertsFor(id: number): CircuitAlert[] {
  const a = circuitAlerts.value[id]

  return a && a !== 'loading' ? a : []
}
function openTicketFor(id: number): string | null {
  return alertsFor(id).find(a => a.ended_at === null)?.ticket_number ?? null
}
function dispatchFor(id: number): string | null {
  // Circuit-level now (unified with the dashboard/wallboard) — shows even with no open outage.
  return circuits.value.find(c => c.id === id)?.dispatch_at ?? null
}
function providerFor(circuit: Circuit): IspProvider | null {
  return providers.value.find(p => p.id === circuit.isp_provider_id) ?? null
}

// Ongoing-outage detail dialog (ISP ticket + acknowledge / clear).
const isOutageOpen = ref(false)
const outageCircuit = ref<{ id: number; circuit_id: string; isp_name?: string | null; support_phone?: string | null } | null>(null)

function openOutage(circuit: Circuit) {
  outageCircuit.value = {
    id: circuit.id,
    circuit_id: circuit.circuit_id,
    isp_name: circuitIspName(circuit),
    support_phone: circuitSupportPhone(circuit),
  }
  isOutageOpen.value = true
}

async function onOutageUpdated() {
  await loadData()
  if (outageCircuit.value) {
    delete circuitAlerts.value[outageCircuit.value.id]
    await loadCircuitAlerts(outageCircuit.value.id)
  }
}
const providers = ref<IspProvider[]>([])
const isLoading = ref(true)
const isDialogOpen = ref(false)
const isSaving = ref(false)
const editingCircuit = ref<Circuit | null>(null)
const errorMessage = ref('')

function circuitTypeLabel(t: string | null): string {
  return ({ fiber: 'Fiber', cable: 'Cable Modem', lte: 'LTE' } as Record<string, string>)[t ?? ''] ?? (t ?? '—')
}

const circuitTypeOptions = [
  { title: 'Fiber', value: 'fiber' },
  { title: 'Cable Modem', value: 'cable' },
  { title: 'LTE', value: 'lte' },
]

// The short codes the NOC actually says out loud: a fibre circuit is dedicated
// internet access, a cable modem is broadband, LTE is LTE. Displayed rather than
// stored, so the underlying circuit_type stays the vendor-neutral value.
const CIRCUIT_TYPE_CODE: Record<string, { code: string; label: string; color: string }> = {
  fiber: { code: 'DIA', label: 'Fiber — Dedicated Internet Access', color: 'primary' },
  cable: { code: 'BB', label: 'Cable Modem — Broadband', color: 'info' },
  lte: { code: 'LTE', label: 'LTE — wireless backup', color: 'warning' },
}

function circuitTypeCode(type: string | null | undefined) {
  return CIRCUIT_TYPE_CODE[type ?? ''] ?? { code: (type ?? '—').toUpperCase(), label: type ?? 'Unknown', color: 'default' }
}

// The by-type default SLA target shown as a placeholder when no override is set.
// Circuit-editor section rail
const formSections = [
  { id: 'sec-identity', n: '1', label: 'Identity' },
  { id: 'sec-conn', n: '2', label: 'Connectivity' },
  { id: 'sec-contract', n: '3', label: 'Contract' },
  { id: 'sec-carrier', n: '4', label: 'Carrier & contacts' },
  { id: 'sec-advanced', n: '5', label: 'Advanced' },
]

const activeSection = ref('sec-identity')
const ceContent = ref<HTMLElement>()

// Chips act as tabs: only the active section renders, and switching scrolls the
// panel back to the top. Fields stay mounted (v-show) so validation/submit see them all.
function scrollToSection(id: string) {
  activeSection.value = id
  ceContent.value?.scrollTo({ top: 0 })
}

const SLA_DEFAULT_BY_TYPE: Record<string, number> = { fiber: 99.5, cable: 99.5, lte: 99.5 }
function slaDefaultForType(type: string | null | undefined) {
  return SLA_DEFAULT_BY_TYPE[type ?? ''] ?? 99.5
}

// A row's mini-graph goes RED when the circuit is currently unreachable (latest
// ping timed out) or degraded by packet loss — a glanceable problem signal.
function sparkColorFor(circuit: Circuit) {
  const problem = circuitLatest.value[circuit.id] === null || (circuit.last_loss_pct ?? 0) > 0

  return problem ? SEV_CRITICAL : SEV_OK
}

// NOC-style problem shading for the response-time graph: a translucent band over
// each contiguous stretch of UNREACHABLE (red) or PACKET-LOSS (amber) samples —
// no dots, the outage window itself is coloured (Grafana/PRTG/Smokeping do the
// same). The line keeps its gap during an outage; the band fills that empty space.
// Max xaxis annotations we hand ApexCharts. A flapping circuit (down/up/down every
// poll) yields one problem point per poll — 700+ over a day — and that many xaxis
// annotations freezes the chart (and the tab) for seconds. Coalescing across brief
// recoveries keeps a bad stretch to ONE band; this cap is the final backstop.
const MAX_BANDS = 60

function problemBands(metrics: { recorded_at: string; response_time_ms: number | null; loss_pct?: number | null }[]) {
  const pts = metrics.map(m => ({
    // Same shifted scale as the series, or the bands would sit hours off the line.
    t: easternChartMs(m.recorded_at),

    // Only UNREACHABLE gets a band now. Packet loss is its own series with its own
    // axis; the amber wash it used to get merged into one tint across an intermittent
    // circuit's whole day and said nothing the bars do not say better.
    kind: m.response_time_ms === null ? 'down' : 'ok',
  }))

  const gaps = pts.slice(1).map((p, i) => p.t - pts[i].t).filter(g => g > 0).sort((a, b) => a - b)
  const step = gaps.length ? gaps[Math.floor(gaps.length / 2)] : 60_000

  // Raw contiguous problem spans, tagged 'down' (worse) or 'loss'.
  const raw: { start: number; end: number; down: boolean }[] = []
  let i = 0
  while (i < pts.length) {
    if (pts[i].kind === 'ok') { i++; continue }
    const start = pts[i].t
    let end = pts[i].t
    let down = false
    while (i < pts.length && pts[i].kind !== 'ok') {
      down = down || pts[i].kind === 'down'
      end = pts[i].t
      i++
    }
    raw.push({ start, end, down })
  }

  // Merge spans separated only by a brief recovery (a few polls) so a flapping
  // circuit reads as one degraded stretch, not hundreds of hairline bands. The
  // merged span is 'down' if any part was down.
  const mergeGap = step * 5
  const merged: typeof raw = []
  for (const s of raw) {
    const last = merged[merged.length - 1]
    if (last && s.start - last.end <= mergeGap) {
      last.end = s.end
      last.down = last.down || s.down
    }
    else { merged.push({ ...s }) }
  }

  // Backstop: if a pathological series still exceeds the cap, keep the longest.
  const capped = merged.length > MAX_BANDS
    ? [...merged].sort((a, b) => (b.end - b.start) - (a.end - a.start)).slice(0, MAX_BANDS)
    : merged

  return capped.map(s => ({
    x: s.start - step / 2,
    x2: s.end + step / 2,
    fillColor: s.down ? SEV_CRITICAL : SEV_WARNING,
    opacity: s.down ? 0.16 : 0.12,
    borderWidth: 0,
  }))
}

// Per-circuit response-time state: the sparkline points (null = a timeout, drawn
// as a gap) and the most recent reading for the inline label.
const circuitSparklines = ref<Record<number, (number | null)[]>>({})
const circuitLatest = ref<Record<number, number | null | undefined>>({})

/**
 * Every circuit's sparkline in ONE request.
 *
 * This used to be a per-circuit fetch run through Promise.all, so a 100-row page
 * opened 100 parallel requests for 100 tiny graphs. Combined with one chart engine
 * per row, that was enough to hang the tab. The API now returns all of them keyed
 * by circuit id, already windowed and point-capped server-side.
 */
async function loadCircuitResponses() {
  try {
    const summary = await api<Record<number, { points: (number | null)[]; latest: number | null }>>(
      '/api/circuits/metrics/summary',
    )

    for (const circuit of circuits.value) {
      const entry = summary[circuit.id]

      circuitSparklines.value[circuit.id] = entry?.points?.length ? entry.points : [null]
      circuitLatest.value[circuit.id] = entry ? entry.latest : undefined
    }
  }
  catch {
    // One failed summary must not blank the table — leave the rows unresolved
    // rather than asserting every circuit has no data.
    for (const circuit of circuits.value) {
      circuitSparklines.value[circuit.id] ??= [null]
      circuitLatest.value[circuit.id] ??= undefined
    }
  }
}

function latestLabel(circuitId: number): { text: string; timeout: boolean; missing: boolean } {
  const latest = circuitLatest.value[circuitId]
  if (latest === undefined)
    return { text: 'No data', timeout: false, missing: true }
  if (latest === null)
    return { text: 'Timeout', timeout: true, missing: false }

  return { text: `${Math.round(latest)} ms`, timeout: false, missing: false }
}

const graphRangeOptions = [
  { title: '1 Hour', value: '1h' },
  { title: '6 Hours', value: '6h' },
  { title: '24 Hours', value: '24h' },
  { title: '7 Days', value: '7d' },
  { title: '30 Days', value: '30d' },
]

const chartMode = useChartMode()


/**
 * Latency line plus packet loss as its own series on its own axis.
 *
 * Loss used to be an amber wash behind the latency line — bands with no value and no
 * axis, read as "something yellowish happened around then". A carrier asking "how much
 * loss, when" got a colour. It is a column series now, 0-100% on the right axis, so
 * every lossy poll is a bar with a height and a time, and the tooltip names both.
 * The bands stay underneath for the broad stretches; the bars carry the numbers.
 */
const rtChartOptions = computed(() => ({
  chart: { toolbar: { show: false }, background: 'transparent', stacked: false },
  theme: { mode: chartMode.value },
  colors: [SEV_OK, SEV_WARNING],
  stroke: { curve: 'smooth' as const, width: [2, 0] },
  plotOptions: { bar: { columnWidth: '60%' } },
  dataLabels: { enabled: false },
  xaxis: { type: 'datetime' as const },
  yaxis: [
    { seriesName: 'Response time', labels: { formatter: (v: number) => `${Math.round(v)} ms` }, min: 0 },
    { seriesName: 'Packet loss', opposite: true, min: 0, max: 100, labels: { formatter: (v: number) => `${Math.round(v)}%` }, title: { text: 'loss', style: { color: SEV_WARNING } } },
  ],
  tooltip: {
    theme: chartMode.value,
    x: { format: 'MMM dd, HH:mm' },
    y: [
      { formatter: (v: number | null) => (v === null ? 'Timeout' : `${v} ms`) },
      { formatter: (v: number | null) => (v === null || v === 0 ? 'no loss' : `${v}% lost`) },
    ],
  },
  grid: { borderColor: 'rgba(150,150,150,0.15)', strokeDashArray: 4 },
  markers: { size: 0 },
  legend: { show: true, position: 'top' as const, horizontalAlign: 'right' as const },
  annotations: { xaxis: problemBands(rtMetrics.value) },
}))

// SD-WAN path: a ping out this circuit's WAN port from its Silver Peak. Sees a fault
// past the carrier's gateway, which the gateway graph above cannot (SC181).
interface PathMetric { recorded_at: string; loss_pct: number; rtt_ms: number | null }
const pathMetrics = ref<PathMetric[]>([])

const pathSeries = computed(() => [
  { name: 'Path latency', type: 'line', data: pathMetrics.value.map(m => [easternChartMs(m.recorded_at), m.rtt_ms]) },
  { name: 'Path loss', type: 'column', data: pathMetrics.value.map(m => [easternChartMs(m.recorded_at), m.loss_pct]) },
])

const pathChartOptions = computed(() => ({
  ...rtChartOptions.value,
  yaxis: [
    { seriesName: 'Path latency', labels: { formatter: (v: number) => `${Math.round(v)} ms` }, min: 0 },
    { seriesName: 'Path loss', opposite: true, min: 0, max: 100, labels: { formatter: (v: number) => `${Math.round(v)}%` }, title: { text: 'loss', style: { color: SEV_WARNING } } },
  ],
  tooltip: {
    theme: chartMode.value,
    x: { format: 'MMM dd, HH:mm' },
    y: [
      { formatter: (v: number | null) => (v === null ? 'No reply' : `${v} ms`) },
      { formatter: (v: number | null) => (v === null || v === 0 ? 'no loss' : `${Math.round(v)}% lost`) },
    ],
  },
  annotations: {},
}))

async function loadPathGraph() {
  if (!rtGraphCircuit.value)
    return
  try {
    pathMetrics.value = await api<PathMetric[]>(`/api/circuits/${rtGraphCircuit.value.id}/path-metrics?range=${rtGraphRange.value}`)
  }
  catch {
    pathMetrics.value = []
  }
}

// "Under watch": an operator's flag that puts a circuit on the dashboard's watch list
// while it has no alarm (acting up, carrier asked to look).
const watchNote = ref('')
const watchBusy = ref(false)
async function setWatch(on: boolean) {
  const c = rtGraphCircuit.value
  if (!c)
    return
  watchBusy.value = true
  try {
    const r = await api<Pick<Circuit, 'watched_at' | 'watch_note' | 'watched_by_name'>>(`/api/circuits/${c.id}/watch`, on
      ? { method: 'POST', body: { note: watchNote.value.trim() || null } }
      : { method: 'DELETE' })

    Object.assign(c, { watched_at: r.watched_at, watch_note: r.watch_note, watched_by_name: r.watched_by_name })
    watchNote.value = ''
  }
  finally {
    watchBusy.value = false
  }
}

const isRtGraphOpen = ref(false)
const rtGraphCircuit = ref<Circuit | null>(null)
const rtGraphRange = ref('6h')
const rtSeries = ref<{ name: string; type?: string; data: [number, number | null][] }[]>([])
const rtMetrics = ref<CircuitMetric[]>([])
const isRtGraphLoading = ref(false)
let rtRequestId = 0

async function loadRtGraph() {
  if (!rtGraphCircuit.value)
    return

  const requestId = ++rtRequestId

  isRtGraphLoading.value = true

  try {
    const metrics = await api<CircuitMetric[]>(`/api/circuits/metrics?circuit_id=${rtGraphCircuit.value.id}&range=${rtGraphRange.value}`)
    if (requestId !== rtRequestId)
      return

    rtMetrics.value = metrics
    rtSeries.value = [
      { name: 'Response time', type: 'line', data: metrics.map(m => [easternChartMs(m.recorded_at), m.response_time_ms]) },

      // A timeout is 100% loss, and it is drawn as such rather than left as a gap.
      { name: 'Packet loss', type: 'column', data: metrics.map(m => [easternChartMs(m.recorded_at), m.response_time_ms === null ? 100 : (m.loss_pct ?? 0)]) },
    ]
  }
  finally {
    if (requestId === rtRequestId)
      isRtGraphLoading.value = false
  }
}

// ---- bandwidth history (same dialog as the response-time chart) ------------
interface BwPoint { t: string; down_mbps: number; up_mbps: number }
interface BwHistory {
  points: BwPoint[]
  peak_down: number | null
  peak_up: number | null
  contract_down_mbps: number | null
  contract_up_mbps: number | null
  mapped: boolean
  reason: string | null
}
const bwHistory = ref<BwHistory | null>(null)
const bwLoading = ref(false)

async function loadBwHistory() {
  if (!rtGraphCircuit.value)
    return
  bwLoading.value = true
  try {
    bwHistory.value = await api<BwHistory>(`/api/circuits/${rtGraphCircuit.value.id}/bandwidth?range=${rtGraphRange.value}`)
  }
  catch {
    bwHistory.value = null
  }
  finally {
    bwLoading.value = false
  }
}

// ---- Live bandwidth: poll the WAN counters into a rolling real-time graph ------
// Same shape as the device page's live ICMP / CPU graphs. The endpoint returns raw
// counters, so the RATE is the difference between consecutive reads — the first
// sample only establishes a baseline and plots nothing.
const LIVE_BW_INTERVAL = 5000
const bwLiveOn = ref(false)
const bwLiveDown = ref<[number, number][]>([])
const bwLiveUp = ref<[number, number][]>([])
const bwLiveError = ref('')
let bwLiveTimer: ReturnType<typeof setInterval> | null = null
let bwLivePrev: { in: number; out: number; at: number } | null = null

async function pollLiveBandwidth() {
  if (!rtGraphCircuit.value)
    return
  try {
    const r = await api<{ ok: boolean; reason?: string; in_octets: number; out_octets: number; at: string }>(
      `/api/circuits/${rtGraphCircuit.value.id}/bandwidth-live`, { method: 'POST' })

    if (!r.ok) {
      bwLiveError.value = r.reason ?? 'not measured'
      stopBwLive()
      
return
    }

    const at = new Date(r.at).getTime()
    if (bwLivePrev) {
      const seconds = Math.max(1, (at - bwLivePrev.at) / 1000)

      // Counters only ever climb; a drop means the device restarted or the counter
      // wrapped. Skip that sample rather than plotting a negative or absurd spike.
      const dIn = r.in_octets - bwLivePrev.in
      const dOut = r.out_octets - bwLivePrev.out
      if (dIn >= 0 && dOut >= 0) {
        bwLiveDown.value = [...bwLiveDown.value, [at, +((dIn * 8) / seconds / 1e6).toFixed(2)]].slice(-60)
        bwLiveUp.value = [...bwLiveUp.value, [at, +((dOut * 8) / seconds / 1e6).toFixed(2)]].slice(-60)
      }
    }
    bwLivePrev = { in: r.in_octets, out: r.out_octets, at }
    bwLiveError.value = ''
  }
  catch {
    // A single failed probe should not kill the graph; the next tick may succeed.
  }
}

function stopBwLive() {
  bwLiveOn.value = false
  if (bwLiveTimer) {
    clearInterval(bwLiveTimer)
    bwLiveTimer = null
  }
}

function toggleBwLive() {
  bwLiveOn.value = !bwLiveOn.value
  if (bwLiveOn.value) {
    bwLiveDown.value = []
    bwLiveUp.value = []
    bwLivePrev = null
    bwLiveError.value = ''
    void pollLiveBandwidth()
    bwLiveTimer = setInterval(pollLiveBandwidth, LIVE_BW_INTERVAL)
  }
  else {
    stopBwLive()
  }
}

// Which direction to draw. The legend click was doing this before, and it toggles a
// series in place — which reads as nothing happening when the two lines are close.
// An explicit filter rebuilds the series, so the chart re-scales to what is left.
const bwDirection = ref<'both' | 'down' | 'up'>('both')

const pickDirection = <T>(down: T, up: T): T[] =>
  bwDirection.value === 'down' ? [down] : bwDirection.value === 'up' ? [up] : [down, up]

const bwLiveSeries = computed(() => pickDirection(
  { name: 'Download', data: bwLiveDown.value },
  { name: 'Upload', data: bwLiveUp.value },
))

// Stop probing the appliance the moment the dialog closes — a forgotten timer would
// keep SNMP-polling a customer site indefinitely.
watch(isRtGraphOpen, open => {
  if (!open)
    stopBwLive()
})
onBeforeUnmount(stopBwLive)

const bwSeries = computed(() => pickDirection(
  { name: 'Download', data: (bwHistory.value?.points ?? []).map(p => [easternChartMs(p.t), p.down_mbps] as [number, number]) },
  { name: 'Upload', data: (bwHistory.value?.points ?? []).map(p => [easternChartMs(p.t), p.up_mbps] as [number, number]) },
))

const bwChartOptions = computed(() => {
  const h = bwHistory.value

  // The contract is drawn as a ceiling so "how close are we" is read off the chart
  // rather than worked out in the operator's head.
  const ceilings = []
  if (h?.contract_down_mbps) {
    ceilings.push({
      y: h.contract_down_mbps,
      borderColor: SEV_CRITICAL,
      strokeDashArray: 5,
      label: { text: `contract ${h.contract_down_mbps} down`, style: { fontSize: '10px', color: '#fff', background: SEV_CRITICAL } },
    })
  }
  if (h?.contract_up_mbps && h.contract_up_mbps !== h.contract_down_mbps) {
    ceilings.push({
      y: h.contract_up_mbps,
      borderColor: '#26C6F9',
      strokeDashArray: 5,
      label: { text: `contract ${h.contract_up_mbps} up`, style: { fontSize: '10px', color: '#fff', background: '#26C6F9' } },
    })
  }

  return {
    chart: { toolbar: { show: false }, background: 'transparent' },
    theme: { mode: chartMode.value },
    colors: pickDirection('#43A047', '#26C6F9'),
    stroke: { curve: 'smooth' as const, width: 2 },
    fill: { type: 'gradient', gradient: { opacityFrom: 0.28, opacityTo: 0.02 } },
    dataLabels: { enabled: false },
    xaxis: { type: 'datetime' as const },
    yaxis: { labels: { formatter: (v: number) => `${Math.round(v)}` }, min: 0, title: { text: 'Mbps' } },
    grid: { borderColor: 'rgba(150,150,150,0.15)', strokeDashArray: 4 },
    markers: { size: 0 },
    annotations: { yaxis: ceilings },
    legend: { show: true, position: 'top' as const, horizontalAlign: 'right' as const },
    tooltip: { theme: chartMode.value, x: { format: 'MMM dd, HH:mm' }, y: { formatter: (v: number) => `${v} Mbps` } },
  }
})

// ---- what the carrier asks: since when, which hop, what ticket ----------------
const episodes = ref<LossEpisode[]>([])
const probes = ref<CircuitPathProbe[]>([])
const probeTool = ref<'mtr' | 'traceroute'>('traceroute')
const tracing = ref(false)
const traceError = ref('')
const circuitTickets = ref<{ ticket_number: string; reason: string | null; opened_at: string | null; opened_by: string | null; closed_at: string | null; open: boolean }[]>([])

// ---- Lumen NORA: carrier ticketing by email, human clicks Send (Phase 1) ---------
interface NoraReply { id: number; from_address: string | null; authenticated?: boolean; subject: string | null; received_at: string; ticket_number: string | null; body: string | null }
interface NoraRequest { id: number; kind: string; subject: string; body: string; impact: string | null; sent_by: string | null; sent_at: string; ticket_number: string | null; replied_at: string | null; replies?: NoraReply[] }
const noraRequests = ref<NoraRequest[]>([])
const noraDialog = ref(false)
const noraKind = ref('open_ticket')
const noraTicketInput = ref<Record<number, string>>({})
function openNora(kind: string) {
  noraKind.value = kind
  noraDialog.value = true
}
async function onNoraSent() {
  const c = rtGraphCircuit.value
  if (c)
    noraRequests.value = (await api<{ data: NoraRequest[] }>(`/api/circuits/${c.id}/nora`)).data
}
async function recordNoraTicket(r: NoraRequest) {
  const c = rtGraphCircuit.value
  const n = (noraTicketInput.value[r.id] ?? '').trim()
  if (!c || !n) 
return
  await api(`/api/circuits/${c.id}/nora/${r.id}/ticket`, { method: 'POST', body: { ticket_number: n } })
  noraRequests.value = (await api<{ data: NoraRequest[] }>(`/api/circuits/${c.id}/nora`)).data
  circuitTickets.value = (await api<{ data: typeof circuitTickets.value }>(`/api/circuits/${c.id}/isp-tickets`)).data
  dialogTicket.value = n
}
const openProbeId = ref<number | null>(null)

async function loadCarrierContext() {
  const c = rtGraphCircuit.value
  if (!c)
    return
  const days = rtGraphRange.value === '30d' ? 30 : rtGraphRange.value === '7d' ? 7 : 1

  const [ep, tr, tk, nr] = await Promise.all([
    api<{ episodes: LossEpisode[] }>(`/api/circuits/${c.id}/loss-episodes?days=${days}`).catch(() => ({ episodes: [] })),
    api<{ data: CircuitPathProbe[]; tool: 'mtr' | 'traceroute' }>(`/api/circuits/${c.id}/traces`).catch(() => ({ data: [], tool: 'traceroute' as const })),
    api<{ data: typeof circuitTickets.value }>(`/api/circuits/${c.id}/isp-tickets`).catch(() => ({ data: [] })),

    // Carrier mail is for Help Desk and up; a viewer is not asked for it.
    auth.canTroubleshoot ? api<{ data: NoraRequest[] }>(`/api/circuits/${c.id}/nora`).catch(() => ({ data: [] })) : Promise.resolve({ data: [] as NoraRequest[] }),
  ])

  episodes.value = ep.episodes
  probes.value = tr.data
  probeTool.value = tr.tool
  circuitTickets.value = tk.data
  noraRequests.value = nr.data
  openProbeId.value = tr.data[0]?.id ?? null
}

async function traceNow() {
  const c = rtGraphCircuit.value
  if (!c || tracing.value)
    return
  tracing.value = true
  traceError.value = ''
  try {
    const probe = await api<CircuitPathProbe>(`/api/circuits/${c.id}/trace`, { method: 'POST' })

    probes.value = [probe, ...probes.value]
    openProbeId.value = probe.id
  }
  catch (e: any) {
    traceError.value = e?.data?.message ?? 'The trace did not complete.'
  }
  finally { tracing.value = false }
}

/**
 * Loss at a hop only means something if it persists to the destination.
 *
 * A router deprioritises ICMP aimed at its own control plane, so hop 1 — our own Docker
 * host — routinely reports 45% while every probe still reaches the far end. Painting
 * that amber next to a headline reading "Clean path" made the table argue with its own
 * verdict, and the operator believes the scary number. Rate-limited hops are muted.
 */
// Hops that drop pings aimed at themselves while passing everything behind them say
// nothing about the path. Folded away unless asked for.
const showAllHops = ref(false)

function hopTone(h: PathHop, probe: CircuitPathProbe): string {
  if (probe.worst_hop !== null && h === probe.hops[probe.worst_hop - 1])
    return 'text-error font-weight-bold'
  if (h.rate_limited)
    return 'text-disabled'
  
return h.loss_pct > 0 ? 'text-warning' : ''
}

function episodeWhen(e: LossEpisode): string {
  const start = formatDateTime(e.started_at)
  if (e.ongoing)
    return `since ${start} — still going`
  
return `${start} → ${formatDateTime(e.ended_at!)}`
}

function minutesLabel(m: number): string {
  if (m < 60) 
return `${m} min`
  if (m < 1440) 
return `${Math.round(m / 60 * 10) / 10} h`
  
return `${Math.round(m / 1440 * 10) / 10} d`
}

const dialogTicket = ref('')
const dialogTicketSaving = ref(false)
const dialogTicketError = ref('')

async function saveDialogTicket() {
  const c = rtGraphCircuit.value
  if (!c)
    return
  dialogTicketSaving.value = true
  dialogTicketError.value = ''
  try {
    const ongoing = episodes.value.find(e => e.ongoing)


    // The reason travels with the number: what the graph showed when it was raised.
    const reason = ongoing
      ? `packet loss since ${formatDateTime(ongoing.started_at)} — lossy ${ongoing.lossy_pct}% of polls, peak ${ongoing.peak_pct}%`
      : null

    await api(`/api/circuits/${c.id}/isp-ticket`, { method: 'POST', body: { isp_ticket: dialogTicket.value || null, reason } })
    c.isp_ticket = dialogTicket.value || null

    const tk = await api<{ data: typeof circuitTickets.value }>(`/api/circuits/${c.id}/isp-tickets`)

    circuitTickets.value = tk.data
  }
  catch (e: any) {
    dialogTicketError.value = e?.data?.message ?? 'Could not save that ticket.'
  }
  finally { dialogTicketSaving.value = false }
}

async function openRtGraph(circuit: Circuit) {
  dialogTicket.value = circuit.isp_ticket ?? ''
  dialogTicketError.value = ''
  rtGraphCircuit.value = circuit
  isRtGraphOpen.value = true
  bwHistory.value = null
  pathMetrics.value = []
  bwDirection.value = 'both'
  traceError.value = ''
  await Promise.all([loadRtGraph(), loadPathGraph(), loadBwHistory(), loadCarrierContext()])
}

watch(rtGraphRange, () => {
  if (isRtGraphOpen.value) {
    loadRtGraph()
    loadPathGraph()
    loadBwHistory()
    loadCarrierContext()
  }
})

function emptyForm() {
  return {
    site_id: null as number | null,
    isp_provider_id: null as number | null,
    isp_name: '',
    circuit_type: 'fiber',
    sla_target_pct: 99.5 as number | null,
    contract_down_mbps: null as number | null,
    contract_up_mbps: null as number | null,
    ip_assignment: 'static',
    monitor_via: 'icmp',
    wan_interface: '',
    ping_target: '8.8.8.8',
    circuit_id: '',
    account_number: '',
    support_phone: '',
    monitored_ip: '',
    subnet: '',
    gateway_ip: '',
    lec_name: '',
    lec_circuit_id: '',
    notes: '',
    install_date: '' as string,
    contract_end_date: '' as string,
    contract_term_months: null as number | null,
    shared_site_ids: [] as number[],
  }
}

const form = ref(emptyForm())

// Picking a provider keeps isp_name in sync so existing displays and the
// required field stay populated; the support phone lives on the provider.
watch(() => form.value.isp_provider_id, id => {
  const provider = providers.value.find(p => p.id === id)
  if (provider)
    form.value.isp_name = provider.name
})

// Kept lean so the table fits without a horizontal scrollbar — support phone,
// monitored IP, account #, subnet etc. all show in the expandable detail row.
const headers = [
  // ISP and type sit under the site name; the search and the type tabs still find them.
  { title: 'Site', key: 'site_name' },
  { title: 'Circuit', key: 'circuit_id' },
  { title: 'Status', key: 'status' },
  { title: 'Bandwidth · Mbps', key: 'bandwidth', sortable: false },
  { title: 'Response time', key: 'health', sortable: false },

  // An open ISP ticket outlives the outage that prompted it. It was stored on the
  // circuit and shown on no circuit surface — only on alarm-driven views, which vanish
  // the moment the circuit recovers. Four circuits were carrying an invisible ticket.
  { title: 'ISP ticket', key: 'isp_ticket', sortable: false },
  { title: '', key: 'actions', sortable: false, align: 'end' as const },
]

// ---- circuit bandwidth (from the EdgeConnect WAN port) --------------------
// Thresholds are a share of the CONTRACT, not the physical port: 65% amber,
// 85% red. A circuit legitimately running hot at night should read amber, not red.
function bwColor(pct: number | null): string {
  if (pct == null)
    return 'rgba(var(--v-theme-on-surface), .4)'
  if (pct >= 85)
    return 'rgb(var(--v-theme-error))'
  if (pct >= 65)
    return 'rgb(var(--v-theme-warning))'

  return 'rgb(var(--v-theme-success))'
}

/** Bar fill. Over-contract traffic is real, so the bar pins at 100% while the number keeps the truth. */
function barWidth(pct: number | null): string {
  return `${Math.max(0, Math.min(100, pct ?? 0))}%`
}

function bwLabel(mbps: number | null, contract: number | null): string {
  if (mbps == null)
    return '—'

  return contract ? `${mbps} / ${contract}` : String(mbps)
}

// ---- WAN port picker -------------------------------------------------------
// The port drives bandwidth attribution as well as SD-WAN pings, so it must be
// settable on EVERY circuit — it used to be hidden unless monitor_via was 'sdwan',
// which is why 36 circuits reached production with no port recorded at all.
interface WanPort { if_name: string; label: string | null; device: string | null; status: string | null }
const wanPorts = ref<WanPort[]>([])
const wanPortsLoading = ref(false)

async function loadWanPorts(siteId: number | null) {
  wanPorts.value = []
  if (!siteId)
    return
  wanPortsLoading.value = true
  try {
    wanPorts.value = (await api<{ data: WanPort[] }>(`/api/sites/${siteId}/wan-interfaces`)).data ?? []
  }
  catch {
    // Offer the conventional ports rather than an empty list if the lookup fails.
  }
  finally {
    wanPortsLoading.value = false
  }
}

const wanPortOptions = computed(() => {
  const real = wanPorts.value.map(p => ({
    // The port's own name is the value — a lookup can resolve it. Its EdgeConnect
    // label ("BB,") rides along as context, because that is what the appliance's
    // own UI shows and the operator needs to recognise the port they mean.
    title: [p.if_name, p.label ? `(${p.label})` : null, p.device ? `— ${p.device}` : null].filter(Boolean).join(' '),
    value: p.if_name,
  }))


  // Keep an existing value selectable even if that port is not currently polled,
  // so opening a circuit can never silently blank its saved port.
  if (form.value.wan_interface && !real.some(o => o.value === form.value.wan_interface))
    real.unshift({ title: `${form.value.wan_interface} (not currently polled)`, value: form.value.wan_interface })

  return real.length ? real : ['wan0', 'wan1', 'wan2', 'wan3']
})

const wanPortHint = computed(() => {
  if (wanPortsLoading.value)
    return 'Reading the ports on this site’s appliance…'
  if (!form.value.site_id)
    return 'Pick a site first to list its ports'
  if (!wanPorts.value.length)
    return 'No polled ports found — Massey convention: fiber = wan1, cable = wan0'

  return 'The appliance port this circuit lands on — drives its bandwidth measurement'
})

function siteName(siteId: number) {
  return sites.value.find(s => s.id === siteId)?.name ?? '—'
}

// Rows carry a resolved site_name so the table can sort by site name (the raw
// site_id is a meaningless number to sort on).
const circuitRows = computed(() => circuits.value.map(c => ({ ...c, site_name: siteName(c.site_id) })))
const circuitSort = ref<{ key: string; order: 'asc' | 'desc' }[]>([{ key: 'site_name', order: 'asc' }])

// Status bucket for the quick-filter chips — mirrors the Status column logic.
type CircuitStatusKey = 'up' | 'down' | 'degraded' | 'maintenance'

// Loss seen only from the NOC. Its pings reach the carrier's gateway across other
// carriers, so until the site's appliance agrees it is not this circuit's loss, and
// the circuit is not called degraded for it.
function nocOnlyLoss(c: Circuit | null | undefined): boolean {
  return c?.loss_standing === 'pending' || c?.loss_standing === 'refuted'
}
function circuitStatusOf(c: Circuit): CircuitStatusKey {
  if (c.monitoring_enabled === false) 
return 'maintenance'
  if (c.status === 'down') 
return 'down'
  if (c.transport_degraded) 
return 'degraded'
  if (nocOnlyLoss(c)) 
return 'up'
  if ((c.sustained_loss_pct ?? c.last_loss_pct ?? 0) >= 20) 
return 'degraded'

  // A circuit that loses packets on a QUARTER of its probes is degraded however small
  // each loss is. The median cannot see this — #037's DIA lost packets on 47% of polls
  // for a day, peaking at 90%, and its median stayed 0 the whole time.
  if ((c.loss_polls_pct ?? 0) >= 25) 
return 'degraded'
  
return 'up'
}
const statusFilter = ref<CircuitStatusKey | 'high-usage' | null>(null)

// Type tabs (All / Fiber / Cable / LTE) — the top category strip.
const typeFilter = ref<string | null>(null)

const typeScoped = computed(() =>
  typeFilter.value ? circuitRows.value.filter(c => (c.circuit_type ?? '') === typeFilter.value) : circuitRows.value)

const typeTabs = computed(() => {
  const c: Record<string, number> = { fiber: 0, cable: 0, lte: 0 }
  for (const x of circuits.value)
    if ((x.circuit_type ?? '') in c) 
c[x.circuit_type as string]++
  
return [
    // Category dots use non-status hues (blue/violet/cyan/slate) — never the
    // green/amber/red reserved for severity, so they can't be misread as health.
    { value: null, label: 'All', count: circuits.value.length, color: '#7C8AA0' },
    { value: 'fiber', label: 'Fiber', count: c.fiber, color: '#4C8DFF' },
    { value: 'cable', label: 'Cable', count: c.cable, color: '#8B7CF6' },
    { value: 'lte', label: 'LTE', count: c.lte, color: '#06B6D4' },
  ]
})

// Utilisation is NOT a status — a circuit can be Up and saturated at once — so it
// filters on its own axis. Same threshold as the amber bar in the Bandwidth column.
const HIGH_USAGE_PCT = 65

/** Worst of the two directions, since they exhaust separately. */
function worstUtil(c: Circuit): number | null {
  const b = c.bandwidth
  if (!b?.mapped)
    return null
  const d = b.down_pct ?? 0
  const u = b.up_pct ?? 0

  return Math.max(d, u)
}

const filteredRows = computed(() => {
  if (statusFilter.value === 'high-usage') {
    // "Top" implies an order: the most saturated circuit first, not list order.
    return typeScoped.value
      .filter(c => (worstUtil(c) ?? -1) >= HIGH_USAGE_PCT)
      .slice()
      .sort((a, b) => (worstUtil(b) ?? 0) - (worstUtil(a) ?? 0))
  }

  return statusFilter.value
    ? typeScoped.value.filter(c => circuitStatusOf(c) === statusFilter.value)
    : typeScoped.value
})

const statusCounts = computed(() => {
  const acc = { "up": 0, "down": 0, "degraded": 0, "maintenance": 0, 'high-usage': 0 }
  for (const c of typeScoped.value) {
    acc[circuitStatusOf(c)]++
    if ((worstUtil(c) ?? -1) >= HIGH_USAGE_PCT)
      acc['high-usage']++
  }
  
return acc
})

const statusChips: { key: CircuitStatusKey | 'high-usage'; label: string; color: string }[] = [
  { key: 'down', label: 'Down', color: 'error' },
  { key: 'degraded', label: 'Degraded', color: 'warning' },
  { key: 'up', label: 'Up', color: 'success' },
  { key: 'maintenance', label: 'Maintenance', color: 'secondary' },

  // Sits with the others but answers a different question: who is running out of circuit?
  { key: 'high-usage', label: `High usage ≥${HIGH_USAGE_PCT}%`, color: 'warning' },
]

function circuitIspName(circuit: Circuit) {
  return circuit.isp_provider?.name ?? circuit.isp_name ?? '—'
}

function circuitSupportPhone(circuit: Circuit) {
  return circuit.isp_provider?.support_phone ?? circuit.support_phone ?? '—'
}

async function loadData() {
  isLoading.value = true

  // Paint the rows this tab last had while the fetch runs; the table's loading bar
  // stays on until the fresh list lands (see useLastKnown).
  const last = lastKnown<{ circuits: Circuit[]; sites: Site[]; providers: IspProvider[] }>('circuits.index')
  if (last && !circuits.value.length) {
    circuits.value = last.circuits
    sites.value = last.sites
    providers.value = last.providers
  }

  const [circuitResponse, siteResponse, providerResponse] = await Promise.all([
    api<Circuit[]>('/api/circuits'),
    api<Site[]>('/api/sites'),
    api<IspProvider[]>('/api/isp-providers'),
  ])

  circuits.value = circuitResponse
  sites.value = siteResponse
  providers.value = providerResponse
  rememberLast('circuits.index', { circuits: circuitResponse, sites: siteResponse, providers: providerResponse })
  isLoading.value = false

  await loadCircuitResponses()
}

watch(() => form.value.site_id, id => loadWanPorts(id))

function openCreateDialog() {
  editingCircuit.value = null
  form.value = emptyForm()
  errorMessage.value = ''
  activeSection.value = 'sec-identity'
  isDialogOpen.value = true
}

// Contract dates are date-only (no time/zone). Format straight off the yyyy-MM-dd
// prefix so there's no Date() timezone off-by-one, and feed the same prefix to the
// native <input type="date"> (which rejects a full ISO timestamp and renders blank).
function fmtDate(v?: string | null): string {
  if (!v) 
return '—'
  const [y, m, d] = String(v).slice(0, 10).split('-').map(Number)
  if (!y || !m || !d) 
return String(v)
  
return `${['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][m - 1]} ${d}, ${y}`
}
function toDateInput(v?: string | null): string {
  return v ? String(v).slice(0, 10) : ''
}

function openEditDialog(circuit: Circuit) {
  editingCircuit.value = circuit
  activeSection.value = 'sec-identity'
  form.value = {
    site_id: circuit.site_id,
    isp_provider_id: circuit.isp_provider_id,
    isp_name: circuit.isp_name,
    circuit_type: circuit.circuit_type,
    sla_target_pct: circuit.sla_target_pct ?? null,
    contract_down_mbps: circuit.contract_down_mbps ?? null,
    contract_up_mbps: circuit.contract_up_mbps ?? null,
    ip_assignment: circuit.ip_assignment ?? 'static',
    monitor_via: circuit.monitor_via ?? 'icmp',
    wan_interface: circuit.wan_interface ?? '',
    ping_target: circuit.ping_target ?? '8.8.8.8',
    circuit_id: circuit.circuit_id,
    account_number: circuit.account_number ?? '',
    support_phone: circuit.support_phone ?? '',
    monitored_ip: circuit.monitored_ip,
    subnet: circuit.subnet ?? '',
    gateway_ip: circuit.gateway_ip ?? '',
    lec_name: circuit.lec_name ?? '',
    lec_circuit_id: circuit.lec_circuit_id ?? '',
    notes: circuit.notes ?? '',
    install_date: toDateInput(circuit.install_date),
    contract_end_date: toDateInput(circuit.contract_end_date),
    contract_term_months: circuit.contract_term_months ?? null,
    shared_site_ids: circuit.shared_site_ids ?? [],
  }
  errorMessage.value = ''
  isDialogOpen.value = true
}

async function saveCircuit() {
  isSaving.value = true
  errorMessage.value = ''

  try {
    if (editingCircuit.value) {
      await api(`/api/circuits/${editingCircuit.value.id}`, {
        method: 'PUT',
        body: form.value,
      })
    }
    else {
      await api('/api/circuits', {
        method: 'POST',
        body: form.value,
      })
    }

    isDialogOpen.value = false
    await loadData()
  }
  catch (e: any) {
    // Surface the exact field that failed (Laravel 422 → { errors: { field: [msg] } })
    // instead of a generic message that hides which input to fix.
    const errs = e?.data?.errors as Record<string, string[]> | undefined

    errorMessage.value = errs
      ? Object.values(errs).flat().join(' ')
      : (e?.data?.message ?? 'Could not save the circuit. Check the fields and try again.')
  }
  finally {
    isSaving.value = false
  }
}

async function toggleMonitoring(circuit: Circuit) {
  const enabling = circuit.monitoring_enabled === false
  if (!enabling && !confirm(`Pause "${circuit.circuit_id}"? It stops pinging AND silences every alarm for this circuit — the WAN link, next-hop and IP-SLA on its uplink — until you resume it. Use for a flapping/backup link or a planned disconnect.`))
    return
  try {
    await api(`/api/circuits/${circuit.id}/monitoring`, { method: 'POST', body: { enabled: enabling } })
  }
  catch (e: any) {
    alert(`Could not change monitoring: ${e?.data?.message ?? e?.message ?? 'unknown error'}`)
    
return
  }
  await loadData()
}

async function deleteCircuit(circuit: Circuit) {
  if (!confirm(`Delete circuit "${circuit.circuit_id}"?`))
    return

  try {
    await api(`/api/circuits/${circuit.id}`, { method: 'DELETE' })
  }
  catch (e: any) {
    // Surface the real reason instead of failing silently.
    alert(`Could not delete circuit: ${e?.data?.message ?? e?.message ?? 'unknown error'}`)
    
return
  }
  await loadData()
}

const isHistoryOpen = ref(false)
const historyCircuit = ref<Circuit | null>(null)
const alerts = ref<CircuitAlert[]>([])
const isHistoryLoading = ref(false)
const savingAlertId = ref<number | null>(null)

const historyHeaders = [
  { title: 'Started', key: 'started_at' },
  { title: 'Ended', key: 'ended_at' },
  { title: 'Reason', key: 'cause', sortable: false },
  { title: 'Ticket Number', key: 'ticket_number' },
]

async function openHistory(circuit: Circuit) {
  historyCircuit.value = circuit
  isHistoryOpen.value = true
  isHistoryLoading.value = true
  alerts.value = await api<CircuitAlert[]>(`/api/circuits/${circuit.id}/alerts`)
  isHistoryLoading.value = false
}

// The merged outage history — every related alert (ping, WAN/IP-SLA, next-hop) in one
// dialog, with the true down-since envelope and flapping state.
const mergedHistoryOpen = ref(false)
const mergedHistoryCircuitId = ref<number | null>(null)
function openMergedHistory(circuit: Circuit) {
  mergedHistoryCircuitId.value = circuit.id
  mergedHistoryOpen.value = true
}

/** "925" → "15h 25m", "2010" → "1d 9h". Minutes → compact human duration. */
function fmtDur(min: number): string {
  if (!min || min < 1) 
return '<1m'
  const d = Math.floor(min / 1440); const h = Math.floor((min % 1440) / 60); const m = min % 60
  if (d > 0) 
return `${d}d ${h}h`
  if (h > 0) 
return `${h}h ${m}m`
  
return `${m}m`
}
function fmtWhen(iso: string | null): string {
  if (!iso) 
return '—'
  
return new Date(iso).toLocaleString(undefined, { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' })
}

async function saveTicketNumber(alert: CircuitAlert) {
  if (!historyCircuit.value)
    return

  savingAlertId.value = alert.id

  try {
    await api(`/api/circuits/${historyCircuit.value.id}/alerts/${alert.id}`, {
      method: 'PUT',
      body: { ticket_number: alert.ticket_number },
    })
  }
  finally {
    savingAlertId.value = null
  }
}

// The currently-open incident (if the circuit is down right now) and the last
// ISP ticket logged on any earlier outage — so a recurring issue can reference
// or reopen the prior ticket instead of starting from scratch.
const openHistoryAlert = computed(() => alerts.value.find(a => a.ended_at === null) ?? null)

const previousTicket = computed(() => {
  const withTicket = alerts.value.filter(a => a.ticket_number && a.id !== openHistoryAlert.value?.id)

  // The alerts endpoint returns newest-first, so the first match is the most recent.
  return withTicket.length ? withTicket[0].ticket_number : null
})

async function reusePreviousTicket() {
  const open = openHistoryAlert.value
  if (!open || !previousTicket.value)
    return

  open.ticket_number = previousTicket.value
  await saveTicketNumber(open)
}

onMounted(async () => {
  await loadData()

  // Deep-link by row id, used by the dashboard's "Go to circuit". The list is
  // client-side filtered and paged 25 at a time, so the row has to be searched
  // into view as well as expanded — landing on an unfiltered page 1 with nothing
  // selected is what made the button look like it opened the wrong circuit.
  const target = route.query.circuit
  if (typeof target === 'string' && target) {
    const match = circuits.value.find(c => String(c.id) === target)
    if (match) {
      search.value = match.circuit_id
      expanded.value = [match.id]

      return
    }
  }

  // Deep-link from global search / a dashboard anomaly: pre-filter, auto-expand the
  // matched circuit, and (if it came from an anomaly) highlight that anomaly row.
  const q = route.query.q
  if (typeof q === 'string' && q) {
    search.value = q

    const match = circuits.value.find(c => c.circuit_id.toLowerCase().includes(q.toLowerCase()))
    if (match)
      expanded.value = [match.id]
  }
  const wantAnom = Number(route.query.focusAnomaly)
  if (wantAnom)
    focusedAnomalyId.value = wantAnom
})
</script>

<template>
  <div>
    <div class="page-head">
      <div>
        <h4 class="text-h4 mb-1">
Circuits
</h4>
        <p class="text-body-2 text-medium-emphasis mb-0">
          WAN links per site — ISP, type, live status and response time.
        </p>
      </div>
      <VBtn v-if="auth.isAdmin"
prepend-icon="ri-add-line" @click="openCreateDialog">
        Add circuit
      </VBtn>
    </div>

    <!-- Counts are the status filter: one tile per answer an operator asks for. -->
    <div class="nx-tiles">
      <button type="button"
class="nx-tile" :class="{ 'is-on': statusFilter === null }" @click="statusFilter = null">
        <span>Circuits</span>
        <b>{{ typeScoped.length }}</b>
        <small>{{ typeFilter ? 'of this type' : 'all types' }}</small>
      </button>
      <button
        v-for="s in statusChips"
        :key="s.key"
        type="button"
        class="nx-tile"
        :class="[`nx-tile--${s.color}`, { 'is-on': statusFilter === s.key, 'is-zero': !statusCounts[s.key] }]"
        @click="statusFilter = statusFilter === s.key ? null : s.key"
      >
        <span><i />{{ s.label }}</span>
        <b>{{ statusCounts[s.key] }}</b>
        <small>{{ typeScoped.length ? Math.round(statusCounts[s.key] / typeScoped.length * 100) : 0 }}% of circuits</small>
      </button>
    </div>

    <ListTabs v-model="typeFilter"
:tabs="typeTabs" class="mt-4" />

    <VCard class="list-surface">
      <!--
 Circuit-down banner: same at-a-glance alarm indicator as the device page,
      with the ISP + support line ready for the NOC to call. 
-->
      <VAlert
        v-if="downCircuits.length > 0"
        type="error"
        variant="tonal"
        prominent
        class="mx-4 mt-2"
        icon="ri-alarm-warning-line"
      >
        <div class="d-flex align-center justify-space-between flex-wrap ga-2">
          <div>
            <strong>{{ downCircuits.length }} circuit{{ downCircuits.length > 1 ? 's' : '' }} down</strong>
            —
            <span
              v-for="(c, i) in downCircuits.slice(0, 3)"
              :key="c.id"
            >{{ i > 0 ? ', ' : '' }}{{ c.isp_name }} {{ c.circuit_id }}</span>
            <span v-if="downCircuits.length > 3"> +{{ downCircuits.length - 3 }} more</span>
          </div>
          <div
            v-if="downCircuits[0]?.support_phone"
            class="text-body-2"
          >
            Call {{ downCircuits[0].isp_name }}: <strong>{{ downCircuits[0].support_phone }}</strong>
          </div>
        </div>
      </VAlert>

      <VCardText class="pb-0 d-flex flex-wrap align-center ga-4">
        <VTextField
          v-model="search"
          placeholder="Search circuit ID, ISP, IP, or site…"
          prepend-inner-icon="ri-search-line"
          density="compact"
          hide-details
          clearable
          style="max-width: 380px;"
        />
      </VCardText>

      <VDataTable
        v-model:expanded="expanded"
        v-model:sort-by="circuitSort"
        :headers="headers"
        :items="filteredRows"
        :items-per-page="25"
        :loading="isLoading"
        :search="search"
        item-value="id"
        show-expand
        density="compact"
        class="cx-table nx-rows stack-sm"
        :cell-props="stackedCellProps"
      >
        <template #item.site_name="{ item }">
          <!--
 Severity rail, problem rows only — a healthy/paused circuit shows no line,
          so the eye goes straight to the ones that need attention. 
-->
          <span
            class="cx-stripe"
            :style="{
 background: item.monitoring_enabled === false ? 'transparent'
              : item.status === 'down' ? 'rgb(var(--v-theme-error))'
                : (item.transport_degraded || (!nocOnlyLoss(item) && (item.sustained_loss_pct ?? item.last_loss_pct ?? 0) >= 20)) ? 'rgb(var(--v-theme-warning))'
                  : 'transparent' 
}"
          />
          <span class="cx-site">{{ item.site_name }}</span>
          <span class="cx-isp">
            {{ circuitIspName(item) }}
            <VChip
              size="x-small"
              variant="tonal"
              :color="circuitTypeCode(item.circuit_type).color"
              :title="circuitTypeCode(item.circuit_type).label"
            >
              {{ circuitTypeCode(item.circuit_type).code }}
            </VChip>
          </span>
        </template>
        <template #item.status="{ item }">
          <!--
 Severity-cell status: a faint severity wash + inline tick, label and datum on
          one line. Down is click-to-outage; transport/degraded keep their tooltips. 
-->
          <span
            v-if="item.monitoring_enabled === false"
            class="cx-cell cx-cell-maint"
          >
            <span class="cx-tick"
style="background: rgb(var(--v-theme-secondary))" />
            <span class="cx-lbl"
style="color: rgba(var(--v-theme-on-surface), .6)">Maintenance</span>
          </span>
          <span
            v-else-if="item.status === 'down'"
            class="cx-cell cx-cell-error cursor-pointer"
            @click.stop="openOutage(item)"
          >
            <span class="cx-tick"
style="background: rgb(var(--v-theme-error))" />
            <span class="cx-lbl"
style="color: rgb(var(--v-theme-error))">Down</span>
          </span>
          <span
            v-else-if="item.transport_degraded"
            class="cx-cell cx-cell-warn"
            :title="`${item.transport_reason} — the EdgeConnect's IP-SLA/gateway alarm shows this WAN transport failing (tunnels drop) even though the gateway ICMP still answers 0% loss`"
          >
            <span class="cx-tick"
style="background: rgb(var(--v-theme-warning))" />
            <span class="cx-lbl"
style="color: rgb(var(--v-theme-warning))">Transport</span>
          </span>
          <span
            v-else-if="!nocOnlyLoss(item) && (item.sustained_loss_pct ?? item.last_loss_pct ?? 0) >= 20"
            class="cx-cell cx-cell-warn"
            :title="`Sustained packet loss ${item.sustained_loss_pct ?? item.last_loss_pct}% (median of recent polls) — still passing traffic but degraded`"
          >
            <span class="cx-tick"
style="background: rgb(var(--v-theme-warning))" />
            <span class="cx-lbl"
style="color: rgb(var(--v-theme-warning))">Degraded</span>
            <span class="cx-sub mono">{{ item.sustained_loss_pct ?? item.last_loss_pct }}%</span>
          </span>
          <span
            v-else
            class="cx-cell"
          >
            <span class="cx-tick"
style="background: rgb(var(--v-theme-success))" />
            <span class="cx-lbl"
style="color: rgba(var(--v-theme-on-surface), .68)">Up</span>
            <span
              v-if="(item.sustained_loss_pct ?? 0) > 0"
              class="cx-sub mono"
              style="color: rgb(var(--v-theme-warning))"
            >{{ item.sustained_loss_pct }}%</span>
          </span>
          <!-- True outage envelope: earliest still-open signal (not the loudest alarm's clock). -->
          <div
            v-if="item.outage?.down_since"
            class="outage-line text-caption cursor-pointer"
            :title="`Down since the earliest related signal (${fmtWhen(item.outage.down_since)}) — click for the full history`"
            @click.stop="openMergedHistory(item)"
          >
            <VIcon icon="ri-time-line"
size="12" />
            <span class="mono">{{ fmtDur(item.outage.down_min) }}</span>
            <span class="text-medium-emphasis">· since {{ fmtWhen(item.outage.down_since) }}</span>
            <span v-if="item.outage.escalated"
class="text-disabled">· hard-down {{ fmtDur(item.outage.hard_down_min) }}</span>
          </div>
          <VChip
            v-if="item.bounce?.flapping"
            size="x-small"
            color="warning"
            variant="tonal"
            class="mt-1 cursor-pointer"
            prepend-icon="ri-restart-line"
            :title="`This circuit is flapping — ${item.bounce.flaps} separate outages in the last ${item.bounce.window_h}h. Click for the history.`"
            @click.stop="openMergedHistory(item)"
          >
            Bouncing · {{ item.bounce.flaps }} in {{ item.bounce.window_h }}h
          </VChip>
        </template>
        <template #item.circuit_id="{ item }">
          <div class="cx-ckt">
            <CopyBtn :text="item.circuit_id"
class="cx-ckt-id mono text-no-wrap font-weight-medium" />
            <div class="cx-ckt-bw mono">
              <!--
 The contract already appears as the denominator in the Bandwidth
              column; only repeat it here when that column has nothing to show. 
-->
              <template v-if="!item.bandwidth?.mapped">
                <span v-if="item.contract_down_mbps || item.contract_up_mbps">{{ item.contract_down_mbps ?? '—' }}/{{ item.contract_up_mbps ?? '—' }} Mbps</span>
                <span v-else
class="text-disabled">—</span>
                <span class="cx-dot">·</span>
              </template>
              <!--
 Sustained loss is the median of recent polls, and it is the right
              headline: one bad probe should not shout. But `??` only falls through
              NULL, and a sustained figure of 0 is not null — so a circuit whose last
              probe lost 10% was rendering "0% loss". Fifteen circuits were doing it.
              The sustained number still leads; a non-zero last probe is named beside
              it rather than swallowed by it. 
-->
              <span :class="(item.sustained_loss_pct ?? 0) > 0 ? 'text-warning' : 'cx-loss-ok'">{{ item.sustained_loss_pct ?? item.last_loss_pct ?? 0 }}% loss now</span>
              <span
                v-if="(item.sustained_loss_pct ?? 0) === 0 && (item.last_loss_pct ?? 0) > 0"
                class="cx-lastloss"
                :title="`The most recent probe lost ${item.last_loss_pct}% of its packets. Not sustained across recent polls, so the circuit is not called degraded — but it is not zero either.`"
              >· {{ item.last_loss_pct }}% last probe</span>
              <!--
 How OFTEN, which the median cannot say. A circuit losing packets on
              half its probes with a median of 0 is the case this exists for. 
-->
              <span
                v-if="(item.loss_polls_pct ?? 0) > 0"
                :class="(item.loss_polls_pct ?? 0) >= 25 && !nocOnlyLoss(item) ? 'text-warning' : 'cx-lastloss'"
                :title="`Lost packets on ${item.loss_polls_pct}% of the last polls, worst ${item.loss_peak_pct}%. A median cannot show this — a circuit that is intermittently fine and broken has no typical value.`"
              >· earlier: {{ item.loss_polls_pct }}% of the last 20 checks lost packets<template v-if="item.loss_peak_pct"> (worst {{ item.loss_peak_pct }}%)</template><template v-if="nocOnlyLoss(item)"> from the NOC, {{ item.loss_standing === 'refuted' ? 'not on the circuit' : 'not confirmed' }}</template></span>
              <!--
 What the APPLIANCE measured on real traffic. The ICMP figures above
              are a ping at the carrier's gateway, and a router polices ICMP
              addressed to itself: #037 read 20% of polls lossy while the appliance
              carried 574,089 packets across that circuit and lost none. When these
              two disagree, this one is the wire. 
-->
              <span
                v-if="item.transport_loss_pct !== null && item.transport_loss_pct !== undefined"
                :class="(item.transport_loss_pct ?? 0) > 0 ? 'text-warning' : 'cx-transport-ok'"
                :title="`Measured by the SD-WAN appliance on ${item.transport_sample_pkts?.toLocaleString()} packets that actually crossed this circuit — not an ICMP probe at the carrier gateway.`"
              >· <strong>{{ item.transport_loss_pct }}%</strong> on real traffic</span>
              <span
                v-else-if="item.transport_measured_at"
                class="cx-lastloss"
                title="The appliance's tunnels on this circuit carried too little traffic to measure loss. Unmeasured, not clean."
              >· traffic loss not measured</span>

              <!-- Since when — on the row, because that is where the carrier call starts. -->
              <span v-if="item.degraded_since"
class="text-warning" :title="`Loss episode began ${formatDateTime(item.degraded_since)}`">· since {{ formatDateTime(item.degraded_since) }}</span>
            </div>
          </div>
        </template>
        <template #item.isp_ticket="{ item }">
          <div v-if="item.isp_ticket || item.dispatch_at"
class="cx-tkt">
            <CopyBtn v-if="item.isp_ticket"
:text="item.isp_ticket" :label="`#${item.isp_ticket}`" class="mono text-caption" />
            <LumenTicketStatus v-if="item.lumen_status"
:s="item.lumen_status" dense />
            <div v-if="item.dispatch_at"
class="text-caption text-warning">
              tech {{ formatDateTime(item.dispatch_at) }}
            </div>
          </div>
          <span v-else
class="text-disabled">—</span>
        </template>
        <template #item.bandwidth="{ item }">
          <div
            v-if="item.bandwidth?.mapped"
            class="cx-bw"
            :title="item.bandwidth.contract_known === false ? 'Measured on the WAN port. No contract speed on file, so there is no share-of-contract to show.' : undefined"
          >
            <!--
 Arrows rather than the words: "Down" would collide with the Status
            column's "Down", and the labels made the column too wide. 
-->
            <div class="cx-bw-row">
              <VIcon class="cx-bw-ico"
icon="ri-arrow-down-line" size="14" title="Download" />
              <span class="cx-bw-track"><i :style="{ width: barWidth(item.bandwidth.down_pct), background: bwColor(item.bandwidth.down_pct) }" /></span>
              <span class="cx-bw-val mono"
:style="{ color: bwColor(item.bandwidth.down_pct) }">{{ bwLabel(item.bandwidth.down_mbps, item.bandwidth.contract_down_mbps) }}</span>
            </div>
            <div class="cx-bw-row">
              <VIcon class="cx-bw-ico"
icon="ri-arrow-up-line" size="14" title="Upload" />
              <span class="cx-bw-track"><i :style="{ width: barWidth(item.bandwidth.up_pct), background: bwColor(item.bandwidth.up_pct) }" /></span>
              <span class="cx-bw-val mono"
:style="{ color: bwColor(item.bandwidth.up_pct) }">{{ bwLabel(item.bandwidth.up_mbps, item.bandwidth.contract_up_mbps) }}</span>
            </div>
          </div>
          <!-- Never a bare 0%: silence must not read as an idle circuit. -->
          <span v-else
class="cx-bw-none" :title="item.bandwidth?.reason ?? 'not measured'">{{ item.bandwidth?.reason ?? '—' }}</span>
        </template>
        <template #item.health="{ item }">
          <div class="d-flex align-center ga-3">
            <div style="width: 72px;">
              <Sparkline
                :points="circuitSparklines[item.id] ?? [null]"
                :color="sparkColorFor(item)"
              />
            </div>
            <span
              class="text-caption text-no-wrap"
              :class="latestLabel(item.id).timeout ? 'text-error font-weight-medium' : (latestLabel(item.id).missing ? 'text-disabled' : '')"
            >
              {{ latestLabel(item.id).text }}
            </span>
          </div>
        </template>
        <template #item.actions="{ item }">
          <div class="cx-actions">
            <VBtn
              icon="ri-line-chart-line"
              variant="text"
              size="small"
              title="Response time & packet-loss history"
              @click="openRtGraph(item)"
            />
            <VBtn
              icon="ri-history-line"
              variant="text"
              size="small"
              title="Full outage history — every related alert (ping, WAN, next-hop) in one view"
              @click="openMergedHistory(item)"
            />
            <VBtn
              v-if="auth.isAdmin"
              :icon="item.monitoring_enabled === false ? 'ri-play-circle-line' : 'ri-pause-circle-line'"
              :color="item.monitoring_enabled === false ? 'success' : undefined"
              variant="text"
              size="small"
              :title="item.monitoring_enabled === false ? 'Resume monitoring' : 'Pause — silence all alarms for this circuit (ping, WAN link, next-hop). Use for a flapping/backup link or planned disconnect.'"
              @click="toggleMonitoring(item)"
            />
            <VBtn
              v-if="auth.isAdmin"
              icon="ri-edit-line"
              variant="text"
              size="small"
              title="Edit circuit"
              @click="openEditDialog(item)"
            />
            <VBtn
              v-if="auth.isAdmin"
              icon="ri-delete-bin-line"
              variant="text"
              size="small"
              title="Delete circuit"
              @click="deleteCircuit(item)"
            />
          </div>
        </template>

        <!-- Full per-circuit detail: every unique field + ISP escalation + outage/ticket history -->
        <template #expanded-row="{ columns, item }">
          <tr>
            <td
              :colspan="columns.length"
              class="pa-0"
            >
              <div class="circuit-detail pa-4">
                <VRow>
                  <!-- Identity -->
                  <VCol cols="12"
md="7">
                    <div class="detail-kicker">
Circuit
</div>
                    <div class="detail-grid">
                      <div>
                        <div class="text-caption text-medium-emphasis">
Circuit ID
</div>
                        <CopyBtn :text="item.circuit_id"
class="font-weight-medium" />
                      </div>
                      <div>
                        <div class="text-caption text-medium-emphasis">
Account #
</div>
                        <CopyBtn v-if="item.account_number"
:text="item.account_number" />
                        <div v-else>
—
</div>
                      </div>
                      <div>
                        <div class="text-caption text-medium-emphasis">
Type
</div>
                        <div>{{ circuitTypeLabel(item.circuit_type) }}</div>
                      </div>
                      <div>
                        <div class="text-caption text-medium-emphasis">
Status
</div>
                        <div :class="item.status === 'down' ? 'text-error font-weight-medium' : ''">
                          {{ item.status === 'down' ? 'Down' : 'Up' }}
                        </div>
                      </div>
                      <div>
                        <div class="text-caption text-medium-emphasis">
IP assignment
</div>
                        <div class="text-uppercase">
{{ item.ip_assignment ?? 'static' }}
</div>
                      </div>
                      <div>
                        <div class="text-caption text-medium-emphasis">
                          {{ item.ip_assignment === 'dhcp' ? 'Current public IP' : 'Static public IP' }}
                        </div>
                        <CopyBtn v-if="item.monitored_ip"
:text="item.monitored_ip" />
                        <div v-else>
—
</div>
                      </div>
                      <div v-if="item.ip_assignment !== 'dhcp'">
                        <div class="text-caption text-medium-emphasis">
Subnet mask
</div>
                        <CopyBtn v-if="item.subnet"
:text="item.subnet" />
                        <div v-else>
—
</div>
                      </div>
                      <div v-if="item.ip_assignment !== 'dhcp' && item.gateway_ip">
                        <div class="text-caption text-medium-emphasis">
Gateway
</div>
                        <CopyBtn :text="item.gateway_ip" />
                      </div>
                      <div v-if="item.lec_name">
                        <div class="text-caption text-medium-emphasis">
LEC (last mile)
</div>
                        <div>
                          {{ item.lec_name }}<template v-if="item.lec_circuit_id">
· <CopyBtn :text="item.lec_circuit_id" />
</template>
                        </div>
                      </div>
                      <div>
                        <div class="text-caption text-medium-emphasis">
Site
</div>
                        <div>{{ siteName(item.site_id) }}</div>
                      </div>
                      <div>
                        <div class="text-caption text-medium-emphasis">
Last checked
</div>
                        <div>{{ item.last_checked_at ? formatDateTime(item.last_checked_at) : '—' }}</div>
                      </div>
                    </div>
                    <div
                      v-if="item.notes"
                      class="mt-2"
                    >
                      <div class="text-caption text-medium-emphasis">
Notes
</div>
                      <div class="text-body-2">
{{ item.notes }}
</div>
                    </div>
                  </VCol>

                  <!-- ISP escalation -->
                  <VCol cols="12"
md="5">
                    <div class="detail-kicker">
ISP escalation
</div>
                    <VCard variant="tonal"
class="pa-3 isp-card">
                      <div class="font-weight-medium mb-1">
                        {{ circuitIspName(item) }}
                      </div>
                      <div class="text-caption mb-2">
                        <VIcon icon="ri-customer-service-2-line"
size="14" />
                        <a :href="`tel:${circuitSupportPhone(item)}`">{{ circuitSupportPhone(item) }}</a>
                        <span class="text-medium-emphasis"> · support</span>
                      </div>
                      <template v-if="providerFor(item)">
                        <VDivider class="mb-2" />
                        <div class="text-body-2 font-weight-medium">
                          {{ providerFor(item)!.account_rep_name ?? 'No rep on file' }}
                        </div>
                        <div v-if="providerFor(item)!.account_rep_mobile"
class="text-caption">
                          <VIcon icon="ri-smartphone-line"
size="14" />
                          <a :href="`tel:${providerFor(item)!.account_rep_mobile}`">{{ providerFor(item)!.account_rep_mobile }}</a>
                        </div>
                        <div v-if="providerFor(item)!.account_rep_email"
class="text-caption">
                          <VIcon icon="ri-mail-line"
size="14" />
                          <a :href="`mailto:${providerFor(item)!.account_rep_email}`">{{ providerFor(item)!.account_rep_email }}</a>
                        </div>
                      </template>
                      <div class="d-flex ga-2 mt-3">
                        <VBtn
                          size="small"
                          variant="tonal"
                          prepend-icon="ri-line-chart-line"
                          @click="openRtGraph(item)"
                        >
                          Graph
                        </VBtn>
                        <!--
 Always offered, not only while the circuit is down: an ISP
                        books a truck against the CIRCUIT, and a dispatch agreed for
                        tomorrow on a circuit that is up right now had nowhere to be
                        recorded. Down keeps the loud red outage framing. 
-->
                        <VBtn
                          size="small"
                          :color="item.status === 'down' ? 'error' : undefined"
                          :variant="item.status === 'down' ? 'flat' : 'tonal'"
                          :prepend-icon="item.status === 'down' ? 'ri-alarm-warning-line' : 'ri-truck-line'"
                          @click="openOutage(item)"
                        >
                          {{ item.status === 'down' ? 'Manage outage' : 'ISP ticket / dispatch' }}
                        </VBtn>
                      </div>
                    </VCard>
                  </VCol>
                </VRow>

                <!-- Contract accountability: install / expiration, renewal history -->
                <VRow class="mt-2">
                  <VCol cols="12">
                    <div class="detail-kicker">
Contract
</div>
                    <VCard variant="tonal"
class="pa-3">
                      <div class="d-flex align-center flex-wrap ga-4">
                        <div>
                          <div class="text-caption text-medium-emphasis">
Installed
</div>
                          <div class="text-body-2">
{{ fmtDate(item.install_date) }}
</div>
                        </div>
                        <div>
                          <div class="text-caption text-medium-emphasis">
Expires
</div>
                          <div class="text-body-2">
{{ fmtDate(item.contract_end_date) }}
</div>
                        </div>
                        <div>
                          <div class="text-caption text-medium-emphasis">
Contract bandwidth
</div>
                          <div class="text-body-2">
{{ (item.contract_down_mbps || item.contract_up_mbps) ? `${item.contract_down_mbps ?? '—'} / ${item.contract_up_mbps ?? '—'} Mbps` : '—' }}
</div>
                        </div>
                        <VChip
                          v-if="item.contract_status && item.contract_status !== 'none'"
                          size="small"
                          :color="contractMeta[item.contract_status].color"
                          variant="flat"
                        >
                          {{ contractMeta[item.contract_status].label }}
                          <template v-if="item.days_to_expiry != null">
                            · {{ item.days_to_expiry >= 0 ? `${item.days_to_expiry}d left` : `${-item.days_to_expiry}d ago` }}
                          </template>
                        </VChip>
                        <VSpacer />
                        <VBtn
                          v-if="auth.isAdmin"
                          size="small"
                          color="primary"
                          variant="tonal"
                          prepend-icon="ri-refresh-line"
                          @click="openRenew(item)"
                        >
                          Renew
                        </VBtn>
                      </div>

                      <template v-if="(renewalsByCircuit[item.id] ?? []).length">
                        <VDivider class="my-3" />
                        <div class="text-caption text-medium-emphasis mb-1">
Renewal history
</div>
                        <div
                          v-for="r in renewalsByCircuit[item.id]"
                          :key="r.id"
                          class="d-flex align-center ga-2 text-body-2 py-1"
                        >
                          <VIcon icon="ri-arrow-right-line"
size="14" />
                          <span>{{ r.previous_end_date ?? '—' }} → <strong>{{ r.new_end_date }}</strong></span>
                          <span v-if="r.term_months"
class="text-caption text-medium-emphasis">· {{ r.term_months }}mo</span>
                          <span v-if="r.note"
class="text-caption text-medium-emphasis">· {{ r.note }}</span>
                          <VSpacer />
                          <span class="text-caption text-medium-emphasis">
                            {{ r.renewed_by_name ?? '—' }} · {{ formatDateTime(r.created_at) }}
                          </span>
                        </div>
                      </template>
                    </VCard>
                  </VCol>
                </VRow>

                <VRow class="mt-2">
                  <!-- Outage / ticket history — full width so the table isn't crunched -->
                  <VCol cols="12">
                    <div class="detail-kicker">
                      Outage &amp; ISP ticket history
                      <span
                        v-if="openTicketFor(item.id)"
                        class="text-error"
                      >· open #{{ openTicketFor(item.id) }}</span>
                    </div>
                    <VChip
                      v-if="dispatchFor(item.id)"
                      size="x-small"
                      color="info"
                      variant="tonal"
                      class="mb-2"
                      prepend-icon="ri-calendar-schedule-line"
                    >
                      Dispatch {{ formatDateTime(dispatchFor(item.id)!) }}
                    </VChip>

                    <VTable density="compact"
class="overview-table">
                      <thead>
                        <tr>
                          <th>Started</th>
                          <th>Ended</th>
                          <th>Reason</th>
                          <th>Ticket</th>
                        </tr>
                      </thead>
                      <tbody>
                        <tr
                          v-for="a in alertsFor(item.id).slice(0, 8)"
                          :key="a.id"
                        >
                          <td>{{ formatDateTime(a.started_at) }}</td>
                          <td>
                            <span v-if="a.ended_at"
                            >{{ formatDateTime(a.ended_at) }}</span>
                            <span
                              v-else
                              class="text-error font-weight-medium"
                            >ongoing</span>
                          </td>
                          <td>
                            <VChip
                              v-if="a.cause"
                              size="x-small"
                              :color="a.cause === 'packet_loss' ? 'warning' : 'error'"
                              variant="tonal"
                            >
                              {{ a.cause === 'packet_loss' ? 'Packet loss' : 'Hard down' }}<span v-if="a.detected_loss_pct != null"> · {{ a.detected_loss_pct }}%</span>
                            </VChip>
                            <span v-else
class="text-disabled">—</span>
                          </td>
                          <td>{{ a.ticket_number ? `#${a.ticket_number}` : '—' }}</td>
                        </tr>
                        <tr v-if="alertsFor(item.id).length === 0">
                          <td colspan="4"
class="text-center text-medium-emphasis py-3">
                            No outages recorded.
                          </td>
                        </tr>
                      </tbody>
                    </VTable>
                  </VCol>
                </VRow>

                <!--
 Anomalies: latency / packet-loss off baseline. Only shown when present;
                the deep-link target for a dashboard anomaly click on this circuit. 
-->
                <VRow v-if="anomsFor(item.id).length"
class="mt-2">
                  <VCol cols="12">
                    <div class="detail-kicker">
Anomalies off baseline
</div>
                    <VTable density="compact"
class="overview-table">
                      <thead>
                        <tr>
                          <th>Metric</th>
                          <th>Trend</th>
                          <th>Baseline → Observed</th>
                          <th>Deviation</th>
                          <th>Since</th>
                        </tr>
                      </thead>
                      <tbody>
                        <tr
                          v-for="an in anomsFor(item.id)"
                          :key="an.id"
                          :class="{ 'anom-focus-row': an.id === focusedAnomalyId }"
                        >
                          <td>
                            <span class="anom-stripe"
:style="{ background: zColor(an.z_score) }" />{{ an.metric }}
                          </td>
                          <td><Sparkline :points="an.series ?? []"
:color="zColor(an.z_score)" :width="72" :height="20" /></td>
                          <td>
                            <span class="text-medium-emphasis">{{ an.baseline?.toLocaleString() ?? '—' }}</span>
                            <VIcon icon="ri-arrow-right-line"
size="14" class="mx-1 text-medium-emphasis" />
                            <span :style="{ color: zColor(an.z_score) }">{{ an.observed?.toLocaleString() ?? '—' }}</span>
                            <VIcon :icon="an.direction === 'low' ? 'ri-arrow-down-line' : 'ri-arrow-up-line'"
size="14" class="ms-1" :style="{ color: zColor(an.z_score) }" />
                          </td>
                          <td>
                            <span class="font-weight-medium"
:style="{ color: zColor(an.z_score) }">{{ an.z_score >= 0 ? '+' : '' }}{{ an.z_score.toFixed(1) }}σ</span>
                          </td>
                          <td>{{ an.detected_at ? formatDateTime(an.detected_at) : '—' }}</td>
                        </tr>
                      </tbody>
                    </VTable>
                  </VCol>
                </VRow>

                <!-- Troubleshooting log: what Help Desk / NOC did (modem or ONT reboot…). -->
                <VRow class="mt-2">
                  <VCol cols="12"
md="7">
                    <div class="detail-kicker">
Troubleshooting notes
</div>
                    <TroubleshootingNotes
                      :endpoint="`/api/circuits/${item.id}/notes`"
                      :can-write="auth.canTroubleshoot"
                      placeholder="What did you do? e.g. Rebooted the cable modem / fiber ONT, link back after 4 min."
                    />
                  </VCol>
                </VRow>
              </div>
            </td>
          </tr>
        </template>
      </VDataTable>

      <div class="cx-hint">
        <VIcon icon="ri-information-line"
size="14" />
        Expand a row for full circuit detail · the chart icon opens response-time &amp; packet-loss history · pencil edits · ‖ pauses monitoring.
      </div>
    </VCard>

    <VDialog
      v-model="isDialogOpen"
      transition="slide-x-reverse-transition"
      content-class="nodus-drawer"
      scrollable
    >
      <VCard class="circuit-editor">
        <!-- header -->
        <div class="ce-head">
          <div class="ce-ic">
<VIcon icon="ri-plug-line" />
</div>
          <div class="ce-title">
            <h2>{{ editingCircuit ? 'Edit Circuit' : 'Add Circuit' }}</h2>
            <p v-if="editingCircuit">
{{ form.isp_name || 'ISP' }} · {{ form.circuit_id || '—' }}
</p>
            <p v-else>
Register a WAN circuit and how Nodus monitors it.
</p>
          </div>
          <div
            v-if="editingCircuit"
            class="ce-pill"
            :style="{
              color: editingCircuit.status === 'up' ? 'rgb(var(--v-theme-success))' : 'rgb(var(--v-theme-error))',
              background: editingCircuit.status === 'up' ? 'rgba(var(--v-theme-success),.12)' : 'rgba(var(--v-theme-error),.12)',
            }"
          >
            <span class="ce-dot" />{{ editingCircuit.status === 'up' ? 'Up' : 'Down' }}
          </div>
          <VBtn icon="ri-close-line"
variant="text" size="small" class="ce-x" @click="isDialogOpen = false" />
        </div>

        <VForm class="ce-form"
@submit.prevent="saveCircuit">
          <div class="ce-body">
            <!-- section rail -->
            <nav class="ce-rail">
              <button
v-for="s in formSections"
:key="s.id" type="button"
                      class="ce-rail-btn"
:class="{ on: activeSection === s.id }" @click="scrollToSection(s.id)"
>
                <span class="ce-rail-n">{{ s.n }}</span> {{ s.label }}
              </button>
            </nav>

            <!-- scrollable content -->
            <div ref="ceContent"
class="ce-content">
              <VAlert v-if="errorMessage"
type="error" variant="tonal" density="compact" class="mb-4">
{{ errorMessage }}
</VAlert>

              <!-- 1 Identity -->
              <section v-show="activeSection === 'sec-identity'"
id="sec-identity" class="ce-sect">
                <div class="ce-sh">
<span class="ce-num">01</span><h3>Identity</h3>
</div>
                <p class="ce-sub">
Which site this circuit serves and who provides it.
</p>
                <VRow dense>
                  <VCol cols="12">
                    <VAutocomplete
v-model="form.site_id"
:items="sites.map(s => ({ title: s.name, value: s.id }))"
                                   label="Site"
:menu-props="{ maxHeight: 320 }" auto-select-first placeholder="Type to search sites…" variant="outlined" density="comfortable"
/>
                  </VCol>
                  <VCol cols="12"
sm="6">
                    <VSelect
v-model="form.isp_provider_id"
:items="providers.map(p => ({ title: p.name, value: p.id }))"
                             label="ISP provider"
clearable variant="outlined" density="comfortable"
                             hint="Reuses the provider's saved support phone & contacts"
persistent-hint
/>
                  </VCol>
                  <VCol cols="12"
sm="6">
                    <VTextField
v-model="form.isp_name"
label="ISP name" :disabled="form.isp_provider_id !== null"
                                variant="outlined"
density="comfortable" hint="Auto-filled from the provider" persistent-hint
/>
                  </VCol>
                  <VCol cols="12"
sm="6">
                    <VTextField v-model="form.circuit_id"
label="Circuit ID" variant="outlined" density="comfortable" class="ce-mono" />
                  </VCol>
                  <VCol cols="12"
sm="6">
                    <VSelect
v-model="form.circuit_type"
:items="circuitTypeOptions" label="Circuit type"
                             variant="outlined"
density="comfortable"
/>
                  </VCol>
                </VRow>
              </section>

              <!-- 2 Connectivity -->
              <section v-show="activeSection === 'sec-conn'"
id="sec-conn" class="ce-sect">
                <div class="ce-sh">
<span class="ce-num">02</span><h3>Connectivity &amp; monitoring</h3>
</div>
                <p class="ce-sub">
How Nodus reaches and measures the circuit.
</p>
                <VRow dense>
                  <VCol cols="12"
sm="6">
                    <VSelect
v-model="form.ip_assignment"
label="IP assignment"
                             :items="[{ title: 'Static', value: 'static' }, { title: 'DHCP', value: 'dhcp' }]"
                             variant="outlined"
density="comfortable"
/>
                  </VCol>
                  <VCol cols="12"
sm="6">
                    <VSelect
v-model="form.monitor_via"
label="Monitor via"
                             :items="[{ title: 'Direct ICMP', value: 'icmp' }, { title: 'SD‑WAN sourced', value: 'sdwan' }]"
                             variant="outlined"
density="comfortable" persistent-hint
                             :hint="form.monitor_via === 'sdwan' ? 'Up/down from a ping out this WAN; the gateway ping still graphs loss and latency' : 'Up/down and graph from a ping to the gateway'"
/>
                  </VCol>
                  <VCol cols="12"
sm="6">
                    <VTextField
v-model="form.monitored_ip"
class="ce-mono"
                                :label="form.ip_assignment === 'dhcp' ? 'Current public IP (monitored)' : 'Static public IP (monitored)'"
                                variant="outlined"
density="comfortable"
/>
                  </VCol>
                  <VCol v-if="form.ip_assignment === 'static'"
cols="12" sm="6">
                    <VTextField v-model="form.gateway_ip"
label="Gateway IP" variant="outlined" density="comfortable" class="ce-mono" />
                  </VCol>
                  <VCol v-if="form.ip_assignment === 'static'"
cols="12">
                    <VTextField v-model="form.subnet"
label="Subnet" variant="outlined" density="comfortable" class="ce-mono" placeholder="e.g. 203.0.113.0/29" />
                  </VCol>
                  <VCol cols="12"
sm="6">
                    <VSelect
                      v-model="form.wan_interface"
                      :items="wanPortOptions"
                      label="WAN interface"
                      variant="outlined"
                      density="comfortable"
                      clearable
                      :loading="wanPortsLoading"
                      :hint="wanPortHint"
                      persistent-hint
                    />
                  </VCol>
                  <VCol v-if="form.monitor_via === 'sdwan'"
cols="12">
                    <div class="ce-cond">
                      <div class="ce-cond-lbl">
<VIcon icon="ri-corner-down-right-line"
size="14" /> SD‑WAN sourced ping
</div>
                      <VRow dense>
                        <VCol cols="12"
sm="6">
                          <VTextField
v-model="form.ping_target"
label="Ping target" variant="outlined" density="comfortable"
                                      class="ce-mono"
placeholder="8.8.8.8" hint="Public host to ping from the WAN" persistent-hint
/>
                        </VCol>
                      </VRow>
                    </div>
                  </VCol>
                </VRow>
              </section>

              <!-- 3 Contract -->
              <section v-show="activeSection === 'sec-contract'"
id="sec-contract" class="ce-sect">
                <div class="ce-sh">
<span class="ce-num">03</span><h3>Contract</h3>
</div>
                <p class="ce-sub">
What you pay for and hold the ISP to.
</p>
                <VRow dense>
                  <VCol cols="12"
sm="6">
                    <VTextField v-model="form.install_date"
label="Install date" type="date" variant="outlined" density="comfortable" />
                  </VCol>
                  <VCol cols="12"
sm="6">
                    <VTextField v-model="form.contract_end_date"
label="Contract expires" type="date" variant="outlined" density="comfortable" />
                  </VCol>
                  <VCol cols="6"
sm="4">
                    <VTextField
v-model.number="form.contract_down_mbps"
label="Download" type="number" min="0"
                                variant="outlined"
density="comfortable" class="ce-mono" suffix="Mbps" placeholder="300"
/>
                  </VCol>
                  <VCol cols="6"
sm="4">
                    <VTextField
v-model.number="form.contract_up_mbps"
label="Upload" type="number" min="0"
                                variant="outlined"
density="comfortable" class="ce-mono" suffix="Mbps" placeholder="20"
/>
                  </VCol>
                  <VCol cols="12"
sm="4">
                    <VTextField
v-model.number="form.sla_target_pct"
label="SLA target" type="number" step="0.1" min="0" max="100"
                                variant="outlined"
density="comfortable" class="ce-mono" suffix="%" clearable
                                :placeholder="`${slaDefaultForType(form.circuit_type)}`"
hint="Blank = 99.5% default" persistent-hint
/>
                  </VCol>
                </VRow>
              </section>

              <!-- 4 Carrier & contacts -->
              <section v-show="activeSection === 'sec-carrier'"
id="sec-carrier" class="ce-sect">
                <div class="ce-sh">
<span class="ce-num">04</span><h3>Carrier &amp; contacts</h3>
</div>
                <p class="ce-sub">
Last‑mile carrier (LEC) and who to call.
</p>
                <VRow dense>
                  <VCol cols="12"
sm="6">
                    <VTextField v-model="form.account_number"
label="Account number" variant="outlined" density="comfortable" class="ce-mono" />
                  </VCol>
                  <VCol cols="12"
sm="6">
                    <VTextField
v-if="form.isp_provider_id === null"
v-model="form.support_phone" label="Support phone"
                                variant="outlined"
density="comfortable" hint="Or pick an ISP provider to reuse a saved number" persistent-hint
/>
                    <VTextField
v-else
:model-value="providers.find(p => p.id === form.isp_provider_id)?.support_phone ?? '—'"
                                label="Support phone (from provider)"
readonly disabled variant="outlined" density="comfortable"
/>
                  </VCol>
                  <VCol cols="12"
sm="5">
                    <VTextField v-model="form.lec_name"
label="LEC name" placeholder="AT&T, Lumen…" variant="outlined" density="comfortable" />
                  </VCol>
                  <VCol cols="12"
sm="7">
                    <VTextField v-model="form.lec_circuit_id"
label="LEC circuit ID" variant="outlined" density="comfortable" class="ce-mono" />
                  </VCol>
                </VRow>
              </section>

              <!-- 5 Advanced -->
              <section v-show="activeSection === 'sec-advanced'"
id="sec-advanced" class="ce-sect">
                <div class="ce-sh">
<span class="ce-num">05</span><h3>Advanced</h3>
</div>
                <p class="ce-sub">
Shared uplinks and free‑form notes.
</p>
                <VRow dense>
                  <VCol cols="12">
                    <VSelect
v-model="form.shared_site_ids"
                             :items="sites.filter(s => s.id !== form.site_id).map(s => ({ title: s.name, value: s.id }))"
                             label="Also serves (shared uplink)"
multiple chips closable-chips clearable variant="outlined" density="comfortable"
                             hint="Other sites this circuit's internet feeds"
persistent-hint
/>
                  </VCol>
                  <VCol cols="12">
                    <VTextarea v-model="form.notes"
label="Notes" variant="outlined" rows="2" auto-grow density="comfortable" />
                  </VCol>
                </VRow>
              </section>
            </div>
          </div>

          <!-- footer -->
          <div class="ce-foot">
            <span class="ce-status">{{ form.site_id && form.circuit_id && form.monitored_ip ? 'Ready to save' : 'Site, Circuit ID and monitored IP are required' }}</span>
            <VBtn variant="text"
@click="isDialogOpen = false">
Cancel
</VBtn>
            <VBtn type="submit"
color="primary" :loading="isSaving">
{{ editingCircuit ? 'Save circuit' : 'Add circuit' }}
</VBtn>
          </div>
        </VForm>
      </VCard>
    </VDialog>

    <VDialog
      v-model="isHistoryOpen"
      max-width="700"
    >
      <VCard :title="`Alert History — ${historyCircuit?.circuit_id ?? ''}`">
        <template #append>
          <VBtn icon="ri-close-line" variant="text" size="small" aria-label="Close" @click="isHistoryOpen = false" />
        </template>
        <VCardText>
          <VAlert
            v-if="openHistoryAlert && previousTicket && !openHistoryAlert.ticket_number"
            type="info"
            variant="tonal"
            density="compact"
            class="mb-4"
          >
            <div class="d-flex align-center justify-space-between ga-3 flex-wrap">
              <span class="text-body-2">
                This circuit is down again with no ticket yet. The last ISP ticket was
                <strong>#{{ previousTicket }}</strong> — reference or reopen it.
              </span>
              <VBtn
                v-if="auth.isAdmin"
                size="small"
                variant="flat"
                color="primary"
                :loading="savingAlertId === openHistoryAlert.id"
                @click="reusePreviousTicket"
              >
                Reuse #{{ previousTicket }}
              </VBtn>
            </div>
          </VAlert>

          <VDataTable
            :headers="historyHeaders"
            :items="alerts"
            :loading="isHistoryLoading"
          >
            <template #item.started_at="{ item }">
              {{ formatDateTime(item.started_at) }}
            </template>
            <template #item.ended_at="{ item }">
              {{ item.ended_at ? formatDateTime(item.ended_at) : 'Ongoing' }}
            </template>
            <template #item.cause="{ item }">
              <VChip
                v-if="item.cause"
                size="x-small"
                :color="item.cause === 'packet_loss' ? 'warning' : 'error'"
                variant="tonal"
              >
                {{ item.cause === 'packet_loss' ? 'Packet loss' : 'Hard down' }}<span v-if="item.detected_loss_pct != null"> · {{ item.detected_loss_pct }}%</span>
              </VChip>
              <span v-else
class="text-disabled">—</span>
            </template>
            <template #item.ticket_number="{ item }">
              <VTextField
                v-if="auth.isAdmin"
                v-model="item.ticket_number"
                density="compact"
                variant="outlined"
                hide-details
                @blur="saveTicketNumber(item)"
              />
              <span v-else>{{ item.ticket_number ?? '—' }}</span>
              <VProgressCircular
                v-if="savingAlertId === item.id"
                indeterminate
                size="16"
                width="2"
                class="ms-2"
              />
            </template>
          </VDataTable>
        </VCardText>
      </VCard>
    </VDialog>

    <VDialog
      v-model="isRtGraphOpen"
      max-width="960"
    >
      <VCard :title="`${rtGraphCircuit?.isp_name ?? ''} ${rtGraphCircuit?.circuit_id ?? ''}`">
        <template #append>
          <VSelect
            v-model="rtGraphRange"
            :items="graphRangeOptions"
            density="compact"
            style="width: 140px;"
          />
          <VBtn icon="ri-close-line" variant="text" size="small" aria-label="Close" class="ms-2" @click="isRtGraphOpen = false" />
        </template>
        <VCardText>
          <!--
 SINCE WHEN. The first thing the carrier asks, and the one thing this dialog
          never used to say. Stamped by the poller at the crossing. 
-->
          <div v-if="rtGraphCircuit?.degraded_since"
class="cx-since mb-3">
            <VIcon icon="ri-error-warning-line"
size="16" :class="nocOnlyLoss(rtGraphCircuit) ? 'text-medium-emphasis' : 'text-warning'" />
            <span>
              <template v-if="nocOnlyLoss(rtGraphCircuit)">The NOC has seen loss toward this circuit's gateway</template><template v-else>Losing packets</template>
              since <strong>{{ formatDateTime(rtGraphCircuit.degraded_since) }}</strong>
              — lossy on {{ rtGraphCircuit.loss_polls_pct ?? 0 }}% of recent polls, worst {{ rtGraphCircuit.loss_peak_pct ?? 0 }}%.
              <template v-if="rtGraphCircuit.loss_standing === 'refuted'"><strong>Not on the circuit:</strong> the site appliance tested this WAN and found no loss. The NOC reaches the gateway across other carriers. Nothing to send the carrier.</template>
              <template v-else-if="rtGraphCircuit.loss_standing === 'pending'"><strong>Not confirmed on the circuit.</strong> The NOC reaches the gateway across other carriers. The loss test below, run from the site appliance, decides it.</template>
              <template v-else-if="rtGraphCircuit.loss_standing === 'confirmed'"><strong>Confirmed from the site appliance.</strong></template>
              <template v-else-if="rtGraphCircuit.loss_standing === 'local'"><strong>Both WANs at the site lost packets.</strong> Check our side first.</template>
            </span>
          </div>

          <div v-if="rtGraphCircuit?.watched_at"
class="cx-since mb-3">
            <VIcon icon="ri-flag-2-fill"
size="16" class="text-info" />
            <span>
              Under watch since <strong>{{ formatDateTime(rtGraphCircuit.watched_at) }}</strong>
              <template v-if="rtGraphCircuit.watched_by_name"> by {{ rtGraphCircuit.watched_by_name }}</template>
              <template v-if="rtGraphCircuit.watch_note"> — {{ rtGraphCircuit.watch_note }}</template>
            </span>
            <VBtn v-if="auth.canTroubleshoot"
size="small" variant="text" :loading="watchBusy" class="ms-auto" @click="setWatch(false)">
Stop watching
</VBtn>
          </div>
          <div v-else-if="auth.canTroubleshoot"
class="d-flex align-center ga-2 mb-3">
            <VTextField v-model="watchNote"
placeholder="Why watch it? (optional)" density="compact" hide-details variant="outlined" maxlength="500" style="max-width: 420px;" />
            <VBtn size="small"
variant="tonal" color="info" prepend-icon="ri-eye-line" :loading="watchBusy" @click="setWatch(true)">
Watch on dashboard
</VBtn>
          </div>

          <div class="text-caption text-medium-emphasis mb-2">
            Round-trip latency in milliseconds, with packet loss as amber bars on the right-hand axis. <span style="color:rgb(var(--v-theme-error));font-weight:600">Red</span> band = unreachable.
          </div>
          <div v-if="isRtGraphLoading"
class="d-flex justify-center pa-8">
            <VProgressCircular indeterminate />
          </div>
          <VueApexCharts
            v-else
            type="line"
            height="280"
            :options="rtChartOptions"
            :series="rtSeries"
          />

          <template v-if="pathMetrics.length">
            <VDivider class="my-4" />
            <div class="sec-hd mb-1">
SD-WAN path · {{ rtGraphCircuit?.wan_interface }}
</div>
            <div class="text-caption text-medium-emphasis mb-2">
              A ping out this circuit's own WAN port from the Silver Peak. It sees a fault past the carrier's gateway that the graph above cannot.
            </div>
            <VueApexCharts type="line"
height="220" :options="pathChartOptions" :series="pathSeries" />
          </template>

          <!--
 LOSS EPISODES. When each run began, ended, how often it lost and how badly.
          "Has it done this before" is the carrier's second question. 
-->
          <template v-if="episodes.length">
            <VDivider class="my-4" />
            <div class="sec-hd mb-2">
Loss episodes in this window
</div>
            <div class="cx-episodes">
              <div v-for="e in episodes"
:key="e.started_at" class="cx-episode" :class="{ 'cx-episode--on': e.ongoing }">
                <span class="mono text-caption">{{ episodeWhen(e) }}</span>
                <span class="text-caption">{{ minutesLabel(e.minutes) }}</span>
                <span class="text-caption text-warning">lossy {{ e.lossy_pct }}% of {{ e.polls }} polls · peak {{ e.peak_pct }}%</span>
              </div>
            </div>
          </template>

          <!--
 PATH. Which hop. Captured by the poller the moment the circuit crossed
          into loss, so it is on record while the loss is happening — and again on
          demand while you are on the phone. 
-->
          <VDivider class="my-4" />
          <div class="d-flex align-center flex-wrap ga-2 mb-2">
            <div class="sec-hd">
Path to {{ rtGraphCircuit?.monitored_ip ?? rtGraphCircuit?.gateway_ip ?? 'target' }}
</div>
            <VSpacer />
            <VSelect
              v-if="probes.length > 1"
              v-model="openProbeId"
              :items="probes.map(p => ({ title: `${formatDateTime(p.ran_at)} · ${p.trigger === 'auto' ? 'captured at loss' : (p.ran_by ?? 'manual')}`, value: p.id }))"
              density="compact"
hide-details style="max-width: 320px;"
            />
            <VBtn
              v-if="auth.canAct"
              size="small"
variant="tonal" color="primary" prepend-icon="ri-route-line"
              :loading="tracing"
@click="traceNow"
            >
              Trace now
            </VBtn>
          </div>
          <div class="text-caption text-medium-emphasis mb-2">
            Traced from the NOC. This is the NOC's route to the gateway across the internet; it does not cross this circuit.
            Only loss that reaches the last hop counts, and it is not evidence against the carrier on its own.
          </div>
          <VAlert v-if="traceError"
type="warning" variant="tonal" density="compact" class="mb-2">
{{ traceError }}
</VAlert>
          <template v-if="probes.length">
            <template v-for="probe in probes.filter(p => p.id === openProbeId)"
:key="probe.id">
              <div class="cx-probe-summary mb-2"
:class="probe.worst_hop ? 'cx-probe-summary--bad' : ''">
                {{ probe.summary }}
                <span class="text-caption text-disabled">· {{ probe.tool }}, {{ probe.cycles }} probes per hop, {{ formatDateTime(probe.ran_at) }}</span>
              </div>
              <div class="cx-hops">
                <table class="cx-hop-table">
                  <thead>
                    <tr><th>#</th><th>Hop</th><th class="text-end">
Loss
</th><th class="text-end">
Avg
</th><th class="text-end">
Best
</th><th class="text-end">
Worst
</th></tr>
                  </thead>
                  <tbody>
                    <tr v-for="h in probe.hops.filter(x => showAllHops || !x.rate_limited)"
:key="h.hop" :class="{ 'cx-hop--worst': probe.worst_hop === h.hop }">
                      <td class="mono text-disabled">
{{ h.hop }}
</td>
                      <td class="mono">
                        <template v-if="h.host">
{{ h.host }}<span v-if="h.ip"
class="text-disabled"> ({{ h.ip }})</span>
</template>
                        <template v-else-if="h.ip">
{{ h.ip }}
</template>
                        <span v-else
class="text-disabled">no reply</span>
                        <CopyBtn v-if="h.host || h.ip"
:text="h.host ?? h.ip ?? ''" label="" />
                      </td>
                      <td class="mono text-end"
:class="hopTone(h, probe)">
                        {{ h.loss_pct }}%
                        <span v-if="h.rate_limited"
class="cx-hop-note" title="This hop dropped probes addressed to itself, but every probe still reached the hops behind it. Routers deprioritise ICMP aimed at their own control plane — this is not traffic loss.">rate-limited</span>
                      </td>
                      <td class="mono text-end">
{{ h.avg_ms ?? '—' }}
</td>
                      <td class="mono text-end text-disabled">
{{ h.best_ms ?? '—' }}
</td>
                      <td class="mono text-end text-disabled">
{{ h.worst_ms ?? '—' }}
</td>
                    </tr>
                  </tbody>
                </table>
                <a v-if="probe.hops.some(x => x.rate_limited)"
href="#" class="text-caption" @click.prevent="showAllHops = !showAllHops">
                  {{ showAllHops ? 'Hide' : 'Show' }} {{ probe.hops.filter(x => x.rate_limited).length }} hops that only rate-limit pings to themselves
                </a>
              </div>
            </template>
          </template>
          <div v-else
class="text-caption text-medium-emphasis">
            No path recorded yet. One is captured automatically when the circuit crosses into loss<template v-if="auth.canAct">
, or trace it now
</template>.
          </div>

          <!-- ISP TICKET. The number, in the same place as the evidence for it. -->
          <VDivider class="my-4" />
          <div class="sec-hd mb-2">
ISP ticket
</div>
          <div class="d-flex align-center flex-wrap ga-2">
            <VTextField
              v-model="dialogTicket"
placeholder="Carrier ticket number" density="compact" hide-details
              variant="outlined"
class="ce-mono" style="max-width: 260px;" :readonly="!auth.canAct"
            />
            <VBtn v-if="auth.canAct"
size="small" color="primary" variant="tonal" :loading="dialogTicketSaving" @click="saveDialogTicket">
Save
</VBtn>
            <span v-if="rtGraphCircuit?.isp_provider?.support_phone"
class="text-caption text-medium-emphasis">
              <VIcon icon="ri-phone-line"
size="13" class="me-1" />{{ rtGraphCircuit.isp_provider.support_phone }}
            </span>
            <a v-if="rtGraphCircuit?.isp_provider?.ticket_url"
:href="rtGraphCircuit.isp_provider.ticket_url" target="_blank" rel="noopener" class="text-caption">carrier portal ↗</a>
          </div>
          <VAlert v-if="dialogTicketError"
type="error" variant="tonal" density="compact" class="mt-2">
{{ dialogTicketError }}
</VAlert>
          <div v-if="circuitTickets.length"
class="mt-3">
            <div v-for="t in circuitTickets"
:key="t.ticket_number + (t.opened_at ?? '')" class="cx-tk-hist">
              <span class="mono text-caption">#{{ t.ticket_number }}</span>
              <VChip size="x-small"
:color="t.open ? 'info' : 'secondary'" variant="tonal" label>
{{ t.open ? 'open' : 'closed' }}
</VChip>
              <span v-if="t.reason"
class="text-caption text-medium-emphasis">{{ t.reason }}</span>
              <span class="text-caption text-disabled">{{ t.opened_by || 'unknown' }} · {{ t.opened_at ? formatDateTime(t.opened_at) : '—' }}<template v-if="t.closed_at"> → closed {{ formatDateTime(t.closed_at) }}</template></span>
            </div>
          </div>

          <!--
 LUMEN NORA. The carrier's email agent. Nodus writes the message from what it
          already knows; a person reads it and clicks Send. Ticket numbers come back
          in the reply thread and are recorded here against the circuit. 
-->
          <!-- Proof for the carrier: loss measured from the site's own SD-WAN appliance. -->
          <LossTest
            v-if="rtGraphCircuit && auth.canTroubleshoot && /^wan\d{1,2}$/i.test(rtGraphCircuit.wan_interface ?? '')"
            :key="rtGraphCircuit.id"
:circuit-id="rtGraphCircuit.id" class="mt-3"
          />
          <template v-if="noraHandles(rtGraphCircuit)">
            <div class="d-flex align-center flex-wrap ga-2 mt-3">
              <span class="text-caption text-medium-emphasis me-1">Lumen NORA</span>
              <VBtn v-if="auth.canAct"
size="small" variant="tonal" color="primary" prepend-icon="ri-mail-send-line" @click="openNora('open_ticket')">
Open repair ticket
</VBtn>
              <VBtn v-if="auth.canAct"
size="small" variant="tonal" prepend-icon="ri-stethoscope-line" @click="openNora('check_service')">
Ask Lumen to check
</VBtn>
              <VBtn v-if="auth.canAct"
size="small" variant="text" prepend-icon="ri-bar-chart-line" @click="openNora('utilization')">
Utilization
</VBtn>
              <VBtn v-if="auth.canAct"
size="small" variant="text" prepend-icon="ri-tools-line" @click="openNora('maintenance')">
Maintenance
</VBtn>
              <VBtn v-if="auth.canAct && rtGraphCircuit?.isp_ticket"
size="small" variant="text" @click="openNora('status')">
Status
</VBtn>
              <VBtn v-if="auth.canAct && rtGraphCircuit?.isp_ticket"
size="small" variant="text" @click="openNora('escalate')">
Escalate
</VBtn>
            </div>
            <LumenTicketStatus v-if="rtGraphCircuit?.lumen_status"
:s="rtGraphCircuit.lumen_status" class="mt-2" />
            <div v-if="noraRequests.length"
class="mt-2">
              <div v-for="r in noraRequests"
:key="r.id" class="cx-tk-hist">
                <VIcon icon="ri-mail-line"
size="13" class="text-medium-emphasis" />
                <span class="text-caption">{{ noraKindLabel(r.kind) }}</span>
                <span class="text-caption text-disabled">{{ r.sent_by || '—' }} · {{ formatDateTime(r.sent_at) }}</span>
                <template v-if="r.ticket_number">
                  <VChip size="x-small"
color="info" variant="tonal" label>
#{{ r.ticket_number }}
</VChip>
                </template>
                <template v-else-if="auth.canAct && r.kind === 'open_ticket'">
                  <VTextField v-model="noraTicketInput[r.id]"
placeholder="Ticket # from NORA's reply" density="compact" hide-details variant="outlined" class="ce-mono" style="max-width: 220px;" @keyup.enter="recordNoraTicket(r)" />
                  <VBtn size="x-small"
variant="tonal" @click="recordNoraTicket(r)">
Record
</VBtn>
                </template>
                <span v-else-if="!r.replies?.length"
class="text-caption text-disabled">awaiting reply</span>
                <!-- NORA's replies, read from the NOC mailbox. -->
                <div v-for="rp in r.replies ?? []"
:key="rp.id" class="nora-reply">
                  <span class="text-caption text-medium-emphasis">Reply · {{ formatDateTime(rp.received_at) }}</span>
                  <!-- Mail that landed in this thread but was not proven to be from Lumen. -->
                  <VChip v-if="rp.authenticated === false"
size="x-small" color="warning" variant="tonal" label class="ms-1" :title="`From ${rp.from_address ?? 'unknown'}. Not verified as Lumen: do not act on it.`">
Not verified as Lumen
</VChip>
                  <VChip v-if="rp.ticket_number && rp.authenticated !== false"
size="x-small" color="info" variant="tonal" label class="ms-1">
#{{ rp.ticket_number }}
</VChip>
                  <div class="nora-reply-body text-caption">
{{ rp.body }}
</div>
                </div>
              </div>
            </div>
          </template>

          <!--
 BANDWIDTH. One chart — live while Live is on, history otherwise. The two
          used to render together, identical, with the legend as the only filter. 
-->
          <VDivider class="my-5" />
          <div class="d-flex align-center flex-wrap ga-3 mb-2">
            <span class="text-caption text-medium-emphasis">
              Throughput against the contract — measured on the appliance WAN port, not the circuit itself.
            </span>
            <VSpacer />
            <div class="list-pills">
              <button v-for="d in (['both', 'down', 'up'] as const)"
:key="d" type="button" class="list-pill" :class="{ 'list-pill--on': bwDirection === d }" @click="bwDirection = d">
                {{ d === 'both' ? 'Both' : d === 'down' ? 'Download' : 'Upload' }}
              </button>
            </div>
            <div v-if="bwHistory?.mapped"
class="d-flex align-center ga-3 flex-shrink-0">
              <span class="text-caption">
                Peak <span class="mono font-weight-medium">{{ bwHistory.peak_down ?? '—' }}</span> down
                · <span class="mono font-weight-medium">{{ bwHistory.peak_up ?? '—' }}</span> up Mbps
              </span>
              <VBtn
                :color="bwLiveOn ? 'error' : undefined"
                :variant="bwLiveOn ? 'flat' : 'tonal'"
                size="x-small"
                :prepend-icon="bwLiveOn ? 'ri-stop-circle-line' : 'ri-play-circle-line'"
                @click="toggleBwLive"
              >
                {{ bwLiveOn ? 'Stop' : 'Live' }}
              </VBtn>
            </div>
          </div>

          <VAlert v-if="bwLiveError"
type="warning" variant="tonal" density="compact" class="mb-2">
            Live reading unavailable — {{ bwLiveError }}. The graph below is the polled history.
          </VAlert>
          <template v-if="bwLiveOn">
            <div v-if="!bwLiveDown.length"
class="d-flex align-center ga-2 text-caption text-medium-emphasis pa-4">
              <VProgressCircular indeterminate
size="16" width="2" />
              Reading the appliance… the first rate appears after the second sample.
            </div>
            <VueApexCharts
              v-else
              type="area"
              height="220"
              :options="bwChartOptions"
              :series="bwLiveSeries"
            />
          </template>
          <template v-else>
            <div v-if="bwLoading"
class="d-flex justify-center pa-8">
              <VProgressCircular indeterminate />
            </div>
            <VAlert v-else-if="!bwHistory?.mapped"
type="info" variant="tonal" density="compact">
              No bandwidth for this circuit — {{ bwHistory?.reason ?? 'not measured' }}.
              Set its WAN interface on the circuit to start measuring.
            </VAlert>
            <VAlert v-else-if="!bwHistory.points.length"
type="info" variant="tonal" density="compact">
              No traffic samples in this window yet.
            </VAlert>
            <VueApexCharts
              v-else
              type="area"
              height="260"
              :options="bwChartOptions"
              :series="bwSeries"
            />
          </template>
        </VCardText>
      </VCard>
    </VDialog>

    <CircuitOutageDialog
      v-model="isOutageOpen"
      :circuit="outageCircuit"
      @updated="onOutageUpdated"
    />

    <!-- NORA compose. What is shown is exactly what is sent. -->
    <NoraComposeDialog v-model="noraDialog"
:circuit-id="rtGraphCircuit?.id ?? null" :kind="noraKind" @sent="onNoraSent" />

    <!-- Full merged outage history: circuit + WAN/IP-SLA + next-hop, one timeline -->
    <CircuitHistoryDialog
      v-model="mergedHistoryOpen"
      :circuit-id="mergedHistoryCircuitId"
    />

    <!-- Renew contract (admin) — new end date or a term, logged to the trail -->
    <VDialog v-model="isRenewOpen"
transition="slide-x-reverse-transition" content-class="nodus-drawer nodus-drawer--sm">
      <VCard :title="`Renew Contract — ${renewCircuit?.circuit_id ?? ''}`">
        <template #append>
          <VBtn icon="ri-close-line" variant="text" size="small" aria-label="Close" @click="isRenewOpen = false" />
        </template>
        <VCardText class="d-flex flex-column ga-4 pt-2">
          <div class="text-caption text-medium-emphasis">
            Current expiration: <strong>{{ fmtDate(renewCircuit?.contract_end_date) }}</strong>.
            Enter a new date, or a term in months to compute it from the current end.
          </div>
          <VTextField v-model="renewForm.new_end_date"
label="New expiration date" type="date" hide-details />
          <div class="text-caption text-center text-disabled">
— or —
</div>
          <VTextField v-model.number="renewForm.term_months"
label="Renew for (months)" type="number" placeholder="36" hide-details />
          <VTextField v-model="renewForm.note"
label="Note (optional)" placeholder="Renewed at same MRC, PO #…" hide-details />
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn variant="text"
@click="isRenewOpen = false">
Cancel
</VBtn>
          <VBtn color="primary"
:loading="isRenewing" @click="submitRenew">
Renew
</VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </div>
</template>

<style scoped>
/* --- circuit editor (sectioned dialog) --- */
.circuit-editor { display: flex; flex-direction: column; height: 100%; max-height: 100%; border-radius: 0; }
.ce-head { display: flex; align-items: center; gap: 12px; padding: 16px 20px; border-bottom: 1px solid rgba(var(--v-theme-on-surface), .1); }
.ce-ic { width: 38px; height: 38px; border-radius: 10px; display: grid; place-items: center; background: rgba(var(--v-theme-primary), .14); color: rgb(var(--v-theme-primary)); flex-shrink: 0; }
.ce-title { flex: 1; min-width: 0; }
.ce-title h2 { font-size: 18px; font-weight: 800; letter-spacing: -.01em; margin: 0; line-height: 1.2; }
.ce-title p { margin: 1px 0 0; font-size: 12.5px; color: rgba(var(--v-theme-on-surface), .6); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.ce-pill { display: flex; align-items: center; gap: 6px; padding: 5px 11px; border-radius: 16px; font-size: 11.5px; font-weight: 600; flex-shrink: 0; }
.ce-dot { width: 6px; height: 6px; border-radius: 50%; background: currentColor; }
.ce-x { flex-shrink: 0; }
/* Full-height chain so content scrolls and the footer pins to the drawer bottom. */
.ce-form { display: flex; flex-direction: column; flex: 1; min-height: 0; }
/* Body is a single column now; sections navigate via the chip bar, not a rail. */
.ce-body { display: flex; flex-direction: column; min-height: 0; flex: 1; }
.ce-rail { display: flex; gap: 7px; padding: 12px 18px; border-bottom: 1px solid rgba(var(--v-theme-on-surface), .1); background: rgba(var(--v-theme-on-surface), .02); overflow-x: auto; flex-shrink: 0; }
.ce-rail-btn { display: flex; align-items: center; white-space: nowrap; border: 1px solid rgba(var(--v-theme-on-surface), .16); background: none; font: inherit; font-size: 12.5px; font-weight: 600; color: rgba(var(--v-theme-on-surface), .6); padding: 7px 13px; border-radius: 16px; cursor: pointer; }
.ce-rail-btn:hover { color: rgb(var(--v-theme-on-surface)); }
.ce-rail-btn.on { background: rgba(var(--v-theme-primary), .14); color: rgb(var(--v-theme-primary)); border-color: transparent; }
.ce-rail-n { display: none; }
.ce-content { padding: 18px 22px 8px; overflow-y: auto; flex: 1; }
.ce-sect { margin-bottom: 24px; scroll-margin-top: 8px; }
.ce-sh { display: flex; align-items: baseline; gap: 9px; }
.ce-sh h3 { font-size: 14.5px; font-weight: 750; margin: 0; letter-spacing: -.01em; }
.ce-num { font-family: 'IBM Plex Mono', monospace; font-size: 11px; color: rgba(var(--v-theme-on-surface), .4); }
.ce-sub { font-size: 12px; color: rgba(var(--v-theme-on-surface), .55); margin: 2px 0 12px; }
.ce-cond { border-left: 2px solid rgba(var(--v-theme-primary), .5); padding: 4px 0 4px 14px; margin-top: 2px; }
.ce-cond-lbl { font-size: 11.5px; color: rgb(var(--v-theme-primary)); font-weight: 600; margin-bottom: 8px; display: flex; align-items: center; gap: 6px; }
.ce-mono :deep(input) { font-family: 'IBM Plex Mono', monospace; }
.ce-foot { display: flex; align-items: center; gap: 10px; padding: 13px 20px; border-top: 1px solid rgba(var(--v-theme-on-surface), .1); background: rgba(var(--v-theme-on-surface), .02); }
.ce-status { font-size: 12px; color: rgba(var(--v-theme-on-surface), .6); margin-right: auto; }
@media (max-width: 640px) { .ce-rail { padding: 10px 14px; } }

.cursor-pointer {
  cursor: pointer;
}
.circuit-detail {
  background: rgba(var(--v-theme-on-surface), 0.015);
  border-block-start: 2px solid rgb(var(--v-theme-primary));
  padding-block: 22px !important;
}

/* Section header inside the expanded row — small caps kicker with a hairline. */
.detail-kicker {
  font-size: 0.68rem;
  font-weight: 700;
  letter-spacing: 0.07em;
  text-transform: uppercase;
  color: rgba(var(--v-theme-on-surface), 0.5);
  padding-block-end: 8px;
  margin-block-end: 14px;
  border-block-end: 1px solid rgba(var(--v-theme-on-surface), 0.09);
}

/* Reflow the identity pairs by width instead of forcing a cramped 2-up. */
.detail-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
  gap: 16px 30px;
}
.detail-grid > div .text-caption { margin-block-end: 2px; }

.isp-card { max-inline-size: 440px; }

.overview-table :deep(th) {
  font-size: 0.7rem;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  opacity: 0.6;
}
.overview-table :deep(td),
.overview-table :deep(th) { white-space: nowrap; }
.anom-stripe {
  display: inline-block;
  width: 3px;
  height: 13px;
  vertical-align: middle;
  margin-inline-end: 8px;
  border-radius: 2px;
}
.anom-focus-row > td { background: rgba(var(--v-theme-warning), 0.14); }
.anom-focus-row { animation: anom-pulse 1.6s ease-out 2; }
@keyframes anom-pulse {
  0%, 100% { background: transparent; }
  30% { background: rgba(var(--v-theme-warning), 0.22); }
}
.circuit-detail a {
  color: rgb(var(--v-theme-primary));
  text-decoration: none;
}

/* --- circuits list re-skin: flat NOC-operator table --- */
.mono {
  font-family: 'IBM Plex Mono', ui-monospace, monospace;
  font-variant-numeric: tabular-nums;
}

/* Panelled header row, quiet hover — reads like an operator console, not a card. */
.cx-table :deep(thead th) {
  text-transform: uppercase;
  font-size: 0.62rem !important;
  letter-spacing: 0.1em;
  font-weight: 700;
  color: rgba(var(--v-theme-on-surface), 0.5) !important;
  background: rgba(var(--v-theme-on-surface), 0.025);
}
.cx-table :deep(tbody td) { position: relative; }
.cx-table :deep(tbody tr:hover) { background: rgba(var(--v-theme-on-surface), 0.02); }

/* Severity rail on the row's leading edge — full height, thin, problem rows only
   (the colour is set transparent on healthy/paused rows, so no line shows). */
.cx-stripe {
  position: absolute;
  inset-block: 0;
  inset-inline-start: 0;
  inline-size: 2px;
}
.cx-site { display: inline-block; }

/* Severity-cell status: faint tinted wash + a 3px tick, label + mono datum inline. */
.cx-cell {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding-block: 4px;
  padding-inline: 8px 10px;
  border-radius: 7px;
  line-height: 1.2;
}
.cx-cell-error { background: rgba(var(--v-theme-error), 0.1); }
.cx-cell-warn { background: rgba(var(--v-theme-warning), 0.1); }
.cx-cell-maint { background: rgba(var(--v-theme-secondary), 0.1); }
.cx-tick { inline-size: 3px; block-size: 14px; border-radius: 2px; flex-shrink: 0; }
.cx-lbl { font-size: 11.5px; font-weight: 700; letter-spacing: 0.04em; text-transform: uppercase; white-space: nowrap; }
.cx-sub { font-size: 11.5px; color: rgba(var(--v-theme-on-surface), 0.62); white-space: nowrap; }
/* Outage clock sits under the status pill with a determined gap, aligned as a row. */
.outage-line { display: flex; align-items: center; gap: 4px; margin-block-start: 6px; }

/* Circuit identity + contract bandwidth · loss (mockup's Bandwidth·loss datum). */
.cx-ckt { line-height: 1.25; padding-block: 3px; }
.cx-ckt-id { font-size: 0.82rem; }
.cx-ckt-bw {
  font-size: 0.7rem;
  color: rgba(var(--v-theme-on-surface), 0.6);
  margin-block-start: 1px;
}
.cx-ckt-bw .cx-dot { color: rgba(var(--v-theme-on-surface), 0.35); margin-inline: 3px; }
/* Circuit bandwidth: two thin meters, download over upload. */
.cx-bw { display: flex; flex-direction: column; gap: 6px; }
.cx-bw-row { display: flex; align-items: center; gap: 8px; }
.cx-bw-ico { flex-shrink: 0; color: rgba(var(--v-theme-on-surface), .5); }
.cx-bw-track {
  flex: 1;
  block-size: 6px;
  border-radius: 3px;
  background: rgba(var(--v-theme-on-surface), .09);
  overflow: hidden;
}
.cx-bw-track i { display: block; block-size: 100%; border-radius: 3px; }
.cx-bw-val { font-size: 11px; inline-size: 64px; text-align: end; white-space: nowrap; }
.cx-bw-none { font-size: 11.5px; color: rgba(var(--v-theme-on-surface), .38); }
.cx-loss-ok { color: rgba(var(--v-theme-on-surface), .55); }
.cx-since {
  display: flex; align-items: center; gap: 8px; padding: 8px 12px; font-size: 13px;
  border-inline-start: 3px solid rgb(var(--v-theme-warning)); background: rgba(var(--v-theme-warning), .07);
}
.cx-episodes { display: flex; flex-direction: column; gap: 4px; }
.cx-episode {
  display: grid; grid-template-columns: 1fr auto auto; gap: 14px; align-items: center;
  padding: 6px 10px; border-inline-start: 2px solid rgba(var(--v-theme-on-surface), .2);
}
.cx-episode--on { border-inline-start-color: rgb(var(--v-theme-warning)); background: rgba(var(--v-theme-warning), .05); }
.cx-probe-summary { font-size: 13px; padding: 8px 12px; background: rgba(var(--v-theme-on-surface), .04); border-inline-start: 3px solid rgba(var(--v-theme-on-surface), .3); }
.cx-probe-summary--bad { border-inline-start-color: rgb(var(--v-theme-error)); background: rgba(var(--v-theme-error), .06); }
.cx-hops { overflow-x: auto; }
.cx-hop-table { inline-size: 100%; border-collapse: collapse; font-size: 12.5px; }
.cx-hop-table th { text-align: start; font-size: 10.5px; letter-spacing: .06em; text-transform: uppercase; color: rgba(var(--v-theme-on-surface), .55); padding: 4px 8px; }
.cx-hop-table td { padding: 5px 8px; border-block-start: 1px solid rgba(var(--v-theme-on-surface), .06); white-space: nowrap; }
.cx-hop-note { display: inline-block; margin-inline-start: 6px; font-size: 9.5px; text-transform: uppercase; letter-spacing: .05em;
  padding: 1px 5px; border-radius: 4px; background: rgba(var(--v-theme-on-surface), .07); color: rgba(var(--v-theme-on-surface), .5); cursor: help; }
.cx-hop--worst td { background: rgba(var(--v-theme-error), .08); }
.cx-tk-hist { display: flex; align-items: center; flex-wrap: wrap; gap: 8px; padding: 6px 0; border-block-start: 1px solid rgba(var(--v-theme-on-surface), .08); }
/* Not an alarm colour: a single lossy probe is worth seeing, not worth shouting. */
.cx-lastloss { color: rgba(var(--v-theme-warning), .85); }
/* Clean on real traffic is the one genuinely reassuring number on this row, and
   the only one earned by packets rather than by an ICMP probe at a policer. */
.cx-transport-ok { color: rgba(var(--v-theme-success), .9); }
.cx-tkt { display: flex; flex-direction: column; gap: 2px; }

/* Bordered-square action cluster. */
.cx-actions {
  display: flex;
  flex-wrap: nowrap;
  align-items: center;
  justify-content: flex-end;
  gap: 3px;
}
.cx-actions :deep(.v-btn) {
  inline-size: 26px;
  block-size: 26px;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 6px;
}
.cx-actions :deep(.v-btn:hover) { border-color: rgba(var(--v-theme-on-surface), 0.3); }

/* Fit-to-width: kill the horizontal scrollbar the operator disliked. Auto table
   layout lets the response sparkline and the action cluster stretch the row past
   the viewport, so we pin a fixed layout with explicit column widths that sum
   under the container, tighten the default 16px gutters, and let long site names
   / circuit IDs ellipsis instead of forcing overflow. */
.cx-table :deep(table) { table-layout: fixed; width: 100%; }
.cx-table :deep(td),
.cx-table :deep(th) { padding-inline: 10px !important; }
/* Determined vertical rhythm: every row cell clears the divider lines by a fixed
   10px, so pills/labels never touch the line above or below them. */
.cx-table :deep(tbody td) { padding-block: 10px !important; }
.cx-site, .cx-ckt-id { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 100%; }

/* Footer affordance hint. */
.cx-hint {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 9px 16px;
  border-block-start: 1px solid rgba(var(--v-theme-on-surface), 0.09);
  color: rgba(var(--v-theme-on-surface), 0.5);
  font-size: 0.72rem;
}
.nora-reply { flex-basis: 100%; padding-inline-start: 20px; }
.nora-reply-body { white-space: pre-wrap; display: -webkit-box; -webkit-line-clamp: 4; -webkit-box-orient: vertical; overflow: hidden; opacity: .8; }

/* Next-generation look: labels and column heads in sentence case. */
.detail-kicker,
.overview-table :deep(th),
.cx-table :deep(thead th),
.cx-lbl,
.cx-hop-table th { text-transform: none; letter-spacing: 0; font-size: 12px; font-weight: 500; }
</style>
