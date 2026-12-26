<script setup lang="ts">
import { api } from '@/composables/useApi'
import { useAuthStore } from '@/stores/auth'
import { formatDateTime } from '@/utils/datetime'
import type { AuditLogEntry } from '@/types/models'

definePage({ meta: { layout: 'default', requiresAdmin: true } })

const auth = useAuthStore()
const entries = ref<AuditLogEntry[]>([])
const isLoading = ref(true)

const headers = [
  { title: 'Time', key: 'created_at' },
  { title: 'User', key: 'user_name' },
  { title: 'Action', key: 'method' },
  { title: 'Resource', key: 'path' },
  { title: 'Status', key: 'status' },
  // This is the IP of the operator who made the request (the browser), NOT the
  // device being acted on — the acted-on resource is in the Resource column.
  { title: 'From (operator)', key: 'ip_address' },
]

const methodColor: Record<string, string> = { POST: 'success', PUT: 'info', PATCH: 'info', DELETE: 'error' }

async function load() {
  isLoading.value = true
  entries.value = await api<AuditLogEntry[]>('/api/audit-logs')
  isLoading.value = false
}

onMounted(() => {
  if (auth.isAdmin) load()
  else isLoading.value = false
})
</script>

<template>
  <div>
  <div class="page-head">
    <div>
      <h4 class="text-h4 mb-1">Audit Log</h4>
      <p class="text-body-2 text-medium-emphasis mb-0">Every configuration and NOC action — who did it, to what, and when.</p>
    </div>
    <VBtn v-if="auth.isAdmin" variant="text" icon="ri-refresh-line" @click="load" />
  </div>

  <div v-if="!auth.isAdmin">
    <VAlert type="info" variant="tonal">The audit log is an administrator function.</VAlert>
  </div>

  <template v-else>
  <div class="nx-tiles">
    <div class="nx-tile">
      <span>Entries</span>
      <b>{{ entries.length }}</b>
      <small>loaded</small>
    </div>
    <div class="nx-tile nx-tile--success">
      <span><i />Changes</span>
      <b>{{ entries.filter(e => e.method !== 'GET' && e.method !== 'DELETE').length }}</b>
      <small>created or edited</small>
    </div>
    <div class="nx-tile nx-tile--warning" :class="{ 'is-zero': !entries.filter(e => e.method === 'DELETE').length }">
      <span><i />Deletes</span>
      <b>{{ entries.filter(e => e.method === 'DELETE').length }}</b>
      <small>removed something</small>
    </div>
    <div class="nx-tile nx-tile--error" :class="{ 'is-zero': !entries.filter(e => e.status >= 400).length }">
      <span><i />Refused or failed</span>
      <b>{{ entries.filter(e => e.status >= 400).length }}</b>
      <small>status 400 and up</small>
    </div>
    <div class="nx-tile">
      <span>People</span>
      <b>{{ new Set(entries.map(e => e.user_name)).size }}</b>
      <small>distinct users</small>
    </div>
  </div>
  <VCard>
    <VDataTable class="nx-rows" :headers="headers" :items="entries" :loading="isLoading" density="compact" :items-per-page="25">
      <template #item.created_at="{ item }">{{ formatDateTime(item.created_at) }}</template>
      <template #item.user_name="{ item }">{{ item.user_name ?? '—' }}</template>
      <template #item.method="{ item }">
        <span class="nx-pill" :class="`nx-pill--${methodColor[item.method] ?? 'secondary'}`">{{ item.method }}</span>
      </template>
      <template #item.status="{ item }">
        <span :class="item.status < 300 ? 'text-success' : 'text-error'">{{ item.status }}</span>
      </template>
    </VDataTable>
  </VCard>
  </template>
  </div>
</template>
