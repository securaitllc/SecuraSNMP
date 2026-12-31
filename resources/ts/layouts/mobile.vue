<script lang="ts" setup>
import { useRoute, useRouter } from 'vue-router'
import { useOnline } from '@vueuse/core'
import { mobileTitle } from '@/composables/useMobile'
import { useAuthStore } from '@/stores/auth'

/**
 * Phone shell: one title bar, the page, one bottom tab bar. Everything a thumb
 * can reach; nothing that needs a mouse. Pages under /m/* opt in with
 * definePage({ meta: { layout: 'mobile' } }).
 */
const route = useRoute()
const router = useRouter()
const auth = useAuthStore()
const online = useOnline()

const { injectSkinClasses } = useSkins()
injectSkinClasses()

const tabs = [
  { to: '/m/alarms', icon: 'ri-alarm-warning-line', label: 'Alarms' },
  { to: '/m', icon: 'ri-dashboard-line', label: 'Status' },
  { to: '/m/sites', icon: 'ri-map-pin-line', label: 'Sites' },
  { to: '/m/search', icon: 'ri-search-line', label: 'Find' },
  { to: '/m/settings', icon: 'ri-settings-3-line', label: 'Me' },
]

const current = computed(() => {
  const p = route.path
  if (p === '/m' || p === '/m/')
    return '/m'
  const hit = tabs.find(t => t.to !== '/m' && p.startsWith(t.to))

  return hit?.to ?? null
})

// Detail screens (site/device/circuit) show a back arrow instead of a tab.
const isDetail = computed(() => /^\/m\/(site|device|circuit)\//.test(route.path))
const title = computed(() => mobileTitle.value ?? (route.meta.title as string | undefined) ?? 'Nodus')
watch(() => route.path, () => { mobileTitle.value = null })

function back() {
  if (window.history.length > 1)
    router.back()
  else
    router.push('/m/alarms')
}
</script>

<template>
  <div class="m-shell">
    <header class="m-top">
      <VBtn
        v-if="isDetail"
        icon="ri-arrow-left-line"
        variant="text"
        size="small"
        aria-label="Back"
        @click="back"
      />
      <span
        v-else
        class="m-brand"
      >NODUS</span>
      <span class="m-title">{{ title }}</span>
      <span
        class="m-net"
        :class="online ? 'is-on' : 'is-off'"
        :title="online ? 'Online' : 'Offline — nothing shown is live'"
      >{{ online ? 'LIVE' : 'OFFLINE' }}</span>
    </header>

    <main class="m-page">
      <RouterView v-slot="{ Component }">
        <Suspense :timeout="0">
          <Component :is="Component" />
        </Suspense>
      </RouterView>
    </main>

    <nav
      v-if="auth.isAuthenticated"
      class="m-tabs"
    >
      <RouterLink
        v-for="t in tabs"
        :key="t.to"
        :to="t.to"
        class="m-tab"
        :class="{ 'is-active': current === t.to }"
      >
        <VIcon
          :icon="t.icon"
          size="22"
        />
        <span>{{ t.label }}</span>
      </RouterLink>
    </nav>
  </div>
</template>
