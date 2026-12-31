<script setup lang="ts">
import { api } from '@/composables/useApi'
import { apiErrorMessage } from '@/composables/useApiError'

definePage({ meta: { layout: 'default' } })

// Trace: a MAC, an IP or a device name becomes the path from that thing to the site
// edge. Everything shown comes from what the pollers already stored.
interface Hop {
  role: 'access' | 'transit' | 'gateway' | 'device' | 'edge' | 'seen'
  device_id: number
  device_name: string
  device_role: string | null
  port: string | null
  vlan: string | null
  last_seen: string | null
  present: boolean
  note: string
}
interface Trace {
  target: { kind: 'endpoint' | 'device'; mac: string | null; vendor: string | null; ips: string[]; name: string | null }
  site: { id: number | null; name: string | null }
  state: 'present' | 'last_seen' | 'unknown' | 'path'
  hops: Hop[]
  also_seen: Hop[]
  shares_port?: { mac: string; vendor: string | null; name: string | null; ips: string[]; last_seen: string | null; present: boolean }[]
  other_sites: { site_id: number; site_name: string | null; last_seen: string | null; present: boolean }[]
  notes: string[]
}
interface Candidate {
  mac?: string
  device_id?: number
  name?: string
  site_id: number | null
  site_name: string | null
  last_seen?: string | null
}
interface TraceResult { query: string; kind: 'mac' | 'ip' | 'device' | 'none'; candidates: Candidate[]; trace: Trace | null }

const route = useRoute()
const router = useRouter()

const input = ref(typeof route.query.q === 'string' ? route.query.q : '')
const result = ref<TraceResult | null>(null)
const loading = ref(false)
const error = ref('')
let seq = 0

async function run(q: string, siteId?: number | null) {
  const term = q.trim()
  if (!term)
    return
  const mine = ++seq

  loading.value = true
  error.value = ''
  try {
    const params = new URLSearchParams({ q: term })
    if (siteId)
      params.set('site_id', String(siteId))
    const r = await api<TraceResult>(`/api/trace?${params}`)

    // Only the latest question may fill the page.
    if (mine === seq)
      result.value = r
  }
  catch (e) {
    if (mine === seq) {
      result.value = null
      error.value = apiErrorMessage(e, 'The trace did not run. Try again.')
    }
  }
  finally {
    if (mine === seq)
      loading.value = false
  }
}

function submit() {
  const q = input.value.trim()
  if (!q)
    return
  router.replace({ query: { q } })
  run(q)
}

function pick(q: string, siteId?: number | null) {
  input.value = q
  router.replace({ query: siteId ? { q, site_id: String(siteId) } : { q } })
  run(q, siteId)
}

onMounted(() => {
  if (input.value)
    run(input.value, Number(route.query.site_id) || null)
})

const trace = computed(() => result.value?.trace ?? null)

const stateText = computed(() => ({
  present: 'There now',
  last_seen: 'Last seen here',
  unknown: 'Place not known',
  path: 'Wired path',
})[trace.value?.state ?? 'unknown'])

const headline = computed(() => {
  const t = trace.value?.target
  if (!t)
    return ''

  return t.name ?? t.mac ?? t.ips[0] ?? ''
})

const roleLabel: Record<Hop['role'], string> = {
  access: 'Access port',
  transit: 'Switch on the way',
  gateway: 'Gateway',
  device: 'Device',
  edge: 'Site edge',
  seen: 'Also seen',
}

function when(iso: string | null): string {
  if (!iso)
    return ''
  const mins = Math.max(0, Math.floor((Date.now() - new Date(iso).getTime()) / 60000))
  if (mins < 2)
    return 'just now'
  if (mins < 60)
    return `${mins} min ago`
  if (mins < 2880)
    return `${Math.floor(mins / 60)} h ago`

  return `${Math.floor(mins / 1440)} days ago`
}
</script>

