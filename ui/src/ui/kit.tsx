import { type FormEvent, type InputHTMLAttributes, type ReactNode, useCallback, useEffect, useId, useRef, useState } from 'react'
import { create } from 'zustand'
import { ApiError, get, Offline } from '../lib/api'
import { plainTaka, t, taka, toInt, toPoisha } from '../lib/lang'

// ---------------------------------------------------------------------- short messages

interface Toast { id: number; text: string; stop?: boolean; does?: string; do?: () => void }
const useToasts = create<{ now: Toast | null }>(() => ({ now: null }))
let toastTimer = 0
export function say(text: string, more: Omit<Toast, 'id' | 'text'> = {}) {
  clearTimeout(toastTimer)
  useToasts.setState({ now: { id: Date.now(), text, ...more } })
  toastTimer = window.setTimeout(() => useToasts.setState({ now: null }), more.stop ? 9000 : 5000)
}
export const sayError = (e: unknown) => say((e as Error)?.message || t('কাজটি হয়নি। আবার চেষ্টা করুন।', 'That did not work. Try again.'), { stop: true })
export function Toasts() {
  const now = useToasts((s) => s.now)
  return (
    <div role="status" aria-live="polite">
      {now && (
        <div className={`toast ${now.stop ? 'stop' : ''}`} key={now.id}>
          <span>{now.text}</span>
          {now.does && <button onClick={() => { useToasts.setState({ now: null }); now.do?.() }}>{now.does}</button>}
        </div>
      )}
    </div>
  )
}

// ---------------------------------------------------------------------- controls

/** Runs work once at a time and shows its error where it happened. */
export function useWork() {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<ApiError | Error | null>(null)
  const running = useRef(false)
  const run = useCallback(async (work: () => Promise<unknown>): Promise<boolean> => {
    if (running.current) return false
    running.current = true
    setBusy(true)
    setError(null)
    try { await work(); return true } catch (e) { setError(e as Error); return false } finally { running.current = false; setBusy(false) }
  }, [])
  return { busy, error, run, clear: () => setError(null) }
}

export function Btn({ children, main, stop, bare, small, onClick, disabled, type = 'button', title, keyName, autoFocus }: { children: ReactNode; main?: boolean; stop?: boolean; bare?: boolean; small?: boolean; onClick?: () => unknown; disabled?: boolean; type?: 'button' | 'submit'; title?: string; keyName?: string; autoFocus?: boolean }) {
  const [busy, setBusy] = useState(false)
  const press = async () => {
    if (!onClick || busy) return
    const a = onClick()
    if (a instanceof Promise) { setBusy(true); try { await a } catch (e) { sayError(e) } finally { setBusy(false) } }
  }
  return (
    <button type={type} title={title} autoFocus={autoFocus} aria-busy={busy} disabled={disabled || busy} onClick={onClick ? press : undefined} className={['btn', main && 'main-btn', stop && 'stop', bare && 'bare', small && 'small'].filter(Boolean).join(' ')}>
      {children}{keyName && <kbd>{keyName}</kbd>}
    </button>
  )
}

export function Field({ label, error, children, hint }: { label: string; error?: string | null; children: ReactNode; hint?: string }) {
  return <label className="field"><span>{label}</span>{children}{hint && <span>{hint}</span>}{error && <em role="alert">{error}</em>}</label>
}

type In = Omit<InputHTMLAttributes<HTMLInputElement>, 'value' | 'onChange'>
export function Text({ value, onChange, ...rest }: { value: string; onChange: (v: string) => void } & In) {
  return <input className="input" value={value} onChange={(e) => onChange(e.target.value)} {...rest} />
}

/** Money typed in Bangla or English digits. The parent holds poisha; null is "nothing written yet". */
export function Money({ value, onChange, ...rest }: { value: number | null; onChange: (v: number | null) => void } & In) {
  const [text, setText] = useState(value === null ? '' : plainTaka(value))
  const [bad, setBad] = useState(false)
  useEffect(() => { if (toPoisha(text) !== value && !(value === null && text === '')) setText(value === null ? '' : plainTaka(value)) }, [value])
  return <input className="input" inputMode="decimal" style={{ textAlign: 'right' }} aria-invalid={bad} value={text} {...rest} onChange={(e) => { const v = e.target.value; setText(v); const p = v.trim() === '' ? null : toPoisha(v); setBad(v.trim() !== '' && p === null); onChange(p) }} />
}
export function Whole({ value, onChange, ...rest }: { value: number | null; onChange: (v: number | null) => void } & In) {
  const [text, setText] = useState(value === null ? '' : String(value))
  useEffect(() => { if (toInt(text) !== value) setText(value === null ? '' : String(value)) }, [value])
  const bad = text.trim() !== '' && toInt(text) === null
  return <input className="input" inputMode="numeric" style={{ textAlign: 'right' }} aria-invalid={bad} value={text} {...rest} onChange={(e) => { setText(e.target.value); onChange(e.target.value.trim() === '' ? null : toInt(e.target.value)) }} />
}
/** A percentage, kept as basis points. */
export const Percent = ({ value, onChange, ...rest }: { value: number | null; onChange: (v: number | null) => void } & In) => <Money value={value} onChange={onChange} {...rest} />

