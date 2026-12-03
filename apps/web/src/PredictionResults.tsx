import { useMemo, useState } from 'react'
import {
  Bar,
  BarChart,
  CartesianGrid,
  Cell,
  Legend,
  Line,
  LineChart,
  Pie,
  PieChart,
  ResponsiveContainer,
  Scatter,
  ScatterChart,
  Tooltip,
  XAxis,
  YAxis,
} from 'recharts'

const inputClass =
  'mt-1 w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-slate-100 outline-none focus:border-cyan-400'
const PAGE_SIZE = 25
const CHART_COLORS = ['#22d3ee', '#a78bfa', '#34d399', '#fbbf24', '#f87171', '#60a5fa', '#f472b6', '#94a3b8']

export type PredictionProbability = { class: string | number | boolean | null; probability: number }
export type OriginalValue = string | number | boolean | null
export type PredictionRow = {
  row: number
  prediction: string | number | boolean | null
  probabilities: PredictionProbability[] | null
  original?: Record<string, OriginalValue>
}
export type PredictionRun = {
  id: string
  name: string
  model_id: string
  model_name: string | null
  input_filename: string
  row_count: number | null
  status: string
  error_message: string | null
  created_at: string
  completed_at: string | null
  organization_id?: string
  ml_job_id?: string | null
  training_job_id?: string | null
  dataset_id?: string | null
  dataset_name?: string | null
  model_type?: string | null
  algorithm?: string | null
  problem_type?: string | null
  prediction_type?: string | null
  target_column?: string | null
  project_id?: string | null
  project_name?: string | null
  total_input_rows?: number | null
  total_rows?: number | null
  successful_rows?: number | null
  failed_rows?: number | null
  started_at?: string | null
  duration_seconds?: number | null
}
export type PredictionResultsPayload = {
  predictions: PredictionRow[]
  metadata: {
    model_id?: string
    model_name?: string
    model_type?: string
    algorithm?: string
    problem_type?: 'classification' | 'regression' | string
    prediction_type?: string
    target_column?: string
    feature_schema?: Array<{ name: string; type: string }>
    supports_probabilities?: boolean
    ignored_columns?: string[]
    input_columns?: string[]
    metrics?: Record<string, number | null>
    evaluation?: { metrics?: Record<string, number | null>; warnings?: string[] } | null
    warnings?: string[]
  }
}

type FlatRow = { row: number; prediction: string | number | boolean | null; [key: string]: unknown }
type View = 'report' | 'table' | 'chart' | 'analysis'
type Aggregation = 'sum' | 'average' | 'count' | 'min' | 'max'
type ChartType = 'bar' | 'line' | 'pie' | 'scatter' | 'histogram'

const PREDICTION_FIELD = 'prediction'

function isNumber(v: unknown): v is number {
  return typeof v === 'number' && Number.isFinite(v)
}
function isNumericValue(v: unknown): boolean {
  if (isNumber(v)) return true
  if (typeof v === 'string' && v.trim() !== '' && Number.isFinite(Number(v))) return true
  return false
}
function toNumber(v: unknown): number {
  return isNumber(v) ? v : Number(v)
}
function cellText(v: unknown): string {
  if (v === null || v === undefined) return ''
  if (typeof v === 'boolean') return v ? 'true' : 'false'
  return String(v)
}

function aggregate(values: number[], agg: Aggregation): number {
  if (values.length === 0) return 0
  switch (agg) {
    case 'sum': return values.reduce((a, b) => a + b, 0)
    case 'average': return values.reduce((a, b) => a + b, 0) / values.length
    case 'count': return values.length
    case 'min': return Math.min(...values)
    case 'max': return Math.max(...values)
  }
}

function numericStats(values: number[]) {
  if (values.length === 0) return null
  const sum = values.reduce((a, b) => a + b, 0)
  const sorted = [...values].sort((a, b) => a - b)
  return {
    count: values.length,
    sum,
    average: sum / values.length,
    min: sorted[0],
    max: sorted[sorted.length - 1],
  }
}

function fmt(n: number): string {
  if (!Number.isFinite(n)) return '—'
  return Math.abs(n) >= 1000 ? n.toLocaleString(undefined, { maximumFractionDigits: 2 }) : n.toLocaleString(undefined, { maximumFractionDigits: 4 })
}

