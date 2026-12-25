import { defineStore } from 'pinia'
import { api } from '@/composables/useApi'
import { router } from '@/plugins/1.router'

export interface SecurityReport {
  id: number
  case_number: string
  title: string
  severity: string
  verdict: string | null
  reported_by: string | null
  mojo_ticket: string | null
  created_at: string | null
}

// Emails the Help Desk sent to security that nobody has acknowledged yet. A report
// is only useful if someone sees it, so this polls even while the tab is in the
// background (the endpoint is tiny) and raises every signal the browser allows:
// the badge, the tab title, the favicon and a desktop notification.
export const useSecurityReportsStore = defineStore('securityReports', {
  state: () => ({
    count: 0,
    items: [] as SecurityReport[],
    // Set when a report arrives that this tab has not shown yet; cleared when the
    // tab is looked at.
    unseenArrival: false,
    loaded: false,
    _known: new Set<number>(),
    _timer: null as ReturnType<typeof setInterval> | null,
  }),
  actions: {
    async refresh() {
      try {
        const r = await api<{ count: number, data: SecurityReport[] }>('/api/osint/reports')
        const fresh = r.data.filter(x => !this._known.has(x.id))

        r.data.forEach(x => this._known.add(x.id))
        // The first load shows what is waiting without announcing it as new.
        if (this.loaded && fresh.length)
          this.announce(fresh)
        this.count = r.count
        this.items = r.data
        this.loaded = true
      }
      catch { /* keep the last answer on a transient failure */ }
    },
    announce(fresh: SecurityReport[]) {
      if (document.hidden)
        this.unseenArrival = true
      if (typeof Notification === 'undefined' || Notification.permission !== 'granted')
        return
      for (const f of fresh.slice(0, 3)) {
        try {
          const n = new Notification(`Security report ${f.case_number}`, {
            body: `${f.reported_by ?? 'The Help Desk'} sent an email to security${f.mojo_ticket ? ` (Mojo ${f.mojo_ticket})` : ''}.\n${f.title}`,
            tag: `security-report-${f.id}`,
            requireInteraction: true,
          })

          n.onclick = () => {
            window.focus()
            router.push(`/osint/cases/${f.id}`)
            n.close()
          }
        }
        catch { /* some browsers only allow notifications from a service worker */ }
      }
    },
    async enableDesktopAlerts(): Promise<NotificationPermission | 'unsupported'> {
      if (typeof Notification === 'undefined')
        return 'unsupported'

      return await Notification.requestPermission()
    },
    start(ms = 30000) {
      if (this._timer)
        return
      this.refresh()
      this._timer = setInterval(() => this.refresh(), ms)
      document.addEventListener('visibilitychange', this._onVisible)
    },
    _onVisible() {
      if (!document.hidden) {
        this.unseenArrival = false
        this.refresh()
      }
    },
    stop() {
      if (this._timer) {
        clearInterval(this._timer)
        this._timer = null
        document.removeEventListener('visibilitychange', this._onVisible)
      }
    },
  },
})
