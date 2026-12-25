<script setup lang="ts">
import { useAuthStore } from '@/stores/auth'
import { api } from '@/composables/useApi'

definePage({
  meta: {
    layout: 'blank',
  },
})

const auth = useAuthStore()
const router = useRouter()

const form = ref({ current_password: '', password: '', password_confirmation: '' })
const submitting = ref(false)
const error = ref('')

async function submit() {
  error.value = ''
  if (form.value.password !== form.value.password_confirmation) {
    error.value = 'New password and confirmation do not match.'

    return
  }
  submitting.value = true
  try {
    await api('/api/password', { method: 'POST', body: form.value })

    // Refresh the user so the gate clears, then carry on (two-factor setup follows
    // by itself when it is required).
    await auth.fetchUser()
    await router.push({ name: 'root' })
  }
  catch (e: any) {
    error.value = e?.data?.errors?.current_password?.[0]
      ?? e?.data?.errors?.password?.[0]
      ?? e?.data?.message ?? 'Could not change the password.'
  }
  finally { submitting.value = false }
}

async function signOut() {
  await auth.logout()
  await router.push({ name: 'login' })
}
</script>

<template>
  <div class="nx-auth">
    <VCard flat :max-width="460" class="nx-auth__card">
      <div class="nx-auth__brand">
        <img src="/favicon-next.svg" alt="">Nodus
      </div>

      <h4 class="mb-1">Set your own password</h4>
      <p class="text-medium-emphasis mb-5">
        Your current password was set by an administrator. Choose a new one that only you know before you continue.
      </p>

      <VAlert v-if="error" type="error" variant="tonal" class="mb-4">{{ error }}</VAlert>

      <VForm @submit.prevent="submit">
        <VTextField
          v-model="form.current_password" label="Current password" type="password"
          autocomplete="current-password" class="mb-4"
        />
        <VTextField
          v-model="form.password" label="New password" type="password"
          autocomplete="new-password" class="mb-4"
          hint="At least 12 characters, with upper and lower case letters and a number." persistent-hint
        />
        <VTextField
          v-model="form.password_confirmation" label="Confirm new password" type="password"
          autocomplete="new-password" class="mb-5"
        />
        <VBtn
          block type="submit" :loading="submitting"
          :disabled="!form.current_password || !form.password || !form.password_confirmation"
        >
          Set password and continue
        </VBtn>
      </VForm>
      <VBtn block variant="text" class="mt-2" @click="signOut">Sign out</VBtn>
    </VCard>
  </div>
</template>