export default function PredictionResults({
  results,
  predictionRun,
}: {
  results: PredictionResultsPayload
  predictionRun: PredictionRun
}) {
  const [view, setView] = useState<View>('report')

  // Single reusable analytical dataset: original input columns + appended prediction.
  const { rows, inputColumns, predictionNumeric, hasProbabilities, allColumns } = useMemo(() => {
    const preds = results.predictions ?? []
    const metaCols = results.metadata.input_columns ?? []
    const detected: string[] = metaCols.filter((k) => k !== PREDICTION_FIELD && k !== 'row')
    for (const p of preds) {
      for (const k of Object.keys(p.original ?? {})) {
        if (k !== PREDICTION_FIELD && k !== 'row' && !detected.includes(k)) detected.push(k)
      }
    }
    const flat: FlatRow[] = preds.map((p) => ({
      ...(p.original ?? {}),
      row: p.row,
      [PREDICTION_FIELD]: p.prediction,
    }))
    const numericPreds = flat.map((r) => r[PREDICTION_FIELD]).filter(isNumericValue).length
    // `problem_type` is persisted model metadata; numeric class labels are NOT regression.
    const predictionNumeric = results.metadata.problem_type === 'regression' && numericPreds > 0 && numericPreds >= flat.length / 2
    const allColumns = ['row', ...detected.filter((c) => c !== PREDICTION_FIELD && c !== 'row'), PREDICTION_FIELD]
    return {
      rows: flat,
      inputColumns: detected,
      predictionNumeric,
      hasProbabilities: Boolean(results.metadata.supports_probabilities) || preds.some((p) => (p.probabilities?.length ?? 0) > 0),
      allColumns,
    }
  }, [results])

  const columnKinds = useMemo(() => {
    const kinds: Record<string, 'number' | 'category'> = {}
    for (const col of allColumns) {
      const vals = rows.map((r) => r[col]).filter((v) => v !== null && v !== undefined && v !== '')
      const numeric = vals.length > 0 && vals.filter(isNumericValue).length >= vals.length / 2
      kinds[col] = numeric ? 'number' : 'category'
    }
    kinds[PREDICTION_FIELD] = predictionNumeric ? 'number' : 'category'
    return kinds
  }, [rows, allColumns, predictionNumeric])

  return (
    <div className="space-y-3">
      {/* View switcher — same result dataset, no rerun */}
      <div className="mt-4 inline-flex flex-wrap gap-1 rounded-lg border border-slate-800 bg-slate-950 p-1" role="tablist" aria-label="Result views">
        {(['report', 'table', 'chart', 'analysis'] as View[]).map((v) => (
          <button
            key={v}
            role="tab"
            aria-selected={view === v}
            type="button"
            className={`rounded-md px-3 py-1.5 text-sm capitalize transition ${view === v ? 'bg-cyan-400 font-semibold text-slate-950' : 'text-slate-300 hover:bg-slate-800'}`}
            onClick={() => setView(v)}
          >
            {v === 'report' ? 'Report' : v === 'table' ? 'Table' : v === 'chart' ? 'Chart' : 'Analysis'}
          </button>
        ))}
      </div>

      <div className="mt-4">
        {view === 'report' && (
          <ReportView rows={rows} inputColumns={inputColumns} predictionRun={predictionRun} results={results} predictionNumeric={predictionNumeric} hasProbabilities={hasProbabilities} allColumns={allColumns} columnKinds={columnKinds} />
        )}
        {view === 'table' && (
          <TableView rows={rows} allColumns={allColumns} columnKinds={columnKinds} />
        )}
        {view === 'chart' && (
          <ChartView rows={rows} allColumns={allColumns} columnKinds={columnKinds} predictionNumeric={predictionNumeric} />
        )}
        {view === 'analysis' && (
          <AnalysisView rows={rows} allColumns={allColumns} columnKinds={columnKinds} predictionNumeric={predictionNumeric} />
        )}
      </div>
    </div>
  )
}

