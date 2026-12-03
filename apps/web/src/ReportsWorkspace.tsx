import { useCallback, useEffect, useState } from 'react'
import { Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'
import ConfirmationDialog from './ConfirmationDialog'

const API_URL = import.meta.env.VITE_API_URL ?? 'http://127.0.0.1:8000/api'
const inputClass = 'mt-1 w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-slate-100'
const buttonClass = 'rounded-lg bg-cyan-500 px-4 py-2 text-sm font-semibold text-slate-950 hover:bg-cyan-300 disabled:cursor-not-allowed disabled:opacity-50'

type Dataset = { id: string; name: string; organization_id: string; status: string; project_id?: string | null; metadata?: Record<string, unknown> | null }
type SavedReport = { id: string; name: string; source_id: string | null; source_type: string; result: Record<string, unknown> | null; created_at: string | null }

type NumericStat = { count: number; average: number; min: number; max: number; sum: number; median: number; missing: number }
type CatStat = { unique: number; most_frequent: Record<string, number>; distribution: Record<string, number>; missing: number }
type Report = {
  report_title: string; dataset_name: string; organization_name: string; generated_at: string
  records_analyzed: number; columns_analyzed: number; analysis_period: string; date_columns: string[]
  column_names: string[]; numeric: Record<string, NumericStat>; categorical: Record<string, CatStat>
  missing: Record<string, number>; missing_total: number; sample: Array<Record<string, unknown>>; insights: string[]; data_available: boolean
}

async function api<T>(path: string, token: string, init?: RequestInit): Promise<T> {
  const r = await fetch(`${API_URL}${path}`, { ...init, headers: { Accept: 'application/json', Authorization: `Bearer ${token}`, 'Content-Type': 'application/json', ...(init?.headers ?? {}) } })
  const data = await r.json().catch(() => ({}))
  if (!r.ok) throw new Error((data as { message?: string }).message ?? `Request failed (${r.status})`)
  return data as T
}

export default function ReportsWorkspace({ token, organizationId, datasets, hasPermission, organizationName }: { token: string; organizationId: string; datasets: Dataset[]; hasPermission: (p: string) => boolean; organizationName?: string }) {
  const [datasetId, setDatasetId] = useState('')
  const [name, setName] = useState('')
  const [generated, setGenerated] = useState<Report | null>(null)
  const [saved, setSaved] = useState<SavedReport[]>([])
  const [reportDeleteTarget, setReportDeleteTarget] = useState<SavedReport | null>(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [sampleSearch, setSampleSearch] = useState('')
  const canManage = hasPermission('manage_reports')

  const orgDatasets = datasets.filter((d) => d.organization_id === organizationId)
  const selected = orgDatasets.find((d) => d.id === datasetId) ?? null

  const loadSaved = useCallback(async () => { try { setSaved(await api<SavedReport[]>(`/organizations/${organizationId}/reports`, token)) } catch (e) { setError((e as Error).message) } }, [token, organizationId])
  useEffect(() => { void loadSaved() }, [loadSaved])

  async function generate() {
    if (!selected) { setError('Select a dataset first.'); return }
    setBusy(true); setError('')
    try {
      const report = await api<Report>(`/organizations/${organizationId}/datasets/${selected.id}/report`, token)
      setGenerated(report)
      if (canManage) {
        await api(`/organizations/${organizationId}/reports`, token, { method: 'POST', body: JSON.stringify({ name: name.trim() || report.report_title, source_type: 'dataset', source_id: selected.id, result: report }) })
        await loadSaved()
      }
    } catch (e) { setError((e as Error).message) } finally { setBusy(false) }
  }

  async function reopen(r: SavedReport) {
    setBusy(true); setError('')
    try { const full = await api<SavedReport>(`/organizations/${organizationId}/reports/${r.id}`, token); setGenerated((full.result ?? null) as Report | null); if (full.source_id) setDatasetId(full.source_id) }
    catch (e) { setError((e as Error).message) } finally { setBusy(false) }
  }

  async function remove(id: string) {
    if (!canManage) return
    setBusy(true); setError('')
    try { await api(`/organizations/${organizationId}/reports/${id}`, token, { method: 'DELETE' }); await loadSaved() } catch (e) { setError((e as Error).message) } finally { setBusy(false); setReportDeleteTarget(null) }
  }

  const g = generated
  const numericCols = g ? Object.keys(g.numeric) : []
  const catBars = g ? Object.entries(g.categorical).flatMap(([col, s]) => Object.entries(s.most_frequent).map(([name, value]) => ({ name: `${col}: ${name}`, value }))).slice(0, 12) : []
  const filteredSample = g ? g.sample.filter((row) => !sampleSearch.trim() || JSON.stringify(row).toLowerCase().includes(sampleSearch.trim().toLowerCase())) : []

  return (
    <div className="space-y-5">
      <p className="text-sm text-slate-400">Standalone dataset analysis — separate from Prediction results. Statistics and charts are derived from actual data. Not ML predictions; no causation inferred.</p>

      <div className="grid gap-4 lg:grid-cols-3">
        <div className="space-y-3 rounded-2xl border border-slate-800 bg-slate-900 p-5">
          <label className="block text-sm text-slate-300">Dataset
            <select className={inputClass} value={datasetId} onChange={(e) => { setDatasetId(e.target.value); setGenerated(null) }}><option value="">Select a dataset</option>{orgDatasets.map((d) => <option key={d.id} value={d.id}>{d.name}</option>)}</select></label>
          {orgDatasets.length === 0 && <p className="text-xs text-slate-500">No datasets in this organization.</p>}
          {canManage && <label className="block text-sm text-slate-300">Report name<input className={inputClass} value={name} onChange={(e) => setName(e.target.value)} maxLength={255} placeholder="Optional" /></label>}
          <button className={buttonClass} disabled={busy || !selected} onClick={() => void generate()}>{busy ? 'Generating…' : 'Generate report'}</button>
          {!canManage && <p className="text-xs text-slate-500">Saving requires manage_reports.</p>}
        </div>
        <div className="rounded-2xl border border-slate-800 bg-slate-900 p-5 lg:col-span-2">
          <h3 className="font-semibold text-white">Selected dataset</h3>
          {!selected ? <p className="mt-2 text-sm text-slate-400">Select a dataset to review its structure.</p> : <p className="mt-2 text-sm text-slate-300">{selected.name} · {String(selected.metadata?.row_count ?? '?')} rows · {(selected.metadata?.columns as string[] | undefined)?.length ?? '?'} columns</p>}
        </div>
      </div>

      {error && <p className="text-sm text-rose-300" role="alert">{error}</p>}

      {g && (
        <div className="space-y-4">
          {/* Overview */}
          <div className="rounded-2xl border border-slate-800 bg-slate-900 p-5">
            <h3 className="text-lg font-semibold text-white">{g.report_title}</h3>
            <div className="mt-3 grid gap-2 text-sm sm:grid-cols-2 lg:grid-cols-4">
              <Stat k="Dataset" v={g.dataset_name} /><Stat k="Organization" v={g.organization_name || organizationName || ''} /><Stat k="Generated" v={new Date(g.generated_at).toLocaleString()} />
              <Stat k="Records analyzed" v={String(g.records_analyzed)} /><Stat k="Columns analyzed" v={String(g.columns_analyzed)} /><Stat k="Analysis period" v={g.analysis_period} /><Stat k="Missing values" v={String(g.missing_total)} />
              <Stat k="Analysis" v="Descriptive dataset analysis" />
            </div>
            {!g.data_available && <p className="mt-2 text-xs text-amber-300">Raw dataset file is unavailable; showing any stored metadata.</p>}
          </div>

          {/* Business insights */}
          <div className="rounded-2xl border border-slate-800 bg-slate-900 p-5"><h3 className="font-semibold text-white">Business insights (from actual data)</h3><ul className="mt-2 list-disc space-y-1 pl-5 text-sm text-slate-300">{g.insights.map((x, i) => <li key={i}>{x}</li>)}</ul></div>

          {/* Visualizations */}
          <div className="grid gap-4 lg:grid-cols-2">
            <div className="rounded-2xl border border-slate-800 bg-slate-900 p-4"><h3 className="text-sm font-semibold text-white">Numeric summary (average / min / max)</h3>
              {numericCols.length === 0 ? <p className="mt-2 text-xs text-slate-500">No suitable numeric columns.</p> : <div className="mt-3 h-56"><ResponsiveContainer width="100%" height="100%"><BarChart data={numericCols.map((c) => ({ name: c, average: g.numeric[c].average, min: g.numeric[c].min, max: g.numeric[c].max }))}><CartesianGrid strokeDasharray="3 3" stroke="#1e293b" /><XAxis dataKey="name" stroke="#94a3b8" /><YAxis stroke="#94a3b8" /><Tooltip /><Bar dataKey="average" fill="#22d3ee" /><Bar dataKey="min" fill="#34d399" /><Bar dataKey="max" fill="#a78bfa" /></BarChart></ResponsiveContainer></div>}</div>
            <div className="rounded-2xl border border-slate-800 bg-slate-900 p-4"><h3 className="text-sm font-semibold text-white">Category frequency</h3>
              {catBars.length === 0 ? <p className="mt-2 text-xs text-slate-500">No categorical distribution available.</p> : <div className="mt-3 h-56"><ResponsiveContainer width="100%" height="100%"><BarChart data={catBars}><CartesianGrid strokeDasharray="3 3" stroke="#1e293b" /><XAxis dataKey="name" stroke="#94a3b8" /><YAxis allowDecimals={false} stroke="#94a3b8" /><Tooltip /><Bar dataKey="value" fill="#22d3ee" /></BarChart></ResponsiveContainer></div>}</div>
          </div>

          {/* Numeric table */}
          {numericCols.length > 0 && <div className="rounded-2xl border border-slate-800 bg-slate-900 p-4"><h3 className="text-sm font-semibold text-white">Numeric statistics</h3>
            <div className="mt-2 overflow-x-auto"><table className="min-w-full text-left text-sm"><thead><tr className="border-b border-slate-800 text-slate-400"><th className="px-2 py-1">Column</th><th className="px-2 py-1">Count</th><th className="px-2 py-1">Average</th><th className="px-2 py-1">Min</th><th className="px-2 py-1">Max</th><th className="px-2 py-1">Sum</th><th className="px-2 py-1">Median</th><th className="px-2 py-1">Missing</th></tr></thead>
              <tbody>{numericCols.map((c) => { const s = g.numeric[c]; return <tr key={c} className="border-b border-slate-900"><td className="px-2 py-1 text-white">{c}</td><td className="px-2 py-1">{s.count}</td><td className="px-2 py-1">{s.average.toFixed(4)}</td><td className="px-2 py-1">{s.min}</td><td className="px-2 py-1">{s.max}</td><td className="px-2 py-1">{s.sum.toFixed(4)}</td><td className="px-2 py-1">{s.median.toFixed(4)}</td><td className="px-2 py-1">{s.missing}</td></tr> })}</tbody></table></div></div>}

          {/* Sample table */}
          <div className="rounded-2xl border border-slate-800 bg-slate-900 p-4"><div className="flex flex-wrap items-center justify-between gap-2"><h3 className="text-sm font-semibold text-white">Sample records</h3><input className={inputClass + ' max-w-xs'} placeholder="Search sample…" value={sampleSearch} onChange={(e) => setSampleSearch(e.target.value)} /></div>
            <div className="mt-2 overflow-x-auto"><table className="min-w-full text-left text-sm"><thead><tr className="border-b border-slate-800 text-slate-400">{g.column_names.map((c) => <th key={c} className="px-2 py-1">{c}</th>)}</tr></thead><tbody>{filteredSample.map((row, i) => <tr key={i} className="border-b border-slate-900">{g.column_names.map((c) => <td key={c} className="px-2 py-1 text-slate-300">{String(row[c] ?? '')}</td>)}</tr>)}</tbody></table></div></div>

          {/* Export */}
          {selected && <a className="inline-block rounded-lg border border-slate-700 px-3 py-2 text-sm text-cyan-300" href={`${API_URL}/organizations/${organizationId}/datasets/${selected.id}/report?format=csv`} onClick={(e) => { e.preventDefault(); void downloadCsv(token, `${API_URL}/organizations/${organizationId}/datasets/${selected.id}/report?format=csv`) }}>Export CSV</a>}
        </div>
      )}

      <div className="rounded-2xl border border-slate-800 bg-slate-900 p-5"><h3 className="font-semibold text-white">Saved reports</h3>
        {saved.length === 0 ? <p className="mt-2 text-sm text-slate-400">No saved reports yet.</p> : <ul className="mt-3 space-y-2">{saved.map((r) => <li key={r.id} className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-slate-800 p-3"><button type="button" className="text-left text-sm text-white hover:text-cyan-300" onClick={() => void reopen(r)}>{r.name}<span className="block text-xs text-slate-500">{r.source_type} · {r.created_at ? new Date(r.created_at).toLocaleString() : ''}</span></button>{canManage && <button type="button" className="rounded border border-rose-900 px-2 py-1 text-xs text-rose-300" onClick={() => setReportDeleteTarget(r)}>Delete</button>}</li>)}</ul>}</div>
      {reportDeleteTarget && <ConfirmationDialog title={`Delete report ${reportDeleteTarget.name}?`} itemName={reportDeleteTarget.name} description="This saved report will be removed; source data is not deleted. This cannot be undone." busy={busy} onCancel={() => setReportDeleteTarget(null)} onConfirm={() => void remove(reportDeleteTarget.id)} />}
    </div>
  )
}

function Stat({ k, v }: { k: string; v: string }) { return <div className="rounded-lg border border-slate-800 bg-slate-950 p-2"><p className="text-xs text-slate-500">{k}</p><p className="truncate text-sm text-white" title={v}>{v}</p></div> }

async function downloadCsv(token: string, url: string) {
  const r = await fetch(url, { headers: { Accept: 'text/csv', Authorization: `Bearer ${token}` } })
  if (!r.ok) return
  const blob = await r.blob(); const a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = 'report.csv'; a.click(); URL.revokeObjectURL(a.href)
}
