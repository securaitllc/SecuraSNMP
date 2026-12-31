<script setup lang="ts">
import { api } from '@/composables/useApi'
import { lastKnown, rememberLast } from '@/composables/useLastKnown'
import { useChartMode } from '@/composables/useChartTheme'
import { useAuthStore } from '@/stores/auth'
import { easternChartMs, formatDateTime } from '@/utils/datetime'
import type { Device, DeviceAlarm, DeviceInterface, DeviceMetric, InterfaceAlert, InterfaceMetric, NextHopAlert, Site, SshCredential, Tunnel, TunnelAlert, TunnelMetric } from '@/types/models'

// ApexCharts (~500 KB) only appears inside the interface/tunnel dialogs. Loading
// it lazily keeps it off the devices-list critical path — the list was spending
// ~1.5 s of main-thread time evaluating the chart bundle before it was usable.
const VueApexCharts = defineAsyncComponent(() => import('vue3-apexcharts'))

definePage({
  meta: {
    layout: 'default',
  },
})

const auth = useAuthStore()

const devices = ref<Device[]>([])
const search = ref('')
const sites = ref<Site[]>([])
const sshCredentials = ref<SshCredential[]>([])
const isLoading = ref(true)
const isDialogOpen = ref(false)
const isSaving = ref(false)
const editingDevice = ref<Device | null>(null)
const errorMessage = ref('')

const formSections = [
  { id: 'sec-identity', n: '1', label: 'Identity' },
  { id: 'sec-network', n: '2', label: 'Network' },
  { id: 'sec-snmp', n: '3', label: 'SNMP' },
  { id: 'sec-ssh', n: '4', label: 'SSH' },
  { id: 'sec-notes', n: '5', label: 'Notes' },
]
const activeSection = ref('sec-identity')
function scrollToSection(id: string) {
  activeSection.value = id
  document.getElementById(id)?.scrollIntoView({ behavior: 'smooth', block: 'start' })
}

const vendorOptions = [
  { title: 'Juniper', value: 'juniper' },
  { title: 'Silver Peak', value: 'silverpeak' },
  { title: 'Fortinet', value: 'fortigate' },
  { title: 'Other (ICMP only)', value: 'other' },
]
const roleOptions = [
  { title: 'Switch', value: 'switch' },
  { title: 'EdgeConnect', value: 'edgeconnect' },
  { title: 'Firewall', value: 'firewall' },
  { title: 'Host (ICMP only)', value: 'host' },
]
const snmpVersionOptions = [
  { title: 'v2c', value: 'v2c' },
  { title: 'v3', value: 'v3' },
]
const statusOptions = [
  { title: 'Active', value: 'active' },
  { title: 'Inactive', value: 'inactive' },
]

const router = useRouter()
const route = useRoute()

// Drill-down from the dashboard map: /devices?site_id=<id> shows just that
// site's devices. Kept in sync with the URL so the chip clears cleanly.
const siteFilter = ref<number | null>(route.query.site_id ? Number(route.query.site_id) : null)
const siteFilterName = computed(() => sites.value.find(s => s.id === siteFilter.value)?.name ?? null)

// Quick status filter (mirrors the Status-pip buckets below).
type DeviceStatusKey = 'reachable' | 'unreachable' | 'maintenance' | 'inactive' | 'unknown'
const statusFilter = ref<DeviceStatusKey | null>(null)
const siteScoped = computed(() =>
  siteFilter.value === null ? devices.value : devices.value.filter(d => d.site_id === siteFilter.value))

// Role tabs (the top category strip). Counts are over the site-scoped fleet so
// they stay stable as the status/search sub-filters change.
const roleFilter = ref<string | null>(null)
const roleScoped = computed(() =>
  roleFilter.value ? siteScoped.value.filter(d => d.role === roleFilter.value) : siteScoped.value)
const roleTabs = computed(() => {
  const c: Record<string, number> = { switch: 0, edgeconnect: 0, firewall: 0, host: 0 }
  for (const d of siteScoped.value)
    if (d.role in c) c[d.role]++
  return [
    // Category dots use non-status hues (blue/violet/cyan/slate) — never the
    // green/amber/red reserved for severity, so they can't be misread as health.
    { value: null, label: 'All', count: siteScoped.value.length, color: '#7C8AA0' },
    { value: 'switch', label: 'Switches', count: c.switch, color: '#4C8DFF' },
    { value: 'edgeconnect', label: 'SD-WAN', count: c.edgeconnect, color: '#8B7CF6' },
    { value: 'firewall', label: 'Firewalls', count: c.firewall, color: '#06B6D4' },
    { value: 'host', label: 'Hosts', count: c.host, color: '#94A3B8' },
  ]
})

// Text search over every field an operator would look up — including IP and site,
// which aren't table columns (so Vuetify's column-only :search never matched them).
function deviceMatchesSearch(d: Device): boolean {
  const q = search.value.trim().toLowerCase()
  if (!q)
    return true
  const site = sites.value.find(s => s.id === d.site_id)?.name ?? ''
  return [d.name, d.ip_address, d.next_hop_ip, d.vendor, d.model, d.serial_number, d.os_version, site]
    .some(v => (v ?? '').toString().toLowerCase().includes(q))
}
// Switches with a PoE finding (see /api/poe/issues). The card filters the list to them.
interface PoeIssue { device_id: number, device_name: string, site_name: string | null, worst: string, tone: string, findings: { kind: string, port: string | null, text: string }[] }
const poeIssues = ref<PoeIssue[]>([])
const poeCounts = ref<Record<string, number>>({})
const poeFilter = ref(route.query.poe === '1')
const poeLabel: Record<string, string> = { injection: 'Power fed into the switch', dead: 'Not delivering power', switch_alarm: 'Switch PoE alarm', two_sources: 'PoE on a switch link', external_power: 'AP or phone not powered by this switch', port_fault: 'Port PoE fault state' }
async function loadPoeIssues() {
  try {
    const r = await api<{ counts: Record<string, number>, devices: PoeIssue[] }>('/api/poe/issues')
    poeIssues.value = r.devices.filter(d => d.worst !== 'port_fault')
    poeCounts.value = r.counts
  }
  catch { /* the list still stands without it */ }
}
const poeIds = computed(() => new Set(poeIssues.value.map(d => d.device_id)))
const displayedDevices = computed(() => {
  const byStatus = statusFilter.value
    ? roleScoped.value.filter(d => deviceStatusKey(d) === statusFilter.value)
    : roleScoped.value
  const scoped = poeFilter.value ? byStatus.filter(d => poeIds.value.has(d.id)) : byStatus
  return search.value.trim() ? scoped.filter(deviceMatchesSearch) : scoped
})
const deviceStatusCounts = computed(() => {
  const acc = { reachable: 0, unreachable: 0, maintenance: 0, inactive: 0, unknown: 0 }
  for (const d of roleScoped.value) acc[deviceStatusKey(d)]++
  return acc
})
const deviceStatusChips: { key: DeviceStatusKey, label: string, color: string }[] = [
  { key: 'unreachable', label: 'Unreachable', color: 'error' },
  { key: 'maintenance', label: 'In maintenance', color: 'info' },
  { key: 'inactive', label: 'Inactive', color: 'error' },
  { key: 'unknown', label: 'No data', color: 'warning' },
  { key: 'reachable', label: 'Reachable', color: 'success' },
]

function clearSiteFilter() {
  siteFilter.value = null
  router.replace({ query: { ...route.query, site_id: undefined } })
}

// A lightweight inline-SVG sparkline instead of a per-row ApexCharts instance —
// rendering 130+ charts made the devices list crawl. Returns polyline points in a
// 72×30 box, nulls (timeouts) dropped.
function sparkPoints(id: number): string {
  const data = (deviceSparklines.value[id] ?? []).filter((v): v is number => v != null)
  if (data.length < 2)
    return ''
  const w = 70; const h = 26; const pad = 2
  const min = Math.min(...data); const max = Math.max(...data); const range = max - min || 1
  const step = (w - pad * 2) / (data.length - 1)

  return data.map((v, i) => `${(pad + i * step).toFixed(1)},${(pad + (h - pad * 2) * (1 - (v - min) / range)).toFixed(1)}`).join(' ')
}

// Trend colour: green while the device answers ICMP, red when the latest ping
// timed out (device unreachable). No reading yet → neutral.
function sparkColor(id: number): string {
  const latest = deviceLatest.value[id]
  if (latest === null)
    return 'rgb(var(--v-theme-error))'
  if (latest === undefined)
    return 'rgb(var(--v-theme-on-surface))'

  return 'rgb(var(--v-theme-success))'
}

// Per-device ICMP response-time state for the Health column: sparkline points
// (null = a ping timeout, drawn as a gap) and the latest reading for the label.
const deviceSparklines = ref<Record<number, (number | null)[]>>({})
const deviceLatest = ref<Record<number, number | null | undefined>>({})

// One batch request for every device's response-time (was one request per
// device — brutal on a large fleet). We build the two maps as plain objects and
// assign each ref ONCE, so the whole fill is a single reactive update + a single
// re-render — never a per-device write storm that janks the table mid-load.
async function loadDeviceResponses() {
  const sparks: Record<number, (number | null)[]> = {}
  const latest: Record<number, number | null | undefined> = {}
  try {
    const summary = await api<Record<number, { points: (number | null)[], latest: number | null | undefined }>>('/api/devices/metrics/summary')
    for (const device of devices.value) {
      const s = summary[device.id]
      sparks[device.id] = s && s.points.length > 0 ? s.points : [null]
      latest[device.id] = s ? s.latest : undefined
    }
  }
  catch {
    for (const device of devices.value) {
      sparks[device.id] = [null]
      latest[device.id] = undefined
    }
  }
  deviceSparklines.value = sparks
  deviceLatest.value = latest
}