/* ---------------- Report View ---------------- */
function ReportView({
  rows, inputColumns, predictionRun, results, predictionNumeric, hasProbabilities, allColumns, columnKinds,
}: {
  rows: FlatRow[]
  inputColumns: string[]
  predictionRun: PredictionRun
  results: PredictionResultsPayload
  predictionNumeric: boolean
  hasProbabilities: boolean
  allColumns: string[]
  columnKinds: Record<string, 'number' | 'category'>
}) {
  const predValues = rows.map((r) => r[PREDICTION_FIELD]).filter(isNumericValue).map(toNumber)
  const stats = numericStats(predValues)
  const ranked = predictionNumeric
    ? rows.filter((r) => isNumericValue(r[PREDICTION_FIELD])).map((r, i) => ({ r, i })).sort((a, b) => toNumber(a.r[PREDICTION_FIELD]) - toNumber(b.r[PREDICTION_FIELD]))
    : []
  const lowest = ranked[0]
  const highest = ranked[ranked.length - 1]
  const identifier = pickIdentifier(rows, inputColumns)
  const distribution = buildDistribution(rows, predictionNumeric)
  const meta = results.metadata
  const problemType = meta.prediction_type ?? meta.problem_type ?? predictionRun.prediction_type ?? predictionRun.problem_type
  const isRegression = problemType === 'regression'
  const modelName = predictionRun.model_name ?? meta.model_name ?? meta.model_id ?? predictionRun.model_id
  const modelType = meta.model_type ?? meta.algorithm ?? predictionRun.model_type ?? predictionRun.algorithm ?? 'Unknown model type'
  const target = meta.target_column ?? predictionRun.target_column
  const totalRows = predictionRun.total_input_rows ?? predictionRun.total_rows ?? predictionRun.row_count ?? rows.length
  const successfulRows = predictionRun.successful_rows ?? rows.length
  const failedRows = predictionRun.failed_rows ?? (predictionRun.status === 'failed' ? Math.max(0, totalRows - successfulRows) : 0)
  const modelMetrics = meta.metrics ?? meta.evaluation?.metrics ?? {}
  const warnings = Array.from(new Set([...(meta.warnings ?? []), ...(meta.evaluation?.warnings ?? []), ...(predictionRun.error_message ? [predictionRun.error_message] : [])]))
  const ignored = meta.ignored_columns ?? []
  const runTime = predictionRun.completed_at ? `Completed ${new Date(predictionRun.completed_at).toLocaleString()}` : predictionRun.created_at ? `Created ${new Date(predictionRun.created_at).toLocaleString()}` : ''

  return (
    <div className="space-y-5">
      <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <InfoCard label="Run" value={predictionRun.name} sub={`Created ${new Date(predictionRun.created_at).toLocaleString()}`} />
        <InfoCard label="Model used" value={modelName} sub={[modelType, problemType, target ? `target ${target}` : null].filter(Boolean).join(' · ')} />
        <InfoCard label="Prediction type" value={isRegression ? 'Regression' : problemType === 'classification' ? 'Classification' : problemType ?? 'Unknown'} sub={modelType} />
        <InfoCard label="Input" value={predictionRun.input_filename} sub={`${inputColumns.length} original column${inputColumns.length === 1 ? '' : 's'}`} />
        <InfoCard label="Rows" value={`${totalRows} total`} sub={`${successfulRows} successful · ${failedRows} failed`} />
        <InfoCard label="Records processed" value={String(rows.length)} sub={predictionRun.completed_at ? `Completed ${new Date(predictionRun.completed_at).toLocaleString()}` : ''} />
        <InfoCard label="Run timestamp" value={runTime || 'Unknown'} sub={predictionRun.started_at ? `Started ${new Date(predictionRun.started_at).toLocaleString()}` : ''} />
        <InfoCard label="Traceability" value={predictionRun.training_job_id ?? predictionRun.ml_job_id ?? meta.model_id ?? predictionRun.model_id} sub={`model ${modelName}${predictionRun.dataset_name ? ` · dataset ${predictionRun.dataset_name}` : ''}`} />
      </div>

      <div className="rounded-xl border border-slate-800 bg-slate-950 p-3 text-xs text-slate-400">
        <span className="font-semibold text-slate-200">Trained model → Training Job → Source dataset.</span>{' '}
        Model ID <span className="font-mono">{meta.model_id ?? predictionRun.model_id}</span>; Training Job <span className="font-mono">{predictionRun.training_job_id ?? predictionRun.ml_job_id ?? meta.model_id ?? predictionRun.model_id}</span>; Source dataset {predictionRun.dataset_name ?? 'not recorded'}. No artifact/storage paths are shown.
      </div>

      <div className="rounded-xl border border-slate-800 bg-slate-950 p-4 text-xs leading-5 text-slate-300">
        <h4 className="text-sm font-semibold text-white">Business interpretation</h4>
        {isRegression ? (
          <>
            <p className="mt-1">Regression: appended <span className="font-mono">prediction</span> is an <span className="font-semibold">estimated numeric value</span>{target ? ` for ${target}` : ''}, not a guarantee or actual/ground-truth.</p>
            <p className="mt-1">Model test context{isNumericValue(modelMetrics.mae) ? `: MAE ${fmt(toNumber(modelMetrics.mae))}` : ''}{isNumericValue(modelMetrics.rmse) ? `; RMSE ${fmt(toNumber(modelMetrics.rmse))}` : ''}{isNumericValue(modelMetrics.r2) ? `; R² ${fmt(toNumber(modelMetrics.r2))}` : ''}{!isNumericValue(modelMetrics.mae) && !isNumericValue(modelMetrics.rmse) ? ' unavailable when not persisted.' : '.'} MAE/RMSE measure held-out test error; <span className="font-semibold">no per-row accuracy is claimed without actual values.</span></p>
          </>
        ) : (
          <p className="mt-1">Classification: appended <span className="font-mono">prediction</span> is the predicted class{target ? ` for ${target}` : ''}. {hasProbabilities ? 'Probabilities per class are shown when supported; they are model scores, not guaranteed confidence or accuracy.' : 'No probabilities are shown unless genuinely supported.'} Not actual/ground-truth.</p>
        )}
      </div>

      <div className="rounded-xl border border-amber-900 bg-amber-950/10 p-3 text-xs text-amber-100">
        <span className="font-semibold">Context & warnings.</span>{' '}
        {warnings.length ? warnings.join(' · ') : 'No additional model/validation warnings were persisted for this run.'}{' '}
        {ignored.length ? `Ignored original columns not used by model: ${ignored.join(', ')}.` : 'No ignored-column warning.'}{' '}
        {meta.feature_schema?.length ? `Input schema: ${meta.feature_schema.map((f) => `${f.name} (${f.type})`).join(', ')}.` : 'Input schema unavailable for this older run.'}{' '}
        Model limitations remain; inspect evaluation and explainability in Training Jobs. Feature relationships are not causation.
      </div>

      {stats && predictionNumeric && (
        <div className="grid gap-3 sm:grid-cols-3 lg:grid-cols-5">
          <InfoCard label="Average predicted" value={fmt(stats.average)} />
          <InfoCard label="Minimum predicted" value={fmt(stats.min)} />
          <InfoCard label="Maximum predicted" value={fmt(stats.max)} />
          <InfoCard label="Sum predicted" value={fmt(stats.sum)} />
          <InfoCard label="Numeric predictions" value={String(stats.count)} />
        </div>
      )}

      {(highest || lowest) && (
        <div className="grid gap-3 sm:grid-cols-2">
          {highest && <HighlightCard title="Highest record" row={highest.r} identifier={identifier} />}
          {lowest && <HighlightCard title="Lowest record" row={lowest.r} identifier={identifier} />}
        </div>
      )}

      {distribution.length > 0 && (
        <div className="rounded-xl border border-slate-800 bg-slate-950 p-4">
          <h4 className="text-sm font-semibold text-white">Distribution summary</h4>
          <ul className="mt-2 space-y-1 text-sm text-slate-300">
            {distribution.map((d, i) => <li key={i}>{d}</li>)}
          </ul>
        </div>
      )}

      <p className="rounded-lg border border-slate-800 p-2 text-xs text-slate-400"><span className="font-semibold text-slate-200">Predicted output, not actual/ground-truth.</span> Original inputs are preserved; appended <span className="font-mono">prediction</span> is model output. Feature relationships are associations, not causation. Missing/unavailable values are not invented.</p>

      {/* Data-derived observations (no fabricated insights) */}
      <div className="rounded-xl border border-slate-800 bg-slate-950 p-4">
        <h4 className="text-sm font-semibold text-white">Observations from this run</h4>
        <ul className="mt-2 list-disc space-y-1 pl-5 text-sm text-slate-300">
          {observations(rows, predictionNumeric, identifier, meta).map((o, i) => <li key={i}>{o}</li>)}
        </ul>
      </div>

      {hasProbabilities && (
        <p className="text-xs text-slate-500">Classification probabilities are preserved per record and included in CSV export.</p>
      )}

      <div>
        <h4 className="text-sm font-semibold text-white">Detailed results</h4>
        <div className="mt-2">
          <TableView rows={rows} allColumns={allColumns} columnKinds={columnKinds} />
        </div>
      </div>
    </div>
  )
}

