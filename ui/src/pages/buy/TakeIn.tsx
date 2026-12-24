import { useEffect, useRef, useState } from 'react'
import { buyCost, expiryDay, parseQty, perPiece } from '../../domain/calc'
import type { Item } from '../../domain/search'
import { ApiError, call, get, post } from '../../lib/api'
import { productOf, uuid } from '../../lib/bills'
import { finder, products } from '../../lib/data'
import { digitsOf, n, plainTaka, showQty, t, taka, toPoisha } from '../../lib/lang'
import { go, query } from '../../lib/route'
import { may, setting } from '../../lib/session'
import type { Product } from '../../lib/types'
import { Drug, edge, Marks } from '../../ui/Drug'
import { ask, Btn, Check, Choose, Dialog, Field, Head, Money, Problem, say, Text, useLoad, useWork } from '../../ui/kit'
import { Day, FindProduct, FromAccount, today } from '../../ui/more'
import type { FullOrder } from './Orders'
import type { Supplier } from './Suppliers'

interface Line { key: string; p: Product | null; written?: string; sure?: number | null; batch_no: string; exp: string; packs: string; free: string; per: string; price: string; bp: string; vat: string; mrp: string; ok: boolean }
interface Warning { code: string; line: number | null; bn: string; en: string }
interface Draft { uuid: string; supplier: number; invoice: string; on: string | null; order: number | null; discount: number | null; pay: number | null; account: number | null; lines: Line[] }
const KEEP = 'ph.takein'
const blank = (p: Product | null = null, more: Partial<Line> = {}): Line => ({ key: uuid(), p, batch_no: '', exp: '', packs: '', free: '', per: p ? String(p.box_size) : '', price: '', bp: '', vat: '', mrp: p?.mrp ? plainTaka(p.mrp) : '', ok: true, ...more })
const whole = (x: string) => Number(digitsOf(x).replace(/\D/g, '') || 0)
const fresh = (): Draft => ({ uuid: uuid(), supplier: 0, invoice: '', on: today(), order: null, discount: null, pay: null, account: null, lines: [blank()] })
const old = (): Draft | null => { try { const d = JSON.parse(localStorage.getItem(KEEP) ?? 'null'); return d && Array.isArray(d.lines) ? d : null } catch { return null } }
/** What the line says, as the server takes it. MRP is written for a strip, as it stands on the strip. */
const body = (l: Line) => ({ product_id: l.p!.id, batch_no: l.batch_no.trim(), exp: digitsOf(l.exp).trim(), packs: whole(l.packs), free: whole(l.free), per_pack: whole(l.per) || l.p!.box_size, price: toPoisha(l.price || '0') ?? 0, discount_bp: Math.round((Number(digitsOf(l.bp).replace(',', '.')) || 0) * 100), vat: toPoisha(l.vat || '0') ?? 0, mrp: toPoisha(l.mrp || '0') ?? 0, mrp_pack: l.p!.strip_size })
const cost = (l: Line) => { const b = body(l); return buyCost({ packs: b.packs, free: b.free, perPack: b.per_pack, price: b.price, discountBp: b.discount_bp, vat: b.vat }) }

