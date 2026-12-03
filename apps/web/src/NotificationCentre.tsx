import { useCallback, useEffect, useRef, useState } from 'react'
import { addNotificationsChangedListener, notifyNotificationsChanged } from './notificationSync'

const API_URL = import.meta.env.VITE_API_URL ?? 'http://127.0.0.1:8000/api'

type NotificationItem = {
  id: string
  kind: 'notification'
  type: string
  title: string
  message: string | null
  data: Record<string, unknown> | null
  essential: boolean
  read: boolean
  created_at: string | null
}
type AnnouncementItem = {
  id: string
  kind: 'announcement'
  title: string
  body: string
  status: string
  published_at: string | null
  read: boolean
  created_at: string | null
}
type Centre = {
  notifications: { data: NotificationItem[] }
  announcements: { data: AnnouncementItem[] }
  unread_notifications: number
  unread_announcements: number
  unread_count: number
}
type Filter = 'all' | 'notifications' | 'announcements'

async function api<T>(path: string, token: string, init?: RequestInit): Promise<T> {
  const response = await fetch(`${API_URL}${path}`, {
    ...init,
    headers: { Accept: 'application/json', Authorization: `Bearer ${token}`, 'Content-Type': 'application/json', ...(init?.headers ?? {}) },
  })
  const data = await response.json().catch(() => ({}))
  if (!response.ok) throw new Error((data as { message?: string }).message ?? `Request failed (${response.status})`)
  return data as T
}

