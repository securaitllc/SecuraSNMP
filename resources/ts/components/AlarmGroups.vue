<script setup lang="ts">
import { api } from '@/composables/useApi'
import { useAlertsStore } from '@/stores/alerts'
import { useAuthStore } from '@/stores/auth'
import NoraComposeDialog from '@/components/NoraComposeDialog.vue'
import type { LumenStatus } from '@/components/LumenTicketStatus.vue'
import { noraHandles } from '@/utils/nora'
import { easternInputToIso, easternInputValue, formatDateTime } from '@/utils/datetime'

// Active alarms grouped by site → ISP circuit. Each next-hop maps 1:1 to a
// circuit, so the ISP ticket + dispatch are recorded once per provider (reusing
// the circuit isp-ticket/isp-dispatch endpoints) and shown on every alarm that rides it.
const props = defineProps<{ siteId?: number | null, embedded?: boolean }>()

const auth = useAuthStore()

interface GAction { url: string, body?: Record<string, unknown>, label?: string, admin?: boolean }
interface GActions { ack: GAction, clear: GAction, mute: GAction | null }
interface GMac { mac: string, vendor: string | null }
interface GAlarm { key: string, id: number | null, alarm_id: string | null, severity: string, description: string | null, ticket_number: string | null, first_seen_at: string, device_name: string | null, device_id?: number | null, if_name?: string | null, last_neighbor?: string | null, macs?: GMac[], macs_more?: number, acknowledged_at?: string | null, in_maintenance?: boolean, actions?: GActions, master_ticket_number?: string | null }
interface GCircuit { id: number, isp_name: string | null, wan_interface: string | null, gateway_ip: string | null, support_phone: string | null, circuit_id: string | null, status: string | null }
interface GTicket { lumen_status?: LumenStatus | null, tasks?: { id: number, kind: string, title: string, status: string }[], isp_ticket: string | null, dispatch_at: string | null, dispatch_end_at: string | null, dispatch_note: string | null, dispatch_by_name: string | null, master_ticket?: string | null, child_tickets?: string[] }
interface Group { kind: 'circuit' | 'site', circuit: GCircuit | null, state: string, label?: string, ticket: GTicket | null, alarms: GAlarm[] }
interface SiteGroups { site_id: number, site_name: string | null, groups: Group[] }

const sites = ref<SiteGroups[]>([])
const loading = ref(false)

// The bell reads /api/dashboard; this panel reads /api/alarms/grouped. They are two
// queries over two sets of tables, so they CAN disagree — and when they did, this
// panel printed a green "No active alarms" while four alarms were ringing. An
// unexplained gap is now stated rather than painted over: silence here has to mean
// silence everywhere, or it means nothing at all.
const bell = useAlertsStore()
const unaccounted = computed(() => {
  const shown = sites.value.reduce((n, s) => n + s.groups.reduce((m, g) => m + g.alarms.length, 0), 0)

  return Math.max(0, bell.activeCount - shown)
})

// ISP actions (NORA for Lumen) from the circuit card.
const ispDialog = ref(false)
const ispKind = ref('check_service')
const ispCircuitId = ref<number | null>(null)
function openIsp(g: Group, kind: string) {
  ispCircuitId.value = g.circuit?.id ?? null
  ispKind.value = kind
  ispDialog.value = true
}

async function load() {
  loading.value = true
  try {
    const q = props.siteId ? `?site_id=${props.siteId}` : ''
    sites.value = (await api<{ sites: SiteGroups[] }>(`/api/alarms/grouped${q}`)).sites
  }
  finally { loading.value = false }
}
// Auto-refresh so the grouped list stays live as alarms auto-clear / new ones fire —
// it used to load once and only update on an operator action, drifting from the counts.
let poll: ReturnType<typeof setInterval> | null = null
onMounted(() => {
  load()
  poll = setInterval(load, 30000)
})
onBeforeUnmount(() => { if (poll) clearInterval(poll) })
defineExpose({ load })

// State → colour. Down/critical = red, degraded/warning = amber, else grey.
const STATE_COLOR: Record<string, string> = { down: 'error', critical: 'error', degraded: 'warning', warning: 'warning' }
const STATE_LABEL: Record<string, string> = { down: 'Down', critical: 'Critical', degraded: 'Degraded', warning: 'Warning' }
function stateColor(s: string) { return STATE_COLOR[s] ?? 'secondary' }
const sevColor: Record<string, string> = { critical: 'error', warning: 'warning', info: 'secondary' }