/** F070 to F073: the invoice, line by line, from the keyboard. Enter goes to the next box and from the last one to a new line. */
export function TakeIn() {
  const [d, setD] = useState<Draft>(() => { const k = old(); return !query('order') && k ? k : fresh() })
  const suppliers = useLoad<{ suppliers: Supplier[] }>('suppliers')
  const [warnings, setWarnings] = useState<Warning[]>([])
  const [seen, setSeen] = useState(false)
  const [quick, setQuick] = useState(false)
  const [reading, setReading] = useState(false)
  const pick = useRef<HTMLInputElement>(null)
  const table = useRef<HTMLDivElement>(null)
  const work = useWork()
  const set = (x: Partial<Draft>) => { setD((o) => ({ ...o, ...x })); setSeen(false) }
  const line = (key: string, x: Partial<Line>) => { setD((o) => ({ ...o, lines: o.lines.map((l) => (l.key === key ? { ...l, ...x } : l)) })); setSeen(false) }
  useEffect(() => { d.lines.some((l) => l.p || l.written) ? localStorage.setItem(KEEP, JSON.stringify(d)) : localStorage.removeItem(KEEP) }, [d])
  useEffect(() => {
    const id = Number(query('order'))
    if (id) get<FullOrder>(`orders/${id}`).then((o) => setD({ ...fresh(), order: id, supplier: o.supplier_id, lines: o.lines.filter((l) => l.packs * l.per_pack > l.got).map((l) => { const p = products.get(l.product_id) ?? null; return blank(p, { packs: String(Math.ceil((l.packs * l.per_pack - l.got) / l.per_pack)), per: String(l.per_pack), price: l.price ? plainTaka(l.price) : '' }) }) }), (e) => say(e.message, { stop: true }))
  }, [])
  const full = d.lines.filter((l) => l.p)
  const total = full.reduce((s, l) => s + cost(l).total, 0) - (d.discount ?? 0)
  const waiting = d.lines.filter((l) => !l.ok || (l.written && !l.p)).length
  const send = () => ({ uuid: d.uuid, supplier_id: d.supplier, invoice_no: d.invoice, invoice_on: d.on, order_id: d.order, discount: d.discount ?? 0, lines: full.map(body) })
  const lineOf = (w: number | null) => (w === null ? undefined : full[w]?.key)
  const save = () => work.run(async () => {
    try {
      const a = await post<{ id: number; total?: number }>('purchases', { ...send(), seen: seen ? warnings.map((w) => w.code) : [], pay: d.pay ?? 0, money_account_id: d.account })
      localStorage.removeItem(KEEP)
      say(t('মাল মজুদে উঠল।', 'The goods are in stock.'))
      go(`buy/invoices?id=${a.id}`)
    } catch (e) {
      if (e instanceof ApiError && e.code === 'LOOK') { setWarnings(e.data.warnings as Warning[]); setSeen(true); return }
      throw e
    }
  })
  const next = (e: React.KeyboardEvent) => {
    if (e.key !== 'Enter' || (e.target as HTMLElement).getAttribute('role') === 'combobox') return
    e.preventDefault()
    const boxes = [...table.current!.querySelectorAll<HTMLInputElement>('input')]
    const at = boxes.indexOf(e.target as HTMLInputElement)
    if (at < boxes.length - 1) return boxes[at + 1].focus()
    set({ lines: [...d.lines, blank()] })
    setTimeout(() => [...table.current!.querySelectorAll<HTMLInputElement>('input[role=combobox]')].at(-1)?.focus())
  }
  const read = async (f?: File) => {
    if (!f) return
    setReading(true)
    await work.run(async () => {
      const form = new FormData()
      form.append('file', f)
      const a = await call<{ picture: boolean; lines: Record<string, string | number | null>[] }>('POST', 'purchases/read', form, 90)
      const s = (v: unknown) => (v === null || v === undefined ? '' : String(v))
      const lines = a.lines.map((x) => {
        const written = [x.name, x.strength].filter(Boolean).join(' ')
        const hit = finder.find(written, 1)[0]
        const p = hit?.product ? (products.get(hit.product) ?? null) : null
        const exp = s(x.exp)
        return blank(p, { written, sure: x.sure as number | null, ok: false, batch_no: s(x.batch_no), exp: /^\d{4}-\d{2}/.test(exp) ? `${exp.slice(5, 7)}/${exp.slice(2, 4)}` : exp, packs: s(x.packs ?? x.qty), free: s(x.free), per: s(x.per_pack) || (p ? String(p.box_size) : ''), price: s(x.price), bp: s(x.discount_bp), vat: s(x.vat), mrp: s(x.mrp) || (p?.mrp ? plainTaka(p.mrp) : '') })
      })
      set({ lines: [...d.lines.filter((l) => l.p), ...lines] })
    })
    setReading(false)
    if (pick.current) pick.current.value = ''
  }
  const choose = async (l: Line, p: Product | undefined, item: Item) => { const q = p ?? await productOf({ medicine: item.medicine }); line(l.key, { p: q, per: String(q.box_size), mrp: l.mrp || (q.mrp ? plainTaka(q.mrp) : '') }) }
  const heads: [string, string?][] = [[t('ওষুধ', 'Medicine')], [t('ব্যাচ', 'Batch')], [t('মেয়াদ', 'Expiry')], [t('প্যাক', 'Packs')], [t('ফ্রি', 'Free')], [t('প্যাকে কয়টি', 'In a pack')], [t('প্যাকের দাম (TP)', 'Pack price (TP)')], [t('ছাড় %', 'Off %')], [t('ভ্যাট', 'VAT')], [t('পাতার MRP', 'Strip MRP')], [t('পিসে পড়ল', 'Cost each')]]
  return (
    <div className="page">
      <Head title={t('মাল বুঝে নেওয়া', 'Take in goods')} note={d.order ? t('অর্ডারের সঙ্গে মিলিয়ে', 'Against an order') : undefined}>
        <Btn onClick={() => setQuick(true)}>{t('পাশের দোকান থেকে জরুরি', 'Urgent, from a nearby shop')}</Btn>
        <input ref={pick} type="file" hidden accept={`.xlsx,.csv${setting('reader_on') ? ',image/*,application/pdf' : ''}`} onChange={(e) => read(e.target.files?.[0])} />
        <Btn disabled={reading} onClick={() => pick.current?.click()}>{reading ? t('পড়া হচ্ছে', 'Reading') : setting('reader_on') ? t('Excel বা ছবি থেকে', 'From Excel or a picture') : t('Excel থেকে', 'From Excel')}</Btn>
        {d.lines.some((l) => l.p) && <Btn bare onClick={async () => { if (await ask({ title: t('এই চালান ফেলে নতুন করে লিখবেন?', 'Drop this invoice and start again?'), yes: t('ফেলে দিন', 'Drop it'), stop: true })) { setD(fresh()); setWarnings([]) } }}>{t('নতুন করে', 'Start again')}</Btn>}</Head>
      <div className="sheet pad row wrap" style={{ alignItems: 'end' }}>
        <Field label={t('কার কাছ থেকে', 'From')}><Choose value={d.supplier} onChange={(supplier) => set({ supplier })} disabled={!!d.order} of={[[0, t('কোম্পানি বাছুন', 'Choose')], ...(suppliers.data?.suppliers ?? []).filter((s) => s.active).map((s) => [s.id, s.name] as [number, string])]} /></Field>
        <span style={{ width: 150 }}><Field label={t('চালান নম্বর', 'Invoice no')}><Text value={d.invoice} onChange={(invoice) => set({ invoice })} style={{ fontFamily: 'var(--drug)' }} /></Field></span>
        <span style={{ width: 130 }}><Field label={t('চালানের তারিখ', 'Date on it')}><Day value={d.on} onChange={(on) => set({ on })} /></Field></span>
        <span style={{ width: 120 }}><Field label={t('পুরো চালানে ছাড়', 'Off the whole')}><Money value={d.discount} onChange={(discount) => set({ discount })} /></Field></span>
      </div>
      {waiting > 0 && <p className="amber" style={{ marginTop: 10 }}>{t(`${n(waiting)}টি লাইন আপনি এখনো মেলাননি। ফাইলের সঙ্গে দেখে টিক দিন, তবেই মজুদে উঠবে।`, `${waiting} lines are not gone through yet. Compare each with the file and tick it.`)}</p>}
      <div className="table takein" ref={table} onKeyDown={next} style={{ marginTop: 12 }}><table><thead><tr>{heads.map(([h], i) => <th key={i} className={i > 2 ? 'num' : ''}>{h}</th>)}<th /></tr></thead><tbody>
        {d.lines.map((l, i) => { const c = l.p ? cost(l) : null; const own = warnings.filter((w) => lineOf(w.line) === l.key); const box = (key: 'batch_no' | 'exp' | 'packs' | 'free' | 'per' | 'price' | 'bp' | 'vat' | 'mrp', width: number, more: object = {}) => <td className={key === 'batch_no' || key === 'exp' ? '' : 'num'}><input className="input" style={{ width, textAlign: key === 'batch_no' || key === 'exp' ? 'left' : 'right' }} value={l[key]} aria-label={heads[['', 'batch_no', 'exp', 'packs', 'free', 'per', 'price', 'bp', 'vat', 'mrp'].indexOf(key)][0]} onChange={(e) => line(l.key, { [key]: e.target.value })} {...more} /></td>
          return [<tr key={l.key}><td className={`mark ${l.p ? edge(l.p) : ''}`} style={{ minWidth: 200 }}>{l.p ? <span className="row"><span className="grow"><Drug p={l.p} /> <Marks p={l.p} />{l.written && <div className="small soft">{t('ফাইলে', 'in the file')}: {l.written}</div>}</span></span> : <><FindProduct medicines autoFocus={i > 0 && !l.written} onPick={(p, item) => choose(l, p, item)} />{l.written && <div className="small amber">{l.written}</div>}</>}</td>
            {box('batch_no', 96)}{box('exp', 72, { placeholder: n('06/28'), 'aria-invalid': l.exp !== '' && expiryDay(l.exp) === null, inputMode: 'numeric' })}{box('packs', 56, { inputMode: 'numeric' })}{box('free', 48, { inputMode: 'numeric' })}{box('per', 58, { inputMode: 'numeric' })}{box('price', 86, { inputMode: 'decimal' })}{box('bp', 52, { inputMode: 'decimal' })}{box('vat', 64, { inputMode: 'decimal' })}{box('mrp', 78, { inputMode: 'decimal' })}
            <td className="num">{c && c.qty > 0 ? <>{taka(perPiece(c.total, c.qty))}<div className="small soft">{showQty(c.qty, l.p!.strip_size, l.p!.form)}</div></> : ''}</td>
            <td><span className="row">{!l.ok && l.p && <Check on={false} onChange={() => line(l.key, { ok: true })}>{t('মিলেছে', 'Right')}</Check>}<button type="button" className="x" aria-label={t('লাইন সরান', 'Remove the line')} onClick={() => set({ lines: d.lines.length > 1 ? d.lines.filter((x) => x.key !== l.key) : [blank()] })}>×</button></span></td></tr>,
          ...own.map((w) => <tr key={l.key + w.code} className="note"><td colSpan={12} className="small amber">{t(w.bn, w.en)}</td></tr>)] })}
      </tbody></table></div>
      <div className="row wrap" style={{ marginTop: 12, alignItems: 'end' }}><Btn onClick={() => set({ lines: [...d.lines, blank()] })}>{t('আরেকটি লাইন', 'Another line')}</Btn><span className="small soft">{t('Enter চাপলে পরের ঘর, শেষ ঘর থেকে নতুন লাইন', 'Enter goes on; from the last box to a new line')}</span>
        <span className="end row wrap" style={{ alignItems: 'end' }}>{may('supplier.pay') && <><span style={{ width: 120 }}><Field label={t('এখন দিলেন', 'Paid now')}><Money value={d.pay} onChange={(pay) => set({ pay })} /></Field></span>{!!d.pay && <FromAccount value={d.account} onChange={(account) => set({ account })} />}</>}<span><span className="small soft">{t('চালানের মোট', 'Total of the invoice')}</span><b style={{ fontSize: 'var(--t24)', display: 'block' }}>{taka(total)}</b></span></span></div>
      {seen && warnings.length > 0 && <div className="warn" style={{ marginTop: 12 }}><b>{t('মাল তোলার আগে দেখুন', 'Look at these first')}</b>{warnings.map((w, i) => <div key={i}>{t(w.bn, w.en)}</div>)}</div>}
      <Problem error={work.error} />
      <div className="row" style={{ marginTop: 12, justifyContent: 'flex-end' }}><Btn main disabled={!d.supplier || !full.length || waiting > 0 || work.busy} onClick={save}>{seen && warnings.length ? t('দেখেছি, মজুদে তুলুন', 'Seen, take them in') : t('মজুদে তুলুন', 'Take them in')}</Btn></div>
      {quick && <Quick onClose={() => setQuick(false)} />}
    </div>
  )
}