<template>
  <div class="trace nx-skin">
    <header class="trace-top">
      <h1>Trace</h1>
      <p>Type a MAC address, an IP address or a device name. Nodus shows where it is and the path it takes to the site edge.</p>
      <form
        class="trace-search"
        role="search"
        @submit.prevent="submit"
      >
        <VIcon
          icon="ri-route-line"
          size="20"
        />
        <input
          v-model="input"
          type="text"
          autocomplete="off"
          spellcheck="false"
          placeholder="MAC, IP or device name"
          aria-label="MAC address, IP address or device name"
          maxlength="100"
        >
        <button
          type="submit"
          :disabled="loading || !input.trim()"
        >
          {{ loading ? 'Tracing' : 'Trace' }}
        </button>
      </form>
    </header>

    <p
      v-if="error"
      class="trace-msg is-bad"
    >
      {{ error }}
    </p>

    <!-- before the first search -->
    <section
      v-else-if="!result && !loading"
      class="trace-card trace-hint"
    >
      <b>What you can ask</b>
      <ul>
        <li><span>MAC address</span> Any format works: <code>14:00:e9:23:47:ff</code>, <code>1400.e923.47ff</code> or <code>1400e92347ff</code>.</li>
        <li><span>IP address</span> A full address. If several sites use it, you pick the site.</li>
        <li><span>Device name</span> A switch, firewall or SD-WAN appliance Nodus manages.</li>
      </ul>
    </section>

    <template v-else-if="result">
      <!-- nothing matched -->
      <section
        v-if="result.kind === 'none' || (!trace && !result.candidates.length)"
        class="trace-card trace-hint"
      >
        <b>Nothing found for {{ result.query }}</b>
        <p>No switch, ARP table or device record has it. Check the spelling, or it may be on equipment Nodus does not poll.</p>
      </section>

      <!-- more than one match -->
      <section
        v-if="result.candidates.length > 1"
        class="trace-card"
      >
        <b class="trace-card-title">{{ result.kind === 'ip'
          ? `${result.query} is used at ${result.candidates.length} sites. Pick one.`
          : `${result.candidates.length} devices match. Pick one.` }}</b>
        <div class="trace-chips">
          <button
            v-for="c in result.candidates"
            :key="`${c.site_id}-${c.mac ?? c.device_id}`"
            type="button"
            :class="{ 'is-on': trace && c.site_id === trace.site.id && (c.mac ? c.mac === trace.target.mac : false) }"
            @click="c.name ? pick(c.name) : pick(result.query, c.site_id)"
          >
            <b>{{ c.name ?? c.site_name ?? 'No site' }}</b>
            <span>{{ c.name ? (c.site_name ?? 'No site') : c.mac }}</span>
          </button>
        </div>
      </section>

      <template v-if="trace">
        <!-- what it is -->
        <section class="trace-card trace-target">
          <div class="trace-target-main">
            <span class="trace-kind">{{ trace.target.kind === 'device' ? 'Managed device' : (trace.target.vendor ?? 'Endpoint') }}</span>
            <b>{{ headline }}</b>
            <div class="trace-facts">
              <span v-if="trace.target.mac && trace.target.mac !== headline"><i>MAC</i><CopyBtn :text="trace.target.mac" /></span>
              <span
                v-for="ip in trace.target.ips"
                :key="ip"
              ><i>IP</i><CopyBtn :text="ip" /></span>
              <span v-if="trace.site.name"><i>Site</i>{{ trace.site.name }}</span>
            </div>
          </div>
          <span
            class="trace-state"
            :class="`is-${trace.state}`"
          ><i />{{ stateText }}</span>
        </section>

        <!-- the path -->
        <section
          v-if="trace.hops.length"
          class="trace-path"
          aria-label="Path"
        >
          <template
            v-for="(h, i) in trace.hops"
            :key="`${h.device_id}-${h.role}`"
          >
            <div
              v-if="i > 0"
              class="trace-link"
              :class="{ 'is-stale': !h.present || !trace.hops[i - 1].present }"
              aria-hidden="true"
            >
              <i />
            </div>
            <article
              class="trace-hop"
              :class="[`is-${h.role}`, { 'is-stale': !h.present }]"
            >
              <header>
                <span class="trace-hop-n">{{ i + 1 }}</span>
                <span class="trace-hop-role">{{ roleLabel[h.role] }}</span>
              </header>
              <RouterLink
                class="trace-hop-name"
                :to="`/devices/${h.device_id}`"
              >
                {{ h.device_name }}
              </RouterLink>
              <div class="trace-hop-tags">
                <span v-if="h.port"><i>Port</i>{{ h.port }}</span>
                <span v-if="h.vlan"><i>VLAN</i>{{ h.vlan }}</span>
              </div>
              <p>{{ h.note }}</p>
              <footer v-if="h.last_seen">
                {{ h.present ? 'Seen' : 'Last seen' }} {{ when(h.last_seen) }}
              </footer>
            </article>
          </template>
        </section>

        <p
          v-for="n in trace.notes"
          :key="n"
          class="trace-msg"
        >
          <VIcon
            icon="ri-information-line"
            size="16"
          />{{ n }}
        </p>

        <div class="trace-extra">
          <section
            v-if="trace.shares_port?.length"
            class="trace-card"
          >
            <b class="trace-card-title">On the same port</b>
            <div
              v-for="o in trace.shares_port"
              :key="o.mac"
              class="trace-row"
            >
              <button
                type="button"
                @click="pick(o.mac, trace.site.id ?? undefined)"
              >
                {{ o.name ?? o.vendor ?? 'Unknown maker' }}
              </button>
              <span class="trace-mono">{{ o.ips[0] ?? 'no IP known' }}</span>
              <span class="trace-mono">{{ o.mac }}</span>
              <span>{{ o.present ? 'In the switch table now' : 'Not in the table now' }}</span>
              <span class="trace-dim">{{ when(o.last_seen) }}</span>
            </div>
          </section>

          <section
            v-if="trace.also_seen.length"
            class="trace-card"
          >
            <b class="trace-card-title">Also seen on</b>
            <div
              v-for="h in trace.also_seen"
              :key="h.device_id"
              class="trace-row"
            >
              <RouterLink :to="`/devices/${h.device_id}`">
                {{ h.device_name }}
              </RouterLink>
              <span class="trace-mono">{{ h.port ?? 'port not known' }}</span>
              <span>{{ h.note }}</span>
              <span class="trace-dim">{{ when(h.last_seen) }}</span>
            </div>
          </section>

          <section
            v-if="trace.other_sites.length"
            class="trace-card"
          >
            <b class="trace-card-title">Seen at other sites</b>
            <div
              v-for="o in trace.other_sites"
              :key="o.site_id"
              class="trace-row"
            >
              <button
                type="button"
                @click="pick(trace.target.mac ?? result.query, o.site_id)"
              >
                {{ o.site_name ?? 'No site' }}
              </button>
              <span>{{ o.present ? 'Listed there now' : 'Was there' }}</span>
              <span class="trace-dim">{{ when(o.last_seen) }}</span>
            </div>
          </section>
        </div>
      </template>
    </template>
  </div>
