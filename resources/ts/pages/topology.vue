<script setup lang="ts">
import { api } from '@/composables/useApi'
import { formatDateTime } from '@/utils/datetime'
import { useAuthStore } from '@/stores/auth'
import type { DeviceInterface, OrgTopologySite, Site, Topology, TopologyEdge, TopologyNode } from '@/types/models'
import { collapseTopology } from './topology.collapse'
import { NODE_GLYPH_BOX, nodeGlyphs } from '@/utils/nodeGlyphs'

const auth = useAuthStore()

definePage({ meta: { layout: 'default' } })

const router = useRouter()

const sites = ref<Site[]>([])
const selectedSiteId = ref<number | null>(null)
const mode = ref<'site' | 'org'>('site')
const topo = ref<Topology | null>(null)
// Collapse dense access-switch fans into one cluster card so a big site (e.g. #893,
// 30+ switches off a core) reads as a handful of nodes, not a hairball. Default on;
// an operator can expand a single cluster (side panel) or turn collapse off entirely.
const CLUSTER_MIN = 6
const collapseDense = ref(true)
const expandedClusters = ref<Set<string>>(new Set())
const org = ref<OrgTopologySite[]>([])
const isLoading = ref(true)
const hoveredId = ref<string | null>(null)

// Hover card — follows the cursor, shows a node's health or a link's load/loss.
const hoverCard = ref<{ x: number, y: number, node?: TopologyNode, edge?: TopologyEdge } | null>(null)
function onHoverMove(ev: MouseEvent, payload: { node?: TopologyNode, edge?: TopologyEdge }) {
  hoverCard.value = { x: ev.clientX, y: ev.clientY, ...payload }
}
const hoverCardStyle = computed(() => {
  const h = hoverCard.value
  if (!h)
    return {}
  const flipX = h.x > window.innerWidth - 260
  const flipY = h.y > window.innerHeight - 210
  return {
    left: `${h.x + (flipX ? -14 : 14)}px`,
    top: `${h.y + (flipY ? -14 : 14)}px`,
    transform: `translate(${flipX ? '-100%' : '0'}, ${flipY ? '-100%' : '0'})`,
  }
})
function nodeLabelOf(id: string): string {
  return layout.value.nodes.find(n => n.id === id)?.label ?? id
}
function edgeKind(e: TopologyEdge): string {
  if (e.overlay)
    return 'SD-WAN overlay'
  if (e.ha)
    return 'HA sync'
  if (e.stp_blocked)
    return `${e.label} · STP blocked`

  // The overlay rides this underlay — worth saying on hover, but it must not
  // change how the link is drawn.
  return e.carries_overlay ? `${e.label} · carries SD-WAN overlay` : e.label
}
// ---- link load ----
// A link's load is the busier direction of its own port. Null when not measured.
// The reading comes from the link itself, or, for a link that ends on a next-hop
// marker, from the appliance port that marker stands for.
function edgeLink(e: TopologyEdge) {
  if (e.link)
    return e.link
  const hop = topo.value?.nodes.find(n => n.type === 'nexthop' && (n.id === e.from || n.id === e.to))

  return hop?.link ?? null
}
function linkUtil(e: TopologyEdge): number | null {
  const l = edgeLink(e)
  if (!l?.measured)
    return null

  return Math.max(l.in_util_pct ?? 0, l.out_util_pct ?? 0)
}
function speedLabel(bps: number | null | undefined): string {
  if (!bps)
    return ''

  return bps >= 1e9 ? `${+(bps / 1e9).toFixed(1)} Gbps` : `${Math.round(bps / 1e6)} Mbps`
}
// What sits in the middle of a link: its line rate and how full it is.
function linkCaption(e: TopologyEdge): string {
  const u = linkUtil(e)
  if (u === null)
    return ''

  return [speedLabel(e.link?.speed_bps), `${Math.round(u)}% used`].filter(Boolean).join(' · ')
}
// Links can be coloured by state (default) or by how full they are.
const linkMode = ref<'health' | 'load'>('health')
function loadBand(e: TopologyEdge): string {
  const u = linkUtil(e)
  if (u === null)
    return 'ld-none'

  return u >= 85 ? 'ld-3' : u >= 70 ? 'ld-2' : u >= 50 ? 'ld-1' : 'ld-0'
}

const selectedId = ref<string | null>(null)

// ---- geometry ----
const NH = 100
// A device is drawn as a round marker, its label to the right. Links join marker to marker.
const ORB_R = 24
const ORB_CX = 36
const GAP = 26
const TOP_PAD = 130
// Generous per-char width estimates so a node is never too narrow for its name
// (over-wide is fine; too-narrow clips). Name is 15.5px bold, sub is 12.5px mono.
const NAME_PX = 9.4
const SUB_PX = 7.8


function statusColor(s: string): string {
  // 'unknown' is neither good nor bad — it is the absence of a measurement, and
  // must never borrow the colour of either.
  if (s === 'unknown')
    return 'var(--noc-mute)'

  return s === 'up'
    ? 'var(--noc-good)'
    : s === 'warn' ? 'var(--noc-warn)' : 'var(--noc-bad)'
}
function statusColorName(s: string): string {
  return s === 'up' ? 'success' : s === 'warn' ? 'warning' : 'error'
}
// Icon for the selected-node header tile, by node kind.
function nodeTypeIcon(type: string): string {
  return ({
    cloud: 'ri-cloud-line', nexthop: 'ri-router-line', gw: 'ri-router-line',
    edge: 'ri-router-line', switch: 'ri-git-merge-line', fw: 'ri-shield-check-line', device: 'ri-server-line', cluster: 'ri-stack-line',
  } as Record<string, string>)[type] ?? 'ri-server-line'
}
// Link load, written the way an operator reads a circuit: 24.5 Mbps, not 24500000.
function formatBps(bps: number | null | undefined): string {
  if (bps == null)
    return '—'
  if (bps < 1000)
    return `${Math.round(bps)} bps`

  const units = ['kbps', 'Mbps', 'Gbps', 'Tbps']
  let v = bps / 1000
  let i = 0
  while (v >= 1000 && i < units.length - 1) {
    v /= 1000
    i++
  }

  return `${v >= 100 ? Math.round(v) : v.toFixed(1)} ${units[i]}`
}

// Health-bar colour by utilisation: <75 healthy, 75–90 warning, ≥90 critical.
function metricColor(pct: number | null | undefined): string {
  const v = pct ?? 0
  if (v >= 90)
    return 'rgb(var(--v-theme-error))'
  if (v >= 75)
    return 'rgb(var(--v-theme-warning))'

  return 'rgb(var(--v-theme-success))'
}

// Collapse transform: fold each core's fan of leaf access switches into one cluster
// card when dense (≥ CLUSTER_MIN) and not individually expanded. Runs on the raw
// payload BEFORE the tier layout, so all the positioning/edge logic below is reused
// unchanged — it just sees fewer nodes. Logic is the pure collapseTopology() helper.
const displayTopo = computed<Topology | null>(() => {
  const t = topo.value
  if (!t)
    return t
  return collapseTopology(t, { enabled: collapseDense.value, expanded: expandedClusters.value, min: CLUSTER_MIN })
})

function expandCluster(cid: string, memberId?: string) {
  const next = new Set(expandedClusters.value)
  next.add(cid)
  expandedClusters.value = next
  if (memberId)
    selectedId.value = memberId
}
// Reset per-cluster expansions whenever the site or collapse toggle changes.
watch([selectedSiteId, collapseDense], () => { expandedClusters.value = new Set() })

// How wide a tier may run before it wraps. Chosen when a site opens, to suit the
// shape of the window: a wide screen gets wide tiers, so the map is not a tall
// column shrunk to fit. It does not change on a data refresh.
const maxRowW = ref(1280)
const layout = computed(() => buildLayout(maxRowW.value))

function buildLayout(MAX_ROW_W: number) {
  const t = displayTopo.value
  if (!t)
    return { nodes: [], edges: [], w: 1180, h: 380 }

  // Tiers run TOP-DOWN: providers, then next-hops, the edge, the LAN gateway,
  // switches, endpoints — the way an engineer draws a site on a whiteboard, and
  // the way the approved design reads it. The API's `col` is the tier index.
  const byCol: Record<number, TopologyNode[]> = {}
  t.nodes.forEach(n => (byCol[n.col] ??= []).push(n))
  const cols = Object.keys(byCol).map(Number).sort((a, b) => a - b)

  // WAN next hops run left to right by port: wan0, wan1, wan2. Each provider then
  // sits above its own next hop, so a circuit's line never crosses another's.
  if (byCol[0] && byCol[1]) {
    const stable = <T extends { id: string }>(list: T[], rank: (n: T) => number) => {
      const at = new Map(list.map((n, i) => [n.id, i]))
      list.sort((x, y) => (rank(x) - rank(y)) || (at.get(x.id)! - at.get(y.id)!))
    }
    const LAST = Number.MAX_SAFE_INTEGER
    stable(byCol[1], n => { const m = /^wan(\d+)\b/i.exec(n.sub ?? ''); return m ? Number(m[1]) : LAST })
    const hopAt = new Map(byCol[1].map((n, i) => [n.id, i]))
    stable(byCol[0], (n) => {
      let best = LAST
      for (const e of t.edges) {
        const other = e.from === n.id ? e.to : (e.to === n.id ? e.from : null)
        if (other !== null && hopAt.has(other))
          best = Math.min(best, hopAt.get(other)!)
      }
      return best
    })
  }
  const maxCol = Math.max(...cols)

  // Every node is exactly as wide as its longest line needs — the full name
  // always shows. 46px left (glyph + pad), text, 28px right (status mark).
  const widthOf = (n: TopologyNode): number => {
    const serialLen = n.serial ? (`S/N ${n.serial}`).length : 0
    const epLen = Math.max(endpointSummary(n).length, tunnelDownSummary(n).length + 3)
    return Math.round(Math.max(156, 74 + Math.max((n.label?.length ?? 0) * NAME_PX, (n.sub?.length ?? 0) * SUB_PX, serialLen * SUB_PX, epLen * SUB_PX) + 28))
  }

  const GAP_X = 44   // between nodes in a tier
  const GAP_Y = 84   // between tiers — room for the link label
  const PAD = 24

  // A tier wider than the frame WRAPS into rows, the way a dense site (#893 HQ,
  // a dozen switches on one core) has to — otherwise the drawing shrinks to fit
  // its widest tier and nothing is readable. Rows inside a tier sit close; the
  // gap between tiers stays wide for the link labels.
  const GAP_ROW = 22
  const rowsOf: Record<number, TopologyNode[][]> = {}
  const rowW: Record<number, number[]> = {}
  for (const c of cols) {
    const rows: TopologyNode[][] = [[]]
    const widths: number[] = [0]
    for (const n of byCol[c]) {
      const w = widthOf(n)
      const cur = rows.length - 1
      const next = widths[cur] + (rows[cur].length ? GAP_X : 0) + w
      if (rows[cur].length && next > MAX_ROW_W) {
        rows.push([n]); widths.push(w)
      }
      else {
        rows[cur].push(n); widths[cur] = next
      }
    }
    rowsOf[c] = rows; rowW[c] = widths
  }
  const totalW = Math.max(900, ...cols.flatMap(c => rowW[c])) + PAD * 2

  // Tier tops are cumulative: a wrapped tier is taller than one row.
  const tierY: Record<number, number> = {}
  let yCursor = PAD
  for (let c = 0; c <= maxCol; c++) {
    tierY[c] = yCursor
    const rows = rowsOf[c]?.length ?? 1
    yCursor += rows * NH + (rows - 1) * GAP_ROW + GAP_Y
  }

  const pos: Record<string, { x: number, y: number, w: number }> = {}
  const nodes = t.nodes.map((n) => {
    const rows = rowsOf[n.col]
    const r = rows.findIndex(row => row.includes(n))
    const row = rows[r]
    const i = row.indexOf(n)
    const nw = widthOf(n)
    let x = PAD + (totalW - PAD * 2 - rowW[n.col][r]) / 2
    for (let k = 0; k < i; k++)
      x += widthOf(row[k]) + GAP_X
    const y = tierY[n.col] + r * (NH + GAP_ROW)
    // An operator-saved position overrides the auto layout.
    const saved = savedPositions.value[n.id]
    const nx = saved ? saved.x : Math.round(x)
    const ny = saved ? saved.y : y
    pos[n.id] = { x: nx, y: ny, w: nw }

    // A passive HA standby is idle, not "up" — muted so it reads distinctly.
    // A device inside an active maintenance window keeps its real status (the down
    // marker still draws — it IS down) but loses the alarm red: somebody is already
    // on it, and a wall of red for planned work is how real outages get missed.
    const color = n.ha_role === 'standby'
      ? 'var(--noc-ink-3)'
      : (n.in_maintenance ? 'var(--noc-mute)' : statusColor(n.status))

    return { ...n, x: nx, y: ny, nw, color }
  })

  const edges = t.edges.filter(e => pos[e.from] && pos[e.to]).map((e, i) => {
    const a = pos[e.from]; const b = pos[e.to]
    const tw = e.label.length * 6.4 + 12
    let d: string; let lx: number; let ly: number
    if (e.overlay) {
      // The SD-WAN overlay rides beside the physical path: an arc out to the right.
      const ax = a.x + a.w; const ay = a.y + NH / 2
      const bx = b.x + b.w; const by = b.y + NH / 2
      const bulge = Math.max(ax, bx) + 110
      d = `M ${ax} ${ay} C ${bulge} ${ay}, ${bulge} ${by}, ${bx} ${by}`
      // Label outside the arc, clear of whatever sits in the tier it passes.
      lx = bulge + tw / 2 + 6; ly = (ay + by) / 2
    }
    else if (e.ha) {
      // HA pair sits side by side in one tier: a short horizontal link.
      const left = a.x < b.x ? a : b; const right = a.x < b.x ? b : a
      const y = left.y + NH / 2
      d = `M ${left.x + left.w} ${y} L ${right.x + ORB_CX - ORB_R - 8} ${y}`
      lx = (left.x + left.w + right.x) / 2; ly = y - 10
    }
    else if (Math.round(a.y) === Math.round(b.y)) {
      // Two peers in the same tier (an access-fabric mesh): elbow the link
      // BELOW the tier so it never crosses the cards.
      const x1 = a.x + ORB_CX; const x2 = b.x + ORB_CX
      const yb = a.y + NH / 2 + ORB_R + 6; const busY = a.y + NH + 30
      d = `M ${x1} ${yb} V ${busY} H ${x2} V ${yb}`
      lx = (x1 + x2) / 2; ly = busY + 14
    }
    else {
      // Upper tier → lower tier.
      const up = a.y < b.y ? a : b; const lo = a.y < b.y ? b : a
      const x1 = up.x + ORB_CX; const y1 = up.y + NH / 2 + ORB_R + 6
      const x2 = lo.x + ORB_CX; const y2 = lo.y + NH / 2 - ORB_R - 6
      const my = (y1 + y2) / 2

      // Several next-hops converge on ONE appliance, so those links fan in from
      // different x to the same point. Drawn as S-curves they bow away from each
      // other and from the cards, which is what made that tier look like spaghetti.
      // A straight run states the same fact and reads as a fan-in. Everything else
      // — the circuit links especially — keeps its curve.
      const fanIntoEdge = /^(nh|gw)-/.test(e.from) && /^ec-/.test(e.to)

      if (fanIntoEdge) {
        // Several next-hops land on one appliance, and the shape used to say more
        // than the network does. Two straight diagonals drew a triangle between the
        // next-hops; routing them orthogonally down onto a shared bus closed a
        // rectangle instead. Neither relationship exists — each next-hop simply
        // ends on the same box.
        //
        // So each link LEAVES its next-hop vertically and ENTERS the appliance
        // vertically, bending only near the end. Both control points sit on their
        // own endpoint's x, which is what keeps the departure and arrival straight;
        // the asymmetry (late first control, early second) holds the line vertical
        // for most of the drop and turns it in at the bottom. Nothing encloses
        // anything, and it stays readable as more next-hops are added.
        const span = y2 - y1
        d = `M ${x1} ${y1} C ${x1} ${y1 + span * 0.72}, ${x2} ${y2 - span * 0.33}, ${x2} ${y2}`
        // Label against the still-vertical part of the run, on the outward side so
        // it never lands inside the fan.
        const outward = x1 <= x2 ? -1 : 1
        lx = x1 + outward * (tw / 2 + 8)
        ly = y1 + span * 0.38
      }
      else {
        d = `M ${x1} ${y1} C ${x1} ${my}, ${x2} ${my}, ${x2} ${y2}`
        lx = (x1 + x2) / 2 + tw / 2 + 10; ly = my

        // A link that skips a tier would run straight through the devices in
        // between. When the direct curve hits one, the link takes a clear lane
        // around them instead: down, across, down the lane, across, down.
        const between = Object.entries(pos)
          .filter(([id, q]) => id !== e.from && id !== e.to && q.y + NH - 10 > y1 && q.y + 10 < y2)
          .map(([, q]) => ({ l: q.x - 12, r: q.x + q.w + 12, t: q.y + 6, b: q.y + NH - 6 }))
        const curveHits = between.length > 0 && Array.from({ length: 25 }, (_, k) => k / 24).some((u) => {
          const v = 1 - u
          const px = v * v * v * x1 + 3 * v * v * u * x1 + 3 * v * u * u * x2 + u * u * u * x2
          const py = v * v * v * y1 + 3 * v * v * u * my + 3 * v * u * u * my + u * u * u * y2

          return between.some(o => px > o.l && px < o.r && py > o.t && py < o.b)
        })
        if (curveHits) {
          const ya = up.y + NH + 10
          const yb = lo.y - 10
          const inLane = between.filter(o => o.b > ya && o.t < yb)
          const free = (x: number) => !inLane.some(o => x > o.l && x < o.r)
          const lanes = [x1, x2, ...inLane.flatMap(o => [o.l - 4, o.r + 4])].filter(free)
          const nudge = (i % 4) * 7
          const lane = (lanes.sort((p, q) => (Math.abs(p - x1) + Math.abs(p - x2)) - (Math.abs(q - x1) + Math.abs(q - x2)))[0] ?? x1)

          // Shift parallel lanes apart so two detours never draw as one line.
          const X = free(lane + nudge) ? lane + nudge : lane
          const pts: [number, number][] = [[x1, y1], [x1, ya], [X, ya], [X, yb], [x2, yb], [x2, y2]]
            .filter((pt, k, all) => k === 0 || pt[0] !== all[k - 1][0] || pt[1] !== all[k - 1][1]) as [number, number][]

          // Rounded corners: stop short of each turn and curve through it.
          let path = `M ${pts[0][0]} ${pts[0][1]}`
          for (let k = 1; k < pts.length - 1; k++) {
            const [cx, cy] = pts[k]
            const [ax, ay] = pts[k - 1]
            const [bx, by] = pts[k + 1]
            const r = Math.min(14, Math.hypot(cx - ax, cy - ay) / 2, Math.hypot(bx - cx, by - cy) / 2)
            const ux = Math.sign(cx - ax); const uy = Math.sign(cy - ay)
            const vx = Math.sign(bx - cx); const vy = Math.sign(by - cy)

            path += ` L ${cx - ux * r} ${cy - uy * r} Q ${cx} ${cy} ${cx + vx * r} ${cy + vy * r}`
          }
          const last = pts[pts.length - 1]

          d = `${path} L ${last[0]} ${last[1]}`
          lx = X + tw / 2 + 8; ly = (ya + yb) / 2
        }
      }
    }

    // LLDP links name the port beside each device and put the load in the middle.
    let ports: { x: number, y: number, text: string }[] = []
    let label = e.label
    if (e.from_port || e.to_port) {
      const upIsFrom = a.y <= b.y
      const top = upIsFrom ? a : b
      const bot = upIsFrom ? b : a
      const sameRow = Math.round(a.y) === Math.round(b.y)

      if (!sameRow && !e.ha && !e.overlay) {
        ports = [
          { x: top.x + ORB_CX + 9, y: top.y + NH / 2 + ORB_R + 20, text: (upIsFrom ? e.from_port : e.to_port) ?? '' },
          { x: bot.x + ORB_CX + 9, y: bot.y + NH / 2 - ORB_R - 13, text: (upIsFrom ? e.to_port : e.from_port) ?? '' },
        ].filter(pt => pt.text)
        label = linkCaption(e)
      }
    }
    const tw2 = label.length * 6.4 + 12

    return { ...e, label, portsAt: ports, d, lx: lx + (tw2 - tw) / 2, ly, tw: tw2, wid: `wp${i}` }
  })

  // Two links whose midpoints land on the same spot stack their labels into an
  // unreadable smear. #045 has two parallel circuits, so it drew "circuit" twice
  // 5px apart — identical text at almost the same coordinates, which reads as a
  // drop shadow rather than as two labels. Nudge any label that would overlap one
  // already placed; each link keeps its own label, they just stop sitting on top
  // of each other.
  const placedLabels: { lx: number, ly: number, tw: number }[] = []
  for (const e of edges) {
    let guard = 0
    while (
      guard++ < 6
      && placedLabels.some(p => Math.abs(p.lx - e.lx) < (p.tw + e.tw) / 2 && Math.abs(p.ly - e.ly) < 14)
    )
      e.ly += 16

    placedLabels.push({ lx: e.lx, ly: e.ly, tw: e.tw })
  }

  // Grow the viewBox to include any operator-dragged nodes so nothing clips.
  let w = totalW
  let hh = yCursor - GAP_Y + PAD + 30
  for (const n of nodes) {
    w = Math.max(w, n.x + n.nw + 40)
    hh = Math.max(hh, n.y + NH + 40)
  }
  return { nodes, edges, w, h: hh }
}

// Healthy links get a "packet" that flows along the path (upstream→downstream),
// so a good link reads as alive — the green counterpart to the red down-link dash.
const reducedMotion = ref(false)

function neighborsOf(id: string): Set<string> {
  const set = new Set<string>([id])
  topo.value?.edges.forEach((e) => {
    if (e.from === id) set.add(e.to)
    if (e.to === id) set.add(e.from)
  })
  return set
}
// Click-to-trace: the uplink path from the SELECTED node to the ISP (col 0). Walking
// toward lower columns lights the whole path to the internet and dims everything else,
// so a dense site (e.g. #893, 30+ devices) stays legible — one path at a time.
const tracedPath = computed(() => {
  const sel = selectedId.value
  const order: string[] = []
  const nodeSet = new Set<string>()
  const edgeSet = new Set<string>()
  if (sel) {
    const colOf: Record<string, number> = Object.fromEntries(layout.value.nodes.map(n => [n.id, n.col]))
    if (colOf[sel] !== undefined) {
      // A hop is worth taking if it IS the ISP cloud (col 0) or can itself keep
      // climbing toward it — this steers the walk down the circuit that actually
      // reaches the internet and skips a dead-end next-hop gw (col 1 leaf).
      const climbs = (id: string, oc: number) => oc === 0 || layout.value.edges.some((e) => {
        const o = e.from === id ? e.to : (e.to === id ? e.from : null)
        return o != null && (colOf[o] ?? 99) < oc
      })
      let cur = sel
      order.push(cur); nodeSet.add(cur)
      for (let guard = 0; (colOf[cur] ?? 0) > 0 && guard < 20; guard++) {
        const cands = layout.value.edges
          .map(e => ({ e, other: e.from === cur ? e.to : (e.to === cur ? e.from : null) }))
          .filter((c): c is { e: typeof c.e, other: string } =>
            c.other != null && (colOf[c.other] ?? 99) < (colOf[cur] ?? 0))
          .sort((a, b) => {
            const ca = climbs(a.other, colOf[a.other] ?? 99) ? 1 : 0
            const cb = climbs(b.other, colOf[b.other] ?? 99) ? 1 : 0
            if (ca !== cb) return cb - ca // a hop that reaches the internet wins
            return (colOf[b.other] ?? 0) - (colOf[a.other] ?? 0) // else nearest tier
          })
        const up = cands[0]
        if (!up) break
        order.push(up.other); nodeSet.add(up.other); edgeSet.add(`${up.e.from}-${up.e.to}`)
        cur = up.other
      }
    }
  }
  return { nodes: nodeSet, edges: edgeSet, order }
})

