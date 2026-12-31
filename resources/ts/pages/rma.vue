<script setup lang="ts">
import { api } from '@/composables/useApi'
import { useAuthStore } from '@/stores/auth'
import { formatDateTime } from '@/utils/datetime'

definePage({ meta: { layout: 'default' } })

type Status = 'case_opened' | 'rma_approved' | 'replacement_shipped' | 'replacement_received' | 'installed' | 'return_shipped' | 'closed' | 'cancelled'

interface Flag { kind: string, tone: 'error' | 'warning', text: string }
interface Rma {
  id: number
  item: string
  device_id: number | null
  device_name: string | null
  device_serial: string | null
  site_id: number | null
  site_name: string | null
  vendor: string | null
  model: string | null
  case_number: string | null
  rma_number: string | null
  failed_serial: string | null
  replacement_serial: string | null
  reason: string
  status: Status
  outbound_carrier: string | null
  outbound_tracking: string | null
  return_carrier: string | null
  return_tracking: string | null
  return_due_on: string | null
  return_due: string | null
  opened_at: string
  status_changed_at: string
  attention: Flag[]
  events?: { id: number, user_name: string | null, kind: string, status: Status | null, note: string | null, created_at: string }[]
}
interface DeviceOption { id: number, name: string, vendor: string | null, model: string | null, serial_number: string | null }

const auth = useAuthStore()
const route = useRoute()
const router = useRouter()
const notify = useNotify()

const canEdit = computed(() => ['analyst', 'admin', 'super_admin'].includes(auth.user?.role ?? ''))

const rows = ref<Rma[]>([])
const counts = ref<Record<string, number>>({})
const loading = ref(false)
const showClosed = ref(false)

const statusLabel: Record<Status, string> = {
  case_opened: 'Case opened',
  rma_approved: 'RMA approved',
  replacement_shipped: 'Replacement shipped',
  replacement_received: 'Replacement received',
  installed: 'Installed',
  return_shipped: 'Old unit shipped back',
  closed: 'Closed',
  cancelled: 'Cancelled',
}
const statusTone: Record<Status, string> = {
  case_opened: 'info',
  rma_approved: 'info',
  replacement_shipped: 'info',
  replacement_received: 'warning',
  installed: 'warning',
  return_shipped: 'success',
  closed: 'secondary',
  cancelled: 'secondary',
}
const statusOptions = (Object.keys(statusLabel) as Status[]).map(value => ({ title: statusLabel[value], value }))

// What happens next, so a row says what it is waiting for without opening it.
function nextStep(r: Rma): string {
  switch (r.status) {
    case 'case_opened': return 'Waiting for the vendor to approve the case and give an RMA number.'
    case 'rma_approved': return 'Waiting for the replacement to ship. Add the tracking number when the vendor sends it.'
    case 'replacement_shipped': return 'In transit. Mark it received when the box arrives.'
    case 'replacement_received': return r.device_id ? 'Install it. Nodus marks this step by itself when the device reports the new serial.' : 'Install it, then mark it installed.'
    case 'installed': return `Ship the failed unit back${r.return_due ? ` by ${shortDate(r.return_due)}` : ''} and add the return tracking.`
    case 'return_shipped': return 'Close it once the vendor confirms the unit arrived.'
    default: return ''
  }
}

function shortDate(d: string): string {
  return new Date(`${d.slice(0, 10)}T12:00:00`).toLocaleDateString(undefined, { month: 'short', day: 'numeric' })
}

const carriers = [
  { title: 'UPS', value: 'ups' },
  { title: 'FedEx', value: 'fedex' },
  { title: 'DHL', value: 'dhl' },
  { title: 'USPS', value: 'usps' },
  { title: 'Other', value: 'other' },
]
const trackBase: Record<string, string> = {
  ups: 'https://www.ups.com/track?tracknum=',
  fedex: 'https://www.fedex.com/fedextrack/?trknbr=',
  dhl: 'https://www.dhl.com/us-en/home/tracking.html?tracking-id=',
  usps: 'https://tools.usps.com/go/TrackConfirmAction?tLabels=',
}
function trackUrl(carrier: string | null, number: string | null): string | null {
  return carrier && number && trackBase[carrier] ? trackBase[carrier] + encodeURIComponent(number) : null
}

async function load() {
  loading.value = true
  try {
    const res = await api<{ data: Rma[], counts: Record<string, number> }>(`/api/rmas?show=${showClosed.value ? 'all' : 'open'}`)

    rows.value = res.data
    counts.value = res.counts
  }
  finally { loading.value = false }
}
watch(showClosed, load)