function InfoCard({ label, value, sub }: { label: string; value: string; sub?: string }) {
  return (
    <div className="rounded-xl border border-slate-800 bg-slate-950 p-3">
      <p className="text-xs uppercase tracking-wide text-slate-500">{label}</p>
      <p className="mt-1 truncate text-sm font-semibold text-white" title={value}>{value}</p>
      {sub && <p className="mt-1 truncate text-xs text-slate-400" title={sub}>{sub}</p>}
    </div>
  )
}

function HighlightCard({ title, row, identifier }: { title: string; row: FlatRow; identifier: string | null }) {
  return (
    <div className="rounded-xl border border-slate-800 bg-slate-950 p-3">
      <p className="text-xs uppercase tracking-wide text-slate-500">{title}</p>
      <p className="mt-1 text-sm font-semibold text-cyan-300">Predicted {cellText(row[PREDICTION_FIELD])}</p>
      <p className="mt-1 truncate text-xs text-slate-400">
        {identifier ? `${identifier}: ${cellText(row[identifier])}` : `Row ${row.row}`}
      </p>
    </div>
  )
}

function pickIdentifier(rows: FlatRow[], inputColumns: string[]): string | null {
  const idNames = ['id', 'name', 'product', 'product_name', 'customer', 'customer_name', 'branch', 'category', 'sku', 'code', 'record_id', 'date']
  const lower = inputColumns.map((c) => ({ c, l: c.toLowerCase() }))
  for (const n of idNames) {
    const found = lower.find((x) => x.l === n || x.l.includes(n))
    if (found && rows.some((r) => cellText(r[found.c]) !== '')) return found.c
  }
  return inputColumns.find((c) => rows.some((r) => cellText(r[c]) !== '')) ?? null
}

function buildDistribution(rows: FlatRow[], predictionNumeric: boolean): string[] {
  if (rows.length === 0) return []
  if (predictionNumeric) {
    const vals = rows.map((r) => r[PREDICTION_FIELD]).filter(isNumericValue).map(toNumber).sort((a, b) => a - b)
    if (vals.length === 0) return []
    const bins = 5
    const min = vals[0], max = vals[vals.length - 1]
    if (min === max) return [`All ${vals.length} predicted values equal ${fmt(min)}.`]
    const width = (max - min) / bins
    const counts = Array.from({ length: bins }, () => 0)
    for (const v of vals) {
      const idx = Math.min(bins - 1, Math.floor((v - min) / width))
      counts[idx]++
    }
    return counts.map((c, i) => `${fmt(min + i * width)}–${fmt(min + (i + 1) * width)}: ${c} record${c === 1 ? '' : 's'}`)
  }
  const counts = new Map<string, number>()
  for (const r of rows) {
    const key = cellText(r[PREDICTION_FIELD]) || '(blank)'
    counts.set(key, (counts.get(key) ?? 0) + 1)
  }
  return [...counts.entries()].sort((a, b) => b[1] - a[1]).slice(0, 8).map(([k, c]) => `${k}: ${c} record${c === 1 ? '' : 's'}`)
}