// Compact status pip: green = active + answering ICMP, red = disabled or timing
// out, amber = active but no ping reading yet (unknown). The word is dropped for
// a coloured check to keep the column narrow.
function deviceStatus(item: Device): { color: string, label: string } {
  if (item.status !== 'active')
    return { color: 'error', label: 'Inactive' }
  // Planned work is its own state. It is deliberately NOT "reachable": the box is
  // being worked on and may well be down — saying otherwise hides a real outage.
  if (item.in_maintenance)
    return { color: 'info', label: 'In maintenance' }
  // An active device-unreachable alarm is authoritative — DOWN even if a stale ping
  // reading lingers. This is what stops a dead device reading green.
  if (item.is_down)
    return { color: 'error', label: 'Unreachable' }
  const latest = deviceLatest.value[item.id]
  if (latest === null)
    return { color: 'error', label: 'Unreachable' }
  if (latest === undefined)
    return { color: 'warning', label: 'Active · no data yet' }

  return { color: 'success', label: 'Active · reachable' }
}

// Same buckets as deviceStatus(), as a single key for the quick-filter chips.
function deviceStatusKey(item: Device): DeviceStatusKey {
  if (item.status !== 'active')
    return 'inactive'
  if (item.in_maintenance)
    return 'maintenance'
  if (item.is_down)
    return 'unreachable'
  const latest = deviceLatest.value[item.id]
  if (latest === null)
    return 'unreachable'
  if (latest === undefined)
    return 'unknown'

  return 'reachable'
}

function deviceLatestLabel(deviceId: number): { text: string, timeout: boolean, missing: boolean } {
  const latest = deviceLatest.value[deviceId]
  if (latest === undefined)
    return { text: 'No data', timeout: false, missing: true }
  if (latest === null)
    return { text: 'Timeout', timeout: true, missing: false }

  return { text: `${Math.round(latest)} ms`, timeout: false, missing: false }
}

// Precompute each device's sparkline (points string + colour + label) ONCE per
// data change, instead of calling sparkPoints/sparkColor/deviceLatestLabel from
// the template — those re-ran for every row on every re-render (hover, sort),
// which made the list feel frozen while the ping data was filling in.
const deviceSpark = computed(() => {
  const out: Record<number, { points: string, color: string, text: string, cls: string }> = {}
  for (const d of devices.value) {
    const label = deviceLatestLabel(d.id)
    out[d.id] = {
      points: sparkPoints(d.id),
      color: sparkColor(d.id),
      text: label.text,
      cls: label.timeout ? 'text-error font-weight-medium' : (label.missing ? 'text-disabled' : ''),
    }
  }

  return out
})

function openDevicePage(device: Device) {
  router.push(`/devices/${device.id}`)
}

// A device is SSH-capable when a shared credential profile is linked or inline
// SSH is set. The shield surfaces this for ANY role (switch, firewall, EdgeConnect).
function sshEnabled(device: Device): boolean {
  return !!(device.ssh_credential_id || device.ssh_credential)
}

// EdgeConnect runs the SSH verify (tunnels / next-hop); other SSH-capable roles
// don't have a verify flow yet, so the shield takes them to their device page
// (looking glass lives there).
function onShieldClick(device: Device) {
  if (device.role === 'edgeconnect')
    openVerify(device)
  else
    openDevicePage(device)
}

function emptyForm() {
  return {
    site_id: null as number | null,
    name: '',
    ip_address: '',
    next_hop_ip: '',
    flow_exporter_ip: '',
    vendor: 'juniper',
    model: '',
    serial_number: '',
    os_version: '',
    role: 'switch',
    ha_group: '',
    ha_role: null as string | null,
    snmp_version: 'v2c',
    snmp_community: '',
    snmp_v3_username: '',
    snmp_v3_auth_key: '',
    snmp_v3_priv_key: '',
    ssh_username: '',
    ssh_credential: '',
    ssh_credential_id: null as number | null,
    status: 'active',
    notes: '',
  }
}

const form = ref(emptyForm())

const headers = [
  { title: 'Name', key: 'name', minWidth: 180 },
  { title: 'Vendor', key: 'vendor', minWidth: 110 },
  { title: 'Model', key: 'model', minWidth: 140 },
  { title: 'Serial', key: 'serial_number', minWidth: 120 },
  { title: 'Status', key: 'status', align: 'center', width: 84 },
  { title: 'Resp Time', key: 'health', sortable: false, minWidth: 168 },
  { title: 'Actions', key: 'actions', sortable: false, align: 'end' as const, width: 190 },
]

// Newest first by default, so a just-added (or just-imported) device is right at
// the top instead of buried alphabetically.
// Device names are site-prefixed (FL0092-HCF_SDW…), so sorting by name groups
// the list by site — the NOC's expected order, not newest-added.
const deviceSort = ref<{ key: string, order: 'asc' | 'desc' }[]>([{ key: 'name', order: 'asc' }])

// Flag devices added in the last 24h so they're easy to spot.
function isRecent(iso?: string | null): boolean {
  if (!iso)
    return false
  return Date.now() - new Date(iso).getTime() < 24 * 3600 * 1000
}

const CREDENTIAL_KEYS = ['snmp_community', 'snmp_v3_auth_key', 'snmp_v3_priv_key', 'ssh_credential'] as const

function buildPayload() {
  const payload: Record<string, unknown> = { ...form.value }

  for (const key of CREDENTIAL_KEYS) {
    if (payload[key] === '')
      delete payload[key]
  }

  return payload
}

async function loadData() {
  isLoading.value = true

  // Paint the rows this tab last had while the fetch runs; the table's loading bar
  // stays on until the fresh list lands (see useLastKnown).
  const last = lastKnown<{ devices: Device[]; sites: Site[] }>('devices.index')
  if (last && !devices.value.length) {
    devices.value = last.devices
    sites.value = last.sites
  }

  const [deviceResponse, siteResponse] = await Promise.all([
    api<{ data: Device[] }>('/api/devices'),
    api<Site[]>('/api/sites'),
  ])

  devices.value = deviceResponse.data
  sites.value = siteResponse
  rememberLast('devices.index', { devices: deviceResponse.data, sites: siteResponse })
  isLoading.value = false

  // The SSH credentials list (for the device form's global-credential select)
  // is admin-only; viewers skip it to avoid a 403.
  if (auth.isAdmin && sshCredentials.value.length === 0) {
    const res = await api<{ data: SshCredential[] }>('/api/ssh-credentials')
    sshCredentials.value = res.data
  }

  // Fire-and-forget: the table is already interactive; sparklines fill in when
  // the batch returns without blocking the page or gating loadData.
  void loadDeviceResponses()
}

// Bulk-mute the "interface down" false alarms from unused admin-up ports that
// appear when a switch is first onboarded.
const suppressDialog = ref(false)
const suppressing = ref(false)
const notify = useNotify()
async function clearFalseInterfaceAlarms() {
  suppressing.value = true
  try {
    const res = await api<{ suppressed: number }>('/api/interfaces/suppress-down', { method: 'POST' })
    if (res.suppressed > 0) {
      notify.success(
        `Muted ${res.suppressed} false interface-down alarm${res.suppressed === 1 ? '' : 's'}`,
        'A port that comes back up re-arms automatically.',
      )
    }
    else {
      notify.info('No down admin-up interfaces to clear.')
    }
    suppressDialog.value = false
    await loadData()
  }
  catch (e: any) {
    notify.error('Could not mute interface alarms', e?.message ?? 'Retry, or check the poller logs.')
  }
  finally {
    suppressing.value = false
  }
}

function openCreateDialog() {
  editingDevice.value = null
  form.value = emptyForm()
  errorMessage.value = ''
  isDialogOpen.value = true
}

function openEditDialog(device: Device) {
  editingDevice.value = device
  form.value = {
    site_id: device.site_id,
    name: device.name,
    ip_address: device.ip_address,
    next_hop_ip: device.next_hop_ip ?? '',
    flow_exporter_ip: device.flow_exporter_ip ?? '',
    vendor: device.vendor,
    model: device.model,
    serial_number: device.serial_number ?? '',
    os_version: device.os_version ?? '',
    role: device.role,
    ha_group: device.ha_group ?? '',
    ha_role: device.ha_role ?? null,
    snmp_version: device.snmp_version ?? 'v2c',
    snmp_community: '',
    snmp_v3_username: device.snmp_v3_username ?? '',
    snmp_v3_auth_key: '',
    snmp_v3_priv_key: '',
    ssh_username: device.ssh_username ?? '',
    ssh_credential: '',
    ssh_credential_id: device.ssh_credential_id ?? null,
    status: device.status,
    notes: device.notes ?? '',
  }
  errorMessage.value = ''
  isDialogOpen.value = true
}

async function saveDevice() {
  isSaving.value = true
  errorMessage.value = ''

  try {
    const payload = buildPayload()

    if (editingDevice.value) {
      await api(`/api/devices/${editingDevice.value.id}`, {
        method: 'PUT',
        body: payload,
      })
    }
    else {
      await api('/api/devices', {
        method: 'POST',
        body: payload,
      })
    }

    isDialogOpen.value = false
    await loadData()
  }
  catch {
    errorMessage.value = 'Could not save the device. Check the fields and try again.'
  }
  finally {
    isSaving.value = false
  }
}

async function deleteDevice(device: Device) {
  if (!await confirmAction(`Delete device "${device.name}"?`))
    return

  await api(`/api/devices/${device.id}`, { method: 'DELETE' })
  await loadData()
}

const isInterfacesOpen = ref(false)
const interfacesDevice = ref<Device | null>(null)
const interfaces = ref<DeviceInterface[]>([])
const isInterfacesLoading = ref(false)