const tiles = computed(() => [
  { key: 'open', title: 'Open', hint: 'not closed yet', tone: 'info' },
  { key: 'vendor', title: 'With the vendor', hint: 'waiting on approval or shipping', tone: 'info' },
  { key: 'on_site', title: 'Arrived, not installed', hint: 'the box is at the site', tone: 'warning' },
  { key: 'return_owed', title: 'Return owed', hint: 'failed unit still to ship back', tone: 'warning' },
  { key: 'attention', title: 'Needs attention', hint: 'overdue or stalled', tone: 'error' },
])

// ── Drawer: open a new RMA or work an existing one ──────────────────────────
const devices = ref<DeviceOption[]>([])
async function loadDevices() {
  if (devices.value.length)
    return
  const res = await api<DeviceOption[] | { data: DeviceOption[] }>('/api/devices')

  devices.value = Array.isArray(res) ? res : res.data
}

const blank = () => ({
  id: null as number | null,
  device_id: null as number | null,
  item: '',
  vendor: '',
  model: '',
  reason: '',
  case_number: '',
  rma_number: '',
  failed_serial: '',
  replacement_serial: '',
  status: 'case_opened' as Status,
  outbound_carrier: null as string | null,
  outbound_tracking: '',
  return_carrier: null as string | null,
  return_tracking: '',
  return_due_on: '',
  note: '',
})
const drawer = ref({ open: false, saving: false, form: blank(), events: [] as NonNullable<Rma['events']> })

// Picking a managed device fills in what Nodus already knows about it.
function pickDevice(id: number | null) {
  const d = devices.value.find(x => x.id === id)
  if (!d || drawer.value.form.id)
    return
  const f = drawer.value.form

  f.item = f.item || d.name
  f.vendor = f.vendor || (d.vendor ?? '')
  f.model = f.model || (d.model ?? '')
  f.failed_serial = f.failed_serial || (d.serial_number ?? '')
}

async function openNew(deviceId: number | null = null) {
  drawer.value = { open: true, saving: false, form: blank(), events: [] }
  if (!canEdit.value)
    return
  await loadDevices()
  if (deviceId) {
    drawer.value.form.device_id = deviceId
    pickDevice(deviceId)
  }
}

async function openRow(r: Rma) {
  drawer.value = {
    open: true,
    saving: false,
    events: [],
    form: {
      id: r.id,
      device_id: r.device_id,
      item: r.item,
      vendor: r.vendor ?? '',
      model: r.model ?? '',
      reason: r.reason,
      case_number: r.case_number ?? '',
      rma_number: r.rma_number ?? '',
      failed_serial: r.failed_serial ?? '',
      replacement_serial: r.replacement_serial ?? '',
      status: r.status,
      outbound_carrier: r.outbound_carrier,
      outbound_tracking: r.outbound_tracking ?? '',
      return_carrier: r.return_carrier,
      return_tracking: r.return_tracking ?? '',
      return_due_on: r.return_due_on ?? '',
      note: '',
    },
  }
  loadDevices()
  drawer.value.events = (await api<Rma>(`/api/rmas/${r.id}`)).events ?? []
}

async function save() {
  const f = drawer.value.form
  const body: Record<string, unknown> = { ...f }

  delete body.id
  for (const k of Object.keys(body)) {
    if (body[k] === '')
      body[k] = null
  }
  drawer.value.saving = true
  try {
    if (f.id)
      await api(`/api/rmas/${f.id}`, { method: 'PUT', body })
    else
      await api('/api/rmas', { method: 'POST', body })
    notify.success(f.id ? 'RMA updated' : 'RMA opened')
    drawer.value.open = false
    await load()
  }
  finally { drawer.value.saving = false }
}

onMounted(async () => {
  await load()

  // "Open RMA" on a device page lands here with the device already chosen.
  const q = Number((route.query as Record<string, string>).device)
  if (q) {
    await openNew(q)
    router.replace({ query: {} })
  }

  // A row on a device page lands here with that RMA to open.
  const openId = Number((route.query as Record<string, string>).open)
  if (openId) {
    try { await openRow(await api<Rma>(`/api/rmas/${openId}`)) }
    catch { /* gone: the list still stands */ }
    router.replace({ query: {} })
  }
})
</script>

