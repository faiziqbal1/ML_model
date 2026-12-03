export default function ConfirmationDialog({
  title,
  itemName,
  description,
  busy = false,
  confirmLabel = 'Delete',
  onCancel,
  onConfirm,
}: {
  title: string
  itemName: string
  description?: string
  busy?: boolean
  confirmLabel?: string
  onCancel: () => void
  onConfirm: () => void
}) {
  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 p-4" role="presentation">
      <div className="w-full max-w-lg rounded-2xl border border-slate-700 bg-slate-900 p-5 shadow-2xl" role="dialog" aria-modal="true" aria-busy={busy} aria-labelledby="confirmation-title" aria-describedby="confirmation-description">
        <h3 id="confirmation-title" className="text-lg font-semibold text-white">{title}</h3>
        <div id="confirmation-description" className="mt-3 space-y-3 text-sm text-slate-300">
          <p><span className="font-semibold text-white">Item:</span> {itemName}</p>
          <p>{description ?? 'This is destructive and cannot be undone.'}</p>
        </div>
        <div className="mt-5 flex flex-wrap justify-end gap-2">
          <button type="button" className="rounded-lg border border-slate-700 px-4 py-2 text-sm text-slate-200 hover:bg-slate-800 disabled:opacity-50" onClick={onCancel} disabled={busy} autoFocus>Cancel</button>
          <button type="button" className="rounded-lg bg-rose-600 px-4 py-2 text-sm font-semibold text-white hover:bg-rose-500 disabled:opacity-50" onClick={onConfirm} disabled={busy}>{busy ? 'Deleting…' : confirmLabel}</button>
        </div>
      </div>
    </div>
  )
}
