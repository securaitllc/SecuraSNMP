<script setup lang="ts">
import { api } from '@/composables/useApi'
import { useAuthStore } from '@/stores/auth'
import type { DashboardSummary } from '@/types/models'

definePage({ meta: { layout: 'blank' } })

const router = useRouter()
const auth = useAuthStore()

// The X exits to the dashboard for a normal operator; a wall-display (kiosk)
// account has nowhere else to go, so it signs out instead.
async function closeBoard() {
  if (auth.isDisplay) {
    await auth.logout()
    router.push({ name: 'login' })
    return
  }
  router.push('/')
}

const data = ref<DashboardSummary | null>(null)
const clock = ref('')
const now = ref(Date.now())

function tick() {
  const d = new Date()
  clock.value = new Intl.DateTimeFormat('en-US', {
    timeZone: 'America/New_York', hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false, timeZoneName: 'short',
  }).format(d)
  now.value = d.getTime()
}

// Alarm rows come from the per-ISP grouping (same source as the dashboard/Alarms
// "By ISP" view), so the wall reads one line per provider — not five per outage.
interface GAlarm { key: string, severity: string, description: string | null, first_seen_at: string }
interface GCircuit { id: number, isp_name: string | null, wan_interface: string | null, gateway_ip: string | null }
interface GTicket { isp_ticket: string | null, dispatch_at: string | null, dispatch_by_name: string | null }
interface Group { kind: 'circuit' | 'site', circuit: GCircuit | null, state: string, label?: string, ticket: GTicket | null, alarms: GAlarm[] }
interface SiteGroups { site_id: number, site_name: string | null, groups: Group[] }

const grouped = ref<SiteGroups[]>([])

async function load() {
  const [dash, grp] = await Promise.all([
    api<DashboardSummary>('/api/dashboard'),
    api<{ sites: SiteGroups[] }>('/api/alarms/grouped'),
  ])
  data.value = dash
  grouped.value = grp.sites
  lastLoad.value = Date.now()
}

let poll: ReturnType<typeof setInterval> | null = null
let clockTimer: ReturnType<typeof setInterval> | null = null

onMounted(() => {
  load(); tick()
  poll = setInterval(load, 15000)
  clockTimer = setInterval(tick, 1000)
  ro = new ResizeObserver(() => measure())
  if (viewport.value) ro.observe(viewport.value)
})
onBeforeUnmount(() => {
  if (poll) clearInterval(poll)
  if (clockTimer) clearInterval(clockTimer)
  ro?.disconnect()
})

const counts = computed(() => data.value?.counts)
const healthySites = computed(() => (data.value?.sites ?? []).filter(s => s.health === 'good').length)

// Sites whose only alarms are on devices inside a maintenance window. They are not
// healthy and not impacted, so the healthy tile must say where they went — a
// "128/131 healthy" with three sites unaccounted for reads as a rounding error.
const maintenanceSites = computed(() => (data.value?.sites ?? []).filter(s => s.health === 'maintenance').length)
const totalSites = computed(() => counts.value?.sites ?? 0)
const impactedSites = computed(() => Math.max(0, totalSites.value - healthySites.value - maintenanceSites.value))

// The four things that can be down, each a tile: red with a count, quiet at zero.
const tiles = computed(() => [
  { label: 'Active alerts', n: counts.value?.active_alerts ?? 0, icon: 'ri-alarm-warning-line' },
  { label: 'Circuits down', n: counts.value?.circuits_down ?? 0, icon: 'ri-route-line' },
  { label: 'Interfaces down', n: counts.value?.interfaces_down ?? 0, icon: 'ri-plug-line' },
  { label: 'Tunnels down', n: counts.value?.tunnels_down ?? 0, icon: 'ri-git-merge-line' },
])
const lastLoad = ref(0)
const sinceLoad = computed(() => lastLoad.value ? Math.max(0, Math.round((now.value - lastLoad.value) / 1000)) : null)

interface Row {
  key: string
  site_name: string | null
  isp: string
  path: string
  state: string
  count: number
  isp_ticket: string | null
  dispatch_at: string | null
  dispatch_by: string | null
  needs_ticket: boolean
  oldest_at: string
}

