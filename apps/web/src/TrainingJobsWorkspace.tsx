import { useCallback, useEffect, useMemo, useState } from 'react'
import { useLocation, useNavigate } from 'react-router-dom'

import ModelEvaluation, { type ModelEvaluationData } from './ModelEvaluation'
import ModelExplainability, { type ModelExplainabilityData, type ExplainabilityRow } from './ModelExplainability'

const API_URL = import.meta.env.VITE_API_URL ?? 'http://127.0.0.1:8000/api'
const inputClass = 'rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-slate-100 outline-none focus:border-cyan-400'
const buttonClass = 'rounded-lg border border-slate-700 px-3 py-2 text-sm text-slate-200 hover:bg-slate-800 disabled:opacity-50'

export type TrainingJobSummary = {
  id: string
  name?: string
  model_name?: string
  organization_id?: string
  project_id?: string | null
  dataset_id?: string | null
  dataset?: string | null
  dataset_name?: string | null
  project?: string | null
  project_name?: string | null
  business_objective?: string | null
  target?: string | null
  target_column?: string | null
  problem_type?: 'classification' | 'regression' | string | null
  algorithm?: string | null
  estimator?: string | null
  status?: string
  job_type?: string
  created_at?: string | null
  created?: string | null
  queued_at?: string | null
  started_at?: string | null
  finished_at?: string | null
  duration_seconds?: number | null
  duration?: number | null
  key_metrics?: Record<string, number | null>
  metrics?: Record<string, number | null>
  training_rows?: number | null
  test_rows?: number | null
  warnings?: string[]
  has_warnings?: boolean
  short_explanation?: string | null
  relevant_sections?: string[]
  error_message?: string | null
}

export type TrainingJobDetail = TrainingJobSummary & {
  params?: Record<string, unknown>
  result?: {
    status?: string
    message?: string
    model_id?: string
    estimator?: string
    problem_type?: 'classification' | 'regression' | string
    metrics?: Record<string, number | null>
    evaluation?: ModelEvaluationData | null
    explainability?: ModelExplainabilityData | null
    feature_importance?: ExplainabilityRow[]
    feature_schema?: unknown
    preparation?: unknown
    training_rows?: number | null
    test_rows?: number | null
    business_objective?: string | null
  } | null
}

type Page = { data?: TrainingJobSummary[]; meta?: { current_page?: number; last_page?: number; per_page?: number; total?: number }; current_page?: number; last_page?: number; total?: number }
type Tab = 'Overview' | 'Business objective' | 'Training configuration' | 'Dataset and data preparation' | 'Features and target' | 'Evaluation' | 'Explainability' | 'Error analysis' | 'Warnings and limitations' | 'Technical details'
const TABS: Tab[] = ['Overview', 'Business objective', 'Training configuration', 'Dataset and data preparation', 'Features and target', 'Evaluation', 'Explainability', 'Error analysis', 'Warnings and limitations', 'Technical details']

async function api<T>(path: string, token: string): Promise<T> {
  const response = await fetch(`${API_URL}${path}`, { headers: { Accept: 'application/json', Authorization: `Bearer ${token}` } })
  const data = await response.json().catch(() => ({}))
  if (!response.ok) throw new Error((data as { message?: string }).message ?? `Request failed (${response.status})`)
  return data as T
}

