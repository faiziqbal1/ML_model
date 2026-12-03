import { useCallback, useEffect, useState } from 'react'
import { addNotificationsChangedListener, notifyNotificationsChanged } from './notificationSync'

const API_URL = import.meta.env.VITE_API_URL ?? 'http://127.0.0.1:8000/api'
const inputClass = 'mt-1 w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-slate-100'
const buttonClass = 'rounded-lg bg-cyan-500 px-4 py-2 text-sm font-semibold text-slate-950 hover:bg-cyan-300 disabled:cursor-not-allowed disabled:opacity-50'
const ghostClass = 'rounded-lg border border-slate-700 px-3 py-1.5 text-xs text-slate-200 hover:bg-slate-800 disabled:opacity-50'

type Announcement = { id: string; title: string; body: string; status: string; published_at: string | null; created_at: string | null; updated_at: string | null }

async function api<T>(path: string, token: string, init?: RequestInit): Promise<T> {
  const r = await fetch(`${API_URL}${path}`, { ...init, headers: { Accept: 'application/json', Authorization: `Bearer ${token}`, 'Content-Type': 'application/json', ...(init?.headers ?? {}) } })
  const data = await r.json().catch(() => ({}))
  if (!r.ok) throw new Error((data as { message?: string }).message ?? `Request failed (${r.status})`)
  return data as T
}

export default function AnnouncementsManage({ token, organizationId }: { token: string; organizationId: string }) {
  const [items, setItems] = useState<Announcement[]>([])
  const [title, setTitle] = useState('')
  const [body, setBody] = useState('')
  const [editing, setEditing] = useState<Announcement | null>(null)
  const [open, setOpen] = useState(false)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [loading, setLoading] = useState(false)

  const load = useCallback(async () => {
    setLoading(true); setError('')
    try {
      const data = await api<{ data: Announcement[] }>(`/organizations/${organizationId}/announcements?per_page=100`, token)
      setItems(data.data ?? [])
    } catch (e) { setError((e as Error).message) } finally { setLoading(false) }
  }, [token, organizationId])

  useEffect(() => { void load() }, [load])

  function openNew() { setEditing(null); setTitle(''); setBody(''); setError(''); setOpen(true) }
  function openEdit(a: Announcement) { setEditing(a); setTitle(a.title); setBody(a.body); setError(''); setOpen(true) }

  async function submit(e: React.FormEvent) {
    e.preventDefault(); setBusy(true); setError('')
    try {
      if (editing) await api(`/organizations/${organizationId}/announcements/${editing.id}`, token, { method: 'PATCH', body: JSON.stringify({ title, body }) })
      else await api(`/organizations/${organizationId}/announcements`, token, { method: 'POST', body: JSON.stringify({ title, body }) })
      setOpen(false); setEditing(null); setTitle(''); setBody(''); await load(); notifyNotificationsChanged()
    } catch (e) { setError((e as Error).message) } finally { setBusy(false) }
  }

  async function action(id: string, what: 'publish' | 'deactivate') {
    setBusy(true); setError('')
    try { await api(`/organizations/${organizationId}/announcements/${id}/${what}`, token, { method: 'POST' }); await load(); notifyNotificationsChanged() }
    catch (e) { setError((e as Error).message) } finally { setBusy(false) }
  }

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div><h3 className="font-semibold text-white">Announcements</h3><p className="mt-1 text-xs text-slate-400">Manage announcements for this organization.</p></div>
        <button type="button" className={buttonClass} onClick={openNew}>Add New</button>
      </div>

      {error && !open && <p className="text-sm text-rose-300" role="alert">{error}</p>}
      {loading && <p className="text-sm text-slate-400" role="status">Loading…</p>}

      <div className="overflow-x-auto rounded-2xl border border-slate-800 bg-slate-900">
        <table className="w-full text-left text-sm">
          <thead className="border-b border-slate-800 text-xs uppercase tracking-wide text-slate-500"><tr><th className="px-4 py-3">Title</th><th className="px-4 py-3">Status</th><th className="px-4 py-3">Published</th><th className="px-4 py-3">Actions</th></tr></thead>
          <tbody className="divide-y divide-slate-800">
            {!loading && items.length === 0 && <tr><td className="px-4 py-4 text-slate-400" colSpan={4}>No announcements yet.</td></tr>}
            {items.map((a) => <tr key={a.id}>
              <td className="px-4 py-3"><p className="font-medium text-white">{a.title}</p><p className="mt-1 line-clamp-2 text-xs text-slate-400">{a.body}</p></td>
              <td className="px-4 py-3 text-slate-300">{a.status}</td>
              <td className="px-4 py-3 text-xs text-slate-500">{a.published_at ? new Date(a.published_at).toLocaleString() : `Created ${a.created_at ? new Date(a.created_at).toLocaleString() : ''}`}</td>
              <td className="px-4 py-3"><div className="flex flex-wrap gap-2">
                <button type="button" className={ghostClass} disabled={busy} onClick={() => openEdit(a)}>Edit</button>
                {a.status !== 'published' && <button type="button" className="rounded-lg border border-emerald-800 px-3 py-1.5 text-xs text-emerald-300 disabled:opacity-50" disabled={busy} onClick={() => void action(a.id, 'publish')}>Publish</button>}
                {a.status === 'published' && <button type="button" className="rounded-lg border border-amber-800 px-3 py-1.5 text-xs text-amber-300 disabled:opacity-50" disabled={busy} onClick={() => void action(a.id, 'deactivate')}>Deactivate</button>}
              </div></td>
            </tr>)}
          </tbody>
        </table>
      </div>

      {open && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog" aria-modal="true" aria-label={editing ? 'Edit announcement' : 'Add new announcement'}>
          <form onSubmit={submit} className="w-full max-w-lg space-y-3 rounded-2xl border border-slate-800 bg-slate-900 p-5">
            <h3 className="font-semibold text-white">{editing ? 'Edit announcement' : 'Add New Announcement'}</h3>
            <label className="block text-sm text-slate-300">Title<input className={inputClass} value={title} onChange={(e) => setTitle(e.target.value)} required maxLength={255} /></label>
            <label className="block text-sm text-slate-300">Message<textarea className={inputClass} value={body} onChange={(e) => setBody(e.target.value)} required maxLength={10000} rows={4} /></label>
            {error && <p className="text-sm text-rose-300" role="alert">{error}</p>}
            <div className="flex gap-2">
              <button className={buttonClass} disabled={busy} type="submit">{busy ? 'Saving…' : editing ? 'Save' : 'Create draft'}</button>
              <button type="button" className="rounded-lg border border-slate-700 px-4 py-2 text-sm text-slate-200" onClick={() => { setOpen(false); setEditing(null); setError('') }}>Cancel</button>
            </div>
          </form>
        </div>
      )}
    </div>
  )
}

