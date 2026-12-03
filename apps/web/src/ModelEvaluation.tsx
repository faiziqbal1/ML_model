import { Bar, BarChart, CartesianGrid, ReferenceLine, ResponsiveContainer, Scatter, ScatterChart, Tooltip, XAxis, YAxis } from 'recharts'

import ModelExplainability, { type ModelExplainabilityData } from './ModelExplainability'

export type ModelEvaluationData = {
  schema_version?: number
  problem_type?: string
  algorithm?: string
  sample_counts?: { total?: number; training?: number; test?: number; training_rows?: number; test_rows?: number; training_count?: number; test_count?: number }
  split?: { strategy?: string; test_fraction?: number; random_state?: number; stratified?: boolean; held_out_only?: boolean; evaluated_on?: string }
  metrics?: Record<string, number | null>
  warnings?: string[]
  metric_explanations?: Record<string, string>
  classes?: string[]
  class_labels?: string[]
  confusion_matrix?: { labels?: string[]; classes?: string[]; matrix?: number[][]; rows?: string; columns?: string; cells?: Array<{ actual?: string; predicted?: string; count?: number }> }
  per_class?: Array<{ class?: string; label?: string; support?: number; actual_count?: number; predicted_count?: number; precision?: number | null; recall?: number | null; f1?: number | null; f1_score?: number | null }>
  actual_vs_predicted?: Array<{ row?: number; actual?: number | null; predicted?: number | null; residual?: number | null; absolute_error?: number | null; squared_error?: number | null }>
  residuals?: Array<{ row?: number; actual?: number | null; predicted?: number | null; residual?: number | null; absolute_error?: number | null }>
  residual_analysis?: Record<string, number | null>
  explainability?: ModelExplainabilityData | null
  feature_importance?: ModelExplainabilityData['feature_importance']
}

const labels: Record<string, string> = {
  accuracy: 'Accuracy', precision_weighted: 'Precision (weighted)', recall_weighted: 'Recall (weighted)', f1_weighted: 'F1 (weighted)',
  r2: 'R²', mae: 'MAE', rmse: 'RMSE', precision: 'Precision', recall: 'Recall', f1: 'F1', f1_score: 'F1',
}
const explanations: Record<string, string> = {
  accuracy: 'Share of held-out records predicted correctly.',
  precision_weighted: 'Correct predicted share per class, weighted by actual class support.',
  recall_weighted: 'Actual classes correctly found, weighted by class support.',
  f1_weighted: 'Balance of precision and recall, weighted by class support.',
  r2: 'Variation explained versus a constant baseline; negative is worse.',
  mae: 'Average absolute error in target units; lower is better.',
  rmse: 'Square root of average squared error; penalizes large misses.',
}

function algorithmSummary(algorithm: string | undefined, kind: string): string {
  switch (algorithm) {
    case 'random_forest':
      return kind === 'regression'
        ? 'Random Forest combines many decision trees to improve numeric predictions; its native feature importance shows reliance, not causation.'
        : 'Random Forest combines many decision trees to predict categories; its native feature importance shows reliance, not causation.'
    case 'decision_tree':
      return kind === 'regression'
        ? 'A Decision Tree splits feature values into rules to predict a number.'
        : 'A Decision Tree splits feature values into rules to predict a category.'
    case 'linear_regression':
      return 'Linear Regression fits a numeric target using a linear relationship between inputs and output.'
    case 'logistic_regression':
      return 'Logistic Regression predicts class labels and, where supported, class probabilities.'
    default:
      return 'The selected algorithm learned patterns from training rows and was evaluated on held-out test rows; unsupported details are not inferred.'
  }
}

function fmt(value: unknown): string {
  if (value === null || value === undefined) return 'Not available'
  const number = Number(value)
  if (!Number.isFinite(number)) return 'Not available'
  return Math.abs(number) >= 1000 ? number.toLocaleString(undefined, { maximumFractionDigits: 2 }) : number.toFixed(4).replace(/\.?0+$/, '')
}