function fmt(value: unknown): string {
  if (value === null || value === undefined || value === '') return 'Not available'
  if (typeof value === 'number') return Number.isFinite(value) ? value.toFixed(4).replace(/\.?0+$/, '') : 'Not available'
  return String(value)
}
function statusClass(status?: string): string {
  if (status === 'completed') return 'border-emerald-800 bg-emerald-950/30 text-emerald-200'
  if (status === 'failed') return 'border-rose-800 bg-rose-950/30 text-rose-200'
  if (status === 'running' || status === 'queued') return 'border-cyan-800 bg-cyan-950/30 text-cyan-200'
  return 'border-slate-700 text-slate-300'
}
function duration(job: TrainingJobSummary): string {
  const seconds = job.duration_seconds ?? job.duration
  if (typeof seconds !== 'number' || !Number.isFinite(seconds)) return 'N/A'
  if (seconds < 60) return `${Math.round(seconds)}s`
  return `${Math.floor(seconds / 60)}m ${Math.round(seconds % 60)}s`
}
function createdAt(job: TrainingJobSummary): string {
  const value = job.created_at ?? job.created
  return value ? new Date(value).toLocaleString() : 'N/A'
}
function metricSummary(job: TrainingJobSummary): string {
  const metrics = job.key_metrics ?? job.metrics ?? {}
  if (job.problem_type === 'regression') return `R² ${fmt(metrics.r2)} · MAE ${fmt(metrics.mae)} · RMSE ${fmt(metrics.rmse)}`
  return `Acc ${fmt(metrics.accuracy)} · F1 ${fmt(metrics.f1_weighted)} · Precision ${fmt(metrics.precision_weighted)} · Recall ${fmt(metrics.recall_weighted)}`
}
function safeJson(value: unknown): string {
  try { return JSON.stringify(value ?? null, null, 2) ?? 'null' } catch { return 'Unavailable' }
}
function objectValue(value: unknown): Record<string, unknown> {
  return value && typeof value === 'object' && !Array.isArray(value) ? value as Record<string, unknown> : {}
}
function arrayValue(value: unknown): unknown[] { return Array.isArray(value) ? value : [] }