function path(c: GCircuit) {
  return [c.wan_interface, c.gateway_ip ? `gw ${c.gateway_ip}` : null].filter(Boolean).join(' · ')
}
function ageOf(iso: string) {
  const mins = Math.max(0, Math.floor((Date.now() - new Date(iso).getTime()) / 60000))
  if (mins < 60) return `${mins}m`
  const h = Math.floor(mins / 60)
  return h < 24 ? `${h}h ${String(mins % 60).padStart(2, '0')}m` : `${Math.floor(h / 24)}d ${String(h % 24).padStart(2, '0')}h`
}

// --- Per-alarm NOC actions (ack / clear / mute), routed by the server-supplied URLs ---
const busyKey = ref<string | null>(null)
async function runAction(a: GAlarm, act: GAction | null | undefined) {
  if (!act) return
  busyKey.value = a.key
  try {
    await api(act.url, { method: 'POST', body: act.body ?? {} })
    await load()
  }
  finally { busyKey.value = null }
}

// Mute (circuit pause / port suppress) silences more than one alarm, so confirm.
const muteDialog = ref(false)
const muteTarget = ref<{ alarm: GAlarm, act: GAction } | null>(null)
function askMute(a: GAlarm) {
  if (a.actions?.mute) { muteTarget.value = { alarm: a, act: a.actions.mute }; muteDialog.value = true }
}
async function confirmMute() {
  if (muteTarget.value) await runAction(muteTarget.value.alarm, muteTarget.value.act)
  muteDialog.value = false
}

// --- ISP ticket + dispatch entry (analyst+) ---
const dialog = ref(false)
const saving = ref(false)
const editSite = ref<string>('')
const editCircuit = ref<GCircuit | null>(null)
// The outage's master MSTK, shown in the dialog as the reference to quote to the ISP.
const editMaster = ref<string | null>(null)
const form = ref({ isp_ticket: '', dispatch_at: '', dispatch_end_at: '', dispatch_note: '' })

// The input shows, and returns, EASTERN wall-clock, matching every timestamp the app
// displays. Posting the raw datetime-local value made the API (app timezone UTC) read
// a 09:00 dispatch as 09:00 UTC and hand back 05:00 EDT.
const toLocalInput = easternInputValue

function openEdit(siteName: string | null, g: Group) {
  if (!g.circuit) return
  editSite.value = siteName ?? ''
  editCircuit.value = g.circuit
  editMaster.value = g.ticket?.master_ticket ?? null
  form.value = {
    isp_ticket: g.ticket?.isp_ticket ?? '',
    // datetime-local wants "YYYY-MM-DDTHH:mm"
    dispatch_at: g.ticket?.dispatch_at ? toLocalInput(g.ticket.dispatch_at) : '',
    dispatch_end_at: g.ticket?.dispatch_end_at ? toLocalInput(g.ticket.dispatch_end_at) : '',
    dispatch_note: g.ticket?.dispatch_note ?? '',
  }
  dialog.value = true
}

async function save() {
  if (!editCircuit.value) return
  saving.value = true
  try {
    const id = editCircuit.value.id
    // Circuit-level endpoints: they mirror onto the open outage when there is one and
    // never open one. A degraded group (ping up) has no outage; the per-outage
    // /ticket and /dispatch routes refuse it rather than invent a DOWN.
    await api(`/api/circuits/${id}/isp-ticket`, { method: 'POST', body: { isp_ticket: form.value.isp_ticket || null } })
    await api(`/api/circuits/${id}/isp-dispatch`, {
      method: 'POST',
      body: {
        dispatch_at: easternInputToIso(form.value.dispatch_at),
        dispatch_end_at: easternInputToIso(form.value.dispatch_end_at),
        dispatch_note: form.value.dispatch_note || null,
      },
    })
    dialog.value = false
    await load()
  }
  finally { saving.value = false }
}
</script>

