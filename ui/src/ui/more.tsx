import { useEffect, useId, useRef, useState } from 'react'
import { addDays, day, digits } from '../domain/calc'
import type { Item } from '../domain/search'
import { APP, call, del, file } from '../lib/api'
import { finder, now, products } from '../lib/data'
import { date, monthName, n, percent, showQty, t, taka, time } from '../lib/lang'
import { may } from '../lib/session'
import type { Product } from '../lib/types'
import { Drug } from './Drug'
import { Btn, Choose, Field, type Loaded, sayError, Show, Text, useLoad } from './kit'

export const today = () => day(now())

/** "24/12/2026", "24/12/26" or "24/12", in Bangla or English digits. A browser's own date field shows the American order on many computers here. */
export function readDay(text: string): string | null {
  const m = /^(\d{1,2})[/.\-\s](\d{1,2})(?:[/.\-\s](\d{2}|\d{4}))?$/.exec(digits(text).trim())
  if (!m) return null
  const y = m[3] ? (m[3].length === 2 ? `20${m[3]}` : m[3]) : today().slice(0, 4)
  const iso = `${y}-${m[2].padStart(2, '0')}-${m[1].padStart(2, '0')}`
  return Number.isNaN(Date.parse(iso)) || new Date(iso + 'T00:00:00Z').toISOString().slice(0, 10) !== iso ? null : iso
}

export function Day({ value, onChange, ...rest }: { value: string | null; onChange: (v: string | null) => void } & { 'aria-label'?: string; autoFocus?: boolean }) {
  const [text, setText] = useState(value ? date(value) : '')
  useEffect(() => { if (readDay(text) !== value && !(value === null && text === '')) setText(value ? date(value) : '') }, [value])
  return <input className="input" inputMode="numeric" value={text} placeholder={t('দিন/মাস/বছর', 'day/month/year')} aria-invalid={text !== '' && readDay(text) === null} {...rest} onChange={(e) => { setText(e.target.value); onChange(readDay(e.target.value)) }} />
}

export function Period({ from, to, onChange }: { from: string; to: string; onChange: (from: string, to: string) => void }) {
  const d = today()
  const month = d.slice(0, 7)
  const before = addDays(`${month}-01`, -1)
  const quick: [string, string, string][] = [[t('আজ', 'Today'), d, d], [t('৭ দিন', '7 days'), addDays(d, -6), d], [t('এ মাস', 'This month'), `${month}-01`, d], [t('গত মাস', 'Last month'), `${before.slice(0, 7)}-01`, before]]
  return (
    <span className="row wrap">
      <span style={{ width: 116 }}><Day value={from} onChange={(v) => v && onChange(v, v > to ? v : to)} aria-label={t('শুরু', 'From')} /></span><span className="soft">{t('থেকে', 'to')}</span>
      <span style={{ width: 116 }}><Day value={to} onChange={(v) => v && onChange(v < from ? v : from, v)} aria-label={t('শেষ', 'To')} /></span>
      <span className="pick" role="group" aria-label={t('সময়', 'Period')}>{quick.map(([name, a, b]) => <button key={name} type="button" aria-pressed={a === from && b === to} onClick={() => onChange(a, b)}>{name}</button>)}</span>
    </span>
  )
}
export const usePeriod = (days: number) => { const [p, set] = useState({ from: addDays(today(), 1 - days), to: today() }); return { ...p, set: (from: string, to: string) => set({ from, to }) } }

