<script setup lang="ts">
// Reusable category tab-strip for list pages (Devices / Sites / Circuits) —
// mirrors the Reports page: a coloured dot + label + live count per tab, the
// active tab flush against the surface card below it.
interface Tab { value: string | null, label: string, count?: number, color?: string }
defineProps<{ tabs: Tab[] }>()
const model = defineModel<string | null>()
</script>

<template>
  <div class="list-tabs">
    <button
      v-for="t in tabs"
      :key="t.label"
      type="button"
      class="list-tab"
      :class="{ 'list-tab--on': model === t.value }"
      @click="model = t.value"
    >
      <span v-if="t.color" class="list-tab__dot" :style="{ background: t.color }" />
      {{ t.label }}
      <span v-if="t.count !== undefined" class="list-tab__ct">{{ t.count }}</span>
    </button>
  </div>
</template>

<style scoped>
/* A rounded track; the open tab is a raised pill. Counts are mono and quiet. */
.list-tabs {
  display: inline-flex; flex-wrap: wrap; gap: 4px; padding: 4px; margin-block-end: 12px;
  border: 1px solid var(--noc-line); border-radius: 14px; background: var(--noc-glass-2);
}
.list-tab {
  display: inline-flex; align-items: center; gap: 8px;
  block-size: 34px; padding-inline: 14px;
  font-size: 13px; font-weight: 500;
  color: var(--noc-ink-2);
  border: 0; border-radius: 10px; background: transparent; cursor: pointer;
}
.list-tab:hover { color: var(--noc-ink); }
.list-tab:focus-visible { outline: 2px solid rgb(var(--v-theme-primary)); outline-offset: 1px; }
.list-tab__dot { inline-size: 7px; block-size: 7px; border-radius: 50%; flex: none; }
.list-tab__ct {
  font-family: 'IBM Plex Mono', ui-monospace, monospace; font-size: 11.5px; font-weight: 500;
  color: var(--noc-ink-3);
}
.list-tab--on { background: var(--noc-card); color: var(--noc-ink); box-shadow: 0 0 0 1px var(--noc-line); }
.list-tab--on .list-tab__ct { color: var(--noc-ink-2); }
</style>
