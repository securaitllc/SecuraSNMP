import { defineStore } from 'pinia'
import { api } from '@/composables/useApi'

export interface AuthUser {
  id: number
  name: string
  email: string
  role: 'super_admin' | 'admin' | 'analyst' | 'helpdesk' | 'viewer' | 'display'
  avatar?: string | null
  two_factor_enabled?: boolean
  mfa_required?: boolean
  can_check_email?: boolean
  can_use_next_ui?: boolean
  // Role options (App\Support\Access on the server): option key => allowed.
  access?: Record<string, boolean>
  must_change_password?: boolean
}

// This bundle is the next interface when it is served from build-next. An account
// that may not use it is sent to the shell again, which then serves the released one.
function leaveIfNotAllowed(user: AuthUser | null) {
  if (user?.can_use_next_ui === false && import.meta.env.BASE_URL.includes('build-next'))
    window.location.assign('/')
}

export const useAuthStore = defineStore('auth', {
  state: () => ({
    user: null as AuthUser | null,
    // Set when the password passed and the authenticator step is pending.
    recoveryCodesLeft: null as number | null,
    initialized: false,
  }),
  getters: {
    isAuthenticated: state => state.user !== null,
    // super_admin is a superset of admin everywhere in the UI.
    isAdmin: state => state.user?.role === 'admin' || state.user?.role === 'super_admin',
    // Top tier — gates the OSINT tool (nav item + pages).
    isSuperAdmin: state => state.user?.role === 'super_admin',
    // Help Desk email check: a per-user permission (super-admins always have it).
    canCheckEmail: state => state.user?.can_check_email === true || state.user?.role === 'super_admin',
    // Help Desk and up: ping / traceroute / SNMP test on a device, and notes on
    // circuits and devices. No ack/clear/dispatch (that is canAct).
    canTroubleshoot(): boolean { return this.can('tools') || this.can('notes') },
    // Analyst or admin: may act on alarms (ack/clear/dispatch/verify) but only
    // admin may add/remove/import/change config. Viewer is read-only.
    // True with any NOC action option. A button whose own option the role lacks is
    // refused by the API with a plain message.
    canAct(): boolean { return ['alarms.act', 'tickets', 'carrier.send', 'tests', 'maintenance'].some(f => this.can(f)) },
    // One role option, as a super admin set it on the Users page.
    can: state => (feature: string) => state.user?.role === 'super_admin' || state.user?.access?.[feature] === true,
    // Wall-TV kiosk account: locked to the wallboard, nothing else.
    isDisplay: state => state.user?.role === 'display',
    // Signed in but MFA is enforced and this account hasn't enrolled yet — the
    // app must funnel them into two-factor setup before anything else.
    // Still on a password someone else set: nothing else is reachable until it is replaced.
    needsPasswordChange: state => state.user !== null && state.user.must_change_password === true,
    needsMfaSetup: state => state.user !== null && state.user.mfa_required === true && state.user.two_factor_enabled !== true,
  },
  actions: {
    /** @returns 'ok' when signed in, or '2fa' when a second-factor code is needed. */
    async login(email: string, password: string, code?: string, remember = false): Promise<'ok' | '2fa'> {
      const response = await api<{ user?: AuthUser, two_factor_required?: boolean, recovery_codes_left?: number }>('/api/login', {
        method: 'POST',
        body: { email, password, remember, ...(code ? { code } : {}) },
      })

      if (response.two_factor_required) {
        this.recoveryCodesLeft = response.recovery_codes_left ?? null
        return '2fa'
      }

      this.user = response.user ?? null
      leaveIfNotAllowed(this.user)

      return 'ok'
    },
    async logout() {
      await api('/api/logout', { method: 'POST' })
      this.user = null
    },
    async fetchUser() {
      try {
        this.user = await api<AuthUser>('/api/user')
        leaveIfNotAllowed(this.user)
      }
      catch {
        this.user = null
      }
      finally {
        this.initialized = true
      }
    },
  },
})