export default function NotificationCentre({ token, organizationId }: { token: string; organizationId: string }) {
  const [open, setOpen] = useState(false)
  const [filter, setFilter] = useState<Filter>('all')
  const [unreadCount, setUnreadCount] = useState(0)
  const [notifications, setNotifications] = useState<NotificationItem[]>([])
  const [announcements, setAnnouncements] = useState<AnnouncementItem[]>([])
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')
  const [expanded, setExpanded] = useState<string | null>(null)
  const panelRef = useRef<HTMLDivElement>(null)

  const load = useCallback(async () => {
    if (!token || !organizationId) return
    setLoading(true)
    setError('')
    try {
      const data = await api<Centre>(`/organizations/${organizationId}/notifications/centre?per_page=20`, token)
      setNotifications(data.notifications?.data ?? [])
      setAnnouncements(data.announcements?.data ?? [])
      setUnreadCount(data.unread_count ?? 0)
    } catch (e) {
      setError((e as Error).message)
    } finally {
      setLoading(false)
    }
  }, [token, organizationId])

  // Load unread badge on org/token change + when opened; no uncontrolled polling.
  useEffect(() => { void load() }, [load, organizationId, token])
  useEffect(() => { if (open) void load() }, [open, load])
  useEffect(() => addNotificationsChangedListener(window, () => { void load() }), [load])

  // Close on outside click + Escape.
  useEffect(() => {
    function onDown(e: MouseEvent) { if (panelRef.current && !panelRef.current.contains(e.target as Node)) setOpen(false) }
    function onKey(e: KeyboardEvent) { if (e.key === 'Escape') setOpen(false) }
    if (open) { document.addEventListener('mousedown', onDown); document.addEventListener('keydown', onKey) }
    return () => { document.removeEventListener('mousedown', onDown); document.removeEventListener('keydown', onKey) }
  }, [open])

  async function markNotificationRead(id: string) {
    await api(`/organizations/${organizationId}/notifications/${id}/read`, token, { method: 'POST' })
    setNotifications((cur) => cur.map((n) => (n.id === id ? { ...n, read: true } : n)))
    await refreshCount()
    notifyNotificationsChanged()
  }
  async function markAnnouncementRead(id: string) {
    await api(`/organizations/${organizationId}/announcements/${id}/read`, token, { method: 'POST' })
    setAnnouncements((cur) => cur.map((a) => (a.id === id ? { ...a, read: true } : a)))
    await refreshCount()
    notifyNotificationsChanged()
  }
  async function markAllRead() {
    await Promise.allSettled([
      api(`/organizations/${organizationId}/notifications/read-all`, token, { method: 'POST' }),
      api(`/organizations/${organizationId}/announcements/read-all`, token, { method: 'POST' }),
    ])
    setNotifications((cur) => cur.map((n) => ({ ...n, read: true })))
    setAnnouncements((cur) => cur.map((a) => ({ ...a, read: true })))
    await refreshCount()
    notifyNotificationsChanged()
  }
  async function refreshCount() {
    try {
      const r = await api<{ unread_count: number }>(`/organizations/${organizationId}/notifications/unread-count`, token)
      setUnreadCount(r.unread_count ?? 0)
    } catch { /* keep prior count */ }
  }

  const filteredNotifications = filter === 'announcements' ? [] : notifications
  const filteredAnnouncements = filter === 'notifications' ? [] : announcements

  return (
    <div className="relative" ref={panelRef}>
      <button
        type="button"
        aria-label={`Notifications${unreadCount > 0 ? ` (${unreadCount} unread)` : ''}`}
        aria-expanded={open}
        className="relative rounded-lg border border-slate-700 px-3 py-2 text-sm text-slate-200 hover:bg-slate-800 disabled:cursor-not-allowed disabled:opacity-50"
        onClick={() => setOpen((v) => !v)}
      >
        {/* bell */}
        <span aria-hidden="true">🔔</span>
        {unreadCount > 0 && (
          <span className="absolute -right-1 -top-1 min-w-4 rounded-full bg-rose-500 px-1 text-[10px] font-bold text-white" role="status">
            {unreadCount > 99 ? '99+' : unreadCount}
          </span>
        )}
      </button>

      {open && (
        <div role="dialog" aria-label="Notification centre" className="absolute right-0 z-20 mt-2 w-[min(22rem,calc(100vw-1.5rem))] rounded-xl border border-slate-800 bg-slate-900 shadow-xl">
          <div className="flex items-center justify-between border-b border-slate-800 p-3">
            <span className="text-sm font-semibold text-white">Notifications</span>
            <button type="button" className="text-xs text-cyan-300 hover:text-cyan-200" onClick={() => void markAllRead()}>Mark all as read</button>
          </div>

          <div className="flex gap-1 border-b border-slate-800 p-2" role="tablist" aria-label="Filter">
            {(['all', 'notifications', 'announcements'] as Filter[]).map((f) => (
              <button key={f} type="button" role="tab" aria-selected={filter === f}
                className={`rounded-md px-2 py-1 text-xs capitalize ${filter === f ? 'bg-cyan-400 text-slate-950' : 'text-slate-300 hover:bg-slate-800'}`}
                onClick={() => setFilter(f)}>{f}</button>
            ))}
          </div>

          <div className="max-h-96 overflow-y-auto p-2">
            {loading && <p className="p-2 text-xs text-slate-400" role="status">Loading…</p>}
            {error && <p className="p-2 text-xs text-rose-300" role="alert">{error}</p>}
            {!loading && !error && filteredNotifications.length === 0 && filteredAnnouncements.length === 0 && (
              <p className="p-3 text-sm text-slate-400">You're all caught up.</p>
            )}

            {filteredNotifications.map((n) => (
              <div key={`n-${n.id}`} className={`mb-1 rounded-lg border p-2 ${n.read ? 'border-slate-800' : 'border-cyan-900 bg-cyan-950/30'}`}>
                <button type="button" className="w-full text-left" onClick={() => { setExpanded(expanded === `n-${n.id}` ? null : `n-${n.id}`); void markNotificationRead(n.id) }}>
                  <div className="flex items-center justify-between gap-2">
                    <span className="text-xs font-semibold text-cyan-300">System notification{n.essential ? ' · essential' : ''}</span>
                    {!n.read && <span className="size-2 rounded-full bg-cyan-400" aria-label="unread" />}
                  </div>
                  <p className="mt-1 text-sm text-white">{n.title}</p>
                </button>
                {n.message && <p className="mt-1 text-xs text-slate-400">{n.message}</p>}
                {expanded === `n-${n.id}` && n.data && <pre className="mt-1 max-h-24 overflow-auto rounded bg-slate-950 p-2 text-[10px] text-slate-400">{JSON.stringify(n.data, null, 2)}</pre>}
              </div>
            ))}

            {filteredAnnouncements.map((a) => (
              <div key={`a-${a.id}`} className={`mb-1 rounded-lg border p-2 ${a.read ? 'border-slate-800' : 'border-amber-900 bg-amber-950/20'}`}>
                <button type="button" className="w-full text-left" onClick={() => { setExpanded(expanded === `a-${a.id}` ? null : `a-${a.id}`); void markAnnouncementRead(a.id) }}>
                  <div className="flex items-center justify-between gap-2">
                    <span className="text-xs font-semibold text-amber-300">Company announcement</span>
                    {!a.read && <span className="size-2 rounded-full bg-amber-400" aria-label="unread" />}
                  </div>
                  <p className="mt-1 text-sm text-white">{a.title}</p>
                </button>
                {/* full content; output-encoded by React (no HTML injection) */}
                {expanded === `a-${a.id}` && <p className="mt-1 whitespace-pre-wrap text-xs text-slate-300">{a.body}</p>}
              </div>
            ))}
          </div>
        </div>
      )}
    </div>
  )
}