<template>
  <div class="agroups">
    <div v-if="loading && !sites.length" class="ag-empty">Loading…</div>
    <div v-else-if="!sites.length && unaccounted > 0" class="ag-empty ag-empty--gap">
      <VIcon icon="ri-error-warning-line" size="16" color="warning" class="me-1" />
      {{ unaccounted }} active {{ unaccounted === 1 ? 'alarm is' : 'alarms are' }} not grouped here — switch to Flat to see {{ unaccounted === 1 ? 'it' : 'them' }}.
    </div>
    <div v-else-if="!sites.length" class="ag-empty"><VIcon icon="ri-checkbox-circle-line" size="16" color="success" class="me-1" />No active alarms.</div>
    <div v-else-if="unaccounted > 0" class="ag-empty ag-empty--gap">
      <VIcon icon="ri-error-warning-line" size="16" color="warning" class="me-1" />
      {{ unaccounted }} more active {{ unaccounted === 1 ? 'alarm is' : 'alarms are' }} not shown in this view — switch to Flat.
    </div>

    <div v-for="site in sites" :key="site.site_id" class="ag-site" :class="{ 'ag-site--tree': !props.siteId }">
      <div v-if="!props.siteId" class="ag-site-name">{{ site.site_name ?? `Site ${site.site_id}` }}</div>

      <div
        v-for="(g, gi) in site.groups"
        :key="gi"
        class="ag-card"
        :class="[`is-${g.state}`, { 'is-bucket': g.kind === 'site' }]"
      >
        <!-- circuit header -->
        <div class="ag-head">
          <template v-if="g.kind === 'circuit' && g.circuit">
            <span class="ag-isp">{{ g.circuit.isp_name ?? 'Circuit' }}</span>
            <span class="ag-path">{{ path(g.circuit) }}</span>
            <!-- The circuit ID, copyable: it is what the carrier asks for first. -->
            <span v-if="g.circuit.circuit_id" class="ag-path ag-cid" @click.stop>· <CopyBtn :text="g.circuit.circuit_id" /></span>
          </template>
          <template v-else>
            <span class="ag-isp">Site-wide</span>
            <span class="ag-path">{{ g.label ?? 'not tied to one ISP' }}</span>
          </template>

          <VChip :color="stateColor(g.state)" size="small" variant="flat" class="ag-state">
            {{ STATE_LABEL[g.state] ?? g.state }}
          </VChip>
          <span v-if="g.circuit?.support_phone" class="ag-phone"><VIcon icon="ri-phone-line" size="16" class="me-1" />{{ g.circuit.support_phone }}</span>
          <!-- Carrier actions where the outage is seen. Lumen goes through NORA; each
               option shows only when it makes sense, so one outage gets one ticket. -->
          <VMenu v-if="g.kind === 'circuit' && g.circuit && auth.canAct && noraHandles(g.circuit)" location="bottom end">
            <template #activator="{ props: menuProps }">
              <VBtn v-bind="menuProps" size="small" variant="tonal" prepend-icon="ri-customer-service-2-line" append-icon="ri-arrow-down-s-line" class="ag-isp-act">ISP</VBtn>
            </template>
            <VList density="compact">
              <VListItem prepend-icon="ri-stethoscope-line" title="Check service" @click="openIsp(g, 'check_service')" />
              <VListItem v-if="!g.ticket?.isp_ticket" prepend-icon="ri-mail-send-line" title="Open repair ticket" @click="openIsp(g, 'open_ticket')" />
              <VListItem v-if="g.ticket?.isp_ticket" prepend-icon="ri-question-line" :title="`Ticket status (#${g.ticket.isp_ticket})`" @click="openIsp(g, 'status')" />
              <VListItem v-if="g.ticket?.isp_ticket" prepend-icon="ri-alarm-warning-line" title="Escalate ticket" @click="openIsp(g, 'escalate')" />
            </VList>
          </VMenu>
          <VBtn
            v-if="g.kind === 'circuit' && auth.canAct"
            size="small" variant="tonal" color="primary" prepend-icon="ri-price-tag-3-line"
            class="ag-edit" @click="openEdit(site.site_name, g)"
          >
            {{ g.ticket?.isp_ticket ? 'Edit ticket' : 'ISP ticket / dispatch' }}
          </VBtn>
        </div>

        <!-- ticket + dispatch stamp -->
        <div v-if="g.kind === 'circuit' && (g.ticket?.master_ticket || g.ticket?.isp_ticket || g.ticket?.dispatch_at)" class="ag-ticket">
          <!-- One MSTK for the whole outage: the earliest alarm's ticket, the rest are its children. -->
          <span v-if="g.ticket?.master_ticket" class="ag-tkt ag-master" title="Master ticket for this outage. Quote this one.">
            <span class="ag-role">Master</span><CopyBtn :text="g.ticket.master_ticket" />
            <span v-if="g.ticket.child_tickets?.length" class="ag-kids" :title="g.ticket.child_tickets.join(', ')">
              + {{ g.ticket.child_tickets.length }} child
            </span>
          </span>
          <span v-if="g.ticket?.isp_ticket" class="ag-tkt"><span v-if="g.ticket?.master_ticket" class="ag-role">ISP</span><VIcon icon="ri-ticket-2-line" size="16" class="me-1" /><CopyBtn :text="g.ticket.isp_ticket" /></span>
          <span v-if="g.ticket?.dispatch_at" class="ag-disp">
            <VIcon icon="ri-truck-line" size="16" class="me-1" />{{ formatDateTime(g.ticket.dispatch_at) }}<span v-if="g.ticket.dispatch_end_at"> – {{ formatDateTime(g.ticket.dispatch_end_at) }}</span>
            <span v-if="g.ticket.dispatch_by_name" class="ag-by">· {{ g.ticket.dispatch_by_name }}</span>
          </span>
          <span v-if="g.ticket?.dispatch_note" class="ag-note">— {{ g.ticket.dispatch_note }}</span>
          <!-- What Lumen last reported on this ticket (verified NORA status reply). -->
          <LumenTicketStatus v-if="g.ticket?.lumen_status" :s="g.ticket.lumen_status" class="ag-lumen" />
          <!-- What Lumen asked us to do on this ticket and nobody has closed yet. -->
          <div v-if="g.ticket?.tasks?.length" class="ag-lumen d-flex flex-wrap align-center ga-2">
            <RouterLink v-for="t in g.ticket.tasks" :key="t.id" to="/isp-tasks" class="ag-task">
              <VIcon icon="ri-task-line" size="13" /> {{ t.title }}<span v-if="t.status === 'claimed'"> · claimed</span>
            </RouterLink>
          </div>
        </div>

        <!-- nested alarms -->
        <div class="ag-alarms">
          <div v-for="a in g.alarms" :key="a.key" class="ag-alarm" :class="[a.severity, { 'ag-alarm--maint': a.in_maintenance }]">
            <!-- primary line: title + device on the left, actions right-aligned so they
                 line up across every row and never get pushed down by learned MACs -->
            <div class="ag-alarm__row">
              <span class="ag-sev">{{ a.severity }}</span>
              <span class="ag-atitle">{{ a.description }}</span>
              <span v-if="a.in_maintenance" class="ag-maint">IN MAINTENANCE</span>
              <RouterLink
                v-if="a.device_id"
                :to="a.if_name ? `/devices/${a.device_id}?interface=${encodeURIComponent(a.if_name)}` : `/devices/${a.device_id}`"
                class="ag-dev ag-dev--link"
                :title="a.if_name ? `Open ${a.if_name} on ${a.device_name} to troubleshoot` : 'Open device to investigate'"
              >
                {{ a.device_name }}<VIcon icon="ri-arrow-right-up-line" size="11" />
              </RouterLink>
              <span v-else-if="a.device_name" class="ag-dev">{{ a.device_name }}</span>
              <div class="ag-alarm__right">
                <span
                  v-if="a.ticket_number && a.key.startsWith('da-')"
                  class="ag-own"
                  :title="a.master_ticket_number && a.master_ticket_number !== a.ticket_number ? `Child of ${a.master_ticket_number}` : 'Alarm ticket'"
                >
                  <span v-if="g.ticket?.master_ticket && a.master_ticket_number === g.ticket.master_ticket" class="ag-role">{{ a.ticket_number === g.ticket.master_ticket ? 'master' : 'child' }}</span>{{ a.ticket_number }}
                </span>
                <CopyBtn v-if="g.kind === 'circuit' && g.ticket?.isp_ticket" :text="g.ticket.isp_ticket" class="ag-inherit" />
                <span v-if="a.acknowledged_at" class="ag-ackd" title="Acknowledged"><VIcon icon="ri-checkbox-circle-line" size="16" class="me-1" />ack</span>
                <span class="ag-age">{{ ageOf(a.first_seen_at) }}</span>
                <span v-if="auth.canAct && a.actions" class="ag-actions">
                  <VBtn v-if="!a.acknowledged_at" size="x-small" variant="tonal" :loading="busyKey === a.key" @click="runAction(a, a.actions.ack)">Ack</VBtn>
                  <VBtn size="x-small" variant="tonal" color="secondary" :loading="busyKey === a.key" @click="runAction(a, a.actions.clear)">Clear</VBtn>
                  <VBtn v-if="a.actions.mute && auth.isAdmin" size="x-small" variant="tonal" color="warning" @click="askMute(a)">{{ a.actions.mute.label ?? 'Mute' }}</VBtn>
                </span>
              </div>
            </div>
            <!-- second line: LLDP neighbor + learned MACs (the variable-length content) -->
            <div v-if="a.last_neighbor || (a.macs && a.macs.length) || a.macs_more" class="ag-alarm__endpoints">
              <span v-if="a.last_neighbor" class="ag-neighbor" title="Last connected here (LLDP)">⇢ {{ a.last_neighbor }}</span>
              <span v-for="m in (a.macs ?? [])" :key="m.mac" class="ag-mac" :title="m.vendor || 'unknown vendor'">
                {{ m.mac }}<span v-if="m.vendor" class="ag-macv">{{ m.vendor }}</span>
              </span>
              <span v-if="a.macs_more" class="ag-macmore" title="more learned MACs">+{{ a.macs_more }}</span>
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- ISP ticket + dispatch dialog -->
    <VDialog v-model="dialog" transition="slide-x-reverse-transition" content-class="nodus-drawer nodus-drawer--sm">
      <VCard>
        <VCardItem>
          <template #append>
            <VBtn icon="ri-close-line" variant="text" size="small" aria-label="Close" @click="dialog = false" />
          </template>
          <VCardTitle>ISP ticket &amp; dispatch</VCardTitle>
          <VCardSubtitle v-if="editCircuit">{{ editCircuit.isp_name }} · {{ editSite }}</VCardSubtitle>
        </VCardItem>
        <VCardText class="d-flex flex-column ga-4 pt-4">
          <div v-if="editMaster" class="ag-ref">
            Our reference <CopyBtn :text="editMaster" />
          </div>
          <VTextField v-model="form.isp_ticket" label="ISP ticket number" placeholder="LUMEN-4471822" clearable hide-details />
          <VTextField v-model="form.dispatch_at" label="Dispatch window start" type="datetime-local" hide-details />
          <VTextField v-model="form.dispatch_end_at" label="Window end (optional)" type="datetime-local" hide-details />
          <VTextField v-model="form.dispatch_note" label="Dispatch note (optional)" placeholder="Tech en route" clearable hide-details />
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn variant="text" @click="dialog = false">Cancel</VBtn>
          <VBtn color="primary" :loading="saving" @click="save">Save</VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- Mute confirm (circuit pause / port suppress silences more than one alarm) -->
    <VDialog v-model="muteDialog" transition="slide-x-reverse-transition" content-class="nodus-drawer nodus-drawer--sm">
      <VCard :title="muteTarget?.act.label ?? 'Mute'">
        <template #append>
          <VBtn icon="ri-close-line" variant="text" size="small" aria-label="Close" @click="muteDialog = false" />
        </template>
        <VCardText class="text-body-2">
          {{ muteTarget?.alarm.description }}<span v-if="muteTarget?.alarm.device_name"> · {{ muteTarget?.alarm.device_name }}</span>.
          This silences its alarms until it's un-muted. Continue?
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn variant="text" @click="muteDialog = false">Cancel</VBtn>
          <VBtn color="warning" @click="confirmMute">{{ muteTarget?.act.label ?? 'Mute' }}</VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
    <NoraComposeDialog v-model="ispDialog" :circuit-id="ispCircuitId" :kind="ispKind" @sent="load" />
  </div>