const rows = computed<Row[]>(() => {
  const out: Row[] = []
  for (const site of grouped.value) {
    for (const g of site.groups) {
      const isCircuit = g.kind === 'circuit' && !!g.circuit
      const oldest = g.alarms.reduce((m, a) => (a.first_seen_at < m ? a.first_seen_at : m), g.alarms[0]?.first_seen_at ?? '')
      out.push({
        key: `${site.site_id}-${isCircuit ? `c${g.circuit!.id}` : `b-${g.state}`}`,
        site_name: site.site_name,
        isp: isCircuit ? (g.circuit!.isp_name ?? 'Circuit') : 'Site-wide',
        path: isCircuit
          ? [g.circuit!.wan_interface, g.circuit!.gateway_ip ? `gw ${g.circuit!.gateway_ip}` : null].filter(Boolean).join(' · ')
          : (g.label ?? ''),
        state: g.state,
        count: g.alarms.length,
        isp_ticket: g.ticket?.isp_ticket ?? null,
        dispatch_at: g.ticket?.dispatch_at ?? null,
        dispatch_by: g.ticket?.dispatch_by_name ?? null,
        needs_ticket: isCircuit && (g.state === 'down' || g.state === 'critical') && !g.ticket?.isp_ticket,
        oldest_at: oldest,
      })
    }
  }
  return out
})

// Criticals + circuit/site-downs PIN at the top and never scroll off; everything
// else scrolls below.
const PIN = new Set(['down', 'critical'])
const pinnedRows = computed(() => rows.value.filter(r => PIN.has(r.state)))
const scrollRows = computed(() => rows.value.filter(r => !PIN.has(r.state)))
const hasAny = computed(() => rows.value.length > 0)

const STATE_LABEL: Record<string, string> = { down: 'Down', critical: 'Critical', degraded: 'Degraded', warning: 'Warning' }

function ageOf(iso: string): string {
  if (!iso) return ''
  const mins = Math.max(0, Math.floor((now.value - new Date(iso).getTime()) / 60000))
  if (mins < 60) return `${mins}m`
  const h = Math.floor(mins / 60)
  if (h < 24) return `${h}h ${String(mins % 60).padStart(2, '0')}m`
  return `${Math.floor(h / 24)}d ${String(h % 24).padStart(2, '0')}h`
}
function dispatchLabel(iso: string): string {
  const d = new Date(iso)
  const day = new Intl.DateTimeFormat('en-US', { timeZone: 'America/New_York', weekday: 'short', month: 'short', day: 'numeric' }).format(d)
  const t = new Intl.DateTimeFormat('en-US', { timeZone: 'America/New_York', hour: '2-digit', minute: '2-digit', hour12: false }).format(d)
  return `${day} · ${t}`
}

// Auto-scroll the degraded/info list when it overflows. 40% slower than before —
// operators read a wall from across the room, so ~4.2s per row, floor 17s.
const viewport = ref<HTMLElement | null>(null)
const copy = ref<HTMLElement | null>(null)
const overflow = ref(false)
const scrolling = computed(() => overflow.value)
const scrollDuration = computed(() => `${Math.max(17, scrollRows.value.length * 4.2)}s`)

function measure() {
  const vp = viewport.value
  const cp = copy.value
  overflow.value = !!vp && !!cp && cp.offsetHeight > vp.clientHeight + 4
}
watch(scrollRows, () => nextTick(measure))

let ro: ResizeObserver | null = null
watch(viewport, (el, old) => {
  if (old) ro?.unobserve(old)
  if (el) ro?.observe(el)
}, { flush: 'post' })
</script>

