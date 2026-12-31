<script setup lang="ts">
import { api } from '@/composables/useApi'
import { useAuthStore } from '@/stores/auth'
import type { ManagedUser } from '@/types/models'

definePage({
  meta: {
    layout: 'default',
    requiresAdmin: true,
  },
})

const users = ref<ManagedUser[]>([])
const isLoading = ref(true)
const isDialogOpen = ref(false)
const isSaving = ref(false)
const editingUser = ref<ManagedUser | null>(null)
const errorMessage = ref('')

const auth = useAuthStore()

// Role options: which role may use what. A super admin gives an option to a role
// or takes it away; the server enforces it.
interface AccessFeature { key: string, label: string, group: string, default_role: string, roles: Record<string, { allowed: boolean, default: boolean }> }
const ROLE_LABEL: Record<string, string> = { viewer: 'Viewer', helpdesk: 'Help Desk', analyst: 'Analyst', admin: 'Admin' }
const accessOpen = ref(false)
const accessLoading = ref(false)
const accessSaving = ref(false)
const accessError = ref('')
const accessRoles = ref<string[]>([])
const accessFeatures = ref<AccessFeature[]>([])
const accessGroups = computed(() => {
  const groups: { name: string, features: AccessFeature[] }[] = []
  for (const f of accessFeatures.value) {
    const g = groups.find(x => x.name === f.group)
    if (g)
      g.features.push(f)
    else groups.push({ name: f.group, features: [f] })
  }

  return groups
})
const accessChanged = computed(() => accessFeatures.value.reduce((n, f) => n + Object.values(f.roles).filter(r => r.allowed !== r.default).length, 0))

function takeAccess(data: { roles: string[], features: AccessFeature[] }) {
  accessRoles.value = data.roles
  accessFeatures.value = data.features
}
async function openAccess() {
  accessOpen.value = true
  accessLoading.value = true
  accessError.value = ''
  try {
    takeAccess(await api('/api/role-access'))
  }
  catch (e: any) {
    accessError.value = e?.data?.message ?? 'Could not load the role options.'
  }
  finally {
    accessLoading.value = false
  }
}
function resetAccess() {
  for (const f of accessFeatures.value) {
    for (const r of Object.values(f.roles))
      r.allowed = r.default
  }
}
async function saveAccess() {
  accessSaving.value = true
  accessError.value = ''
  try {
    const access: Record<string, Record<string, boolean>> = {}
    for (const role of accessRoles.value) {
      access[role] = {}
      for (const f of accessFeatures.value)
        access[role][f.key] = f.roles[role].allowed
    }
    takeAccess(await api('/api/role-access', { method: 'PUT', body: { access } }))
    // This account's own menus follow the new options at once.
    await auth.fetchUser()
    accessOpen.value = false
  }
  catch (e: any) {
    accessError.value = e?.data?.message ?? 'Could not save the role options.'
  }
  finally {
    accessSaving.value = false
  }
}

// Rank order, matching App\Support\Roles. You can only hand out your own rank and
// below — the API enforces this, and showing a role the server will reject just
// hands the operator a 422 for a choice we knew was impossible.
const ROLE_RANK: Record<string, number> = { display: 0, viewer: 1, helpdesk: 2, analyst: 3, admin: 4, super_admin: 5 }

const allRoleOptions = [
  { title: 'Super-Admin (OSINT)', value: 'super_admin' },
  { title: 'Admin', value: 'admin' },
  { title: 'Analyst', value: 'analyst' },
  { title: 'Help Desk (troubleshoot + notes)', value: 'helpdesk' },
  { title: 'Viewer', value: 'viewer' },
  { title: 'Display (wallboard only)', value: 'display' },
]

const roleOptions = computed(() => {
  const ceiling = ROLE_RANK[auth.user?.role ?? ''] ?? 0

  return allRoleOptions.filter(o => (ROLE_RANK[o.value] ?? 0) <= ceiling)
})

// Accounts above your rank are read-only to you; the API refuses the write either way.
function canManage(user: ManagedUser) {
  return (ROLE_RANK[user.role] ?? 0) <= (ROLE_RANK[auth.user?.role ?? ''] ?? 0)
}

function emptyForm() {
  return {
    name: '',
    email: '',
    password: '',
    role: 'viewer',
    is_active: true,
    mfa_required: false,
    can_check_email: false,
    can_use_next_ui: false,
  }
}