// The traced path as node objects, ISP-first (reads top→down like a route sheet).
const tracePathNodes = computed(() =>
  tracedPath.value.order.map(id => layout.value.nodes.find(n => n.id === id)).filter(Boolean).reverse())

function hopRole(n: TopologyNode): string {
  return ({ cloud: 'Internet', gw: 'Gateway', nexthop: 'Gateway', edge: 'SD-WAN', fw: 'Firewall', cluster: 'Access', switch: 'Switch', device: 'Device' } as Record<string, string>)[n.type] ?? 'Node'
}
// Busiest hop on the path (the bottleneck) — drives the summary + the amber flag.
const routeBottleneck = computed(() => {
  const uts = tracePathNodes.value.map(n => n.util).filter((v): v is number => v != null)
  return uts.length ? Math.max(...uts) : null
})
const routeSummary = computed(() => {
  const hops = tracePathNodes.value
  const down = hops.find(h => h.status === 'down')
  if (down)
    return { text: `broken at ${down.label}`, tone: 'down' as const }
  const b = routeBottleneck.value
  const busiest = b != null ? hops.find(h => h.util === b) : null
  if (b != null && busiest)
    return { text: `${hops.length} hops · busiest ${b}% @ ${busiest.label}`, tone: b >= 90 ? 'down' as const : b >= 75 ? 'warn' as const : 'ok' as const }
  return { text: `${hops.length} hops to the internet`, tone: 'ok' as const }
})

function nodeDim(id: string): boolean {
  if (selectedId.value)
    return !tracedPath.value.nodes.has(id)
  return hoveredId.value !== null && !neighborsOf(hoveredId.value).has(id)
}

// Vertically-centred text stack inside a device rectangle: name, model, serial
// (when known), and the tunnels badge — laid out around the box mid-line so the
// content sits centred no matter how many rows a device has.
const ROW_GAP = 16
// Short "what's plugged in" summary for a switch, shown right on the node so the
// APs / phones / cameras read at a glance in the graph — not just the side panel.
const EP_SHORT: Record<string, string> = { ap: 'AP', phone: 'phone', camera: 'cam', switch: 'sw', router: 'rtr', other: 'other' }
function endpointSummary(n: any): string {
  const eps = n.lldp_endpoints as { type: string }[] | undefined
  if (!eps || !eps.length)
    return ''
  const by: Record<string, number> = {}
  for (const e of eps) by[e.type] = (by[e.type] ?? 0) + 1

  return ['ap', 'phone', 'camera', 'switch', 'router', 'other']
    .filter(t => by[t]).map(t => `${by[t]} ${EP_SHORT[t]}${by[t] > 1 ? 's' : ''}`).join(' · ')
}
// The hub peers with a tunnel down — shown on the SD-WAN node so the operator can
// see WHICH peer is the problem right in the graph (and search for it), not just
// in the side panel.
function tunnelDownSummary(n: any): string {
  const hubs = (n.tunnel_hubs as { hub: string, down: number }[] | undefined)?.filter(h => h.down > 0) ?? []
  if (!hubs.length)
    return ''
  const names = hubs.slice(0, 2).map(h => h.hub).join(', ')

  return hubs.length > 2 ? `${names} +${hubs.length - 2}` : names
}
function nodeRows(n: any): string[] {
  // Zoomed far out a card is its name and its state. The rest returns as you zoom in.
  if (lod.value === 'far')
    return ['name']

  const rows = ['name', 'sub']
  if (n.serial && lod.value === 'near')
    rows.push('serial')
  if (endpointSummary(n) && lod.value === 'near')
    rows.push('endpoints')
  if (tunnelDownSummary(n))
    rows.push('tunneldown')
  if (n.tunnels)
    rows.push('tunnels')
  return rows
}
function rowY(n: any, key: string): number {
  const rows = nodeRows(n)
  const i = rows.indexOf(key)
  const first = n.y + NH / 2 - ((rows.length - 1) * ROW_GAP) / 2 + 5
  return first + i * ROW_GAP
}
function edgeState(e: TopologyEdge): 'hl' | 'dim' | '' {
  if (selectedId.value)
    return tracedPath.value.edges.has(`${e.from}-${e.to}`) ? 'hl' : 'dim'
  if (hoveredId.value === null)
    return ''
  return (e.from === hoveredId.value || e.to === hoveredId.value) ? 'hl' : 'dim'
}

const selectedNode = computed(() => layout.value.nodes.find(n => n.id === selectedId.value) ?? null)
const statusLabel: Record<string, string> = { up: 'Reachable', warn: 'Degraded', down: 'Down', unknown: 'Not measured — one end unreachable' }

// LLDP endpoints grouped by kind (APs, phones, cameras, …). Groups are EXPANDED
// by default so a selected switch immediately shows what's plugged into it; the
// operator can collapse a kind to tidy up. Grouping + a scroll cap keep it
// readable even at 40+ neighbours.
const EP_ORDER = ['ap', 'phone', 'camera', 'switch', 'router', 'other']
const EP_LABEL: Record<string, string> = { ap: 'Access points', phone: 'Phones', camera: 'Cameras', switch: 'Switches', router: 'Routers', other: 'Other' }
const lldpDialog = ref(false)
watch(selectedId, () => { lldpDialog.value = false })

// A branch homes to ~2 hubs (list them); a HUB appliance has a tunnel to every
// one of the ~130 branches, so we roll those up to a count + only surface the
// ones that are down.
const tunnelHubView = computed(() => {
  const hubs = selectedNode.value?.tunnel_hubs ?? []
  const down = hubs.filter(h => h.down > 0)
  return { hubs, down, total: hubs.length, downCount: down.length, aggregate: hubs.length > 6 }
})
// Mitel MiNet phones advertise "regDN 500206,MINET_6920" — regDN is the extension
// assigned to the phone and MINET_6920 is the Mitel 6920 model. Split it into a
// readable extension + model; other kinds keep their name.
function parseEndpoint(e: { name: string }): { title: string, sub: string } {
  const m = (e.name || '').match(/regDN\s*(\d+)\s*,\s*MI?NET[_-]?(\w+)/i)
  if (m)
    return { title: `Ext ${m[1]}`, sub: `Mitel ${m[2]}` }

  return { title: e.name || '—', sub: '' }
}
const endpointGroups = computed(() => {
  const eps = selectedNode.value?.lldp_endpoints ?? []
  const by: Record<string, any[]> = {}
  for (const e of eps) (by[e.type] ??= []).push(e)
  return EP_ORDER.filter(t => by[t]?.length)
    .map(t => ({ type: t, label: EP_LABEL[t] ?? t, items: by[t].slice().sort((a, b) => String(a.port).localeCompare(String(b.port), undefined, { numeric: true })) }))
})

// ---- zoom + pan (ctrl+scroll to zoom, drag to pan) ----
const svgRef = ref<SVGSVGElement | null>(null)
const zoom = ref(1)
const pan = ref({ x: 0, y: 0 })
const panning = ref(false)
let panStart = { x: 0, y: 0, px: 0, py: 0 }
const viewTransform = computed(() => `translate(${pan.value.x} ${pan.value.y}) scale(${zoom.value})`)

// ---- arrange mode: drag nodes to a hand-corrected layout, saved globally ----
// Operator-saved positions (viewBox/world coords, keyed by node id). When present they
// override the auto-computed tier layout — LLDP can't always resolve the real uplink,
// so an operator drags the map into shape once and everyone sees it.
const savedPositions = ref<Record<string, { x: number, y: number }>>({})
const editLayout = ref(false)
const savingLayout = ref(false)
let dragNode: { id: string, ox: number, oy: number } | null = null

// The canvas fills its stage, and one SVG unit is one screen pixel. Pan and zoom
// live on the inner group, so the pointer maths needs no viewBox ratio.
const stageRef = ref<HTMLElement | null>(null)
const stage = ref({ w: 1200, h: 700 })
let stageObserver: ResizeObserver | null = null

/** Pointer position in world (pre-transform) coords. */
function svgWorld(e: PointerEvent | WheelEvent) {
  const rect = svgRef.value!.getBoundingClientRect()

  return { x: (e.clientX - rect.left - pan.value.x) / zoom.value, y: (e.clientY - rect.top - pan.value.y) / zoom.value }
}

const ZOOM_MIN = 0.2
const ZOOM_MAX = 3
function clampZoom(z: number) { return Math.min(ZOOM_MAX, Math.max(ZOOM_MIN, z)) }

// The wheel zooms around the pointer: the spot under the cursor stays put.
function onWheel(e: WheelEvent) {
  e.preventDefault()
  const svg = svgRef.value
  if (!svg)
    return
  const rect = svg.getBoundingClientRect()
  const sx = e.clientX - rect.left
  const sy = e.clientY - rect.top
  const w = svgWorld(e)
  const z2 = clampZoom(zoom.value * Math.exp(-e.deltaY * (e.ctrlKey ? 0.01 : 0.0015)))

  pan.value = { x: sx - w.x * z2, y: sy - w.y * z2 }
  zoom.value = z2
}

// How much a card shows follows the zoom: far = what and whether it is up,
// middle = plus model and address, near = everything.
const lod = computed(() => zoom.value < 0.5 ? 'far' : zoom.value < 0.8 ? 'mid' : 'near')

// Space the floating panels take, so "fit" centres the map in what is left.
const railOpen = ref(true)
function freeArea() {
  const wide = stage.value.w >= 1100
  const right = wide && railOpen.value ? 436 : 16
  const top = 84
  const bottom = 92

  const left = stage.value.w >= 1500 ? 336 : 24

  return { x: left, y: top, w: Math.max(200, stage.value.w - left - right - 8), h: Math.max(160, stage.value.h - top - bottom) }
}

function fitView() {
  const { w, h } = layout.value
  const f = freeArea()
  const z = clampZoom(Math.min(f.w / w, f.h / h, 1.15))

  zoom.value = z
  pan.value = { x: f.x + (f.w - w * z) / 2, y: f.y + (f.h - h * z) / 2 }
}

// A site switch asks for one fit, done when its map has arrived. A 30-second
// refresh never asks, so the operator's view stays where they left it.
let fitPending = true

// ---- minimap ----
const MINI_W = 176
const mini = computed(() => {
  const { w, h } = layout.value
  const k = MINI_W / w
  const mh = Math.min(132, Math.max(60, h * k))
  const kk = Math.min(k, mh / h)

  return {
    w: MINI_W,
    h: mh,
    k: kk,
    ox: (MINI_W - w * kk) / 2,
    oy: (mh - h * kk) / 2,
    view: {
      x: -pan.value.x / zoom.value,
      y: -pan.value.y / zoom.value,
      w: stage.value.w / zoom.value,
      h: stage.value.h / zoom.value,
    },
  }
})
// What the left cards say about the site, counted from the map itself.
const siteSummary = computed(() => {
  const t = topo.value
  if (!t)
    return null
  const count = (list: { status: string }[]) => ({
    total: list.length,
    up: list.filter(n => n.status === 'up').length,
    warn: list.filter(n => n.status === 'warn').length,
    down: list.filter(n => n.status === 'down').length,
    unknown: list.filter(n => !['up', 'warn', 'down'].includes(n.status)).length,
  })
  const circuits = count(t.nodes.filter(n => n.type === 'cloud'))
  const devices = count(t.nodes.filter(n => n.device_id && n.type !== 'cloud' && n.type !== 'nexthop'))

  // Tunnels are counted only from appliances that measured them.
  const hubs = t.nodes.flatMap(n => (n.tunnel_hubs ?? []).filter(h => h.measured !== false))
  const tunnels = hubs.length
    ? { total: hubs.reduce((a, h) => a + h.total, 0), down: hubs.reduce((a, h) => a + h.down, 0) }
    : null

  // The per-WAN tunnels under those overlays: what shows a circuit lost its tunnels.
  const pathSets = t.nodes.flatMap(n => n.wan_paths ? [n.wan_paths] : [])
  const paths = pathSets.length
    ? { total: pathSets.reduce((a, p) => a + p.total, 0), down: pathSets.reduce((a, p) => a + p.down, 0), where: pathSets.flatMap(p => p.by_wan).filter(w => w.down > 0).map(w => `${w.wan}: ${w.down} of ${w.total} down`).join(' · ') }
    : null

  const all = circuits.total + devices.total
  const good = circuits.up + devices.up
  const bad = circuits.down + devices.down
  const warn = circuits.warn + devices.warn

  // Never rounds a fault up to 100.
  let pct = all ? Math.round(good / all * 100) : null
  if (pct === 100 && good < all)
    pct = 99

  const tone = t.incident.active || bad ? 'bad' : (warn || (tunnels?.down ?? 0) > 0 || (paths?.down ?? 0) > 0 ? 'warn' : (all ? 'good' : 'mute'))
  const word = tone === 'bad' ? 'Needs attention' : tone === 'warn' ? 'Degraded' : tone === 'good' ? 'All up' : 'Nothing measured'

  return { circuits, devices, tunnels, paths, pct, tone, word, all, good }
})
function seg(part: number, total: number): string {
  return `${total ? part / total * 100 : 0}%`
}

// The overview earns its space only when part of the map is off screen.
const showMini = computed(() => {
  const z = zoom.value
  const { w, h } = layout.value
  const right = stage.value.w - (stage.value.w >= 1100 && railOpen.value ? 420 : 0)

  return pan.value.x < -4 || pan.value.y < -4 || pan.value.x + w * z > right + 4 || pan.value.y + h * z > stage.value.h + 4
})
function miniJump(e: MouseEvent) {
  const r = (e.currentTarget as SVGElement).getBoundingClientRect()
  const m = mini.value
  const wx = (e.clientX - r.left - m.ox) / m.k
  const wy = (e.clientY - r.top - m.oy) / m.k
  const f = freeArea()

  pan.value = { x: f.x + f.w / 2 - wx * zoom.value, y: f.y + f.h / 2 - wy * zoom.value }
}

// ---- fullscreen ----
const rootRef = ref<HTMLElement | null>(null)
const isFullscreen = ref(false)
function toggleFullscreen() {
  if (document.fullscreenElement)
    void document.exitFullscreen()
  else
    void rootRef.value?.requestFullscreen?.()
}
function onFullscreenChange() {
  isFullscreen.value = !!document.fullscreenElement
  measureTop()
}

// The site view is fixed under the app's navigation bar and fills the window.
const stageTop = ref(56)
function measureTop() {
  const bars = ['.layout-navbar', '.layout-horizontal-nav']
    .map(q => document.querySelector(q)?.getBoundingClientRect().bottom ?? 0)

  stageTop.value = document.fullscreenElement ? 0 : Math.max(44, ...bars)
}

// `moved` distinguishes a pan-drag from a click. We deliberately do NOT capture
// the pointer on the SVG — capturing steals the click from the node, which is why
// the Selected Node panel never updated.
let moved = false
function onPointerDown(e: PointerEvent) {
  // In arrange mode, a press on a node card starts dragging THAT node, not a pan.
  const nodeEl = (e.target as Element)?.closest?.('[data-node-id]') as SVGElement | null
  if (editLayout.value && nodeEl) {
    const id = nodeEl.getAttribute('data-node-id')!
    const node = layout.value.nodes.find(n => n.id === id)
    if (node) {
      const w = svgWorld(e)
      dragNode = { id, ox: w.x - node.x, oy: w.y - node.y }
      moved = false
      nodeEl.setPointerCapture?.(e.pointerId)
      return
    }
  }
  panning.value = true
  moved = false
  panStart = { x: e.clientX, y: e.clientY, px: pan.value.x, py: pan.value.y }
}
function onPointerMove(e: PointerEvent) {
  if (dragNode) {
    const w = svgWorld(e)
    savedPositions.value = { ...savedPositions.value, [dragNode.id]: { x: w.x - dragNode.ox, y: w.y - dragNode.oy } }
    moved = true
    return
  }
  if (!panning.value)
    return
  if (Math.abs(e.clientX - panStart.x) + Math.abs(e.clientY - panStart.y) > 3)
    moved = true
  pan.value = { x: panStart.px + e.clientX - panStart.x, y: panStart.py + e.clientY - panStart.y }
}
function onPointerUp() {
  if (dragNode) {
    dragNode = null
    void persistLayout()
    return
  }
  panning.value = false
}
function selectNode(id: string) {
  if (moved || editLayout.value)
    return // was a pan/drag, not a click
  selectedId.value = id
}

/** Persist the whole arrangement (global, all users). */
async function persistLayout() {
  if (!selectedSiteId.value || Object.keys(savedPositions.value).length === 0)
    return
  savingLayout.value = true
  try {
    await api(`/api/sites/${selectedSiteId.value}/topology/positions`, { method: 'POST', body: { positions: savedPositions.value } })
  }
  catch { /* transient; next drop retries */ }
  finally { savingLayout.value = false }
}

/** Clear the saved arrangement and fall back to the auto layout. */
async function resetLayout() {
  if (!selectedSiteId.value)
    return
  await api(`/api/sites/${selectedSiteId.value}/topology/positions`, { method: 'DELETE' }).catch(() => {})
  savedPositions.value = {}
  await loadTopology(true)
}

// ---- interface stats (per-device, shown in the selected-node panel) ----
// Driven off selectedId so switching sites (which re-selects a node) always
// refreshes — the previous device's stats never linger.
const ifStats = ref<DeviceInterface[]>([])
const ifLoading = ref(false)
async function loadInterfaceStats(nodeId: string | null) {
  ifStats.value = []
  const node = nodeId ? layout.value.nodes.find(n => n.id === nodeId) : null
  if (!node?.device_id)
    return
  ifLoading.value = true
  try {
    const rows = await api<DeviceInterface[]>(`/api/interfaces?device_id=${node.device_id}`)
    // Lead with anything unhealthy — errors, drops, or down — then by index.
    ifStats.value = rows.sort((a, b) => ifPriority(b) - ifPriority(a) || a.if_index - b.if_index)
  }
  finally {
    ifLoading.value = false
  }
}
watch(selectedId, id => loadInterfaceStats(id))

// ---- inspector tabs ----
type InsTab = 'overview' | 'health' | 'ports'
const insTab = ref<InsTab>('overview')
const insTabs = computed(() => {
  const n = selectedNode.value
  if (!n)
    return []
  const tabs: { key: InsTab, label: string, badge?: number | string, tone?: string }[] = [{ key: 'overview', label: 'Overview' }]
  const downTunnels = (n.tunnel_hubs ?? []).reduce((sum, h) => sum + (h.down ?? 0), 0)
  if (n.health || n.tunnel_hubs?.length)
    tabs.push({ key: 'health', label: n.tunnel_hubs?.length ? 'Health and tunnels' : 'Health', badge: downTunnels || undefined, tone: 'is-bad' })
  if (n.device_id || n.alarmed_interfaces?.length || n.lldp_endpoints?.length)
    tabs.push({ key: 'ports', label: 'Ports', badge: n.alarmed_interfaces?.length || undefined, tone: 'is-bad' })

  return tabs
})
// A new selection opens on its problem: down ports first, then down tunnels.
watch(selectedId, () => {
  const tabs = insTabs.value
  const flagged = tabs.find(t => t.key === 'ports' && t.badge) ?? tabs.find(t => t.badge)
  if (flagged)
    insTab.value = flagged.key
  else if (!tabs.some(t => t.key === insTab.value))
    insTab.value = 'overview'
})

// Most recent poll across the shown interfaces — when the deltas were pulled.
const ifPolledAt = computed(() => {
  const stamps = ifStats.value.map(i => i.last_polled_at).filter(Boolean) as string[]
  return stamps.length ? stamps.sort().at(-1)! : null
})
function ifPriority(i: DeviceInterface): number {
  return (i.in_errors_delta + i.out_errors_delta) * 100
    + (i.in_discards_delta + i.out_discards_delta) * 10
    + (i.status === 'down' && i.admin_status === 'up' ? 1 : 0)
}
function ifUtil(i: DeviceInterface): number {
  return Math.max(i.in_util_pct, i.out_util_pct)
}
function lldpIcon(type: string): string {
  return ({ ap: 'ri-wifi-line', phone: 'ri-phone-line', camera: 'ri-camera-line', switch: 'ri-git-merge-line', router: 'ri-router-line' } as Record<string, string>)[type] ?? 'ri-plug-line'
}
function formatUptime(seconds: number): string {
  const d = Math.floor(seconds / 86400)
  const h = Math.floor((seconds % 86400) / 3600)
  const m = Math.floor((seconds % 3600) / 60)
  if (d > 0)
    return `${d}d ${h}h`
  if (h > 0)
    return `${h}h ${m}m`
  return `${m}m`
}
function zoomBy(f: number) {
  const area = freeArea()
  const cx = area.x + area.w / 2; const cy = area.y + area.h / 2
  const wx = (cx - pan.value.x) / zoom.value; const wy = (cy - pan.value.y) / zoom.value
  const z2 = clampZoom(zoom.value * f)
  pan.value = { x: cx - wx * z2, y: cy - wy * z2 }
  zoom.value = z2
}

function goToNode(n: TopologyNode | null) {
  if (!n)
    return
  if (n.device_id)
    router.push(`/devices/${n.device_id}`)
  else if (n.circuit_id)
    router.push(`/circuits?q=${encodeURIComponent(n.sub)}`)
}

// ---- data ----
const route = useRoute()
// Clicking the location search selects the current text so the operator can just
// start typing the next site — no manual clearing.
function selectSearchText(e: FocusEvent) {
  const el = e.target as HTMLInputElement | null
  requestAnimationFrame(() => el?.select?.())
}
// Sites that need attention lead their group; the rest keep their order.
function problemsFirst<T extends { state: string }>(list: T[]): T[] {
  return [...list.filter(x => x.state !== 'up'), ...list.filter(x => x.state === 'up')]
}