<template>
  <div class="wallboard nx-dark">
    <header class="wb-header">
      <img src="/favicon-next.svg" alt="" class="wb-mark">
      <div class="wb-title">Nodus <span>NOC</span></div>
      <!-- Stale data on a wall reads as "all fine": say how old the numbers are. -->
      <span v-if="sinceLoad !== null" class="nx-pill" :class="sinceLoad > 60 ? 'nx-pill--error' : 'nx-pill--success'">
        {{ sinceLoad > 60 ? `No update for ${sinceLoad}s` : 'Live' }}
      </span>
      <div class="wb-clock">{{ clock }}</div>
      <VBtn variant="text" icon="ri-close-line" aria-label="Close the wallboard" @click="closeBoard" />
    </header>

    <div class="wb-body">
      <aside class="wb-side">
        <section class="wb-hero" :class="impactedSites ? 'is-bad' : 'is-good'">
          <div class="wb-hero-label">Sites healthy</div>
          <div class="wb-hero-num">{{ healthySites }}<span>/{{ totalSites }}</span></div>
          <div v-if="totalSites" class="wb-bar" aria-hidden="true">
            <i class="good" :style="{ flexGrow: healthySites }" />
            <i v-if="maintenanceSites" class="maint" :style="{ flexGrow: maintenanceSites }" />
            <i v-if="impactedSites" class="bad" :style="{ flexGrow: impactedSites }" />
          </div>
          <div class="wb-hero-key">
            <span v-if="impactedSites" class="bad">{{ impactedSites }} with a problem</span>
            <span v-if="maintenanceSites" class="maint">{{ maintenanceSites }} in maintenance</span>
            <span v-if="!impactedSites && !maintenanceSites && totalSites">Every site is up</span>
          </div>
        </section>

        <div class="wb-tiles">
          <div v-for="t in tiles" :key="t.label" class="wb-tile" :class="t.n > 0 ? 'bad' : 'ok'">
            <VIcon :icon="t.icon" size="20" class="wb-tile-ic" />
            <div class="wb-num">{{ t.n }}</div>
            <div class="wb-label">{{ t.label }}</div>
          </div>
        </div>
      </aside>

    <main class="wb-alerts">
      <div v-if="!hasAny && data" class="wb-clear"><VIcon icon="ri-checkbox-circle-line" size="56" /><div>All clear</div><p>No open alarm on any site.</p></div>

      <template v-else>
        <!-- Pinned: criticals + circuit/site downs. Frozen at the top. -->
        <div v-if="pinnedRows.length" class="wb-pinhdr">Down or critical <b>{{ pinnedRows.length }}</b></div>
        <div
          v-for="r in pinnedRows"
          :key="r.key"
          class="wb-row"
          :class="r.state"
        >
          <span class="wb-dot" />
          <span class="wb-who"><span class="wb-site">{{ r.site_name }}</span><span class="wb-isp">{{ r.isp }}<span v-if="r.path" class="wb-path">{{ r.path }}</span></span></span>
          <span class="nx-pill nx-pill--error">{{ STATE_LABEL[r.state] ?? r.state }}</span>
          <span class="wb-count">{{ r.count }} alarm{{ r.count > 1 ? 's' : '' }}</span>
          <span v-if="r.needs_ticket" class="wb-tkt pending">ticket pending</span>
          <span v-else-if="r.isp_ticket" class="wb-tkt"><VIcon icon="ri-ticket-2-line" size="16" class="me-1" />{{ r.isp_ticket }}<span v-if="r.dispatch_at"> · <VIcon icon="ri-truck-line" size="16" class="me-1" />{{ dispatchLabel(r.dispatch_at) }}</span></span>
          <span class="wb-age">{{ ageOf(r.oldest_at) }}</span>
        </div>

        <!-- Scrolling: degraded / warning. Auto-scrolls when it overflows. -->
        <div v-if="scrollRows.length" class="wb-scrollhdr">Degraded or warning <b>{{ scrollRows.length }}</b></div>
        <div v-if="scrollRows.length" ref="viewport" class="wb-scrollview">
          <div class="wb-track" :class="{ 'wb-scrolling': scrolling }" :style="scrolling ? { animationDuration: scrollDuration } : undefined">
            <div ref="copy" class="wb-copy">
              <div v-for="r in scrollRows" :key="r.key" class="wb-row" :class="r.state">
                <span class="wb-dot" />
                <span class="wb-who"><span class="wb-site">{{ r.site_name }}</span><span class="wb-isp">{{ r.isp }}<span v-if="r.path" class="wb-path">{{ r.path }}</span></span></span>
                <span class="nx-pill nx-pill--warning">{{ STATE_LABEL[r.state] ?? r.state }}</span>
                <span class="wb-count">{{ r.count }} alarm{{ r.count > 1 ? 's' : '' }}</span>
                <span v-if="r.isp_ticket" class="wb-tkt"><VIcon icon="ri-ticket-2-line" size="16" class="me-1" />{{ r.isp_ticket }}<span v-if="r.dispatch_at"> · <VIcon icon="ri-truck-line" size="16" class="me-1" />{{ dispatchLabel(r.dispatch_at) }}</span></span>
                <span class="wb-age">{{ ageOf(r.oldest_at) }}</span>
              </div>
            </div>
            <div v-if="scrolling" class="wb-copy" aria-hidden="true">
              <div v-for="r in scrollRows" :key="`${r.key}-dup`" class="wb-row" :class="r.state">
                <span class="wb-dot" />
                <span class="wb-who"><span class="wb-site">{{ r.site_name }}</span><span class="wb-isp">{{ r.isp }}<span v-if="r.path" class="wb-path">{{ r.path }}</span></span></span>
                <span class="nx-pill nx-pill--warning">{{ STATE_LABEL[r.state] ?? r.state }}</span>
                <span class="wb-count">{{ r.count }} alarm{{ r.count > 1 ? 's' : '' }}</span>
                <span v-if="r.isp_ticket" class="wb-tkt"><VIcon icon="ri-ticket-2-line" size="16" class="me-1" />{{ r.isp_ticket }}<span v-if="r.dispatch_at"> · <VIcon icon="ri-truck-line" size="16" class="me-1" />{{ dispatchLabel(r.dispatch_at) }}</span></span>
                <span class="wb-age">{{ ageOf(r.oldest_at) }}</span>
              </div>
            </div>
          </div>
        </div>
      </template>
    </main>
    </div>
  </div>