const interfaceHeaders = [
  { title: 'Name', key: 'if_name', nowrap: true },
  { title: 'Status', key: 'status' },
  { title: 'In Octets', key: 'in_octets' },
  { title: 'Out Octets', key: 'out_octets' },
  { title: 'In Discards (Δ)', key: 'in_discards_delta' },
  { title: 'Out Discards (Δ)', key: 'out_discards_delta' },
  { title: 'Last Polled', key: 'last_polled_at' },
  { title: 'Actions', key: 'actions', sortable: false, nowrap: true },
]

async function openInterfaces(device: Device) {
  interfacesDevice.value = device
  isInterfacesOpen.value = true
  isInterfacesLoading.value = true
  interfaces.value = await api<DeviceInterface[]>(`/api/interfaces?device_id=${device.id}`)
  isInterfacesLoading.value = false
}

const isInterfaceHistoryOpen = ref(false)
const historyInterface = ref<DeviceInterface | null>(null)
const interfaceAlerts = ref<InterfaceAlert[]>([])
const isInterfaceHistoryLoading = ref(false)

const interfaceHistoryHeaders = [
  { title: 'Started', key: 'started_at' },
  { title: 'Ended', key: 'ended_at' },
]

async function openInterfaceHistory(deviceInterface: DeviceInterface) {
  historyInterface.value = deviceInterface
  isInterfaceHistoryOpen.value = true
  isInterfaceHistoryLoading.value = true
  interfaceAlerts.value = await api<InterfaceAlert[]>(`/api/interfaces/${deviceInterface.id}/alerts`)
  isInterfaceHistoryLoading.value = false
}

const isInterfaceGraphOpen = ref(false)
const graphInterface = ref<DeviceInterface | null>(null)
const interfaceGraphRange = ref('24h')
const interfaceOctetsSeries = ref<{ name: string, data: [number, number][] }[]>([])
const interfaceDiscardsSeries = ref<{ name: string, data: [number, number][] }[]>([])
const isInterfaceGraphLoading = ref(false)
const interfaceGraphError = ref('')
let interfaceGraphRequestId = 0

const graphRangeOptions = [
  { title: '1 Hour', value: '1h' },
  { title: '6 Hours', value: '6h' },
  { title: '24 Hours', value: '24h' },
  { title: '7 Days', value: '7d' },
  { title: '30 Days', value: '30d' },
]

const chartMode = useChartMode()
const lineChartOptions = computed(() => ({
  chart: { toolbar: { show: false }, background: 'transparent' },
  theme: { mode: chartMode.value },
  stroke: { curve: 'smooth' as const, width: 2 },
  xaxis: { type: 'datetime' as const },
  dataLabels: { enabled: false },
  tooltip: { theme: chartMode.value },
}))

async function loadInterfaceGraph() {
  if (!graphInterface.value)
    return

  const requestId = ++interfaceGraphRequestId
  isInterfaceGraphLoading.value = true
  interfaceGraphError.value = ''

  try {
    const metrics = await api<InterfaceMetric[]>(`/api/interfaces/metrics?interface_id=${graphInterface.value.id}&range=${interfaceGraphRange.value}`)

    if (requestId !== interfaceGraphRequestId)
      return

    interfaceOctetsSeries.value = [
      { name: 'In', data: metrics.map(m => [easternChartMs(m.recorded_at), m.in_octets_delta]) },
      { name: 'Out', data: metrics.map(m => [easternChartMs(m.recorded_at), m.out_octets_delta]) },
    ]
    interfaceDiscardsSeries.value = [
      { name: 'In', data: metrics.map(m => [easternChartMs(m.recorded_at), m.in_discards_delta]) },
      { name: 'Out', data: metrics.map(m => [easternChartMs(m.recorded_at), m.out_discards_delta]) },
    ]
  }
  catch {
    if (requestId === interfaceGraphRequestId)
      interfaceGraphError.value = 'Could not load graph data.'
  }
  finally {
    if (requestId === interfaceGraphRequestId)
      isInterfaceGraphLoading.value = false
  }
}

async function openInterfaceGraph(deviceInterface: DeviceInterface) {
  graphInterface.value = deviceInterface
  isInterfaceGraphOpen.value = true
  await loadInterfaceGraph()
}

watch(interfaceGraphRange, () => {
  if (isInterfaceGraphOpen.value)
    loadInterfaceGraph()
})

const isVerifyOpen = ref(false)
const verifyDevice = ref<Device | null>(null)
const verifyAlarms = ref<DeviceAlarm[]>([])
const verifyTunnels = ref<Tunnel[]>([])
const verifyNextHopReachable = ref<boolean | null>(null)
const isVerifyLoading = ref(false)
const isVerifyRunning = ref(false)
const verifyError = ref('')

const alarmHeaders = [
  { title: 'Alarm ID', key: 'alarm_id' },
  { title: 'Description', key: 'description' },
  { title: 'First Seen', key: 'first_seen_at' },
]

const tunnelHeaders = [
  { title: 'Tunnel', key: 'tunnel_name' },
  { title: 'Status', key: 'status' },
  { title: 'In Discards (Δ)', key: 'in_discards_delta' },
  { title: 'Out Discards (Δ)', key: 'out_discards_delta' },
  { title: 'Last Checked', key: 'last_checked_at' },
  { title: 'Actions', key: 'actions', sortable: false },
]

async function loadVerifyData(device: Device) {
  isVerifyLoading.value = true
  const [alarms, tunnels, nextHopAlerts] = await Promise.all([
    api<DeviceAlarm[]>(`/api/alarms?device_id=${device.id}`),
    api<Tunnel[]>(`/api/tunnels?device_id=${device.id}`),
    api<NextHopAlert[]>(`/api/devices/${device.id}/next-hop-alerts`),
  ])
  verifyAlarms.value = alarms.filter(a => a.cleared_at === null)
  verifyTunnels.value = tunnels
  verifyNextHopReachable.value = device.next_hop_ip ? !nextHopAlerts.some(a => a.ended_at === null) : null
  isVerifyLoading.value = false
}

async function openVerify(device: Device) {
  verifyDevice.value = device
  isVerifyOpen.value = true
  verifyError.value = ''
  await loadVerifyData(device)
}

async function runVerifyNow() {
  if (!verifyDevice.value)
    return

  isVerifyRunning.value = true
  verifyError.value = ''

  try {
    await api(`/api/devices/${verifyDevice.value.id}/verify`, { method: 'POST' })
    await loadVerifyData(verifyDevice.value)
  }
  catch (e: any) {
    // Show the actual reason from the API (login failed / connection / no cred).
    verifyError.value = e?.data?.error ?? 'Verification failed. Check SSH credentials and connectivity.'
  }
  finally {
    isVerifyRunning.value = false
  }
}

const isTunnelHistoryOpen = ref(false)
const historyTunnel = ref<Tunnel | null>(null)
const tunnelAlerts = ref<TunnelAlert[]>([])
const isTunnelHistoryLoading = ref(false)

const tunnelHistoryHeaders = [
  { title: 'Started', key: 'started_at' },
  { title: 'Ended', key: 'ended_at' },
]

async function openTunnelHistory(tunnel: Tunnel) {
  historyTunnel.value = tunnel
  isTunnelHistoryOpen.value = true
  isTunnelHistoryLoading.value = true
  tunnelAlerts.value = await api<TunnelAlert[]>(`/api/tunnels/${tunnel.id}/alerts`)
  isTunnelHistoryLoading.value = false
}

const isTunnelGraphOpen = ref(false)
const graphTunnel = ref<Tunnel | null>(null)
const tunnelGraphRange = ref('24h')
const tunnelDiscardsSeries = ref<{ name: string, data: [number, number][] }[]>([])
const isTunnelGraphLoading = ref(false)
const tunnelGraphError = ref('')
let tunnelGraphRequestId = 0

async function loadTunnelGraph() {
  if (!graphTunnel.value)
    return

  const requestId = ++tunnelGraphRequestId
  isTunnelGraphLoading.value = true
  tunnelGraphError.value = ''

  try {
    const metrics = await api<TunnelMetric[]>(`/api/tunnels/metrics?tunnel_id=${graphTunnel.value.id}&range=${tunnelGraphRange.value}`)

    if (requestId !== tunnelGraphRequestId)
      return

    tunnelDiscardsSeries.value = [
      { name: 'In', data: metrics.map(m => [easternChartMs(m.recorded_at), m.in_discards_delta]) },
      { name: 'Out', data: metrics.map(m => [easternChartMs(m.recorded_at), m.out_discards_delta]) },
    ]
  }
  catch {
    if (requestId === tunnelGraphRequestId)
      tunnelGraphError.value = 'Could not load graph data.'
  }
  finally {
    if (requestId === tunnelGraphRequestId)
      isTunnelGraphLoading.value = false
  }
}

async function openTunnelGraph(tunnel: Tunnel) {
  graphTunnel.value = tunnel
  isTunnelGraphOpen.value = true
  await loadTunnelGraph()
}

watch(tunnelGraphRange, () => {
  if (isTunnelGraphOpen.value)
    loadTunnelGraph()
})

// ---- hostname drift ----
// A replacement appliance comes up at the old IP under a new hostname, so during an
// SD-WAN migration the fleet quietly stops matching its own records. HostnamePoller
// only OBSERVES sysName — renaming is done here, for every drifted device at once,
// because `name` resolves LLDP neighbours into topology links and should never move
// without someone seeing the list first.
interface HostnameDrift {
  id: number
  name: string
  snmp_hostname: string
  site_id: number | null
  site_name: string | null
  role: string
  model: string | null
  ip_address: string
  checked_at: string | null
  hardware_changed_at: string | null
  previous_serial_number: string | null
  serial_number: string | null
}
const drift = ref<HostnameDrift[]>([])
const driftCoverage = ref<{ devices: number, checked: number, unchecked: number, convention_only?: number } | null>(null)
const isDriftOpen = ref(false)
const driftPicked = ref<number[]>([])
const adopting = ref(false)