/** F078: a strip from the shop next door, in a minute. */
function Quick({ onClose }: { onClose: () => void }) {
  const [id] = useState(uuid)
  const [p, setP] = useState<Product | null>(null)
  const [f, setF] = useState({ from: '', batch_no: '', exp: '', qty: '', mrp: null as number | null, paid: null as number | null, later: false })
  const near = useLoad<{ suppliers: Supplier[] }>('suppliers')
  const work = useWork()
  const qty = p ? (parseQty(f.qty, p.strip_size, p.box_size)?.qty ?? 0) : 0
  return (
    <Dialog title={t('পাশের দোকান থেকে জরুরি কেনা', 'Urgent, from a nearby shop')} onClose={onClose} onSubmit={() => work.run(async () => { await post('purchases/quick', { uuid: id, from: f.from, product_id: p!.id, batch_no: f.batch_no, exp: digitsOf(f.exp), qty, mrp: f.mrp, paid: f.paid, later: f.later }); say(t('মজুদে উঠল, এখনই বিক্রি করা যাবে।', 'In stock, and it can be sold now.')); onClose() })} foot={<Btn main type="submit" disabled={!p || !f.from.trim() || !f.batch_no.trim() || !expiryDay(f.exp) || !qty || !f.mrp || f.paid === null || work.busy}>{t('মজুদে তুলুন', 'Take it in')}</Btn>}>
      <Field label={t('ওষুধ', 'Medicine')}><FindProduct medicines autoFocus value={p} onPick={async (x, item) => { const q = x ?? await productOf({ medicine: item.medicine }); setP(q); setF({ ...f, mrp: q.mrp }) }} /></Field>
      <Field label={t('কোন দোকান', 'Which shop')}><Text value={f.from} onChange={(from) => setF({ ...f, from })} list="near" /><datalist id="near">{near.data?.suppliers.filter((s) => s.kind === 'neighbour').map((s) => <option key={s.id} value={s.name} />)}</datalist></Field>
      <div className="fields"><Field label={t('ব্যাচ', 'Batch')}><Text value={f.batch_no} onChange={(batch_no) => setF({ ...f, batch_no })} /></Field><Field label={t('মেয়াদ', 'Expiry')}><Text value={f.exp} onChange={(exp) => setF({ ...f, exp })} placeholder={n('06/28')} /></Field><Field label={t('কত', 'How many')} hint={qty ? showQty(qty, p!.strip_size, p!.form) : undefined}><Text value={f.qty} onChange={(q) => setF({ ...f, qty: q })} placeholder={n('1p')} /></Field><Field label={t('পাতার MRP', 'Strip MRP')}><Money value={f.mrp} onChange={(mrp) => setF({ ...f, mrp })} /></Field><Field label={t('মোট কত টাকায়', 'Paid for all')}><Money value={f.paid} onChange={(paid) => setF({ ...f, paid })} /></Field></div>
      <Check on={f.later} onChange={(later) => setF({ ...f, later })}>{t('টাকা পরে দেব', 'I pay later')}</Check>
      <Problem error={work.error} />
    </Dialog>
  )
}