// One box finds a site anywhere, or a device on the map that is open.
interface FindItem { id: number | string, name: string, address: string | null, site_number?: string | null, node?: TopologyNode, hay?: string }
const findItems = computed<FindItem[]>(() => {
  const here: FindItem[] = mode.value === 'site'
    ? (topo.value?.nodes ?? []).filter(n => n.type !== 'cluster').map(n => ({
        id: `n:${n.id}`,
        name: n.label,
        address: [n.model, n.ip].filter(Boolean).join(' · ') || n.sub || null,
        node: n,
        hay: [n.label, n.sub, n.ip, n.model, n.serial, n.role].filter(Boolean).join(' ').toLowerCase(),
      }))
    : []

  return [...here, ...sites.value]
})
function onFindPick(id: number | string | null) {
  if (typeof id === 'string') {
    focusNode(id.slice(2))

    // The box names the site that is open, not the device just found.
    document.querySelector<HTMLInputElement>('.topo-siteselect input')?.blur()
  }
  else if (id)
    openSite(id)
}
// Brings a device to the middle of the free canvas, selected, at a readable zoom.
// A switch folded into a group is unfolded first.
async function focusNode(id: string) {
  if (!layout.value.nodes.some(n => n.id === id)) {
    const group = layout.value.nodes.find(n => n.type === 'cluster' && n.members?.some(m => m.id === id))
    if (group)
      expandCluster(group.id, id)
    await nextTick()
  }
  const n = layout.value.nodes.find(x => x.id === id)
  if (!n)
    return
  selectedId.value = id
  const z = Math.max(zoom.value, 0.9)
  const f = freeArea()

  zoom.value = z
  pan.value = { x: f.x + f.w / 2 - (n.x + n.nw / 2) * z, y: f.y + f.h / 2 - (n.y + NH / 2) * z }
}