function Stat({ label, value, help }: { label: string; value: string; help?: string }) {
  return <div className="rounded-xl border border-slate-800 bg-slate-950 p-3"><p className="text-xs uppercase tracking-wide text-slate-500">{label}</p><p className="mt-1 font-mono text-lg font-semibold text-white">{value}</p>{help && <p className="mt-1 text-xs text-slate-400">{help}</p>}</div>
}

export default function ModelEvaluation({ evaluation, metrics = {}, problemType, trainingRows, testRows, explainability, featureImportance = [] }: { evaluation?: ModelEvaluationData | null; metrics?: Record<string, number | null>; problemType?: 'classification' | 'regression' | string; trainingRows?: number | null; testRows?: number | null; explainability?: ModelExplainabilityData | null; featureImportance?: ModelExplainabilityData['feature_importance'] }) {
  const e = evaluation ?? null
  const kind = e?.problem_type ?? problemType ?? 'classification'
  const algorithm = e?.algorithm
  const m = e?.metrics ?? metrics
  const sample = e?.sample_counts
  const trainCount = sample?.training_rows ?? sample?.training_count ?? sample?.training ?? trainingRows
  const testCount = sample?.test_rows ?? sample?.test_count ?? sample?.test ?? testRows ?? e?.actual_vs_predicted?.length
  const warnings = e?.warnings ?? []
  const metricNames = kind === 'regression' ? ['r2', 'mae', 'rmse'] : ['accuracy', 'precision_weighted', 'recall_weighted', 'f1_weighted']
  const classes = e?.classes ?? e?.class_labels ?? e?.confusion_matrix?.labels ?? e?.confusion_matrix?.classes ?? []
  const matrix = e?.confusion_matrix?.matrix ?? []
  const perClass = e?.per_class ?? []
  const regressionRows = (e?.actual_vs_predicted ?? e?.residuals ?? []).filter((row) => row.actual !== null && row.predicted !== null && row.actual !== undefined && row.predicted !== undefined)
  const residuals = regressionRows.filter((row) => row.residual !== null && row.residual !== undefined)
  const scatterData = regressionRows.map((row) => ({ actual: Number(row.actual), predicted: Number(row.predicted), row: row.row ?? 0 }))
  const residualData = residuals.map((row) => ({ predicted: Number(row.predicted), residual: Number(row.residual ?? 0), row: row.row ?? 0 }))
  const perClassChart = perClass.map((row) => ({ name: row.class ?? row.label ?? 'class', precision: row.precision ?? null, recall: row.recall ?? null, f1: row.f1 ?? row.f1_score ?? null }))
  const hasEvaluationDetails = !!e

  return <section className="rounded-2xl border border-slate-800 bg-slate-900 p-4" aria-label="Model evaluation">
    <div className="flex flex-wrap items-start justify-between gap-2"><div><h3 className="font-semibold text-white">Model evaluation</h3><p className="mt-1 text-xs text-slate-400">Held-out test set only; model fitting used training rows only. Existing 80/20 split and preprocessing are preserved.</p></div><span className="rounded-full border border-slate-700 px-2 py-1 text-xs text-slate-300">{kind}</span></div>
    {!hasEvaluationDetails && <p className="mt-3 rounded-lg border border-amber-900 bg-amber-950/20 p-3 text-xs text-amber-200">Detailed held-out evaluation is unavailable for this older model. Showing persisted summary metrics when present; no evaluation data was fabricated.</p>}

    <div className="mt-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
      {metricNames.map((name) => <Stat key={name} label={labels[name] ?? name} value={fmt(m[name])} help={e?.metric_explanations?.[name] ?? explanations[name]} />)}
      <Stat label="Training samples" value={fmt(trainCount)} help="Rows used to fit preprocessing + model." />
      <Stat label="Test samples" value={fmt(testCount)} help="Held-out rows used for metrics; not training rows." />
    </div>
    <p className="mt-2 text-xs text-slate-400">{algorithmSummary(algorithm, kind)}</p>
    {e?.split && <p className="mt-2 text-xs text-slate-400">Split {e.split.strategy ?? '80/20 requested'} · actual ratio {fmt(e.split.test_fraction ?? 0.2)} test / {fmt(1 - (e.split.test_fraction ?? 0.2))} training · random state {e.split.random_state ?? 42}{e.split.stratified ? ' · stratified' : ''} · evaluated on {e.split.evaluated_on ?? 'held_out_test_set'} · not cross-validated.</p>}

    {warnings.length > 0 && <ul className="mt-3 list-disc space-y-1 rounded-lg border border-amber-900 bg-amber-950/20 p-3 pl-7 text-xs text-amber-200">{warnings.map((warning, index) => <li key={index}>{warning}</li>)}</ul>}

    <div className="mt-3 grid gap-2 text-xs text-slate-400 sm:grid-cols-2">
      <p>{kind === 'regression' ? 'R² = share of variation explained; negative is worse than a constant. MAE = average absolute error. RMSE = large errors penalized more.' : 'Accuracy = correct / total. Precision = predicted class correctness. Recall = actual class coverage. F1 = harmonic mean. Undefined per-class values are N/A, not zero.'}</p>
      <p>{kind === 'regression' ? 'Residual = actual − predicted. Positive = underprediction; negative = overprediction. Near diagonal in actual-vs-predicted is better.' : 'Confusion matrix rows are actual classes; columns are predicted. Diagonal = correct. Review minority classes on imbalanced data.'}</p>
    </div>

    {kind !== 'regression' && (matrix.length > 0 || perClass.length > 0) && <div className="mt-4 grid gap-4 lg:grid-cols-2">
      {matrix.length > 0 && <div className="rounded-xl border border-slate-800 p-3"><h4 className="text-sm font-semibold text-white">Confusion matrix (actual × predicted)</h4><div className="mt-2 overflow-x-auto"><table className="min-w-max text-xs"><thead><tr><th className="px-2 py-1 text-left text-slate-500">Actual ↓ / Predicted →</th>{classes.map((c) => <th key={c} className="px-2 py-1 text-slate-300">{c}</th>)}</tr></thead><tbody>{matrix.map((row, i) => <tr key={classes[i] ?? i}><th className="px-2 py-1 text-left text-slate-300">{classes[i] ?? i}</th>{row.map((count, j) => <td key={j} className={`px-2 py-1 text-center ${i === j ? 'bg-cyan-950 text-cyan-200' : 'text-slate-300'}`}>{count}</td>)}</tr>)}</tbody></table></div></div>}
      {perClass.length > 0 && <div className="rounded-xl border border-slate-800 p-3"><h4 className="text-sm font-semibold text-white">Per-class performance</h4><div className="mt-2 overflow-x-auto"><table className="w-full text-xs"><thead><tr className="text-slate-500"><th className="px-2 py-1 text-left">Class</th><th className="px-2 py-1">Support</th><th className="px-2 py-1">Precision</th><th className="px-2 py-1">Recall</th><th className="px-2 py-1">F1</th></tr></thead><tbody>{perClass.map((row, i) => <tr key={row.class ?? i}><td className="px-2 py-1 text-slate-200">{row.class ?? row.label}</td><td className="px-2 py-1 text-center">{row.support ?? row.actual_count ?? '—'}</td><td className="px-2 py-1 text-center">{fmt(row.precision)}</td><td className="px-2 py-1 text-center">{fmt(row.recall)}</td><td className="px-2 py-1 text-center">{fmt(row.f1 ?? row.f1_score)}</td></tr>)}</tbody></table></div></div>}
    </div>}

    {kind !== 'regression' && perClassChart.length > 0 && <div className="mt-4 h-52 rounded-xl border border-slate-800 p-3"><h4 className="text-sm font-semibold text-white">Per-class F1 / precision / recall</h4><ResponsiveContainer width="100%" height="85%"><BarChart data={perClassChart}><CartesianGrid strokeDasharray="3 3" stroke="#1e293b" /><XAxis dataKey="name" stroke="#94a3b8" /><YAxis domain={[0, 1]} stroke="#94a3b8" /><Tooltip /><Bar dataKey="precision" fill="#22d3ee" /><Bar dataKey="recall" fill="#34d399" /><Bar dataKey="f1" fill="#a78bfa" /></BarChart></ResponsiveContainer></div>}

    {kind === 'regression' && (scatterData.length > 0 || residualData.length > 0) && <div className="mt-4 grid gap-4 lg:grid-cols-2">
      <div className="h-56 rounded-xl border border-slate-800 p-3"><h4 className="text-sm font-semibold text-white">Actual vs predicted</h4><ResponsiveContainer width="100%" height="85%"><ScatterChart><CartesianGrid strokeDasharray="3 3" stroke="#1e293b" /><XAxis type="number" dataKey="actual" name="Actual" stroke="#94a3b8" /><YAxis type="number" dataKey="predicted" name="Predicted" stroke="#94a3b8" /><Tooltip cursor={{ strokeDasharray: '3 3' }} /><Scatter data={scatterData} fill="#22d3ee" /></ScatterChart></ResponsiveContainer></div>
      <div className="h-56 rounded-xl border border-slate-800 p-3"><h4 className="text-sm font-semibold text-white">Residual analysis</h4><ResponsiveContainer width="100%" height="85%"><ScatterChart><CartesianGrid strokeDasharray="3 3" stroke="#1e293b" /><XAxis type="number" dataKey="predicted" name="Predicted" stroke="#94a3b8" /><YAxis type="number" dataKey="residual" name="Residual" stroke="#94a3b8" /><Tooltip /><ReferenceLine y={0} stroke="#94a3b8" /><Scatter data={residualData} fill="#f87171" /></ScatterChart></ResponsiveContainer></div>
    </div>}

    {kind === 'regression' && e?.residual_analysis && <div className="mt-3 grid gap-2 text-xs text-slate-400 sm:grid-cols-4"><span>Mean residual {fmt(e.residual_analysis.mean ?? e.residual_analysis.mean_residual)}</span><span>Residual std {fmt(e.residual_analysis.std ?? e.residual_analysis.residual_std)}</span><span>Max absolute error {fmt(e.residual_analysis.max_absolute_error)}</span><span>Under/overpredictions {e.residual_analysis.positive_residuals ?? '—'} / {e.residual_analysis.negative_residuals ?? '—'}</span></div>}
    {kind === 'regression' && regressionRows.length > 0 && <details className="mt-3 rounded-lg border border-slate-800 p-2"><summary className="cursor-pointer text-xs text-cyan-300">Held-out actual / predicted / residual rows</summary><div className="mt-2 max-h-48 overflow-auto"><table className="w-full text-xs"><thead><tr className="text-slate-500"><th className="px-2 py-1">Row</th><th className="px-2 py-1">Actual</th><th className="px-2 py-1">Predicted</th><th className="px-2 py-1">Residual</th></tr></thead><tbody>{regressionRows.slice(0, 100).map((row, i) => <tr key={i}><td className="px-2 py-1">{row.row ?? i + 1}</td><td className="px-2 py-1">{fmt(row.actual)}</td><td className="px-2 py-1">{fmt(row.predicted)}</td><td className="px-2 py-1">{fmt(row.residual)}</td></tr>)}</tbody></table></div></details>}
    <div className="mt-4"><ModelExplainability explainability={explainability ?? e?.explainability ?? null} featureImportance={featureImportance.length ? featureImportance : (e?.feature_importance ?? [])} /></div>
  </section>
}
