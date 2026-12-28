import { defineStore } from 'pinia'
import { api } from '@/composables/useApi'
import type { DashboardAlert, DashboardSiteHealth, DashboardSummary } from '@/types/models'

// A single shared poll of the dashboard feed, so the header alarm bell, the tab
// title/favicon, and the Sites page all read one source instead of each polling.
export const useAlertsStore = defineStore('alerts', {
  state: () => ({
    alerts: [] as DashboardAlert[],
    sites: [] as DashboardSiteHealth[],
    counts: null as DashboardSummary['counts'] | null,
    // The rest of the dashboard feed, so the dashboard page reads the SAME shared poll
    // as the bell/tab instead of running a second, drifting /api/dashboard fetch — the
    // two used to disagree (bell said 6, page said 1) and not refresh together.
    availability: [] as DashboardSummary['availability'],
    traffic: null as DashboardSummary['traffic'] | null,
    contracts: [] as DashboardSummary['contracts_expiring'],
    resolved: null as DashboardSummary['resolved_today'] | null,
    loaded: false,
    error: false,
    _timer: null as ReturnType<typeof setInterval> | null,
  }),
  getters: {
    // The bell badge = grouped incidents (matches the dashboard list + drops when an
    // incident is cleared), not the raw pre-grouping signal count.
    activeCount: state => state.counts?.active_incidents ?? state.counts?.active_alerts ?? 0,
    criticalCount: state => state.alerts.filter(a => a.severity === 'critical').length,
    // site id -> active alert count, for the Sites row highlight.
    siteAlertMap: (state): Record<number, number> =>
      Object.fromEntries(state.sites.map(s => [s.id, s.active_alert_count])),
    // site id -> alerts on devices inside a maintenance window. Kept separate from the
    // map above so a site being worked on is not counted as impacted — and, just as
    // importantly, is never allowed to read as UP with a dead switch in it.
    siteMaintenanceMap: (state): Record<number, number> =>
      Object.fromEntries(state.sites.map(s => [s.id, s.maintenance_alert_count ?? 0])),
    impactedSites: state => state.sites.filter(s => s.active_alert_count > 0).length,
  },
  actions: {
    async refresh() {
      try {
        const d = await api<DashboardSummary>('/api/dashboard')
        this.alerts = d.alerts
        this.sites = d.sites
        this.counts = d.counts
        this.availability = d.availability
        this.traffic = d.traffic
        this.contracts = d.contracts_expiring
        this.resolved = d.resolved_today ?? null
        this.loaded = true
        this.error = false
      }
      catch {
        // Keep the last known feed on a transient failure.
        this.error = true
      }
    },
    startPolling(ms = 30000) {
      if (this._timer)
        return
      this.refresh()
      // A tab nobody is looking at does not poll; it catches up the moment it is
      // shown again, so it never comes back displaying a reading older than one fetch.
      this._timer = setInterval(() => {
        if (!document.hidden)
          this.refresh()
      }, ms)
      document.addEventListener('visibilitychange', this._onVisible)
    },
    _onVisible() {
      if (!document.hidden)
        this.refresh()
    },
    stopPolling() {
      if (this._timer) {
        clearInterval(this._timer)
        this._timer = null
        document.removeEventListener('visibilitychange', this._onVisible)
      }
    },
  },
})