</template>

<style lang="scss" scoped>
.trace {
  max-inline-size: 1280px;
  margin-inline: auto;
  padding-block: 28px 60px;
  color: var(--noc-ink);
  font-feature-settings: 'tnum' 1;
}

.trace-top {
  text-align: center;
  margin-block-end: 28px;

  h1 { font-size: 44px; font-weight: 500; letter-spacing: -0.035em; line-height: 1; margin: 0 0 10px; }
  p { max-inline-size: 560px; margin: 0 auto 22px; font-size: 14px; line-height: 1.5; color: var(--noc-ink-2); }
}

.trace-search {
  display: flex;
  align-items: center;
  gap: 12px;
  max-inline-size: 640px;
  margin-inline: auto;
  padding: 7px 7px 7px 20px;
  border: 1px solid var(--noc-line);
  border-radius: 20px;
  background: var(--noc-glass);
  box-shadow: var(--noc-shadow);
  color: var(--noc-ink-3);

  &:focus-within { border-color: var(--noc-good); }

  input {
    flex: 1;
    min-inline-size: 0;
    block-size: 44px;
    border: 0;
    outline: 0;
    background: transparent;
    font: inherit;
    font-family: 'IBM Plex Mono', monospace;
    font-size: 15px;
    color: var(--noc-ink);

    &::placeholder { font-family: 'IBM Plex Sans', sans-serif; color: var(--noc-ink-3); }
  }

  button {
    block-size: 44px;
    padding-inline: 24px;
    border: 0;
    border-radius: var(--nx-radius-note);
    background: var(--noc-good);
    font: inherit;
    font-size: 14px;
    font-weight: 500;
    color: var(--noc-on-accent);
    cursor: pointer;

    &:disabled { opacity: 0.45; cursor: default; }
    &:focus-visible { outline: 2px solid var(--noc-ink); outline-offset: 2px; }
  }
}

