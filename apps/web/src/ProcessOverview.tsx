import type { WorkspacePage } from './App'

type Project = { id: string; name: string }
type Dataset = { id: string; name: string }
type Model = { id: string; name: string; algorithm?: string; trained_at?: string | null }
type Prediction = { id: string; status: string }

export default function ProcessOverview({
  hasPermission, navigate, projects = [], datasets = [], models = [], predictions = [],
}: {
  hasPermission: (p: string) => boolean
  navigate: (p: WorkspacePage) => void
  projects?: Project[]
  datasets?: Dataset[]
  models?: Model[]
  predictions?: Prediction[]
}) {
  const sections = [
    { title: 'Projects', page: 'process-overview' as WorkspacePage, permission: 'manage_projects', count: projects.length, desc: 'Create and manage projects.' },
    { title: 'Datasets', page: 'process-overview' as WorkspacePage, permission: 'view_datasets', count: datasets.length, desc: 'Upload and validate datasets.' },
    { title: 'Training', page: 'process-overview' as WorkspacePage, permission: 'train_models', count: models.length, desc: 'Train and evaluate models.' },
    { title: 'Models', page: 'models' as WorkspacePage, permission: 'view_models', count: models.length, desc: 'Trained models and evaluation metrics.' },
    { title: 'Predictions', page: 'predictions' as WorkspacePage, permission: 'view_models', count: predictions.length, desc: 'Prediction history. Open Prediction Studio to run predictions.' },
  ]
  return (
    <section className="space-y-5">
      <p className="text-sm text-slate-400">Workflow: upload data → train a model → run predictions → explore results → make decisions.</p>
      <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5">
        {sections.filter((s) => hasPermission(s.permission)).map((s) => (
          <button key={s.title} type="button" className="rounded-xl border border-slate-800 bg-slate-900 p-3 text-left hover:border-cyan-800 hover:bg-slate-900" onClick={() => navigate(s.page)} aria-label={`${s.title}: ${s.count}`}>
            <div className="flex items-center justify-between gap-2"><h3 className="text-sm font-semibold text-white">{s.title}</h3><span className="rounded-full bg-slate-950 px-2 py-0.5 text-xs text-cyan-300">{s.count}</span></div>
            <p className="mt-1 text-xs leading-4 text-slate-400">{s.desc}</p>
            <p className="mt-2 text-xs text-cyan-300">{s.title === 'Predictions' ? 'Open Prediction Studio' : `Open ${s.title}`}</p>
          </button>
        ))}
      </div>
    </section>
  )
}
