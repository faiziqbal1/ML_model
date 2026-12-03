import { useState } from 'react'
import ConfirmationDialog from './ConfirmationDialog'
import { allAvailablePermissions, canCreateRole, selectedPermissions, toggleAllPermissions, togglePermission } from './rolePermissions'

const API_URL = import.meta.env.VITE_API_URL ?? 'http://127.0.0.1:8000/api'
const inputClass = 'mt-1 w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-slate-100'
const buttonClass = 'rounded-lg bg-cyan-500 px-4 py-2 text-sm font-semibold text-slate-950 hover:bg-cyan-300 disabled:cursor-not-allowed disabled:opacity-50'
const ghostClass = 'rounded-lg border border-slate-700 px-3 py-1.5 text-xs text-slate-200 hover:bg-slate-800'

type Role = { role: string; permissions: string[]; id?: string; is_system?: boolean }

async function api(path: string, token: string, init?: RequestInit) {
  const r = await fetch(`${API_URL}${path}`, { ...init, headers: { Accept: 'application/json', Authorization: `Bearer ${token}`, 'Content-Type': 'application/json', ...(init?.headers ?? {}) } })
  const data = await r.json().catch(() => ({}))
  if (!r.ok) throw new Error((data as { message?: string }).message ?? `Request failed (${r.status})`)
  return data
}

