type QualityWarning = { scope?: string; column?: string; message?: string }
type ColumnInfo = {
  name?: string
  type?: string
  missing_count?: number
  missing?: number
  unique_count?: number
  min?: number | null
  max?: number | null
  mean?: number | null
  sample_values?: string[]
  top_values?: Array<{ value?: string; count?: number }>
}
export type DatasetMetadata = {
  row_count?: number
  column_count?: number
  columns?: string[]
  column_info?: ColumnInfo[]
  data_types?: Record<string, string>
  missing_values?: Record<string, number>
  missing_total?: number
  duplicate_rows?: number
  duplicate_records?: number
  invalid_rows?: number
  preview?: Array<Record<string, unknown>>
  preview_rows?: unknown[][]
  quality_warnings?: QualityWarning[]
}
export type InspectableDataset = { name?: string; metadata?: DatasetMetadata | null }

function formatCell(value: unknown): string {
  if (value === null || value === undefined) return '—'
  if (value === '') return '(empty)'
  if (typeof value === 'boolean') return value ? 'true' : 'false'
  if (typeof value === 'object') {
    try { return JSON.stringify(value) } catch { return '[unreadable]' }
  }
  return String(value)
}

function formatNumber(value: number | null | undefined): string {
  if (value === null || value === undefined || !Number.isFinite(value)) return '—'
  return Number.isInteger(value) ? String(value) : value.toFixed(3).replace(/\.?0+$/, '')
}

function missingTotal(metadata: DatasetMetadata): number {
  if (typeof metadata.missing_total === 'number') return metadata.missing_total
  return Object.values(metadata.missing_values ?? {}).reduce((sum, n) => sum + (Number.isFinite(n) ? n : 0), 0)
}

function columnInfo(metadata: DatasetMetadata, name: string, index: number): ColumnInfo {
  const fromBackend = metadata.column_info?.[index]
  if (fromBackend) return fromBackend
  const missing = metadata.missing_values?.[name] ?? 0
  return { name, type: metadata.data_types?.[name] ?? 'unknown', missing_count: missing, missing, unique_count: undefined, sample_values: [] }
}

function previewMatrix(metadata: DatasetMetadata): { columns: string[]; rows: unknown[][] } {
  const columns = metadata.columns ?? []
  const rawRows = metadata.preview_rows ?? []
  if (rawRows.length > 0) return { columns, rows: rawRows }

  const keyedRows = metadata.preview ?? []
  const inferredColumns = columns.length > 0 ? columns : Array.from(new Set(keyedRows.flatMap((row) => Object.keys(row ?? {}))))
  const rows = keyedRows.map((row) => inferredColumns.map((name) => row?.[name]))
  return { columns: inferredColumns, rows }
}

