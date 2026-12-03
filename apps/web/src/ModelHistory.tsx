import { useEffect, useState } from 'react'

import ModelEvaluation from './ModelEvaluation'
import type { PredictionModel } from './App'
import type { PredictionRun } from './PredictionResults'

const API_URL = import.meta.env.VITE_API_URL ?? 'http://127.0.0.1:8000/api'

type Job = {
  id: string; model_name?: string; job_type?: string; status?: string; created_at?: string | null; queued_at?: string | null; started_at?: string | null; finished_at?: string | null
  target_column?: string | null; problem_type?: string; algorithm?: string; dataset_name?: string | null; dataset?: string | null; project_name?: string | null
  params?: Record<string, unknown>; result?: Record<string, unknown> | null; error_message?: string | null
}
async function api<T>(path: string, token: string): Promise<T> {
  const r = await fetch(`${API_URL}${path}`, { headers: { Accept: 'application/json', Authorization: `Bearer ${token}` } })
  const data = await r.json().catch(() => ({}))
  if (!r.ok) throw new Error((data as { message?: string }).message ?? `Request failed (${r.status})`)
  return data as T
}

export default function ModelHistory({ model, token, organizationId, canViewHistory, onClose, onOpenTrainingJob, onOpenPrediction }: {
  model: PredictionModel; token: string; organizationId: string; canViewHistory: boolean; onClose: () => void; onOpenTrainingJob: () => void; onOpenPrediction: (run: PredictionRun) => void
}) {
  const [job, setJob] = useState<Job | null>(null)
  const [runs, setRuns] = useState<PredictionRun[]>([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  useEffect(() => {
    let active = true
    setLoading(true); setError('')
    const jobRequest = api<Job>(`/organizations/${organizationId}/jobs/${model.id}`, token).catch((e) => { throw e })
    const historyRequest = canViewHistory
      ? api<{ prediction_runs: PredictionRun[] }>(`/organizations/${organizationId}/predictions?model_id=${encodeURIComponent(model.id)}&per_page=50`, token).catch((e) => { throw e })
      : Promise.resolve({ prediction_runs: [] })
    void Promise.allSettled([jobRequest, historyRequest]).then(([jobResult, historyResult]) => {
      if (!active) return
      if (jobResult.status === 'fulfilled') setJob(jobResult.value); else setJob(null)
      if (historyResult.status === 'fulfilled') setRuns(historyResult.value.prediction_runs ?? []); else setRuns([])
      if (jobResult.status === 'rejected' || historyResult.status === 'rejected') setError('Some history could not be loaded; only available records are shown.')
    }).finally(() => { if (active) setLoading(false) })
    return () => { active = false }
  }, [model.id, organizationId, token, canViewHistory])

  const result = job?.result ?? {}
  const evaluation = (result.evaluation ?? null) as Record<string, unknown> | null
  const metrics = (result.metrics ?? {}) as Record<string, number | null>
  return <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog" aria-modal="true" aria-label={`History for ${model.name}`}>
    <div className="max-h-[90vh] w-full max-w-4xl overflow-y-auto rounded-2xl border border-slate-700 bg-slate-900 p-5">
      <div className="flex items-start justify-between gap-3"><div><h3 className="text-lg font-semibold text-white">{model.name} history</h3><p className="mt-1 text-xs text-slate-400">training → evaluation → predictions. Only persisted records shown.</p></div><button type="button" className="text-sm text-cyan-300" onClick={onClose}>Close</button></div>
      {loading ? <p className="mt-4 text-sm text-slate-400" role="status">Loading model history…</p> : <>
        {error && <p className="mt-3 text-sm text-amber-200" role="alert">{error}</p>}
        <div className="mt-4 grid gap-2 sm:grid-cols-4"><Card label="Trained model" value={model.name} /><Card label="Training job" value={model.id} /><Card label="Source dataset" value={job?.dataset_name ?? job?.dataset ?? model.dataset_name ?? 'Not recorded'} /><Card label="Status" value={job?.status ?? 'Not recorded'} /></div>
        <div className="mt-4 rounded-xl border border-slate-800 bg-slate-950 p-3 text-xs text-slate-300">
          <h4 className="font-semibold text-white">Training job</h4>
          <p className="mt-1">Type {job?.job_type ?? 'training'} · problem {model.problem_type} · algorithm {model.algorithm} · target {model.target_column}</p>
          <p className="mt-1">Created {job?.created_at ? new Date(job.created_at).toLocaleString() : model.trained_at ? new Date(model.trained_at).toLocaleString() : 'unknown'} · queued {job?.queued_at ? new Date(job.queued_at).toLocaleString() : 'not recorded'} · started {job?.started_at ? new Date(job.started_at).toLocaleString() : 'not recorded'} · finished {job?.finished_at ? new Date(job.finished_at).toLocaleString() : model.trained_at ? new Date(model.trained_at).toLocaleString() : 'not recorded'}</p>
          <p className="mt-1">Features {Array.isArray(job?.params?.features) ? job.params.features.length : 'not recorded'} · target not feature · project {job?.project_name ?? model.project_name ?? 'not recorded'}</p>
          {job?.error_message && <p className="mt-1 text-rose-200">{job.error_message}</p>}
        </div>
        <div className="mt-4"><h4 className="text-sm font-semibold text-white">Evaluation</h4><div className="mt-2"><ModelEvaluation evaluation={(evaluation ?? null) as never} metrics={metrics} problemType={model.problem_type} trainingRows={model.training_rows ?? null} testRows={model.test_rows ?? null} explainability={model.explainability ?? null} featureImportance={model.feature_importance ?? []} /></div></div>
        <div className="mt-4"><h4 className="text-sm font-semibold text-white">Prediction runs using this model</h4>{!canViewHistory ? <p className="mt-2 text-xs text-slate-400">Prediction history permission not granted.</p> : runs.length === 0 ? <p className="mt-2 text-xs text-slate-400">No prediction runs recorded for this model.</p> : <ul className="mt-2 divide-y divide-slate-800 rounded-xl border border-slate-800 p-2 text-xs">{runs.map((run) => <li key={run.id} className="py-2"><button type="button" className="w-full text-left text-slate-200 hover:text-cyan-200" onClick={() => onOpenPrediction(run)}>{run.name} · {run.status} · {run.row_count ?? '—'} rows · {new Date(run.created_at).toLocaleString()}<span className="block text-slate-500">run {run.id}</span></button></li>)}</ul>}</div>
        <button type="button" className="mt-4 rounded-lg border border-slate-700 px-3 py-2 text-xs text-cyan-200" onClick={onOpenTrainingJob}>Open Training Job</button>
      </>}
    </div>
  </div>
}
function Card({ label, value }: { label: string; value: string }) { return <div className="rounded-lg border border-slate-800 bg-slate-950 p-2 text-xs"><p className="text-slate-500">{label}</p><p className="mt-1 break-all text-slate-200">{value}</p></div> }