/** Looks in the shop's own medicines, on this computer. */
export function FindProduct({ onPick, value, autoFocus, medicines = false, label }: { onPick: (p: Product, item: Item) => void; value?: Product | null; autoFocus?: boolean; medicines?: boolean; label?: string }) {
  const [text, setText] = useState('')
  const [at, setAt] = useState(0)
  const [open, setOpen] = useState(false)
  const id = useId()
  const hits = open && text.trim() ? finder.find(text, 8).filter((i) => i.product || medicines) : []
  const take = (i: Item) => { setText(''); setOpen(false); onPick(products.get(i.product!) as Product, i) }
  return (
    <div style={{ position: 'relative' }}>
      <input className="input" role="combobox" aria-expanded={hits.length > 0} aria-controls={id} aria-label={label ?? t('ওষুধ খুঁজুন', 'Find a medicine')} autoFocus={autoFocus} value={text} placeholder={value ? `${value.name} ${value.strength ?? ''}` : t('ওষুধের নাম', 'Name of the medicine')}
        onChange={(e) => { setText(e.target.value); setAt(0); setOpen(true) }} onBlur={() => setTimeout(() => setOpen(false), 150)}
        onKeyDown={(e) => { if (e.key === 'ArrowDown') { e.preventDefault(); setAt(Math.min(at + 1, hits.length - 1)) } else if (e.key === 'ArrowUp') { e.preventDefault(); setAt(Math.max(0, at - 1)) } else if (e.key === 'Enter' && hits[at]) { e.preventDefault(); take(hits[at]) } }} />
      {hits.length > 0 && <div id={id} role="listbox" className="c-drop" style={{ borderTop: '1px solid var(--line-strong)' }}>{hits.map((i, k) => <div key={i.key} role="option" aria-selected={k === at} className="c-hit" style={{ gridTemplateColumns: 'minmax(0,1fr) auto' }} onMouseDown={(e) => { e.preventDefault(); take(i) }}><span className="cut"><Drug p={i} /></span><span className="small soft cut">{i.company}</span></div>)}</div>}
      {open && text.trim() !== '' && !hits.length && <div className="c-drop pad small soft">{t('দোকানের তালিকায় নেই।', 'Not in the list of the shop.')}</div>}
    </div>
  )
}

export interface Sheet { bn: string; en: string; note: string | null; columns: { key: string; bn: string; en: string; kind: string }[]; rows: any[][]; total: any[] | null }
export function cell(v: any, kind: string) {
  if (v === null || v === undefined || v === '') return ''
  if (kind === 'money') return taka(Number(v))
  if (kind === 'qty' || kind === 'number') return n(v)
  if (kind === 'percent') return percent(Number(v))
  if (kind === 'date') return date(v)
  if (kind === 'month') return monthName(String(v))
  if (kind === 'time') return time(v)
  return String(v)
}
const RIGHT = ['money', 'qty', 'number', 'percent']
/** The same table that goes to Excel and PDF. */
export function SheetView({ s, empty }: { s: Sheet; empty?: string }) {
  const [most, setMost] = useState(200)
  if (!s.rows.length) return <div className="sheet pad soft">{empty ?? t('এই সময়ে কিছু নেই। সময় বদলে দেখুন।', 'Nothing in this period. Try another one.')}</div>
  return (
    <>
      <div className="table"><table><thead><tr>{s.columns.map((c) => <th key={c.key} className={RIGHT.includes(c.kind) ? 'num' : ''}>{t(c.bn, c.en)}</th>)}</tr></thead>
        <tbody>{s.rows.slice(0, most).map((r, i) => <tr key={i}>{r.map((v, k) => <td key={k} className={RIGHT.includes(s.columns[k].kind) ? 'num' : ['name', 'strength', 'medicine', 'generic', 'batch', 'batch_no', 'memo', 'memo_no'].includes(s.columns[k].key) ? 'drug' : ''}>{cell(v, s.columns[k].kind)}</td>)}</tr>)}</tbody>
        {s.total && <tfoot><tr>{s.total.map((v, k) => <td key={k} className={RIGHT.includes(s.columns[k].kind) ? 'num' : ''}>{k === 0 && v === null ? t('মোট', 'Total') : cell(v, s.columns[k].kind)}</td>)}</tr></tfoot>}</table></div>
      {s.rows.length > most && <p style={{ marginTop: 10 }}><Btn onClick={() => setMost(most + 500)}>{t(`আরও ${n(s.rows.length - most)}টি লাইন`, `${s.rows.length - most} more lines`)}</Btn></p>}
    </>
  )
}
export const Downloads = ({ path, query = '' }: { path: string; query?: string }) => <span className="row">{(['pdf', 'xlsx'] as const).map((as) => <Btn key={as} onClick={() => file(`${path}?as=${as}${query}`)}>{as === 'pdf' ? 'PDF' : 'Excel'}</Btn>)}</span>