export default function RoleEditor({
  token, organizationId, roles, permissionModules, canManage, onChange,
}: {
  token: string
  organizationId: string
  roles: Role[]
  permissionModules: Record<string, string[]>
  canManage: boolean
  onChange: () => Promise<void>
}) {
  const [editing, setEditing] = useState<Role | null>(null)
  const [viewing, setViewing] = useState<Role | null>(null)
  const [modalOpen, setModalOpen] = useState(false)
  const [name, setName] = useState('')
  const [perms, setPerms] = useState<string[]>([])
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [roleDeleteTarget, setRoleDeleteTarget] = useState<Role | null>(null)
  const modules = permissionModules ?? {}
  const availablePermissions = allAvailablePermissions(modules)
  const chosenPermissions = selectedPermissions(perms, availablePermissions)
  const allSelected = availablePermissions.length > 0 && availablePermissions.every((p) => chosenPermissions.includes(p))
  const canSaveCreate = canCreateRole(perms, availablePermissions)
  const noPermissionsMessage = 'At least one permission is required.'

  function toggle(p: string) { setPerms((cur) => togglePermission(cur, p)) }
  function toggleAll() { setPerms((cur) => toggleAllPermissions(cur, availablePermissions)) }
  function openCreate() { setEditing(null); setName(''); setPerms([]); setError(''); setModalOpen(true) }
  function openEdit(role: Role) { setEditing(role); setName(role.role); setPerms(role.permissions); setError(''); setModalOpen(true) }
  function closeModal() { setModalOpen(false); setEditing(null); setName(''); setPerms([]); setError('') }

  async function save() {
    if (!canManage) return
    if (!editing?.id && !canSaveCreate) { setError(noPermissionsMessage); return }
    setBusy(true); setError('')
    try {
      if (editing?.id) await api(`/organizations/${organizationId}/roles/${editing.id}`, token, { method: 'PATCH', body: JSON.stringify({ name, permissions: perms }) })
      else await api(`/organizations/${organizationId}/roles`, token, { method: 'POST', body: JSON.stringify({ name, permissions: perms }) })
      closeModal(); await onChange()
    } catch (e) { setError((e as Error).message) } finally { setBusy(false) }
  }

  async function remove(id: string) {
    if (!canManage) return
    setBusy(true); setError('')
    try { await api(`/organizations/${organizationId}/roles/${id}`, token, { method: 'DELETE' }); await onChange() } catch (e) { setError((e as Error).message) } finally { setBusy(false); setRoleDeleteTarget(null) }
  }

  return (
    <div className="mt-6 space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div><h3 className="font-semibold text-white">Roles</h3><p className="text-xs text-slate-400">Assigned permissions are shown per role; backend rechecks access.</p></div>
        {canManage && <button type="button" className={buttonClass} onClick={openCreate}>Create Role</button>}
      </div>
      {error && !modalOpen && <p className="text-sm text-rose-300" role="alert">{error}</p>}

      <div className="overflow-x-auto rounded-xl border border-slate-800">
        <table className="w-full text-left text-sm">
          <thead className="border-b border-slate-800 bg-slate-950 text-xs uppercase tracking-wide text-slate-500"><tr><th className="px-4 py-3">Role</th><th className="px-4 py-3">Type</th><th className="px-4 py-3">Permissions</th><th className="px-4 py-3">Actions</th></tr></thead>
          <tbody className="divide-y divide-slate-800">
            {roles.length === 0 && <tr><td className="px-4 py-4 text-slate-400" colSpan={4}>No roles available.</td></tr>}
            {roles.map((role) => <tr key={role.id ?? role.role}>
              <td className="px-4 py-3 font-medium text-white">{role.role}</td>
              <td className="px-4 py-3 text-xs text-slate-300">{role.is_system ? 'system' : 'custom'}</td>
              <td className="px-4 py-3 text-xs text-slate-400">{role.permissions.length} assigned</td>
              <td className="px-4 py-3"><div className="flex flex-wrap gap-2">
                <button type="button" className={ghostClass} onClick={() => setViewing(role)}>View permissions</button>
                {canManage && !role.is_system && role.id && <button type="button" className={ghostClass} onClick={() => openEdit(role)}>Edit</button>}
                {canManage && !role.is_system && role.id && <button type="button" className="rounded-lg border border-rose-900 px-3 py-1.5 text-xs text-rose-300" onClick={() => setRoleDeleteTarget(role)}>Delete</button>}
              </div></td>
            </tr>)}
          </tbody>
        </table>
      </div>

      {viewing && <div className="rounded-xl border border-slate-800 bg-slate-950 p-4" aria-label={`Permissions for ${viewing.role}`}>
        <div className="flex items-center justify-between"><h4 className="font-semibold text-white">{viewing.role} permissions</h4><button type="button" className="text-xs text-cyan-300" onClick={() => setViewing(null)}>Close</button></div>
        {viewing.permissions.length === 0 ? <p className="mt-2 text-xs text-slate-400">No permissions assigned.</p> : <ul className="mt-2 list-disc space-y-1 pl-5 text-xs text-slate-300">{viewing.permissions.map((p) => <li key={p}>{p.replace(/_/g, ' ')}</li>)}</ul>}
      </div>}

      {canManage && modalOpen && <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog" aria-modal="true" aria-label={editing ? `Edit role ${editing.role}` : 'Create role'}>
        <div className="max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-2xl border border-slate-700 bg-slate-900 p-5">
          <h4 className="font-semibold text-white">{editing ? `Edit role: ${editing.role}` : 'Create Role'}</h4>
          <label className="mt-3 block text-sm text-slate-300">Role name<input className={inputClass} value={name} onChange={(e) => setName(e.target.value)} maxLength={50} /></label>
          <label className="mt-3 flex items-center gap-2 rounded border border-slate-800 p-2 text-sm text-slate-200"><input type="checkbox" checked={allSelected} onChange={toggleAll} disabled={availablePermissions.length === 0} />Select All / Deselect All</label>
          <div className="mt-3 space-y-3">{Object.entries(modules).map(([module, keys]) => <fieldset key={module}><legend className="text-xs font-semibold uppercase tracking-wide text-slate-500">{module}</legend><div className="mt-1 flex flex-wrap gap-2">{keys.map((k) => <label key={k} className="flex items-center gap-1 rounded border border-slate-800 px-2 py-1 text-xs text-slate-300"><input type="checkbox" checked={perms.includes(k)} onChange={() => toggle(k)} />{k.replace(/_/g, ' ')}</label>)}</div></fieldset>)}</div>
          {!editing?.id && !canSaveCreate && <p className="mt-2 text-sm text-amber-300" role="alert">{noPermissionsMessage}</p>}
          {error && <p className="mt-2 text-sm text-rose-300" role="alert">{error}</p>}
          <div className="mt-4 flex gap-2"><button className={buttonClass} disabled={busy || (!editing?.id && !canSaveCreate)} onClick={() => void save()} type="button">{busy ? 'Saving…' : editing ? 'Save changes' : 'Create Role'}</button><button type="button" className="rounded-lg border border-slate-700 px-4 py-2 text-sm text-slate-200" onClick={closeModal} disabled={busy}>Cancel</button></div>
        </div>
      </div>}
      {roleDeleteTarget && <ConfirmationDialog title={`Delete role ${roleDeleteTarget.role}?`} itemName={roleDeleteTarget.role} description="This role will be removed; members assigned it may lose access. This cannot be undone." busy={busy} onCancel={() => setRoleDeleteTarget(null)} onConfirm={() => void remove(roleDeleteTarget.id!)} />}
    </div>
  )
}
