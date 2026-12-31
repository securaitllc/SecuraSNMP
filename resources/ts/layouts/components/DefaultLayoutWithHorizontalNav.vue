<script lang="ts" setup>
import { PAGE_FEATURE } from '@/navigation/access'
import navItemsRaw from '@/navigation/horizontal'
import { useAlertsStore } from '@/stores/alerts'
import { useAuthStore } from '@/stores/auth'

import { themeConfig } from '@themeConfig'

// Super-admin-only items (OSINT) are hidden from everyone else; the API enforces
// the same gate server-side. Menus are filtered recursively.
const auth = useAuthStore()
const navItems = computed(() => {
  // adminOnly: pages whose data and actions the API gives to admins alone. Showing
  // them to a read-only account offered forms that could never save.
  const keep = (i: any) => (!i.superAdmin || auth.isSuperAdmin) && (!i.emailCheck || auth.canCheckEmail) && (!i.adminOnly || auth.isAdmin) && (!PAGE_FEATURE[i.to?.name] || auth.can(PAGE_FEATURE[i.to?.name]))

  return navItemsRaw.filter(keep).map((i: any) => i.children ? { ...i, children: i.children.filter(keep) } : i)
})

// Global refresh of the shared live feed (bell + dashboard read it).
const alertsStore = useAlertsStore()
const refreshing = ref(false)
async function refreshNow() {
  refreshing.value = true
  try { await alertsStore.refresh() }
  finally { refreshing.value = false }
}

function openSearch() {
  window.dispatchEvent(new Event('nodus:search'))
}

// The bar carries the clock in the operator's timezone; everything in this app
// is decided on Eastern time, so the bar says so.
const clock = ref('')
let clockTimer: ReturnType<typeof setInterval> | null = null
function tick() {
  clock.value = new Intl.DateTimeFormat('en-US', {
    hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false,
    timeZone: 'America/New_York', timeZoneName: 'short',
  }).format(new Date())
}
onMounted(() => { tick(); clockTimer = setInterval(tick, 1000) })
onBeforeUnmount(() => { if (clockTimer) clearInterval(clockTimer) })

// Components
import Footer from '@/layouts/components/Footer.vue'
import NavBarNotifications from '@/layouts/components/NavBarNotifications.vue'
import NavBarSecurityReports from '@/layouts/components/NavBarSecurityReports.vue'
import NavBarIspTasks from '@/layouts/components/NavBarIspTasks.vue'
import NavbarThemeSwitcher from '@/layouts/components/NavbarThemeSwitcher.vue'
import UserProfile from '@/layouts/components/UserProfile.vue'
import NavBarI18n from '@core/components/I18n.vue'
import { HorizontalNavLayout } from '@layouts'
import { VNodeRenderer } from '@layouts/components/VNodeRenderer'
</script>

<template>
  <HorizontalNavLayout :nav-items="navItems">
    <!-- 👉 brand (left of the nav) -->
    <template #brand>
      <RouterLink
        to="/"
        class="app-logo"
      >
        <VNodeRenderer :nodes="themeConfig.app.logo" />

        <h1 class="app-logo-title leading-normal">
          {{ themeConfig.app.title }}
        </h1>
      </RouterLink>
    </template>

    <!-- 👉 live cluster (right of the nav) -->
    <template #navbar>
      <VSpacer />

      <NavBarI18n
        v-if="themeConfig.app.i18n.enable && themeConfig.app.i18n.langConfig?.length"
        :languages="themeConfig.app.i18n.langConfig"
      />

      <button
        type="button"
        class="tb-search d-none d-md-flex"
        title="Search pages, sites and devices"
        @click="openSearch"
      >
        <VIcon
          icon="ri-search-line"
          size="15"
        />
        <span>Search</span>
        <kbd>Ctrl K</kbd>
      </button>

      <!-- Fleet + clock: the two facts the bar is read for from across a room. -->
      <div class="tb-facts mono d-none d-md-flex">
        <span v-if="alertsStore.counts" class="tb-fleet">{{ alertsStore.counts.sites }} sites · {{ alertsStore.counts.devices }} devices</span>
        <span>{{ clock }}</span>
      </div>
      <IconBtn
        class="me-1"
        title="Refresh now — the live feed also auto-refreshes every 30s"
        :loading="refreshing"
        @click="refreshNow"
      >
        <VIcon icon="ri-refresh-line" />
      </IconBtn>
      <NavBarSecurityReports v-if="auth.isSuperAdmin" class="me-1" />
        <NavBarIspTasks v-if="auth.can('isp_tasks')" class="me-1" />
      <NavBarNotifications class="me-2" />
      <NavbarThemeSwitcher class="me-1" />
      <UserProfile />
    </template>

    <!-- 👉 Pages -->
    <slot />

    <!-- 👉 Footer -->
    <template #footer>
      <Footer />
    </template>

    <!-- 👉 Customizer -->
    <!-- <TheCustomizer /> -->
  </HorizontalNavLayout>
</template>

<style lang="scss" scoped>
.tb-facts {
  display: flex;
  align-items: center;
  gap: 18px;
  margin-inline-end: 10px;
  padding: 0 14px;
  block-size: 34px;
  border: 1px solid var(--noc-line);
  border-radius: 999px;
  font-size: 11.5px;
  white-space: nowrap;
  flex: none;
  color: var(--noc-ink-2);
}

.tb-search {
  align-items: center;
  gap: 8px;
  block-size: 34px;
  padding: 0 8px 0 12px;
  margin-inline-end: 10px;
  border: 1px solid var(--noc-line);
  border-radius: 999px;
  background: var(--noc-glass-2);
  color: var(--noc-ink-2);
  font: 500 12.5px 'IBM Plex Sans', sans-serif;
  cursor: pointer;
  flex: none;

  &:hover { color: var(--noc-ink); border-color: var(--noc-border); }
  &:focus-visible { outline: 2px solid rgb(var(--v-theme-primary)); outline-offset: 1px; }

  kbd {
    padding: 1px 6px;
    border-radius: 6px;
    background: var(--noc-track);
    font: 500 10.5px 'IBM Plex Mono', monospace;
    color: var(--noc-ink-3);
  }
}
// The links come first: the search label gives way before any link is clipped.
@media (max-width: 1799px) { .tb-search span, .tb-search kbd { display: none; } .tb-search { padding: 0 10px; } }

// The fleet count gives way first when the bar runs out of room (a Help Desk or
// admin bar carries an extra badge or two), so the nav menu is never clipped.
@media (max-width: 1599px) {
  .tb-fleet { display: none; }
}

.app-logo {
  display: flex;
  align-items: center;
  column-gap: 0.5rem;

  .app-logo-title {
    font-size: 13px;
    font-weight: 600;
    letter-spacing: .06em;
    line-height: 1;
    text-transform: uppercase;
  }
}
</style>
