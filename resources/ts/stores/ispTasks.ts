import { defineStore } from 'pinia'
import { api } from '@/composables/useApi'
import { router } from '@/plugins/1.router'

export interface IspTask {
  id: number
  kind: string
  title: string
  detail: string | null
  status: 'open' | 'claimed' | 'done' | 'dismissed'
  ticket_number: string | null
  draft_subject: string | null
  draft_body: string | null
  claimed_at: string | null
  claimer: { id: number, name: string } | null
  done_at: string | null
  done_by_name: string | null
  done_note: string | null
  created_at: string
  circuit: { id: number, isp_name: string | null, circuit_id: string, status: string, isp_ticket: string | null, site: { id: number, name: string, site_number: string | null } | null } | null
  reply_to: { to: string, subject: string } | null
  reply: {
    id: number, subject: string | null, received_at: string, from_address: string | null, body: string | null
    request: { id: number, kind: string, subject: string | null, body: string | null, sent_at: string | null, sent_by: string | null } | null
  } | null
}

// Work Lumen asked of us (read off verified NORA replies). Polled for Help Desk and
// up while the app is open; a new task raises the badge and a desktop notification.
// Phone push is sent server-side when the task is created.
export const useIspTasksStore = defineStore('ispTasks', {
  state: () => ({
    open: 0,
    items: [] as IspTask[],
    loaded: false,
    _known: new Set<number>(),
    _timer: null as ReturnType<typeof setInterval> | null,
  }),
  actions: {
    async refresh() {
      try {
        const r = await api<{ data: IspTask[], open: number }>('/api/isp-tasks')
        const fresh = r.data.filter(x => !this._known.has(x.id))

        r.data.forEach(x => this._known.add(x.id))
        if (this.loaded && fresh.length)
          this.announce(fresh)
        this.open = r.open
        this.items = r.data
        this.loaded = true
      }
      catch { /* keep the last answer on a transient failure */ }
    },
    announce(fresh: IspTask[]) {
      if (typeof Notification === 'undefined' || Notification.permission !== 'granted')
        return
      for (const t of fresh.slice(0, 3)) {
        try {
          const n = new Notification(`Lumen task: ${t.title}`, {
            body: `${t.circuit?.site?.name ?? ''} · ${t.circuit?.circuit_id ?? ''}\n${t.detail ?? ''}`,
            tag: `isp-task-${t.id}`,
            requireInteraction: true,
          })

          n.onclick = () => {
            window.focus()
            router.push('/isp-tasks')
            n.close()
          }
        }
        catch { /* some browsers only allow notifications from a service worker */ }
      }
    },
    start(ms = 30000) {
      if (this._timer)
        return
      this.refresh()
      this._timer = setInterval(() => this.refresh(), ms)
    },
    stop() {
      if (this._timer) {
        clearInterval(this._timer)
        this._timer = null
      }
    },
  },
})