async function loadDrift() {
  const res = await api<{ data: HostnameDrift[], coverage: typeof driftCoverage.value }>('/api/devices/hostname-drift')
  drift.value = res.data
  driftCoverage.value = res.coverage
  driftPicked.value = res.data.map(d => d.id)
}

// ---- hardware history ----
// `devices.previous_serial_number` only ever holds the last hop, so a unit
// replaced twice reads as replaced once. This is the whole sequence.
interface HardwareChange {
  id: number
  device_id: number
  device_name: string | null
  site_name: string | null
  field: string
  old_value: string | null
  new_value: string | null
  source: string
  user_name: string | null
  detected_at: string
}

const hardwareChanges = ref<HardwareChange[]>([])
const isHardwareOpen = ref(false)
const hardwareLoading = ref(false)
const hardwareField = ref<string>('all')

const hardwareFieldTabs = [
  { value: 'all', label: 'All' },
  { value: 'serial_number', label: 'Serial' },
  { value: 'name', label: 'Name' },
  { value: 'model', label: 'Model' },
  { value: 'os_version', label: 'OS' },
]

const FIELD_LABEL: Record<string, string> = {
  serial_number: 'Serial',
  name: 'Name',
  model: 'Model',
  os_version: 'OS version',
}

async function openHardwareHistory() {
  isHardwareOpen.value = true
  await loadHardwareChanges()
}

async function loadHardwareChanges() {
  hardwareLoading.value = true
  try {
    const query = hardwareField.value === 'all' ? '' : `?field=${hardwareField.value}`
    const res = await api<{ data: HardwareChange[] }>(`/api/devices/hardware-changes${query}`)

    hardwareChanges.value = res.data
  }
  finally {
    hardwareLoading.value = false
  }
}

watch(hardwareField, () => { if (isHardwareOpen.value) loadHardwareChanges() })

const driftSearch = ref('')
const driftById = computed<Record<number, string>>(() => Object.fromEntries(drift.value.map(d => [d.id, d.snmp_hostname])))

// Grouped by site, because a migration happens site by site and that is how an
// engineer checks their own work — not as one flat list of 40 unrelated boxes.
const driftGroups = computed(() => {
  const q = driftSearch.value.trim().toLowerCase()
  const rows = q
    ? drift.value.filter(d => [d.name, d.snmp_hostname, d.site_name, d.ip_address]
      .some(v => (v ?? '').toLowerCase().includes(q)))
    : drift.value

  const bySite = new Map<string, HostnameDrift[]>()
  for (const d of rows) {
    const key = d.site_name ?? 'No site'
    if (!bySite.has(key))
      bySite.set(key, [])
    bySite.get(key)!.push(d)
  }

  return [...bySite.entries()]
    .map(([site, devices]) => ({ site, devices }))
    .sort((a, b) => a.site.localeCompare(b.site))
})

const driftVisibleIds = computed(() => driftGroups.value.flatMap(g => g.devices.map(d => d.id)))
const driftAllPicked = computed(() =>
  driftVisibleIds.value.length > 0 && driftVisibleIds.value.every(id => driftPicked.value.includes(id)))

function toggleAllDrift() {
  driftPicked.value = driftAllPicked.value
    ? driftPicked.value.filter(id => !driftVisibleIds.value.includes(id))
    : [...new Set([...driftPicked.value, ...driftVisibleIds.value])]
}

function toggleSiteDrift(devices: HostnameDrift[]) {
  const ids = devices.map(d => d.id)
  const all = ids.every(id => driftPicked.value.includes(id))

  driftPicked.value = all
    ? driftPicked.value.filter(id => !ids.includes(id))
    : [...new Set([...driftPicked.value, ...ids])]
}

// A serial that changed alongside the hostname is a unit that was physically
// replaced — the strongest evidence the new name is the right one.
function swapped(d: HostnameDrift) {
  return !!d.hardware_changed_at && !!d.previous_serial_number
}

async function adoptHostnames() {
  adopting.value = true
  try {
    await api('/api/devices/adopt-hostnames', { method: 'POST', body: { device_ids: driftPicked.value } })
    isDriftOpen.value = false
    await Promise.all([loadData(), loadDrift()])
  }
  finally { adopting.value = false }
}

onMounted(() => {
  loadData()
  loadDrift()
  loadPoeIssues()
})
</script>

