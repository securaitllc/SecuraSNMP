<script lang="ts" setup>
import { useIspTasksStore } from '@/stores/ispTasks'

// Help Desk and up. Owns the ISP task poll for the session.
const store = useIspTasksStore()
const router = useRouter()

onMounted(() => store.start())
onBeforeUnmount(() => store.stop())

function since(iso: string): string {
  const mins = Math.max(0, Math.floor((Date.now() - Date.parse(iso)) / 60000))
  if (mins < 60) return `${mins}m ago`
  if (mins < 1440) return `${Math.floor(mins / 60)}h ago`

  return `${Math.floor(mins / 1440)}d ago`
}
</script>

<template>
  <IconBtn id="isp-tasks-btn" :title="store.open ? `${store.open} task(s) Lumen asked us to do` : 'ISP tasks from Lumen'">
    <VBadge :model-value="store.open > 0" :content="store.open" color="warning" bordered offset-x="2" offset-y="2">
      <VIcon icon="ri-task-line" />
    </VBadge>

    <VMenu activator="parent" width="400" location="bottom end" offset="14px">
      <VCard>
        <VCardItem class="py-3">
          <VCardTitle class="text-body-1">ISP tasks</VCardTitle>
          <VCardSubtitle class="text-caption">What Lumen asked us to do, from its email replies</VCardSubtitle>
        </VCardItem>
        <VDivider />
        <div v-if="!store.items.length" class="pa-4 text-body-2 text-medium-emphasis">Nothing waiting.</div>
        <VList v-else density="compact" class="py-0">
          <VListItem v-for="t in store.items.slice(0, 8)" :key="t.id" class="task-row" @click="router.push('/isp-tasks')">
            <div class="d-flex align-center ga-2 mb-1">
              <span class="text-body-2 font-weight-medium">{{ t.title }}</span>
              <VSpacer />
              <span class="text-caption text-medium-emphasis">{{ since(t.created_at) }}</span>
            </div>
            <div class="text-caption text-medium-emphasis">
              {{ t.circuit?.site?.name ?? '—' }} · <span class="mono">{{ t.circuit?.circuit_id }}</span>
              <template v-if="t.claimer"> · {{ t.claimer.name }} on it</template>
            </div>
          </VListItem>
        </VList>
        <VDivider />
        <div class="pa-2"><VBtn size="small" variant="text" block to="/isp-tasks">Open ISP tasks</VBtn></div>
      </VCard>
    </VMenu>
  </IconBtn>
</template>

<style scoped>
.task-row { padding-block: 10px !important; border-block-end: 1px solid rgba(var(--v-theme-on-surface), 0.08); }
</style>
