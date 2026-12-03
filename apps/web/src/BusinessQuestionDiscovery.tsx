import { useMemo, useState } from 'react'

import { assessObjective, suggestBusinessQuestions, type DiscoveryDataset, type SuggestedQuestion } from './suggestions'

export default function BusinessQuestionDiscovery({
  dataset,
  objective,
  onObjectiveChange,
  onApply,
  onExplore,
}: {
  dataset: DiscoveryDataset | null
  objective: string
  onObjectiveChange: (value: string) => void
  onApply: (suggestion: SuggestedQuestion) => void
  onExplore?: () => void
}) {
  const suggestions = useMemo(() => suggestBusinessQuestions(dataset, objective), [dataset, objective])
  const [customAssessment, setCustomAssessment] = useState<SuggestedQuestion | null>(null)

  function assessCustom() {
    setCustomAssessment(assessObjective(objective, dataset))
  }

  function renderSuggestion(s: SuggestedQuestion) {
    return (
      <article key={s.id} className="rounded-xl border border-slate-800 bg-slate-950 p-3">
        <div className="flex flex-wrap items-start justify-between gap-2">
          <div>
            <h4 className="text-sm font-semibold text-white">{s.title}</h4>
            <span className={`mt-1 inline-flex rounded-full border px-2 py-0.5 text-[11px] ${s.kind === 'prediction' ? 'border-cyan-800 text-cyan-200' : s.kind === 'exploratory' ? 'border-emerald-800 text-emerald-200' : 'border-amber-800 text-amber-200'}`}>
              {s.kind === 'prediction' ? 'Prediction' : s.kind === 'exploratory' ? 'Exploratory analytics, not model training' : s.kind === 'needs_data' ? 'Needs more data' : 'Unsupported'}
            </span>
          </div>
          <button
            type="button"
            className="rounded-lg border border-slate-700 px-3 py-1.5 text-xs text-slate-200 hover:bg-slate-800 disabled:opacity-50"
            disabled={s.kind === 'unsupported' || s.kind === 'needs_data'}
            onClick={() => onApply(s)}
          >
            {s.kind === 'exploratory' ? 'Open exploration' : 'Use suggestion'}
          </button>
        </div>
        <p className="mt-2 text-xs leading-5 text-slate-300">{s.objective}</p>
        <p className="mt-2 text-xs text-slate-400"><span className="font-semibold text-slate-300">Why useful: </span>{s.whyUseful}</p>
        {s.target && <p className="mt-1 text-xs text-slate-400"><span className="font-semibold text-slate-300">Target: </span>{s.target} · <span className="font-semibold text-slate-300">Problem: </span>{s.problemType} · <span className="font-semibold text-slate-300">Algorithm: </span>{s.algorithm}</p>}
        {s.problemTypeWhy && <p className="mt-1 text-xs text-slate-500">{s.problemTypeWhy}</p>}
        {s.features && s.features.length > 0 && <p className="mt-1 text-xs text-slate-400"><span className="font-semibold text-slate-300">Features: </span>{s.features.join(', ')}</p>}
        {s.businessAction && <p className="mt-1 text-xs text-emerald-200"><span className="font-semibold">Potential action: </span>{s.businessAction}</p>}
        {(s.limitations.length > 0 || (s.missingInfo?.length ?? 0) > 0) && (
          <ul className="mt-2 list-disc space-y-1 pl-4 text-[11px] text-amber-200">
            {s.limitations.map((x) => <li key={x}>{x}</li>)}
            {(s.missingInfo ?? []).map((x) => <li key={x}>Missing: {x}</li>)}
          </ul>
        )}
      </article>
    )
  }

  return (
    <section className="rounded-2xl border border-cyan-950 bg-cyan-950/10 p-4" aria-label="Dataset-aware business question discovery">
      <div className="flex flex-wrap items-start justify-between gap-2">
        <div>
          <h3 className="text-sm font-semibold text-white">What can you predict with this dataset?</h3>
          <p className="mt-1 text-xs text-slate-400">Transparent rule-based suggestions from actual inspected schema/quality. No external AI. Suggestions are not forced; prediction requires plausible target + supporting data.</p>
        </div>
        <span className="rounded-full border border-slate-700 px-2 py-1 text-[11px] text-slate-300">{suggestions.filter((s) => s.kind === 'prediction').length} prediction suggestion(s)</span>
      </div>

      <label className="mt-3 block text-xs text-slate-300">
        Business objective <span className="text-slate-500">(choose a suggestion or write your own; stored with training draft/job if feasible)</span>
        <textarea className="mt-1 min-h-20 w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-slate-100" value={objective} onChange={(event) => onObjectiveChange(event.target.value)} placeholder="e.g. Estimate units sold given store, pricing, promotion, season and traffic; or predict late invoices..." />
      </label>
      <div className="mt-2 flex flex-wrap gap-2">
        <button type="button" className="rounded-lg border border-slate-700 px-3 py-1.5 text-xs text-slate-200 hover:bg-slate-800" onClick={assessCustom}>Assess my objective</button>
        {onExplore && <button type="button" className="rounded-lg border border-emerald-800 px-3 py-1.5 text-xs text-emerald-200 hover:bg-emerald-900" onClick={onExplore}>Use descriptive analytics instead</button>}
      </div>

      {customAssessment && <div className="mt-3">{renderSuggestion(customAssessment)}</div>}

      <div className="mt-3 grid gap-2 lg:grid-cols-2">
        {suggestions.slice(0, 6).map(renderSuggestion)}
      </div>
      <p className="mt-3 text-[11px] text-slate-500">Suggested business action is not guaranteed; prediction is not causation. Descriptive analytics is separate from model training. Unsupported/insufficient-data objectives are shown honestly.</p>
    </section>
  )
}
