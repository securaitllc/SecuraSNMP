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

const step = ref<'scan' | 'recovery'>('scan')
const qrSvg = ref('')
const secret = ref('')
const code = ref('')
const recoveryCodes = ref<string[]>([])
const loading = ref(true)
const submitting = ref(false)
const error = ref('')
const copied = ref(false)

onMounted(async () => {
  try {
    const res = await api<{ qr_svg: string, secret: string }>('/api/2fa/enroll', { method: 'POST' })
    qrSvg.value = res.qr_svg
    secret.value = res.secret
  }
  catch (e: any) {
    error.value = e?.data?.message ?? 'Could not start two-factor setup.'
  }
  finally {
    loading.value = false
  }
})

async function confirm() {
  error.value = ''
  submitting.value = true
  try {
    const res = await api<{ recovery_codes: string[] }>('/api/2fa/confirm', { method: 'POST', body: { code: code.value } })
    recoveryCodes.value = res.recovery_codes
    step.value = 'recovery'
  }
  catch (e: any) {
    error.value = e?.data?.errors?.code?.[0] ?? e?.data?.message ?? 'That code is not valid.'
  }
  finally {
    submitting.value = false
  }
}

function copyCodes() {
  navigator.clipboard?.writeText(recoveryCodes.value.join('\n')).then(() => {
    copied.value = true
    setTimeout(() => { copied.value = false }, 2000)
  }).catch(() => {})
}

async function finish() {
  // Refresh the user so needsMfaSetup clears, then leave the setup gate.
  await auth.fetchUser()
  await router.push({ name: 'root' })
}
</script>

<template>
  <div class="nx-auth">
    <VCard flat :max-width="460" class="nx-auth__card">
      <div class="nx-auth__brand">
        <img src="/favicon-next.svg" alt="">Nodus
      </div>

      <template v-if="step === 'scan'">
        <div class="nx-auth__step">Step 1 of 2</div>
        <h4 class="mb-1">Set up two-factor sign-in</h4>
        <p class="text-medium-emphasis mb-5">
          Two-factor is required on this account. Scan the QR with Google Authenticator, Microsoft Authenticator, or 1Password, then enter the 6-digit code.
        </p>

        <VAlert v-if="error" type="error" variant="tonal" class="mb-4">{{ error }}</VAlert>

        <div v-if="loading" class="text-center py-8">
          <VProgressCircular indeterminate color="primary" />
        </div>

        <template v-else>
          <div class="nx-auth__qr mb-4" v-html="qrSvg" />
          <div class="nx-auth__key mb-5">
            <span>Can't scan? Enter this key by hand</span>
            <code>{{ secret }}</code>
          </div>

          <VForm @submit.prevent="confirm">
            <VOtpInput v-model="code" :length="6" type="number" class="mb-4" />
            <VBtn block type="submit" :loading="submitting" :disabled="code.length !== 6">Verify &amp; enable</VBtn>
          </VForm>
        </template>
      </template>

      <template v-else>
        <div class="nx-auth__step">Step 2 of 2</div>
        <h4 class="mb-1">Save your recovery codes</h4>
        <p class="text-medium-emphasis mb-4">
          Two-factor is now enabled. Store these one-time codes somewhere safe — each lets you sign in once if you lose your authenticator.
        </p>

        <div class="nx-auth__codes mb-4">
          <code v-for="c in recoveryCodes" :key="c">{{ c }}</code>
        </div>

        <div class="d-flex flex-column ga-2">
          <VBtn block color="primary" @click="finish">I've saved my codes — continue</VBtn>
          <VBtn block variant="tonal" prepend-icon="ri-file-copy-line" @click="copyCodes">
            {{ copied ? 'Copied' : 'Copy codes' }}
          </VBtn>
        </div>
      </template>
    </VCard>
  </div>
</template>
