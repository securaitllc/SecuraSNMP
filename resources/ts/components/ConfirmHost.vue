<script setup lang="ts">
// The one confirmation dialog of the app; see composables/useConfirm.ts.
const open = computed({
  get: () => confirmRequest.value !== null,
  // Esc and a click outside both mean "no".
  set: (v: boolean) => { if (!v) answerConfirm(false) },
})
</script>

<template>
  <VDialog v-model="open" max-width="440">
    <VCard v-if="confirmRequest" class="nx-confirm" :title="confirmRequest.title">
      <template #append>
        <VBtn icon="ri-close-line" variant="text" size="small" aria-label="Close" @click="answerConfirm(false)" />
      </template>
      <VCardText>
        <p v-if="confirmRequest.detail" class="text-body-2 text-medium-emphasis mb-4">
          {{ confirmRequest.detail }}
        </p>
        <div class="nx-form-actions">
          <VBtn variant="text" @click="answerConfirm(false)">
            Cancel
          </VBtn>
          <VBtn :color="confirmRequest.danger ? 'error' : 'primary'" @click="answerConfirm(true)">
            {{ confirmRequest.action }}
          </VBtn>
        </div>
      </VCardText>
    </VCard>
  </VDialog>
</template>
