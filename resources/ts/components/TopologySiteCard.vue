<script setup lang="ts">
import type { OrgTopologySite } from '@/types/models'
import { NODE_GLYPH_BOX, nodeGlyphs } from '@/utils/nodeGlyphs'

const props = defineProps<{ site: OrgTopologySite; compact?: boolean }>()

const emit = defineEmits<{ (e: 'open', id: number): void }>()

// A site with nothing monitored has no fault on record, which is not the same as
// healthy. It is drawn grey and says so.
const unmonitored = computed(() => props.site.state === 'up' && !props.site.device_count)
const chainIcons = ['cloud', 'gw', 'edge', 'switch'] as const

// A site whose only problems are on devices inside a maintenance window is neither
// red nor green. Green would be a lie — those devices really are down — so it gets
// its own neutral tone and says so in words.
const toneOf = (state: string) =>
  state === 'crit' ? 'error' : state === 'warn' ? 'warning' : state === 'maint' ? 'secondary' : 'success'
</script>

<template>
  <button
    type="button"
    class="site-card"
    :class="[site.state, { empty: unmonitored, compact }]"
    @click="emit('open', site.id)"
  >
    <span class="site-card__top">
      <b>{{ site.name }}</b>
      <span
        class="site-card__state"
        :class="`is-${toneOf(site.state)}`"
      ><i />{{ unmonitored ? 'Not monitored' : site.state === 'crit' ? 'Down' : site.state === 'warn' ? 'Degraded' : site.state === 'maint' ? 'Maintenance' : 'Healthy' }}</span>
    </span>
    <span
      v-if="compact"
      class="site-card__mini"
    >{{ unmonitored ? 'Not monitored' : `${site.device_count} devices` }}</span>
    <template v-else>
      <span class="site-card__addr">{{ site.address ?? 'No address' }}</span>
      <span class="chain">
        <template
          v-for="(ic, i) in chainIcons"
          :key="ic"
        >
          <span
            class="chain-node"
            :class="{ dn: site.chain[ic] }"
          >
            <svg
              width="16"
              height="16"
              :viewBox="`0 0 ${NODE_GLYPH_BOX} ${NODE_GLYPH_BOX}`"
            ><path
              :d="nodeGlyphs[ic]"
              fill="currentColor"
            /></svg>
          </span>
          <span
            v-if="i < chainIcons.length - 1"
            class="chain-link"
            :class="{ dn: site.chain[ic] }"
          />
        </template>
      </span>
      <span class="site-foot">
        <span class="site-foot__sum">{{ unmonitored ? 'No devices are monitored here' : site.summary }}</span>
        <span class="site-foot__count">{{ site.device_count }} devices</span>
      </span>
      <span
        v-if="site.hub_inferred"
        class="site-card__note"
        title="Hub inferred from the branch's SD-WAN tunnels. No hub is set on this site."
      >Hub worked out from its tunnels</span>
    </template>
  </button>
</template>

<style scoped>
/* Drawn on the shared nx-skin tokens. Severity is the colour: red down, amber
   degraded, grey for planned maintenance (the devices are down, nobody is called). */
.site-card {
  display: flex; flex-direction: column; gap: 4px; inline-size: 100%; block-size: 100%; padding: 18px 20px; text-align: start;
  border: 1px solid var(--noc-line); border-radius: var(--nx-radius-lg); background: var(--noc-glass); box-shadow: var(--noc-shadow);
  font: inherit; color: var(--noc-ink); cursor: pointer; transition: transform .12s, border-color .15s;
}
.site-card:hover { transform: translateY(-2px); border-color: var(--noc-ink-3); }
.site-card:focus-visible { outline: 2px solid var(--noc-good); outline-offset: 2px; }
.site-card.crit { border-color: color-mix(in srgb, var(--noc-bad) 55%, transparent); background: color-mix(in srgb, var(--noc-bad) 7%, var(--noc-glass)); }
.site-card.warn { border-color: color-mix(in srgb, var(--noc-warn) 50%, transparent); }
.site-card.maint { border-style: dashed; }
.site-card__top { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; }
.site-card__top b { font-size: 16px; font-weight: 500; letter-spacing: -0.01em; line-height: 1.25; }
.site-card__state { flex: none; display: inline-flex; align-items: center; gap: 6px; font-size: 12px; color: var(--noc-ink-2); }
.site-card__state i { inline-size: 8px; block-size: 8px; border-radius: 50%; background: var(--noc-good); }
.site-card__state.is-error { color: var(--noc-bad); }
.site-card__state.is-error i { background: var(--noc-bad); }
.site-card__state.is-warning { color: var(--noc-warn); }
.site-card__state.is-warning i { background: var(--noc-warn); }
.site-card__state.is-secondary i { background: var(--noc-mute); }
.site-card__addr { font-size: 12px; color: var(--noc-ink-3); }
.chain { display: flex; align-items: center; gap: 6px; margin-block: 16px 14px; }
.chain-node {
  flex: none; display: grid; place-items: center; inline-size: 34px; block-size: 34px; border-radius: 50%;
  border: 1.5px solid var(--noc-good); background: var(--noc-good-soft); color: var(--noc-good);
}
.chain-node.dn { border-color: var(--noc-bad); background: color-mix(in srgb, var(--noc-bad) 16%, transparent); color: var(--noc-bad); box-shadow: 0 0 0 5px color-mix(in srgb, var(--noc-bad) 10%, transparent); }
.chain-link { flex: 1; block-size: 2px; border-radius: 2px; background: color-mix(in srgb, var(--noc-good) 55%, transparent); }
.chain-link.dn { background: repeating-linear-gradient(90deg, var(--noc-bad) 0 5px, transparent 5px 10px); }
.site-card.maint .chain-node.dn { border-color: var(--noc-mute); background: var(--noc-glass-2); color: var(--noc-mute); box-shadow: none; }
.site-card.maint .chain-link.dn { background: repeating-linear-gradient(90deg, var(--noc-mute) 0 5px, transparent 5px 10px); }
.site-card.empty .site-card__state i { background: var(--noc-mute); }
.site-card.empty .chain-node { border-color: var(--noc-mute); background: var(--noc-glass-2); color: var(--noc-mute); }
.site-card.empty .chain-link { background: var(--noc-track); }
/* A healthy site in a mixed list is one line: there is nothing to read on it. */
.site-card.compact { block-size: auto; min-block-size: 0; align-self: start; flex-direction: row; align-items: center; gap: 12px; padding: 12px 16px; border-radius: 16px; box-shadow: none; }
.site-card.compact .site-card__top { flex: 1; min-inline-size: 0; flex-direction: row-reverse; justify-content: flex-end; align-items: center; gap: 10px; }
.site-card.compact .site-card__top b { font-size: 14px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.site-card.compact .site-card__state { font-size: 0; gap: 0; }
.site-card__mini { flex: none; font-family: 'IBM Plex Mono', monospace; font-size: 11px; color: var(--noc-ink-3); }
.site-foot { display: flex; align-items: flex-end; justify-content: space-between; gap: 12px; margin-block-start: auto; }
.site-foot__sum { font-size: 12.5px; line-height: 1.4; color: var(--noc-ink-2); }
.site-card.crit .site-foot__sum { color: var(--noc-ink); }
.site-foot__count { flex: none; white-space: nowrap; font-family: 'IBM Plex Mono', monospace; font-size: 11px; color: var(--noc-ink-3); }
.site-card__note { margin-block-start: 8px; font-size: 11px; color: var(--noc-ink-3); }
</style>