</template>

<style scoped>
/* Layout only. Every colour, radius and font comes from the shared tokens
   (resources/styles/theme/_tokens.scss); .nx-dark pins them dark, as a wall display is. */
.wallboard {
  block-size: 100vh;
  padding: 22px 28px;
  display: flex;
  flex-direction: column;
  gap: 20px;
  background: var(--noc-canvas) radial-gradient(var(--noc-dot) 1px, transparent 1px) 0 0 / 22px 22px;
  color: var(--noc-ink);
  font-family: var(--nx-font);
}
.wb-header { display: flex; align-items: center; gap: 14px; }
.wb-mark { inline-size: 34px; block-size: 34px; border-radius: var(--nx-radius-control); }
.wb-title { font-size: 1.5rem; font-weight: 600; }
.wb-title span { color: var(--noc-ink-3); font-weight: 400; }
.wb-clock { margin-inline-start: auto; font-family: var(--nx-mono); font-size: 1.6rem; font-variant-numeric: tabular-nums; color: var(--noc-ink-2); }

.wb-body { flex: 1; min-block-size: 0; display: grid; grid-template-columns: minmax(340px, 26vw) 1fr; gap: 20px; }
.wb-side { display: flex; flex-direction: column; gap: var(--nx-gap); min-block-size: 0; }

.wb-hero, .wb-tile, .wb-alerts { background: var(--noc-card); border: 1px solid var(--noc-line); border-radius: var(--nx-radius-lg); }
.wb-hero { padding: 26px 28px; }
.wb-hero-label, .wb-label { color: var(--noc-ink-2); font-size: 1rem; }
.wb-hero-num { font-size: clamp(4rem, 7vw, 7.5rem); font-weight: 600; line-height: 1; letter-spacing: -.03em; font-variant-numeric: tabular-nums; margin-block: 10px 18px; color: var(--noc-good); text-shadow: 0 0 40px color-mix(in srgb, var(--noc-good) 35%, transparent); }
.wb-hero-num span { font-size: .42em; color: var(--noc-ink-3); text-shadow: none; letter-spacing: 0; }
.wb-hero.is-bad { border-color: color-mix(in srgb, var(--noc-bad) 40%, transparent); }
.wb-bar { display: flex; gap: 4px; block-size: 10px; }
.wb-bar i { min-inline-size: 10px; border-radius: var(--nx-radius-pill); background: var(--noc-good); box-shadow: 0 0 14px color-mix(in srgb, var(--noc-good) 45%, transparent); }
.wb-bar i.maint { background: var(--noc-mute); box-shadow: none; }
.wb-bar i.bad { background: var(--noc-bad); box-shadow: 0 0 14px color-mix(in srgb, var(--noc-bad) 60%, transparent); }
.wb-hero-key { display: flex; flex-wrap: wrap; gap: 6px 18px; margin-block-start: 14px; font-size: 1rem; color: var(--noc-ink-2); }
.wb-hero-key .bad { color: var(--noc-bad); font-weight: 600; }
.wb-hero-key .maint { color: var(--noc-ink-3); }

.wb-tiles { flex: 1; display: grid; grid-template-columns: 1fr 1fr; gap: var(--nx-gap); }
.wb-tile { position: relative; padding: 20px 22px; display: flex; flex-direction: column; justify-content: flex-end; }
.wb-tile-ic { position: absolute; inset-block-start: 18px; inset-inline-end: 18px; color: var(--noc-ink-3); }
.wb-num { font-size: clamp(2.8rem, 4.4vw, 4.6rem); font-weight: 600; line-height: 1; letter-spacing: -.02em; font-variant-numeric: tabular-nums; color: var(--noc-ink-3); }
.wb-label { margin-block-start: 8px; }
.wb-tile.bad { border-color: color-mix(in srgb, var(--noc-bad) 45%, transparent); background: color-mix(in srgb, var(--noc-bad) 8%, var(--noc-card)); box-shadow: 0 0 38px color-mix(in srgb, var(--noc-bad) 16%, transparent); }
.wb-tile.bad .wb-num, .wb-tile.bad .wb-tile-ic { color: var(--noc-bad); }

