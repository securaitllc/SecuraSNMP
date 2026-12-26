<script setup lang="ts">
import { api } from '@/composables/useApi'
import { apiErrorMessage } from '@/composables/useApiError'

// Site contacts go stale as managers change. The company directory is the source:
// its service center list is loaded here as a file, compared with what is on file,
// and applied only after the differences have been read.
const open = defineModel<boolean>({ default: false })
const emit = defineEmits<{ applied: [] }>()

interface Field { field: string, label: string, from: string | null, to: string | null }
interface Change { site_id: number, site: string, number: string | null, fields: Field[] }
interface Result { matched: number, unmatched_centers: number, sites_changed: number, roles_cleared: number, changes: Change[], applied: boolean }

const centers = ref<Record<string, unknown>[] | null>(null)
const fileName = ref('')
const result = ref<Result | null>(null)
const error = ref('')
const busy = ref(false)

watch(open, on => {
  if (on) {
    centers.value = null
    fileName.value = ''
    result.value = null
    error.value = ''
  }
})

// Only what the comparison reads leaves the browser: no home numbers, no IDs.
function slim(list: any[]): Record<string, unknown>[] {
  return list.map(c => ({
    serviceCenterNumber: String(c.serviceCenterNumber ?? ''),
    phoneNumber: c.phoneNumber ?? null,
    fax: c.fax ?? null,
    employees: (Array.isArray(c.employees) ? c.employees : []).map((e: any) => ({
      name: e.name ?? null, title: e.title ?? null, directNumber: e.directNumber ?? null, mobileNumber: e.mobileNumber ?? null, extension: e.extension ?? null,
    })),
  })).filter(c => c.serviceCenterNumber !== '')
}

async function onFile(files: File | File[] | null) {
  const file = Array.isArray(files) ? files[0] : files

  result.value = null
  error.value = ''
  centers.value = null
  if (!file)
    return
  fileName.value = file.name
  try {
    const raw = JSON.parse(await file.text())
    const list = Array.isArray(raw) ? raw : raw?.serviceCenterList

    if (!Array.isArray(list) || !list.length || list[0]?.serviceCenterNumber === undefined)
      throw new Error('shape')
    centers.value = slim(list)
    await run(false)
  }
  catch (e) {
    if (!error.value)
      error.value = 'This is not the directory\'s service center list. Nothing was read from it.'
  }
}

async function run(apply: boolean) {
  if (!centers.value)
    return
  busy.value = true
  error.value = ''
  try {
    result.value = await api<Result>('/api/sites/contacts/refresh', { method: 'POST', body: { centers: centers.value, apply } })
    if (apply)
      emit('applied')
  }
  catch (e) {
    error.value = apiErrorMessage(e, 'The comparison could not be made.')
  }
  finally {
    busy.value = false
  }
}
</script>

<template>
  <VDialog
    v-model="open"
    transition="slide-x-reverse-transition"
    content-class="nodus-drawer"
    scrollable
  >
    <VCard>
      <VCardItem>
        <template #append>
          <VBtn icon="ri-close-line" variant="text" size="small" aria-label="Close" @click="open = false" />
        </template>
        <VCardTitle class="d-flex align-center ga-2">
          <VIcon icon="ri-contacts-book-2-line" size="20" />Refresh site contacts
        </VCardTitle>
      </VCardItem>
      <VCardText>
        <p class="text-body-2 text-medium-emphasis mb-4">
          Load the service center list from the company directory. Nodus compares it with the
          contacts on file and shows the differences. Nothing changes until you press Apply.
          Only main phone, fax and the three managers are touched; a role the directory no
          longer lists is cleared.
        </p>

        <VFileInput
          label="Directory list (JSON file)"
          accept=".json,application/json"
          variant="outlined"
          density="comfortable"
          prepend-icon=""
          prepend-inner-icon="ri-file-list-3-line"
          :loading="busy && !result"
          @update:model-value="onFile"
        />

        <VAlert v-if="error" type="error" variant="tonal" density="compact" class="mb-4">
          {{ error }}
        </VAlert>

        <template v-if="result">
          <p class="dcr-sum">
            <b>{{ result.matched }}</b> sites matched ·
            <b>{{ result.sites_changed }}</b> {{ result.applied ? 'updated' : 'differ' }} ·
            <b>{{ result.roles_cleared }}</b> {{ result.applied ? 'managers removed' : 'managers to remove' }}
            <span v-if="result.unmatched_centers"> · {{ result.unmatched_centers }} directory centers have no site here and are left alone</span>
          </p>

          <VAlert v-if="result.applied" type="success" variant="tonal" density="compact" class="mb-4">
            Contacts updated on {{ result.sites_changed }} site{{ result.sites_changed === 1 ? '' : 's' }}.
          </VAlert>
          <VAlert v-else-if="!result.sites_changed" type="info" variant="tonal" density="compact" class="mb-4">
            The contacts on file already match the directory for the {{ result.matched }} matched sites.
          </VAlert>

          <div v-for="c in result.changes" :key="c.site_id" class="dcr-site">
            <div class="dcr-name">{{ c.site }}</div>
            <div v-for="f in c.fields" :key="f.field" class="dcr-field">
              <span class="dcr-label">{{ f.label }}</span>
              <span class="dcr-from" :class="{ 'is-empty': f.from === null }">{{ f.from ?? 'empty' }}</span>
              <VIcon icon="ri-arrow-right-line" size="14" />
              <span class="dcr-to" :class="{ 'is-cleared': f.to === null }">{{ f.to ?? 'removed' }}</span>
            </div>
          </div>
        </template>
      </VCardText>
      <VCardActions class="px-6 pb-5">
        <VSpacer />
        <VBtn variant="text" @click="open = false">
          {{ result?.applied ? 'Close' : 'Cancel' }}
        </VBtn>
        <VBtn
          v-if="result && !result.applied && result.sites_changed"
          variant="flat"
          :loading="busy"
          @click="run(true)"
        >
          Apply to {{ result.sites_changed }} site{{ result.sites_changed === 1 ? '' : 's' }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>

<style scoped>
.dcr-site { padding-block: 12px; border-block-start: 1px solid var(--noc-line); }
.dcr-name { font-weight: 600; margin-block-end: 6px; }
.dcr-field { display: grid; grid-template-columns: 170px 1fr 14px 1fr; gap: 10px; align-items: center; font-size: var(--nx-text); padding-block: 2px; }
.dcr-label { color: var(--noc-ink-3); }
.dcr-from { color: var(--noc-ink-3); text-decoration: line-through; overflow-wrap: anywhere; }
.dcr-from.is-empty { text-decoration: none; }
.dcr-sum { color: var(--noc-ink-2); margin-block: 4px 16px; }
.dcr-sum b { color: var(--noc-ink); font-weight: 600; }
.dcr-to { color: var(--noc-ink); overflow-wrap: anywhere; }
.dcr-to.is-cleared { color: var(--noc-warn); }
</style>
