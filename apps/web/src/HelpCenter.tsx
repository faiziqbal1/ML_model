import { mlGlossary, mlLearningTourSteps, problemTypeEducation } from './learningContent'
import { reopenLearningTour } from './MLLearningTour'

export default function HelpCenter() {
  return (
    <div className="max-w-5xl space-y-6">
      <section className="rounded-2xl border border-slate-800 bg-slate-900 p-5">
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div>
            <h2 className="text-lg font-semibold text-white">ML Learning Guide</h2>
            <p className="mt-1 text-sm leading-6 text-slate-400">
              ModelInsight is built for business owners, managers, school administrators, retail managers, and other users who do not need ML expertise.
              Learn the workflow, replay the tour, or use contextual ? help while you work. Nothing here starts training.
            </p>
          </div>
          <button type="button" className="rounded-lg bg-cyan-500 px-3 py-2 text-sm font-semibold text-slate-950 hover:bg-cyan-300" onClick={() => reopenLearningTour()}>
            Replay learning tour
          </button>
        </div>
      </section>

      <section className="rounded-2xl border border-slate-800 bg-slate-900 p-5">
        <h3 className="text-base font-semibold text-white">Problem type in plain language</h3>
        <div className="mt-3 grid gap-3 md:grid-cols-2">
          <div className="rounded-xl border border-slate-800 bg-slate-950 p-4">
            <h4 className="font-semibold text-white">{problemTypeEducation.regression.label}</h4>
            <p className="mt-1 text-sm text-slate-300">{problemTypeEducation.regression.short}</p>
            <ul className="mt-2 list-disc space-y-1 pl-5 text-xs text-slate-400">{problemTypeEducation.regression.examples.map((x) => <li key={x}>{x}</li>)}</ul>
          </div>
          <div className="rounded-xl border border-slate-800 bg-slate-950 p-4">
            <h4 className="font-semibold text-white">{problemTypeEducation.classification.label}</h4>
            <p className="mt-1 text-sm text-slate-300">{problemTypeEducation.classification.short}</p>
            <ul className="mt-2 list-disc space-y-1 pl-5 text-xs text-slate-400">{problemTypeEducation.classification.examples.map((x) => <li key={x}>{x}</li>)}</ul>
          </div>
        </div>
        <p className="mt-3 text-xs text-amber-200">{problemTypeEducation.sameDatasetNote}</p>
      </section>

      <section className="rounded-2xl border border-slate-800 bg-slate-900 p-5">
        <h3 className="text-base font-semibold text-white">Workflow</h3>
        <ol className="mt-3 space-y-3">
          {mlLearningTourSteps.map((step, index) => (
            <li key={step.id} className="rounded-xl border border-slate-800 bg-slate-950 p-4">
              <h4 className="text-sm font-semibold text-white">{index + 1}. {step.title}</h4>
              <p className="mt-1 text-sm text-slate-300">{step.summary}</p>
              <ul className="mt-2 list-disc space-y-1 pl-5 text-xs text-slate-400">{step.details.map((d) => <li key={d}>{d}</li>)}</ul>
              {step.example && <p className="mt-2 text-xs text-slate-500">Example: {step.example}</p>}
            </li>
          ))}
        </ol>
      </section>

      <section className="rounded-2xl border border-slate-800 bg-slate-900 p-5">
        <h3 className="text-base font-semibold text-white">Glossary</h3>
        <div className="mt-3 grid gap-2 md:grid-cols-2">
          {mlGlossary.map((term) => (
            <article key={term.id} className="rounded-xl border border-slate-800 bg-slate-950 p-3">
              <h4 className="text-sm font-semibold text-white">{term.title}</h4>
              <p className="mt-1 text-xs text-slate-300">{term.summary}</p>
              <ul className="mt-1 list-disc space-y-1 pl-4 text-[11px] text-slate-500">{term.details.map((d) => <li key={d}>{d}</li>)}</ul>
            </article>
          ))}
        </div>
      </section>
    </div>
  )
}
