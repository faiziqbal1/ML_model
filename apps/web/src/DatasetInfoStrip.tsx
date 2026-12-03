export type DatasetInfo = {
  name: string
  status?: string
  created_at?: string | null
  project_name?: string | null
  project?: string | null
  metadata?: { row_count?: number; column_count?: number; columns?: string[]; file_size?: number } | null
}

export default function DatasetInfoStrip({ dataset, projectName }: { dataset: DatasetInfo; projectName?: string | null }) {
  const rows = dataset.metadata?.row_count ?? 'Unknown'
  const columns = dataset.metadata?.column_count ?? dataset.metadata?.columns?.length ?? 'Unknown'
  const size = typeof dataset.metadata?.file_size === 'number' ? `${(dataset.metadata.file_size / 1024).toFixed(1)} KB` : 'Size unavailable'
  const created = dataset.created_at ? new Date(dataset.created_at).toLocaleString() : 'Created date unavailable'
  const items = [
    ['Dataset', dataset.name], ['Status', dataset.status ?? 'Unknown'], ['Rows', rows], ['Columns', columns],
    ['Size', size], ['Project', projectName ?? dataset.project_name ?? dataset.project ?? 'No project'], ['Created', created],
  ]
  return <div className="mt-3 flex flex-wrap gap-2 rounded-xl border border-slate-800 bg-slate-950 p-3 text-xs" aria-label="Selected dataset information">
    {items.map(([label, value]) => <span key={String(label)} className="inline-flex min-w-24 flex-1 flex-wrap items-baseline gap-1 rounded-lg bg-slate-900 px-3 py-2"><span className="font-semibold text-slate-500">{label}</span><span className="break-all text-slate-200">{value}</span></span>)}
  </div>
}
