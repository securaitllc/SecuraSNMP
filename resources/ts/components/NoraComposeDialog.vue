<script setup lang="ts">
import { api } from '@/composables/useApi'
import { NORA_KINDS } from '@/utils/nora'

// NORA compose. What is shown is exactly what is sent. Used from the circuit page and
// from the dashboard's alarm detail, so a down circuit can be ticketed where it is seen.

// `note` starts the operator's note, for a request that follows from something Lumen sent.
const props = defineProps<{ modelValue: boolean, circuitId: number | null, kind: string, note?: string }>()
const emit = defineEmits<{ 'update:modelValue': [value: boolean], 'sent': [] }>()

interface NoraPreview { enabled: boolean, to: string, from: string | null, subject: string, body: string, impact: string, gates: { corroborated: boolean, sustained: boolean, breaker: boolean, warnings: string[], carrier_down: number, carrier_total: number } }

const kind = ref(props.kind)
const impact = ref<'low' | 'medium' | 'high' | 'critical'>('medium')
const note = ref('')
const preview = ref<NoraPreview | null>(null)
const subject = ref('')
const body = ref('')
const loading = ref(false)
const sending = ref(false)
const error = ref('')

const open = computed({ get: () => props.modelValue, set: v => emit('update:modelValue', v) })

watch(() => props.modelValue, (isOpen) => {
  if (!isOpen)
    return
  kind.value = props.kind
  note.value = props.note ?? ''
  error.value = ''
  preview.value = null
  load()
})

async function load() {
  if (!props.circuitId)
    return
  loading.value = true
  try {
    const q = new URLSearchParams({ kind: kind.value, impact: impact.value, note: note.value })
    const p = await api<NoraPreview>(`/api/circuits/${props.circuitId}/nora/preview?${q}`)
    preview.value = p
    subject.value = p.subject
    body.value = p.body
    impact.value = p.impact as typeof impact.value
  }
  catch (e: any) { error.value = e?.data?.message ?? e?.message ?? 'Could not build the email.' }
  finally { loading.value = false }
}

async function send() {
  if (!props.circuitId)
    return
  sending.value = true
  error.value = ''
  try {
    await api(`/api/circuits/${props.circuitId}/nora/send`, { method: 'POST', body: { kind: kind.value, impact: impact.value, subject: subject.value, body: body.value, note: note.value } })
    open.value = false
    emit('sent')
  }
  catch (e: any) { error.value = e?.data?.message ?? e?.message ?? 'Send failed.' }
  finally { sending.value = false }
}
</script>

<template>
  <VDialog v-model="open" transition="slide-x-reverse-transition" content-class="nodus-drawer">
    <VCard>
      <VCardTitle class="d-flex align-center ga-2">
        <VIcon icon="ri-mail-send-line" size="18" />
        <span>Email Lumen NORA</span>
        <VSpacer />
        <VBtn icon="ri-close-line" variant="text" size="small" @click="open = false" />
      </VCardTitle>
      <VCardText>
        <div class="d-flex flex-wrap ga-3 mb-3">
          <VSelect v-model="kind" :items="NORA_KINDS" label="Request" density="compact" variant="outlined" hide-details style="max-width: 300px;" @update:model-value="load" />
          <VSelect v-if="['open_ticket', 'check_service', 'add_note'].includes(kind)" v-model="impact" :items="['low', 'medium', 'high', 'critical']" label="Business impact" density="compact" variant="outlined" hide-details style="max-width: 180px;" @update:model-value="load" />
        </div>
        <VAlert v-if="preview && !preview.enabled" type="warning" variant="tonal" density="compact" class="mb-3">
          Sending is off (<code>NORA_ENABLED</code>). Register the NOC mailbox with Lumen SMCM, then enable it. You can still review the draft.
        </VAlert>
        <VAlert v-for="(w, i) in preview?.gates.warnings ?? []" :key="i" :type="preview?.gates.breaker && i === 0 ? 'error' : 'warning'" variant="tonal" density="compact" class="mb-2">{{ w }}</VAlert>
        <VTextField v-model="subject" label="Subject" density="compact" variant="outlined" class="mb-2" :loading="loading" />
        <VTextarea v-model="body" label="Message" variant="outlined" rows="14" class="ce-mono" :loading="loading" auto-grow />
        <VTextField v-model="note" label="Add a note (regenerates the draft)" density="compact" variant="outlined" class="mt-1" @change="load" />
        <div class="text-caption text-disabled mt-1">To {{ preview?.to ?? 'NORA@lumen.com' }} · from {{ preview?.from ?? '—' }}</div>
        <VAlert v-if="error" type="error" variant="tonal" density="compact" class="mt-2">{{ error }}</VAlert>
      </VCardText>
      <VCardActions>
        <VSpacer />
        <VBtn variant="text" @click="open = false">Cancel</VBtn>
        <VBtn color="primary" variant="flat" :disabled="!preview?.enabled || loading" :loading="sending" prepend-icon="ri-send-plane-line" @click="send">Send to NORA</VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
