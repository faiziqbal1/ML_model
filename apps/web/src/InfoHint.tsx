import { useId, useState } from 'react'

export default function InfoHint({ label, text, term }: { label: string; text: string; term?: string }) {
  const [open, setOpen] = useState(false)
  const id = useId()
  const title = term ? `${term}: ${label}` : label

  return (
    <span className="relative inline-flex align-middle">
      <button
        type="button"
        className="ml-1 inline-flex h-5 w-5 items-center justify-center rounded-full border border-slate-600 text-[11px] font-bold text-cyan-300 hover:border-cyan-400 hover:text-cyan-200 focus:outline-none focus:ring-2 focus:ring-cyan-400"
        aria-label={`Help: ${title}`}
        aria-expanded={open}
        aria-controls={id}
        aria-describedby={open ? id : undefined}
        onClick={() => setOpen((value) => !value)}
      >
        ?
      </button>
      {open && (
        <span
          id={id}
          role="note"
          className="absolute left-0 top-7 z-30 w-72 rounded-lg border border-slate-700 bg-slate-950 p-3 text-xs leading-5 text-slate-200 shadow-xl"
        >
          <span className="block font-semibold text-white">{title}</span>
          <span className="mt-1 block">{text}</span>
          <button type="button" className="mt-2 text-cyan-300 hover:text-cyan-200" onClick={() => setOpen(false)}>
            Close help
          </button>
        </span>
      )}
    </span>
  )
}