function observations(rows: FlatRow[], predictionNumeric: boolean, identifier: string | null, meta: PredictionResultsPayload['metadata']): string[] {
  const out: string[] = []
  out.push(`${rows.length} record${rows.length === 1 ? '' : 's'} processed; predictions are appended to the original ${meta.input_columns?.length ?? ''} input column${(meta.input_columns?.length ?? 0) === 1 ? '' : 's'}.`)
  if (predictionNumeric) {
    const vals = rows.map((r) => r[PREDICTION_FIELD]).filter(isNumericValue).map(toNumber)
    const s = numericStats(vals)
    if (s) out.push(`Predicted values range from ${fmt(s.min)} to ${fmt(s.max)}; average ${fmt(s.average)}.`)
  } else {
    const counts = new Map<string, number>()
    for (const r of rows) counts.set(cellText(r[PREDICTION_FIELD]), (counts.get(cellText(r[PREDICTION_FIELD])) ?? 0) + 1)
    const top = [...counts.entries()].sort((a, b) => b[1] - a[1])[0]
    if (top) out.push(`Most frequent predicted value: "${top[0]}" (${top[1]} record${top[1] === 1 ? '' : 's'}).`)
  }
  if (identifier) out.push(`Business identifier column detected: "${identifier}"; search and grouping can use it.`)
  const ignored = meta.ignored_columns ?? []
  if (ignored.length > 0) out.push(`${ignored.length} original column${ignored.length === 1 ? '' : 's'} not used by the model (${ignored.slice(0, 5).join(', ')}${ignored.length > 5 ? '…' : ''}) retained in output.`)
  return out
}