export default function TrainingJobsWorkspace({ token, organizationId, hasPermission }: { token: string; organizationId: string; hasPermission: (p: string) => boolean }) {
  const location = useLocation()
  const navigate = useNavigate()
  const [page, setPage] = useState<Page>({ data: [] })
  const [detail, setDetail] = useState<TrainingJobDetail | null>(null)
  const [tab, setTab] = useState<Tab>('Overview')
  const [loading, setLoading] = useState(true)
  const [detailLoading, setDetailLoading] = useState(false)
  const [error, setError] = useState('')
  const [searchInput, setSearchInput] = useState('')
  const [search, setSearch] = useState('')
  const [status, setStatus] = useState('')
  const [problemType, setProblemType] = useState('')
  const [algorithm, setAlgorithm] = useState('')
  const [sort, setSort] = useState('created_at')
  const [order, setOrder] = useState<'asc' | 'desc'>('desc')
  const [currentPage, setCurrentPage] = useState(1)
  const perPage = 20

  const activeJobId = useMemo(() => {
    const match = location.pathname.match(/\/training-jobs\/([^/]+)/)
    return match?.[1] ? decodeURIComponent(match[1]) : null
  }, [location.pathname])

  const query = useMemo(() => {
    const params = new URLSearchParams({ page: String(currentPage), per_page: String(perPage), sort, order })
    if (search) params.set('search', search)
    if (status) params.set('status', status)
    if (problemType) params.set('problem_type', problemType)
    if (algorithm) params.set('algorithm', algorithm)
    return params.toString()
  }, [currentPage, search, status, problemType, algorithm, sort, order])

  const load = useCallback(async () => {
    if (!organizationId) return
    setLoading(true); setError('')
    try {
      setPage(await api<Page>(`/organizations/${organizationId}/jobs?${query}`, token))
    } catch (e) { setError((e as Error).message); setPage({ data: [] }) } finally { setLoading(false) }
  }, [organizationId, query, token])

  useEffect(() => { void load() }, [load])

  useEffect(() => {
    if (!activeJobId) { setDetail(null); return }
    setDetailLoading(true); setError('')
    api<TrainingJobDetail>(`/organizations/${organizationId}/jobs/${encodeURIComponent(activeJobId)}`, token)
      .then((value) => { setDetail(value); setTab('Overview') })
      .catch((e) => { setDetail(null); setError((e as Error).message) })
      .finally(() => setDetailLoading(false))
  }, [activeJobId, organizationId, token])

  if (!hasPermission('view_models')) {
    return <section className="rounded-2xl border border-slate-800 bg-slate-900 p-5 text-sm text-slate-400">Your role cannot view training jobs.</section>
  }

  if (activeJobId) {
    return <JobDetail detail={detail} loading={detailLoading} error={error} tab={tab} setTab={setTab} onBack={() => navigate('/training-jobs')} onOpenInNewTab={(id) => window.open(`/training-jobs/${encodeURIComponent(id)}`, '_blank', 'noopener,noreferrer')} />
  }

  const jobs = page.data ?? []
  const total = page.meta?.total ?? page.total ?? jobs.length
  const lastPage = page.meta?.last_page ?? page.last_page ?? Math.max(1, Math.ceil(total / perPage))

  return (
    <section className="rounded-2xl border border-slate-800 bg-slate-900 p-4 sm:p-5" aria-label="Training Jobs workspace">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div><h2 className="text-lg font-semibold text-white">Training Jobs</h2><p className="mt-1 text-sm text-slate-400">Organization-authorized jobs. Compact list; open details for full report. Not training on this screen.</p></div>
        <button type="button" className={buttonClass} onClick={() => void load()} disabled={loading}>{loading ? 'Refreshing…' : 'Refresh'}</button>
      </div>

      <form className="mt-4 grid gap-2 md:grid-cols-6" onSubmit={(event) => { event.preventDefault(); setCurrentPage(1); setSearch(searchInput.trim()) }}>
        <label className="md:col-span-2 text-xs text-slate-400">Search<input className={`${inputClass} mt-1 w-full`} value={searchInput} onChange={(e) => setSearchInput(e.target.value)} placeholder="job, dataset, target, project" /></label>
        <label className="text-xs text-slate-400">Status<select className={`${inputClass} mt-1 w-full`} value={status} onChange={(e) => { setStatus(e.target.value); setCurrentPage(1) }}><option value="">All</option><option value="queued">queued</option><option value="running">running</option><option value="completed">completed</option><option value="failed">failed</option></select></label>
        <label className="text-xs text-slate-400">Problem<select className={`${inputClass} mt-1 w-full`} value={problemType} onChange={(e) => { setProblemType(e.target.value); setCurrentPage(1) }}><option value="">All</option><option value="classification">classification</option><option value="regression">regression</option></select></label>
        <label className="text-xs text-slate-400">Algorithm<select className={`${inputClass} mt-1 w-full`} value={algorithm} onChange={(e) => { setAlgorithm(e.target.value); setCurrentPage(1) }}><option value="">All</option><option value="linear_regression">linear_regression</option><option value="logistic_regression">logistic_regression</option><option value="decision_tree">decision_tree</option><option value="random_forest">random_forest</option></select></label>
        <label className="text-xs text-slate-400">Sort<select className={`${inputClass} mt-1 w-full`} value={sort} onChange={(e) => setSort(e.target.value)}><option value="created_at">created</option><option value="model_name">name</option><option value="status">status</option><option value="target_column">target</option></select></label>
        <button type="submit" className={`${buttonClass} md:col-start-6`}>Search</button>
      </form>
      <button type="button" className={`${buttonClass} mt-2`} onClick={() => { setOrder(order === 'asc' ? 'desc' : 'asc'); setCurrentPage(1) }}>Order: {order}</button>

      {error && <p className="mt-3 rounded-lg border border-rose-900 bg-rose-950/30 p-3 text-sm text-rose-200" role="alert">{error}</p>}
      {loading ? <p className="mt-4 text-sm text-slate-400" role="status" aria-live="polite">Loading training jobs…</p> : jobs.length === 0 ? <p className="mt-4 rounded-xl border border-slate-800 p-4 text-sm text-slate-400">No training jobs match. Original workflows unaffected; failed/queued/old jobs are not hidden in detail.</p> : (
        <div className="mt-4 overflow-x-auto rounded-xl border border-slate-800">
          <table className="w-full min-w-[1100px] text-left text-xs">
            <thead className="sticky top-0 bg-slate-950 text-slate-500"><tr><th className="px-3 py-2">Job</th><th className="px-3 py-2">Dataset</th><th className="px-3 py-2">Objective</th><th className="px-3 py-2">Target</th><th className="px-3 py-2">Problem</th><th className="px-3 py-2">Algorithm</th><th className="px-3 py-2">Status</th><th className="px-3 py-2">Created</th><th className="px-3 py-2">Duration</th><th className="px-3 py-2">Key metrics</th><th className="px-3 py-2">Warnings</th><th className="px-3 py-2">Details</th></tr></thead>
            <tbody className="divide-y divide-slate-800">
              {jobs.map((job) => <JobRow key={job.id} job={job} navigate={navigate} />)}
            </tbody>
          </table>
        </div>
      )}

      <div className="mt-4 flex flex-wrap items-center justify-between gap-2 text-xs text-slate-400">
        <span>{total} total · page {currentPage} of {lastPage}</span>
        <div className="flex gap-2"><button type="button" className={buttonClass} disabled={currentPage <= 1} onClick={() => setCurrentPage((p) => Math.max(1, p - 1))}>Previous</button><button type="button" className={buttonClass} disabled={currentPage >= lastPage} onClick={() => setCurrentPage((p) => p + 1)}>Next</button></div>
      </div>
    </section>
  )
}

