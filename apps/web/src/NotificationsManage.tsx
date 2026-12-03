import { useCallback, useEffect, useState } from 'react'

const API_URL = import.meta.env.VITE_API_URL ?? 'http://127.0.0.1:8000/api'
const inputClass = 'mt-1 w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-slate-100'
const buttonClass = 'rounded-lg bg-cyan-500 px-4 py-2 text-sm font-semibold text-slate-950 hover:bg-cyan-300 disabled:cursor-not-allowed disabled:opacity-50'
const ghostClass = 'rounded-lg border border-slate-700 px-4 py-2 text-sm text-slate-200 hover:bg-slate-800'

type NotificationItem = { id: string; type: string; title: string; message: string | null; essential: boolean; active: boolean; read?: boolean; created_at?: string | null }

async function api<T>(path: string, token: string, init?: RequestInit): Promise<T> {
  const r = await fetch(`${API_URL}${path}`, { ...init, headers: { Accept: 'application/json', Authorization: `Bearer ${token}`, 'Content-Type': 'application/json', ...(init?.headers ?? {}) } })
  const data = await r.json().catch(() => ({}))
  if (!r.ok) throw new Error((data as { message?: string }).message ?? `Request failed (${r.status})`)
  return data as T
}

export default function NotificationsManage({ token, organizationId }: { token: string; organizationId: string }) {
  const [items, setItems] = useState<NotificationItem[]>([])
  const [type, setType] = useState('system')
  const [title, setTitle] = useState('')
  const [message, setMessage] = useState('')
  const [essential, setEssential] = useState(false)
  const [active, setActive] = useState(true)
  const [editing, setEditing] = useState<NotificationItem | null>(null)
  const [open, setOpen] = useState(false)
  const [busy, setBusy] = useState(false)
  const [status, setStatus] = useState('')
  const [error, setError] = useState('')
  const [loading, setLoading] = useState(false)

  const load = useCallback(async () => {
    setLoading(true); setError('')
    try {
      const d = await api<{ data: NotificationItem[] }>(`/organizations/${organizationId}/notifications?per_page=100`, token)
      setItems(d.data ?? [])
    } catch (e) { setError((e as Error).message) } finally { setLoading(false) }
  }, [token, organizationId])

  useEffect(() => { void load() }, [load])

  function openNew() { setEditing(null); setType('system'); setTitle(''); setMessage(''); setEssential(false); setActive(true); setStatus(''); setError(''); setOpen(true) }
  function openEdit(n: NotificationItem) { setEditing(n); setType(n.type); setTitle(n.title); setMessage(n.message ?? ''); setEssential(n.essential); setActive(n.active); setStatus(''); setError(''); setOpen(true) }

  async function submit(e: React.FormEvent) {
    e.preventDefault(); setBusy(true); setError(''); setStatus('')
    try {
      const payload = { type, title, message, essential, active }
      if (editing) await api(`/organizations/${organizationId}/notifications/${editing.id}`, token, { method: 'PATCH', body: JSON.stringify(payload) })
      else await api(`/organizations/${organizationId}/notifications`, token, { method: 'POST', body: JSON.stringify(payload) })
      setOpen(false); setEditing(null); await load(); setStatus('Notification saved.')
    } catch (e) { setError((e as Error).message) } finally { setBusy(false) }
  }

  return (
    <section className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div><h3 className="font-semibold text-white">Notifications</h3><p className="mt-1 text-xs text-slate-400">Manage notifications for this organization.</p></div>
        <button type="button" className={buttonClass} onClick={openNew}>Add New</button>
      </div>

      {error && !open && <p className="text-sm text-rose-300" role="alert">{error}</p>}
      {status && <span className="text-sm text-slate-300" role="status">{status}</span>}
      {loading && <p className="text-sm text-slate-400" role="status">Loading…</p>}

      <div className="overflow-x-auto rounded-2xl border border-slate-800 bg-slate-900">
        <table className="w-full text-left text-sm">
          <thead className="border-b border-slate-800 text-xs uppercase tracking-wide text-slate-500"><tr><th className="px-4 py-3">Title</th><th className="px-4 py-3">Type</th><th className="px-4 py-3">Message</th><th className="px-4 py-3">Essential</th><th className="px-4 py-3">Status</th><th className="px-4 py-3">Actions</th></tr></thead>
          <tbody className="divide-y divide-slate-800">
            {items.length === 0 && !loading && <tr><td className="px-4 py-4 text-slate-400" colSpan={6}>No notifications yet.</td></tr>}
            {items.map((n) => <tr key={n.id}>
              <td className="px-4 py-3 font-medium text-white">{n.title}</td>
              <td className="px-4 py-3 text-slate-300">{n.type}</td>
              <td className="px-4 py-3 text-slate-400">{n.message ?? '—'}</td>
              <td className="px-4 py-3 text-slate-300">{n.essential ? 'Yes' : 'No'}</td>
              <td className="px-4 py-3"><span className={n.active ? 'text-emerald-300' : 'text-slate-500'}>{n.active ? 'Active' : 'Inactive'}</span></td>
              <td className="px-4 py-3"><button type="button" className={ghostClass} onClick={() => openEdit(n)}>Edit</button></td>
            </tr>)}
          </tbody>
        </table>
      </div>

      {open && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog" aria-modal="true" aria-label={editing ? 'Edit notification' : 'Add new notification'}>
          <form onSubmit={submit} className="w-full max-w-lg space-y-3 rounded-2xl border border-slate-800 bg-slate-900 p-5">
            <h3 className="font-semibold text-white">{editing ? 'Edit notification' : 'Add New Notification'}</h3>
            <label className="block text-sm text-slate-300">Type<input className={inputClass} value={type} onChange={(e) => setType(e.target.value)} maxLength={50} /></label>
            <label className="block text-sm text-slate-300">Title<input className={inputClass} value={title} onChange={(e) => setTitle(e.target.value)} required maxLength={255} /></label>
            <label className="block text-sm text-slate-300">Message<textarea className={inputClass} value={message} onChange={(e) => setMessage(e.target.value)} rows={3} maxLength={5000} /></label>
            <label className="flex items-center gap-2 text-sm text-slate-300"><input type="checkbox" checked={essential} onChange={(e) => setEssential(e.target.checked)} /> Essential (always delivered)</label>
            <label className="flex items-center gap-2 text-sm text-slate-300"><input type="checkbox" checked={active} onChange={(e) => setActive(e.target.checked)} /> Active (visible to users)</label>
            {error && <p className="text-sm text-rose-300" role="alert">{error}</p>}
            <div className="flex items-center gap-3">
              <button className={buttonClass} disabled={busy} type="submit">{busy ? 'Saving…' : editing ? 'Save' : 'Add New'}</button>
              <button type="button" className={ghostClass} disabled={busy} onClick={() => { setOpen(false); setEditing(null); setError('') }}>Cancel</button>
            </div>
          </form>
        </div>
      )}
    </section>
  )
}