<template>
  <div>
    <div class="page-head">
      <div>
        <h4 class="text-h4 mb-1">Devices</h4>
        <p class="text-body-2 text-medium-emphasis mb-0">
          Every polled appliance — reachability, identity and response time at a glance.
        </p>
      </div>
      <div class="d-flex ga-2">
        <VBtn
          variant="tonal"
          prepend-icon="ri-history-line"
          @click="openHardwareHistory"
        >
          Hardware history
        </VBtn>
        <VBtn
          v-if="auth.isAdmin"
          variant="tonal"
          color="warning"
          prepend-icon="ri-notification-off-line"
          @click="suppressDialog = true"
        >
          Clear false interface alarms
        </VBtn>
        <VBtn
          v-if="auth.isAdmin"
          @click="openCreateDialog"
        >
          Add Device
        </VBtn>
      </div>
    </div>

    <!-- Devices answering to a name that isn't the one on file. Loud because a
         stale name sends an engineer to the wrong box. -->
    <VAlert
      v-if="drift.length"
      type="warning"
      variant="tonal"
      density="comfortable"
      class="mt-4"
    >
      <div class="d-flex align-center flex-wrap ga-3">
        <div>
          <strong>{{ drift.length }}</strong>
          {{ drift.length === 1 ? 'device answers' : 'devices answer' }} to a different hostname than the name on record.
          <span v-if="driftCoverage?.unchecked" class="text-medium-emphasis">
            · {{ driftCoverage.unchecked }} of {{ driftCoverage.devices }} not yet read
          </span>
          <span v-if="driftCoverage?.convention_only" class="text-medium-emphasis">
            · {{ driftCoverage.convention_only }} differ only by naming convention (_SDW, SC padding, site prefix) and are not listed
          </span>
        </div>
        <VSpacer />
        <VBtn
          v-if="auth.isAdmin"
          size="small"
          color="warning"
          variant="flat"
          @click="isDriftOpen = true"
        >
          Review &amp; rename
        </VBtn>
      </div>
    </VAlert>

    <!-- Nothing drifted, but nothing read either: an unpolled fleet must not read
         as an agreeing one. -->
    <VAlert
      v-else-if="driftCoverage && driftCoverage.checked === 0 && driftCoverage.devices > 0"
      type="info"
      variant="tonal"
      density="compact"
      class="mt-4"
      text="No device hostnames have been read yet — hostname checks run with the health poll."
    />

    <div class="nx-tiles nx-tiles--row">
      <button type="button" class="nx-tile" :class="{ 'is-on': statusFilter === null && !poeFilter }" @click="statusFilter = null; poeFilter = false">
        <span>Devices</span>
        <b>{{ roleScoped.length }}</b>
        <small>{{ roleFilter ? 'of this kind' : 'all kinds' }}</small>
      </button>
      <button
        v-for="s in deviceStatusChips"
        :key="s.key"
        type="button"
        class="nx-tile"
        :class="[`nx-tile--${s.color}`, { 'is-on': statusFilter === s.key, 'is-zero': !deviceStatusCounts[s.key] }]"
        @click="statusFilter = statusFilter === s.key ? null : s.key"
      >
        <span><i />{{ s.label }}</span>
        <b>{{ deviceStatusCounts[s.key] }}</b>
        <small>{{ roleScoped.length ? Math.round(deviceStatusCounts[s.key] / roleScoped.length * 100) : 0 }}% of devices</small>
      </button>
      <button
        v-if="poeCounts.polled"
        type="button"
        class="nx-tile"
        :class="[poeCounts.critical ? 'nx-tile--error' : 'nx-tile--warning', { 'is-on': poeFilter, 'is-zero': !poeIssues.length }]"
        @click="poeFilter = !poeFilter"
      >
        <span><i />PoE issues</span>
        <b>{{ poeIssues.length }}</b>
        <small>{{ poeCounts.critical ? `${poeCounts.critical} critical · ` : '' }}of {{ poeCounts.polled }} PoE switches</small>
      </button>
    </div>

    <!-- Why each switch is on the PoE list, so the filter explains itself. -->
    <VCard v-if="poeFilter" class="mt-4">
      <VCardItem>
        <VCardTitle>Switches with a PoE issue</VCardTitle>
        <VCardSubtitle>A second power source on a PoE port is what ends in a dead PoE controller. Open a switch to see every port.</VCardSubtitle>
      </VCardItem>
      <div class="poe-list">
        <RouterLink v-for="d in poeIssues" :key="d.device_id" :to="{ path: `/devices/${d.device_id}`, hash: '#poe' }">
          <b>{{ d.device_name }}</b>
          <span class="nx-pill" :class="`nx-pill--${d.tone}`">{{ poeLabel[d.worst] ?? d.worst }}</span>
          <span class="text-body-2 text-medium-emphasis">{{ d.findings.filter(f => f.kind !== 'port_fault').map(f => f.port).filter(Boolean).join(', ') || d.findings[0].text }}</span>
        </RouterLink>
        <div v-if="!poeIssues.length" class="text-medium-emphasis py-3">
          No switch has a PoE issue right now.
        </div>
      </div>
    </VCard>

    <ListTabs v-model="roleFilter" :tabs="roleTabs" class="mt-4" />

    <VCard class="list-surface">
    <!-- What devices used to be. A serial that moved on its own is a replacement;
         a name a person adopted is bookkeeping — the source column is what tells
         them apart, so it is on every row rather than in a legend. -->
    <VDialog v-model="isHardwareOpen" transition="slide-x-reverse-transition" content-class="nodus-drawer nodus-drawer--lg" scrollable>
      <VCard class="hd">
        <div class="hd-head">
          <div class="hd-head-main">
            <div class="hd-title">Hardware history</div>
            <div class="hd-sub">
              Every recorded change to a device's serial, name, model or OS — newest first, last 12 months.
            </div>
          </div>
          <VBtn icon="ri-close-line" variant="text" size="small" @click="isHardwareOpen = false" />
        </div>

        <VCardText>
          <div class="list-pills mb-4">
            <button
              v-for="t in hardwareFieldTabs"
              :key="t.value"
              class="list-pill"
              :class="{ 'list-pill--on': hardwareField === t.value }"
              @click="hardwareField = t.value"
            >
              {{ t.label }}
            </button>
          </div>

          <VProgressLinear v-if="hardwareLoading" indeterminate class="mb-3" />

          <p v-if="!hardwareLoading && !hardwareChanges.length" class="text-body-2 text-medium-emphasis mb-0">
            Nothing recorded yet. A change is written the first time a device reports a
            serial, name, model or OS that differs from the one on file — identity is
            re-read hourly.
          </p>

          <table v-else-if="!hardwareLoading" class="hw-table">
            <thead>
              <tr>
                <th>When</th>
                <th>Device</th>
                <th>Field</th>
                <th>Was</th>
                <th>Now</th>
                <th>Source</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="c in hardwareChanges" :key="c.id">
                <td class="mono text-no-wrap">{{ new Date(c.detected_at).toLocaleString() }}</td>
                <td>
                  <RouterLink :to="{ name: 'devices-id', params: { id: c.device_id } }">{{ c.device_name }}</RouterLink>
                  <div class="text-caption text-medium-emphasis">{{ c.site_name }}</div>
                </td>
                <td>{{ FIELD_LABEL[c.field] ?? c.field }}</td>
                <td class="mono hw-was">{{ c.old_value }}</td>
                <td class="mono">{{ c.new_value }}</td>
                <td>
                  <span class="cap">{{ c.source === 'operator' ? (c.user_name ?? 'operator') : 'device' }}</span>
                </td>
              </tr>
            </tbody>
          </table>
        </VCardText>
      </VCard>
    </VDialog>

    <!-- Hostname reconciliation. A review surface, not a form: grouped the way a
         migration actually happens (site by site), with the evidence for each
         rename on the row so the decision is read, not guessed. -->
    <VDialog v-model="isDriftOpen" transition="slide-x-reverse-transition" content-class="nodus-drawer nodus-drawer--lg" scrollable>
      <VCard class="hd">
        <div class="hd-head">
          <div class="hd-head-main">
            <div class="hd-title">Reconcile device names</div>
            <div class="hd-sub">
              {{ drift.length }} {{ drift.length === 1 ? 'device reports' : 'devices report' }} a hostname
              that differs from its record, across {{ driftGroups.length }}
              {{ driftGroups.length === 1 ? 'site' : 'sites' }}.
            </div>
          </div>
          <VBtn icon="ri-close-line" variant="text" size="small" @click="isDriftOpen = false" />
        </div>

        <div class="hd-tools">
          <VTextField
            v-model="driftSearch"
            density="compact"
            variant="outlined"
            hide-details
            clearable
            placeholder="Filter by name, hostname, site or IP"
            prepend-inner-icon="ri-search-line"
            class="hd-search"
          />
          <VBtn size="small" variant="tonal" @click="toggleAllDrift">
            {{ driftAllPicked ? 'Clear all' : 'Select all' }}
          </VBtn>
        </div>

        <VCardText class="hd-body">
          <div v-if="!driftGroups.length" class="hd-none">
            Nothing matches that filter.
          </div>

          <section v-for="g in driftGroups" :key="g.site" class="hd-group">
            <header
              class="hd-group-head"
              role="button"
              tabindex="0"
              :title="`Select or clear every device at ${g.site}`"
              @click="toggleSiteDrift(g.devices)"
              @keydown.enter="toggleSiteDrift(g.devices)"
            >
              <span class="hd-group-name">{{ g.site }}</span>
              <span class="hd-group-count">{{ g.devices.length }}</span>
              <!-- The header toggles the whole site. Say so — a click target with no
                   affordance is a feature nobody finds. -->
              <span class="hd-group-toggle">
                <VIcon icon="ri-checkbox-multiple-line" size="13" />
                select site
              </span>
            </header>

            <div
              v-for="d in g.devices"
              :key="d.id"
              class="hd-row"
              :class="{ 'is-picked': driftPicked.includes(d.id) }"
            >
              <VCheckboxBtn v-model="driftPicked" :value="d.id" density="compact" class="hd-check" />

              <div class="hd-main">
                <div class="hd-rename">
                  <span class="hd-from mono">{{ d.name }}</span>
                  <VIcon icon="ri-arrow-right-line" size="15" class="hd-arrow" />
                  <span class="hd-to mono">{{ d.snmp_hostname }}</span>
                </div>
                <div class="hd-facts">
                  <span class="mono"><CopyBtn v-if="d.ip_address" :text="d.ip_address" /></span>
                  <span class="hd-dot">·</span>
                  <span>{{ d.role }}</span>
                  <template v-if="d.model">
                    <span class="hd-dot">·</span><span>{{ d.model }}</span>
                  </template>
                  <template v-if="d.checked_at">
                    <span class="hd-dot">·</span><span>read {{ formatDateTime(d.checked_at) }}</span>
                  </template>
                </div>
              </div>

              <!-- Why the name moved. A serial that changed with it is a unit that
                   was physically swapped; one that did not is a console rename. -->
              <div class="hd-evidence">
                <VChip v-if="swapped(d)" size="x-small" color="warning" variant="tonal" label>
                  <VIcon icon="ri-refresh-line" size="12" start />Hardware replaced
                </VChip>
                <VChip v-else size="x-small" variant="tonal" label>
                  <VIcon icon="ri-edit-line" size="12" start />Renamed on device
                </VChip>
                <div v-if="swapped(d)" class="hd-serial mono">{{ d.previous_serial_number }} → {{ d.serial_number }}</div>
              </div>
            </div>
          </section>
        </VCardText>

        <VCardActions class="hd-foot">
          <div class="hd-count">
            <strong>{{ driftPicked.length }}</strong> of {{ drift.length }} selected
          </div>
          <VSpacer />
          <VBtn variant="text" @click="isDriftOpen = false">Cancel</VBtn>
          <VBtn
            color="primary"
            :loading="adopting"
            :disabled="!driftPicked.length"
            @click="adoptHostnames"
          >
            Rename {{ driftPicked.length }} {{ driftPicked.length === 1 ? 'device' : 'devices' }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <VDialog
      v-model="suppressDialog" transition="slide-x-reverse-transition" content-class="nodus-drawer nodus-drawer--sm">
      <VCard>
        <VCardItem>
          <VCardTitle>Clear false interface alarms</VCardTitle>
          <template #append>
            <VBtn icon="ri-close-line" variant="text" size="small" aria-label="Close" @click="suppressDialog = false" />
          </template>
        </VCardItem>
        <VCardText>
          Mutes every <strong>admin-up but down</strong> interface across all devices — the
          unused access ports (no cable) that flood the alarm list when a switch is first
          added. Real uplinks stay monitored, and any muted port that comes back up
          re-arms its alarm automatically.
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn
            variant="text"
            @click="suppressDialog = false"
          >
            Cancel
          </VBtn>
          <VBtn
            color="warning"
            :loading="suppressing"
            @click="clearFalseInterfaceAlarms"
          >
            Clear alarms
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <VCardText class="pb-0 d-flex align-center flex-wrap ga-3">
      <VTextField
        v-model="search"
        placeholder="Search device name, IP, vendor, model, site…"
        prepend-inner-icon="ri-search-line"
        density="compact"
        hide-details
        clearable
        style="max-width: 380px;"
      />
      <VChip
        v-if="siteFilter !== null"
        color="primary"
        variant="tonal"
        closable
        prepend-icon="ri-map-pin-line"
        @click:close="clearSiteFilter"
      >
        {{ siteFilterName ?? `Site #${siteFilter}` }} · {{ displayedDevices.length }} device(s)
      </VChip>
    </VCardText>

    <VDataTable
      v-model:sort-by="deviceSort"
      :headers="headers"
      :items="displayedDevices"
      :items-per-page="25"
      :loading="isLoading"
      density="compact"
      hover
      class="devices__table nx-rows"
      @click:row="(_e: Event, row: { item: Device }) => openDevicePage(row.item)"
    >
      <template #item.status="{ item }">
        <span
          class="dev-status"
          :style="{ color: `rgb(var(--v-theme-${deviceStatus(item).color}))` }"
          :title="deviceStatus(item).label"
        >
          <span class="dev-status__dot" :style="{ background: `rgb(var(--v-theme-${deviceStatus(item).color}))` }" />
          {{ deviceStatus(item).color === 'success' ? 'Up' : (deviceStatus(item).color === 'warning' ? 'No data' : 'Down') }}
        </span>
      </template>
      <template #item.name="{ item }">
        <div class="dev-cell">
          <span
            class="dev-ic"
            :style="{
              background: `rgba(var(--v-theme-${deviceStatus(item).color}), .12)`,
              color: `rgb(var(--v-theme-${deviceStatus(item).color}))`,
            }"
          >
            <VIcon
              :icon="item.role === 'firewall' ? 'ri-shield-check-line' : (item.role === 'edgeconnect' ? 'ri-global-line' : (item.role === 'host' ? 'ri-computer-line' : 'ri-router-line'))"
              size="18"
            />
          </span>
          <div class="dev-meta">
            <div class="dev-name">
              <a
                class="text-primary cursor-pointer"
                @click.stop="openDevicePage(item)"
              >{{ item.name }}</a>
              <!-- The name the box itself answers to, when it differs. Amber because
                   it is a thing to act on, not a fault. -->
              <span v-if="driftById[item.id]" class="dev-drift mono ms-2" :title="`Reports hostname ${driftById[item.id]} — Review & rename above`">→ {{ driftById[item.id] }}</span>
              <span
                v-if="isRecent(item.created_at)"
                class="new-dot ms-2"
                title="Recently added"
              />
            </div>
            <div class="dev-sub">
              <CopyBtn v-if="item.ip_address" :text="item.ip_address" class="dev-ip" />
              <span v-else class="dev-ip">—</span>
              <span class="role-chip" :class="`role-chip--${item.role}`">{{ item.role }}</span>
            </div>
          </div>
        </div>
      </template>
      <template #item.vendor="{ item }">
        <span class="dev-dim text-capitalize">{{ item.vendor }}</span>
      </template>
      <template #item.model="{ item }">
        <div class="dev-stack">
          <span class="dev-ink">{{ item.model || '—' }}</span>
          <span class="dev-sub-faint">{{ sites.find(s => s.id === item.site_id)?.name ?? '—' }}</span>
        </div>
      </template>
      <template #item.serial_number="{ item }">
        <span class="dev-mono dev-dim">{{ item.serial_number || '—' }}</span>
      </template>
      <template #item.health="{ item }">
        <div class="d-flex align-center ga-3">
          <svg
            width="72"
            height="26"
            viewBox="0 0 70 26"
            class="flex-shrink-0"
          >
            <polyline
              v-if="deviceSpark[item.id]?.points"
              :points="deviceSpark[item.id].points"
              fill="none"
              :stroke="deviceSpark[item.id].color"
              stroke-width="1.5"
              stroke-linejoin="round"
              stroke-linecap="round"
            />
          </svg>
          <span
            class="text-caption text-no-wrap"
            :class="deviceSpark[item.id]?.cls"
          >
            {{ deviceSpark[item.id]?.text }}
          </span>
        </div>
      </template>
      <template #item.actions="{ item }">
        <div class="d-flex flex-nowrap align-center justify-end">
        <VBtn
          icon="ri-external-link-line"
          variant="text"
          size="small"
          @click.stop="openDevicePage(item)"
        />
        <VBtn
          icon="ri-list-check-2"
          variant="text"
          size="small"
          @click.stop="openInterfaces(item)"
        />
        <VBtn
          v-if="(item.role === 'edgeconnect' || sshEnabled(item)) && auth.canAct"
          icon="ri-shield-check-line"
          variant="text"
          size="small"
          color="info"
          :title="item.role === 'edgeconnect' ? 'SSH enabled — verify tunnels / next-hop' : 'SSH credential enabled'"
          @click.stop="onShieldClick(item)"
        />
        <VBtn
          v-if="auth.isAdmin"
          icon="ri-edit-line"
          variant="text"
          size="small"
          @click.stop="openEditDialog(item)"
        />
        <VBtn
          v-if="auth.isAdmin"
          icon="ri-delete-bin-line"
          variant="text"
          size="small"
          @click.stop="deleteDevice(item)"
        />
        </div>
      </template>
    </VDataTable>
  </VCard>

  <VDialog v-model="isDialogOpen" transition="slide-x-reverse-transition" content-class="nodus-drawer" scrollable>
    <VCard class="ce">
      <div class="ce-head">
        <div class="ce-ic"><VIcon icon="ri-router-line" /></div>
        <div class="ce-title">
          <h2>{{ editingDevice ? 'Edit Device' : 'Add Device' }}</h2>
          <p v-if="editingDevice">{{ form.name || 'Device' }} · {{ form.vendor || 'vendor' }} {{ form.model || '' }}</p>
          <p v-else>Register a device and its polling credentials.</p>
        </div>
        <VBtn icon="ri-close-line" variant="text" size="small" class="ce-x" @click="isDialogOpen = false" />
      </div>

      <VForm class="ce-form" @submit.prevent="saveDevice">
        <div class="ce-body">
          <nav class="ce-rail">
            <button v-for="s in formSections" :key="s.id" type="button" class="ce-rail-btn" :class="{ on: activeSection === s.id }" @click="scrollToSection(s.id)">
              <span class="ce-rail-n">{{ s.n }}</span> {{ s.label }}
            </button>
          </nav>
          <div class="ce-content">
            <VAlert v-if="errorMessage" type="error" variant="tonal" density="compact" class="mb-4">{{ errorMessage }}</VAlert>

            <!-- 1 Identity -->
            <section id="sec-identity" class="ce-sect">
              <div class="ce-sh"><span class="ce-num">01</span><h3>Identity</h3></div>
              <p class="ce-sub">What this device is and where it lives.</p>
              <VRow dense>
                <VCol cols="12" sm="6"><VAutocomplete v-model="form.site_id" :items="sites.map(s => ({ title: s.name, value: s.id }))" label="Site" :menu-props="{ maxHeight: 320 }" auto-select-first placeholder="Type to search sites…" variant="outlined" density="comfortable" /></VCol>
                <VCol cols="12" sm="6"><VTextField v-model="form.name" label="Name" variant="outlined" density="comfortable" class="ce-mono" /></VCol>
                <VCol cols="12" sm="6"><VSelect v-model="form.role" :items="roleOptions" label="Role" variant="outlined" density="comfortable" /></VCol>
                <VCol cols="12" sm="6"><VSelect v-model="form.vendor" :items="vendorOptions" label="Vendor" variant="outlined" density="comfortable" /></VCol>
                <VCol cols="12" sm="6"><VTextField v-model="form.model" label="Model" placeholder="EX2300, EC10104…" variant="outlined" density="comfortable" /></VCol>
                <VCol cols="12" sm="6"><VTextField v-model="form.serial_number" label="Serial number" placeholder="Auto-filled by SNMP; enter if blank" persistent-placeholder variant="outlined" density="comfortable" class="ce-mono" /></VCol>
                <VCol cols="12" sm="6"><VTextField v-model="form.os_version" label="OS version" placeholder="e.g. 18.4R2-S3.3" variant="outlined" density="comfortable" class="ce-mono" /></VCol>
                <VCol cols="12" sm="6"><VSelect v-model="form.status" :items="statusOptions" label="Admin status" variant="outlined" density="comfortable" /></VCol>
              </VRow>
            </section>

            <!-- 2 Network -->
            <section id="sec-network" class="ce-sect">
              <div class="ce-sh"><span class="ce-num">02</span><h3>Network</h3></div>
              <p class="ce-sub">Addressing, redundancy, and flow attribution.</p>
              <VRow dense>
                <VCol cols="12" sm="6"><VTextField v-model="form.ip_address" label="IP address" variant="outlined" density="comfortable" class="ce-mono" /></VCol>
                <VCol cols="12" sm="6"><VTextField v-model="form.next_hop_ip" label="Next-hop IP" placeholder="upstream gateway (EdgeConnect)" variant="outlined" density="comfortable" class="ce-mono" /></VCol>
                <VCol cols="12" sm="6"><VTextField v-model="form.flow_exporter_ip" label="Flow exporter IP" placeholder="sFlow agent-id, if different (e.g. me0)" variant="outlined" density="comfortable" class="ce-mono" /></VCol>
                <VCol cols="12" sm="6"><VTextField v-model="form.ha_group" label="HA group" placeholder="e.g. corp-fw, cc-sdwan" variant="outlined" density="comfortable" hint="Same label pairs both HA members" persistent-hint /></VCol>
                <VCol cols="12" sm="6"><VSelect v-model="form.ha_role" :items="[{ title: '— none —', value: null }, { title: 'Active', value: 'active' }, { title: 'Standby', value: 'standby' }]" label="HA role" :disabled="!form.ha_group" variant="outlined" density="comfortable" /></VCol>
              </VRow>
            </section>

            <!-- 3 SNMP -->
            <section id="sec-snmp" class="ce-sect">
              <div class="ce-sh"><span class="ce-num">03</span><h3>SNMP</h3></div>
              <p class="ce-sub">Read credentials for health, interface, and MAC polling.</p>
              <VRow dense>
                <VCol cols="12" sm="6">
                  <VSelect v-model="form.snmp_version" :items="snmpVersionOptions" label="SNMP version"
                    variant="outlined" density="comfortable" />
                </VCol>
                <VCol v-if="form.snmp_version !== 'v3'" cols="12" sm="6">
                  <VTextField v-model="form.snmp_community" label="SNMP community" type="password" :placeholder="editingDevice ? 'Leave blank to keep current' : ''" :hint="editingDevice ? 'Changing the IP address clears stored credentials: enter them again.' : ''" variant="outlined" density="comfortable" />
                </VCol>
                <template v-else>
                  <VCol cols="12" sm="4"><VTextField v-model="form.snmp_v3_username" label="v3 username" variant="outlined" density="comfortable" class="ce-mono" /></VCol>
                  <VCol cols="12" sm="4"><VTextField v-model="form.snmp_v3_auth_key" label="v3 auth key (SHA)" type="password" :placeholder="editingDevice ? 'keep current' : ''" variant="outlined" density="comfortable" /></VCol>
                  <VCol cols="12" sm="4"><VTextField v-model="form.snmp_v3_priv_key" label="v3 priv key (AES)" type="password" :placeholder="editingDevice ? 'keep current' : ''" variant="outlined" density="comfortable" /></VCol>
                </template>
              </VRow>
            </section>

            <!-- 4 SSH -->
            <section id="sec-ssh" class="ce-sect">
              <div class="ce-sh"><span class="ce-num">04</span><h3>SSH</h3></div>
              <p class="ce-sub">For EdgeConnect alarm/tunnel/next-hop polling and on-device tools.</p>
              <VRow dense>
                <VCol cols="12"><VSelect v-model="form.ssh_credential_id" :items="sshCredentials" item-title="name" item-value="id" label="Shared SSH credential" clearable variant="outlined" density="comfortable" hint="Pick a shared credential, or leave empty to use the per-device values below" persistent-hint /></VCol>
                <VCol cols="12" sm="6"><VTextField v-model="form.ssh_username" label="SSH username (per-device)" :disabled="form.ssh_credential_id !== null" variant="outlined" density="comfortable" class="ce-mono" /></VCol>
                <VCol cols="12" sm="6"><VTextField v-model="form.ssh_credential" label="SSH password / key" type="password" :placeholder="editingDevice ? 'Leave blank to keep current' : ''" :disabled="form.ssh_credential_id !== null" variant="outlined" density="comfortable" /></VCol>
              </VRow>
            </section>

            <!-- 5 Notes -->
            <section id="sec-notes" class="ce-sect">
              <div class="ce-sh"><span class="ce-num">05</span><h3>Notes</h3></div>
              <p class="ce-sub">Anything worth remembering about this device.</p>
              <VRow dense><VCol cols="12"><VTextarea v-model="form.notes" label="Notes" variant="outlined" rows="2" auto-grow density="comfortable" /></VCol></VRow>
            </section>
          </div>
        </div>

        <div class="ce-foot">
          <span class="ce-status">{{ form.site_id && form.name && form.ip_address ? 'Ready to save' : 'Site, Name and IP address are required' }}</span>
          <VBtn variant="text" @click="isDialogOpen = false">Cancel</VBtn>
          <VBtn type="submit" color="primary" :loading="isSaving">{{ editingDevice ? 'Save device' : 'Add device' }}</VBtn>
        </div>
      </VForm>
    </VCard>
  </VDialog>

  <VDialog
    v-model="isInterfacesOpen"
    max-width="900"
  >
    <VCard :title="`Interfaces — ${interfacesDevice?.name ?? ''}`">
      <template #append>
        <VBtn icon="ri-close-line" variant="text" size="small" aria-label="Close" @click="isInterfacesOpen = false" />
      </template>
      <VCardText>
        <VDataTable
          :headers="interfaceHeaders"
          :items="interfaces"
          :loading="isInterfacesLoading"
          density="compact"
        >
          <template #item.status="{ item }">
            <span class="d-flex align-center ga-2">
              <span
                class="status-dot"
                :style="{ backgroundColor: item.status === 'up' ? 'rgb(var(--v-theme-success))' : 'rgb(var(--v-theme-error))' }"
              />
              {{ item.status }}
            </span>
          </template>
          <template #item.last_polled_at="{ item }">
            {{ item.last_polled_at ? formatDateTime(item.last_polled_at) : 'Never' }}
          </template>
          <template #item.actions="{ item }">
            <VBtn
              icon="ri-line-chart-line"
              variant="text"
              size="small"
              @click="openInterfaceGraph(item)"
            />
            <VBtn
              icon="ri-history-line"
              variant="text"
              size="small"
              @click="openInterfaceHistory(item)"
            />
          </template>
        </VDataTable>
      </VCardText>
    </VCard>
  </VDialog>

  <VDialog
    v-model="isInterfaceGraphOpen"
    max-width="900"
  >
    <VCard :title="`Graph — ${graphInterface?.if_name ?? ''}`">
      <template #append>
        <VSelect
          v-model="interfaceGraphRange"
          :items="graphRangeOptions"
          density="compact"
          style="width: 140px;"
        />
        <VBtn icon="ri-close-line" variant="text" size="small" aria-label="Close" class="ms-2" @click="isInterfaceGraphOpen = false" />
      </template>
      <VCardText>
        <VAlert
          v-if="interfaceGraphError"
          type="error"
          variant="tonal"
          class="mb-4"
        >
          {{ interfaceGraphError }}
        </VAlert>

        <div
          v-if="isInterfaceGraphLoading"
          class="d-flex justify-center pa-8"
        >
          <VProgressCircular indeterminate />
        </div>

        <template v-else-if="!interfaceGraphError">
          <div class="text-subtitle-1 mb-2">
            Traffic (bytes/interval)
          </div>
          <VueApexCharts
            type="line"
            height="250"
            :options="lineChartOptions"
            :series="interfaceOctetsSeries"
          />

          <div class="text-subtitle-1 mb-2 mt-4">
            Discards (per interval)
          </div>
          <VueApexCharts
            type="line"
            height="200"
            :options="lineChartOptions"
            :series="interfaceDiscardsSeries"
          />
        </template>
      </VCardText>
    </VCard>
  </VDialog>

  <VDialog
    v-model="isInterfaceHistoryOpen"
    max-width="600"
  >
    <VCard :title="`Alert History — ${historyInterface?.if_name ?? ''}`">
      <template #append>
        <VBtn icon="ri-close-line" variant="text" size="small" aria-label="Close" @click="isInterfaceHistoryOpen = false" />
      </template>
      <VCardText>
        <VDataTable
          :headers="interfaceHistoryHeaders"
          :items="interfaceAlerts"
          :loading="isInterfaceHistoryLoading"
        >
          <template #item.started_at="{ item }">
            {{ formatDateTime(item.started_at) }}
          </template>
          <template #item.ended_at="{ item }">
            {{ item.ended_at ? formatDateTime(item.ended_at) : 'Ongoing' }}
          </template>
        </VDataTable>
      </VCardText>
    </VCard>
  </VDialog>

  <VDialog
    v-model="isVerifyOpen"
    max-width="900"
  >
    <VCard :title="`SSH Verify — ${verifyDevice?.name ?? ''}`">
      <template #append>
        <VBtn
          :loading="isVerifyRunning"
          @click="runVerifyNow"
        >
          Verify Now
        </VBtn>
        <VBtn icon="ri-close-line" variant="text" size="small" aria-label="Close" class="ms-2" @click="isVerifyOpen = false" />
      </template>
      <VCardText>
        <VAlert
          v-if="verifyError"
          type="error"
          variant="tonal"
          class="mb-4"
        >
          {{ verifyError }}
        </VAlert>

        <div class="mb-4">
          <div class="text-subtitle-1 mb-2">
            Next-Hop Status
          </div>
          <span
            v-if="verifyNextHopReachable === null"
            class="text-disabled"
          >Not configured</span>
          <span
            v-else
            class="d-flex align-center ga-2"
          >
            <span
              class="status-dot"
              :style="{ backgroundColor: verifyNextHopReachable ? 'rgb(var(--v-theme-success))' : 'rgb(var(--v-theme-error))' }"
            />
            {{ verifyNextHopReachable ? 'Reachable' : 'Unreachable' }}
          </span>
        </div>

        <div class="text-subtitle-1 mb-2">
          Active Alarms
        </div>
        <VDataTable
          :headers="alarmHeaders"
          :items="verifyAlarms"
          :loading="isVerifyLoading"
          density="compact"
          class="mb-4"
        >
          <template #item.first_seen_at="{ item }">
            {{ formatDateTime(item.first_seen_at) }}
          </template>
        </VDataTable>

        <div class="text-subtitle-1 mb-2">
          Tunnels
        </div>
        <VDataTable
          :headers="tunnelHeaders"
          :items="verifyTunnels"
          :loading="isVerifyLoading"
          density="compact"
        >
          <template #item.status="{ item }">
            <span class="d-flex align-center ga-2">
              <span
                class="status-dot"
                :style="{ backgroundColor: item.status === 'up' ? 'rgb(var(--v-theme-success))' : 'rgb(var(--v-theme-error))' }"
              />
              {{ item.status }}
            </span>
          </template>
          <template #item.last_checked_at="{ item }">
            {{ item.last_checked_at ? formatDateTime(item.last_checked_at) : 'Never' }}
          </template>
          <template #item.actions="{ item }">
            <VBtn
              icon="ri-line-chart-line"
              variant="text"
              size="small"
              @click="openTunnelGraph(item)"
            />
            <VBtn
              icon="ri-history-line"
              variant="text"
              size="small"
              @click="openTunnelHistory(item)"
            />
          </template>
        </VDataTable>
      </VCardText>
    </VCard>
  </VDialog>

  <VDialog
    v-model="isTunnelHistoryOpen"
    max-width="600"
  >
    <VCard :title="`Alert History — ${historyTunnel?.tunnel_name ?? ''}`">
      <template #append>
        <VBtn icon="ri-close-line" variant="text" size="small" aria-label="Close" @click="isTunnelHistoryOpen = false" />
      </template>
      <VCardText>
        <VDataTable
          :headers="tunnelHistoryHeaders"
          :items="tunnelAlerts"
          :loading="isTunnelHistoryLoading"
        >
          <template #item.started_at="{ item }">
            {{ formatDateTime(item.started_at) }}
          </template>
          <template #item.ended_at="{ item }">
            {{ item.ended_at ? formatDateTime(item.ended_at) : 'Ongoing' }}
          </template>
        </VDataTable>
      </VCardText>
    </VCard>
  </VDialog>

  <VDialog
    v-model="isTunnelGraphOpen"
    max-width="900"
  >
    <VCard :title="`Graph — ${graphTunnel?.tunnel_name ?? ''}`">
      <template #append>
        <VSelect
          v-model="tunnelGraphRange"
          :items="graphRangeOptions"
          density="compact"
          style="width: 140px;"
        />
        <VBtn icon="ri-close-line" variant="text" size="small" aria-label="Close" class="ms-2" @click="isTunnelGraphOpen = false" />
      </template>
      <VCardText>
        <VAlert
          v-if="tunnelGraphError"
          type="error"
          variant="tonal"
          class="mb-4"
        >
          {{ tunnelGraphError }}
        </VAlert>

        <div
          v-if="isTunnelGraphLoading"
          class="d-flex justify-center pa-8"
        >
          <VProgressCircular indeterminate />
        </div>

        <VueApexCharts
          v-else-if="!tunnelGraphError"
          type="line"
          height="250"
          :options="lineChartOptions"
          :series="tunnelDiscardsSeries"
        />
      </VCardText>
    </VCard>
  </VDialog>
  </div>