<template>
  <div>
    <div class="page-head">
      <div>
        <h4 class="text-h4 mb-1">
          RMA Tracking
        </h4>
        <p class="text-body-2 text-medium-emphasis mb-0">
          Failed hardware, from the vendor case to the old unit going back. Nodus chases the steps that get forgotten.
        </p>
      </div>
      <div class="d-flex align-center ga-3">
        <VSwitch v-model="showClosed" label="Show closed" hide-details density="compact" />
        <VBtn v-if="canEdit" color="primary" prepend-icon="ri-add-line" @click="openNew()">
          Open RMA
        </VBtn>
      </div>
    </div>

    <div class="nx-tiles">
      <div v-for="t in tiles" :key="t.key" class="nx-tile" :class="[`nx-tile--${t.tone}`, { 'is-zero': !counts[t.key] }]">
        <span><i />{{ t.title }}</span>
        <b>{{ counts[t.key] ?? 0 }}</b>
        <small>{{ t.hint }}</small>
      </div>
    </div>

    <VCard>
      <VProgressLinear v-if="loading" indeterminate color="primary" />
      <VTable class="nx-rows">
        <thead>
          <tr>
            <th>Item</th><th>Vendor reference</th><th>Status</th><th>Serials</th><th>Tracking</th><th>Opened</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="r in rows" :key="r.id" class="rma-row" @click="openRow(r)">
            <td>
              <div class="font-weight-medium">
                {{ r.item }}
              </div>
              <div class="text-caption text-medium-emphasis">
                {{ [r.site_name, r.vendor, r.model].filter(Boolean).join(' · ') || 'not in Nodus' }}
              </div>
            </td>
            <td @click.stop>
              <div v-if="r.rma_number">
                <span class="text-caption text-medium-emphasis">RMA</span> <span class="mono">{{ r.rma_number }}</span> <CopyBtn :text="r.rma_number" label="RMA number" />
              </div>
              <div v-if="r.case_number">
                <span class="text-caption text-medium-emphasis">Case</span> <span class="mono">{{ r.case_number }}</span> <CopyBtn :text="r.case_number" label="case number" />
              </div>
              <span v-if="!r.rma_number && !r.case_number" class="text-medium-emphasis">no case number yet</span>
            </td>
            <td class="rma-why">
              <span class="nx-pill" :class="`nx-pill--${statusTone[r.status]}`">{{ statusLabel[r.status] }}</span>
              <div v-for="a in r.attention" :key="a.kind" class="text-caption mt-1" :class="a.tone === 'error' ? 'text-error' : 'text-warning'">
                {{ a.text }}
              </div>
              <div v-if="!r.attention.length && nextStep(r)" class="text-caption text-medium-emphasis mt-1">
                {{ nextStep(r) }}
              </div>
            </td>
            <td @click.stop>
              <div v-if="r.failed_serial">
                <span class="text-caption text-medium-emphasis">Failed</span> <span class="mono">{{ r.failed_serial }}</span> <CopyBtn :text="r.failed_serial" label="failed serial" />
              </div>
              <div v-if="r.replacement_serial">
                <span class="text-caption text-medium-emphasis">New</span> <span class="mono">{{ r.replacement_serial }}</span> <CopyBtn :text="r.replacement_serial" label="replacement serial" />
              </div>
              <span v-if="!r.failed_serial && !r.replacement_serial" class="text-medium-emphasis">—</span>
            </td>
            <td @click.stop>
              <div v-if="r.outbound_tracking">
                <span class="text-caption text-medium-emphasis">To us</span>
                <a v-if="trackUrl(r.outbound_carrier, r.outbound_tracking)" :href="trackUrl(r.outbound_carrier, r.outbound_tracking)!" target="_blank" rel="noopener noreferrer" class="mono">{{ r.outbound_tracking }}</a>
                <span v-else class="mono">{{ r.outbound_tracking }}</span>
                <CopyBtn :text="r.outbound_tracking" label="tracking number" />
              </div>
              <div v-if="r.return_tracking">
                <span class="text-caption text-medium-emphasis">Back</span>
                <a v-if="trackUrl(r.return_carrier, r.return_tracking)" :href="trackUrl(r.return_carrier, r.return_tracking)!" target="_blank" rel="noopener noreferrer" class="mono">{{ r.return_tracking }}</a>
                <span v-else class="mono">{{ r.return_tracking }}</span>
                <CopyBtn :text="r.return_tracking" label="tracking number" />
              </div>
              <span v-if="!r.outbound_tracking && !r.return_tracking" class="text-medium-emphasis">—</span>
            </td>
            <td class="text-no-wrap">
              {{ formatDateTime(r.opened_at) }}
            </td>
          </tr>
          <tr v-if="!rows.length && !loading">
            <td colspan="6" class="text-center text-medium-emphasis py-8">
              {{ showClosed ? 'No RMAs recorded yet.' : 'No open RMAs.' }}
            </td>
          </tr>
        </tbody>
      </VTable>
    </VCard>

    <VDialog v-model="drawer.open" transition="slide-x-reverse-transition" content-class="nodus-drawer">
      <VCard :title="drawer.form.id ? drawer.form.item : 'Open an RMA'">
        <template #append>
          <VBtn icon="ri-close-line" variant="text" size="small" aria-label="Close" @click="drawer.open = false" />
        </template>
        <VCardText>
          <VAutocomplete
            v-if="!drawer.form.id"
            v-model="drawer.form.device_id"
            :items="devices"
            item-title="name"
            item-value="id"
            label="Device in Nodus (optional)"
            clearable
            class="mb-4"
            @update:model-value="pickDevice"
          />
          <VTextField v-model="drawer.form.item" label="What is being replaced" placeholder="BRANCH-SW01, or: access point, front office" class="mb-4" />
          <VTextarea v-model="drawer.form.reason" label="What failed" placeholder="PoE controller delivers no power after a voltage injection on ge-0/0/0" rows="3" class="mb-4" />
          <VRow dense class="mb-2">
            <VCol cols="12" sm="6">
              <VTextField v-model="drawer.form.vendor" label="Vendor" placeholder="Juniper" />
            </VCol>
            <VCol cols="12" sm="6">
              <VTextField v-model="drawer.form.model" label="Model" placeholder="EX2300-48P" />
            </VCol>
            <VCol cols="12" sm="6">
              <VTextField v-model="drawer.form.case_number" label="Vendor case number" />
            </VCol>
            <VCol cols="12" sm="6">
              <VTextField v-model="drawer.form.rma_number" label="RMA number" />
            </VCol>
            <VCol cols="12" sm="6">
              <VTextField v-model="drawer.form.failed_serial" label="Failed unit serial" class="mono" />
            </VCol>
            <VCol cols="12" sm="6">
              <VTextField v-model="drawer.form.replacement_serial" label="Replacement serial" class="mono" />
            </VCol>
          </VRow>

          <VSelect v-model="drawer.form.status" :items="statusOptions" label="Status" class="mb-4" />

          <div class="text-body-2 font-weight-medium mb-2">
            Replacement on its way to us
          </div>
          <VRow dense class="mb-2">
            <VCol cols="12" sm="4">
              <VSelect v-model="drawer.form.outbound_carrier" :items="carriers" label="Carrier" clearable />
            </VCol>
            <VCol cols="12" sm="8">
              <VTextField v-model="drawer.form.outbound_tracking" label="Tracking number" class="mono" />
            </VCol>
          </VRow>

          <div class="text-body-2 font-weight-medium mb-2">
            Failed unit going back
          </div>
          <VRow dense class="mb-2">
            <VCol cols="12" sm="4">
              <VSelect v-model="drawer.form.return_carrier" :items="carriers" label="Carrier" clearable />
            </VCol>
            <VCol cols="12" sm="8">
              <VTextField v-model="drawer.form.return_tracking" label="Tracking number" class="mono" />
            </VCol>
            <VCol cols="12">
              <VTextField v-model="drawer.form.return_due_on" type="date" label="Vendor wants it back by" hint="Leave empty to count 10 days from the day the replacement arrives." persistent-hint />
            </VCol>
          </VRow>

          <VTextarea v-if="drawer.form.id" v-model="drawer.form.note" label="Note for the timeline (optional)" rows="2" class="mt-4" />

          <div class="nx-form-actions">
            <VBtn variant="text" @click="drawer.open = false">
              {{ canEdit ? 'Cancel' : 'Close' }}
            </VBtn>
            <VBtn v-if="canEdit" color="primary" :loading="drawer.saving" :disabled="!drawer.form.item.trim() || !drawer.form.reason.trim()" @click="save">
              {{ drawer.form.id ? 'Save' : 'Open RMA' }}
            </VBtn>
          </div>

          <template v-if="drawer.events.length">
            <div class="text-body-2 font-weight-medium mt-6 mb-2">
              Timeline
            </div>
            <div v-for="e in drawer.events" :key="e.id" class="rma-event">
              <div class="text-caption text-medium-emphasis">
                {{ formatDateTime(e.created_at) }} · {{ e.user_name ?? 'unknown' }}
              </div>
              <div>
                <span v-if="e.status" class="nx-pill" :class="`nx-pill--${statusTone[e.status]}`">{{ statusLabel[e.status] }}</span>
                <span v-if="e.note" class="text-body-2" :class="{ 'ms-2': e.status }">{{ e.note }}</span>
              </div>
            </div>
          </template>
        </VCardText>
      </VCard>
    </VDialog>
  </div>
</template>
