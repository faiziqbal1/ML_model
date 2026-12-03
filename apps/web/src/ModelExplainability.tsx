import { Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'

export type ExplainabilityRow = {
  feature?: string; name?: string; original_feature?: string
  importance?: number | null; magnitude?: number | null; relative_importance?: number | null; relative?: number | null
  coefficient?: number | null; absolute_coefficient?: number | null; score?: number | null; value?: number | null
  direction?: string; available?: boolean; transformed_count?: number; transformed_features?: string[]
  transformed?: Array<{ name?: string; category_value?: string | null; coefficient?: number | null; value?: number | null; class_coefficients?: Array<{ class?: string; coefficient?: number | null }> }>
}
export type ModelExplainabilityData = {
  available?: boolean; algorithm?: string; importance_kind?: string; unavailable_reason?: string | null; warnings?: string[]
  causation_note?: string; not_causation?: string; feature_importance?: ExplainabilityRow[]; original_feature_importance?: ExplainabilityRow[]
  ranked_features?: ExplainabilityRow[]; transformed_features?: unknown[]; selected_features?: string[]; original_features?: string[]
}

function fmt(value: unknown): string {
  if (value === null || value === undefined) return 'Not available'
  const number = Number(value)
  return Number.isFinite(number) ? number.toFixed(4).replace(/\.?0+$/, '') : 'Not available'
}
function magnitude(row: ExplainabilityRow): number | null {
  const value = row.magnitude ?? row.absolute_coefficient ?? row.importance ?? row.score
  return typeof value === 'number' && Number.isFinite(value) ? value : null
}
function rowName(row: ExplainabilityRow): string { return row.original_feature ?? row.feature ?? row.name ?? 'unknown' }

export default function ModelExplainability({ explainability, featureImportance = [] }: { explainability?: ModelExplainabilityData | null; featureImportance?: ExplainabilityRow[] }) {
  const e = explainability ?? null
  const rows = (e?.feature_importance ?? e?.original_feature_importance ?? e?.ranked_features ?? featureImportance).slice().sort((a, b) => (magnitude(b) ?? -Infinity) - (magnitude(a) ?? -Infinity)).slice(0, 20)
  const chart = rows.slice(0, 12).map((row) => ({ name: rowName(row), magnitude: magnitude(row), coefficient: row.coefficient ?? null }))
  const note = e?.causation_note ?? e?.not_causation ?? 'Feature importance shows model reliance or association, NOT proof of causation.'
  const kind = e?.importance_kind ?? 'native feature importance / coefficients'
  const coefficientModel = kind === 'coefficient' || rows.some((row) => row.coefficient !== null && row.coefficient !== undefined)

  return <section className="rounded-2xl border border-slate-800 bg-slate-900 p-4" aria-label="Model explainability">
    <div className="flex flex-wrap items-start justify-between gap-2"><div><h3 className="font-semibold text-white">Explainability</h3><p className="mt-1 text-xs text-slate-400">Which inputs the fitted model relies on; ranked by magnitude.</p></div>{e?.algorithm && <span className="rounded-full border border-slate-700 px-2 py-1 text-xs text-slate-300">{e.algorithm}</span>}</div>
    <p className="mt-2 rounded-lg border border-amber-900 bg-amber-950/20 p-2 text-xs text-amber-200">{note}</p>
    {!e && <p className="mt-3 text-xs text-slate-400">Explainability details are unavailable for this older model. Existing evaluation, prediction, and model artifacts continue to work; no importance was fabricated.</p>}
    {e?.unavailable_reason && <p className="mt-2 text-xs text-amber-300">{e.unavailable_reason}</p>}
    {(e?.warnings ?? []).length > 0 && <ul className="mt-2 list-disc space-y-1 pl-5 text-xs text-amber-200">{e!.warnings!.map((w, i) => <li key={i}>{w}</li>)}</ul>}
    <p className="mt-2 text-xs text-slate-400">{kind}{e?.selected_features ? ` · ${e.selected_features.length} selected feature(s)` : ''}. Original features are shown; one-hot encoded categories remain listed underneath their source feature.</p>

    {rows.length === 0 ? <p className="mt-3 text-xs text-slate-400">No usable feature-importance values; zero, missing, and unavailable cases are not treated as proof of influence.</p> : <>
      <div className="mt-3 h-52"><ResponsiveContainer width="100%" height="100%"><BarChart data={chart} layout="vertical"><CartesianGrid strokeDasharray="3 3" stroke="#1e293b" /><XAxis type="number" stroke="#94a3b8" /><YAxis type="category" dataKey="name" width={120} stroke="#94a3b8" /><Tooltip /><Bar dataKey="magnitude" fill="#22d3ee" /></BarChart></ResponsiveContainer></div>
      <div className="mt-3 max-h-72 overflow-auto rounded-lg border border-slate-800"><table className="w-full text-xs"><thead className="sticky top-0 bg-slate-950"><tr className="text-slate-500"><th className="px-2 py-2 text-left">Feature</th><th className="px-2 py-2 text-right">Rank</th><th className="px-2 py-2 text-right">{coefficientModel ? 'Coefficient' : 'Importance'}</th><th className="px-2 py-2 text-right">Magnitude</th><th className="px-2 py-2 text-right">Relative</th><th className="px-2 py-2 text-left">Direction</th><th className="px-2 py-2 text-left">Detail</th></tr></thead><tbody className="divide-y divide-slate-800">{rows.map((row, i) => <tr key={`${rowName(row)}-${i}`}><td className="px-2 py-2 text-slate-100">{rowName(row)}</td><td className="px-2 py-2 text-right">{i + 1}</td><td className="px-2 py-2 text-right font-mono">{fmt(row.coefficient ?? row.value ?? row.importance)}</td><td className="px-2 py-2 text-right font-mono">{fmt(magnitude(row))}</td><td className="px-2 py-2 text-right">{fmt(row.relative_importance ?? row.relative)}</td><td className="px-2 py-2">{row.direction ?? (row.available === false ? 'not generated' : 'not available')}</td><td className="px-2 py-2 text-slate-400">{(row.transformed_count ?? row.transformed?.length ?? 1)} transformed {((row.transformed_count ?? 1) === 1 ? 'column' : 'columns')}{row.transformed?.some((t) => t.category_value) ? ` · categories: ${row.transformed.filter((t) => t.category_value).map((t) => t.category_value).join(', ')}` : ''}</td></tr>)}</tbody></table></div>
    </>}

    {coefficientModel && <p className="mt-2 text-xs text-slate-400">Positive coefficients associate higher input values with higher predicted target/class score; negative coefficients associate lower outcomes. Numeric coefficient size depends on feature scale. One-hot categories compare against the model's reference category; grouped categorical rows need category-level review. Mixed direction means multiple transformed columns/classes disagree.</p>}
    {rows.some((row) => (row.transformed ?? []).length > 0) && <details className="mt-2"><summary className="cursor-pointer text-xs text-cyan-300">Transformed feature mapping</summary><ul className="mt-2 max-h-40 overflow-auto text-xs text-slate-400">{rows.flatMap((row) => (row.transformed ?? []).map((t, i) => <li key={`${rowName(row)}-${i}`}>{t.name} → {rowName(row)}{t.category_value ? ` (${t.category_value})` : ''}{t.coefficient !== null && t.coefficient !== undefined ? ` · coefficient ${fmt(t.coefficient)}` : ''}</li>)).slice(0, 60)}</ul></details>}
  </section>
}
