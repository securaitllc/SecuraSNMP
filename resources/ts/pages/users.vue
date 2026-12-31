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
      <VBtn @click="openCreateDialog">
        Add User
      </VBtn>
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
            :hint="form.role === 'display' ? 'Wallboard-only accounts never use MFA — they stay signed in on the TV.' : ''"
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
            class="mt-3 mb-1"
            :disabled="form.role === 'super_admin'"
            :hint="form.role === 'super_admin' ? 'Super admins always have it.' : 'This user gets the new look at the next page load. Off = the current interface. They can go back any time at /ui/classic.'"
            persistent-hint
          />
          <p class="text-caption text-medium-emphasis mb-4">
            When on, this user must set up an authenticator app on next sign-in. Off = password only.
          </p>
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
  </div>
</template>