export interface Kept { id: number; name: string; mime?: string }
/** Pictures and PDFs kept with an invoice, a claim, a paper. On a phone the camera opens. */
export function Files({ subject, id, files, again, label }: { subject: string; id: number; files: Kept[]; again: () => void; label?: string }) {
  const pick = useRef<HTMLInputElement>(null)
  const [busy, setBusy] = useState(false)
  const send = async (f?: File) => {
    if (!f) return
    setBusy(true)
    const form = new FormData()
    form.append('file', f)
    try { await call('POST', `files/${subject}/${id}`, form, 90); again() } catch (e) { sayError(e) } finally { setBusy(false); if (pick.current) pick.current.value = '' }
  }
  return (
    <div className="row wrap">
      {files.map((f) => <span key={f.id} className="row" style={{ gap: 0 }}><Btn small onClick={() => file(`files/${f.id}`)}>{f.name || t('ছবি', 'Picture')}</Btn>{may('approve') && <button type="button" className="x" aria-label={t('ছবি মুছুন', 'Remove the picture')} onClick={() => del(`files/${f.id}`).then(again, sayError)}>×</button>}</span>)}
      <input ref={pick} type="file" hidden accept="image/*,application/pdf" capture={APP ? 'environment' : undefined} onChange={(e) => send(e.target.files?.[0])} />
      <Btn small disabled={busy} onClick={() => pick.current?.click()}>{busy ? t('রাখা হচ্ছে', 'Saving') : (label ?? t('ছবি বা PDF যোগ করুন', 'Add a picture or PDF'))}</Btn>
    </div>
  )
}

export interface Account { id: number; branch_id: number | null; counter_id: number | null; kind: string; method: string | null; name: string; number?: string | null; fee_bp: number; balance?: number; active: number }
/** Which box, bank or MFS the money goes out of. */
export function FromAccount({ value, onChange, label, kinds }: { value: number | null; onChange: (id: number) => void; label?: string; kinds?: string[] }) {
  const of = useLoad<{ accounts: Account[] }>('accounts')
  const list = (of.data?.accounts ?? []).filter((a) => a.active && (!kinds || kinds.includes(a.kind)))
  useEffect(() => { if (value === null && list.length) onChange((list.find((a) => a.kind === 'cash') ?? list[0]).id) }, [of.data])
  return <Field label={label ?? t('কোথা থেকে', 'From')}><Choose value={value ?? 0} onChange={onChange} of={list.map((a) => [a.id, a.name + (a.balance === undefined ? '' : ` (${taka(a.balance)})`)] as [number, string])} /></Field>
}

/** One line in a filter box that searches as one types. */
export const Filter = ({ value, onChange, label }: { value: string; onChange: (v: string) => void; label: string }) => <span style={{ width: 230 }}><Text value={value} onChange={onChange} placeholder={label} aria-label={label} type="search" /></span>

export const Sheets = ({ of, empty }: { of: Loaded<{ sheets: Sheet[] }>; empty?: string }) => <Show of={of}>{(d) => <div className="col">{d.sheets.map((s, i) => <section key={i}>{d.sheets.length > 1 && <h2 style={{ margin: '10px 0' }}>{t(s.bn, s.en)}</h2>}<SheetView s={s} empty={empty} /></section>)}</div>}</Show>

export const qtyOf = (p: { strip_size: number; form?: string }, qty: number) => showQty(qty, p.strip_size, p.form)
export { file }