</template>

<style scoped>
.ag-empty { color: rgb(var(--v-theme-on-surface), .6); padding: 20px 4px; font-size: .9rem; }
/* A gap between this panel and the bell is a fault, so it reads as one. */
.ag-empty--gap {
  color: rgb(var(--v-theme-warning));
  background: rgb(var(--v-theme-warning), .08);
  border-inline-start: 3px solid rgb(var(--v-theme-warning));
  padding: 12px;
}
/* Terminal grouping: a caps site label, then one ruled block per provider with a
   3px severity bar on its left. The head is one shade above the ground. */
.ag-site { margin-bottom: 14px; }
/* The site is the first thing a NOC reads: a neutral full-width band, larger and
   heavier than anything coloured below it, so severity colour never outshouts it. */
.ag-site-name {
  font-size: 13px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase;
  margin: 4px 0 8px; padding: 6px 10px; border-radius: 4px;
  color: rgb(var(--v-theme-on-surface));
  background: rgba(var(--v-theme-on-surface), .08);
  border-inline-start: 3px solid rgba(var(--v-theme-on-surface), .55);
}

/* Site at the root, its alarms stepped in under it on a guide line; the next site
   returns to the root, so where one site ends and the next begins reads at a glance. */
.ag-site--tree { position: relative; }
.ag-site--tree .ag-card { margin-inline-start: 28px; }
.ag-site--tree::before {
  content: ''; position: absolute; inset-inline-start: 11px; inset-block: 38px 8px;
  border-inline-start: 2px solid rgba(var(--v-theme-on-surface), .22);
}