function JobRow({ job, navigate }: { job: TrainingJobSummary; navigate: (path: string) => void }) {
  const id = job.id
  return <>
    <tr className="bg-slate-900/30">
      <td className="px-3 py-2 font-medium text-white">{job.name ?? job.model_name ?? 'Untitled job'}</td><td className="px-3 py-2 text-slate-300">{job.dataset ?? job.dataset_name ?? 'N/A'}</td><td className="px-3 py-2 text-slate-400">{job.business_objective ?? 'N/A'}</td><td className="px-3 py-2 text-slate-300">{job.target ?? job.target_column ?? 'N/A'}</td><td className="px-3 py-2 capitalize text-slate-300">{job.problem_type ?? 'N/A'}</td><td className="px-3 py-2 text-slate-300">{job.algorithm ?? job.estimator ?? 'N/A'}</td><td className="px-3 py-2"><span className={`rounded-full border px-2 py-1 ${statusClass(job.status)}`}>{job.status ?? 'unknown'}</span></td><td className="px-3 py-2 text-slate-400">{createdAt(job)}</td><td className="px-3 py-2 text-slate-400">{duration(job)}</td><td className="px-3 py-2 text-slate-300">{metricSummary(job)}</td><td className="px-3 py-2">{job.has_warnings ? <span className="text-amber-200">{job.warnings?.length ?? 1} warning(s)</span> : <span className="text-slate-500">none</span>}</td><td className="px-3 py-2"><button type="button" className={buttonClass} onClick={() => navigate(`/training-jobs/${encodeURIComponent(id)}`)}>View details</button></td>
    </tr>
    <tr><td colSpan={12} className="px-3 pb-3"><QuickPreview job={job} /></td></tr>
  </>
}

function QuickPreview({ job }: { job: TrainingJobSummary }) {
  return <details className="rounded-lg border border-slate-800 bg-slate-950 p-2"><summary className="cursor-pointer text-xs text-cyan-300">Quick preview</summary><div className="mt-2 grid gap-2 text-xs text-slate-300 md:grid-cols-4"><Field label="Status" value={job.status ?? 'N/A'} /><Field label="Problem type" value={job.problem_type ?? 'N/A'} /><Field label="Target" value={job.target ?? job.target_column ?? 'N/A'} /><Field label="Algorithm" value={job.algorithm ?? job.estimator ?? 'N/A'} /><Field label="Metrics" value={metricSummary(job)} /><Field label="Objective" value={job.business_objective ?? 'N/A'} /><Field label="Warnings" value={job.warnings?.join('; ') || 'none'} /><Field label="Summary" value={job.short_explanation ?? 'N/A'} /></div><p className="mt-2 text-xs text-slate-500">Quick preview is not full report. Open full details for evaluation/explainability/error analysis.</p></details>
}

