export type DraftPreparation = {
  valid?: boolean
  original_row_count?: number
  resulting_row_count?: number
  duplicate_rows_detected?: number
  duplicate_rows?: number
  duplicate_rows_removed?: number
  duplicate_handling?: string
  missing_values_handled?: number
  missing_values_remaining?: number
  missing_target_removed?: number
  missing_rows_removed?: number
  rows_removed?: number
  features?: string[]
  excluded_columns?: string[]
  type_overrides?: Record<string, string>
  warnings?: string[]
  errors?: string[]
}

export default function TrainingPreview({
  objective,
  datasetName,
  target,
  targetWhy,
  problemType,
  problemTypeWhy,
  selectedFeatures,
  excludedColumns,
  featureReasons = {},
  preparation,
  preparationPreview,
  algorithm,
  algorithmWhy,
  modelName,
  limitations = [],
  warnings = [],
  confirming,
  onBack,
  onConfirm,
}: {
  objective: string
  datasetName: string
  target: string
  targetWhy: string
  problemType: 'classification' | 'regression'
  problemTypeWhy: string
  selectedFeatures: string[]
  excludedColumns: string[]
  featureReasons?: Record<string, string>
  preparation: { duplicate_handling?: string; missing?: Record<string, string>; type_overrides?: Record<string, string> }
  preparationPreview?: DraftPreparation | null
  algorithm: string
  algorithmWhy: string
  modelName: string
  limitations?: string[]
  warnings?: string[]
  confirming?: boolean
  onBack: () => void
  onConfirm: () => void
}) {
  const allWarnings = [...(preparationPreview?.warnings ?? []), ...(preparationPreview?.errors ?? []), ...warnings]
  const allLimitations = [...limitations, 'This draft is not actual training.', 'Not a guarantee of model performance or business outcome.']
  const typeOverrides = Object.entries(preparation.type_overrides ?? {}).map(([k, v]) => `${k}=${v}`).join(', ') || 'None'
  const missing = Object.entries(preparation.missing ?? {}).map(([k, v]) => `${k}:${v}`).join(', ') || 'defaults/imputation as shown'

  return (
    <section className="mt-4 rounded-2xl border border-cyan-800 bg-cyan-950/20 p-4" aria-label="Draft Training Preview" role="region">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h3 className="text-base font-semibold text-white">Draft Training Preview</h3>
          <p className="mt-1 text-xs text-cyan-100">Review and confirm. <span className="font-semibold">Not actual training</span> and <span className="font-semibold">not a guarantee</span>. Go back to modify configuration.</p>
        </div>
        <span className="rounded-full border border-cyan-800 px-2 py-1 text-xs text-cyan-200">Draft · not training</span>
      </div>

      <dl className="mt-4 grid gap-3 md:grid-cols-2">
        <Field label="Business objective" value={objective || 'Not specified'} />
        <Field label="Dataset" value={datasetName || 'Selected dataset'} />
        <Field label="Target" value={target || 'Not selected'} />
        <Field label="Why target" value={targetWhy || 'Chosen target matches objective and is present; verify business meaning.'} />
        <Field label="Problem type" value={problemType === 'regression' ? 'Regression — predict a number' : 'Classification — predict a category'} />
        <Field label="Why problem type" value={problemTypeWhy || 'Based on objective + target; you can change it.'} />
        <Field label="Algorithm" value={algorithm} />
        <Field label="Why algorithm" value={algorithmWhy || 'Compatible algorithm; not guaranteed best.'} />
        <Field label="Model name" value={modelName} />
        <Field label="Training and testing" value="Confirmed only on submit. Historical data split 80/20 random_state=42; classification stratified when possible; evaluation on held-out data; not guaranteed." />
      </dl>

      <div className="mt-3 grid gap-3 md:grid-cols-2">
        <div className="rounded-xl border border-slate-800 bg-slate-950 p-3">
          <h4 className="text-sm font-semibold text-white">Features used ({selectedFeatures.length})</h4>
          {selectedFeatures.length === 0 ? <p className="mt-1 text-xs text-amber-200">No features selected; cannot train.</p> : (
            <ul className="mt-2 max-h-40 space-y-1 overflow-auto text-xs text-slate-300">
              {selectedFeatures.map((feature) => <li key={feature}><span className="font-semibold text-slate-100">{feature}</span>{featureReasons[feature] ? <span className="text-slate-500"> — {featureReasons[feature]}</span> : null}</li>)}
            </ul>
          )}
        </div>
        <div className="rounded-xl border border-slate-800 bg-slate-950 p-3">
          <h4 className="text-sm font-semibold text-white">Excluded columns ({excludedColumns.length})</h4>
          {excludedColumns.length === 0 ? <p className="mt-1 text-xs text-slate-400">None excluded besides target.</p> : <ul className="mt-2 max-h-40 list-disc space-y-1 overflow-auto pl-4 text-xs text-slate-300">{excludedColumns.map((c) => <li key={c}>{c} <span className="text-slate-500">— not selected as feature / target-never-feature / recommended exclusion</span></li>)}</ul>}
        </div>
      </div>

      <div className="mt-3 rounded-xl border border-slate-800 bg-slate-950 p-3">
        <h4 className="text-sm font-semibold text-white">Dataset and preparation summary</h4>
        <p className="mt-1 text-xs text-slate-400">Original data is not changed. Preview uses same `/prepare` logic as training. Missing targets removed; targets never imputed.</p>
        <dl className="mt-2 grid gap-1 text-xs text-slate-300 sm:grid-cols-4">
          <Field label="Original rows" value={preparationPreview?.original_row_count ?? '—'} />
          <Field label="Resulting rows" value={preparationPreview?.resulting_row_count ?? '—'} />
          <Field label="Duplicates" value={`${preparationPreview?.duplicate_rows_detected ?? preparationPreview?.duplicate_rows ?? '—'} detected; ${preparationPreview?.duplicate_rows_removed ?? 0} removed`} />
          <Field label="Duplicate mode" value={preparation.duplicate_handling ?? preparationPreview?.duplicate_handling ?? 'keep'} />
          <Field label="Missing handled" value={preparationPreview?.missing_values_handled ?? '—'} />
          <Field label="Missing remaining" value={preparationPreview?.missing_values_remaining ?? '—'} />
          <Field label="Missing target removed" value={preparationPreview?.missing_target_removed ?? 0} />
          <Field label="Rows removed" value={preparationPreview?.rows_removed ?? preparationPreview?.missing_rows_removed ?? '—'} />
        </dl>
        <p className="mt-2 text-xs text-slate-400">Type overrides: {typeOverrides}. Missing strategies: {missing}.</p>
      </div>

      <div className="mt-3 rounded-xl border border-slate-800 bg-slate-950 p-3">
        <h4 className="text-sm font-semibold text-white">Expected output after training</h4>
        <ul className="mt-1 list-disc space-y-1 pl-4 text-xs text-slate-300">
          <li>Trained model job in Training Jobs</li><li>Held-out evaluation + metrics</li><li>Explainability/feature importance where supported</li><li>Saved preprocessing/feature schema</li><li>Prediction on new valid data</li><li>Warnings/limitations; N/A where undefined</li>
        </ul>
      </div>

      {(allWarnings.length > 0 || allLimitations.length > 0) && (
        <div className="mt-3 rounded-xl border border-amber-900 bg-amber-950/20 p-3">
          <h4 className="text-sm font-semibold text-amber-100">Warnings and limitations</h4>
          <ul className="mt-1 list-disc space-y-1 pl-4 text-xs text-amber-200">{[...allWarnings, ...allLimitations].map((x, i) => <li key={i}>{x}</li>)}</ul>
        </div>
      )}

      <div className="mt-4 flex flex-wrap justify-end gap-2">
        <button type="button" className="rounded-lg border border-slate-700 px-4 py-2 text-sm text-slate-200 hover:bg-slate-800" onClick={onBack}>Back / modify</button>
        <button type="button" className="rounded-lg bg-cyan-500 px-4 py-2 text-sm font-semibold text-slate-950 hover:bg-cyan-300 disabled:opacity-50" disabled={confirming || selectedFeatures.length === 0 || !target} onClick={onConfirm}>{confirming ? 'Submitting…' : 'Confirm and train'}</button>
      </div>
    </section>
  )
}

function Field({ label, value }: { label: string; value: string | number }) {
  return <div className="rounded-lg border border-slate-800 bg-slate-950 p-2"><dt className="text-[11px] font-semibold uppercase tracking-wide text-slate-500">{label}</dt><dd className="mt-1 text-xs text-slate-200">{value}</dd></div>
}
