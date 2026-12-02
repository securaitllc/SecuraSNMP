<script lang="ts" setup>
import { useSecurityReportsStore } from '@/stores/securityReports'

// Security users only (the layout mounts this for super-admins). Owns the report
// poll for the session, like the alarm bell owns the alarm poll.
const store = useSecurityReportsStore()
const router = useRouter()

onMounted(() => store.start())
onBeforeUnmount(() => store.stop())

const permission = ref(typeof Notification === 'undefined' ? 'unsupported' : Notification.permission)
async function enable() {
  permission.value = await store.enableDesktopAlerts()
}

function since(iso: string | null): string {
  if (!iso)
    return ''
  const mins = Math.max(0, Math.floor((Date.now() - Date.parse(iso)) / 60000))
  if (mins < 60)
    return `${mins}m ago`
  if (mins < 1440)
    return `${Math.floor(mins / 60)}h ago`

  return `${Math.floor(mins / 1440)}d ago`
}

const verdictColor: Record<string, string> = { malicious: 'error', suspicious: 'warning', clean: 'success' }
const verdictWord: Record<string, string> = { malicious: 'Dangerous', suspicious: 'Suspicious', clean: 'No warning signs' }
</script>

<template>
  <IconBtn id="security-reports-btn" :title="store.count ? `${store.count} email report(s) waiting for security` : 'Email reports from the Help Desk'">
    <VBadge
      :model-value="store.count > 0"
      :content="store.count"
      color="warning"
      bordered
      offset-x="2"
      offset-y="2"
    >
      <VIcon icon="ri-mail-unread-line" />
    </VBadge>

    <VMenu activator="parent" width="400" location="bottom end" offset="14px">
      <VCard>
        <VCardItem class="py-3">
          <VCardTitle class="text-body-1">Email reports</VCardTitle>
          <VCardSubtitle class="text-caption">Sent to security by the Help Desk, not yet acknowledged</VCardSubtitle>
        </VCardItem>
        <VDivider />
        <div v-if="!store.items.length" class="pa-4 text-body-2 text-medium-emphasis">Nothing waiting.</div>
        <VList v-else density="compact" class="py-0">
          <VListItem
            v-for="r in store.items"
            :key="r.id"
            class="report-row"
            @click="router.push(`/osint/cases/${r.id}`)"
          >
            <div class="d-flex align-center ga-2 mb-1">
              <span class="report-row__num">{{ r.case_number }}</span>
              <VChip v-if="r.verdict" size="x-small" variant="tonal" :color="verdictColor[r.verdict] ?? 'secondary'">
                {{ verdictWord[r.verdict] ?? r.verdict }}
              </VChip>
              <VSpacer />
              <span class="text-caption text-medium-emphasis">{{ since(r.created_at) }}</span>
            </div>
            <div class="text-body-2 report-row__title">{{ r.title }}</div>
            <div class="text-caption text-medium-emphasis">
              Reported by {{ r.reported_by ?? 'unknown' }}<span v-if="r.mojo_ticket"> · Mojo <b class="report-row__num">{{ r.mojo_ticket }}</b></span>
            </div>
          </VListItem>
        </VList>
        <VDivider />
        <div class="pa-3 text-caption">
          <template v-if="permission === 'granted'">Desktop alerts are on for this browser.</template>
          <template v-else-if="permission === 'denied'">Desktop alerts are blocked in this browser's site settings.</template>
          <template v-else-if="permission === 'unsupported'">This browser cannot show desktop alerts.</template>
          <VBtn v-else size="small" variant="tonal" block @click.stop="enable">Turn on desktop alerts for new reports</VBtn>
        </div>
      </VCard>
    </VMenu>
  </IconBtn>
</template>

<style scoped>
.report-row { padding-block: 10px !important; border-block-end: 1px solid rgba(var(--v-theme-on-surface), 0.08); }
.report-row__num { font-family: 'IBM Plex Mono', ui-monospace, monospace; font-size: 12.5px; font-weight: 600; }
.report-row__title { overflow-wrap: anywhere; line-height: 1.4; }
</style>
