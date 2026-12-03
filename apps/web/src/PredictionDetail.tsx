import PredictionResults, { type PredictionResultsPayload, type PredictionRun } from './PredictionResults'

export type PredictionDetailData = {
  prediction_run: PredictionRun
  results: PredictionResultsPayload | null
}

function fmtTime(value: string | null | undefined): string {
  if (!value) return 'not recorded'
  const date = new Date(value)
  return Number.isNaN(date.getTime()) ? 'not recorded' : date.toLocaleString()
}

function valueOrDash(value: string | number | null | undefined): string {
  return value === null || value === undefined || value === '' ? 'not recorded' : String(value)
}

export default function PredictionDetail({
  details, busy, onBack, onExport, exportBusy,
}: {
  details: PredictionDetailData
  busy: boolean
  onBack: () => void
  onExport: () => void
  exportBusy: boolean
}) {
  const run = details.prediction_run
  const results = details.results
  const metadata = results?.metadata
  const predictions = results?.predictions ?? []
  const warnings = Array.from(new Set([...(metadata?.warnings ?? []), ...(metadata?.evaluation?.warnings ?? []), ...(run.error_message ? [run.error_message] : [])]))
  const ignoredColumns = metadata?.ignored_columns ?? []
  const inputColumns = metadata?.input_columns ?? []
  const totalRows = run.total_input_rows ?? run.total_rows ?? run.row_count ?? predictions.length
  const successfulRows = run.successful_rows ?? predictions.length
  const failedRows = run.failed_rows ?? (run.status === 'failed' ? Math.max(0, totalRows - successfulRows) : 0)
  const trainingJob = run.training_job_id ?? run.ml_job_id ?? run.model_id

  return (
    <section className="rounded-2xl border border-slate-800 bg-slate-900 p-5" aria-label="Prediction detail">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="min-w-0">
          <button type="button" className="text-sm text-cyan-300 hover:text-cyan-200" onClick={onBack}>← Back to Prediction History</button>
          <h2 className="mt-2 text-xl font-semibold text-white">{run.name}</h2>
          <p className="mt-1 text-sm text-slate-400">Complete prediction run detail. No artifact/storage paths are shown.</p>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <span className="rounded-full border border-slate-700 px-3 py-1 text-xs text-slate-200">{run.status}</span>
          {run.status === 'completed' && (
            <button type="button" className="rounded-lg border border-slate-700 px-3 py-2 text-sm text-cyan-300 disabled:opacity-50" disabled={exportBusy} onClick={onExport}>
              {exportBusy ? 'Exporting CSV…' : 'Export CSV'}
            </button>
          )}
        </div>
      </div>

      {busy && <p className="mt-3 text-sm text-cyan-200" role="status">Loading saved results…</p>}
      {run.status === 'failed' && <p className="mt-3 text-sm text-rose-300" role="alert">{run.error_message ?? 'Prediction failed.'}</p>}

      <div className="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <Info label="Model name" value={run.model_name ?? run.model_id} />
        <Info label="Model type" value={run.model_type ?? run.algorithm ?? metadata?.model_type ?? metadata?.algorithm ?? 'not recorded'} />
        <Info label="Problem type" value={run.problem_type ?? metadata?.problem_type ?? 'not recorded'} />
        <Info label="Status" value={run.status} />
        <Info label="Created" value={fmtTime(run.created_at)} />
        <Info label="Started" value={fmtTime(run.started_at)} />
        <Info label="Completed" value={fmtTime(run.completed_at)} />
        <Info label="Input CSV" value={run.input_filename} />
        <Info label="Input rows" value={String(totalRows ?? 'not recorded')} />
        <Info label="Prediction results" value={`${successfulRows} successful · ${failedRows} failed`} />
        <Info label="Target" value={run.target_column ?? metadata?.target_column ?? 'not recorded'} />
        <Info label="Source dataset" value={run.dataset_name ?? 'not recorded'} />
      </div>

      <section className="mt-5 rounded-xl border border-slate-800 bg-slate-950 p-4">
        <h3 className="text-sm font-semibold text-white">Traceability</h3>
        <dl className="mt-2 grid gap-2 text-xs text-slate-300 sm:grid-cols-2">
          <div><dt className="text-slate-500">Training job</dt><dd className="mt-1">{valueOrDash(trainingJob)}</dd></div>
          <div><dt className="text-slate-500">Model</dt><dd className="mt-1">{valueOrDash(run.model_name ?? run.model_id)}</dd></div>
          <div><dt className="text-slate-500">Source dataset</dt><dd className="mt-1">{valueOrDash(run.dataset_name)}</dd></div>
          <div><dt className="text-slate-500">Project</dt><dd className="mt-1">{valueOrDash(run.project_name)}</dd></div>
          <div><dt className="text-slate-500">Organization</dt><dd className="mt-1">{valueOrDash(run.organization_id)}</dd></div>
          <div><dt className="text-slate-500">Prediction run</dt><dd className="mt-1">{valueOrDash(run.id)}</dd></div>
        </dl>
      </section>

      <section className="mt-5 rounded-xl border border-slate-800 bg-slate-950 p-4">
        <h3 className="text-sm font-semibold text-white">Warnings & ignored columns</h3>
        {warnings.length ? <ul className="mt-2 list-disc space-y-1 pl-5 text-xs text-amber-200">{warnings.map((w, i) => <li key={i}>{w}</li>)}</ul> : <p className="mt-2 text-xs text-slate-400">No additional warnings were persisted for this run.</p>}
        {ignoredColumns.length ? <p className="mt-2 text-xs text-slate-400">Ignored columns not used by model: {ignoredColumns.join(', ')}.</p> : <p className="mt-2 text-xs text-slate-400">No ignored-column warning.</p>}
        {inputColumns.length ? <p className="mt-1 text-xs text-slate-500">Input columns: {inputColumns.join(', ')}.</p> : null}
      </section>

      <section className="mt-5 rounded-xl border border-slate-800 bg-slate-950 p-4">
        <h3 className="text-sm font-semibold text-white">Evaluation context</h3>
        {metadata?.evaluation ? (
          <p className="mt-2 text-xs text-slate-300">Model evaluation is persisted; see metrics/warnings below. Feature relationships are not causation.</p>
        ) : (
          <p className="mt-2 text-xs text-slate-400">No evaluation context was persisted for this run; nothing is fabricated.</p>
        )}
      </section>

      {results ? (
        <div className="mt-5"><PredictionResults results={results} predictionRun={run} /></div>
      ) : (
        <p className="mt-5 rounded-xl border border-slate-800 bg-slate-950 p-4 text-sm text-slate-400">No prediction results are available for this run. No records fabricated.</p>
      )}
    </section>
  )
}

function Info({ label, value }: { label: string; value: string }) {
  return <div className="rounded-xl border border-slate-800 bg-slate-950 p-3"><p className="text-xs uppercase tracking-wide text-slate-500">{label}</p><p className="mt-1 break-words text-sm font-semibold text-white">{value}</p></div>
}