export default function DatasetInspection({ dataset }: { dataset: InspectableDataset }) {
  const metadata = dataset.metadata ?? {}
  const columns = metadata.columns ?? []
  const columnCount = metadata.column_count ?? columns.length
  const rowCount = metadata.row_count ?? 0
  const duplicateCount = metadata.duplicate_rows ?? metadata.duplicate_records ?? 0
  const invalidRows = metadata.invalid_rows ?? 0
  const totalMissing = missingTotal(metadata)
  const warnings = Array.isArray(metadata.quality_warnings) ? metadata.quality_warnings : []
  const { columns: previewColumns, rows: previewRows } = previewMatrix(metadata)
  const infos = columns.map((name, index) => columnInfo(metadata, name, index))
  const displayColumns = infos.length > 0 ? infos : (metadata.column_info ?? [])
  const previewColumnCount = Math.max(previewColumns.length, ...previewRows.map((row) => row.length), 0)

  return (
    <details className="mt-3 rounded-xl border border-slate-800 bg-slate-900">
      <summary className="cursor-pointer select-none px-4 py-3 text-sm font-semibold text-cyan-300 hover:text-cyan-200">Inspect dataset</summary>
      <div className="space-y-4 border-t border-slate-800 p-4">
        <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
          <Stat label="Rows" value={rowCount} />
          <Stat label="Columns" value={columnCount} />
          <Stat label="Missing values" value={totalMissing} />
          <Stat label="Duplicate records" value={duplicateCount} />
        </div>
        {invalidRows > 0 && <p className="rounded-lg border border-amber-900 bg-amber-950/30 px-3 py-2 text-xs text-amber-300">{invalidRows} row(s) have inconsistent column counts. No rows have been removed.</p>}

        {warnings.length > 0 && (
          <div className="rounded-xl border border-amber-900 bg-amber-950/20 p-3" role="note" aria-label="Data quality warnings">
            <p className="text-xs font-semibold uppercase tracking-wide text-amber-300">Non-blocking data-quality warnings</p>
            <ul className="mt-2 max-h-40 space-y-1 overflow-y-auto text-xs text-amber-100">
              {warnings.map((warning, index) => <li key={index}>{warning.column ? `${warning.column}: ` : ''}{warning.message ?? 'Review this data quality issue.'}</li>)}
            </ul>
          </div>
        )}

        <section>
          <h4 className="text-sm font-semibold text-white">Preview</h4>
          {previewRows.length === 0 ? <p className="mt-2 rounded-lg border border-slate-800 p-3 text-xs text-slate-400">No preview rows are available. Empty or invalid datasets are not blocked.</p> : (
            <div className="mt-2 max-w-full overflow-x-auto rounded-lg border border-slate-800">
              <table className="min-w-max border-collapse text-left text-xs">
                <thead className="bg-slate-950"><tr><th className="sticky left-0 z-10 border-b border-r border-slate-800 bg-slate-950 px-3 py-2 text-slate-400">#</th>{Array.from({ length: previewColumnCount }, (_, i) => <th key={previewColumns[i] ?? i} className="whitespace-nowrap border-b border-slate-800 px-3 py-2 text-slate-300">{previewColumns[i] ?? `column_${i + 1}`}</th>)}</tr></thead>
                <tbody>{previewRows.map((row, rowIndex) => <tr key={rowIndex} className="odd:bg-slate-900 even:bg-slate-950"><td className="sticky left-0 z-10 border-b border-r border-slate-800 bg-slate-950 px-3 py-2 text-slate-500">{rowIndex + 1}</td>{Array.from({ length: previewColumnCount }, (_, colIndex) => <td key={colIndex} className="max-w-[16rem] whitespace-nowrap border-b border-slate-800 px-3 py-2 text-slate-300" title={formatCell(row[colIndex])}>{formatCell(row[colIndex])}</td>)}</tr>)}</tbody>
              </table>
            </div>
          )}
        </section>

        <section>
          <h4 className="text-sm font-semibold text-white">Column information</h4>
          {displayColumns.length === 0 ? <p className="mt-2 text-xs text-slate-400">No column information is available.</p> : (
            <div className="mt-2 max-w-full overflow-x-auto rounded-lg border border-slate-800">
              <table className="w-full min-w-[52rem] text-left text-xs">
                <thead className="bg-slate-950"><tr><th className="px-3 py-2 text-slate-400">Name</th><th className="px-3 py-2 text-slate-400">Type</th><th className="px-3 py-2 text-slate-400">Missing</th><th className="px-3 py-2 text-slate-400">Unique</th><th className="px-3 py-2 text-slate-400">Min</th><th className="px-3 py-2 text-slate-400">Max</th><th className="px-3 py-2 text-slate-400">Mean</th><th className="px-3 py-2 text-slate-400">Categorical summary</th></tr></thead>
                <tbody className="divide-y divide-slate-800">
                  {displayColumns.map((column, index) => {
                    const name = column.name ?? columns[index] ?? `column_${index + 1}`
                    const type = column.type ?? metadata.data_types?.[name] ?? 'unknown'
                    const missing = column.missing_count ?? column.missing ?? metadata.missing_values?.[name] ?? 0
                    const top = (column.top_values ?? []).map((x) => `${x.value ?? ''} (${x.count ?? 0})`).join(', ')
                    const samples = (column.sample_values ?? []).join(', ')
                    return <tr key={`${name}-${index}`}><td className="px-3 py-2 font-medium text-white">{name}</td><td className="px-3 py-2 capitalize text-slate-300">{type}</td><td className="px-3 py-2 text-slate-300">{missing}</td><td className="px-3 py-2 text-slate-300">{column.unique_count ?? '—'}</td><td className="px-3 py-2 text-slate-300">{formatNumber(column.min)}</td><td className="px-3 py-2 text-slate-300">{formatNumber(column.max)}</td><td className="px-3 py-2 text-slate-300">{formatNumber(column.mean)}</td><td className="max-w-[18rem] truncate px-3 py-2 text-slate-400" title={top || samples}>{top || samples || '—'}</td></tr>
                  })}
                </tbody>
              </table>
            </div>
          )}
        </section>
        <p className="text-xs text-slate-500">Inspection only. No rows, columns, types, or source data are changed; training behavior is unaffected.</p>
      </div>
    </details>
  )
}

function Stat({ label, value }: { label: string; value: number }) {
  return <div className="rounded-lg border border-slate-800 bg-slate-950 px-3 py-2"><p className="text-[11px] uppercase tracking-wide text-slate-500">{label}</p><p className="mt-1 text-sm font-semibold text-white">{value}</p></div>
}
