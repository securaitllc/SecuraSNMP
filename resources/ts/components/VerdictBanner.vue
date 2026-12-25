<script lang="ts" setup>
// The verdict of a check, drawn the same way on every result screen: a risk ring,
// the verdict as a solid badge, one sentence, and a few counters. The word and its
// colour carry the meaning; no stock alert icon.
const props = defineProps<{
  verdict: string
  score?: number | null
  title?: string
  subtitle?: string
  stats?: { label: string, value: number | string, tone?: 'bad' | 'warn' | 'ok' }[]
}>()

const look = computed(() => ({
  dangerous: { word: 'Dangerous', tone: 'error' },
  malicious: { word: 'Dangerous', tone: 'error' },
  suspicious: { word: 'Suspicious', tone: 'warning' },
  incomplete: { word: 'Not checked', tone: 'warning' },
  unchecked: { word: 'Not checked', tone: 'secondary' },
  safe: { word: 'No warning signs', tone: 'success' },
  clean: { word: 'No warning signs', tone: 'success' },
}[props.verdict] ?? { word: props.verdict, tone: 'secondary' }))

const hasScore = computed(() => props.score !== null && props.score !== undefined)
const R = 52
const C = 2 * Math.PI * R
const dash = computed(() => `${(Math.max(0, Math.min(100, props.score ?? 0)) / 100) * C} ${C}`)
</script>

<template>
  <div class="verdict" :class="`verdict--${look.tone}`" role="status">
    <div class="verdict__ring" :aria-label="hasScore ? `Risk ${score} out of 100` : 'No risk score'">
      <svg viewBox="0 0 120 120" aria-hidden="true">
        <circle cx="60" cy="60" :r="R" class="verdict__track" />
        <circle v-if="hasScore" cx="60" cy="60" :r="R" class="verdict__fill" :stroke-dasharray="dash" transform="rotate(-90 60 60)" />
      </svg>
      <div class="verdict__num">{{ hasScore ? score : '—' }}<small>risk</small></div>
    </div>

    <div class="verdict__main">
      <span class="verdict__badge"><span class="verdict__dot" />{{ look.word }}</span>
      <div v-if="title" class="verdict__title">{{ title }}</div>
      <div v-if="subtitle" class="verdict__sub">{{ subtitle }}</div>
    </div>

    <div v-if="stats?.length" class="verdict__stats">
      <div v-for="s in stats" :key="s.label" class="verdict__stat" :class="s.tone && `verdict__stat--${s.tone}`">
        <b>{{ s.value }}</b>{{ s.label }}
      </div>
    </div>

    <div v-if="$slots.default" class="verdict__action"><slot /></div>
  </div>
</template>

<style scoped>
.verdict {
  --tone: var(--v-theme-secondary);
  display: flex; align-items: center; gap: 24px 28px; flex-wrap: wrap;
  padding: 20px 24px;
  border: 1px solid rgba(var(--tone), 0.38);
  background: linear-gradient(90deg, rgba(var(--tone), 0.15), rgba(var(--tone), 0.03) 60%);
  border-radius: var(--nodus-radius);
}
.verdict--error { --tone: var(--v-theme-error); }
.verdict--warning { --tone: var(--v-theme-warning); }
.verdict--success { --tone: var(--v-theme-success); }

.verdict__ring { position: relative; flex: 0 0 auto; inline-size: 112px; block-size: 112px; }
.verdict__ring svg { inline-size: 100%; block-size: 100%; }
.verdict__track { fill: none; stroke: rgba(var(--v-theme-on-surface), 0.1); stroke-width: 10; }
.verdict__fill { fill: none; stroke: rgb(var(--tone)); stroke-width: 10; }
.verdict__num {
  position: absolute; inset: 0; display: grid; place-content: center; text-align: center; line-height: 1;
  font-family: 'IBM Plex Mono', ui-monospace, monospace; font-size: 28px; font-weight: 600; color: rgb(var(--tone));
}
.verdict__num small {
  display: block; margin-block-start: 4px; font-size: 10px; letter-spacing: 0.12em; text-transform: uppercase;
  color: rgba(var(--v-theme-on-surface), 0.55);
}

.verdict__main { flex: 1 1 300px; min-inline-size: 0; }
.verdict__badge {
  display: inline-flex; align-items: center; gap: 8px; padding: 4px 12px;
  background: rgb(var(--tone)); color: rgb(var(--v-theme-surface));
  font-size: 13px; font-weight: 700; letter-spacing: 0.08em; text-transform: uppercase;
}
.verdict__dot { inline-size: 8px; block-size: 8px; border-radius: 50%; background: currentcolor; }
.verdict__title { margin-block-start: 10px; font-size: 1.3rem; font-weight: 600; color: rgb(var(--tone)); overflow-wrap: anywhere; }
.verdict__sub { margin-block-start: 4px; font-size: 13.5px; color: rgba(var(--v-theme-on-surface), 0.72); overflow-wrap: anywhere; }

.verdict__stats { display: flex; gap: 10px; flex-wrap: wrap; }
.verdict__stat {
  min-inline-size: 84px; padding: 10px 12px; text-align: center;
  font-size: 11px; letter-spacing: 0.06em; text-transform: uppercase; color: rgba(var(--v-theme-on-surface), 0.65);
  background: rgba(var(--v-theme-on-surface), 0.05);
}
.verdict__stat b { display: block; font-family: 'IBM Plex Mono', ui-monospace, monospace; font-size: 24px; letter-spacing: 0; color: rgb(var(--v-theme-on-surface)); }
.verdict__stat--bad b { color: rgb(var(--v-theme-error)); }
.verdict__stat--warn b { color: rgb(var(--v-theme-warning)); }
.verdict__stat--ok b { color: rgb(var(--v-theme-success)); }
.verdict__action { flex: 0 0 auto; }

@media (max-width: 600px) {
  .verdict { padding: 16px; gap: 16px; }
  .verdict__ring { inline-size: 88px; block-size: 88px; }
  .verdict__num { font-size: 22px; }
}
</style>