.trace-card {
  margin-block-end: 14px;
  padding: 20px 22px;
  border: 1px solid var(--noc-line);
  border-radius: var(--nx-radius-lg);
  background: var(--noc-glass);
  box-shadow: var(--noc-shadow);
}

.trace-card-title { display: block; margin-block-end: 12px; font-size: 13px; font-weight: 500; color: var(--noc-ink-2); }

.trace-hint {
  max-inline-size: 640px;
  margin-inline: auto;
  font-size: 13px;
  line-height: 1.5;
  color: var(--noc-ink-2);

  b { display: block; margin-block-end: 10px; font-size: 15px; font-weight: 500; color: var(--noc-ink); }
  p { margin: 0; }
  ul { margin: 0; padding: 0; list-style: none; display: grid; gap: 8px; }
  li span { display: inline-block; min-inline-size: 104px; color: var(--noc-ink); }
  code { font-family: 'IBM Plex Mono', monospace; font-size: 12px; color: var(--noc-ink); background: var(--noc-glass-2); padding: 1px 6px; border-radius: 6px; }
}

.trace-chips {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;

  button {
    display: flex;
    flex-direction: column;
    gap: 2px;
    padding: 9px 14px;
    border: 1px solid var(--noc-line);
    border-radius: var(--nx-radius-note);
    background: transparent;
    font: inherit;
    text-align: start;
    color: var(--noc-ink);
    cursor: pointer;

    b { font-size: 13px; font-weight: 500; }
    span { font-family: 'IBM Plex Mono', monospace; font-size: 11px; color: var(--noc-ink-3); }
    &:hover { background: var(--noc-glass-2); }
    &.is-on { border-color: var(--noc-good); background: var(--noc-good-soft); }
  }
}

// ---- what it is ----
.trace-target {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 20px;
}

.trace-target-main {
  min-inline-size: 0;

  > b { display: block; font-size: 30px; font-weight: 500; letter-spacing: -0.025em; line-height: 1.15; overflow-wrap: anywhere; }
}

.trace-kind { font-size: 12px; color: var(--noc-ink-3); }

.trace-facts, .trace-hop-tags {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  margin-block-start: 10px;

  span {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 4px 10px;
    border-radius: 9px;
    background: var(--noc-glass-2);
    font-family: 'IBM Plex Mono', monospace;
    font-size: 12px;
    color: var(--noc-ink);
  }

  i { font-family: 'IBM Plex Sans', sans-serif; font-style: normal; font-size: 11px; color: var(--noc-ink-3); }
}

.trace-state {
  flex: none;
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 8px 14px;
  border-radius: var(--nx-radius-pill);
  font-size: 13px;
  font-weight: 500;

  i { inline-size: 8px; block-size: 8px; border-radius: 50%; background: currentcolor; }
  &.is-present { background: var(--noc-good-soft); color: var(--noc-good); }
  &.is-last_seen { background: color-mix(in srgb, var(--noc-warn) 15%, transparent); color: var(--noc-warn); }
  &.is-unknown, &.is-path { background: var(--noc-glass-2); color: var(--noc-ink-2); }
}

// ---- the path ----
.trace-path {
  display: flex;
  align-items: stretch;
  margin-block: 6px 14px;
  overflow-x: auto;
  padding-block-end: 4px;
}

