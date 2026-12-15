<script setup lang="ts">
import { api } from '@/composables/useApi'
import { apiErrorMessage } from '@/composables/useApiError'
import { formatDateTime } from '@/utils/datetime'

// The troubleshooting log for one circuit, device or site ("rebooted the cable
// modem"). Append-only: Help Desk and up add entries, everyone reads them.
const props = withDefaults(defineProps<{
  endpoint: string
  canWrite?: boolean
  // Site timeline: say which circuit or device each entry is on.
  showTarget?: boolean
  placeholder?: string
}>(), { canWrite: false, showTarget: false, placeholder: 'What did you do? e.g. Rebooted the cable modem, link came back after 4 min.' })

interface Note {
  id: number
  body: string
  author: string
  created_at: string
  circuit: string | null
  device: string | null
}

const notes = ref<Note[]>([])
const loading = ref(false)
const body = ref('')
const saving = ref(false)
const error = ref('')

async function load() {
  loading.value = true
  try {
    notes.value = await api<Note[]>(props.endpoint)
  }
  catch {
    notes.value = []
  }
  finally {
    loading.value = false
  }
}

async function add() {
  if (!body.value.trim())
    return
  saving.value = true
  error.value = ''
  try {
    const note = await api<Note>(props.endpoint, { method: 'POST', body: { body: body.value } })
    notes.value = [note, ...notes.value]
    body.value = ''
  }
  catch (e) {
    error.value = apiErrorMessage(e, 'Could not save the note.')
  }
  finally {
    saving.value = false
  }
}

watch(() => props.endpoint, load, { immediate: true })
</script>

<template>
  <div class="ts-notes">
    <div v-if="canWrite" class="ts-notes__add mb-3">
      <VTextarea
        v-model="body"
        :placeholder="placeholder"
        rows="2"
        auto-grow
        counter="2000"
        maxlength="2000"
        density="compact"
        hide-details="auto"
        :error-messages="error"
      />
      <div class="d-flex justify-end mt-2">
        <VBtn size="small" :loading="saving" :disabled="!body.trim()" prepend-icon="ri-add-line" @click="add">
          Add note
        </VBtn>
      </div>
    </div>
    <div v-if="loading && !notes.length" class="text-medium-emphasis text-body-2">Loading…</div>
    <div v-else-if="!notes.length" class="text-medium-emphasis text-body-2">No troubleshooting notes yet.</div>
    <div v-for="n in notes" :key="n.id" class="ts-notes__item">
      <div class="text-caption text-medium-emphasis">
        {{ formatDateTime(n.created_at) }} · {{ n.author }}
        <template v-if="showTarget && n.circuit"> · circuit {{ n.circuit }}</template>
        <template v-else-if="showTarget && n.device"> · {{ n.device }}</template>
      </div>
      <div class="text-body-2 ts-notes__body">{{ n.body }}</div>
    </div>
  </div>
</template>

<style scoped>
.ts-notes__item {
  padding-block: 8px;
  border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}
.ts-notes__body {
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
</style>