const form = ref(emptyForm())

const headers = [
  { title: 'Name', key: 'name' },
  { title: 'Email', key: 'email' },
  { title: 'Role', key: 'role' },
  { title: 'Active', key: 'is_active' },
  { title: 'Two-factor', key: 'mfa' },
  { title: 'Interface', key: 'ui' },
  { title: 'Actions', key: 'actions', sortable: false },
]

async function loadUsers() {
  isLoading.value = true
  users.value = await api<ManagedUser[]>('/api/users')
  isLoading.value = false
}

function openCreateDialog() {
  editingUser.value = null
  form.value = emptyForm()
  errorMessage.value = ''
  isDialogOpen.value = true
}

function openEditDialog(user: ManagedUser) {
  editingUser.value = user
  form.value = {
    name: user.name,
    email: user.email,
    password: '',
    role: user.role,
    is_active: user.is_active,
    mfa_required: user.mfa_required ?? false,
    can_check_email: user.can_check_email ?? false,
    can_use_next_ui: user.can_use_next_ui ?? false,
  }
  errorMessage.value = ''
  isDialogOpen.value = true
}

async function saveUser() {
  isSaving.value = true
  errorMessage.value = ''

  try {
    const payload: Record<string, unknown> = { ...form.value }

    if (!payload.password)
      delete payload.password

    if (editingUser.value) {
      await api(`/api/users/${editingUser.value.id}`, {
        method: 'PUT',
        body: payload,
      })
    }
    else {
      await api('/api/users', {
        method: 'POST',
        body: payload,
      })
    }

    isDialogOpen.value = false
    await loadUsers()
  }
  catch (e: any) {
    // Show the server's reason. A 422 carries per-field messages; swallowing them
    // left an operator staring at "check the fields" with no idea which one — the
    // password rule (12+ chars, mixed case, a number) was the usual culprit.
    const errs = e?.data?.errors
    errorMessage.value = errs
      ? Object.values(errs as Record<string, string[]>).flat().join(' ')
      : (e?.data?.message || 'Could not save the user. Check the fields and try again.')
  }
  finally {
    isSaving.value = false
  }
}

async function deleteUser(user: ManagedUser) {
  if (!await confirmAction(`Delete user "${user.name}"?`))
    return

  try {
    await api(`/api/users/${user.id}`, { method: 'DELETE' })
    await loadUsers()
  }
  catch {
    errorMessage.value = 'Could not delete this user.'
  }
}

// Unenroll: wipe the user's 2FA so they enrol a fresh authenticator on next login
// (their MFA requirement stays as-is). The fix for a lost/replaced phone.
async function resetTwoFactor(user: ManagedUser) {
  if (!await confirmAction(`Reset two-factor for "${user.name}"? They'll set up a new authenticator on their next login.`))
    return

  try {
    await api(`/api/users/${user.id}/reset-two-factor`, { method: 'POST' })
    await loadUsers()
  }
  catch {
    errorMessage.value = 'Could not reset two-factor for this user.'
  }
}

onMounted(loadUsers)
</script>