export function Choose<T extends string | number>({ value, onChange, of, ...rest }: { value: T; onChange: (v: T) => void; of: [T, string][] } & { 'aria-label'?: string; disabled?: boolean }) {
  return <select className="input" value={value} {...rest} onChange={(e) => onChange(of.find(([v]) => String(v) === e.target.value)![0])}>{of.map(([v, name]) => <option key={v} value={v}>{name}</option>)}</select>
}
export function Pick<T extends string>({ value, onChange, of, label }: { value: T; onChange: (v: T) => void; of: [T, string][]; label: string }) {
  return <div className="pick" role="group" aria-label={label}>{of.map(([v, name]) => <button key={v} type="button" aria-pressed={v === value} onClick={() => onChange(v)}>{name}</button>)}</div>
}
export function Check({ on, onChange, children, disabled }: { on: boolean; onChange: (v: boolean) => void; children: ReactNode; disabled?: boolean }) {
  return <label className="check"><input type="checkbox" checked={on} disabled={disabled} onChange={(e) => onChange(e.target.checked)} /><span>{children}</span></label>
}

// ---------------------------------------------------------------------- dialogs

export function Dialog({ title, onClose, children, foot, wide, onSubmit }: { title: ReactNode; onClose: () => void; children: ReactNode; foot?: ReactNode; wide?: boolean; onSubmit?: () => unknown }) {
  const ref = useRef<HTMLDialogElement>(null)
  const id = useId()
  useEffect(() => {
    const d = ref.current!
    const before = document.activeElement as HTMLElement | null
    d.showModal()
    const first = d.querySelector<HTMLElement>('[autofocus], .dialog-body input:not([type=checkbox]):not([type=file]), .dialog-body select, .dialog-body textarea, .dialog-body button, .dialog-foot .main-btn')
    first?.focus()
    return () => { d.close(); before?.focus?.() }
  }, [])
  const inside = (
    <>
      <div className="dialog-head"><h2 id={id}>{title}</h2><button type="button" className="x" aria-label={t('বন্ধ করুন', 'Close')} onClick={onClose}>×</button></div>
      <div className="dialog-body">{children}</div>
      {foot && <div className="dialog-foot">{foot}</div>}
    </>
  )
  return (
    <dialog ref={ref} className={wide ? 'wide' : ''} aria-labelledby={id} onCancel={(e) => { e.preventDefault(); onClose() }} onKeyDown={(e) => { if (e.key !== 'Escape') e.stopPropagation() }}>
      {onSubmit ? <form onSubmit={(e: FormEvent) => { e.preventDefault(); void onSubmit() }}>{inside}</form> : inside}
    </dialog>
  )
}

interface Asked { title: string; text?: string; yes: string; reason?: boolean; stop?: boolean; done: (v: string | null) => void }
const useAsk = create<{ now: Asked | null }>(() => ({ now: null }))
/** Asks before something that matters. Resolves to the reason, or null when the person goes back. */
export const ask = (a: Omit<Asked, 'done'>) => new Promise<string | null>((done) => useAsk.setState({ now: { ...a, done } }))
export function Asker() {
  const now = useAsk((s) => s.now)
  const [reason, setReason] = useState('')
  useEffect(() => setReason(''), [now])
  if (!now) return null
  const end = (v: string | null) => { useAsk.setState({ now: null }); now.done(v) }
  return (
    <Dialog title={now.title} onClose={() => end(null)} onSubmit={() => { if (!now.reason || reason.trim()) end(reason.trim() || 'ok') }}
      foot={<><Btn onClick={() => end(null)}>{t('ফিরে যান', 'Go back')}</Btn><Btn main={!now.stop} stop={now.stop} type="submit" disabled={now.reason && !reason.trim()}>{now.yes}</Btn></>}>
      {now.text && <p>{now.text}</p>}
      {now.reason && <Field label={t('কারণ', 'Reason')}><Text value={reason} onChange={setReason} autoFocus maxLength={300} /></Field>}
    </Dialog>
  )
}

