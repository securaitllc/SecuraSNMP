<script setup lang="ts">
import { api } from '@/composables/useApi'
import { useAuthStore } from '@/stores/auth'
import type { IspTask } from '@/stores/ispTasks'
import { useIspTasksStore } from '@/stores/ispTasks'
import { formatDateTime } from '@/utils/datetime'

definePage({ meta: { layout: 'default' } })

// What Lumen asked us to do, read off its verified NORA replies. Help Desk and up claim
// a task, do the work, and close it with a note; the note lands on the circuit's
// troubleshooting timeline and, if ticked, is sent to Lumen on the ticket.

const auth = useAuthStore()
const store = useIspTasksStore()
const tab = ref<'open' | 'done'>('open')
const tasks = ref<IspTask[]>([])
const noraEnabled = ref(false)
const loading = ref(false)
const error = ref('')

async function load() {
  loading.value = true
  error.value = ''
  try {
    const r = await api<{ data: IspTask[], nora_enabled: boolean }>(`/api/isp-tasks${tab.value === 'done' ? '?state=done' : ''}`)
    tasks.value = r.data
    noraEnabled.value = r.nora_enabled
  }
  catch (e: any) { error.value = e?.data?.message ?? 'Could not load ISP tasks.' }
  finally { loading.value = false }
}
watch(tab, load)
onMounted(() => { if (auth.canTroubleshoot) load() })

function age(iso: string) {
  const m = Math.max(0, Math.floor((Date.now() - Date.parse(iso)) / 60000))
  if (m < 60) return `${m}m`
  if (m < 1440) return `${Math.floor(m / 60)}h ${m % 60}m`

  return `${Math.floor(m / 1440)}d`
}

async function after() {
  await load()
  store.refresh()
}

async function claim(t: IspTask) {
  try { await api(`/api/isp-tasks/${t.id}/claim`, { method: 'POST' }); await after() }
  catch (e: any) { error.value = e?.data?.message ?? 'Could not claim the task.' }
}

// ── Close (done / dismiss) drawer ───────────────────────────────────────
const closing = ref<IspTask | null>(null)
const closeMode = ref<'done' | 'dismiss'>('done')
const note = ref('')
const tellLumen = ref(true)
const saving = ref(false)
const closeError = ref('')
const drawerOpen = computed({ get: () => !!closing.value, set: (v) => { if (!v) closing.value = null } })

function openClose(t: IspTask, mode: 'done' | 'dismiss') {
  closing.value = t
  closeMode.value = mode
  note.value = ''
  tellLumen.value = noraEnabled.value && mode === 'done'
  closeError.value = ''
}
async function saveClose() {
  if (!closing.value) return
  saving.value = true
  closeError.value = ''
  try {
    const r = await api<{ warning?: string | null }>(`/api/isp-tasks/${closing.value.id}/${closeMode.value}`, { method: 'POST', body: { note: note.value, tell_lumen: closeMode.value === 'done' && tellLumen.value } })
    if (r?.warning) error.value = r.warning
    closing.value = null
    await after()
  }
  catch (e: any) { closeError.value = e?.data?.message ?? 'Could not save.' }
  finally { saving.value = false }
}

// ── Information draft drawer (provide_info) ─────────────────────────────
const drafting = ref<IspTask | null>(null)
const subject = ref('')
const body = ref('')
const sendError = ref('')
const draftOpen = computed({ get: () => !!drafting.value, set: (v) => { if (!v) drafting.value = null } })
const blanks = computed(() => (body.value.match(/PLEASE FILL IN/g) ?? []).length)

function openDraft(t: IspTask) {
  drafting.value = t
  subject.value = t.draft_subject ?? ''
  body.value = t.draft_body ?? ''
  sendError.value = ''
}
async function sendDraft() {
  if (!drafting.value) return
  saving.value = true
  sendError.value = ''
  try {
    await api(`/api/isp-tasks/${drafting.value.id}/send`, { method: 'POST', body: { subject: subject.value, body: body.value } })
    drafting.value = null
    await after()
  }
  catch (e: any) { sendError.value = e?.data?.message ?? 'Send failed.' }
  finally { saving.value = false }
}
</script>