export function AnnouncementsPanel({ token, organizationId }: { token: string; organizationId: string }) {
  const [items, setItems] = useState<Announcement[]>([])
  const [error, setError] = useState('')
  const loadPanel = useCallback(() => {
    setError('')
    return api<{ data: Announcement[] }>(`/organizations/${organizationId}/notifications/centre?per_page=20`, token)
      .then((d) => setItems(((d as unknown as { announcements?: { data: Announcement[] } }).announcements?.data) ?? []))
      .catch((e) => setError((e as Error).message))
  }, [token, organizationId])
  useEffect(() => { void loadPanel() }, [loadPanel])
  useEffect(() => addNotificationsChangedListener(window, () => { void loadPanel() }), [loadPanel])
  return (
    <section className="space-y-3">
      {error && <p className="text-sm text-rose-300">{error}</p>}
      {items.length === 0 ? <p className="rounded-xl border border-slate-800 p-4 text-sm text-slate-400">No announcements.</p> :
        items.map((a) => <article key={a.id} className="rounded-xl border border-slate-800 bg-slate-900 p-4"><h3 className="font-semibold text-white">{a.title}</h3><p className="mt-2 whitespace-pre-wrap text-sm text-slate-300">{a.body}</p>{a.published_at && <p className="mt-2 text-xs text-slate-500">{new Date(a.published_at).toLocaleString()}</p>}</article>)}
    </section>
  )
}