function JobDetail({ detail, loading, error, tab, setTab, onBack, onOpenInNewTab }: { detail: TrainingJobDetail | null; loading: boolean; error: string; tab: Tab; setTab: (t: Tab) => void; onBack: () => void; onOpenInNewTab: (id: string) => void }) {
  if (loading) return <section className="rounded-2xl border border-slate-800 bg-slate-900 p-5 text-sm text-slate-400" role="status">Loading training job details…</section>
  if (!detail) return <section className="rounded-2xl border border-rose-900 bg-slate-900 p-5 text-sm text-rose-200"><p role="alert">{error || 'Training job unavailable.'}</p><button type="button" className={`${buttonClass} mt-3`} onClick={onBack}>Back to Training Jobs</button></section>

  const result = detail.result ?? null
  const params = objectValue(detail.params)
  const problemType = (result?.problem_type ?? detail.problem_type ?? params.algorithm ?? 'classification') as 'classification' | 'regression'
  const algorithm = result?.estimator ?? detail.algorithm ?? detail.estimator ?? String(params.estimator ?? 'N/A')
  const objective = detail.business_objective ?? result?.business_objective ?? (typeof params.business_objective === 'string' ? params.business_objective : null)
  const evaluation = result?.evaluation ?? null
  const explainability = result?.explainability ?? null
  const featureImportance = result?.feature_importance ?? explainability?.feature_importance ?? []
  const metrics = result?.metrics ?? evaluation?.metrics ?? {}
  const warnings = Array.from(new Set([...(detail.warnings ?? []), ...(evaluation?.warnings ?? []), ...(explainability?.warnings ?? [])]))
  const preparation = result?.preparation ?? params.preparation ?? null
  const featureSchema = result?.feature_schema ?? null
  const selectedFeatures = arrayValue(params.features)
  const excluded = arrayValue(objectValue(preparation).excluded_columns)
  const visibleTabs = TABS
  const activeTab = visibleTabs.includes(tab) ? tab : 'Overview'

  return <section className="rounded-2xl border border-slate-800 bg-slate-900 p-4 sm:p-5" aria-label="Training job details">
    <div className="flex flex-wrap items-start justify-between gap-3"><div><button type="button" className={buttonClass} onClick={onBack}>← Back to list</button><h2 className="mt-2 text-lg font-semibold text-white">{detail.name ?? detail.model_name ?? 'Training job'}</h2><p className="mt-1 text-sm text-slate-400">{objective ?? detail.short_explanation ?? 'No business objective recorded.'}</p></div><div className="flex gap-2"><span className={`rounded-full border px-2 py-1 text-xs ${statusClass(detail.status)}`}>{detail.status ?? 'unknown'}</span><button type="button" className={buttonClass} onClick={() => onOpenInNewTab(detail.id)}>Open in new tab</button></div></div>
    {detail.status === 'failed' && <p className="mt-3 rounded-lg border border-rose-900 bg-rose-950/30 p-3 text-sm text-rose-200" role="alert">{detail.error_message ?? result?.message ?? 'Training failed.'}</p>}
    {error && <p className="mt-3 text-sm text-amber-200" role="alert">{error}</p>}

    <div className="mt-4 flex w-full min-w-0 max-w-full flex-wrap items-stretch gap-1 border-b border-slate-800 pb-2" role="tablist" aria-label="Training job sections">{visibleTabs.map((t) => <button key={t} type="button" role="tab" aria-selected={activeTab === t} className={`min-w-0 max-w-full shrink basis-auto break-words rounded-t-md border px-3 py-2 text-left text-xs leading-4 ${activeTab === t ? 'border-cyan-400 border-b-transparent bg-slate-800 text-cyan-200' : 'border-slate-700 border-b-slate-800 bg-transparent text-slate-400 hover:bg-slate-800/60 hover:text-slate-200'}`} onClick={() => setTab(t)}>{t}</button>)}</div>

    <div className="mt-4" role="tabpanel">
      {activeTab === 'Overview' && <Overview detail={detail} objective={objective} problemType={problemType} algorithm={algorithm} metrics={metrics} />}
      {activeTab === 'Business objective' && <InfoGrid items={[['Objective', objective ?? 'N/A'], ['Problem type rationale', typeof params.problem_type_reason === 'string' ? params.problem_type_reason : 'Not recorded'], ['Algorithm rationale', typeof params.algorithm_reason === 'string' ? params.algorithm_reason : 'Not recorded'], ['Not actual training/guarantee', 'A stored objective is context, not proof of performance or causation.']]} />}
      {activeTab === 'Training configuration' && <><InfoGrid items={[['Model', detail.name ?? detail.model_name ?? 'N/A'], ['Problem type', problemType], ['Algorithm', algorithm], ['Target', detail.target ?? detail.target_column ?? 'N/A'], ['Features', selectedFeatures.map(String).join(', ') || 'all eligible / not recorded'], ['Job type', detail.job_type ?? 'training']]} /><pre className="mt-3 max-h-80 overflow-auto rounded-xl border border-slate-800 bg-slate-950 p-3 text-xs text-slate-300">{safeJson(params)}</pre></>}
      {activeTab === 'Dataset and data preparation' && <><InfoGrid items={[['Dataset', detail.dataset ?? detail.dataset_name ?? 'N/A'], ['Project', detail.project ?? detail.project_name ?? 'N/A'], ['Dataset ID', detail.dataset_id ?? 'N/A'], ['Original rows', objectValue(preparation).original_row_count ?? 'N/A'], ['Resulting rows', objectValue(preparation).resulting_row_count ?? 'N/A'], ['Duplicate handling', objectValue(preparation).duplicate_handling ?? 'N/A'], ['Missing handled', objectValue(preparation).missing_values_handled ?? 'N/A'], ['Rows removed', objectValue(preparation).rows_removed ?? objectValue(preparation).missing_rows_removed ?? 'N/A']]} /><h4 className="mt-3 text-sm font-semibold text-white">Preparation</h4><pre className="mt-2 max-h-80 overflow-auto rounded-xl border border-slate-800 bg-slate-950 p-3 text-xs text-slate-300">{safeJson(preparation)}</pre><p className="mt-2 text-xs text-slate-500">Original data not changed; no inspection re-run here. Old jobs without preparation show unavailable.</p></>}
      {activeTab === 'Features and target' && <><InfoGrid items={[['Target', detail.target ?? detail.target_column ?? 'N/A'], ['Target is not feature', 'enforced where possible'], ['Selected features', selectedFeatures.map(String).join(', ') || 'not recorded'], ['Excluded columns', excluded.map(String).join(', ') || 'not recorded'], ['Training/test rows', `${detail.training_rows ?? result?.training_rows ?? 'N/A'} / ${detail.test_rows ?? result?.test_rows ?? 'N/A'}`]]} /><h4 className="mt-3 text-sm font-semibold text-white">Feature schema</h4><pre className="mt-2 max-h-80 overflow-auto rounded-xl border border-slate-800 bg-slate-950 p-3 text-xs text-slate-300">{safeJson(featureSchema)}</pre></>}
      {activeTab === 'Evaluation' && <ModelEvaluation evaluation={evaluation} metrics={metrics} problemType={problemType} trainingRows={detail.training_rows ?? result?.training_rows ?? null} testRows={detail.test_rows ?? result?.test_rows ?? null} explainability={null} featureImportance={[]} />}
      {activeTab === 'Explainability' && <ModelExplainability explainability={explainability} featureImportance={featureImportance} />}
      {activeTab === 'Error analysis' && <ErrorAnalysis evaluation={evaluation} problemType={problemType} />}
      {activeTab === 'Warnings and limitations' && <Warnings warnings={warnings} result={result} />}
      {activeTab === 'Technical details' && <Technical detail={detail} result={result} />}
    </div>
  </section>
}