// ---------------------------------------------------------------------- the four states of a page

export function useLoad<T = any>(path: string | null, query?: Record<string, unknown>) {
  const key = path === null ? null : path + JSON.stringify(query ?? {})
  const [s, set] = useState<{ key: string | null; data?: T; error?: Error }>({ key: null })
  const [turn, setTurn] = useState(0)
  useEffect(() => {
    if (path === null) return
    let live = true
    get<T>(path, query).then((data) => live && set({ key, data }), (error) => live && set((old) => ({ key, error, data: old.key === key ? old.data : undefined })))
    return () => { live = false }
  }, [key, turn])
  const fresh = s.key === key
  return { data: fresh ? s.data : undefined, error: fresh ? s.error : undefined, loading: !fresh && path !== null, again: useCallback(() => setTurn((n) => n + 1), []), set: (data: T) => set({ key, data }) }
}
export type Loaded<T = any> = ReturnType<typeof useLoad<T>>

export function Empty({ title, children }: { title: string; children?: ReactNode }) {
  return <div className="state"><h2>{title}</h2>{children}</div>
}
export const Bones = ({ rows = 6 }: { rows?: number }) => <div className="bones" aria-busy="true" aria-label={t('আনা হচ্ছে', 'Loading')}>{Array.from({ length: rows }, (_, i) => <i key={i} />)}</div>

/** Loading, a mistake or no internet; and the page itself once there is something to show. */
export function Show<T>({ of, children, rows }: { of: Loaded<T>; children: (data: T) => ReactNode; rows?: number }) {
  if (of.data !== undefined) return <>{children(of.data)}</>
  if (of.error instanceof Offline) return <Empty title={t('ইন্টারনেট নেই', 'No internet')}><p>{t('কাউন্টারে বিক্রি চলবে। এই পেজ সংযোগ এলে খুলবে।', 'Selling goes on at the counter. This page opens when the connection is back.')}</p><Btn onClick={of.again}>{t('আবার চেষ্টা', 'Try again')}</Btn></Empty>
  if (of.error) return <Empty title={t('পেজটি আনা যায়নি', 'The page did not load')}><p>{of.error.message}</p><Btn onClick={of.again}>{t('আবার চেষ্টা', 'Try again')}</Btn></Empty>
  return <Bones rows={rows} />
}

export function Problem({ error }: { error: Error | null }) {
  return error ? <div className="warn stop" role="alert">{error.message}</div> : null
}

/** "How did this come about": every important figure can say. */
export function How({ value, lines, title }: { value: ReactNode; lines: [string, number][]; title: string }) {
  const [open, setOpen] = useState(false)
  return (
    <>
      <button className="btn bare how" style={{ padding: 0, minHeight: 0, color: 'inherit', font: 'inherit' }} title={t('কীভাবে এলো', 'How it came about')} onClick={() => setOpen(true)}>{value}</button>
      {open && <Dialog title={title} onClose={() => setOpen(false)}><table><tbody>{lines.map(([name, amount], i) => <tr key={i} style={{ borderBottom: '1px solid var(--line)' }}><td style={{ padding: '6px 0' }}>{name}</td><td className="num">{taka(amount)}</td></tr>)}</tbody></table></Dialog>}
    </>
  )
}

export function Table({ head, children, foot }: { head: (string | { n: string })[]; children: ReactNode; foot?: ReactNode }) {
  return <div className="table"><table><thead><tr>{head.map((h, i) => (typeof h === 'string' ? <th key={i}>{h}</th> : <th key={i} className="num">{h.n}</th>))}</tr></thead><tbody>{children}</tbody>{foot && <tfoot>{foot}</tfoot>}</table></div>
}

/** A row that opens with a click, a tap or Enter. */
export function Go({ onOpen, children, className = '', selected }: { onOpen: () => void; children: ReactNode; className?: string; selected?: boolean }) {
  return <tr className={`go ${className}`} tabIndex={0} aria-selected={selected} onClick={(e) => { if (!(e.target as HTMLElement).closest('button, a, input, select, label')) onOpen() }} onKeyDown={(e) => { if (e.key === 'Enter' && e.target === e.currentTarget) onOpen() }}>{children}</tr>
}

export function Head({ title, note, children }: { title: string; note?: ReactNode; children?: ReactNode }) {
  return <div className="page-head"><h1>{title}</h1>{note && <p>{note}</p>}<span className="end row wrap">{children}</span></div>
}

export function useLater<T>(value: T, ms = 250): T {
  const [v, set] = useState(value)
  useEffect(() => { const i = setTimeout(() => set(value), ms); return () => clearTimeout(i) }, [value, ms])
  return v
}