<template>
  <div>
    <div class="page-head">
      <div>
        <h4 class="text-h4 mb-1">ISP Tasks</h4>
        <p class="text-body-2 text-medium-emphasis mb-0">What Lumen asked us to do in its email replies. Claim it, do it, close it with a note.</p>
      </div>
      <VBtn variant="text" icon="ri-refresh-line" :loading="loading" @click="load" />
    </div>

    <VAlert v-if="!auth.canTroubleshoot" type="info" variant="tonal">ISP tasks are for Help Desk and up.</VAlert>

    <template v-else>
      <VAlert v-if="error" type="warning" variant="tonal" density="compact" class="mb-3" closable @click:close="error = ''">{{ error }}</VAlert>

      <div class="list-pills mb-3">
        <VBtn size="small" :variant="tab === 'open' ? 'flat' : 'text'" :color="tab === 'open' ? 'primary' : undefined" @click="tab = 'open'">
          Open <span class="mono ms-1">{{ store.open }}</span>
        </VBtn>
        <VBtn size="small" :variant="tab === 'done' ? 'flat' : 'text'" :color="tab === 'done' ? 'primary' : undefined" @click="tab = 'done'">Closed</VBtn>
      </div>

      <div class="it-list">
        <div v-if="!tasks.length" class="pa-6 text-medium-emphasis text-body-2">
          {{ tab === 'open' ? 'Nothing Lumen is waiting on us for.' : 'No closed tasks yet.' }}
        </div>

        <div v-for="t in tasks" :key="t.id" class="it-row" :class="`it-row--${t.status}`">
          <div class="it-main">
            <div class="d-flex flex-wrap align-center ga-2">
              <strong class="it-title">{{ t.title }}</strong>
              <VChip v-if="t.status === 'claimed'" size="x-small" label variant="tonal" color="info">{{ t.claimer?.name ?? 'someone' }} on it</VChip>
              <VChip v-if="t.status === 'done'" size="x-small" label variant="tonal" color="success">done</VChip>
              <VChip v-if="t.status === 'dismissed'" size="x-small" label variant="tonal">dismissed</VChip>
            </div>
            <div v-if="t.detail" class="it-quote">“{{ t.detail }}”</div>
            <div class="it-meta">
              <template v-if="t.circuit">
                <RouterLink :to="`/circuits?circuit=${t.circuit.id}`">{{ t.circuit.site?.name ?? '—' }}</RouterLink>
                · <span class="mono">{{ t.circuit.isp_name }} {{ t.circuit.circuit_id }}</span>
              </template>
              <template v-if="t.ticket_number"> · ticket <span class="mono">#{{ t.ticket_number }}</span></template>
              · asked {{ formatDateTime(t.created_at) }}<template v-if="tab === 'open'"> ({{ age(t.created_at) }} ago)</template>
            </div>
            <div v-if="t.done_note" class="it-done">
              {{ t.done_by_name ?? '—' }} · {{ t.done_at ? formatDateTime(t.done_at) : '' }} — {{ t.done_note }}
            </div>
          </div>

          <div v-if="tab === 'open'" class="it-actions">
            <VBtn v-if="t.status === 'open'" size="small" variant="tonal" color="primary" @click="claim(t)">Claim</VBtn>
            <VBtn v-if="t.kind === 'provide_info'" size="small" variant="flat" color="primary" prepend-icon="ri-mail-send-line" @click="openDraft(t)">Review &amp; send</VBtn>
            <VBtn v-else size="small" variant="flat" color="primary" prepend-icon="ri-check-line" @click="openClose(t, 'done')">Done</VBtn>
            <VBtn size="small" variant="text" @click="openClose(t, 'dismiss')">Dismiss</VBtn>
          </div>
        </div>
      </div>
    </template>

    <!-- Close a task -->
    <VDialog v-model="drawerOpen" transition="slide-x-reverse-transition" content-class="nodus-drawer">
      <VCard v-if="closing">
        <VCardTitle class="d-flex align-center ga-2">
          <span>{{ closeMode === 'done' ? 'Close task' : 'Dismiss task' }}</span>
          <VSpacer />
          <VBtn icon="ri-close-line" variant="text" size="small" @click="closing = null" />
        </VCardTitle>
        <VCardText>
          <div class="text-body-2 font-weight-medium mb-1">{{ closing.title }}</div>
          <div v-if="closing.detail" class="it-quote mb-4">“{{ closing.detail }}”</div>
          <VTextarea
            v-model="note"
            :label="closeMode === 'done' ? 'What was done' : 'Why it does not apply'"
            :placeholder="closeMode === 'done' ? 'Rebooted the cable modem at 12:40, all lights green, site back online.' : 'Lumen did this remotely.'"
            rows="4" auto-grow counter="2000" maxlength="2000"
          />
          <template v-if="closeMode === 'done'">
            <VCheckbox v-model="tellLumen" :disabled="!noraEnabled" hide-details density="compact" label="Tell Lumen on the ticket (sends this note to NORA)" />
            <div v-if="!noraEnabled" class="text-caption text-medium-emphasis">NORA sending is off, so nothing goes to Lumen.</div>
          </template>
          <p class="text-caption text-medium-emphasis mt-3 mb-0">The note goes on the circuit's troubleshooting timeline.</p>
          <VAlert v-if="closeError" type="error" variant="tonal" density="compact" class="mt-3">{{ closeError }}</VAlert>
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn variant="text" @click="closing = null">Cancel</VBtn>
          <VBtn color="primary" variant="flat" :loading="saving" :disabled="!note.trim()" @click="saveClose">{{ closeMode === 'done' ? 'Close task' : 'Dismiss' }}</VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- Send the information Lumen asked for -->
    <VDialog v-model="draftOpen" transition="slide-x-reverse-transition" content-class="nodus-drawer">
      <VCard v-if="drafting">
        <VCardTitle class="d-flex align-center ga-2">
          <VIcon icon="ri-mail-send-line" size="18" />
          <span>Send Lumen the information</span>
          <VSpacer />
          <VBtn icon="ri-close-line" variant="text" size="small" @click="drafting = null" />
        </VCardTitle>
        <VCardText>
          <div v-if="drafting.detail" class="it-quote mb-3">{{ drafting.detail }}</div>
          <VAlert v-if="blanks" type="warning" variant="tonal" density="compact" class="mb-3">
            Fill in {{ blanks }} line{{ blanks === 1 ? '' : 's' }} marked PLEASE FILL IN. Nodus did not have that on file.
          </VAlert>
          <VAlert v-if="!noraEnabled" type="warning" variant="tonal" density="compact" class="mb-3">NORA sending is off. You can review the draft, but it cannot be sent.</VAlert>
          <VTextField v-model="subject" label="Subject" class="mb-3" />
          <VTextarea v-model="body" label="Message" rows="12" auto-grow class="mono-area" />
          <VAlert v-if="sendError" type="error" variant="tonal" density="compact" class="mt-3">{{ sendError }}</VAlert>
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn variant="text" @click="drafting = null">Cancel</VBtn>
          <VBtn color="primary" variant="flat" prepend-icon="ri-send-plane-line" :loading="saving" :disabled="!!blanks || !noraEnabled || !subject.trim() || !body.trim()" @click="sendDraft">Send to NORA</VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </div>