// Typing finds a site by any part of its name, its number or its address. A bare
// number matches the site number with or without leading zeros: "49" finds #049.
function siteMatches(_title: string, query: string, item?: { raw: FindItem }): boolean {
  const q = query.trim().toLowerCase().replace(/^#/, '')
  const site = item?.raw
  if (!q || !site)
    return true
  // A bare number is a site number. Matching it against devices would list every
  // address that happens to contain those digits.
  if (site.hay !== undefined)
    return !/^\d+$/.test(q) && site.hay.includes(q)
  const number = String(site.site_number ?? site.name.match(/#?(\d+)/)?.[1] ?? '')
  if (/^\d+$/.test(q) && number)
    return number.replace(/^0+/, '').startsWith(q.replace(/^0+/, '')) || number.startsWith(q)

  return `${site.name} ${site.address ?? ''} ${number}`.toLowerCase().includes(q)
}
// "/" puts the cursor in the site box from anywhere on the map.
function onSlash(e: KeyboardEvent) {
  const el = e.target as HTMLElement | null
  if (e.key !== '/' || e.ctrlKey || e.metaKey || el?.closest('input, textarea, [contenteditable]'))
    return
  const input = document.querySelector<HTMLInputElement>('.topo-siteselect input')
  if (input) {
    e.preventDefault()
    input.focus()
  }
}
async function loadSites() {
  sites.value = await api<Site[]>('/api/sites')
  // Deep-link: /topology?site=<id> (e.g. from an alarm popup) pre-selects it.
  const wanted = Number(route.query.site)
  if (wanted && sites.value.some(s => s.id === wanted))
    selectedSiteId.value = wanted
  else if (!selectedSiteId.value && sites.value.length)
    selectedSiteId.value = sites.value[0].id
}
// Every load takes a ticket. A response is applied only if it is still the
// newest request AND still for the site on screen — otherwise a slow refresh
// for the site you just left lands after the one you asked for and puts the old
// map back.
let loadSeq = 0

async function loadTopology(preserveSelection = false) {
  const siteId = selectedSiteId.value
  if (!siteId)
    return
  const seq = ++loadSeq
  if (!preserveSelection)
    isLoading.value = true
  try {
    const fetched = await api<Topology>(`/api/sites/${siteId}/topology`)
    if (seq !== loadSeq || siteId !== selectedSiteId.value)
      return
    topo.value = fetched
    const t = topo.value
    // Operator-saved arrangement (global). Don't clobber an in-progress drag.
    if (!dragNode)
      savedPositions.value = (t as { positions?: Record<string, { x: number, y: number }> }).positions ?? {}
    // On a live refresh, keep the operator's selected node (and its stats) if it
    // still exists; only auto-pick a default on first load / site switch, or if
    // the selection vanished. This is what stops the 30s refresh from wiping the
    // interface stats the operator is reading.
    const stillThere = selectedId.value && t.nodes.some(n => n.id === selectedId.value)
    if (!preserveSelection || !stillThere) {
      selectedId.value = t.nodes.find(n => n.status === 'down')?.id
        ?? t.nodes.find(n => n.type === 'edge')?.id
        ?? t.nodes[0]?.id ?? null
    }
  }
  finally {
    if (seq === loadSeq)
      isLoading.value = false
  }
}
// One request at a time: switching to the org view fires both the mode watcher and
// the caller that set it, and the roll-up used to be fetched twice on every page load.
let orgInFlight: Promise<void> | null = null
let orgLoadedAt = 0
function loadOrg(): Promise<void> {
  // An answer that landed a moment ago is the answer: the second caller of the same
  // page load must not fetch it again just because the first one already finished.
  if (!orgInFlight && Date.now() - orgLoadedAt < 2000)
    return Promise.resolve()

  orgInFlight ??= api<{ sites: OrgTopologySite[] }>('/api/topology')
    .then((res) => {
      org.value = res.sites
      orgLoadedAt = Date.now()
    })
    .finally(() => { orgInFlight = null })

  return orgInFlight
}

// --- read this site now (next hops, outbound path, LLDP) ---
const siteRefreshing = ref(false)
const canRefreshSite = computed(() => auth.can('tests'))
async function refreshSite() {
  const id = selectedSiteId.value
  if (!id || siteRefreshing.value)
    return
  siteRefreshing.value = true
  try {
    const r = await api<{ devices: { name: string, role: string | null, next_hops?: boolean, lldp: boolean | null }[], skipped: number }>(`/api/sites/${id}/topology/refresh`, { method: 'POST', timeout: 90000 })
    const silent = r.devices.filter(d => d.next_hops === false || d.lldp === false).map(d => d.name)
    await loadTopology(true)
    if (silent.length)
      useNotify().error(`No fresh reading from ${silent.join(', ')}. The last stored reading is still shown.`)
    else
      useNotify().success(`Read ${r.devices.length} device${r.devices.length === 1 ? '' : 's'} just now. Circuit state follows within a minute.`)
  }
  catch (e: any) { useNotify().error(e?.data?.message ?? 'The refresh did not finish. The last stored reading is still shown.') }
  finally { siteRefreshing.value = false }
}

// --- interface-alarm NOC actions (from the switch panel) ---
const alertBusy = ref<number | null>(null)
const clearDialog = ref<{ open: boolean, alertId: number | null, note: string }>({ open: false, alertId: null, note: '' })

async function ackInterfaceAlert(alertId: number) {
  alertBusy.value = alertId
  try {
    await api(`/api/interface-alerts/${alertId}/acknowledge`, { method: 'POST' })
    await loadTopology(true)
  }
  finally { alertBusy.value = null }
}
function openClear(alertId: number) {
  clearDialog.value = { open: true, alertId, note: '' }
}
async function submitClear() {
  const id = clearDialog.value.alertId
  if (!id)
    return
  alertBusy.value = id
  try {
    await api(`/api/interface-alerts/${id}/clear`, { method: 'POST', body: { note: clearDialog.value.note || null } })
    clearDialog.value.open = false
    await loadTopology(true)
  }
  finally { alertBusy.value = null }
}
async function muteInterface(interfaceId: number) {
  alertBusy.value = interfaceId
  try {
    await api(`/api/interfaces/${interfaceId}/suppress`, { method: 'POST' })
    await loadTopology(true)
  }
  finally { alertBusy.value = null }
}

function openSite(id: number) {
  selectedSiteId.value = id
  mode.value = 'site'
}

// One watcher for both refs: opening a site from the org view changes mode AND
// selectedSiteId in the same tick, and two watchers meant two concurrent loads
// of the same map racing each other.
watch([selectedSiteId, mode], ([, m]) => {
  if (m === 'org') {
    loadOrg()

    return
  }
  fitPending = true
  loadTopology()
})

// The page behind a full-window map must not add its own scrollbar.
onMounted(() => document.documentElement.classList.add('topo-open'))

watch([layout, stage], () => {
  if (fitPending && layout.value.nodes.length && stageRef.value) {
    fitPending = false

    // Try a few tier widths and keep the one that lets the map draw largest.
    const f = freeArea()
    let best = 1280
    let bestZoom = 0
    for (const cand of [1280, 1700, 2200, 2800, 3600]) {
      const l = buildLayout(cand)
      const z = Math.min(f.w / l.w, f.h / l.h)
      if (z > bestZoom + 0.01) {
        bestZoom = z
        best = cand
      }
    }
    maxRowW.value = best
    nextTick(fitView)
  }
})
watch(stageRef, (el) => {
  stageObserver?.disconnect()
  if (!el)
    return
  stageObserver = new ResizeObserver(() => {
    stage.value = { w: el.clientWidth, h: el.clientHeight }
  })
  stageObserver.observe(el)
  stage.value = { w: el.clientWidth, h: el.clientHeight }
})

// ---- organization view at scale (130+ sites): triage by exception ----
const orgSearch = ref('')
const orgFilter = ref<'impacted' | 'all' | 'healthy' | 'maintenance'>('impacted')
const orgStats = computed(() => {
  // "Impacted" means somebody has to do something. A site under an active maintenance
  // window does not qualify, and it is not healthy either — it is counted on its own.
  const maintenance = org.value.filter(s => s.state === 'maint').length
  const impacted = org.value.filter(s => s.state !== 'up' && s.state !== 'maint').length
  return { total: org.value.length, impacted, maintenance, healthy: org.value.length - impacted - maintenance }
})
// Default to showing everything when nothing is broken, else lead with exceptions.
watch(org, (list) => {
  orgFilter.value = list.some(s => s.state !== 'up' && s.state !== 'maint') ? 'impacted' : 'all'
}, { once: true })
const orgFiltered = computed(() => {
  const q = orgSearch.value.trim().toLowerCase()
  return org.value.filter((s) => {
    const byState = orgFilter.value === 'all'
      || (orgFilter.value === 'impacted' && s.state !== 'up' && s.state !== 'maint')
      || (orgFilter.value === 'healthy' && s.state === 'up')
      || (orgFilter.value === 'maintenance' && s.state === 'maint')
    const byText = !q || s.name.toLowerCase().includes(q) || (s.address ?? '').toLowerCase().includes(q)
    return byState && byText
  })
})

// Hub-and-spoke grouping: branches nested under the hub they home to, so 130+
// sites read as a few hub sections instead of a flat wall.
const hasHubs = computed(() => org.value.some(s => s.site_type === 'hub'))
const collapsedHubs = ref<Set<number>>(new Set())
function toggleHub(id: number) {
  const s = new Set(collapsedHubs.value)
  s.has(id) ? s.delete(id) : s.add(id)
  collapsedHubs.value = s
}
const orgGroups = computed(() => {
  const shown = new Set(orgFiltered.value.map(s => s.id))
  const hubs = org.value.filter(s => s.site_type === 'hub')
  const hubIds = new Set(hubs.map(h => h.id))

  // A branch can home to MULTIPLE hubs, so it appears under each of its hubs.
  const hubsOf = (s: OrgTopologySite) => {
    const ids = s.hub_site_ids && s.hub_site_ids.length ? s.hub_site_ids : (s.hub_site_id ? [s.hub_site_id] : [])
    return ids
  }

  const groups = hubs.map((hub) => {
    const branches = org.value.filter(s => s.site_type !== 'hub' && hubsOf(s).includes(hub.id))
    return {
      hub,
      branches: branches.filter(b => shown.has(b.id)),
      total: branches.length,
      impacted: [hub, ...branches].filter(m => m.state !== 'up' && m.state !== 'maint').length,
      maintenance: [hub, ...branches].filter(m => m.state === 'maint').length,
      hubShown: shown.has(hub.id),
    }
  }).filter(g => g.hubShown || g.branches.length > 0)

  const unassigned = org.value.filter(s => s.site_type !== 'hub' && ! hubsOf(s).some(id => hubIds.has(id)))
  return { groups, unassigned: unassigned.filter(u => shown.has(u.id)), unassignedTotal: unassigned.length }
})

let timer: ReturnType<typeof setInterval> | null = null
onMounted(async () => {
  reducedMotion.value = window.matchMedia('(prefers-reduced-motion: reduce)').matches
  measureTop()
  window.addEventListener('resize', measureTop)
  document.addEventListener('fullscreenchange', onFullscreenChange)
  window.addEventListener('keydown', onSlash)
  // Without a ?site= deep link the page lands on the org view, so start that fetch
  // alongside the site list instead of after it.
  if (!route.query.site)
    void loadOrg()
  await loadSites()

  const deepLinked = !!(Number(route.query.site) && sites.value.some(s => s.id === Number(route.query.site)))
  if (deepLinked) {
    // A direct link to a site (e.g. from an alarm popup) wins — open that map.
    await loadTopology()
  }
  else {
    // Default landing: Organization → Impacted Sites. If nothing is impacted,
    // drop into the HQ location's map instead of a wall of green.
    mode.value = 'org'
    await loadOrg()
    if (orgStats.value.impacted === 0) {
      const hq = sites.value.find(s => s.site_type === 'hub')
        ?? sites.value.find(s => /\bhq\b/i.test(s.name))
        ?? sites.value[0]
      if (hq) {
        selectedSiteId.value = hq.id
        mode.value = 'site'
        await loadTopology()
      }
    }
  }

  // Keep the topology live (node statuses / incidents update), but PRESERVE the
  // operator's selected node + its stats across refreshes — see loadTopology.
  timer = setInterval(() => { mode.value === 'org' ? loadOrg() : loadTopology(true) }, 30000)
})
onBeforeUnmount(() => {
  if (timer)
    clearInterval(timer)
  stageObserver?.disconnect()
  window.removeEventListener('resize', measureTop)
  document.removeEventListener('fullscreenchange', onFullscreenChange)
  window.removeEventListener('keydown', onSlash)
  document.documentElement.classList.remove('topo-open')
})
</script>

<template>
  <div
    ref="rootRef"
    class="topo nx-skin"
    :class="[`lod-${lod}`, `links-${linkMode}`, mode === 'site' ? 'topo--stage' : 'topo--org', { 'topo--norail': !railOpen }]"
    :style="{ top: `${stageTop}px` }"
  >
    <!-- Controls on their own row so nothing gets squeezed / overlaps -->
    <div class="topo-controls mb-4">
      <div class="topo-modetoggle">
        <button
          type="button"
          class="seg-btn"
          :class="{ active: mode === 'site' }"
          @click="mode = 'site'"
        >
          Location
        </button>
        <button
          type="button"
          class="seg-btn"
          :class="{ active: mode === 'org' }"
          @click="mode = 'org'"
        >
          Organization
        </button>
      </div>
      <!-- Bound to the site list itself, not a mapped copy. `:items="sites.map(...)"`
           handed VAutocomplete a new array on every re-render — and this page
           re-renders every 30s and on every node hover — so the menu could drop the
           click that picks a site, leaving the previous site's map on screen. -->
      <VAutocomplete
        :model-value="mode === 'site' ? selectedSiteId : null"
        @update:model-value="onFindPick"
        :items="findItems"
        item-title="name"
        item-value="id"
        density="compact"
        hide-details
        variant="outlined"
        auto-select-first
        prepend-inner-icon="ri-search-line"
        placeholder="Find a site or a device"
        aria-label="Find a site by name, number or address, or a device on this map"
        :custom-filter="siteMatches"
        :menu-props="{ maxHeight: 420 }"
        no-data-text="No site matches"
        class="topo-siteselect"
        @focus="selectSearchText"
      >
        <template #item="{ props: itemProps, item }">
          <VListItem
            v-bind="itemProps"
            :title="item.raw.name"
            :subtitle="item.raw.address ?? undefined"
            :prepend-icon="item.raw.node ? nodeTypeIcon(item.raw.node.type) : 'ri-map-pin-2-line'"
          >
            <template
              v-if="item.raw.node"
              #append
            >
              <span class="find-tag">On this map</span>
            </template>
          </VListItem>
        </template>
      </VAutocomplete>
    </div>


    <!-- SITE: the schematic on the left, the facts on the right -->
    <div v-if="mode === 'site'" class="topo-site">
    <!-- left: the site in three numbers -->
    <aside
      v-if="siteSummary && topo"
      class="topo-left"
    >
      <section class="tl-card">
        <header>
          <span>Site health</span>
          <span class="tl-live"><i />Live</span>
          <button
            v-if="canRefreshSite"
            type="button"
            class="tl-refresh"
            :disabled="siteRefreshing"
            title="Read this site now: SD-WAN next hops, outbound path per circuit, LLDP"
            @click="refreshSite"
          >
            <VIcon
              icon="ri-refresh-line"
              size="14"
              :class="{ 'tl-spin': siteRefreshing }"
            />{{ siteRefreshing ? 'Reading…' : 'Refresh' }}
          </button>
        </header>
        <div class="tl-big">
          <b :class="`is-${siteSummary.tone}`">{{ siteSummary.pct ?? '–' }}<small v-if="siteSummary.pct !== null">%</small></b>
          <div>
            <strong>{{ siteSummary.word }}</strong>
            <span>{{ siteSummary.good }} of {{ siteSummary.all }} circuits and devices up</span>
          </div>
        </div>
        <p class="tl-site">
          {{ topo.site.name }}<template v-if="topo.site.address">
            <br><span>{{ topo.site.address }}</span>
          </template>
        </p>
      </section>

      <section class="tl-card tl-rows">
        <div class="tl-row">
          <div class="tl-row__top">
            <span>Circuits</span>
            <b>{{ siteSummary.circuits.up }}<small> of {{ siteSummary.circuits.total }} up</small></b>
          </div>
          <div class="tl-bar">
            <i
              class="is-good"
              :style="{ width: seg(siteSummary.circuits.up, siteSummary.circuits.total) }"
            /><i
              class="is-warn"
              :style="{ width: seg(siteSummary.circuits.warn, siteSummary.circuits.total) }"
            /><i
              class="is-bad"
              :style="{ width: seg(siteSummary.circuits.down, siteSummary.circuits.total) }"
            /><i
              class="is-mute"
              :style="{ width: seg(siteSummary.circuits.unknown, siteSummary.circuits.total) }"
            />
          </div>
        </div>
        <div class="tl-row">
          <div class="tl-row__top">
            <span>Devices</span>
            <b>{{ siteSummary.devices.up }}<small> of {{ siteSummary.devices.total }} up</small></b>
          </div>
          <div class="tl-bar">
            <i
              class="is-good"
              :style="{ width: seg(siteSummary.devices.up, siteSummary.devices.total) }"
            /><i
              class="is-warn"
              :style="{ width: seg(siteSummary.devices.warn, siteSummary.devices.total) }"
            /><i
              class="is-bad"
              :style="{ width: seg(siteSummary.devices.down, siteSummary.devices.total) }"
            /><i
              class="is-mute"
              :style="{ width: seg(siteSummary.devices.unknown, siteSummary.devices.total) }"
            />
          </div>
        </div>
        <div
          v-if="siteSummary.paths"
          class="tl-row"
        >
          <div class="tl-row__top">
            <span>WAN tunnels</span>
            <b>{{ siteSummary.paths.total - siteSummary.paths.down }}<small> of {{ siteSummary.paths.total }} up</small></b>
          </div>
          <div class="tl-bar">
            <i
              class="is-good"
              :style="{ width: seg(siteSummary.paths.total - siteSummary.paths.down, siteSummary.paths.total) }"
            /><i
              class="is-bad"
              :style="{ width: seg(siteSummary.paths.down, siteSummary.paths.total) }"
            />
          </div>
          <div
            v-if="siteSummary.paths.where"
            class="tl-note"
          >
            {{ siteSummary.paths.where }}
          </div>
        </div>
        <div
          v-if="siteSummary.tunnels"
          class="tl-row"
        >
          <div class="tl-row__top">
            <span>Overlay tunnels</span>
            <b v-if="siteSummary.tunnels">{{ siteSummary.tunnels.total - siteSummary.tunnels.down }}<small> of {{ siteSummary.tunnels.total }} up</small></b>
            <b v-else><small>Not measured</small></b>
          </div>
          <div class="tl-bar">
            <template v-if="siteSummary.tunnels">
              <i
                class="is-good"
                :style="{ width: seg(siteSummary.tunnels.total - siteSummary.tunnels.down, siteSummary.tunnels.total) }"
              /><i
                class="is-bad"
                :style="{ width: seg(siteSummary.tunnels.down, siteSummary.tunnels.total) }"
              />
            </template>
          </div>
        </div>
      </section>

      <div
        v-if="linkMode === 'load'"
        class="topo-legend"
      >
        <span class="li">Link load</span>
        <span class="li"><span class="dt is-good" />Under 50%</span>
        <span class="li"><span class="dt is-l1" />50 to 69%</span>
        <span class="li"><span class="dt is-warn" />70 to 84%</span>
        <span class="li"><span class="dt is-bad" />85% and over</span>
        <span class="li"><span class="dt is-mute" />Not measured</span>
      </div>
      <div
        v-else
        class="topo-legend"
      >
        <span class="li"><span class="dt is-good" />Up</span>
        <span class="li"><span class="dt is-warn" />Degraded</span>
        <span class="li"><span class="dt is-bad" />Down</span>
        <span class="li"><span class="dt is-mute" />Not known</span>
        <span class="li"><span class="ln is-overlay" />SD-WAN overlay</span>
      </div>
    </aside>

    <div class="topo-canvas">
      <div
        ref="stageRef"
        class="canvas-holder"
      >
        <!-- one dock for every canvas control -->
        <div class="topo-dock">
          <button
            type="button"
            title="Zoom out"
            aria-label="Zoom out"
            @click="zoomBy(0.8)"
          >
            <VIcon
              icon="ri-subtract-line"
              size="18"
            />
          </button>
          <span class="topo-dock__pct">{{ Math.round(zoom * 100) }}%</span>
          <button
            type="button"
            title="Zoom in"
            aria-label="Zoom in"
            @click="zoomBy(1.25)"
          >
            <VIcon
              icon="ri-add-line"
              size="18"
            />
          </button>
          <button
            type="button"
            title="Fit the whole site on screen"
            aria-label="Fit the whole site on screen"
            @click="fitView"
          >
            <VIcon
              icon="ri-focus-3-line"
              size="18"
            />
          </button>
          <i />
          <button
            type="button"
            :class="{ 'is-on': collapseDense }"
            :title="collapseDense ? 'Large groups of access switches are folded. Click to show every switch.' : 'Fold large groups of access switches'"
            :aria-pressed="collapseDense"
            @click="collapseDense = !collapseDense"
          >
            <VIcon
              :icon="collapseDense ? 'ri-node-tree' : 'ri-stack-line'"
              size="18"
            />
          </button>
          <button
            type="button"
            :class="{ 'is-on': linkMode === 'load' }"
            :title="linkMode === 'load' ? 'Links are coloured by how full they are. Click to colour by state.' : 'Colour links by how full they are'"
            :aria-pressed="linkMode === 'load'"
            @click="linkMode = linkMode === 'load' ? 'health' : 'load'"
          >
            <VIcon
              icon="ri-speed-up-line"
              size="18"
            />
          </button>
          <button
            v-if="auth.canAct"
            type="button"
            :class="{ 'is-on': editLayout }"
            :title="editLayout ? 'Done arranging' : 'Arrange: drag devices into place. Saved for everyone.'"
            :aria-pressed="editLayout"
            @click="editLayout = !editLayout"
          >
            <VIcon
              :icon="editLayout ? 'ri-check-line' : 'ri-drag-move-2-line'"
              size="18"
            />
          </button>
          <button
            v-if="editLayout"
            type="button"
            class="is-danger"
            :disabled="savingLayout"
            title="Back to the automatic layout"
            aria-label="Back to the automatic layout"
            @click="resetLayout"
          >
            <VIcon
              icon="ri-restart-line"
              size="18"
            />
          </button>
          <i />
          <button
            type="button"
            :class="{ 'is-on': railOpen }"
            :title="railOpen ? 'Hide the details panel' : 'Show the details panel'"
            :aria-pressed="railOpen"
            @click="railOpen = !railOpen"
          >
            <VIcon
              icon="ri-layout-column-line"
              size="18"
            />
          </button>
          <button
            type="button"
            :title="isFullscreen ? 'Leave full screen' : 'Full screen'"
            :aria-label="isFullscreen ? 'Leave full screen' : 'Full screen'"
            @click="toggleFullscreen"
          >
            <VIcon
              :icon="isFullscreen ? 'ri-fullscreen-exit-line' : 'ri-fullscreen-line'"
              size="18"
            />
          </button>
        </div>
        <div
          v-if="editLayout"
          class="arrange-hint"
        >
          Arrange mode: drag devices into place. Saved for everyone when you let go.
        </div>
        <svg
          ref="svgRef"
          class="topo-svg"
          :class="{ grabbing: panning }"
          :viewBox="`0 0 ${stage.w} ${stage.h}`"
          role="img"
          aria-label="Network topology"
          @wheel.prevent="onWheel"
          @pointerdown="onPointerDown"
          @pointermove="onPointerMove"
          @pointerup="onPointerUp"
          @pointerleave="onPointerUp"
        >
          <defs>
            <!-- Marker glyphs (Remix icons) so down/warning badges are crisp vectors, not font/emoji glyphs. Paths carry no fill so the marker class drives colour. -->
            <symbol id="topo-x" viewBox="0 0 24 24"><path d="m12 10.587l4.95-4.95l1.414 1.414l-4.95 4.95l4.95 4.95l-1.415 1.414l-4.95-4.95l-4.949 4.95l-1.414-1.415l4.95-4.95l-4.95-4.95L7.05 5.638z" /></symbol>
            <symbol id="topo-warn" viewBox="0 0 24 24"><path d="m12.866 3l9.526 16.5a1 1 0 0 1-.866 1.5H2.474a1 1 0 0 1-.866-1.5L11.134 3a1 1 0 0 1 1.732 0m-8.66 16h15.588L12 5.5zM11 16h2v2h-2zm0-7h2v5h-2z" /></symbol>
          </defs>
          <g :transform="viewTransform">
            <!-- edges -->
            <g
              v-for="e in layout.edges"
              :key="`${e.from}-${e.to}`"
            class="edge"
            :class="[e.status, loadBand(e), { root: e.root, overlay: e.overlay, ha: e.ha, 'stp-blocked': e.stp_blocked, hl: edgeState(e) === 'hl', 'is-dim': edgeState(e) === 'dim' }]"
          >
            <path
              :id="e.wid"
              class="wire"
              :d="e.d"
            />
            <path
              class="wire-hit"
              :d="e.d"
              @mouseenter="onHoverMove($event, { edge: e })"
              @mousemove="onHoverMove($event, { edge: e })"
              @mouseleave="hoverCard = null"
            />
            <circle
              v-if="e.status === 'up' && !e.ha && !e.stp_blocked && !reducedMotion && edgeState(e) !== 'dim'"
              class="flow-dot"
              r="2.6"
            >
              <animateMotion
                :dur="e.overlay ? '2.8s' : '2.1s'"
                repeatCount="indefinite"
                rotate="auto"
              >
                <mpath :href="`#${e.wid}`" />
              </animateMotion>
            </circle>
            <text
              v-for="pt in e.portsAt"
              :key="`${pt.x}-${pt.y}`"
              class="eport"
              :x="pt.x"
              :y="pt.y"
            >{{ pt.text }}</text>
            <rect
              v-if="e.label"
              class="elabel-bg"
              :x="e.lx - e.tw / 2"
              :y="e.ly - 11"
              :width="e.tw"
              height="16"
              rx="5"
            />
            <text
              class="elabel"
              :x="e.lx"
              :y="e.ly + 1"
              text-anchor="middle"
            >{{ e.label }}</text>
            <g v-if="e.root">
              <rect
                class="rootbadge-bg"
                :x="e.lx - 39"
                :y="e.ly + 9"
                width="78"
                height="15"
                rx="4"
              />
              <text
                class="rootbadge-tx"
                :x="e.lx"
                :y="e.ly + 20"
                text-anchor="middle"
              >ROOT CAUSE</text>
            </g>
            <g v-if="e.stp_blocked">
              <rect
                class="stpbadge-bg"
                :x="e.lx - 26"
                :y="e.ly - 29"
                width="52"
                height="15"
                rx="4"
              />
              <text
                class="stpbadge-tx"
                :x="e.lx"
                :y="e.ly - 18"
                text-anchor="middle"
              >STP BLK</text>
            </g>
          </g>

          <!-- nodes -->
          <g
            v-for="n in layout.nodes"
            :key="n.id"
            :data-node-id="n.id"
            class="node"
            :class="[`st-${n.status}`, `t-${n.type}`, { 'is-dim': nodeDim(n.id), sel: n.id === selectedId, draggable: editLayout, 'is-maint': n.in_maintenance }]"
            :style="{ '--st': n.color }"
            tabindex="0"
            role="button"
            :aria-label="n.label"
            @mouseenter="hoveredId = n.id; onHoverMove($event, { node: n })"
            @mousemove="onHoverMove($event, { node: n })"
            @mouseleave="hoveredId = null; hoverCard = null"
            @focus="hoveredId = n.id"
            @blur="hoveredId = null"
            @click="selectNode(n.id)"
            @keydown.enter="selectedId = n.id"
          >
            <!-- Next-hop = a small logical gateway mark, NOT a device -->
            <template v-if="n.type === 'nexthop'">
              <rect
                class="hit"
                :x="n.x"
                :y="n.y + (NH - 44) / 2"
                :width="n.nw"
                height="44"
                rx="22"
              />
              <circle
                class="nh-ring"
                :cx="n.x + ORB_CX"
                :cy="n.y + NH / 2"
                r="9"
              />
              <circle
                class="ndot"
                :cx="n.x + ORB_CX"
                :cy="n.y + NH / 2"
                r="4"
              />
              <title>{{ n.label }} · {{ n.sub }}</title>
              <text
                class="nh-ip"
                :x="n.x + 56"
                :y="n.y + NH / 2 - 2"
              >{{ n.label }}</text>
              <text
                class="nh-if"
                :x="n.x + 56"
                :y="n.y + NH / 2 + 12"
              >{{ n.sub }}</text>
            </template>
            <template v-else>
            <rect
              class="hit"
              :x="n.x"
              :y="n.y + 8"
              :width="n.nw"
              :height="NH - 16"
              :rx="(NH - 16) / 2"
            />
            <!-- soft halo: breathes when the device is down -->
            <circle
              class="halo"
              :cx="n.x + ORB_CX"
              :cy="n.y + NH / 2"
              :r="ORB_R + 12"
            />
            <!-- busiest port as a ring around the marker, only when measured -->
            <g
              v-if="n.stats"
              class="nutil"
            >
              <circle
                class="nutil-track"
                :cx="n.x + ORB_CX"
                :cy="n.y + NH / 2"
                :r="ORB_R + 5"
              />
              <circle
                class="nutil-arc"
                :cx="n.x + ORB_CX"
                :cy="n.y + NH / 2"
                :r="ORB_R + 5"
                :stroke="metricColor(n.stats.util)"
                :stroke-dasharray="`${Math.max(1.5, Math.min(100, n.stats.util)) / 100 * 2 * Math.PI * (ORB_R + 5)} 999`"
                :transform="`rotate(-90 ${n.x + ORB_CX} ${n.y + NH / 2})`"
              />
            </g>
            <circle
              class="orb"
              :cx="n.x + ORB_CX"
              :cy="n.y + NH / 2"
              :r="ORB_R"
            />
            <g :transform="`translate(${n.x + ORB_CX - 11}, ${n.y + NH / 2 - 11}) scale(${22 / NODE_GLYPH_BOX})`">
              <path
                class="glyph"
                :d="nodeGlyphs[n.type]"
              />
            </g>
            <g v-if="n.status === 'down'">
              <circle
                class="nbadge"
                :cx="n.x + ORB_CX + 18"
                :cy="n.y + NH / 2 - 18"
                r="8"
              />
              <use
                href="#topo-x"
                class="node-x"
                :x="n.x + ORB_CX + 18 - 5"
                :y="n.y + NH / 2 - 18 - 5"
                width="10"
                height="10"
              />
            </g>
            <title>{{ n.label }} · {{ n.sub }}{{ n.serial ? ` · S/N ${n.serial}` : '' }}{{ n.in_maintenance ? ' · under maintenance' : '' }}</title>
            <!-- Says it in words on the node itself. The grey alone would be read as
                 "no data", which is a different and worse claim. -->
            <text
              v-if="n.in_maintenance"
              class="nmaint"
              :x="n.x + 74"
              :y="n.y + 12"
            >MAINTENANCE</text>
            <!-- Full hostname: the node is sized to fit it, no truncation. -->
            <text
              class="nname"
              :x="n.x + 74"
              :y="rowY(n, 'name')"
            >{{ n.label }}</text>
            <text
              class="nsub"
              :x="n.x + 74"
              :y="rowY(n, 'sub')"
            >{{ n.sub }}</text>
            <text
              v-if="n.serial"
              class="nser"
              :x="n.x + 74"
              :y="rowY(n, 'serial')"
            >S/N {{ n.serial }}</text>
            <text
              v-if="endpointSummary(n)"
              class="nendpoints"
              :x="n.x + 74"
              :y="rowY(n, 'endpoints')"
            >{{ endpointSummary(n) }}</text>
            <g v-if="tunnelDownSummary(n)">
              <use
                href="#topo-warn"
                class="ntunneldown-ico"
                :x="n.x + 74"
                :y="rowY(n, 'tunneldown') - 10"
                width="11"
                height="11"
              />
              <text
                class="ntunneldown"
                :x="n.x + 74 + 15"
                :y="rowY(n, 'tunneldown')"
              >{{ tunnelDownSummary(n) }}</text>
            </g>
            <g v-if="n.tunnels">
              <rect
                class="ntun-bg"
                :x="n.x + 74"
                :y="rowY(n, 'tunnels') - 12"
                :width="n.tunnels.length * 6.2 + 12"
                height="16"
                rx="5"
                :fill="n.status === 'up' ? 'var(--noc-good-soft)' : 'color-mix(in srgb, var(--noc-bad) 16%, transparent)'"
              />
              <text
                class="ntun"
                :x="n.x + 80"
                :y="rowY(n, 'tunnels')"
                :fill="n.color"
              >{{ n.tunnels }}</text>
            </g>
            </template>
            </g>
          </g>
        </svg>
        <div class="topo-corner">
          <svg
            v-if="showMini"
            class="topo-mini"
            :width="mini.w"
            :height="mini.h"
            role="img"
            aria-label="Map overview. Click to move the view."
            @click="miniJump"
          >
            <g :transform="`translate(${mini.ox} ${mini.oy}) scale(${mini.k})`">
              <rect
                v-for="n in layout.nodes"
                :key="n.id"
                :x="n.x"
                :y="n.y"
                :width="n.nw"
                :height="NH"
                rx="14"
                :fill="n.color"
              />
              <rect
                class="topo-mini__view"
                :x="mini.view.x"
                :y="mini.view.y"
                :width="mini.view.w"
                :height="mini.view.h"
                :stroke-width="1.5 / mini.k"
                :rx="6 / mini.k"
              />
            </g>
          </svg>
        </div>
      </div>

      <!-- hover card: node health or link load/loss, follows the cursor -->
      <div v-if="hoverCard" class="topo-hc" :style="hoverCardStyle">
        <template v-if="hoverCard.node">
          <div class="topo-hc__t"><span class="topo-hc__dot" :style="{ background: statusColor(hoverCard.node.status) }" />{{ hoverCard.node.label }}</div>
          <div class="topo-hc__s">{{ hoverCard.node.role || hoverCard.node.sub }}</div>
          <!-- A next-hop is one link. It reports THAT port's load and counters; the
               device-wide roll-up below belongs to switches and appliances. -->
          <template v-if="hoverCard.node.link">
            <template v-if="hoverCard.node.link.measured">
              <div class="topo-hc__row">
                <span>Link load in</span><b>{{ formatBps(hoverCard.node.link.in_bps) }}</b>
              </div>
              <div class="topo-hc__row">
                <span>Link load out</span><b>{{ formatBps(hoverCard.node.link.out_bps) }}</b>
              </div>
              <div class="topo-hc__row">
                <span>Utilisation</span><b>{{ hoverCard.node.link.in_util_pct }}% in · {{ hoverCard.node.link.out_util_pct }}% out</b>
              </div>
              <div class="topo-hc__bar">
                <i :style="{ width: `${Math.min(100, Math.max(hoverCard.node.link.in_util_pct ?? 0, hoverCard.node.link.out_util_pct ?? 0))}%`, background: metricColor(Math.max(hoverCard.node.link.in_util_pct ?? 0, hoverCard.node.link.out_util_pct ?? 0)) }" />
              </div>
              <div class="topo-hc__row">
                <span>Errors Δ</span><b :class="{ bad: (hoverCard.node.link.errors ?? 0) > 0 }">{{ hoverCard.node.link.errors }}</b>
              </div>
              <div class="topo-hc__row">
                <span>Discards Δ</span><b :class="{ warnv: (hoverCard.node.link.discards ?? 0) > 0 }">{{ hoverCard.node.link.discards }}</b>
              </div>
              <div class="topo-hc__foot">
                {{ hoverCard.node.link.if_name }}<template v-if="hoverCard.node.link.as_of"> · {{ formatDateTime(hoverCard.node.link.as_of) }}</template>
              </div>
            </template>
            <!-- Zeros would read as a quiet link. This is the absence of a reading. -->
            <div v-else class="topo-hc__unknown">
              <VIcon icon="ri-question-line" size="12" />
              <span>No load measured — {{ hoverCard.node.link.why }}</span>
            </div>
          </template>
          <template v-else-if="hoverCard.node.stats">
            <div class="topo-hc__row"><span>Busiest link</span><b>{{ hoverCard.node.stats.util }}%</b></div>
            <div class="topo-hc__bar"><i :style="{ width: `${hoverCard.node.stats.util}%`, background: metricColor(hoverCard.node.stats.util) }" /></div>
            <div class="topo-hc__row"><span>Errors Δ</span><b :class="{ bad: hoverCard.node.stats.errors > 0 }">{{ hoverCard.node.stats.errors }}</b></div>
            <div class="topo-hc__row"><span>Discards Δ</span><b :class="{ warnv: hoverCard.node.stats.discards > 0 }">{{ hoverCard.node.stats.discards }}</b></div>
            <div class="topo-hc__row"><span>Ports up</span><b>{{ hoverCard.node.stats.ports - hoverCard.node.stats.ports_down }}/{{ hoverCard.node.stats.ports }}</b></div>
          </template>
          <div v-else-if="hoverCard.node.type === 'cluster'" class="topo-hc__s">{{ hoverCard.node.count }} access switches · click to open</div>
          <div v-else class="topo-hc__s">No SNMP interface data</div>
        </template>
        <template v-else-if="hoverCard.edge">
          <div class="topo-hc__t"><span class="topo-hc__dot" :style="{ background: statusColor(hoverCard.edge.status) }" />{{ edgeKind(hoverCard.edge) }}</div>
          <div class="topo-hc__s">{{ nodeLabelOf(hoverCard.edge.from) }} &#8644; {{ nodeLabelOf(hoverCard.edge.to) }}</div>
          <div class="topo-hc__row"><span>Status</span><b>{{ statusLabel[hoverCard.edge.status] }}</b></div>
          <template v-if="hoverCard.edge.loss_pct != null">
            <div class="topo-hc__row"><span>Packet loss</span><b :class="{ bad: hoverCard.edge.loss_pct > 1 }">{{ hoverCard.edge.loss_pct.toFixed(1) }}%</b></div>
          </template>
          <template v-else-if="hoverCard.edge.link">
            <template v-if="hoverCard.edge.link.measured">
              <div class="topo-hc__row"><span>Line rate</span><b>{{ speedLabel(hoverCard.edge.link.speed_bps) || 'Not known' }}</b></div>
              <div class="topo-hc__row"><span>In</span><b>{{ formatBps(hoverCard.edge.link.in_bps) }} · {{ hoverCard.edge.link.in_util_pct }}%</b></div>
              <div class="topo-hc__row"><span>Out</span><b>{{ formatBps(hoverCard.edge.link.out_bps) }} · {{ hoverCard.edge.link.out_util_pct }}%</b></div>
              <div class="topo-hc__bar"><i :style="{ width: `${Math.min(100, linkUtil(hoverCard.edge) ?? 0)}%`, background: metricColor(linkUtil(hoverCard.edge)) }" /></div>
              <div class="topo-hc__row"><span>Errors since last poll</span><b :class="{ bad: (hoverCard.edge.link.errors ?? 0) > 0 }">{{ hoverCard.edge.link.errors }}</b></div>
              <div class="topo-hc__row"><span>Discards since last poll</span><b :class="{ warnv: (hoverCard.edge.link.discards ?? 0) > 0 }">{{ hoverCard.edge.link.discards }}</b></div>
              <div class="topo-hc__foot">
                Read from {{ hoverCard.edge.link.if_name }}<template v-if="hoverCard.edge.link.as_of"> · {{ formatDateTime(hoverCard.edge.link.as_of) }}</template>
              </div>
            </template>
            <div v-else class="topo-hc__unknown">
              <VIcon icon="ri-question-line" size="12" />
              <span>No load measured: {{ hoverCard.edge.link.why }}</span>
            </div>
          </template>
        </template>
      </div>
    </div>
    <aside
      v-show="railOpen"
      class="topo-rail"
    >
    <!-- Root-cause banner -->
    <VAlert
      v-if="topo?.incident.active"
      type="error"
      variant="tonal"
      class="topo-rail__incident"
      border="start"
    >
      <div class="d-flex align-center justify-space-between flex-wrap ga-3">
        <div>
          <div class="font-weight-medium">
            {{ topo.incident.summary }}
          </div>
          <div class="text-body-2 text-medium-emphasis">
            Root cause: <strong>{{ topo.incident.root_label }}</strong>
            <span v-if="topo.incident.symptoms.length">· symptoms: {{ topo.incident.symptoms.join(' · ') }}</span>
          </div>
          <!-- Per-layer readout: is it the circuit, the next-hop, or the tunnels? -->
          <div v-if="topo.incident.layers" class="topo-layers mt-2">
            <span class="topo-layer" :class="`ls-${topo.incident.layers.circuit.state}`">
              <VIcon :icon="topo.incident.layers.circuit.state === 'up' ? 'ri-checkbox-circle-fill' : 'ri-close-circle-fill'" size="13" />
              Circuit — {{ topo.incident.layers.circuit.label }}
            </span>
            <span class="topo-layer" :class="`ls-${topo.incident.layers.next_hop.state}`">
              <VIcon :icon="topo.incident.layers.next_hop.state === 'unknown' ? 'ri-question-fill' : (topo.incident.layers.next_hop.state === 'up' ? 'ri-checkbox-circle-fill' : 'ri-close-circle-fill')" size="13" />
              Next-hop — {{ topo.incident.layers.next_hop.label }}
            </span>
            <span class="topo-layer" :class="`ls-${topo.incident.layers.tunnels.state}`">
              <VIcon :icon="topo.incident.layers.tunnels.state === 'unknown' ? 'ri-question-fill' : (topo.incident.layers.tunnels.state === 'up' ? 'ri-checkbox-circle-fill' : (topo.incident.layers.tunnels.state === 'degraded' ? 'ri-error-warning-fill' : 'ri-close-circle-fill'))" size="13" />
              Tunnels — {{ topo.incident.layers.tunnels.label }}
            </span>
            <span class="topo-layer" :class="topo.incident.layers.passing_traffic ? 'ls-up' : 'ls-down'">
              <VIcon :icon="topo.incident.layers.passing_traffic ? 'ri-checkbox-circle-fill' : 'ri-close-circle-fill'" size="13" />
              {{ topo.incident.layers.passing_traffic ? 'Still passing traffic' : 'Not passing traffic' }}
            </span>
          </div>
          <div
            v-if="topo.incident.action"
            class="text-body-2 mt-1 d-flex align-center ga-1"
          >
            <VIcon
              icon="ri-tools-line"
              size="15"
            />
            <span>{{ topo.incident.action }}</span>
          </div>
        </div>
        <div
          v-if="topo.incident.support_phone"
          class="call-isp d-flex align-center ga-2"
        >
          <VIcon
            icon="ri-phone-line"
            size="24"
          />
          <span>
            <span class="call-isp-label">Call ISP</span>
            <a
              :href="`tel:${topo.incident.support_phone}`"
              class="call-isp-num"
            >{{ topo.incident.support_phone }}</a>
          </span>
        </div>
      </div>
    </VAlert>
    <div v-if="selectedNode" class="topo-rail__node">
      <div>
        <VCard
          v-if="selectedNode"
          class="pa-4 h-100"
        >
          <!-- header: kind icon tile + name + live status -->
          <div class="d-flex align-center ga-3 mb-3">
            <div
              class="sn-icon"
              :style="{ '--sn-c': statusColor(selectedNode.status) }"
            >
              <VIcon
                :icon="nodeTypeIcon(selectedNode.type)"
                size="20"
              />
            </div>
            <div
              class="flex-grow-1"
              style="min-width: 0;"
            >
              <div class="text-subtitle-1 font-weight-bold text-truncate">
                {{ selectedNode.label }}
              </div>
              <div class="text-caption text-medium-emphasis text-truncate">
                {{ selectedNode.role }}
              </div>
            </div>
            <div class="d-flex flex-column align-end ga-1">
              <VChip
                size="small"
                :color="statusColorName(selectedNode.status)"
                variant="flat"
                label
              >
                {{ statusLabel[selectedNode.status] }}
              </VChip>
              <!-- The status above stays true. This says why nobody needs to be called. -->
              <VChip
                v-if="selectedNode.in_maintenance"
                size="x-small"
                color="secondary"
                variant="tonal"
                label
              >
                Under maintenance
              </VChip>
            </div>
          </div>

          <!-- One panel, three views: what it is, how it is running, its ports. -->
          <div
            v-if="insTabs.length > 1"
            class="ins-tabs"
            role="tablist"
          >
            <button
              v-for="t in insTabs"
              :key="t.key"
              type="button"
              role="tab"
              :aria-selected="insTab === t.key"
              :class="{ 'is-on': insTab === t.key }"
              @click="insTab = t.key"
            >
              {{ t.label }}
              <span
                v-if="t.badge"
                class="ins-badge"
                :class="t.tone"
              >{{ t.badge }}</span>
            </button>
          </div>

          <!-- traced uplink path (click-to-trace lights it on the graph) -->
          <div v-show="insTab === 'overview'" v-if="tracePathNodes.length > 1" class="sn-route">
            <div class="sn-route__head">
              <span class="sn-route__lbl">Path to internet</span>
              <span class="sn-route__sum" :class="`t-${routeSummary.tone}`">{{ routeSummary.text }}</span>
            </div>
            <ol class="sn-route__list">
              <li
                v-for="(hn, i) in tracePathNodes"
                :key="hn.id"
                class="sn-route__hop"
                :class="{
                  on: hn.id === selectedId,
                  hot: hn.util != null && hn.util === routeBottleneck && (routeBottleneck ?? 0) >= 75,
                  down: hn.status === 'down',
                  last: i === tracePathNodes.length - 1,
                }"
              >
                <button type="button" class="sn-route__btn" @click="selectedId = hn.id">
                  <span class="sn-route__rail"><span class="sn-route__dot" :style="{ background: statusColor(hn.status) }" /></span>
                  <span class="sn-route__body">
                    <span class="sn-route__top">
                      <span class="sn-route__role">{{ hopRole(hn) }}</span>
                      <span class="sn-route__name">{{ hn.label }}</span>
                    </span>
                    <span v-if="hn.util != null" class="sn-route__util">
                      <span class="sn-route__bar"><i :style="{ width: `${hn.util}%`, background: metricColor(hn.util) }" /></span>
                      <span class="sn-route__pct">{{ hn.util }}%</span>
                    </span>
                  </span>
                </button>
              </li>
            </ol>
          </div>

          <!-- cluster: member switches (collapsed access fan) -->
          <div v-show="insTab === 'overview'" v-if="selectedNode.type === 'cluster' && selectedNode.members" class="sn-cluster">
            <div class="sn-cluster__head">
              <span class="sn-cluster__lbl">{{ selectedNode.members.length }} access switches</span>
              <button type="button" class="sn-cluster__expand" @click="expandCluster(selectedNode.id)">Expand in map</button>
            </div>
            <div class="sn-cluster__list">
              <button
                v-for="m in selectedNode.members"
                :key="m.id"
                type="button"
                class="sn-cluster__item"
                @click="expandCluster(selectedNode!.id, m.id)"
              >
                <span class="sn-path__dot" :style="{ background: statusColor(m.status) }" />
                <span class="sn-cluster__name">{{ m.label }}</span>
                <span v-if="m.util != null" class="sn-cluster__util">
                  <span class="sn-path__util-bar"><span class="sn-path__util-fill" :style="{ width: `${m.util}%`, background: metricColor(m.util) }" /></span>
                  <span class="sn-path__util-pct">{{ m.util }}%</span>
                </span>
              </button>
            </div>
          </div>

          <!-- meta rows -->
          <div v-show="insTab === 'overview'" v-if="selectedNode.type !== 'cluster'" class="sn-meta">
            <div class="sn-meta-row">
              <VIcon
                icon="ri-global-line"
                size="15"
                class="text-disabled"
              />
              <span class="lbl">Address</span>
              <span class="val mono">{{ selectedNode.ip ?? '—' }}</span>
            </div>
            <div class="sn-meta-row">
              <VIcon
                icon="ri-cpu-line"
                size="15"
                class="text-disabled"
              />
              <span class="lbl">Model</span>
              <span class="val">{{ selectedNode.model ?? '—' }}</span>
            </div>
            <div
              v-if="selectedNode.serial"
              class="sn-meta-row"
            >
              <VIcon
                icon="ri-barcode-line"
                size="15"
                class="text-disabled"
              />
              <span class="lbl">Serial</span>
              <span class="val mono">{{ selectedNode.serial }}</span>
            </div>
            <div
              v-if="selectedNode.cleared_note"
              class="sn-meta-row"
            >
              <VIcon
                icon="ri-eye-off-line"
                size="15"
                class="text-disabled"
              />
              <span class="lbl">Cleared</span>
              <span class="val">{{ selectedNode.cleared_note }}</span>
            </div>
            <div
              v-if="selectedNode.lec_name"
              class="sn-meta-row"
            >
              <VIcon
                icon="ri-building-line"
                size="15"
                class="text-disabled"
              />
              <span class="lbl">LEC</span>
              <span class="val">{{ selectedNode.lec_name }}</span>
            </div>
            <div
              v-if="selectedNode.lec_circuit_id"
              class="sn-meta-row"
            >
              <VIcon
                icon="ri-links-line"
                size="15"
                class="text-disabled"
              />
              <span class="lbl">LEC circuit</span>
              <span class="val mono">{{ selectedNode.lec_circuit_id }}</span>
            </div>
            <div
              v-if="selectedNode.tunnels"
              class="sn-meta-row"
            >
              <VIcon
                icon="ri-links-line"
                size="15"
                class="text-disabled"
              />
              <span class="lbl">Tunnels</span>
              <span class="val">{{ selectedNode.tunnels }}</span>
            </div>
          </div>

          <!-- health as metric bars -->
          <div v-show="insTab === 'health'"
            v-if="selectedNode.health"
            class="sn-health mt-3"
          >
            <!-- SNMP health freezes at the last reading when a device goes quiet. A
                 9% CPU bar beside "unreachable" reads as a healthy appliance. -->
            <div
              v-if="selectedNode.health.measured === false"
              class="sn-unmeasured mb-2"
            >
              <VIcon
                icon="ri-question-line"
                size="13"
              />
              {{ selectedNode.health.why ?? 'not measured' }}{{ selectedNode.health.as_of ? ` · ${formatDateTime(selectedNode.health.as_of)}` : '' }}
            </div>
            <div
              v-if="selectedNode.health.cpu_pct != null"
              class="sn-metric"
            >
              <div class="sn-metric-top">
                <span>CPU</span><span class="mono">{{ Math.round(selectedNode.health.cpu_pct) }}%</span>
              </div>
              <div class="sn-bar">
                <div
                  class="sn-bar-fill"
                  :style="{ width: `${Math.min(100, selectedNode.health.cpu_pct)}%`, background: selectedNode.health.measured === false ? 'rgba(var(--v-theme-on-surface), .25)' : metricColor(selectedNode.health.cpu_pct) }"
                />
              </div>
            </div>
            <div
              v-if="selectedNode.health.mem_pct != null"
              class="sn-metric"
            >
              <div class="sn-metric-top">
                <span>RAM<span
                  v-if="selectedNode.type === 'edge' && selectedNode.health.mem_pct >= 75"
                  class="sn-metric-note"
                > · normal on EdgeConnect</span></span><span class="mono">{{ Math.round(selectedNode.health.mem_pct) }}%</span>
              </div>
              <div class="sn-bar">
                <!-- EdgeConnect (Silver Peak) reserves nearly all RAM by design —
                     don't paint its high memory red like a switch. -->
                <div
                  class="sn-bar-fill"
                  :style="{ width: `${Math.min(100, selectedNode.health.mem_pct)}%`, background: selectedNode.health.measured === false ? 'rgba(var(--v-theme-on-surface), .25)' : (selectedNode.type === 'edge' ? 'var(--noc-good)' : metricColor(selectedNode.health.mem_pct)) }"
                />
              </div>
            </div>
            <div class="d-flex ga-4 mt-2">
              <span
                v-if="selectedNode.health.temperature_c != null"
                class="sn-stat"
                :class="{ 'text-error': selectedNode.health.temperature_c >= 70 }"
              >
                <VIcon
                  icon="ri-temp-hot-line"
                  size="14"
                />{{ Math.round(selectedNode.health.temperature_c) }}°C
              </span>
              <span
                v-if="selectedNode.health.uptime_seconds != null"
                class="sn-stat"
              >
                <VIcon
                  icon="ri-time-line"
                  size="14"
                />{{ formatUptime(selectedNode.health.uptime_seconds) }}
              </span>
            </div>
          </div>

          <!-- SD-WAN overlay tunnels, grouped by hub — each hub up unless any of
               its tunnels is down. -->
          <div v-show="insTab === 'health'"
            v-if="selectedNode.tunnel_hubs && selectedNode.tunnel_hubs.length"
            class="ha-box mt-3"
          >
            <!-- Per-WAN tunnels: which circuit still carries tunnels to the hubs. -->
            <template v-if="selectedNode.wan_paths">
              <div class="text-caption text-medium-emphasis text-uppercase font-weight-medium mb-2">
                WAN tunnels by circuit
              </div>
              <div
                v-for="w in selectedNode.wan_paths.by_wan"
                :key="w.wan"
                class="d-flex align-center ga-2 mb-1 text-body-2"
              >
                <VIcon
                  :icon="w.down > 0 ? 'ri-error-warning-line' : 'ri-checkbox-circle-line'"
                  size="16"
                  :color="w.down > 0 ? 'error' : 'success'"
                />
                <span>{{ w.wan }}</span>
                <VSpacer />
                <span :class="w.down > 0 ? 'text-error' : 'text-medium-emphasis'">{{ w.down > 0 ? `${w.down} of ${w.total} down` : `${w.total} up` }}</span>
              </div>
              <div class="text-caption text-medium-emphasis mb-3">
                As the appliance reported at {{ new Date(selectedNode.wan_paths.as_of).toLocaleTimeString() }}. The overlay tunnels below stay up while one circuit still carries them.
              </div>
            </template>
            <div class="text-caption text-medium-emphasis text-uppercase font-weight-medium mb-2">
              Overlay tunnels by hub
            </div>

            <!-- SNMP says tunnels are down but the SSH per-hub table is stale-all-up.
                 Warn so the green grid below isn't read as "everything's fine". -->
            <VAlert
              v-if="selectedNode.tunnels_stale"
              type="warning"
              variant="tonal"
              density="compact"
              class="mb-2 text-caption"
              icon="ri-error-warning-line"
            >
              <strong>Tunnels down</strong> — the appliance reports it, but not which
              ones. The per-hub detail below is from the last SSH poll and may lag.
            </VAlert>

            <!-- Hub appliance: many destinations → roll up to a count + list only
                 the ones that are down. -->
            <template v-if="tunnelHubView.aggregate">
              <div class="sn-hub-row">
                <VIcon
                  :icon="tunnelHubView.downCount > 0 ? 'ri-error-warning-line' : (selectedNode.tunnels_stale ? 'ri-time-line' : 'ri-checkbox-circle-line')"
                  size="15"
                  :color="tunnelHubView.downCount > 0 ? 'error' : (selectedNode.tunnels_stale ? 'grey' : 'success')"
                />
                <span>{{ tunnelHubView.total }} destinations</span>
                <VChip
                  size="x-small"
                  :color="tunnelHubView.downCount > 0 ? 'error' : (selectedNode.tunnels_stale ? 'grey' : 'success')"
                  variant="tonal"
                  class="ms-auto"
                >
                  {{ tunnelHubView.downCount > 0
                    ? `${tunnelHubView.downCount} with tunnels down`
                    : (selectedNode.tunnels_stale ? 'all up · pending refresh' : 'all up') }}
                </VChip>
              </div>
              <div
                v-for="h in tunnelHubView.down"
                :key="h.hub"
                class="sn-hub-row"
              >
                <VIcon
                  icon="ri-error-warning-line"
                  size="15"
                  color="error"
                />
                <span class="sn-hub-name">{{ h.hub }}</span>
                <VChip
                  size="x-small"
                  color="error"
                  variant="tonal"
                  class="ms-auto"
                >
                  {{ h.down }}/{{ h.total }} down
                </VChip>
              </div>
            </template>

            <!-- Branch: a handful of hubs → list each. -->
            <template v-else>
              <div
                v-for="h in tunnelHubView.hubs"
                :key="h.hub"
                class="sn-hub-row"
              >
                <VIcon
                  :icon="h.down > 0 ? 'ri-error-warning-line' : (h.measured === false ? 'ri-question-line' : (selectedNode.tunnels_stale ? 'ri-time-line' : 'ri-cloud-line'))"
                  size="15"
                  :color="h.down > 0 ? 'error' : ((h.measured === false || selectedNode.tunnels_stale) ? 'grey' : 'success')"
                />
                <span class="sn-hub-name">{{ h.hub }}</span>
                <!-- An appliance that will not answer cannot refresh this table. Its
                     rows are last-known, so they are never shown as "N up". -->
                <VChip
                  size="x-small"
                  :color="h.down > 0 ? 'error' : ((h.measured === false || selectedNode.tunnels_stale) ? 'grey' : 'success')"
                  variant="tonal"
                  class="ms-auto"
                >
                  {{ h.down > 0
                    ? `${h.down}/${h.total} down`
                    : (h.measured === false
                      ? `${h.total} not measured`
                      : (selectedNode.tunnels_stale ? `${h.total} up · pending` : `${h.total} up`)) }}
                </VChip>
              </div>
            </template>
          </div>

          <!-- HA pair members + redundancy state -->
          <div v-show="insTab === 'overview'"
            v-if="selectedNode.ha && selectedNode.ha_members"
            class="ha-box mt-3"
          >
            <div class="text-caption text-medium-emphasis text-uppercase font-weight-medium mb-1">
              HA pair
            </div>
            <div
              v-for="m in selectedNode.ha_members"
              :key="m.name"
              class="d-flex align-center ga-2 mono"
            >
              <span
                class="ha-dot"
                :class="m.status === 'up' ? 'up' : 'down'"
              />
              <span>{{ m.name }}</span>
              <span
                v-if="m.role"
                class="text-caption text-medium-emphasis"
              >· {{ m.role }}</span>
            </div>
          </div>

          <!-- Interface-down alarms on this switch: which ports are down and since
               when — the alarms that make the node degraded. -->
          <div v-show="insTab === 'ports'"
            v-if="selectedNode.alarmed_interfaces && selectedNode.alarmed_interfaces.length"
            class="lldp-box mt-3 alarm-box"
          >
            <div class="text-caption text-uppercase font-weight-medium mb-2 text-warning">
              Interface alarms ({{ selectedNode.alarmed_interfaces.length }})
            </div>
            <div
              v-for="a in selectedNode.alarmed_interfaces"
              :key="a.id"
              class="alarm-item"
            >
              <div class="d-flex align-center ga-2 flex-wrap">
                <VIcon
                  icon="ri-alert-line"
                  size="15"
                  color="warning"
                />
                <span class="mono font-weight-medium">{{ a.name }}</span>
                <span
                  v-if="a.ticket"
                  class="text-caption mono text-medium-emphasis"
                >#{{ a.ticket }}</span>
                <VChip
                  v-if="a.acknowledged"
                  size="x-small"
                  color="info"
                  variant="tonal"
                >
                  ack'd
                </VChip>
                <span class="text-caption text-medium-emphasis ms-auto">{{ a.since ? `down ${formatDateTime(a.since)}` : 'down' }}</span>
              </div>
              <div v-if="auth.canAct" class="d-flex ga-1 mt-1">
                <VBtn
                  v-if="a.alert_id && !a.acknowledged"
                  size="x-small"
                  variant="tonal"
                  :loading="alertBusy === a.alert_id"
                  @click="ackInterfaceAlert(a.alert_id)"
                >
                  Ack
                </VBtn>
                <VBtn
                  v-if="a.alert_id"
                  size="x-small"
                  variant="tonal"
                  color="success"
                  :loading="alertBusy === a.alert_id"
                  @click="openClear(a.alert_id)"
                >
                  Clear
                </VBtn>
                <VBtn
                  v-if="auth.isAdmin"
                  size="x-small"
                  variant="text"
                  :loading="alertBusy === a.id"
                  @click="muteInterface(a.id)"
                >
                  Mute
                </VBtn>
              </div>
            </div>
          </div>

          <!-- LLDP neighbours open in a dialog so the panel stays short even with a
               busy access switch (40+ endpoints). -->
          <VBtn v-show="insTab === 'ports'"
            v-if="selectedNode.lldp_endpoints && selectedNode.lldp_endpoints.length"
            class="mt-3"
            variant="tonal"
            size="small"
            block
            prepend-icon="ri-node-tree"
            @click="lldpDialog = true"
          >
            LLDP neighbors ({{ selectedNode.lldp_endpoints.length }})
          </VBtn>

          <VBtn
            v-if="selectedNode.device_id || selectedNode.circuit_id"
            class="mt-3"
            variant="tonal"
            size="small"
            @click="goToNode(selectedNode)"
          >
            {{ selectedNode.circuit_id ? 'Open circuit' : 'Open device' }} →
          </VBtn>
        </VCard>
      </div>

      <!-- Interface stats for a device node: CRC/errors + drops at a glance -->
      <div v-show="insTab === 'ports'"
        v-if="selectedNode.device_id"
        cols="12"
        md="7"
      >
        <VCard class="pa-4 h-100 d-flex flex-column">
          <div class="d-flex align-center justify-space-between mb-2 ga-2 flex-0-0">
            <span class="text-caption text-medium-emphasis text-uppercase font-weight-medium">
              Interface stats
            </span>
            <div class="d-flex align-center ga-2">
              <span class="text-caption text-medium-emphasis">
                <template v-if="ifPolledAt">deltas as of {{ formatDateTime(ifPolledAt) }}</template>
                <template v-else>errors / drops = deltas since last poll</template>
              </span>
              <VBtn
                icon="ri-refresh-line"
                size="x-small"
                variant="tonal"
                :loading="ifLoading"
                title="Refresh interface stats"
                @click="loadInterfaceStats(selectedId)"
              />
            </div>
          </div>

          <div
            v-if="ifLoading"
            class="text-body-2 text-medium-emphasis py-4"
          >
            Loading…
          </div>
          <div
            v-else-if="!ifStats.length"
            class="text-body-2 text-medium-emphasis py-4"
          >
            No SNMP interface data for this device.
          </div>
          <div
            v-else
            class="if-scroll"
          >
            <table class="if-table">
              <thead>
                <tr>
                  <th class="text-left">
                    Interface
                  </th>
                  <th>Status</th>
                  <th>Load</th>
                  <th title="Errors since the last poll, in / out">
                    Errors
                  </th>
                  <th title="Drops since the last poll, in / out">
                    Drops
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="i in ifStats"
                  :key="i.id"
                >
                  <td class="text-left mono text-truncate">
                    {{ i.if_name }}
                  </td>
                  <td>
                    <VIcon
                      v-if="i.status === 'down' && i.admin_status === 'up'"
                      icon="ri-close-circle-line"
                      size="16"
                      class="if-x"
                      aria-hidden="true"
                    />
                    <span
                      v-else
                      class="dot"
                      :class="i.status === 'up' ? 'dot-up' : 'dot-admin'"
                    />
                    {{ i.status === 'down' && i.admin_status === 'down' ? 'shut' : i.status }}
                  </td>
                  <td class="mono">
                    {{ ifUtil(i).toFixed(0) }}%
                  </td>
                  <td class="mono">
                    <span :class="{ bad: i.in_errors_delta > 0 }">{{ i.in_errors_delta }}</span>
                    <span class="if-sep">/</span>
                    <span :class="{ bad: i.out_errors_delta > 0 }">{{ i.out_errors_delta }}</span>
                  </td>
                  <td class="mono">
                    <span :class="{ warnv: i.in_discards_delta > 0 }">{{ i.in_discards_delta }}</span>
                    <span class="if-sep">/</span>
                    <span :class="{ warnv: i.out_discards_delta > 0 }">{{ i.out_discards_delta }}</span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </VCard>
      </div>
    </div>
    </aside>
    </div>

    <!-- ORG view — triage at scale: exceptions first, healthy on demand -->
    <template v-else>
      <header class="org-head">
        <div class="org-nums">
          <div class="org-num">
            <b>{{ orgStats.total }}</b>
            <span>Sites</span>
          </div>
          <div class="org-num">
            <b :class="{ 'is-bad': orgStats.impacted > 0 }">{{ orgStats.impacted }}</b>
            <span>Impacted</span>
          </div>
          <div
            v-if="orgStats.maintenance"
            class="org-num"
          >
            <b class="is-mute">{{ orgStats.maintenance }}</b>
            <span>In maintenance</span>
          </div>
          <div class="org-num">
            <b class="is-good">{{ orgStats.healthy }}</b>
            <span>Healthy</span>
          </div>
          <div
            v-if="orgStats.total"
            class="org-meter"
            aria-hidden="true"
          >
            <i
              class="is-good"
              :style="{ width: seg(orgStats.healthy, orgStats.total) }"
            /><i
              class="is-bad"
              :style="{ width: seg(orgStats.impacted, orgStats.total) }"
            /><i
              class="is-mute"
              :style="{ width: seg(orgStats.maintenance, orgStats.total) }"
            />
          </div>
        </div>
        <div class="org-tools">
          <label class="org-search">
            <VIcon
              icon="ri-search-line"
              size="18"
            />
            <input
              v-model="orgSearch"
              type="search"
              placeholder="Search a location"
              aria-label="Search a location"
            >
          </label>
          <div class="org-pills">
            <button
              type="button"
              :class="{ 'is-on': orgFilter === 'impacted' }"
              @click="orgFilter = 'impacted'"
            >
              Impacted
            </button>
            <button
              v-if="orgStats.maintenance"
              type="button"
              :class="{ 'is-on': orgFilter === 'maintenance' }"
              @click="orgFilter = 'maintenance'"
            >
              Maintenance
            </button>
            <button
              type="button"
              :class="{ 'is-on': orgFilter === 'healthy' }"
              @click="orgFilter = 'healthy'"
            >
              Healthy
            </button>
            <button
              type="button"
              :class="{ 'is-on': orgFilter === 'all' }"
              @click="orgFilter = 'all'"
            >
              All
            </button>
          </div>
        </div>
      </header>

      <div
        v-if="orgFiltered.length === 0"
        class="org-empty"
      >
        <VIcon
          icon="ri-shield-check-line"
          size="34"
        />
        <div>{{ orgFilter === 'impacted' ? 'All locations healthy — no active incidents.' : 'No locations match.' }}</div>
      </div>

      <!-- Flat grid when no hubs are modeled yet -->
      <div
        v-if="!hasHubs"
        class="org-grid"
      >
        <TopologySiteCard
          v-for="s in problemsFirst(orgFiltered)"
          :key="s.id"
          :site="s"
          :compact="s.state === 'up' && orgFilter !== 'healthy'"
          @open="openSite"
        />
      </div>

      <!-- Hub-and-spoke: branches grouped under their hub -->
      <template v-else>
        <div
          v-for="g in orgGroups.groups"
          :key="g.hub.id"
          class="mb-4"
        >
          <div
            class="hub-header"
            @click="toggleHub(g.hub.id)"
          >
            <VIcon :icon="collapsedHubs.has(g.hub.id) ? 'ri-arrow-right-s-line' : 'ri-arrow-down-s-line'" />
            <span
              class="hub-name"
              @click.stop="openSite(g.hub.id)"
            >{{ g.hub.name }}</span>
            <span class="hub-tag">Hub</span>
            <span
              class="hub-state"
              :class="`is-${g.hub.state}`"
            ><i />{{ g.hub.summary }}</span>
            <VSpacer />
            <span class="text-caption text-medium-emphasis">
              {{ g.total }} branches ·
              <span :class="{ 'hub-bad': g.impacted > 0 }">{{ g.impacted }} impacted</span><span v-if="g.maintenance"> · {{ g.maintenance }} in maintenance</span>
            </span>
          </div>
          <div
            v-if="!collapsedHubs.has(g.hub.id) && g.branches.length"
            class="org-grid mt-3"
          >
            <TopologySiteCard
              v-for="b in problemsFirst(g.branches)"
              :key="b.id"
              :site="b"
              :compact="b.state === 'up' && orgFilter !== 'healthy'"
              @open="openSite"
            />
          </div>
          <div
            v-else-if="!collapsedHubs.has(g.hub.id)"
            class="text-caption text-medium-emphasis mt-2 ms-9"
          >
            No branches match the current filter.
          </div>
        </div>

        <div v-if="orgGroups.unassigned.length">
          <div class="hub-header">
            <VIcon icon="ri-question-line" />
            <span class="hub-name">Unassigned</span>
            <VSpacer />
            <span class="text-caption text-medium-emphasis">{{ orgGroups.unassignedTotal }} sites</span>
          </div>
          <div class="org-grid mt-3">
            <TopologySiteCard
              v-for="u in problemsFirst(orgGroups.unassigned)"
              :key="u.id"
              :site="u"
              :compact="u.state === 'up' && orgFilter !== 'healthy'"
              @open="openSite"
            />
          </div>
        </div>
      </template>
    </template>

    <VDialog
      v-model="lldpDialog"
      max-width="560"
      scrollable
    >
      <VCard :title="`LLDP neighbors — ${selectedNode?.label ?? ''}`">
        <template #append>
          <VBtn icon="ri-close-line" variant="text" size="small" aria-label="Close" @click="lldpDialog = false" />
        </template>
        <VCardText style="max-height: 70vh;">
          <div
            v-for="g in endpointGroups"
            :key="g.type"
            class="lldp-group"
          >
            <div class="lldp-group-head" style="cursor: default;">
              <VIcon
                :icon="lldpIcon(g.type)"
                size="15"
                :class="`lldp-${g.type}`"
              />
              <span class="lldp-group-label">{{ g.label }}</span>
              <VChip
                size="x-small"
                variant="tonal"
                class="ms-auto"
              >
                {{ g.items.length }}
              </VChip>
            </div>
            <div
              v-for="(e, i) in g.items"
              :key="i"
              class="lldp-row"
            >
              <span
                class="mono lldp-port text-truncate"
                :title="e.port ?? ''"
              >{{ e.port ?? '—' }}</span>
              <span class="lldp-name text-truncate">
                {{ parseEndpoint(e).title }}
                <span
                  v-if="parseEndpoint(e).sub"
                  class="text-medium-emphasis"
                >· {{ parseEndpoint(e).sub }}</span>
              </span>
              <span
                v-if="e.ip"
                class="mono lldp-ip"
              >{{ e.ip }}</span>
            </div>
          </div>
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn @click="lldpDialog = false">
            Close
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <VDialog
      v-model="clearDialog.open" transition="slide-x-reverse-transition" content-class="nodus-drawer nodus-drawer--sm">
      <VCard title="Clear interface alarm">
        <template #append>
          <VBtn icon="ri-close-line" variant="text" size="small" aria-label="Close" @click="clearDialog.open = false" />
        </template>
        <VCardText>
          <p class="text-body-2 text-medium-emphasis mb-3">
            The alarm won't reopen until the port flaps (goes up, then down again).
          </p>
          <VTextarea
            v-model="clearDialog.note"
            label="Resolution note (optional)"
            rows="2"
            auto-grow
          />
          <div class="d-flex justify-end ga-2 mt-3">
            <VBtn
              variant="text"
              @click="clearDialog.open = false"
            >
              Cancel
            </VBtn>
            <VBtn
              color="success"
              :loading="alertBusy === clearDialog.alertId"
              @click="submitClear"
            >
              Clear alarm
            </VBtn>
          </div>
        </VCardText>
      </VCard>
    </VDialog>
  </div>
</template>

<style scoped>
.topo-controls {
  display: flex;
  align-items: center;
  gap: 12px;
  flex-wrap: wrap;
}
.topo-modetoggle {
  display: inline-flex;
  flex: 0 0 auto;
  border: 1px solid rgba(var(--v-theme-on-surface), 0.14);
  border-radius: 9px;
  overflow: hidden;
  background: rgba(var(--v-theme-surface), 0.6);
}
.seg-btn {
  appearance: none;
  background: transparent;
  border: 0;
  border-right: 1px solid rgba(var(--v-theme-on-surface), 0.14);
  padding: 8px 18px;
  font: inherit;
  font-size: 13px;
  font-weight: 550;
  line-height: 1;
  white-space: nowrap;
  min-width: 118px;
  cursor: pointer;
  color: rgba(var(--v-theme-on-surface), 0.65);
  transition: background .15s, color .15s;
}
.seg-btn:last-child { border-right: 0; }
.seg-btn:hover { background: rgba(var(--v-theme-on-surface), 0.05); color: rgba(var(--v-theme-on-surface), 0.85); }
.seg-btn.active {
  background: rgba(var(--v-theme-primary), 0.16);
  color: rgb(var(--v-theme-primary));
}
.seg-btn:focus-visible { outline: 2px solid rgb(var(--v-theme-primary)); outline-offset: -2px; }
.topo-siteselect { width: 260px; max-width: 100%; }

.topo-canvas {
  background-image: radial-gradient(rgba(var(--v-theme-on-surface), 0.05) 1.2px, transparent 1.2px);
  background-size: 22px 22px;
}
/* Bound the canvas on the HOLDER (scroll), not the SVG. The SVG keeps height:auto so
   its element aspect ratio matches its viewBox — the pan/zoom handlers map screen→world
   through rect.height, which is only correct when the viewBox fills the element. */
.canvas-holder { position: relative; padding: 8px; max-block-size: min(80vh, 860px); overflow: auto; }
.topo-svg { display: block; width: 100%; height: auto; touch-action: none; cursor: grab; }
.topo-svg.grabbing { cursor: grabbing; }
/* White packet with a green glow — reads as "flow" without being a second green. */
.flow-dot { fill: #ffffff; stroke: rgba(var(--v-theme-success), 0.9); stroke-width: 0.6; filter: drop-shadow(0 0 3px rgba(var(--v-theme-success), 0.9)); }
.zoom-ctl { position: absolute; top: 14px; right: 14px; z-index: 2; display: flex; flex-direction: column; gap: 6px; }
.node.draggable { cursor: move; }
.arrange-hint {
  position: absolute; top: 14px; left: 14px; z-index: 2;
  background: rgba(var(--v-theme-primary), 0.92); color: rgb(var(--v-theme-on-primary));
  padding: 5px 12px; border-radius: 8px; font-size: 12px; font-weight: 600;
  box-shadow: 0 2px 8px rgba(0,0,0,0.25);
}

/* Legend overlaid inside the graph (bottom-left). */
.topo-legend {
  position: absolute; left: 14px; bottom: 14px; z-index: 2;
  display: flex; flex-wrap: wrap; gap: 7px 16px; align-items: center;
  background: rgba(var(--v-theme-surface), 0.82); border: 1px solid rgba(var(--v-theme-on-surface), 0.1);
  border-radius: 10px; padding: 8px 14px; font-size: 11.5px; color: rgba(var(--v-theme-on-surface), 0.72);
  backdrop-filter: blur(8px); box-shadow: 0 6px 22px rgba(0, 0, 0, 0.28);
}
.topo-legend .li { display: flex; align-items: center; gap: 6px; }
.topo-legend .ln { width: 20px; height: 3px; border-radius: 2px; }
.topo-legend .dt { width: 8px; height: 8px; border-radius: 50%; }
.zoom-hint {
  position: absolute; bottom: 12px; left: 16px; font-size: 11px;
  color: rgba(var(--v-theme-on-surface), 0.5); pointer-events: none;
}

.node { cursor: pointer; transition: opacity .15s; }
.node.is-dim { opacity: .35; }
.node .card {
  fill: rgb(var(--v-theme-surface));
  stroke: rgba(var(--v-theme-on-surface), 0.12);
  stroke-width: 1;
  filter: drop-shadow(0 4px 12px rgba(0, 0, 0, .22));
  transition: stroke .15s, filter .15s;
}
.node:hover .card { stroke: rgba(var(--v-theme-on-surface), 0.28); }
.node.sel .card { stroke: rgb(var(--v-theme-primary)); stroke-width: 2; filter: drop-shadow(0 4px 16px rgba(var(--v-theme-primary), .22)); }
.node:focus-visible { outline: none; }
.node:focus-visible .card { stroke: rgb(var(--v-theme-primary)); stroke-width: 2; }
.nname { fill: rgb(var(--v-theme-on-surface)); font-weight: 640; font-size: 15.5px; }
.nsub { fill: rgba(var(--v-theme-on-surface), 0.6); font-size: 12.5px; font-family: ui-monospace, Menlo, monospace; }
.nmaint { fill: rgba(var(--v-theme-on-surface), 0.55); font-size: 8.5px; font-weight: 700; letter-spacing: .08em; font-family: ui-monospace, Menlo, monospace; }
.nser { fill: rgba(var(--v-theme-on-surface), 0.42); font-size: 11px; font-family: ui-monospace, Menlo, monospace; }
.nendpoints { fill: rgb(var(--v-theme-info)); font-size: 11px; font-weight: 600; }
.ntunneldown { fill: rgb(var(--v-theme-error)); font-size: 11px; font-weight: 700; }
.ntunneldown-ico { fill: rgb(var(--v-theme-error)); }
.node-x { fill: #fff; font-size: 8px; font-weight: 800; text-anchor: middle; dominant-baseline: central; pointer-events: none; }
.call-isp { color: rgb(var(--v-theme-error)); }
.call-isp-label { display: block; font-size: 11px; text-transform: uppercase; letter-spacing: .5px; opacity: .8; line-height: 1; }
.call-isp-num { font-size: 1.6rem; font-weight: 800; font-variant-numeric: tabular-nums; color: rgb(var(--v-theme-error)); text-decoration: none; line-height: 1.1; }
.call-isp-num:hover { text-decoration: underline; }
/* Next-hop pill: dashed + light so it reads as a logical gateway, not a device. */
.nh-pill {
  fill: rgba(var(--v-theme-surface), 0.7);
  stroke: rgba(var(--v-theme-on-surface), 0.3);
  stroke-width: 1;
  stroke-dasharray: 4 3;
}
.node.sel .nh-pill { stroke: rgb(var(--v-theme-primary)); stroke-dasharray: none; stroke-width: 2; }
.nh-ip { fill: rgb(var(--v-theme-on-surface)); font-size: 13px; font-weight: 600; font-family: ui-monospace, Menlo, monospace; }
.nh-if { fill: rgba(var(--v-theme-on-surface), 0.55); font-size: 11px; font-family: ui-monospace, Menlo, monospace; }
.ntun { font-size: 10.5px; font-family: ui-monospace, Menlo, monospace; font-weight: 600; }
/* Remix Icon paths are filled artwork, not strokes — see utils/nodeGlyphs.ts. */
.glyph { fill: rgb(var(--v-theme-on-surface)); stroke: none; opacity: .82; }

.edge .wire { fill: none; stroke: rgba(var(--v-theme-on-surface), 0.28); stroke-width: 2.4; transition: opacity .15s; }
.edge.up .wire { stroke: color-mix(in srgb, rgb(var(--v-theme-success)) 55%, rgba(var(--v-theme-on-surface), 0.3)); }
.edge.down .wire { stroke: rgb(var(--v-theme-error)); stroke-width: 2.6; stroke-dasharray: 7 6; }
/* Nothing probes the cable itself. With one end unreachable the link is not known
   to be up, so it is drawn as unknown — grey and dashed, never a green wire with a
   flowing dot. */
.edge.unknown .wire { stroke: rgba(var(--v-theme-on-surface), 0.3); stroke-dasharray: 3 6; }
.edge.unknown .elabel { fill: rgba(var(--v-theme-on-surface), 0.5); }
.edge.down.root .wire { stroke-width: 3.4; }
/* SD-WAN overlay = the encrypted tunnels riding to the hubs (the cloud fabric),
   not the ISP circuits themselves — a muted steel-blue reads as its own layer
   without the neon look, matching the graphite/green operator style. */
.edge.overlay .wire { stroke: #6E8CA8; stroke-dasharray: 4 6; opacity: .85; stroke-width: 2; }
.edge.overlay .elabel { fill: #7E97AF; font-weight: 600; }
/* A down overlay must still read red. This rule follows .edge.down at equal
   specificity, so without it the steel-blue overlay colour won and a tunnel
   outage drew as a healthy line. */
.edge.overlay.down .wire { stroke: rgb(var(--v-theme-error)); stroke-width: 2.6; opacity: 1; }
.edge.overlay.down .elabel { fill: rgb(var(--v-theme-error)); }
.edge.ha .wire { stroke: color-mix(in srgb, rgb(var(--v-theme-secondary)) 75%, rgba(var(--v-theme-on-surface), 0.3)); stroke-dasharray: 5 4; stroke-width: 2; }
.edge.ha .elabel { fill: rgb(var(--v-theme-secondary)); font-weight: 600; }
.edge.is-dim { opacity: .25; }
.edge.hl .wire { stroke-width: 3.6; }
.elabel { fill: rgba(var(--v-theme-on-surface), 0.6); font-size: 10.5px; font-family: ui-monospace, Menlo, monospace; }
.elabel-bg { fill: rgb(var(--v-theme-surface)); }
.edge.down .elabel { fill: rgb(var(--v-theme-error)); font-weight: 600; }
.rootbadge-bg { fill: rgb(var(--v-theme-error)); }
.rootbadge-tx { fill: #fff; font-size: 9.5px; font-weight: 700; letter-spacing: .06em; }
.stpbadge-bg { fill: rgb(var(--v-theme-warning)); }
.stpbadge-tx { fill: #1b1b1b; font-size: 10px; font-weight: 800; letter-spacing: .05em; }
.edge.stp-blocked .wire { stroke: rgb(var(--v-theme-warning)); stroke-dasharray: 7 4; stroke-width: 2.6; opacity: .9; }
.edge.stp-blocked .elabel { fill: rgb(var(--v-theme-warning)); font-weight: 700; }
@media (prefers-reduced-motion: no-preference) {
  .edge.down .wire { animation: topoflow 1s linear infinite; }
  @keyframes topoflow { to { stroke-dashoffset: -26; } }
}

.legend-item { display: flex; align-items: center; gap: 8px; font-size: 12.5px; color: rgba(var(--v-theme-on-surface), 0.6); }
.lg-line { width: 22px; height: 4px; border-radius: 2px; }
.lg-dot { width: 9px; height: 9px; border-radius: 50%; }
.detail-grid { display: grid; grid-template-columns: 84px 1fr; gap: 7px 12px; font-size: 12.5px; }
/* Selected-node panel */
.sn-icon { display: grid; place-items: center; width: 40px; height: 40px; border-radius: 10px; flex-shrink: 0;
  color: var(--sn-c); background: color-mix(in srgb, var(--sn-c) 14%, transparent);
  border: 1px solid color-mix(in srgb, var(--sn-c) 35%, transparent);
  box-shadow: 0 0 0 3px color-mix(in srgb, var(--sn-c) 10%, transparent); }
.sn-path { margin: 10px 0 4px; }
.sn-path__lbl { font-size: 10px; text-transform: uppercase; letter-spacing: .06em; color: rgba(var(--v-theme-on-surface), .5); font-weight: 600; margin-bottom: 6px; }
.sn-path__hops { display: flex; align-items: center; flex-wrap: wrap; gap: 2px; }
.sn-path__arr { color: rgba(var(--v-theme-on-surface), .35); }
.sn-path__hop { display: inline-flex; align-items: center; gap: 5px; font: inherit; font-size: 11.5px; cursor: pointer;
  background: rgba(var(--v-theme-on-surface), .05); border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 6px; padding: 3px 8px; color: rgb(var(--v-theme-on-surface)); white-space: nowrap; }
.sn-path__hop.on { border-color: rgb(var(--v-theme-primary)); background: rgba(var(--v-theme-primary), .12); }
.sn-path__hop:hover { border-color: rgba(var(--v-theme-primary), .5); }
.sn-path__dot { inline-size: 7px; block-size: 7px; border-radius: 50%; flex: none; }
.sn-path__util { display: inline-flex; align-items: center; gap: 4px; margin-inline-start: 2px; }
.sn-path__util-bar { inline-size: 30px; block-size: 4px; border-radius: 2px; background: rgba(var(--v-theme-on-surface), .12); overflow: hidden; }
.sn-path__util-fill { display: block; block-size: 100%; border-radius: 2px; }
.sn-path__util-pct { font-size: 10px; font-variant-numeric: tabular-nums; color: rgba(var(--v-theme-on-surface), .6); }
/* Path to internet — vertical route sheet (internet at top → this device at bottom),
   each hop shows role, health and load; the busiest hop (bottleneck) is flagged. */
.sn-route { margin: 12px 0 6px; }
.sn-route__head { display: flex; align-items: baseline; justify-content: space-between; gap: 10px; margin-bottom: 8px; }
.sn-route__lbl { font-size: 10px; text-transform: uppercase; letter-spacing: .06em; color: rgba(var(--v-theme-on-surface), .5); font-weight: 600; }
.sn-route__sum { font-size: 11px; font-weight: 600; font-variant-numeric: tabular-nums; }
.sn-route__sum.t-ok { color: rgba(var(--v-theme-on-surface), .55); }
.sn-route__sum.t-warn { color: rgb(var(--v-theme-warning)); }
.sn-route__sum.t-down { color: rgb(var(--v-theme-error)); }
.sn-route__list { list-style: none; margin: 0; padding: 0; }
.sn-route__btn { display: flex; gap: 10px; inline-size: 100%; text-align: start; cursor: pointer; padding: 0; background: none; border: 0; font: inherit; color: inherit; }
.sn-route__rail { position: relative; flex: 0 0 12px; display: flex; justify-content: center; }
.sn-route__rail::before { content: ''; position: absolute; inset-block: 0; inline-size: 2px; background: rgba(var(--v-theme-on-surface), .15); }
.sn-route__hop:first-child .sn-route__rail::before { inset-block-start: 14px; }
.sn-route__hop.last .sn-route__rail::before { inset-block-end: calc(100% - 14px); }
.sn-route__dot { position: relative; z-index: 1; margin-block-start: 10px; inline-size: 9px; block-size: 9px; border-radius: 50%; box-shadow: 0 0 0 3px rgb(var(--v-theme-surface)); }
.sn-route__body { flex: 1; min-inline-size: 0; margin-block: 2px; padding: 6px 9px; border-radius: 8px; border: 1px solid transparent; }
.sn-route__btn:hover .sn-route__body { background: rgba(var(--v-theme-on-surface), .045); }
.sn-route__hop.on .sn-route__body { border-color: rgb(var(--v-theme-primary)); background: rgba(var(--v-theme-primary), .08); }
.sn-route__hop.hot .sn-route__body { border-color: rgba(var(--v-theme-warning), .55); }
.sn-route__hop.down .sn-route__body { border-color: rgba(var(--v-theme-error), .55); }
.sn-route__top { display: flex; align-items: baseline; gap: 8px; }
.sn-route__role { flex: 0 0 52px; font-size: 9px; text-transform: uppercase; letter-spacing: .05em; color: rgba(var(--v-theme-on-surface), .45); font-weight: 700; }
.sn-route__name { font-size: 12px; font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.sn-route__util { display: flex; align-items: center; gap: 7px; margin-block-start: 5px; padding-inline-start: 60px; }
.sn-route__bar { flex: 1; block-size: 4px; border-radius: 2px; background: rgba(var(--v-theme-on-surface), .12); overflow: hidden; }
.sn-route__bar i { display: block; block-size: 100%; border-radius: 2px; }
.sn-route__pct { font-size: 10px; font-variant-numeric: tabular-nums; color: rgba(var(--v-theme-on-surface), .6); min-inline-size: 30px; text-align: end; }
.sn-cluster { margin: 12px 0 4px; }
.sn-cluster__head { display: flex; align-items: center; justify-content: space-between; margin-bottom: 6px; }
.sn-cluster__lbl { font-size: 10px; text-transform: uppercase; letter-spacing: .06em; color: rgba(var(--v-theme-on-surface), .5); font-weight: 600; }
.sn-cluster__expand { font: inherit; font-size: 11px; font-weight: 600; color: rgb(var(--v-theme-primary)); cursor: pointer; }
.sn-cluster__list { display: flex; flex-direction: column; gap: 2px; max-block-size: 240px; overflow-y: auto; }
.sn-cluster__item { display: flex; align-items: center; gap: 7px; font: inherit; font-size: 12px; text-align: start;
  padding: 5px 7px; border-radius: 7px; cursor: pointer; border: 1px solid transparent; }
.sn-cluster__item:hover { background: rgba(var(--v-theme-primary), .07); border-color: rgba(var(--v-theme-primary), .3); }
.sn-cluster__name { flex: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.sn-cluster__util { display: inline-flex; align-items: center; gap: 4px; flex: none; }
.sn-meta { display: flex; flex-direction: column; }
.sn-meta-row { display: grid; grid-template-columns: 18px 92px 1fr; align-items: center; gap: 8px; padding: 5px 0; font-size: 12.5px; }
.sn-meta-row + .sn-meta-row { border-top: 1px solid rgba(var(--v-theme-on-surface), 0.06); }
.sn-meta-row .lbl { color: rgba(var(--v-theme-on-surface), 0.6); }
.sn-meta-row .val { text-align: right; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.sn-health { display: flex; flex-direction: column; gap: 9px; }
.sn-hub-row { display: flex; align-items: center; gap: 8px; padding: 4px 0; font-size: 12.5px; }
.sn-hub-row + .sn-hub-row { border-top: 1px solid rgba(var(--v-theme-on-surface), 0.06); }
.sn-hub-name { font-family: ui-monospace, Menlo, monospace; font-size: 12px; }
.sn-metric-top { display: flex; justify-content: space-between; font-size: 11.5px; color: rgba(var(--v-theme-on-surface), 0.7); margin-bottom: 3px; }
.sn-bar { height: 6px; border-radius: 4px; background: rgba(var(--v-theme-on-surface), 0.1); overflow: hidden; }
.sn-bar-fill { height: 100%; border-radius: 4px; transition: width .3s ease; }
.sn-stat { display: inline-flex; align-items: center; gap: 4px; font-size: 12px; color: rgba(var(--v-theme-on-surface), 0.7); }
.ha-box { padding: 10px 12px; border-radius: 10px; background: rgba(var(--v-theme-on-surface), 0.035); border: 1px solid rgba(var(--v-theme-on-surface), 0.09); font-size: 12.5px; }
.ha-dot { display: inline-block; width: 8px; height: 8px; border-radius: 50%; }
.ha-dot.up { background: rgb(var(--v-theme-success)); }
.ha-dot.down { background: rgb(var(--v-theme-error)); }
.lldp-box { padding: 10px 12px; border-radius: 10px; background: rgba(var(--v-theme-on-surface), 0.035); border: 1px solid rgba(var(--v-theme-on-surface), 0.09); font-size: 12.5px; }
.lldp-group + .lldp-group { border-top: 1px solid rgba(var(--v-theme-on-surface), 0.08); }
.lldp-group-head { display: flex; align-items: center; gap: 7px; width: 100%; padding: 6px 2px; background: none; border: none; cursor: pointer; color: inherit; text-align: left; }
.lldp-group-head:hover { background: rgba(var(--v-theme-on-surface), 0.04); }
.lldp-group-label { font-size: 12.5px; font-weight: 500; }
.lldp-scroll { max-height: 200px; overflow-y: auto; padding: 2px 0 6px 25px; }
.lldp-row { display: grid; grid-template-columns: 92px 1fr auto; align-items: center; gap: 8px; padding: 3px 0; }
.lldp-port { font-size: 11.5px; color: rgba(var(--v-theme-on-surface), 0.7); }
.lldp-ip { font-size: 11px; color: rgb(var(--v-theme-info)); }
.alarm-box { border-color: rgba(var(--v-theme-warning), 0.4); background: rgba(var(--v-theme-warning), 0.06); }
.alarm-item { padding: 6px 0; }
.alarm-item + .alarm-item { border-top: 1px solid rgba(var(--v-theme-on-surface), 0.08); }
.lldp-name { font-size: 12px; }
.lldp-ap { color: rgb(var(--v-theme-info)); }
.lldp-phone { color: rgb(var(--v-theme-success)); }
.lldp-camera { color: rgb(var(--v-theme-warning)); }
.lldp-switch, .lldp-router { color: rgba(var(--v-theme-on-surface), 0.6); }
.mono { font-family: ui-monospace, Menlo, monospace; font-size: 12px; }

.org-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 14px; }
.hub-header {
  display: flex; align-items: center; gap: 10px; padding: 8px 6px; cursor: pointer;
  border-bottom: 1px solid rgba(var(--v-theme-on-surface), 0.1);
}
.hub-header:hover { background: rgba(var(--v-theme-on-surface), 0.02); }
.hub-name { font-weight: 640; font-size: 15px; }
.hub-name:hover { color: rgb(var(--v-theme-primary)); }
.site-card { cursor: pointer; transition: transform .1s, border-color .15s; }
.site-card:hover { transform: translateY(-1px); }
.site-card.crit { border-inline-start: 3px solid rgb(var(--v-theme-error)); }
.site-card.warn { border-inline-start: 3px solid rgb(var(--v-theme-warning)); }
.chain { display: flex; align-items: center; gap: 5px; }
.chain-node {
  width: 26px; height: 26px; border-radius: 7px; display: grid; place-items: center;
  background: rgba(var(--v-theme-on-surface), 0.04); border: 1px solid rgba(var(--v-theme-on-surface), 0.12);
  color: rgba(var(--v-theme-on-surface), 0.55);
}
.chain-node.dn { border-color: rgba(var(--v-theme-error), 0.5); background: rgba(var(--v-theme-error), 0.12); color: rgb(var(--v-theme-error)); }
.chain-link { flex: 1; height: 2px; border-radius: 2px; background: rgba(var(--v-theme-on-surface), 0.2); }
.chain-link.dn { background: rgb(var(--v-theme-error)); }

/* interface stats table */
/* Fill the card's available height (it sits beside the taller node-detail column)
   instead of a stunted fixed box; scroll only when the interface list overflows. */
.if-scroll { flex: 1 1 auto; min-block-size: 120px; max-block-size: 62vh; overflow-y: auto; overflow-x: auto; }
.if-table thead th { position: sticky; top: 0; z-index: 1; background: rgb(var(--v-theme-surface)); }
/* wide invisible hit area so the thin link is easy to hover */
.wire-hit { fill: none; stroke: transparent; stroke-width: 14; pointer-events: stroke; cursor: help; }
.topo-hc { position: fixed; z-index: 40; pointer-events: none; inline-size: 224px;
  background: rgb(var(--v-theme-surface)); border: 1px solid rgba(var(--v-theme-on-surface), .14);
  border-radius: 10px; padding: 10px 12px; box-shadow: 0 10px 30px rgba(0, 0, 0, .45); font-size: 12px; }
.topo-hc__t { display: flex; align-items: center; gap: 7px; font-weight: 650; font-size: 12.5px; }
.topo-hc__dot { inline-size: 8px; block-size: 8px; border-radius: 50%; flex: none; }
.topo-hc__s { color: rgba(var(--v-theme-on-surface), .55); font-size: 11px; margin: 2px 0 8px; }
.topo-hc__row { display: flex; justify-content: space-between; gap: 12px; padding: 2px 0; }
.topo-hc__row span { color: rgba(var(--v-theme-on-surface), .6); }
.topo-hc__row b { font-variant-numeric: tabular-nums; }
.topo-hc__row b.bad { color: rgb(var(--v-theme-error)); }
.topo-hc__row b.warnv { color: rgb(var(--v-theme-warning)); }
.topo-hc__unknown {
  display: flex; align-items: flex-start; gap: 6px; margin-block-start: 7px;
  font-size: 11px; line-height: 1.45; color: rgba(var(--v-theme-on-surface), .6);
}
.topo-hc__foot {
  margin-block-start: 7px; font-size: 10.5px; font-family: ui-monospace, Menlo, monospace;
  color: rgba(var(--v-theme-on-surface), .5);
}
.topo-hc__bar { block-size: 5px; border-radius: 3px; background: rgba(var(--v-theme-on-surface), .12); overflow: hidden; margin: 1px 0 4px; }
.topo-hc__bar i { display: block; block-size: 100%; border-radius: 3px; }
.topo-layers { display: flex; flex-wrap: wrap; gap: 6px; }
.topo-layer { display: inline-flex; align-items: center; gap: 5px; font-size: 11.5px; font-weight: 600;
  padding: 3px 9px; border-radius: var(--nx-radius-pill); border: 1px solid transparent; }
.topo-layer.ls-up { color: rgb(var(--v-theme-success)); background: rgba(var(--v-theme-success), .1); border-color: rgba(var(--v-theme-success), .3); }
.topo-layer.ls-degraded { color: rgb(var(--v-theme-warning)); background: rgba(var(--v-theme-warning), .1); border-color: rgba(var(--v-theme-warning), .35); }
.sn-unmeasured { display: flex; align-items: center; gap: 6px; font-size: 11px; color: rgba(var(--v-theme-on-surface), .55); }
.topo-layer.ls-unknown { color: rgba(var(--v-theme-on-surface), .55); background: rgba(var(--v-theme-on-surface), .06); border-color: rgba(var(--v-theme-on-surface), .2); }
.topo-layer.ls-down { color: rgb(var(--v-theme-error)); background: rgba(var(--v-theme-error), .1); border-color: rgba(var(--v-theme-error), .35); }
.if-table { width: 100%; border-collapse: collapse; font-size: 12px; }
.if-table th {
  position: sticky; top: 0; z-index: 1;
  background: rgb(var(--v-theme-surface));
  text-align: right; font-weight: 600; padding: 4px 8px; white-space: nowrap;
  color: rgba(var(--v-theme-on-surface), 0.6);
  border-bottom: 1px solid rgba(var(--v-theme-on-surface), 0.12);
}
.if-table td { text-align: right; padding: 4px 8px; border-bottom: 1px solid rgba(var(--v-theme-on-surface), 0.06); }
.if-table td.text-left, .if-table th.text-left { text-align: left; }
.if-table td.text-truncate { max-width: 150px; }
.if-table .bad { color: rgb(var(--v-theme-error)); font-weight: 700; }
.if-table .warnv { color: rgb(var(--v-theme-warning)); font-weight: 700; }
.dot { display: inline-block; width: 7px; height: 7px; border-radius: 50%; margin-inline-end: 4px; vertical-align: middle; }
.dot-up { background: rgb(var(--v-theme-success)); }
.dot-down { background: rgb(var(--v-theme-error)); }
.if-x { display: inline-block; width: 7px; margin-inline-end: 4px; color: rgb(var(--v-theme-error)); font-weight: 800; font-size: 12px; line-height: 1; }
.dot-admin { background: rgba(var(--v-theme-on-surface), 0.3); }

/* ── Terminal overrides ───────────────────────────────────────────────────
   Square nodes on a hairline grid, mono labels, colour only for state. Placed
   last so they win over the rules above at equal specificity. */
.topo-modetoggle { border: 0; border-radius: 0; background: transparent; gap: 4px; }
.seg-btn {
  border: 1px solid var(--nodus-rule) !important; border-radius: 0; min-width: 0; padding: 4px 10px;
  font-family: 'IBM Plex Mono', ui-monospace, monospace; font-size: 11px; font-weight: 500; letter-spacing: .06em; text-transform: uppercase;
  color: var(--nodus-ink-dim);
}
.seg-btn.active { background: var(--nodus-seg-active); border-color: var(--nodus-seg-active) !important; color: rgb(var(--v-theme-on-surface)); }
.topo-canvas {
  background-image: linear-gradient(var(--nodus-canvas-grid) 1px, transparent 1px), linear-gradient(90deg, var(--nodus-canvas-grid) 1px, transparent 1px);
  background-size: 20px 20px;
}
.arrange-hint { border-radius: 0; box-shadow: none; font-family: 'IBM Plex Mono', monospace; font-size: 10px; letter-spacing: .08em; text-transform: uppercase; }
.node .card { fill: var(--nodus-node-fill); stroke: var(--nodus-rule); rx: 0; ry: 0; }
.node:hover .card { stroke: var(--nodus-node-hover); }
.node.sel .card { stroke: rgb(var(--v-theme-primary)); stroke-width: 1.5; filter: none; }
.node text { font-family: 'IBM Plex Mono', ui-monospace, monospace; }
.node .nh-pill { rx: 0; ry: 0; }
.edge .wire { stroke-width: 1.5; }
.edge.down .wire { stroke-width: 1.5; stroke-dasharray: 6 5; }
.edge.down.root .wire { stroke-width: 2; }
.edge .elabel { font-family: 'IBM Plex Mono', ui-monospace, monospace; font-size: 10px; }
.flow-dot { filter: none; }
.topo-legend { font-family: 'IBM Plex Mono', ui-monospace, monospace; font-size: 10px; letter-spacing: .04em; color: var(--nodus-ink-dim); }
.topo-legend .ln { border-radius: 0; height: 2px; }
.topo-legend .dt { border-radius: 0; width: 7px; height: 7px; }
.topo-hc { border-radius: 0 !important; box-shadow: none !important; border: 1px solid var(--nodus-rule); font-family: 'IBM Plex Mono', ui-monospace, monospace; }
.topo-layers .topo-layer { border-radius: 0; font-family: 'IBM Plex Mono', ui-monospace, monospace; font-size: 10px; letter-spacing: .06em; text-transform: uppercase; }
.sn-icon { border-radius: 0 !important; }
.sn-route__hop, .sn-route__btn { border-radius: 0 !important; }

/* Site view: schematic left, rail right. One ruled region. */
.topo-site { display: grid; grid-template-columns: minmax(0, 1fr) 400px; border: 1px solid var(--nodus-rule); }
.topo-site > .topo-canvas { border: 0; }
.topo-rail { border-inline-start: 1px solid var(--nodus-rule); max-block-size: min(80vh, 860px); overflow-y: auto; display: flex; flex-direction: column; }
/* The rail is a flex column with a max height, and Vuetify gives .v-alert
   flex: 1 1 0% plus overflow: hidden. overflow:hidden cancels the automatic
   minimum size that normally stops a flex item shrinking below its content, so
   the incident alert collapsed to 25px and hid 325px of content — the summary,
   the root cause and every layer chip. It sizes to its content; only the node
   panel below it scrolls. */
.topo-rail__incident { margin: 0 !important; border-radius: 0 !important; border-block-end: 1px solid var(--nodus-rule); font-size: 12px; flex: 0 0 auto; overflow: visible; }
.topo-rail > .v-alert { flex: 0 0 auto; }
.topo-rail__incident .call-isp-num { font-size: 16px; }
.topo-rail__node > div > .v-card { border: 0; border-block-end: 1px solid var(--nodus-rule); }
.topo-rail .sn-meta-row { font-family: 'IBM Plex Mono', ui-monospace, monospace; font-size: 11px; }
@media (max-width: 1100px) { .topo-site { grid-template-columns: 1fr; } .topo-rail { border-inline-start: 0; border-block-start: 1px solid var(--nodus-rule); max-block-size: none; } }

/* ── Next-generation site view ────────────────────────────────────────────
   The map fills the window; controls and details float over it as glass
   panels. Colours come from the shared nx-skin tokens (styles.scss). Placed
   last so it wins over everything above at equal specificity. */
.topo--stage {
  position: fixed; z-index: 5; inset-inline: 0; inset-block-end: 0;
  background: var(--noc-canvas); color: var(--noc-ink); overflow: hidden;
  font-family: 'IBM Plex Sans', system-ui, sans-serif;
}
.topo--stage .topo-site { display: block; border: 0; position: absolute; inset: 0; }
.topo--stage .topo-canvas {
  position: absolute; inset: 0; border: 0;
  background-color: var(--noc-canvas);
  background-image: radial-gradient(var(--noc-dot) 1.1px, transparent 1.1px);
  background-size: 22px 22px;
}
.topo--stage .canvas-holder { position: absolute; inset: 0; padding: 0; max-block-size: none; overflow: hidden; }
.topo--stage .topo-svg { inline-size: 100%; block-size: 100%; }

/* top-left: where am I */
.topo--stage .topo-controls {
  position: absolute; z-index: 3; inset-block-start: 16px; inset-inline-start: 16px; margin: 0 !important;
  padding: 6px; gap: 6px; flex-wrap: nowrap;
  border: 1px solid var(--noc-line); border-radius: var(--nx-radius-panel);
  background: var(--noc-glass); backdrop-filter: blur(18px) saturate(140%); box-shadow: var(--noc-shadow);
}
.topo--stage .topo-modetoggle { gap: 2px; padding: 3px; border-radius: var(--nx-radius-field); background: var(--noc-glass-2); }
.topo--stage .seg-btn {
  border: 0 !important; border-radius: 10px; padding: 9px 14px;
  font-family: inherit; font-size: 13px; font-weight: 500; letter-spacing: 0; text-transform: none; color: var(--noc-ink-2);
}
.topo--stage .seg-btn.active { background: var(--noc-good); color: var(--noc-on-accent); }
.topo--stage .topo-siteselect { inline-size: 340px; }
.topo--stage .topo-siteselect :deep(.v-field) { border-radius: var(--nx-radius-field); background: transparent; --v-field-border-opacity: 0; font-size: 14px; }
.topo--stage .topo-siteselect :deep(.v-field__outline) { display: none; }

/* bottom centre: the dock */
.topo-dock {
  position: absolute; z-index: 3; inset-block-end: 18px; inset-inline-start: 50%; transform: translateX(-50%);
  display: flex; align-items: center; gap: 2px; padding: 6px;
  border: 1px solid var(--noc-line); border-radius: var(--nx-radius-panel);
  background: var(--noc-glass); backdrop-filter: blur(18px) saturate(140%); box-shadow: var(--noc-shadow);
}
.topo--stage:not(.topo--norail) .topo-dock { inset-inline-start: calc((100% - 420px) / 2); }
.topo-dock button {
  display: grid; place-items: center; inline-size: 38px; block-size: 38px; border: 0; border-radius: var(--nx-radius-field);
  background: transparent; color: var(--noc-ink-2); cursor: pointer;
}
.topo-dock button:hover { background: var(--noc-glass-2); color: var(--noc-ink); }
.topo-dock button:focus-visible { outline: 2px solid var(--noc-good); outline-offset: 1px; }
.topo-dock button.is-on { background: var(--noc-good-soft); color: var(--noc-good); }
.topo-dock button.is-danger { color: var(--noc-bad); }
.topo-dock button:disabled { opacity: .4; cursor: default; }
.topo-dock > i { inline-size: 1px; block-size: 22px; margin-inline: 4px; background: var(--noc-line); }
.topo-dock__pct { min-inline-size: 48px; text-align: center; font-family: 'IBM Plex Mono', monospace; font-size: 12px; color: var(--noc-ink); font-variant-numeric: tabular-nums; }

.topo--stage .arrange-hint {
  inset-block-start: auto; inset-block-end: 78px; inset-inline-start: 50%; transform: translateX(-50%);
  border-radius: var(--nx-radius-pill); padding: 7px 16px; background: var(--noc-good); color: var(--noc-on-accent);
  font-family: inherit; font-size: 12px; font-weight: 500; letter-spacing: 0; text-transform: none; white-space: nowrap;
}
.topo--stage:not(.topo--norail) .arrange-hint { inset-inline-start: calc((100% - 420px) / 2); }

/* bottom left: overview + legend */
.topo-corner { position: absolute; z-index: 3; inset-block-end: 18px; inset-inline-start: 16px; display: flex; flex-direction: column; gap: 8px; align-items: flex-start; }
.topo-mini {
  display: block; border: 1px solid var(--noc-line); border-radius: var(--nx-radius-note); cursor: pointer;
  background: var(--noc-glass); backdrop-filter: blur(18px); box-shadow: var(--noc-shadow);
}
.topo-mini__view { fill: color-mix(in srgb, var(--noc-ink) 7%, transparent); stroke: var(--noc-ink-2); }
.topo--stage .topo-legend {
  position: static; flex-wrap: wrap; gap: 8px 16px; padding: 14px 20px; border: 1px solid var(--noc-line); border-radius: var(--nx-radius-lg);
  background: var(--noc-glass); backdrop-filter: blur(18px) saturate(140%); box-shadow: var(--noc-shadow);
  font-family: inherit; font-size: 11px; letter-spacing: 0; color: var(--noc-ink-2);
}
.topo--stage .topo-legend .dt { inline-size: 8px; block-size: 8px; border-radius: 50%; }
.topo--stage .topo-legend .ln { inline-size: 18px; block-size: 0; border-block-start: 2px dashed var(--noc-overlay); border-radius: 0; background: none; }
.topo-legend .is-good { background: var(--noc-good); }
.topo-legend .is-warn { background: var(--noc-warn); }
.topo-legend .is-bad { background: var(--noc-bad); }
.topo-legend .is-mute { background: var(--noc-mute); }

/* devices: a round marker with its label beside it */
.topo--stage .node text { font-family: 'IBM Plex Sans', system-ui, sans-serif; }
.node .hit { fill: transparent; stroke: transparent; }
.topo--stage .node:hover .hit { fill: var(--noc-glass-2); }
.topo--stage .node.sel .hit, .topo--stage .node:focus-visible .hit { fill: var(--noc-glass-2); stroke: var(--noc-border); }
.node .halo { fill: var(--st); opacity: .12; }
.node .orb { fill: color-mix(in srgb, var(--st) 20%, var(--noc-card)); stroke: var(--st); stroke-width: 1.6; }
.topo--stage .node.sel .orb { stroke: var(--noc-ink); stroke-width: 2.4; }
.topo--stage .glyph { fill: var(--st); opacity: 1; }
.node .ndot { fill: var(--st); }
.node .nbadge { fill: var(--noc-bad); stroke: var(--noc-canvas); stroke-width: 2; }
.topo--stage .node-x { fill: #fff; }
.node.is-maint .orb { stroke-dasharray: 4 4; }
.nutil-track { fill: none; stroke: var(--noc-track); stroke-width: 3; }
.nutil-arc { fill: none; stroke-width: 3; stroke-linecap: round; }
.topo--stage .nname { fill: var(--noc-ink); font-size: 16px; font-weight: 500; letter-spacing: -0.01em; }
.topo--stage .nsub, .topo--stage .nser, .topo--stage .nh-ip, .topo--stage .nh-if, .topo--stage .ntun { font-family: 'IBM Plex Mono', ui-monospace, monospace !important; }
.topo--stage .nsub { fill: var(--noc-ink-2); font-size: 11.5px; }
.topo--stage .nser { fill: var(--noc-ink-3); font-size: 10.5px; }
.topo--stage .nmaint { fill: var(--noc-mute); font-family: 'IBM Plex Mono', monospace !important; }
.topo--stage .nendpoints { fill: var(--noc-ink-2); font-weight: 500; }
.topo--stage .ntunneldown, .topo--stage .ntunneldown-ico { fill: var(--noc-bad); }
.node .nh-ring { fill: var(--noc-canvas); stroke: var(--noc-ink-3); stroke-width: 1.4; }
.topo--stage .nh-ip { fill: var(--noc-ink); font-size: 12.5px; font-weight: 500; }
.topo--stage .nh-if { fill: var(--noc-ink-3); font-size: 10.5px; }
@media (prefers-reduced-motion: no-preference) {
  .topo--stage .node.st-down:not(.is-maint) .halo { animation: topo-breathe 1.8s ease-out infinite; transform-box: fill-box; transform-origin: center; }
  @keyframes topo-breathe { from { transform: scale(.7); opacity: .4; } to { transform: scale(1.35); opacity: 0; } }
}

/* links */
.topo--stage .edge .wire { stroke: var(--noc-wire); stroke-width: 2; stroke-linecap: round; }
.topo--stage .edge.up .wire { stroke: color-mix(in srgb, var(--noc-good) 55%, transparent); }
.topo--stage .edge.down .wire { stroke: var(--noc-bad); stroke-width: 2.2; stroke-dasharray: 6 6; }
.topo--stage .edge.down.root .wire { stroke-width: 2.6; }
.topo--stage .edge.unknown .wire { stroke: var(--noc-mute); stroke-dasharray: 3 6; }
.topo--stage .edge.overlay .wire { stroke: var(--noc-overlay); stroke-dasharray: 4 6; opacity: .9; stroke-width: 1.6; }
.topo--stage .edge.overlay .elabel { fill: var(--noc-overlay); }
.topo--stage .edge.overlay.down .wire { stroke: var(--noc-bad); opacity: 1; }
.topo--stage .edge.overlay.down .elabel, .topo--stage .edge.down .elabel { fill: var(--noc-bad); }
.topo--stage .edge.ha .wire { stroke: var(--noc-ink-3); }
.topo--stage .edge.ha .elabel { fill: var(--noc-ink-2); }
.topo--stage .edge.stp-blocked .wire { stroke: var(--noc-warn); }
.topo--stage .edge.stp-blocked .elabel { fill: var(--noc-warn); }
.topo--stage .edge.hl .wire { stroke-width: 2.8; }
.topo--stage .elabel { fill: var(--noc-ink-2); font-family: 'IBM Plex Mono', monospace; font-size: 10px; }
.topo--stage .elabel-bg { fill: var(--noc-canvas); rx: 8px; ry: 8px; }
.topo--stage .flow-dot { fill: var(--noc-good); stroke: none; r: 3.2px; filter: drop-shadow(0 0 4px var(--noc-good)); }
.topo--stage .edge.overlay .flow-dot { fill: var(--noc-overlay); }
.topo--stage .rootbadge-bg { fill: var(--noc-bad); rx: 7.5px; }
.topo--stage .stpbadge-bg { fill: var(--noc-warn); rx: 7.5px; }

/* how much shows follows the zoom */
.lod-far .nsub, .lod-far .nser, .lod-far .nendpoints, .lod-far .ntunneldown, .lod-far .ntunneldown-ico,
.lod-far .ntun, .lod-far .ntun-bg, .lod-far .nutil, .lod-far .nmaint, .lod-far .nh-if,
.lod-far .elabel, .lod-far .elabel-bg, .lod-far .flow-dot { display: none; }
.lod-mid .nser, .lod-mid .nendpoints, .lod-mid .nutil, .lod-mid .flow-dot { display: none; }
.lod-far .nname { font-size: 18px; }
.lod-far .nh-ip { font-size: 16px; transform: translateY(7px); }
/* Tracing a path fades the rest, but never so far that a name cannot be read. */
.topo--stage .node.is-dim { opacity: .78; }
.topo--stage .edge.is-dim { opacity: .5; }

/* left: the site in numbers */
.topo-left { position: absolute; z-index: 3; inset-block-start: 88px; inset-inline-start: 16px; inline-size: 304px; display: flex; flex-direction: column; gap: 12px; }
.tl-card {
  padding: 18px 20px; border: 1px solid var(--noc-line); border-radius: var(--nx-radius-lg);
  background: var(--noc-glass); backdrop-filter: blur(18px) saturate(140%); box-shadow: var(--noc-shadow);
}
.tl-card header { display: flex; justify-content: space-between; align-items: center; font-size: 13px; font-weight: 500; color: var(--noc-ink-2); }
.tl-live { display: inline-flex; align-items: center; gap: 6px; font-family: 'IBM Plex Mono', monospace; font-size: 11px; color: var(--noc-ink-3); }
.tl-note { margin-block-start: 6px; font-size: 11px; color: var(--noc-bad, #e5484d); }
.tl-refresh { display: inline-flex; align-items: center; gap: 4px; margin-inline-start: 10px; padding: 2px 8px; border: 1px solid var(--noc-line); border-radius: 999px; background: transparent; color: var(--noc-ink-2); font-size: 11px; cursor: pointer; }
.tl-refresh:hover:not(:disabled) { border-color: var(--noc-good); color: var(--noc-ink); }
.tl-refresh:disabled { opacity: 0.6; cursor: default; }
.tl-spin { animation: tl-spin 1s linear infinite; }
@keyframes tl-spin { to { transform: rotate(360deg); } }
.tl-live i { inline-size: 7px; block-size: 7px; border-radius: 50%; background: var(--noc-good); box-shadow: 0 0 0 3px var(--noc-good-soft); }
.tl-big { display: flex; align-items: center; gap: 16px; margin-block: 10px 14px; }
.tl-big > b { font-size: 64px; font-weight: 500; letter-spacing: -0.05em; line-height: 1; font-variant-numeric: tabular-nums; }
.tl-big > b small { font-size: 22px; font-weight: 400; margin-inline-start: 2px; color: var(--noc-ink-3); }
.tl-big .is-good { color: var(--noc-good); }
.tl-big .is-warn { color: var(--noc-warn); }
.tl-big .is-bad { color: var(--noc-bad); }
.tl-big .is-mute { color: var(--noc-mute); }
.tl-big strong { display: block; font-size: 14px; font-weight: 500; color: var(--noc-ink); }
.tl-big span { display: block; margin-block-start: 3px; font-size: 12px; line-height: 1.35; color: var(--noc-ink-2); }
.tl-site { margin: 0; padding-block-start: 12px; border-block-start: 1px solid var(--noc-line); font-size: 13px; font-weight: 500; line-height: 1.4; color: var(--noc-ink); }
.tl-site span { font-size: 12px; font-weight: 400; color: var(--noc-ink-3); }
.tl-rows { display: flex; flex-direction: column; gap: 16px; }
.tl-row__top { display: flex; justify-content: space-between; align-items: baseline; font-size: 13px; color: var(--noc-ink-2); }
.tl-row__top b { font-size: 22px; font-weight: 500; letter-spacing: -0.02em; color: var(--noc-ink); font-variant-numeric: tabular-nums; }
.tl-row__top b small { font-size: 11.5px; font-weight: 400; letter-spacing: 0; color: var(--noc-ink-3); }
.tl-bar { display: flex; gap: 3px; block-size: 6px; margin-block-start: 8px; border-radius: 3px; background: var(--noc-track); overflow: hidden; }
.tl-bar i { display: block; block-size: 100%; border-radius: 3px; }
.tl-bar i[style*="width: 0%"] { display: none; }
.tl-bar .is-good { background: var(--noc-good); }
.tl-bar .is-warn { background: var(--noc-warn); }
.tl-bar .is-bad { background: var(--noc-bad); }
.tl-bar .is-mute { background: var(--noc-mute); }
@media (max-width: 1499px) { .topo-left { display: none; } }

/* right: details */
.topo--stage .topo-rail {
  position: absolute; z-index: 3; inset-block: 16px; inset-inline-end: 16px; inline-size: 404px; max-block-size: none;
  border: 1px solid var(--noc-line); border-radius: var(--nx-radius-lg); overflow-y: auto;
  background: var(--noc-glass); backdrop-filter: blur(18px) saturate(140%); box-shadow: var(--noc-shadow);
  scrollbar-width: thin;
}
.topo--stage .topo-rail :deep(.v-card) { background: transparent; box-shadow: none; border: 0; }
.topo--stage .topo-rail__node > div > .v-card { border-block-end: 1px solid var(--noc-line); }
.topo--stage .topo-rail__incident { border-radius: var(--nx-radius-lg) 22px 0 0 !important; border: 0 !important; border-block-end: 1px solid var(--noc-line) !important; background: transparent !important; padding: 18px 20px; font-size: 13px; color: var(--noc-ink-2) !important; }
.topo--stage .topo-rail__incident :deep(.v-alert__underlay), .topo--stage .topo-rail__incident :deep(.v-alert__border) { display: none; }
.topo--stage .topo-rail__incident :deep(.v-alert__prepend) { color: var(--noc-bad); }
.topo--stage .topo-rail__incident .font-weight-medium { font-size: 17px; line-height: 1.3; letter-spacing: -0.01em; color: var(--noc-bad); }
.topo--stage .topo-rail__incident .call-isp-num { font-size: 20px; color: var(--noc-ink); }
.topo--stage .topo-layers .topo-layer { border-radius: var(--nx-radius-pill); font-family: inherit; font-size: 11px; letter-spacing: 0; text-transform: none; }
.topo--stage .sn-icon { border-radius: var(--nx-radius-field) !important; box-shadow: none; }
.topo--stage .topo-hc {
  border-radius: var(--nx-radius-note) !important; border: 1px solid var(--noc-line); background: var(--noc-card);
  box-shadow: var(--noc-shadow) !important; font-family: 'IBM Plex Sans', sans-serif; color: var(--noc-ink);
}

@media (max-width: 1099px) {
  .topo--stage .topo-rail { inset-block-start: auto; inset-inline: 12px; inline-size: auto; max-block-size: 42%; }
  .topo--stage .topo-dock, .topo--stage:not(.topo--norail) .topo-dock { inset-inline-start: 50%; inset-block-end: auto; inset-block-start: 76px; }
  .topo-corner { display: none; }
  .topo--stage .topo-siteselect { inline-size: 200px; }
}
@media (prefers-reduced-motion: reduce) { .topo--stage .edge.down .wire { animation: none; } }

/* ── Organization tab, same shell ────────────────────────────────────────── */
.topo--org {
  position: fixed; z-index: 5; inset-inline: 0; inset-block-end: 0; overflow-y: auto;
  padding: 16px 24px 48px; background: var(--noc-canvas); color: var(--noc-ink);
  font-family: 'IBM Plex Sans', system-ui, sans-serif;
  background-image: radial-gradient(var(--noc-dot) 1.1px, transparent 1.1px); background-size: 22px 22px;
}
.topo--org .topo-controls {
  display: inline-flex; margin: 0 0 18px !important; padding: 6px;
  border: 1px solid var(--noc-line); border-radius: var(--nx-radius-panel); background: var(--noc-glass); box-shadow: var(--noc-shadow);
}
.find-tag { font-size: 11px; color: rgba(var(--v-theme-on-surface), .5); white-space: nowrap; }
.topo--org .topo-siteselect { inline-size: 340px; }
.topo--org .topo-siteselect :deep(.v-field) { border-radius: var(--nx-radius-field); background: transparent; --v-field-border-opacity: 0; font-size: 14px; }
.topo--org .topo-siteselect :deep(.v-field__outline) { display: none; }
.topo--org .topo-modetoggle { gap: 2px; padding: 3px; border-radius: var(--nx-radius-field); background: var(--noc-glass-2); }
.topo--org .seg-btn {
  border: 0 !important; border-radius: 10px; padding: 9px 14px;
  font-family: inherit; font-size: 13px; font-weight: 500; letter-spacing: 0; text-transform: none; color: var(--noc-ink-2);
}
.topo--org .seg-btn.active { background: var(--noc-good); color: var(--noc-on-accent); }
.org-head {
  display: flex; align-items: flex-end; justify-content: space-between; gap: 24px; flex-wrap: wrap;
  margin-block-end: 26px; padding: 24px 28px; border: 1px solid var(--noc-line); border-radius: var(--nx-radius-lg);
  background: var(--noc-glass); box-shadow: var(--noc-shadow);
}
.org-nums { position: relative; display: flex; gap: 44px; padding-block-end: 18px; }
.org-num b { display: block; font-size: 56px; font-weight: 500; letter-spacing: -0.045em; line-height: 1; font-variant-numeric: tabular-nums; color: var(--noc-ink); }
.org-num span { display: block; margin-block-start: 6px; font-size: 13px; color: var(--noc-ink-2); }
.org-num .is-bad { color: var(--noc-bad); }
.org-num .is-good { color: var(--noc-good); }
.org-num .is-mute { color: var(--noc-mute); }
.org-meter { position: absolute; inset-inline: 0; inset-block-end: 0; display: flex; gap: 3px; block-size: 6px; border-radius: 3px; overflow: hidden; background: var(--noc-track); }
.org-meter i { display: block; block-size: 100%; border-radius: 3px; }
.org-meter i[style*="width: 0%"] { display: none; }
.org-meter .is-good { background: var(--noc-good); }
.org-meter .is-bad { background: var(--noc-bad); }
.org-meter .is-mute { background: var(--noc-mute); }
.org-tools { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
.org-search {
  display: flex; align-items: center; gap: 10px; block-size: 44px; padding-inline: 14px; min-inline-size: 260px;
  border: 1px solid var(--noc-line); border-radius: var(--nx-radius-note); background: var(--noc-glass-2); color: var(--noc-ink-3);
}
.org-search:focus-within { border-color: var(--noc-good); }
.org-search input { flex: 1; min-inline-size: 0; border: 0; outline: 0; background: transparent; font: inherit; font-size: 14px; color: var(--noc-ink); }
.org-search input::placeholder { color: var(--noc-ink-3); }
.org-pills { display: flex; gap: 2px; padding: 3px; border-radius: var(--nx-radius-note); background: var(--noc-glass-2); }
.org-pills button { block-size: 38px; padding-inline: 14px; border: 0; border-radius: 11px; background: transparent; font: inherit; font-size: 13px; font-weight: 500; color: var(--noc-ink-2); cursor: pointer; }
.org-pills button:hover { color: var(--noc-ink); }
.org-pills button.is-on { background: var(--noc-ink); color: var(--noc-canvas); }
.org-pills button:focus-visible { outline: 2px solid var(--noc-good); outline-offset: 1px; }
.org-empty { display: grid; justify-items: center; gap: 10px; padding-block: 72px; font-size: 14px; color: var(--noc-ink-2); }
.org-empty .v-icon { color: var(--noc-good); }
.topo--org .org-grid { grid-template-columns: repeat(auto-fill, minmax(280px, 1fr)); gap: 14px; grid-auto-flow: dense; align-items: start; }
/* A full card is four one-line rows tall, so one-liners fill the space beside it. */
.topo--org .org-grid :deep(.site-card:not(.compact)) { grid-row: span 4; align-self: stretch; }
.topo--org .hub-header { gap: 12px; padding: 10px 4px; border-block-end: 1px solid var(--noc-line); color: var(--noc-ink-2); font-size: 12.5px; }
.topo--org .hub-header:hover { background: transparent; }
.topo--org .hub-name { font-size: 18px; font-weight: 500; letter-spacing: -0.01em; color: var(--noc-ink); }
.topo--org .hub-name:hover { color: var(--noc-good); }
.hub-tag { padding: 2px 9px; border-radius: var(--nx-radius-pill); background: var(--noc-glass-2); font-size: 11px; color: var(--noc-ink-2); }
.hub-state { display: inline-flex; align-items: center; gap: 6px; font-size: 12.5px; color: var(--noc-ink-2); }
.hub-state i { inline-size: 8px; block-size: 8px; border-radius: 50%; background: var(--noc-good); }
.hub-state.is-crit i { background: var(--noc-bad); }
.hub-state.is-crit { color: var(--noc-bad); }
.hub-state.is-warn i { background: var(--noc-warn); }
.hub-state.is-maint i { background: var(--noc-mute); }
.hub-bad { color: var(--noc-bad); font-weight: 500; }

/* ── Right panel, restyled ───────────────────────────────────────────────── */
.topo--stage .topo-rail { font-size: 13px; color: var(--noc-ink-2); }
.topo--stage .topo-rail :deep(.v-card) { color: var(--noc-ink); padding: 18px 20px !important; }
.topo--stage .topo-rail .text-subtitle-1 { font-size: 20px !important; font-weight: 500 !important; letter-spacing: -0.02em; line-height: 1.2; font-family: inherit !important; color: var(--noc-ink); }
.topo--stage .topo-rail .text-caption { font-family: inherit !important; font-size: 12px !important; letter-spacing: 0 !important; }
.topo--stage .topo-rail .text-uppercase { text-transform: none !important; font-size: 13px !important; font-weight: 500 !important; color: var(--noc-ink-2) !important; }
.topo--stage .topo-rail .text-medium-emphasis, .topo--stage .topo-rail .text-disabled { color: var(--noc-ink-3) !important; opacity: 1; }
.topo--stage .sn-icon { inline-size: 46px; block-size: 46px; border-radius: 50% !important; border: 1.6px solid var(--sn-c); background: color-mix(in srgb, var(--sn-c) 18%, transparent); box-shadow: 0 0 0 7px color-mix(in srgb, var(--sn-c) 10%, transparent); }
.topo--stage .topo-rail :deep(.v-chip) { border-radius: var(--nx-radius-pill) !important; font-family: inherit; font-weight: 500; letter-spacing: 0; text-transform: none; }
.topo--stage .topo-rail :deep(.v-chip.bg-error) { background: color-mix(in srgb, var(--noc-bad) 16%, transparent) !important; color: var(--noc-bad) !important; }
.topo--stage .topo-rail :deep(.v-chip.bg-success) { background: var(--noc-good-soft) !important; color: var(--noc-good) !important; }
.topo--stage .topo-rail :deep(.v-chip.bg-warning) { background: color-mix(in srgb, var(--noc-warn) 16%, transparent) !important; color: var(--noc-warn) !important; }
.topo--stage .topo-rail :deep(.v-btn) { border-radius: var(--nx-radius-field) !important; font-family: inherit !important; font-size: 13px; font-weight: 500; letter-spacing: 0 !important; text-transform: none !important; }
.topo--stage .topo-rail :deep(.v-btn--variant-outlined), .topo--stage .topo-rail :deep(.v-btn--variant-tonal) { border: 1px solid var(--noc-border) !important; background: var(--noc-glass-2) !important; color: var(--noc-ink) !important; }
.topo--stage .topo-rail :deep(.v-btn--variant-outlined:hover), .topo--stage .topo-rail :deep(.v-btn--variant-tonal:hover) { border-color: var(--noc-ink-3) !important; }
.topo--stage .topo-rail :deep(.v-btn--variant-tonal .v-btn__underlay) { display: none; }
.topo--stage .sn-route__lbl, .topo--stage .sn-cluster__lbl, .topo--stage .sn-path__lbl { text-transform: none; letter-spacing: 0; font-size: 13px; font-weight: 500; color: var(--noc-ink-2); }
.topo--stage .sn-route__rail::before { background: var(--noc-line); }
.topo--stage .sn-route__dot { box-shadow: 0 0 0 3px var(--noc-card); }
.topo--stage .sn-route__body { border-radius: var(--nx-radius-field) !important; padding: 8px 11px; }
.topo--stage .sn-route__btn:hover .sn-route__body { background: var(--noc-glass-2); }
.topo--stage .sn-route__hop.on .sn-route__body { border-color: var(--noc-border); background: var(--noc-glass-2); }
.topo--stage .sn-route__hop.hot .sn-route__body { border-color: color-mix(in srgb, var(--noc-warn) 55%, transparent); }
.topo--stage .sn-route__hop.down .sn-route__body { border-color: color-mix(in srgb, var(--noc-bad) 55%, transparent); }
.topo--stage .sn-route__role { text-transform: none; letter-spacing: 0; font-size: 11px; font-weight: 400; flex-basis: 64px; color: var(--noc-ink-3); }
.topo--stage .sn-route__name { font-size: 13px; font-weight: 500; color: var(--noc-ink); }
.topo--stage .sn-route__util { padding-inline-start: 72px; }
.topo--stage .sn-route__bar, .topo--stage .sn-bar, .topo--stage .sn-path__util-bar { background: var(--noc-track); }
.topo--stage .sn-route__pct, .topo--stage .sn-path__util-pct { font-family: 'IBM Plex Mono', monospace; color: var(--noc-ink-2); }
.topo--stage .sn-route__sum.t-ok { color: var(--noc-ink-3); }
.topo--stage .sn-route__sum.t-warn { color: var(--noc-warn); }
.topo--stage .sn-route__sum.t-down { color: var(--noc-bad); }
.topo--stage .sn-cluster__expand { color: var(--noc-good); }
.topo--stage .sn-cluster__item { border-radius: 10px; color: var(--noc-ink); }
.topo--stage .sn-cluster__item:hover { background: var(--noc-glass-2); border-color: var(--noc-line); }
.topo--stage .topo-rail .sn-meta-row { grid-template-columns: 18px 92px 1fr; padding: 9px 0; font-family: inherit; font-size: 13px; }
.topo--stage .sn-meta-row + .sn-meta-row, .topo--stage .sn-hub-row + .sn-hub-row, .topo--stage .alarm-item + .alarm-item, .topo--stage .lldp-group + .lldp-group { border-color: var(--noc-line); }
.topo--stage .sn-meta-row .lbl { color: var(--noc-ink-2); }
.topo--stage .sn-meta-row .val { color: var(--noc-ink); }
.topo--stage .topo-rail .mono, .topo--stage .sn-hub-name { font-family: 'IBM Plex Mono', monospace; font-size: 12px; }
.topo--stage .sn-metric-top { font-size: 12.5px; color: var(--noc-ink-2); }
.topo--stage .sn-bar { block-size: 6px; border-radius: 3px; }
.topo--stage .sn-stat, .topo--stage .sn-unmeasured { color: var(--noc-ink-2); }
.topo--stage .ha-box, .topo--stage .lldp-box { border-radius: var(--nx-radius-note); border-color: var(--noc-line); background: var(--noc-glass-2); }
.topo--stage .alarm-box { border-color: color-mix(in srgb, var(--noc-warn) 45%, transparent); background: color-mix(in srgb, var(--noc-warn) 8%, transparent); }
.topo--stage .ha-dot.up, .topo--stage .dot-up { background: var(--noc-good); }
.topo--stage .ha-dot.down, .topo--stage .dot-down { background: var(--noc-bad); }
.topo--stage .lldp-ip, .topo--stage .lldp-ap { color: var(--noc-flow); }
.topo--stage .lldp-phone { color: var(--noc-good); }
.topo--stage .lldp-camera { color: var(--noc-warn); }
.topo--stage .lldp-group-head:hover { background: var(--noc-glass-2); }
.topo--stage .if-scroll { max-block-size: 46vh; }
.topo--stage .if-table { table-layout: fixed; font-family: 'IBM Plex Mono', monospace; font-size: 11.5px; }
.topo--stage .if-table th:first-child { inline-size: 34%; }
.topo--stage .if-table td { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.if-sep { margin-inline: 2px; color: var(--noc-ink-3); }
.topo--stage .if-table th { background: var(--noc-card); border-color: var(--noc-line); font-family: 'IBM Plex Sans', sans-serif; font-weight: 500; color: var(--noc-ink-3); }
.topo--stage .if-table td { border-color: var(--noc-line); color: var(--noc-ink); }
.topo--stage .if-table .bad, .topo--stage .if-x { color: var(--noc-bad); }
.topo--stage .if-table .warnv { color: var(--noc-warn); }
.topo--stage .topo-layer.ls-up { color: var(--noc-good); background: var(--noc-good-soft); border-color: transparent; }
.topo--stage .topo-layer.ls-down { color: var(--noc-bad); background: color-mix(in srgb, var(--noc-bad) 14%, transparent); border-color: transparent; }
.topo--stage .topo-layer.ls-degraded { color: var(--noc-warn); background: color-mix(in srgb, var(--noc-warn) 14%, transparent); border-color: transparent; }
.topo--stage .topo-layer.ls-unknown { color: var(--noc-ink-2); background: var(--noc-glass-2); border-color: transparent; }
.topo--stage .topo-layers .topo-layer { padding: 5px 11px; font-weight: 500; }
.topo--stage .call-isp, .topo--stage .call-isp-label { color: var(--noc-ink-3); }

/* ── Links: port names and load ──────────────────────────────────────────── */
.eport { fill: var(--noc-ink-3); font-family: 'IBM Plex Mono', monospace; font-size: 9.5px; paint-order: stroke; stroke: var(--noc-canvas); stroke-width: 3px; }
.lod-far .eport, .lod-mid .eport { display: none; }
.topo-legend .is-l1 { background: #e3d23b; }
/* Colour by load. A down link stays red and dashed: state outranks load. */
.links-load .edge.up.ld-0 .wire { stroke: var(--noc-good); }
.links-load .edge.up.ld-1 .wire { stroke: #e3d23b; stroke-width: 2.6; }
.links-load .edge.up.ld-2 .wire { stroke: var(--noc-warn); stroke-width: 3; }
.links-load .edge.up.ld-3 .wire { stroke: var(--noc-bad); stroke-width: 3.4; }
.links-load .edge.up.ld-none .wire { stroke: var(--noc-mute); stroke-width: 1.4; stroke-dasharray: 2 6; opacity: .7; }
.links-load .edge.ld-none .flow-dot { display: none; }
.links-load .edge.up.ld-1 .elabel, .links-load .edge.up.ld-2 .elabel, .links-load .edge.up.ld-3 .elabel { fill: var(--noc-ink); }

/* ── Inspector tabs ──────────────────────────────────────────────────────── */
.ins-tabs { display: flex; gap: 4px; margin-block: 4px 14px; padding: 4px; border-radius: var(--nx-radius-note); background: var(--noc-track); }
.ins-tabs button { flex: 1; display: inline-flex; align-items: center; justify-content: center; gap: 6px; block-size: 34px; padding-inline: 10px; border: 0; border-radius: 10px; background: transparent; color: var(--noc-ink-2); font: 500 13px 'IBM Plex Sans', sans-serif; white-space: nowrap; cursor: pointer; }
.ins-tabs button:hover { color: var(--noc-ink); }
.ins-tabs button.is-on { background: var(--noc-card); color: var(--noc-ink); box-shadow: 0 1px 0 var(--noc-line); }
.ins-tabs button:focus-visible { outline: 2px solid var(--noc-good); outline-offset: 1px; }
.ins-badge { min-inline-size: 18px; block-size: 18px; padding-inline: 5px; border-radius: 9px; font: 600 11px/18px 'IBM Plex Mono', monospace; background: var(--noc-bad); color: #fff; }
.sn-metric-note { color: var(--noc-ink-3); font-weight: 400; }
</style>