.ag-card {
  border: 1px solid var(--nodus-rule);
  border-inline-start: 3px solid var(--nodus-ink-dim);
  margin-bottom: 8px; overflow: hidden;
  background: rgb(var(--v-theme-background));
}
.ag-card.is-down { border-color: rgba(var(--v-theme-error), .27); border-inline-start-color: rgb(var(--v-theme-error)); }
.ag-card.is-degraded { border-color: rgba(var(--v-theme-warning), .27); border-inline-start-color: rgb(var(--v-theme-warning)); }
.ag-card.is-bucket { opacity: 1; }

.ag-head { display: flex; align-items: center; gap: 14px; padding: 9px 12px; flex-wrap: wrap; background: #0E1219; font-family: 'IBM Plex Mono', ui-monospace, monospace; }
.ag-isp { font-weight: 600; font-size: 12px; }
.ag-path { font-family: inherit; font-size: 11px; color: var(--nodus-ink-dim); background: transparent; padding: 0; }
.ag-state { font-weight: 600; font-size: 10px; letter-spacing: .1em; text-transform: uppercase; }
.ag-phone { font-family: ui-monospace, monospace; font-size: .72rem; color: rgb(var(--v-theme-info)); }
.ag-edit { margin-left: auto; }

.ag-ticket { display: flex; gap: 14px; flex-wrap: wrap; padding: 0 16px 12px; font-size: .8rem;
  border-bottom: 1px dashed rgba(var(--v-border-color), .12); margin-bottom: 6px; }
.ag-tkt { font-family: ui-monospace, monospace; color: rgb(var(--v-theme-info)); font-weight: 600; }
.ag-disp { color: rgb(var(--v-theme-on-surface), .8); }
.ag-role { font-size: 9px; font-weight: 700; letter-spacing: .1em; text-transform: uppercase; margin-inline-end: 6px;
  color: var(--nodus-ink-dim); }
.ag-master .ag-role { color: rgb(var(--v-theme-info)); }
.ag-kids { margin-inline-start: 8px; font-weight: 400; color: var(--nodus-ink-dim); }
.ag-own { font-family: 'IBM Plex Mono', ui-monospace, monospace; font-size: 11px; color: var(--nodus-ink-dim); }
.ag-ref { font-size: .8rem; color: var(--nodus-ink-dim); display: flex; align-items: center; gap: 8px; }
.ag-by { color: rgb(var(--v-theme-on-surface), .5); }
.ag-note { color: rgb(var(--v-theme-on-surface), .6); }
.ag-lumen { flex-basis: 100%; }
.ag-task { display: inline-flex; align-items: center; gap: 4px; padding: 2px 8px; font-size: 11.5px; color: rgb(var(--v-theme-warning)); border: 1px solid rgba(var(--v-theme-warning), .5); text-decoration: none; }

.ag-alarms { padding: 0; }
.ag-alarm { display: flex; flex-direction: column; gap: 6px; padding: 9px 12px;
  border-block-start: 1px solid #161B23; background: transparent; margin: 0; }
.ag-alarm.critical .ag-sev, .ag-alarm.warning .ag-sev { font-size: 10px; }
.ag-alarm__row { display: flex; align-items: center; gap: 12px; }
/* Right group holds ack/age/actions and is pushed to the row's end, so it lines up
   across every alarm regardless of title length or learned-MAC count. */
.ag-alarm__right { margin-left: auto; display: flex; align-items: center; gap: 10px; flex: none; }
/* Second line: neighbor + MACs, indented to sit under the title (past the severity tag). */
.ag-alarm__endpoints { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; padding-left: 74px; }
.ag-sev { text-transform: uppercase; font-size: .6rem; font-weight: 800; letter-spacing: .07em; min-width: 62px; flex: none;
  color: rgb(var(--v-theme-on-surface), .7); }
.ag-alarm.critical .ag-sev { color: rgb(var(--v-theme-error)); }
.ag-alarm.warning .ag-sev { color: rgb(var(--v-theme-warning)); }
/* The device is being worked on: dim the row, keep the severity word its own colour
   (severity owns that, always) and say the reason in plain text. */
.ag-alarm--maint { opacity: .72; }
.ag-maint { font-size: 9.5px; font-weight: 700; letter-spacing: .06em; padding: 1px 6px; border-radius: 4px;
  white-space: nowrap; color: rgba(var(--v-theme-on-surface), .75); background: rgba(var(--v-theme-on-surface), .1); }
.ag-atitle { font-size: .86rem; flex: 0 1 auto; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.ag-dev { display: inline-flex; align-items: center; gap: 3px; font-family: 'IBM Plex Mono', ui-monospace, monospace; font-size: 11px; flex: none;
  color: var(--nodus-ink-dim); background: transparent; padding: 0;
  text-decoration: none; }
.ag-neighbor { font-size: .66rem; color: rgb(var(--v-theme-on-surface), .6);
  border: 1px dashed rgba(var(--v-border-color), .4); border-radius: 0; padding: 1px 7px; }
.ag-mac { display: inline-flex; align-items: center; gap: 5px; font-family: ui-monospace, monospace; font-size: .64rem;
  color: rgb(var(--v-theme-on-surface), .7); background: rgba(var(--v-border-color), .1); border-radius: 0; padding: 1px 6px; }
.ag-macv { color: rgb(var(--v-theme-primary)); font-family: var(--v-font-family, inherit); }
.ag-macmore { font-size: .62rem; color: rgb(var(--v-theme-info)); }
.ag-dev--link { color: rgb(var(--v-theme-info)); cursor: pointer; }
.ag-dev--link:hover { background: rgba(var(--v-theme-info), .14); color: rgb(var(--v-theme-info)); }
.ag-dev .v-icon { opacity: .6; }
.ag-inherit { font-family: ui-monospace, monospace; font-size: .64rem; color: rgb(var(--v-theme-warning));
  border: 1px solid rgba(var(--v-theme-warning), .35); border-radius: 0; padding: 1px 6px; }
.ag-age { font-family: ui-monospace, monospace; font-size: .76rem;
  color: rgb(var(--v-theme-on-surface), .5); }
.ag-ackd { font-size: .62rem; font-weight: 700; color: rgb(var(--v-theme-success)); text-transform: uppercase; letter-spacing: .05em; }
.ag-actions { display: flex; gap: 6px; flex-shrink: 0; }

/* Next-generation look: rounded group cards on token colours, sentence-case site band. */
.ag-site-name {
  font-size: 14px; font-weight: 600; letter-spacing: 0; text-transform: none;
  padding: 8px 12px; border-radius: 10px; border-inline-start: 0;
  color: var(--noc-ink); background: var(--noc-glass-2);
}
.ag-site--tree::before { border-inline-start-color: var(--noc-line); }
.ag-card { border-color: var(--noc-line); border-radius: var(--nx-radius-note); background: var(--noc-card); }
.ag-head { background: var(--noc-glass-2); font-family: 'IBM Plex Sans', sans-serif; padding: 11px 14px; }
.ag-isp { font-size: 13.5px; }
.ag-state { font-size: 11px; letter-spacing: .04em; }
.ag-alarm { border-block-start-color: var(--noc-line); padding: 11px 14px; }
</style>