/* ---------------- Table View ---------------- */
function TableView({
  rows, allColumns, columnKinds,
}: {
  rows: FlatRow[]
  allColumns: string[]
  columnKinds: Record<string, 'number' | 'category'>
}) {
  const [search, setSearch] = useState('')
  const [sortCol, setSortCol] = useState<string | null>(null)
  const [sortDir, setSortDir] = useState<'asc' | 'desc'>('asc')
  const [page, setPage] = useState(0)
  const [visible, setVisible] = useState<Record<string, boolean>>(() => Object.fromEntries(allColumns.map((c) => [c, true])))
  const [filterCol, setFilterCol] = useState<string>('')
  const [filterVal, setFilterVal] = useState('')
  const [detail, setDetail] = useState<FlatRow | null>(null)

  const shownCols = allColumns.filter((c) => visible[c] !== false)

  const filtered = useMemo(() => {
    const q = search.trim().toLowerCase()
    return rows.filter((r) => {
      if (q && !allColumns.some((c) => cellText(r[c]).toLowerCase().includes(q))) return false
      if (filterCol && filterVal.trim() !== '') {
        if (cellText(r[filterCol]).toLowerCase() !== filterVal.trim().toLowerCase()) return false
      }
      return true
    })
  }, [rows, search, filterCol, filterVal, allColumns])

  const sorted = useMemo(() => {
    if (!sortCol) return filtered
    const numeric = columnKinds[sortCol] === 'number'
    return [...filtered].sort((a, b) => {
      const av = a[sortCol], bv = b[sortCol]
      const cmp = numeric ? toNumber(av) - toNumber(bv) : cellText(av).localeCompare(cellText(bv))
      return sortDir === 'asc' ? cmp : -cmp
    })
  }, [filtered, sortCol, sortDir, columnKinds])

  const pageCount = Math.max(1, Math.ceil(sorted.length / PAGE_SIZE))
  const safePage = Math.min(page, pageCount - 1)
  const pageRows = sorted.slice(safePage * PAGE_SIZE, safePage * PAGE_SIZE + PAGE_SIZE)

  function toggleSort(col: string) {
    if (sortCol === col) setSortDir((d) => (d === 'asc' ? 'desc' : 'asc'))
    else { setSortCol(col); setSortDir('asc') }
  }

  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-end gap-3">
        <label className="block text-sm text-slate-300">
          Search
          <input className={inputClass} value={search} onChange={(e) => { setSearch(e.target.value); setPage(0) }} placeholder="Search any column…" />
        </label>
        <label className="block text-sm text-slate-300">
          Filter column
          <select className={inputClass} value={filterCol} onChange={(e) => { setFilterCol(e.target.value); setPage(0) }}>
            <option value="">None</option>
            {allColumns.map((c) => <option key={c} value={c}>{c}</option>)}
          </select>
        </label>
        <label className="block text-sm text-slate-300">
          Filter value
          <input className={inputClass} value={filterVal} onChange={(e) => { setFilterVal(e.target.value); setPage(0) }} placeholder="exact match" disabled={!filterCol} />
        </label>
        <details className="rounded-lg border border-slate-800 px-3 py-2 text-sm text-slate-300">
          <summary className="cursor-pointer">Columns</summary>
          <div className="mt-2 max-h-48 space-y-1 overflow-auto">
            {allColumns.map((c) => (
              <label key={c} className="flex items-center gap-2 text-xs text-slate-300">
                <input type="checkbox" checked={visible[c] !== false} onChange={(e) => setVisible((v) => ({ ...v, [c]: e.target.checked }))} />
                {c}
              </label>
            ))}
          </div>
        </details>
        <span className="text-xs text-slate-500">{sorted.length} match{sorted.length === 1 ? '' : 'es'}</span>
      </div>

      <div className="overflow-x-auto rounded-xl border border-slate-800">
        <table className="min-w-full text-left text-sm">
          <thead className="bg-slate-950/60">
            <tr>
              {shownCols.map((c) => (
                <th key={c} className="whitespace-nowrap border-b border-slate-800 px-3 py-2">
                  <button type="button" className="font-semibold text-slate-300 hover:text-white" onClick={() => toggleSort(c)}>
                    {c}{sortCol === c ? (sortDir === 'asc' ? ' ▲' : ' ▼') : ''}
                  </button>
                </th>
              ))}
              <th className="border-b border-slate-800 px-3 py-2 text-slate-500">Detail</th>
            </tr>
          </thead>
          <tbody>
            {pageRows.length === 0 ? (
              <tr><td className="px-3 py-4 text-slate-500" colSpan={shownCols.length + 1}>No matching records.</td></tr>
            ) : pageRows.map((r) => (
              <tr key={r.row} className="border-b border-slate-900 hover:bg-slate-950/40">
                {shownCols.map((c) => (
                  <td key={c} className="max-w-56 truncate px-3 py-2 text-slate-300" title={cellText(r[c])}>{cellText(r[c])}</td>
                ))}
                <td className="px-3 py-2">
                  <button type="button" className="text-xs text-cyan-300 hover:text-cyan-200" onClick={() => setDetail(r)}>View</button>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>

      <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-slate-400">
        <span>Showing {sorted.length === 0 ? 0 : safePage * PAGE_SIZE + 1}–{Math.min((safePage + 1) * PAGE_SIZE, sorted.length)} of {sorted.length}</span>
        <div className="flex gap-2">
          <button type="button" className="rounded border border-slate-700 px-2 py-1 disabled:opacity-40" disabled={safePage === 0} onClick={() => setPage(safePage - 1)}>Prev</button>
          <span>Page {safePage + 1} / {pageCount}</span>
          <button type="button" className="rounded border border-slate-700 px-2 py-1 disabled:opacity-40" disabled={safePage >= pageCount - 1} onClick={() => setPage(safePage + 1)}>Next</button>
        </div>
      </div>

      {detail && (
        <div className="rounded-xl border border-slate-800 bg-slate-950 p-4">
          <div className="flex items-center justify-between">
            <h4 className="text-sm font-semibold text-white">Row detail{detail[PREDICTION_FIELD] !== undefined ? ` · predicted ${cellText(detail[PREDICTION_FIELD])}` : ''}</h4>
            <button type="button" className="text-xs text-slate-400 hover:text-white" onClick={() => setDetail(null)}>Close</button>
          </div>
          <dl className="mt-2 grid gap-1 sm:grid-cols-2">
            {allColumns.map((c) => (
              <div key={c} className="flex justify-between gap-3 border-b border-slate-900 py-1 text-xs">
                <dt className="text-slate-400">{c}</dt><dd className="truncate text-slate-200" title={cellText(detail[c])}>{cellText(detail[c])}</dd>
              </div>
            ))}
          </dl>
        </div>
      )}
    </div>
  )
}

/* ---------------- Chart View ---------------- */
function ChartView({ rows, allColumns, columnKinds, predictionNumeric }: { rows: FlatRow[]; allColumns: string[]; columnKinds: Record<string, 'number' | 'category'>; predictionNumeric: boolean }) {
  const numericCols = allColumns.filter((c) => columnKinds[c] === 'number')
  const [type, setType] = useState<ChartType>('bar')
  const [xField, setXField] = useState<string>(allColumns.find((c) => c !== PREDICTION_FIELD) ?? 'row')
  const [yField, setYField] = useState<string>(predictionNumeric ? PREDICTION_FIELD : numericCols[0] ?? PREDICTION_FIELD)
  const [groupField, setGroupField] = useState<string>('')
  const [agg, setAgg] = useState<Aggregation>('average')

  const needsY = type === 'bar' || type === 'line' || type === 'pie' || type === 'scatter'
  const yNumeric = columnKinds[yField] === 'number'
  const scatterOk = columnKinds[xField] === 'number' && yNumeric
  const histOk = numericCols.length > 0

  const chartData = useMemo(() => buildChartData(rows, type, xField, yField, groupField, agg), [rows, type, xField, yField, groupField, agg])

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-end gap-3">
        <label className="block text-sm text-slate-300">Chart
          <select className={inputClass} value={type} onChange={(e) => setType(e.target.value as ChartType)}>
            <option value="bar">Bar</option><option value="line">Line</option><option value="pie">Pie / donut</option>
            <option value="scatter">Scatter</option><option value="histogram">Histogram</option>
          </select>
        </label>
        {type !== 'histogram' && (
          <label className="block text-sm text-slate-300">X axis
            <select className={inputClass} value={xField} onChange={(e) => setXField(e.target.value)}>{allColumns.map((c) => <option key={c} value={c}>{c}</option>)}</select>
          </label>
        )}
        {type === 'histogram' && (
          <label className="block text-sm text-slate-300">Field
            <select className={inputClass} value={xField} onChange={(e) => setXField(e.target.value)}>{numericCols.map((c) => <option key={c} value={c}>{c}</option>)}</select>
          </label>
        )}
        {needsY && type !== 'scatter' && (
          <label className="block text-sm text-slate-300">Y axis
            <select className={inputClass} value={yField} onChange={(e) => setYField(e.target.value)}>{numericCols.map((c) => <option key={c} value={c}>{c}</option>)}</select>
          </label>
        )}
        {type === 'scatter' && (
          <label className="block text-sm text-slate-300">Y axis
            <select className={inputClass} value={yField} onChange={(e) => setYField(e.target.value)}>{numericCols.map((c) => <option key={c} value={c}>{c}</option>)}</select>
          </label>
        )}
        {(type === 'bar' || type === 'line' || type === 'pie') && (
          <label className="block text-sm text-slate-300">Grouping
            <select className={inputClass} value={groupField} onChange={(e) => setGroupField(e.target.value)}><option value="">None</option>{allColumns.map((c) => <option key={c} value={c}>{c}</option>)}</select>
          </label>
        )}
        {(type === 'bar' || type === 'line' || type === 'pie') && (
          <label className="block text-sm text-slate-300">Aggregation
            <select className={inputClass} value={agg} onChange={(e) => setAgg(e.target.value as Aggregation)}>
              <option value="sum">Sum</option><option value="average">Average</option><option value="count">Count</option><option value="min">Min</option><option value="max">Max</option>
            </select>
          </label>
        )}
      </div>

      {!yNumeric && needsY && type !== 'scatter' && <p className="text-xs text-amber-300">Y axis “{yField}” isn’t numeric; choose a numeric field.</p>}
      {type === 'scatter' && !scatterOk && <p className="text-xs text-amber-300">Scatter needs numeric X and Y fields.</p>}
      {type === 'histogram' && !histOk && <p className="text-xs text-amber-300">Histogram needs at least one numeric field.</p>}

      <div className="h-72 w-full rounded-xl border border-slate-800 bg-slate-950 p-2">
        {chartData.length === 0 ? (
          <div className="grid h-full place-items-center text-sm text-slate-500">No data for this chart configuration.</div>
        ) : (
          <ResponsiveContainer width="100%" height="100%">
            {renderChart(type, chartData)}
          </ResponsiveContainer>
        )}
      </div>
    </div>
  )
}

function renderChart(type: ChartType, data: Array<Record<string, unknown>>) {
  if (type === 'scatter') {
    return (
      <ScatterChart margin={{ top: 8, right: 16, bottom: 8, left: 8 }}>
        <CartesianGrid strokeDasharray="3 3" stroke="#1e293b" />
        <XAxis type="number" dataKey="x" name="x" stroke="#94a3b8" />
        <YAxis type="number" dataKey="y" name="y" stroke="#94a3b8" />
        <Tooltip cursor={{ strokeDasharray: '3 3' }} />
        <Scatter data={data} fill="#22d3ee" />
      </ScatterChart>
    )
  }
  if (type === 'pie') {
    return (
      <PieChart>
        <Tooltip />
        <Legend />
        <Pie data={data} dataKey="value" nameKey="name" cx="50%" cy="50%" innerRadius={45} outerRadius={90} label>
          {data.map((_, i) => <Cell key={i} fill={CHART_COLORS[i % CHART_COLORS.length]} />)}
        </Pie>
      </PieChart>
    )
  }
  if (type === 'line') {
    return (
      <LineChart data={data} margin={{ top: 8, right: 16, bottom: 8, left: 8 }}>
        <CartesianGrid strokeDasharray="3 3" stroke="#1e293b" />
        <XAxis dataKey="name" stroke="#94a3b8" />
        <YAxis stroke="#94a3b8" />
        <Tooltip />
        <Line type="monotone" dataKey="value" stroke="#22d3ee" dot={false} />
      </LineChart>
    )
  }
  return (
    <BarChart data={data} margin={{ top: 8, right: 16, bottom: 8, left: 8 }}>
      <CartesianGrid strokeDasharray="3 3" stroke="#1e293b" />
      <XAxis dataKey="name" stroke="#94a3b8" />
      <YAxis stroke="#94a3b8" />
      <Tooltip />
      <Bar dataKey="value" fill="#22d3ee" />
    </BarChart>
  )
}

function buildChartData(rows: FlatRow[], type: ChartType, xField: string, yField: string, groupField: string, agg: Aggregation): Array<Record<string, unknown>> {
  if (rows.length === 0) return []

  if (type === 'histogram') {
    const vals = rows.map((r) => r[xField]).filter(isNumericValue).map(toNumber)
    if (vals.length === 0) return []
    const bins = Math.min(10, Math.max(1, Math.ceil(Math.sqrt(vals.length))))
    const min = Math.min(...vals), max = Math.max(...vals)
    if (min === max) return [{ name: String(min), value: vals.length }]
    const width = (max - min) / bins
    const counts = Array.from({ length: bins }, () => 0)
    for (const v of vals) counts[Math.min(bins - 1, Math.floor((v - min) / width))]++
    return counts.map((c, i) => ({ name: `${fmt(min + i * width)}–${fmt(min + (i + 1) * width)}`, value: c }))
  }

  if (type === 'scatter') {
    return rows
      .filter((r) => isNumericValue(r[xField]) && isNumericValue(r[yField]))
      .map((r) => ({ x: toNumber(r[xField]), y: toNumber(r[yField]) }))
  }

  // bar / line / pie with aggregation
  const groups = new Map<string, number[]>()
  for (const r of rows) {
    let key = cellText(r[xField]) || '(blank)'
    if (groupField) key = `${cellText(r[groupField]) || '(blank)'} · ${key}`
    const bucket = groups.get(key) ?? []
    if (agg === 'count') bucket.push(1)
    else if (isNumericValue(r[yField])) bucket.push(toNumber(r[yField]))
    groups.set(key, bucket)
  }
  // count should count records even when Y isn't numeric
  if (agg === 'count') {
    const counts = new Map<string, number>()
    for (const r of rows) {
      let key = cellText(r[xField]) || '(blank)'
      if (groupField) key = `${cellText(r[groupField]) || '(blank)'} · ${key}`
      counts.set(key, (counts.get(key) ?? 0) + 1)
    }
    return [...counts.entries()].map(([name, value]) => ({ name, value })).slice(0, 50)
  }
  return [...groups.entries()].map(([name, vals]) => ({ name, value: aggregate(vals, agg) })).slice(0, 50)
}

/* ---------------- Analysis View ---------------- */
function AnalysisView({ rows, allColumns, columnKinds, predictionNumeric }: { rows: FlatRow[]; allColumns: string[]; columnKinds: Record<string, 'number' | 'category'>; predictionNumeric: boolean }) {
  const numericPredFields = allColumns.filter((c) => columnKinds[c] === 'number')
  const [groupBy, setGroupBy] = useState<string>(allColumns.find((c) => c !== PREDICTION_FIELD) ?? PREDICTION_FIELD)
  const [metric, setMetric] = useState<string>(predictionNumeric ? PREDICTION_FIELD : numericPredFields[0] ?? PREDICTION_FIELD)
  const [agg, setAgg] = useState<Aggregation>('average')
  const [sort, setSort] = useState<'value_desc' | 'value_asc' | 'name'>('value_desc')
  const [filterCol, setFilterCol] = useState<string>('')
  const [filterVal, setFilterVal] = useState('')

  const groups = useMemo(() => {
    const filtered = rows.filter((r) => !filterCol || !filterVal.trim() || cellText(r[filterCol]).toLowerCase().includes(filterVal.trim().toLowerCase()))
    const map = new Map<string, number[]>()
    for (const r of filtered) {
      const key = cellText(r[groupBy]) || '(blank)'
      const bucket = map.get(key) ?? []
      if (isNumericValue(r[metric])) bucket.push(toNumber(r[metric]))
      map.set(key, bucket)
    }
    const list = [...map.entries()].map(([name, vals]) => ({ name, value: aggregate(vals, agg), count: vals.length }))
    // for count aggregation, count records regardless of numeric metric
    if (agg === 'count') {
      const counts = new Map<string, number>()
      for (const r of filtered) counts.set(cellText(r[groupBy]) || '(blank)', (counts.get(cellText(r[groupBy]) || '(blank)') ?? 0) + 1)
      list.length = 0
      for (const [name, count] of counts) list.push({ name, value: count, count })
    }
    list.sort((a, b) => sort === 'name' ? a.name.localeCompare(b.name) : sort === 'value_asc' ? a.value - b.value : b.value - a.value)
    return list
  }, [rows, groupBy, metric, agg, sort, filterCol, filterVal])

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-end gap-3">
        <label className="block text-sm text-slate-300">Group by
          <select className={inputClass} value={groupBy} onChange={(e) => setGroupBy(e.target.value)}>{allColumns.map((c) => <option key={c} value={c}>{c}</option>)}</select>
        </label>
        <label className="block text-sm text-slate-300">Metric
          <select className={inputClass} value={metric} onChange={(e) => setMetric(e.target.value)}>{numericPredFields.map((c) => <option key={c} value={c}>{c}</option>)}</select>
        </label>
        <label className="block text-sm text-slate-300">Aggregation
          <select className={inputClass} value={agg} onChange={(e) => setAgg(e.target.value as Aggregation)}>
            <option value="sum">Sum</option><option value="average">Average</option><option value="count">Count</option><option value="min">Min</option><option value="max">Max</option>
          </select>
        </label>
        <label className="block text-sm text-slate-300">Sort
          <select className={inputClass} value={sort} onChange={(e) => setSort(e.target.value as typeof sort)}>
            <option value="value_desc">Value ↓</option><option value="value_asc">Value ↑</option><option value="name">Name</option>
          </select>
        </label>
        <label className="block text-sm text-slate-300">Filter column
          <select className={inputClass} value={filterCol} onChange={(e) => setFilterCol(e.target.value)}><option value="">None</option>{allColumns.map((c) => <option key={c} value={c}>{c}</option>)}</select>
        </label>
        <label className="block text-sm text-slate-300">Filter contains
          <input className={inputClass} value={filterVal} onChange={(e) => setFilterVal(e.target.value)} disabled={!filterCol} placeholder="e.g. Islamabad" />
        </label>
      </div>

      <div className="overflow-x-auto rounded-xl border border-slate-800">
        <table className="min-w-full text-left text-sm">
          <thead className="bg-slate-950/60">
            <tr><th className="border-b border-slate-800 px-3 py-2 text-slate-300">Group</th>
              <th className="border-b border-slate-800 px-3 py-2 text-slate-300">{agg}</th>
              <th className="border-b border-slate-800 px-3 py-2 text-slate-300">Records</th></tr>
          </thead>
          <tbody>
            {groups.length === 0 ? <tr><td className="px-3 py-4 text-slate-500" colSpan={3}>No groups for this selection.</td></tr> :
              groups.map((g) => <tr key={g.name} className="border-b border-slate-900"><td className="px-3 py-2 text-slate-200">{g.name}</td><td className="px-3 py-2 text-white">{fmt(g.value)}</td><td className="px-3 py-2 text-slate-400">{g.count}</td></tr>)}
          </tbody>
        </table>
      </div>
    </div>
  )
}
