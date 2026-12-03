import type { DatasetUsage } from './App'

export default function DatasetDeletionDialog({
  datasetName,
  usage,
  blockedReason,
  busy,
  error,
  onCancel,
  onConfirm,
}: {
  datasetName: string
  usage?: DatasetUsage | null
  blockedReason?: string | null
  busy: boolean
  error?: string
  onCancel: () => void
  onConfirm: () => void
}) {
  const blocked = Boolean(blockedReason)
  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 p-4" role="presentation">
      <div className="w-full max-w-lg rounded-2xl border border-slate-700 bg-slate-900 p-5 shadow-2xl" role="dialog" aria-modal="true" aria-labelledby="dataset-delete-title" aria-describedby="dataset-delete-description" aria-busy={busy}>
        <h3 id="dataset-delete-title" className="text-lg font-semibold text-white">{blocked ? 'Dataset deletion restricted' : `Delete ${datasetName}?`}</h3>
        <div id="dataset-delete-description" className="mt-3 space-y-3 text-sm text-slate-300">
          <p><span className="font-semibold text-white">Dataset:</span> {datasetName}</p>
          <p>{usage?.status ?? 'Dependency status unavailable; backend rechecks before deletion.'}</p>
          <ul className="list-disc space-y-1 pl-5 text-xs text-slate-400">
            <li>Training jobs: {usage?.training_jobs ?? 0}</li>
            <li>Trained models: {usage?.trained_models ?? 0}</li>
            <li>Prediction activity: {usage?.prediction_activity ?? usage?.predictions ?? 0}</li>
            <li>Saved report sources: {usage?.reports ?? 0}</li>
          </ul>
          {blocked ? <p className="rounded-lg border border-amber-800 bg-amber-950/30 p-3 text-amber-200" role="alert">{blockedReason}</p> : <p className="rounded-lg border border-rose-900 bg-rose-950/30 p-3 text-rose-200"><span className="font-semibold">Warning:</span> Deleting this dataset is irreversible. The original uploaded data may no longer be available. Opening this dialog does not delete anything.</p>}
          <p className="text-xs text-slate-500">The backend rechecks permission, organization scope, training/model/prediction/report dependencies, and storage safety when you submit. This does not remove model artifacts or training history.</p>
        </div>
        {error && <p className="mt-3 rounded-lg border border-rose-900 p-3 text-sm text-rose-200" role="alert">{error}</p>}
        <div className="mt-5 flex flex-wrap justify-end gap-2">
          <button type="button" className="rounded-lg border border-slate-700 px-4 py-2 text-sm text-slate-200 hover:bg-slate-800 disabled:opacity-50" onClick={onCancel} disabled={busy} autoFocus>Cancel</button>
          {!blocked && <button type="button" className="rounded-lg bg-rose-600 px-4 py-2 text-sm font-semibold text-white hover:bg-rose-500 disabled:opacity-50" onClick={onConfirm} disabled={busy}>{busy ? 'Deleting…' : 'Delete'}</button>}
        </div>
      </div>
    </div>
  )
}