.trace-hop {
  flex: 0 1 320px;
  min-inline-size: 220px;
  display: flex;
  flex-direction: column;
  padding: 16px 18px;
  border: 1px solid var(--noc-line);
  border-radius: var(--nx-radius-lg);
  background: var(--noc-glass);

  header { display: flex; align-items: center; gap: 10px; margin-block-end: 12px; }
  p { margin: 12px 0 0; font-size: 12px; line-height: 1.45; color: var(--noc-ink-2); }
  footer { margin-block-start: auto; padding-block-start: 12px; font-family: 'IBM Plex Mono', monospace; font-size: 10.5px; color: var(--noc-ink-3); }

  &.is-stale { border-style: dashed; .trace-hop-n { background: var(--noc-warn); } }
}

.trace-hop-n {
  display: grid;
  place-items: center;
  inline-size: 24px;
  block-size: 24px;
  border-radius: 50%;
  background: var(--noc-good);
  font-size: 12px;
  font-weight: 600;
  color: var(--noc-on-accent);
}

.trace-hop-role { display: inline-flex; align-items: center; gap: 6px; font-size: 12px; color: var(--noc-ink-2); }

.trace-hop-name {
  font-size: 18px;
  font-weight: 500;
  letter-spacing: -0.01em;
  color: var(--noc-ink);
  text-decoration: none;
  overflow-wrap: anywhere;

  &:hover { text-decoration: underline; }
}

.trace-link {
  flex: 0 0 44px;
  display: flex;
  align-items: center;

  i {
    inline-size: 100%;
    block-size: 2px;
    background: repeating-linear-gradient(90deg, var(--noc-good) 0 6px, transparent 6px 12px);
    animation: trace-flow 0.9s linear infinite;
  }

  &.is-stale i { background: repeating-linear-gradient(90deg, var(--noc-mute) 0 6px, transparent 6px 12px); animation: none; }
}

@keyframes trace-flow {
  to { background-position-x: 12px; }
}

.trace-msg {
  display: flex;
  gap: 10px;
  margin: 0 0 10px;
  padding: 12px 16px;
  border-radius: var(--nx-radius-note);
  background: color-mix(in srgb, var(--noc-warn) 12%, transparent);
  font-size: 13px;
  line-height: 1.45;
  color: var(--noc-warn);

  .v-icon { flex: none; margin-block-start: 1px; }
  &.is-bad { max-inline-size: 640px; margin-inline: auto; background: color-mix(in srgb, var(--noc-bad) 12%, transparent); color: var(--noc-bad); }
}

.trace-extra {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(380px, 1fr));
  gap: 14px;
  margin-block-start: 14px;

  .trace-card { margin: 0; }
}

.trace-row {
  display: grid;
  grid-template-columns: minmax(120px, 1fr) auto 2fr auto;
  align-items: baseline;
  gap: 14px;
  padding-block: 9px;
  border-block-start: 1px solid var(--noc-line);
  font-size: 12.5px;
  color: var(--noc-ink-2);

  a, button { padding: 0; border: 0; background: none; font: inherit; font-weight: 500; text-align: start; color: var(--noc-ink); text-decoration: none; cursor: pointer; }
  a:hover, button:hover { text-decoration: underline; }
  &:has(> button) { grid-template-columns: 1fr auto auto; }
}

.trace-mono { font-family: 'IBM Plex Mono', monospace; font-size: 12px; color: var(--noc-ink); }
.trace-dim { font-family: 'IBM Plex Mono', monospace; font-size: 11px; color: var(--noc-ink-3); }

// Narrow screens: the path runs top to bottom.
@media (max-width: 899px) {
  .trace-top h1 { font-size: 34px; }
  .trace-target { flex-direction: column; align-items: flex-start; }
  .trace-path { flex-direction: column; overflow: visible; }
  .trace-hop { min-inline-size: 0; }
  .trace-link { flex-basis: 28px; justify-content: center; i { inline-size: 2px; block-size: 100%; background: repeating-linear-gradient(0deg, var(--noc-good) 0 6px, transparent 6px 12px); animation: none; } }
  .trace-row { grid-template-columns: 1fr auto; }
}

@media (prefers-reduced-motion: reduce) {
  .trace-link i { animation: none; }
}
</style>