</template>

<style scoped>
.status-dot {
  display: inline-block;
  width: 8px;
  height: 8px;
  border-radius: 50%;
}
.new-dot {
  display: inline-block;
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: rgb(var(--v-theme-success));
}

/* The whole row opens the device — say so with the cursor, since only the name
   used to be clickable and everything else looked inert. */
.devices__table :deep(tbody tr) { cursor: pointer; }

/* Flat operator skin: uppercase faint header on a recessed panel, hairline rows. */
.devices__table :deep(thead th) {
  text-transform: uppercase;
  font-size: 10px;
  letter-spacing: 0.1em;
  font-weight: 600;
  color: rgba(var(--v-theme-on-surface), 0.5) !important;
  background: rgb(var(--v-theme-background)) !important;
}
.devices__table :deep(tbody td) {
  border-bottom: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)) !important;
}

/* Device cell — type icon in a status-tinted tile, then name + IP + role chip. */
.dev-cell { display: flex; align-items: center; gap: 12px; padding: 6px 0; }
.dev-ic {
  inline-size: 32px;
  block-size: 32px;
  border-radius: 8px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex: none;
}
.dev-meta { min-width: 0; }
.dev-name {
  display: flex;
  align-items: center;
  font-family: 'IBM Plex Mono', monospace;
  font-weight: 600;
  font-size: 13px;
}
.dev-name a { text-decoration: none; }
.dev-sub { display: flex; align-items: center; gap: 8px; margin-top: 2px; }
.dev-ip {
  font-family: 'IBM Plex Mono', monospace;
  font-size: 11px;
  color: rgba(var(--v-theme-on-surface), 0.5);
}

