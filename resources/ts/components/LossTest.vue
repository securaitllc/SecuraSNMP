<script setup lang="ts">
import { api } from '@/composables/useApi'
import { useAuthStore } from '@/stores/auth'
import { formatDateTime } from '@/utils/datetime'

// A loss test run from the site's SD-WAN appliance, out the circuit's own WAN port,
// with another WAN as the control. The result is evidence to send the carrier.
const props = defineProps<{ circuitId: number, insertable?: boolean }>()
const emit = defineEmits<{ insert: [text: string] }>()

const auth = useAuthStore()

interface Leg { key: string, label: string, sent: number, received: number, unread: number, loss_pct: number | null, rtt_ms: number | null }
interface Test { id: number, status: 'running' | 'done' | 'failed', rounds_done: number, rounds_total: number, results: Leg[] | null, error: string | null, device_name: string | null, requested_by_name: string | null, started_at: string | null, summary: string, verdict: { code: string, text: string, send: boolean } | null }

const tests = ref<Test[]>([])
const starting = ref(false)
const error = ref('')
const latest = computed(() => tests.value[0] ?? null)
const running = computed(() => latest.value?.status === 'running')

let timer: ReturnType<typeof setInterval> | null = null
function watch() {
  if (running.value && !timer)
    timer = setInterval(load, 5000)
  if (!running.value && timer) {
    clearInterval(timer)
    timer = null
  }
}
async function load() {
  try {
    tests.value = (await api<{ data: Test[] }>(`/api/circuits/${props.circuitId}/loss-tests`)).data
  }
  catch { /* keep what is shown */ }
  watch()
}
async function start() {
  starting.value = true
  error.value = ''
  try {
    await api(`/api/circuits/${props.circuitId}/loss-tests`, { method: 'POST' })
    await load()
  }
  catch (e: any) { error.value = e?.data?.message ?? 'The test could not be started.' }
  finally { starting.value = false }
}
function lossClass(l: Leg) {
  if (l.loss_pct === null)
    return ''

  return l.loss_pct >= 2 ? 'lt-bad' : 'lt-ok'
}

onMounted(load)
onBeforeUnmount(() => { if (timer) clearInterval(timer) })
</script>

<template>
  <div class="loss-test">
    <div class="d-flex align-center flex-wrap ga-2">
      <span class="text-caption text-medium-emphasis me-1">Loss test from the SD-WAN appliance</span>
      <VBtn
        v-if="auth.can('tests')" size="small" variant="tonal" prepend-icon="ri-pulse-line"
        :loading="starting" :disabled="running" @click="start"
      >
        {{ latest ? 'Run again' : 'Run loss test' }}
      </VBtn>
      <span v-if="!latest && !error" class="text-caption text-disabled">50 pings out this circuit's WAN port. Another WAN at the site is pinged at the same time, only to compare: if it is clean and this one is not, the fault is not ours. About 3 minutes.</span>
    </div>
    <VAlert v-if="error" type="warning" variant="tonal" density="compact" class="mt-2">{{ error }}</VAlert>

    <div v-if="latest" class="mt-2">
      <div class="text-caption text-medium-emphasis">
        {{ latest.device_name ?? 'Appliance' }} · {{ latest.started_at ? formatDateTime(latest.started_at) : '' }}<span v-if="latest.requested_by_name"> · {{ latest.requested_by_name }}</span>
        <span v-if="running"> · running, round {{ latest.rounds_done }} of {{ latest.rounds_total }}</span>
      </div>
      <VProgressLinear v-if="running" :model-value="latest.rounds_total ? latest.rounds_done / latest.rounds_total * 100 : 0" height="3" class="my-1" />
      <div v-if="latest.status === 'failed'" class="text-caption text-warning">Not measured: {{ latest.error }}</div>
      <div v-for="l in (latest.results ?? [])" :key="l.key" class="lt-row">
        <span class="lt-label">{{ l.label }}</span>
        <span v-if="l.sent" class="lt-num" :class="lossClass(l)">{{ l.loss_pct }}% loss</span>
        <span v-if="l.sent" class="lt-dim">{{ l.received }}/{{ l.sent }} received<span v-if="l.rtt_ms !== null"> · {{ l.rtt_ms }} ms</span></span>
        <span v-else class="lt-dim">no reading yet</span>
      </div>
      <!-- What it means and whose move it is. -->
      <div v-if="latest.verdict" class="lt-verdict" :class="`lt-verdict--${latest.verdict.code}`">
        <strong>{{ ({ carrier: 'Carrier problem', local: 'Our side first', unconfirmed: 'Check our side, then the carrier', gateway_only: 'Not a fault', clean: 'Clean now' } as Record<string, string>)[latest.verdict.code] }}.</strong>
        {{ latest.verdict.text }}
      </div>
      <div v-if="latest.status === 'done' && latest.summary" class="d-flex align-center ga-2 mt-1">
        <CopyBtn :text="latest.summary" label="Copy result" />
        <VBtn v-if="insertable && latest.verdict?.send" size="x-small" variant="tonal" color="primary" @click="emit('insert', latest.summary)">Add to the email</VBtn>
        <span v-else-if="insertable" class="lt-dim">Not evidence for the carrier, so it is not added to the email.</span>
      </div>
    </div>
  </div>
</template>

<style scoped>
.lt-row { display: flex; align-items: baseline; gap: 12px; flex-wrap: wrap; padding: 3px 0; font-size: 12.5px; }
.lt-label { min-width: 260px; }
.lt-num { font-family: 'IBM Plex Mono', ui-monospace, monospace; font-weight: 600; }
.lt-bad { color: rgb(var(--v-theme-error)); }
.lt-ok { color: rgb(var(--v-theme-success)); }
.lt-verdict { margin: 6px 0; padding: 8px 10px; font-size: 12.5px; line-height: 1.45; border-inline-start: 3px solid rgba(var(--v-theme-on-surface), .4); background: rgba(var(--v-theme-on-surface), .05); }
.lt-verdict--carrier { border-inline-start-color: rgb(var(--v-theme-error)); }
.lt-verdict--local, .lt-verdict--unconfirmed { border-inline-start-color: rgb(var(--v-theme-warning)); }
.lt-verdict--clean, .lt-verdict--gateway_only { border-inline-start-color: rgb(var(--v-theme-success)); }
.lt-dim { color: rgba(var(--v-theme-on-surface), .6); font-size: 12px; }
</style>
