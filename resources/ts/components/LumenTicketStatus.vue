<script setup lang="ts">
import { formatDateTime } from '@/utils/datetime'

// What Lumen last reported on a ticket, read from its NORA status reply. Only what
// Lumen wrote: the status line verbatim, plus its activity and next-action notes.

export interface LumenStatus {
  status: string
  stage: 'open' | 'field' | 'resolved'
  escalation: string | null
  team: string | null
  activity: string | null
  next_action: string | null
  reported_at?: string | null
}

const props = withDefaults(defineProps<{ s: LumenStatus, dense?: boolean }>(), { dense: false })

const open = ref(false)
// Colour is severity: still out = amber, Lumen says fixed = green.
const color = computed(() => props.s.stage === 'resolved' ? 'success' : 'warning')
// "Field — Open (Out-of-Service, Urgent)" → "Field — Open" where space is tight.
const short = computed(() => props.s.status.split('(')[0].trim() || props.s.status)
const meta = computed(() => [props.s.escalation && `Esc ${props.s.escalation.replace(/^level\s*/i, 'L')}`, props.s.team].filter(Boolean).join(' · '))
const tip = computed(() => [
  `Lumen: ${props.s.status}`,
  meta.value,
  props.s.reported_at ? `Reported ${formatDateTime(props.s.reported_at)}` : '',
  props.s.next_action ? `Next: ${props.s.next_action}` : '',
].filter(Boolean).join('\n'))
</script>

<template>
  <span v-if="dense" class="lts lts--dense" :title="tip">
    <VChip size="x-small" label variant="tonal" :color="color">{{ short }}</VChip>
  </span>

  <div v-else class="lts">
    <div class="lts__line">
      <span class="lts__src">Lumen</span>
      <VChip size="x-small" label variant="tonal" :color="color">{{ s.status }}</VChip>
      <span v-if="meta" class="lts__meta">{{ meta }}</span>
      <span v-if="s.reported_at" class="lts__meta mono">· {{ formatDateTime(s.reported_at) }}</span>
      <VBtn v-if="s.activity || s.next_action" size="x-small" variant="text" class="lts__more" @click.stop="open = !open">
        {{ open ? 'Less' : 'Details' }}
      </VBtn>
    </div>
    <div v-if="s.next_action && !open" class="lts__next">Next: {{ s.next_action }}</div>
    <div v-if="open" class="lts__body">
      <div v-if="s.activity"><span class="cap">Latest activity</span><p>{{ s.activity }}</p></div>
      <div v-if="s.next_action"><span class="cap">Next action</span><p>{{ s.next_action }}</p></div>
    </div>
  </div>
</template>

<style scoped>
.lts { font-size: 12px; }
.lts__line { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; }
.lts__src { font-weight: 600; }
.lts__meta { color: var(--nodus-ink-dim); }
.lts__more { margin-inline-start: auto; }
.lts__next { margin-block-start: 2px; color: var(--nodus-ink-dim); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.lts__body { margin-block-start: 6px; }
.lts__body p { margin: 2px 0 8px; white-space: pre-wrap; line-height: 1.5; }
.lts--dense { display: flex; max-width: 120px; margin-block-start: 2px; }
.lts--dense :deep(.v-chip) { max-width: 100%; }
.lts--dense :deep(.v-chip__content) { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
</style>
