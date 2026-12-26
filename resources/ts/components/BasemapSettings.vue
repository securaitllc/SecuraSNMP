<script setup lang="ts">
import { api } from '@/composables/useApi'
import { apiErrorMessage } from '@/composables/useApiError'

// The street tiles come from CARTO, which stamps "API KEY REQUIRED" across them
// when fetched without a key. Admins set the key here, from the map it affects.
const open = defineModel<boolean>({ default: false })
const emit = defineEmits<{ changed: [] }>()

interface MapSettings { provider: string, has_key: boolean, masked_key: string | null }
const settings = ref<MapSettings | null>(null)
const keyInput = ref('')
const saving = ref(false)
const testMsg = ref('')
const testOk = ref(false)

watch(open, async (on) => {
  if (!on)
    return
  keyInput.value = ''
  testMsg.value = ''
  settings.value = await api<MapSettings>('/api/map-settings').catch(() => null)
})

async function save() {
  saving.value = true
  testMsg.value = ''
  try {
    // Blank means "keep the existing key"; the API treats it that way too.
    settings.value = await api<MapSettings>('/api/map-settings', { method: 'PUT', body: { api_key: keyInput.value } })
    keyInput.value = ''
    emit('changed')
  }
  catch (e) {
    testOk.value = false
    testMsg.value = apiErrorMessage(e, 'Could not save the key.')
  }
  finally {
    saving.value = false
  }
}

async function clearKey() {
  saving.value = true
  try {
    settings.value = await api<MapSettings>('/api/map-settings', { method: 'PUT', body: { clear_key: true } })
    emit('changed')
  }
  catch (e) {
    testOk.value = false
    testMsg.value = apiErrorMessage(e, 'Could not remove the key.')
  }
  finally {
    saving.value = false
  }
}

async function test() {
  saving.value = true
  try {
    const r = await api<{ ok: boolean, message: string }>('/api/map-settings/test', { method: 'POST' })

    testOk.value = r.ok
    testMsg.value = r.message
  }
  catch (e) {
    testOk.value = false
    testMsg.value = apiErrorMessage(e, 'Could not test the key.')
  }
  finally {
    saving.value = false
  }
}
</script>

<template>
  <VDialog
    v-model="open"
    transition="slide-x-reverse-transition"
    content-class="nodus-drawer nodus-drawer--sm"
    scrollable
  >
    <VCard>
      <VCardItem>
        <template #append>
          <VBtn icon="ri-close-line" variant="text" size="small" aria-label="Close" @click="open = false" />
        </template>
        <VCardTitle class="d-flex align-center ga-2">
          <VIcon
            icon="ri-map-2-line"
            size="20"
          />Basemap
        </VCardTitle>
      </VCardItem>
      <VCardText>
        <p class="text-body-2 text-medium-emphasis mb-4">
          CARTO stamps <strong>API KEY REQUIRED</strong> across street tiles fetched without a key.
          Add a free key from
          <a
            href="https://carto.com/basemaps/apikey"
            target="_blank"
            rel="noopener"
          >carto.com/basemaps/apikey</a>
          to get clean tiles. Without one the map still works, with the watermark.
        </p>

        <VAlert
          v-if="settings && !settings.has_key"
          type="warning"
          variant="tonal"
          density="compact"
          class="mb-4"
        >
          No key saved. Street tiles are watermarked.
        </VAlert>
        <VAlert
          v-else-if="settings?.masked_key"
          type="success"
          variant="tonal"
          density="compact"
          class="mb-4"
        >
          Key saved: <span class="mono">{{ settings.masked_key }}</span>
        </VAlert>

        <VTextField
          v-model="keyInput"
          label="CARTO API key"
          :placeholder="settings?.has_key ? 'Leave blank to keep the current key' : 'Paste the key from carto.com'"
          variant="outlined"
          density="comfortable"
          autocomplete="off"
        />

        <VAlert
          v-if="testMsg"
          :type="testOk ? 'success' : 'warning'"
          variant="tonal"
          density="compact"
          class="mt-3"
        >
          {{ testMsg }}
        </VAlert>
      </VCardText>
      <VCardActions class="px-4 pb-4 ga-2">
        <VBtn
          variant="text"
          :disabled="saving || !settings?.has_key"
          @click="test"
        >
          Test
        </VBtn>
        <VBtn
          v-if="settings?.has_key"
          variant="text"
          color="error"
          :disabled="saving"
          @click="clearKey"
        >
          Remove
        </VBtn>
        <VSpacer />
        <VBtn
          variant="text"
          :disabled="saving"
          @click="open = false"
        >
          Close
        </VBtn>
        <VBtn
          color="primary"
          variant="flat"
          :loading="saving"
          :disabled="!keyInput"
          @click="save"
        >
          Save
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