function Overview({ detail, objective, problemType, algorithm, metrics }: { detail: TrainingJobDetail; objective?: string | null; problemType: string; algorithm: string; metrics: Record<string, number | null> }) {
  return <div className="grid gap-3 md:grid-cols-4"><Field label="Status" value={detail.status ?? 'N/A'} /><Field label="Created" value={createdAt(detail)} /><Field label="Duration" value={duration(detail)} /><Field label="Problem type" value={problemType} /><Field label="Target" value={detail.target ?? detail.target_column ?? 'N/A'} /><Field label="Algorithm" value={algorithm} /><Field label="Dataset" value={detail.dataset ?? detail.dataset_name ?? 'N/A'} /><Field label="Objective" value={objective ?? 'N/A'} /><Field label="Summary" value={detail.short_explanation ?? 'N/A'} /><Field label="Metrics" value={problemType === 'regression' ? `R² ${fmt(metrics.r2)} MAE ${fmt(metrics.mae)} RMSE ${fmt(metrics.rmse)}` : `Acc ${fmt(metrics.accuracy)} F1 ${fmt(metrics.f1_weighted)}`} /></div>
}

function ErrorAnalysis({ evaluation, problemType }: { evaluation?: ModelEvaluationData | null; problemType: string }) {
  if (!evaluation) return <p className="text-sm text-slate-400">Error analysis unavailable for this job; no values fabricated.</p>
  return <><p className="mb-3 text-xs text-slate-400">{problemType === 'regression' ? 'Held-out residual/actual-vs-predicted analysis; N/A if undefined.' : 'Confusion matrix/per-class held-out errors; N/A if undefined.'}</p><ModelEvaluation evaluation={evaluation} metrics={evaluation.metrics ?? {}} problemType={problemType} explainability={null} featureImportance={[]} /></>
}