.wb-alerts { min-block-size: 0; display: flex; flex-direction: column; padding: 20px 22px; }
.wb-clear { margin: auto; text-align: center; color: var(--noc-good); font-size: 2.2rem; font-weight: 600; }
.wb-clear p { font-size: 1rem; font-weight: 400; color: var(--noc-ink-3); margin: 6px 0 0; }
.wb-pinhdr, .wb-scrollhdr { font-size: .95rem; font-weight: 600; margin-block-end: 10px; color: var(--noc-ink-2); }
.wb-pinhdr { color: var(--noc-bad); }
.wb-pinhdr b, .wb-scrollhdr b { font-family: var(--nx-mono); font-weight: 500; margin-inline-start: 6px; opacity: .7; }
.wb-scrollhdr { margin-block-start: 12px; padding-block-start: 14px; border-block-start: 1px solid var(--noc-line); }

/* Scroll viewport: clip the overflow, let the track glide through it. */
.wb-scrollview { flex: 1; min-block-size: 0; overflow: hidden; position: relative; }
.wb-track, .wb-copy { display: flex; flex-direction: column; }
.wb-scrolling { animation-name: wb-scroll; animation-timing-function: linear; animation-iteration-count: infinite; will-change: transform; }
@keyframes wb-scroll { from { transform: translateY(0); } to { transform: translateY(-50%); } }

.wb-row { --tone: var(--noc-warn); display: flex; align-items: center; gap: 16px; padding: 13px 18px; margin-block-end: 8px; border-radius: var(--nx-radius-panel); background: var(--noc-glass-2); border: 1px solid var(--noc-line); }
.wb-row.down, .wb-row.critical { --tone: var(--noc-bad); background: color-mix(in srgb, var(--noc-bad) 9%, transparent); border-color: color-mix(in srgb, var(--noc-bad) 30%, transparent); }
.wb-dot { flex: none; inline-size: 14px; block-size: 14px; border-radius: 50%; background: var(--tone); box-shadow: 0 0 0 5px color-mix(in srgb, var(--tone) 18%, transparent), 0 0 18px var(--tone); }
.wb-row.down .wb-dot, .wb-row.critical .wb-dot { animation: wb-pulse 1.8s ease-in-out infinite; }
@keyframes wb-pulse { 50% { box-shadow: 0 0 0 9px color-mix(in srgb, var(--tone) 8%, transparent), 0 0 26px var(--tone); } }
.wb-who { display: flex; flex-direction: column; min-inline-size: 0; flex: 1; }
.wb-site { font-size: 1.25rem; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.wb-isp { font-size: .95rem; color: var(--noc-ink-2); }
.wb-path { font-family: var(--nx-mono); font-size: .8rem; color: var(--noc-ink-3); margin-inline-start: 10px; }
.wb-count { font-size: .85rem; color: var(--noc-ink-2); white-space: nowrap; }
.wb-tkt { font-family: var(--nx-mono); font-size: .9rem; color: var(--noc-ink-2); white-space: nowrap; }
.wb-tkt.pending { color: var(--noc-bad); font-weight: 600; font-family: var(--nx-font); }
.wb-age { font-family: var(--nx-mono); font-size: 1.05rem; color: var(--noc-ink); font-variant-numeric: tabular-nums; min-inline-size: 84px; text-align: end; white-space: nowrap; }

/* A short screen: the side column keeps all five figures in view. */
@media (max-height: 800px) {
  .wb-hero { padding: 18px 22px; }
  .wb-hero-num { font-size: 4rem; margin-block: 4px 12px; }
  .wb-tile { padding: 12px 18px; }
  .wb-num { font-size: 2.4rem; }
  .wb-tiles { min-block-size: 0; }
}
@media (max-width: 900px) {
  .wallboard { block-size: auto; min-block-size: 100vh; padding: 16px; }
  .wb-body { grid-template-columns: 1fr; }
  .wb-row { flex-wrap: wrap; }
}
@media (prefers-reduced-motion: reduce) { .wb-scrolling, .wb-dot { animation: none !important; } }
</style>
