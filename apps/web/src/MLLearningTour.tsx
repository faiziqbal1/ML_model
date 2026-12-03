import { useCallback, useEffect, useMemo, useState } from 'react'

import { mlLearningTourSteps } from './learningContent'

const TOUR_KEY = 'modelinsight_learning_tour_v1'
const OPEN_EVENT = 'modelinsight:learning-tour'

export function reopenLearningTour() {
  window.dispatchEvent(new Event(OPEN_EVENT))
}

export default function MLLearningTour() {
  const [open, setOpen] = useState(false)
  const [step, setStep] = useState(0)
  const total = mlLearningTourSteps.length
  const current = mlLearningTourSteps[step]

  const close = useCallback((markSeen = true) => {
    setOpen(false)
    setStep(0)
    if (markSeen) {
      try { window.localStorage.setItem(TOUR_KEY, 'seen') } catch { /* localStorage may be unavailable */ }
    }
  }, [])

  useEffect(() => {
    try {
      if (window.localStorage.getItem(TOUR_KEY) !== 'seen') setOpen(true)
    } catch {
      setOpen(true)
    }
    const listener = () => { setStep(0); setOpen(true) }
    window.addEventListener(OPEN_EVENT, listener)
    return () => window.removeEventListener(OPEN_EVENT, listener)
  }, [])

  const progress = useMemo(() => `Step ${step + 1} of ${total}`, [step, total])

  if (!open) {
    return (
      <button
        type="button"
        className="rounded-lg border border-cyan-800 bg-cyan-950/30 px-3 py-1.5 text-xs font-semibold text-cyan-200 hover:border-cyan-500"
        onClick={() => reopenLearningTour()}
      >
        ML Learning Tour
      </button>
    )
  }

  return (
    <div className="fixed inset-0 z-50 flex items-end justify-center bg-slate-950/70 p-4 sm:items-center" role="dialog" aria-modal="true" aria-labelledby="ml-tour-title" aria-describedby="ml-tour-description">
      <div className="max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-2xl border border-slate-700 bg-slate-900 p-5 shadow-2xl">
        <div className="flex items-start justify-between gap-3">
          <div>
            <p className="text-xs font-semibold uppercase tracking-wide text-cyan-300">ModelInsight learning tour</p>
            <h2 id="ml-tour-title" className="mt-1 text-xl font-semibold text-white">{current.title}</h2>
          </div>
          <span className="rounded-full border border-slate-700 px-2 py-1 text-xs text-slate-300" aria-live="polite">{progress}</span>
        </div>

        <div id="ml-tour-description" className="mt-4 space-y-3 text-sm leading-6 text-slate-300">
          <p className="font-medium text-slate-100">{current.summary}</p>
          <ul className="list-disc space-y-1 pl-5">
            {current.details.map((detail) => <li key={detail}>{detail}</li>)}
          </ul>
          {current.example && <p className="rounded-lg border border-slate-800 bg-slate-950 p-3 text-xs text-slate-300"><span className="font-semibold text-slate-100">Example: </span>{current.example}</p>}
        </div>

        <div className="mt-4 h-2 overflow-hidden rounded-full bg-slate-800" aria-hidden="true">
          <div className="h-full rounded-full bg-cyan-400" style={{ width: `${((step + 1) / total) * 100}%` }} />
        </div>

        <div className="mt-5 flex flex-wrap items-center justify-between gap-2">
          <button type="button" className="rounded-lg border border-slate-700 px-3 py-2 text-sm text-slate-200 hover:bg-slate-800" onClick={() => close(true)}>
            Skip tour
          </button>
          <div className="flex flex-wrap gap-2">
            <button type="button" className="rounded-lg border border-slate-700 px-3 py-2 text-sm text-slate-200 disabled:opacity-40" disabled={step === 0} onClick={() => setStep((value) => Math.max(0, value - 1))}>
              Back
            </button>
            {step < total - 1 ? (
              <button type="button" className="rounded-lg bg-cyan-500 px-3 py-2 text-sm font-semibold text-slate-950 hover:bg-cyan-300" onClick={() => setStep((value) => value + 1)}>
                Next
              </button>
            ) : (
              <button type="button" className="rounded-lg bg-cyan-500 px-3 py-2 text-sm font-semibold text-slate-950 hover:bg-cyan-300" onClick={() => close(true)}>
                Finish
              </button>
            )}
          </div>
        </div>
      </div>
    </div>
  )
}