<template>
  <div>
    <div class="page-head">
      <div>
        <h4 class="text-h4 mb-1">Users</h4>
        <p class="text-body-2 text-medium-emphasis mb-0">People with access to Nodus and the role that governs what they can do.</p>
      </div>
      <div class="d-flex ga-2">
        <VBtn v-if="auth.isSuperAdmin" variant="tonal" prepend-icon="ri-shield-keyhole-line" @click="openAccess">
          Role access
        </VBtn>
        <VBtn @click="openCreateDialog">
          Add User
        </VBtn>
      </div>
    </div>

    <div class="nx-tiles">
      <div class="nx-tile">
        <span>Users</span>
        <b>{{ users.length }}</b>
        <small>accounts</small>
      </div>
      <div class="nx-tile nx-tile--success">
        <span><i />Active</span>
        <b>{{ users.filter(u => u.is_active).length }}</b>
        <small>can sign in</small>
      </div>
      <div class="nx-tile" :class="{ 'is-zero': !users.filter(u => !u.is_active).length }">
        <span><i />Disabled</span>
        <b>{{ users.filter(u => !u.is_active).length }}</b>
        <small>cannot sign in</small>
      </div>
      <div class="nx-tile nx-tile--success">
        <span><i />Two-factor enrolled</span>
        <b>{{ users.filter(u => u.two_factor_enabled).length }}</b>
        <small>authenticator set up</small>
      </div>
      <div class="nx-tile nx-tile--warning" :class="{ 'is-zero': !users.filter(u => u.mfa_required && !u.two_factor_enabled).length }">
        <span><i />Two-factor pending</span>
        <b>{{ users.filter(u => u.mfa_required && !u.two_factor_enabled).length }}</b>
        <small>required, not set up</small>
      </div>
      <div class="nx-tile">
        <span>Admins</span>
        <b>{{ users.filter(u => u.role === 'admin' || u.role === 'super_admin').length }}</b>
        <small>admin and super admin</small>
      </div>
    </div>
    <VCard>
    <VAlert
      v-if="errorMessage"
      type="error"
      variant="tonal"
      class="ma-4"
    >
      {{ errorMessage }}
    </VAlert>

    <VDataTable
      :headers="headers"
      :items="users"
      :loading="isLoading"
      class="nx-rows"
    >
      <template #item.is_active="{ item }">
        <span class="nx-pill" :class="item.is_active ? 'nx-pill--success' : 'nx-pill--secondary'">{{ item.is_active ? 'Active' : 'Disabled' }}</span>
      </template>
      <template #item.mfa="{ item }">
        <VChip v-if="item.must_change_password" size="x-small" color="warning" variant="tonal" class="me-1">Password change pending</VChip>
        <VChip v-if="!item.mfa_required" size="x-small" color="secondary" variant="tonal">Off</VChip>
        <VChip v-else-if="item.two_factor_enabled" size="x-small" color="success" variant="tonal">Enrolled</VChip>
        <VChip v-else size="x-small" color="warning" variant="tonal">Required · not set up</VChip>
      </template>
      <template #item.ui="{ item }">
        <VChip v-if="item.can_use_next_ui || item.role === 'super_admin'" size="x-small" color="primary" variant="tonal">New</VChip>
        <span v-else class="text-medium-emphasis">Current</span>
      </template>
      <template #item.actions="{ item }">
        <VBtn
          icon="ri-edit-line"
          variant="text"
          size="small"
          :disabled="!canManage(item)"
          @click="openEditDialog(item)"
        />
        <VBtn
          v-if="item.two_factor_enabled && canManage(item)"
          icon="ri-shield-keyhole-line"
          variant="text"
          size="small"
          color="warning"
          title="Reset two-factor (lost authenticator)"
          @click="resetTwoFactor(item)"
        />
        <VBtn
          icon="ri-delete-bin-line"
          variant="text"
          size="small"
          :disabled="!canManage(item)"
          @click="deleteUser(item)"
        />
      </template>
    </VDataTable>
  </VCard>

  <VDialog
    v-model="isDialogOpen"
    transition="slide-x-reverse-transition"
    content-class="nodus-drawer"
  >
    <VCard :title="editingUser ? 'Edit User' : 'Add User'">
      <template #append>
        <VBtn icon="ri-close-line" variant="text" size="small" aria-label="Close" @click="isDialogOpen = false" />
      </template>
      <VCardText>
        <VForm @submit.prevent="saveUser">
          <VTextField
            v-model="form.name"
            label="Name"
            class="mb-4"
          />
          <VTextField
            v-model="form.email"
            label="Email"
            type="email"
            class="mb-4"
          />
          <VTextField
            v-model="form.password"
            label="Password"
            type="password"
            :placeholder="editingUser ? 'Leave blank to keep current' : ''"
            hint="At least 12 characters, with upper and lower case and a number."
            persistent-hint
            class="mb-4"
          />
          <VSelect
            v-model="form.role"
            :items="roleOptions"
            label="Role"
            class="mb-4"
          />
          <VSwitch
            v-model="form.is_active"
            label="Active"
            class="mb-4"
          />
          <VSwitch
            v-model="form.mfa_required"
            label="Require two-factor (MFA)"
            color="primary"
            class="mb-1"
            :disabled="form.role === 'display'"
            :hint="form.role === 'display' ? 'Wallboard-only accounts never use MFA — they stay signed in on the TV.' : 'When on, this user must set up an authenticator app on next sign-in. Off = password only.'"
            persistent-hint
          />
          <VSwitch
            v-model="form.can_check_email"
            label="Email check (Help Desk)"
            color="primary"
            class="mt-3 mb-1"
            :disabled="form.role === 'display'"
            hint="Lets this user paste email headers, get a verdict and send it to security. Gives no other OSINT access."
            persistent-hint
          />
          <VSwitch
            v-model="form.can_use_next_ui"
            label="New interface (tester)"
            color="primary"
            class="mt-3 mb-4"
            :disabled="form.role === 'super_admin'"
            :hint="form.role === 'super_admin' ? 'Super admins always have it.' : 'This user gets the new look at the next page load. Off = the current interface. They can go back any time at /ui/classic.'"
            persistent-hint
          />
          <div class="nx-form-actions">
            <VBtn variant="text" @click="isDialogOpen = false">Cancel</VBtn>
          <VBtn
            type="submit"
            :loading="isSaving"
          >
            Save
          </VBtn>
          </div>
        </VForm>
      </VCardText>
    </VCard>
  </VDialog>

  <VDialog
    v-model="accessOpen"
    transition="slide-x-reverse-transition"
    content-class="nodus-drawer nodus-drawer--lg"
    scrollable
  >
    <VCard title="Role access">
      <template #append>
        <VBtn icon="ri-close-line" variant="text" size="small" aria-label="Close" @click="accessOpen = false" />
      </template>
      <VCardText>
        <p class="text-body-2 text-medium-emphasis mb-3">
          Tick what each role may use. A highlighted box differs from the role's usual set. Super admins always have everything.
          Users, credentials, notification and mail settings, the audit log and OSINT are not options: they stay with admins.
          Admins manage user accounts, so an option taken from Admin does not stop an admin who still holds it through another role's account.
        </p>
        <VAlert v-if="accessError" type="error" variant="tonal" density="compact" class="mb-3">{{ accessError }}</VAlert>
        <VProgressLinear v-if="accessLoading" indeterminate class="mb-3" />
        <table v-else class="ra-table">
          <thead>
            <tr>
              <th>Option</th>
              <th v-for="role in accessRoles" :key="role">{{ ROLE_LABEL[role] ?? role }}</th>
            </tr>
          </thead>
          <tbody v-for="g in accessGroups" :key="g.name">
            <tr class="ra-group"><td :colspan="accessRoles.length + 1">{{ g.name }}</td></tr>
            <tr v-for="f in g.features" :key="f.key">
              <td>{{ f.label }}</td>
              <td v-for="role in accessRoles" :key="role" :class="{ 'ra-changed': f.roles[role].allowed !== f.roles[role].default }">
                <VCheckbox
                  v-model="f.roles[role].allowed"
                  hide-details
                  density="compact"
                  :aria-label="`${f.label}: ${ROLE_LABEL[role] ?? role}`"
                />
              </td>
            </tr>
          </tbody>
        </table>
        <div class="nx-form-actions">
          <span class="text-caption text-medium-emphasis me-auto">{{ accessChanged ? `${accessChanged} change${accessChanged === 1 ? '' : 's'} from the usual set` : 'Every role has its usual set' }}</span>
          <VBtn variant="text" :disabled="!accessChanged" @click="resetAccess">Back to usual</VBtn>
          <VBtn variant="text" @click="accessOpen = false">Cancel</VBtn>
          <VBtn :loading="accessSaving" :disabled="accessLoading" @click="saveAccess">Save</VBtn>
        </div>
      </VCardText>
    </VCard>
  </VDialog>
  </div>
</template>

<style scoped>
.ra-table { border-collapse: collapse; inline-size: 100%; }
.ra-table th { padding: 6px 8px; font-size: 0.75rem; font-weight: 600; text-align: center; white-space: nowrap; }
.ra-table th:first-child, .ra-table td:first-child { text-align: start; }
.ra-table td { padding: 2px 8px; border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)); }
.ra-table td:not(:first-child) { inline-size: 92px; }
.ra-table td:not(:first-child) :deep(.v-selection-control) { justify-content: center; }
.ra-group td { padding-block: 14px 6px; border: 0; font-size: 0.75rem; font-weight: 600; letter-spacing: 0.04em; text-transform: uppercase; opacity: 0.7; }
.ra-changed { background: rgba(var(--v-theme-primary), 0.12); }
</style>
