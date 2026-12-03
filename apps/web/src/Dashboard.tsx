import { useCallback, useEffect, useState } from 'react'
import { Bar, BarChart, CartesianGrid, Line, LineChart, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'

const API_URL = import.meta.env.VITE_API_URL ?? 'http://127.0.0.1:8000/api'
const inputClass = 'mt-1 rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-slate-100'

type Period = 'last_7_days' | 'last_30_days' | 'last_90_days' | 'custom'
type Totals = { projects: number; datasets: number; trained_models: number; prediction_runs: number; successful_training: number; successful_predictions: number; failed_runs: number }
type Analytics = {
  period: { from: string; to: string; days: number }
  totals: Totals
  activity: Array<{ date: string; training: number; prediction: number; successful: number; failed: number }>
  recent_activity: Array<{ type: string; label: string; title: string; at: string | null }>
  insights: string[]
}

async function api<T>(path: string, token: string): Promise<T> {
  const r = await fetch(`${API_URL}${path}`, { headers: { Accept: 'application/json', Authorization: `Bearer ${token}` } })
  const data = await r.json().catch(() => ({}))
  if (!r.ok) throw new Error((data as { message?: string }).message ?? `Request failed (${r.status})`)
  return data as T
}

export default function Dashboard({ token, organizationId, organizationName }: { token: string; organizationId: string; organizationName?: string }) {
  const [period, setPeriod] = useState<Period>('last_30_days')
  const [from, setFrom] = useState('')
  const [to, setTo] = useState('')
  const [data, setData] = useState<Analytics | null>(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')

  const load = useCallback(async () => {
    if (!organizationId) return
    setLoading(true); setError('')
    try {
      const params = new URLSearchParams({ period })
      if (period === 'custom' && from && to) { params.set('from', from); params.set('to', to) }
      setData(await api<Analytics>(`/organizations/${organizationId}/dashboard?${params.toString()}`, token))
    } catch (e) { setError((e as Error).message); setData(null) } finally { setLoading(false) }
  }, [token, organizationId, period, from, to])

  useEffect(() => { void load() }, [load])

  const t = data?.totals
  const cards = t ? [
    { label: 'Total Projects', value: t.projects },
    { label: 'Total Datasets', value: t.datasets },
    { label: 'Total Trained Models', value: t.trained_models },
    { label: 'Total Prediction Runs', value: t.prediction_runs },
    { label: 'Successful Training', value: t.successful_training },
    { label: 'Successful Predictions', value: t.successful_predictions },
    { label: 'Failed Runs', value: t.failed_runs },
    { label: 'Recent Activity', value: data?.recent_activity.length ?? 0 },
  ] : []

  return (
    <section className="space-y-5">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h2 className="text-lg font-semibold text-white">{organizationName ? `${organizationName} activity` : 'Organization activity'}</h2>
          <p className="text-sm text-slate-400">Organization-scoped data and ML activity. {data ? `${data.period.from.slice(0, 10)} → ${data.period.to.slice(0, 10)}` : ''}</p>
        </div>
        <div className="flex flex-wrap items-end gap-2">
          <label className="text-sm text-slate-300">Period
            <select className={inputClass} value={period} onChange={(e) => setPeriod(e.target.value as Period)}>
              <option value="last_7_days">Last 7 days</option><option value="last_30_days">Last 30 days</option><option value="last_90_days">Last 90 days</option><option value="custom">Custom range</option>
            </select></label>
          {period === 'custom' && (<>
            <label className="text-sm text-slate-300">From<input type="date" className={inputClass} value={from} onChange={(e) => setFrom(e.target.value)} /></label>
            <label className="text-sm text-slate-300">To<input type="date" className={inputClass} value={to} onChange={(e) => setTo(e.target.value)} /></label>
          </>)}
        </div>
      </div>

      {error && <p className="text-sm text-rose-300" role="alert">{error}</p>}
      {loading && <p className="text-sm text-slate-400" role="status">Loading dashboard…</p>}

      {!loading && !error && (
        <>
          <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            {cards.map((c) => <div key={c.label} className="rounded-xl border border-slate-800 bg-slate-900 p-4"><p className="text-xs uppercase tracking-wide text-slate-500">{c.label}</p><p className="mt-1 text-2xl font-semibold text-white">{c.value}</p></div>)}
          </div>

          {(!t || (t.projects === 0 && t.datasets === 0 && t.trained_models === 0 && t.prediction_runs === 0)) ? (
            <p className="rounded-xl border border-slate-800 bg-slate-900 p-6 text-sm text-slate-400">No organization activity yet. Create a project and upload data in Process → Overview to get started.</p>
          ) : (
            <>
              <div className="grid gap-4 lg:grid-cols-2">
                <div className="rounded-2xl border border-slate-800 bg-slate-900 p-4">
                  <h3 className="text-sm font-semibold text-white">Training vs prediction activity over time</h3>
                  <div className="mt-3 h-56"><ResponsiveContainer width="100%" height="100%"><LineChart data={data?.activity ?? []}><CartesianGrid strokeDasharray="3 3" stroke="#1e293b" /><XAxis dataKey="date" stroke="#94a3b8" minTickGap={24} /><YAxis allowDecimals={false} stroke="#94a3b8" /><Tooltip /><Line type="monotone" dataKey="training" stroke="#22d3ee" dot={false} name="Training" /><Line type="monotone" dataKey="prediction" stroke="#a78bfa" dot={false} name="Prediction" /></LineChart></ResponsiveContainer></div>
                </div>
                <div className="rounded-2xl border border-slate-800 bg-slate-900 p-4">
                  <h3 className="text-sm font-semibold text-white">Successful vs failed runs</h3>
                  <div className="mt-3 h-56"><ResponsiveContainer width="100%" height="100%"><BarChart data={data?.activity ?? []}><CartesianGrid strokeDasharray="3 3" stroke="#1e293b" /><XAxis dataKey="date" stroke="#94a3b8" minTickGap={24} /><YAxis allowDecimals={false} stroke="#94a3b8" /><Tooltip /><Bar dataKey="successful" fill="#34d399" name="Successful" /><Bar dataKey="failed" fill="#f87171" name="Failed" /></BarChart></ResponsiveContainer></div>
                </div>
              </div>

              {data?.insights && data.insights.length > 0 && <div className="rounded-xl border border-slate-800 bg-slate-900 p-4"><h3 className="text-sm font-semibold text-white">Observations from actual data</h3><ul className="mt-2 list-disc space-y-1 pl-5 text-sm text-slate-300">{data.insights.map((o, i) => <li key={i}>{o}</li>)}</ul></div>}

              <div className="rounded-2xl border border-slate-800 bg-slate-900 p-4">
                <h3 className="text-sm font-semibold text-white">Recent activity</h3>
                {data?.recent_activity.length ? <ul className="mt-2 divide-y divide-slate-800">{data.recent_activity.map((a, i) => <li key={i} className="flex items-center justify-between gap-3 py-2 text-sm"><span><span className="text-white">{a.title}</span> <span className="text-slate-400">· {a.label}</span></span><span className="text-xs text-slate-500">{a.at ? new Date(a.at).toLocaleString() : ''}</span></li>)}</ul> : <p className="mt-2 text-sm text-slate-400">No recent activity in this period.</p>}
              </div>
            </>
          )}
        </>
      )}
    </section>
  )
}
