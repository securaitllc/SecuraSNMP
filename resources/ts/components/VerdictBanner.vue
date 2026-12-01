<script lang="ts" setup>
// The verdict of a check, said in one word and one sentence. No stock alert icon:
// the word, its colour and the stripe carry the meaning, the way a status board does.
const props = defineProps<{
  verdict: string
  score?: number | null
  title?: string
  subtitle?: string
}>()

const look = computed(() => ({
  dangerous: { word: 'Dangerous', tone: 'error' },
  malicious: { word: 'Dangerous', tone: 'error' },
  suspicious: { word: 'Suspicious', tone: 'warning' },
  incomplete: { word: 'Not checked', tone: 'warning' },
  safe: { word: 'No warning signs', tone: 'success' },
  clean: { word: 'No warning signs', tone: 'success' },
}[props.verdict] ?? { word: props.verdict, tone: 'secondary' }))
</script>

<template>
  <div class="verdict" :class="`verdict--${look.tone}`" role="status">
    <div class="verdict__main">
      <div class="verdict__word">{{ look.word }}</div>
      <div v-if="title" class="verdict__title">{{ title }}</div>
      <div v-if="subtitle" class="verdict__sub">{{ subtitle }}</div>
    </div>
    <div v-if="score !== null && score !== undefined" class="verdict__score">
      <div class="verdict__num">{{ score }}<span>/100</span></div>
      <div class="verdict__meter" :aria-label="`Risk ${score} out of 100`">
        <div class="verdict__fill" :style="{ inlineSize: `${Math.max(2, Math.min(100, score))}%` }" />
      </div>
      <div class="verdict__cap">risk</div>
    </div>
  </div>
</template>

<style scoped>
.verdict {
  --tone: var(--v-theme-secondary);
  display: flex; align-items: center; gap: 24px; flex-wrap: wrap;
  padding: 18px 22px;
  border: 1px solid rgba(var(--tone), 0.45);
  border-inline-start: 6px solid rgb(var(--tone));
  background: rgba(var(--tone), 0.08);
  border-radius: var(--nodus-radius);
}
.verdict--error { --tone: var(--v-theme-error); }
.verdict--warning { --tone: var(--v-theme-warning); }
.verdict--success { --tone: var(--v-theme-success); }
.verdict__main { flex: 1 1 320px; min-inline-size: 0; }
.verdict__word {
  color: rgb(var(--tone));
  font-size: 1.6rem; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase; line-height: 1.1;
}
.verdict__title { margin-block-start: 6px; font-size: 1rem; font-weight: 500; }
.verdict__sub { margin-block-start: 2px; font-size: 0.875rem; color: rgba(var(--v-theme-on-surface), 0.7); overflow-wrap: anywhere; }
.verdict__score { flex: 0 0 168px; }
.verdict__num { font-family: 'IBM Plex Mono', ui-monospace, monospace; font-size: 1.75rem; font-weight: 600; color: rgb(var(--tone)); line-height: 1; }
.verdict__num span { font-size: 0.9rem; color: rgba(var(--v-theme-on-surface), 0.55); margin-inline-start: 2px; }
.verdict__meter { margin-block-start: 8px; block-size: 6px; background: rgba(var(--v-theme-on-surface), 0.12); }
.verdict__fill { block-size: 100%; background: rgb(var(--tone)); }
.verdict__cap { margin-block-start: 4px; font-size: 0.7rem; letter-spacing: 0.08em; text-transform: uppercase; color: rgba(var(--v-theme-on-surface), 0.55); }
</style>