</template>

<style scoped>
.it-list { border: 1px solid var(--nodus-rule); }
.it-row { display: flex; gap: 16px; align-items: flex-start; padding: 12px 16px; border-block-end: 1px solid var(--nodus-rule); border-inline-start: 3px solid rgb(var(--v-theme-warning)); }
.it-row:last-child { border-block-end: none; }
.it-row--claimed { border-inline-start-color: rgb(var(--v-theme-info)); }
.it-row--done { border-inline-start-color: rgb(var(--v-theme-success)); }
.it-row--dismissed { border-inline-start-color: var(--nodus-rule); }
.it-main { flex: 1; min-width: 0; }
.it-title { font-size: 13px; }
.it-quote { margin-block-start: 4px; font-size: 12.5px; line-height: 1.5; padding-inline-start: 10px; border-inline-start: 2px solid var(--nodus-rule); white-space: pre-wrap; }
.it-meta { margin-block-start: 6px; font-size: 11.5px; color: var(--nodus-ink-dim); }
.it-done { margin-block-start: 6px; font-size: 12px; }
.it-actions { display: flex; flex-wrap: wrap; gap: 6px; justify-content: flex-end; flex-shrink: 0; }
.mono-area :deep(textarea) { font-family: 'IBM Plex Mono', ui-monospace, monospace; font-size: 12px; }
@media (max-width: 700px) {
  .it-row { flex-direction: column; }
  .it-actions { justify-content: flex-start; }
}
</style>