/* Model + site subline */
.dev-stack { display: flex; flex-direction: column; }
.dev-ink { color: rgb(var(--v-theme-on-surface)); }
.dev-sub-faint { font-size: 11px; color: rgba(var(--v-theme-on-surface), 0.5); }
.dev-mono { font-family: 'IBM Plex Mono', monospace; }
.dev-dim { color: rgba(var(--v-theme-on-surface), 0.7); }

/* Role chip — app role hues (blue/violet/cyan), never a severity colour. */
.role-chip {
  font-size: 10px;
  font-weight: 600;
  padding: 1px 8px;
  border-radius: 10px;
  line-height: 1.6;
  text-transform: capitalize;
}
.role-chip--switch { background: rgba(76, 141, 255, 0.14); color: #6BA5FF; }
.role-chip--edgeconnect { background: rgba(139, 124, 246, 0.16); color: #A99CFF; }
.role-chip--firewall { background: rgba(6, 182, 212, 0.16); color: #3AC7DE; }

/* Status — coloured dot + short word, sized to the narrow column. */
.dev-status { display: inline-flex; align-items: center; gap: 6px; font-weight: 600; font-size: 12px; }
.dev-status__dot { inline-size: 7px; block-size: 7px; border-radius: 50%; flex: none; }

/* Fit-to-width: kill the horizontal scrollbar the operator disliked. Auto table
   layout lets wide cell content (the response sparkline, the 5-button action
   cluster) stretch the row past the viewport, so we pin a fixed layout with
   explicit column widths that sum under the container, tighten the default 16px
   gutters, and let the long text cells ellipsis instead of forcing overflow. */
.devices__table :deep(table) { table-layout: fixed; width: 100%; }
.devices__table :deep(td),
.devices__table :deep(th) { padding-inline: 10px !important; }
.devices__table :deep(th:nth-child(1)), .devices__table :deep(td:nth-child(1)) { width: 230px; }
.devices__table :deep(th:nth-child(2)), .devices__table :deep(td:nth-child(2)) { width: 100px; }
.devices__table :deep(th:nth-child(3)), .devices__table :deep(td:nth-child(3)) { width: 132px; }
.devices__table :deep(th:nth-child(4)), .devices__table :deep(td:nth-child(4)) { width: 108px; }
.devices__table :deep(th:nth-child(5)), .devices__table :deep(td:nth-child(5)) { width: 84px; }
.devices__table :deep(th:nth-child(6)), .devices__table :deep(td:nth-child(6)) { width: 116px; }
.devices__table :deep(td:nth-child(7) .v-btn) { inline-size: 30px; block-size: 30px; }
/* long identity text truncates rather than forcing the row wider */
.dev-name, .dev-sub-faint, .dev-mono { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.dev-vendor { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; display: block; }

/* Hostname reconciliation — a review surface. Flat, no glow: the only colour is
   the amber that means "this box was physically replaced". */
.dev-drift { font-size: 10px; color: rgb(var(--v-theme-warning)); }
.hd-head { display: flex; align-items: flex-start; gap: 12px; padding: 18px 20px 12px; }
.hd-head-main { min-inline-size: 0; }
.hd-title { font-size: 1.05rem; font-weight: 700; }

/* Hardware history: a ledger, so the values line up down the column and the eye
   can run the "was" against the "now" without reading either in full. */
.hw-table { inline-size: 100%; border-collapse: collapse; }
.hw-table th {
  font-size: 10px; letter-spacing: .12em; text-transform: uppercase;
  color: var(--nodus-ink-dim); font-weight: 600; text-align: start;
  padding: 0 10px 6px 0; border-block-end: 1px solid var(--nodus-rule);
}
.hw-table td {
  padding: 8px 10px 8px 0; font-size: 12px; vertical-align: top;
  border-block-end: 1px solid #161B23;
}
/* The outgoing value is context, not the news — it recedes so the new one reads. */
.hw-was { color: var(--nodus-ink-dim); text-decoration: line-through; }
.hd-sub { font-size: .82rem; color: rgba(var(--v-theme-on-surface), .6); margin-block-start: 3px; }

.hd-tools {
  display: flex; align-items: center; gap: 10px;
  padding: 0 20px 14px;
  border-block-end: 1px solid rgba(var(--v-theme-on-surface), .1);
}
.hd-search { max-inline-size: 380px; }

.hd-body { padding: 0 20px !important; }
.hd-none { padding: 28px 0; color: rgba(var(--v-theme-on-surface), .6); font-size: .9rem; }

.hd-group { margin-block: 16px 6px; }
.hd-group-head {
  display: flex; align-items: center; gap: 8px;
  padding-block-end: 6px;
  border-block-end: 1px solid rgba(var(--v-theme-on-surface), .08);
  cursor: pointer;
}
.hd-group-name { font-size: .78rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase;
  color: rgba(var(--v-theme-on-surface), .7); }
.hd-group-count {
  font-size: .7rem; font-variant-numeric: tabular-nums;
  background: rgba(var(--v-theme-on-surface), .08); border-radius: 999px; padding: 1px 7px;
  color: rgba(var(--v-theme-on-surface), .7);
}
.hd-group-toggle {
  margin-inline-start: auto;
  display: inline-flex; align-items: center; gap: 4px;
  font-size: .68rem; letter-spacing: .04em; text-transform: none;
  color: rgba(var(--v-theme-on-surface), .35);
  opacity: 0; transition: opacity .12s ease;
}
.hd-group-head:hover .hd-group-toggle,
.hd-group-head:focus-visible .hd-group-toggle { opacity: 1; }

.hd-row {
  display: flex; align-items: center; gap: 10px;
  padding: 10px 8px 10px 0;
  border-block-end: 1px solid rgba(var(--v-theme-on-surface), .06);
  border-inline-start: 3px solid transparent;
  transition: background .12s ease, border-color .12s ease;
}
.hd-row:last-child { border-block-end: 0; }
.hd-row.is-picked {
  background: rgba(var(--v-theme-primary), .06);
  border-inline-start-color: rgb(var(--v-theme-primary));
}
.hd-check { flex: 0 0 auto; }
.hd-main { flex: 1 1 auto; min-inline-size: 0; }

.hd-rename { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; font-size: .9rem; }
/* The outgoing name recedes, the incoming one leads. No strikethrough — the old
   name is being replaced, not cancelled, and it is still what is on the label. */
.hd-from { color: rgba(var(--v-theme-on-surface), .5); }
.hd-arrow { color: rgba(var(--v-theme-on-surface), .35); }
.hd-to { font-weight: 700; }

.hd-facts {
  display: flex; align-items: center; gap: 6px; flex-wrap: wrap;
  margin-block-start: 3px; font-size: .74rem; color: rgba(var(--v-theme-on-surface), .55);
}
.hd-dot { opacity: .5; }

.hd-evidence { flex: 0 0 auto; text-align: end; }
.hd-serial { font-size: .66rem; color: rgba(var(--v-theme-on-surface), .45); margin-block-start: 3px; }

.hd-foot { border-block-start: 1px solid rgba(var(--v-theme-on-surface), .1); padding: 12px 20px; }
.hd-count { font-size: .8rem; color: rgba(var(--v-theme-on-surface), .7); font-variant-numeric: tabular-nums; }

/* Next-generation look: labels and column heads in sentence case. */
.devices__table :deep(thead th),
.hw-table th,
.hd-group-name { text-transform: none; letter-spacing: 0; font-size: 12px; font-weight: 500; }
</style>