function Warnings({ warnings, result }: { warnings: string[]; result: unknown }) {
  const message = objectValue(result).message
  return <div className="rounded-xl border border-amber-900 bg-amber-950/20 p-3"><h4 className="text-sm font-semibold text-amber-100">Warnings and limitations</h4><p className="mt-1 text-xs text-amber-200">N/A is not zero; explainability is not causation; metrics do not guarantee future results; old jobs may lack sections.</p>{warnings.length === 0 ? <p className="mt-2 text-xs text-slate-400">No warnings recorded.</p> : <ul className="mt-2 list-disc space-y-1 pl-4 text-xs text-amber-200">{warnings.map((w, i) => <li key={i}>{w}</li>)}</ul>}{typeof message === 'string' && <p className="mt-2 text-xs text-slate-400">{message}</p>}</div>
}

function Technical({ detail, result }: { detail: TrainingJobDetail; result: unknown }) {
  return <details open className="rounded-xl border border-slate-800 bg-slate-950 p-3"><summary className="cursor-pointer text-sm text-white">Technical details (no secrets/artifact paths)</summary><InfoGrid items={[['Job ID', detail.id], ['Organization ID', detail.organization_id ?? 'N/A'], ['Project ID', detail.project_id ?? 'N/A'], ['Dataset ID', detail.dataset_id ?? 'N/A'], ['Status', detail.status ?? 'N/A'], ['Queued', detail.queued_at ?? 'N/A'], ['Started', detail.started_at ?? 'N/A'], ['Finished', detail.finished_at ?? 'N/A'], ['Error', detail.error_message ?? 'N/A']]} /><pre className="mt-3 max-h-80 overflow-auto text-xs text-slate-300">{safeJson({ ...objectValue(result), artifact_path: undefined, artifact_url: undefined, file_path: undefined })}</pre></details>
}

function InfoGrid({ items }: { items: Array<[string, unknown]> }) {
  return <div className="grid gap-2 md:grid-cols-2">{items.map(([label, value], i) => <Field key={`${label}-${i}`} label={label} value={value} />)}</div>
}

function Field({ label, value }: { label: string; value: unknown }) {
  return <div className="rounded-lg border border-slate-800 bg-slate-950 p-2"><p className="text-[11px] font-semibold uppercase tracking-wide text-slate-500">{label}</p><p className="mt-1 break-words text-xs text-slate-200">{fmt(value)}</p></div>
}
