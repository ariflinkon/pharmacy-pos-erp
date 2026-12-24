import { useEffect, useMemo, useState } from 'react'
import { day, parseQty } from '../../domain/calc'
import { get, patch, post } from '../../lib/api'
import { now, products as local, useData } from '../../lib/data'
import { mmyy, n, showQty, t, taka, time } from '../../lib/lang'
import { printCodes } from '../../lib/print'
import { go, href, query } from '../../lib/route'
import { may } from '../../lib/session'
import type { Product } from '../../lib/types'
import { Drug, edge, Marks } from '../../ui/Drug'
import { Btn, Check, Choose, Dialog, Empty, Field, Go, Head, Money, Percent, Pick, Problem, say, Show, Table, Text, useLater, useLoad, useWork, Whole } from '../../ui/kit'
import { Filter } from '../../ui/more'
import { StripView } from '../../ui/Strip'
import { LittleMap, NewProduct, OpeningDialog } from '../Counter'
import { className, placeName, why } from './words'

interface Row { id: number; name: string; name_bn: string | null; generic: string | null; strength: string | null; form: string; company: string | null; kind: string; schedule: string | null; cold: number; strip_size: number; box_size: number; mrp: number | null; active: number; ved: string | null; qty: number }
type Which = 'all' | 'have' | 'out' | 'class'

/** Everything the shop deals in, on the left; one medicine with its strips, places and history on the right. */
export function Products() {
  const of = useLoad<{ products: Row[] }>('products')
  const [find, setFind] = useState('')
  const [which, setWhich] = useState<Which>('all')
  const [open, setOpen] = useState<number | null>(Number(query('id')) || null)
  const [adding, setAdding] = useState(false)
  const [most, setMost] = useState(150)
  const low = useLater(find.trim().toLowerCase(), 120)
  const pick = (id: number | null) => { setOpen(id); history.replaceState(null, '', href(`stock/list${id ? `?id=${id}` : ''}`)) }
  const rows = useMemo(() => (of.data?.products ?? []).filter((p) => (which === 'all' || (which === 'have' ? p.qty > 0 : which === 'out' ? p.qty <= 0 && p.kind !== 'service' : p.schedule === null)) && (!low || [p.name, p.name_bn, p.generic, p.company].some((x) => x?.toLowerCase().includes(low)))), [of.data, which, low])
  useEffect(() => setMost(150), [low, which])
  return (
    <div className="page">
      <Head title={t('সব ওষুধ', 'All medicines')} note={of.data && t(`${n(of.data.products.length)}টি পণ্য`, `${of.data.products.length} products`)}>
        <Filter value={find} onChange={setFind} label={t('নাম, জেনেরিক, কোম্পানি', 'Name, generic, company')} />
        <Pick label={t('কোনগুলো', 'Which')} value={which} onChange={setWhich} of={[['all', t('সব', 'All')], ['have', t('আছে', 'In stock')], ['out', t('শেষ', 'Out')], ['class', t('শ্রেণি জানা নেই', 'Class unknown')]]} />
        {may('stock.count') && <Btn main onClick={() => setAdding(true)}>{t('নতুন পণ্য', 'New product')}</Btn>}
      </Head>
      <Show of={of}>{() => (of.data!.products.length === 0 ? <Empty title={t('এখনো কোনো ওষুধ তোলা হয়নি', 'No medicine has been added yet')}><p>{t('কাউন্টারে বিক্রি করতে করতেই মজুদ বসানো যায়, অথবা Excel থেকে একবারে আনুন।', 'Stock can be set while selling at the counter, or brought in at once from Excel.')}</p><Btn main onClick={() => go('owner/data')}>{t('Excel থেকে আনুন', 'Bring from Excel')}</Btn></Empty> : (
        <div className={open ? 'two' : ''} style={{ gridTemplateColumns: open ? 'minmax(0, 1fr) minmax(400px, 1.15fr)' : undefined }}>
          <div>
            <Table head={[t('ওষুধ', 'Medicine'), ...(open ? [] : [t('জেনেরিক', 'Generic'), t('কোম্পানি', 'Company')]), { n: t('MRP', 'MRP') }, { n: t('আছে', 'In stock') }]}>
              {rows.slice(0, most).map((p) => <Go key={p.id} selected={p.id === open} onOpen={() => pick(p.id === open ? null : p.id)}>
                <td className={`mark ${edge(p)}`}><Drug p={p} /> <Marks p={p} />{!p.active && <span className="small soft"> {t('বন্ধ', 'off')}</span>}</td>
                {!open && <><td className="drug soft">{p.generic}</td><td className="small">{p.company}</td></>}
                <td className="num">{p.mrp === null ? '–' : taka(p.mrp)}</td><td className="num">{p.kind === 'service' ? t('সেবা', 'service') : p.qty > 0 ? showQty(p.qty, p.strip_size, p.form) : <span className="red">{t('শেষ', 'out')}</span>}</td>
              </Go>)}
            </Table>
            {rows.length > most && <p style={{ marginTop: 10 }}><Btn onClick={() => setMost(most + 300)}>{t(`আরও ${n(rows.length - most)}টি`, `${rows.length - most} more`)}</Btn></p>}
            {!rows.length && <p className="soft pad">{t('এই খোঁজে কিছু মেলেনি।', 'Nothing matches.')}</p>}
          </div>
          {open && <OneProduct key={open} id={open} onClose={() => pick(null)} again={of.again} />}
        </div>
      ))}</Show>
      {adding && <NewProduct name={find} onClose={() => setAdding(false)} onMade={(p) => { setAdding(false); of.again(); pick(p.id) }} />}
    </div>
  )
}

interface Batch { id: number; batch_no: string; exp: string | null; mrp: number; pack: number; state: string; state_reason: string | null; branch_id: number; place: string; qty: number; loose: number; supplier: string | null; unit_cost?: number }
interface Move { id: number; at: string; reason: string; place: string; qty: number; after: number; note: string | null; by: string | null; batch_no: string; branch_id: number; ref_type: string | null; ref_id: number | null }
interface Full { product: Product & Record<string, any>; batches: Batch[]; moves: Move[]; codes: string[]; shelves: number[]; branches: Record<string, string> }

export function OneProduct({ id, onClose, again }: { id: number; onClose: () => void; again: () => void }) {
  const of = useLoad<Full>(`products/${id}`)
  const [open, setOpen] = useState<null | 'edit' | 'place' | 'opening' | 'label' | { adjust: Batch }>(null)
  const done = () => { setOpen(null); of.again(); again() }
  const shelves = useData((s) => s.meta.shelves)
  return (
    <aside className="sheet" style={{ position: 'sticky', top: 0 }}>
      <Show of={of}>{({ product: p, batches, moves, codes, shelves: at, branches }) => {
        const many = Object.keys(branches).length > 1
        const now_ = day(now())
        return (
          <>
            <div className="pad row top" style={{ borderBottom: '1px solid var(--line)' }}>
              <div className="grow"><h2><Drug p={p} /> <Marks p={p} /></h2><div className="soft"><span className="drug">{p.generic}</span>{p.company && `, ${p.company}`}</div><div className="small soft">{p.kind === 'service' ? t('সেবা, মজুদ নেই', 'A service, no stock') : `${className(p.schedule)}. ${p.strip_size > 1 ? t(`পাতায় ${n(p.strip_size)}, বক্সে ${n(p.box_size)}`, `${p.strip_size} in a strip, ${p.box_size} in a box`) : ''}`}</div></div>
              <button className="x" aria-label={t('বন্ধ করুন', 'Close')} onClick={onClose}>×</button>
            </div>
            <div className="pad row wrap" style={{ borderBottom: '1px solid var(--line)' }}>
              {may('stock.count') && p.kind !== 'service' && <Btn small onClick={() => setOpen('opening')}>{t('মজুদ বসান', 'Set stock')}</Btn>}
              {may('stock') && <><Btn small onClick={() => setOpen('edit')}>{t('দাম ও নিয়ম', 'Price and rules')}</Btn><Btn small onClick={() => setOpen('place')}>{t('তাক', 'Shelf')}</Btn></>}
              {may('stock.count') && <Btn small onClick={() => setOpen('label')}>{t('বারকোড লেবেল', 'Barcode labels')}</Btn>}
            </div>
            {at.length > 0 && <div className="pad row" style={{ borderBottom: '1px solid var(--line)' }}><LittleMap lit={at} /><b>{shelves.filter((s) => at.includes(s.id)).map((s) => s.name).join(', ')}</b></div>}
            {batches.length === 0 ? <p className="pad soft">{p.kind === 'service' ? '' : t('মজুদে কোনো ব্যাচ নেই।', 'No batch in stock.')}</p> : batches.map((b) => (
              <div key={`${b.id}${b.branch_id}${b.place}`} className="pad row wrap" style={{ borderBottom: '1px solid var(--line)', alignItems: 'center' }}>
                <div style={{ width: 150 }}><StripView qty={Math.min(b.qty, p.strip_size * 2)} strip={p.strip_size} form={p.form} loose={b.loose} /></div>
                <div className="grow"><div><span className="drug strong">{b.batch_no}</span>{b.exp && <> {b.exp < now_ ? <span className="tag void">{t('মেয়াদ শেষ', 'expired')} {mmyy(b.exp)}</span> : <span>{t('মেয়াদ', 'exp')} {mmyy(b.exp)}</span>}</>}{b.state !== 'active' && <span className="red small"> {b.state_reason}</span>}</div>
                  <div className="small soft">{many && `${branches[b.branch_id]}, `}{placeName(b.place)}, MRP {taka(b.mrp)}{b.unit_cost !== undefined && t(`, পিসপ্রতি কেনা ${taka(b.unit_cost)}`, `, cost ${taka(b.unit_cost)} each`)}{b.supplier && `, ${b.supplier}`}</div></div>
                <b className="num">{showQty(b.qty, p.strip_size, p.form)}</b>
                {may('stock') && <Btn small bare onClick={() => setOpen({ adjust: b })}>{t('সমন্বয়', 'Adjust')}</Btn>}
              </div>
            ))}
            <History id={id} first={moves} p={p} many={many ? branches : null} />
            {codes.length > 0 && <p className="pad small soft">{t('চেনা বারকোড', 'Known barcodes')}: <span className="drug">{codes.join(', ')}</span></p>}
            {open === 'edit' && <Edit p={p} onClose={() => setOpen(null)} onDone={done} />}
            {open === 'place' && <Place id={id} at={at} onClose={() => setOpen(null)} onDone={done} />}
            {open === 'label' && <Labels p={p} codes={codes} batch={batches[0]} onClose={() => setOpen(null)} />}
            {open === 'opening' && <OpeningDialog product={local.get(id) ?? p} onClose={() => setOpen(null)} onDone={() => { say(t('মজুদ বসানো হলো।', 'The stock is set.')); done() }} />}
            {open !== null && typeof open === 'object' && <Adjust p={p} b={open.adjust} onClose={() => setOpen(null)} onDone={done} />}
          </>
        )
      }}</Show>
    </aside>
  )
}

function History({ id, first, p, many }: { id: number; first: Move[]; p: Product; many: Record<string, string> | null }) {
  const [more, setMore] = useState<Move[]>([])
  const [show, setShow] = useState(12)
  const all = [...first, ...more]
  const next = async () => { if (show < all.length) return setShow(show + 50); const a = await get(`products/${id}/moves`, { before: all.at(-1)?.id }); setMore([...more, ...a.moves]); setShow(show + 100) }
  if (!first.length) return null
  return (
    <div>
      <h3 className="pad" style={{ paddingBottom: 0 }}>{t('মজুদের খাতা', 'Stock history')}</h3>
      <table className="small"><tbody>{all.slice(0, show).map((m) => <tr key={m.id} style={{ borderBottom: '1px solid var(--line)' }}><td style={{ padding: '6px 16px' }} className="nowrap">{time(m.at)}</td><td>{why(m.reason)}{m.place !== 'shelf' && ` (${placeName(m.place)})`}{m.note && <span className="soft"> {m.note}</span>}<div className="soft"><span className="drug">{m.batch_no}</span>{m.by && `, ${m.by}`}{many && `, ${many[m.branch_id] ?? ''}`}</div></td><td className={`num ${m.qty < 0 ? '' : 'strong'}`}>{m.qty > 0 ? '+' : '−'}{showQty(Math.abs(m.qty), p.strip_size, p.form)}</td><td className="num soft" style={{ paddingRight: 16 }}>{showQty(m.after, p.strip_size, p.form)}</td></tr>)}</tbody></table>
      {(show < all.length || (all.length >= 200 && all.length % 100 === 0)) && <div className="pad"><Btn small onClick={next}>{t('আরও পুরোনো', 'Older')}</Btn></div>}
    </div>
  )
}

const HOW = () => [['broken', t('ভেঙে গেছে', 'Broken')], ['lost', t('পাওয়া যাচ্ছে না', 'Lost')], ['own_use', t('নিজে ব্যবহার', 'Own use')], ['gift', t('দান', 'Given away')], ['found', t('বেশি পাওয়া গেছে', 'Found more')]] as [string, string][]
/** F060. Above the limit it waits for the owner. */
function Adjust({ p, b, onClose, onDone }: { p: Product; b: Batch; onClose: () => void; onDone: () => void }) {
  const [how, setHow] = useState('broken')
  const [text, setText] = useState('')
  const [note, setNote] = useState('')
  const work = useWork()
  const qty = parseQty(text, p.strip_size, p.box_size)?.qty ?? 0
  const save = () => work.run(async () => {
    const a = await post('stock/adjust', { batch_id: b.id, qty: how === 'found' ? qty : -qty, why: how, note, place: b.place })
    say(a.waiting ? t('মালিকের অনুমতির জন্য পাঠানো হলো।', 'Sent to the owner for approval.') : t('মজুদ সমন্বয় হলো।', 'The stock is adjusted.'))
    onDone()
  })
  const apart = () => work.run(async () => { await post(`batches/${b.id}/hold`, { on: b.place === 'shelf', reason: note, qty: qty || undefined }); onDone() })
  return (
    <Dialog title={<><Drug p={p} /> <span className="drug soft">{b.batch_no}</span></>} onClose={onClose} onSubmit={save} foot={<>{['shelf', 'held'].includes(b.place) && <Btn onClick={apart} disabled={!note.trim() || work.busy}>{b.place === 'shelf' ? t('আলাদা রাখুন', 'Keep apart') : t('তাকে ফেরান', 'Back on the shelf')}</Btn>}<Btn main type="submit" disabled={!qty || work.busy}>{t('সমন্বয় করুন', 'Adjust')}</Btn></>}>
      <div className="fields"><Field label={t('কী হয়েছে', 'What happened')}><Choose value={how} onChange={setHow} of={HOW()} /></Field><Field label={t('কয়টি (যেমন 1p2)', 'How many (such as 1p2)')} hint={qty ? showQty(qty, p.strip_size, p.form) : t(`আছে ${showQty(b.qty, p.strip_size, p.form)}`, `In stock ${showQty(b.qty, p.strip_size, p.form)}`)}><Text value={text} onChange={setText} autoFocus /></Field></div>
      <Field label={t('কারণ বা মন্তব্য', 'Reason or note')}><Text value={note} onChange={setNote} /></Field>
      <Problem error={work.error} />
    </Dialog>
  )
}

function Edit({ p, onClose, onDone }: { p: Full['product']; onClose: () => void; onDone: () => void }) {
  const [v, set] = useState({ mrp: p.mrp, discount_bp: p.discount_bp, strip_size: p.strip_size as number | null, box_size: p.box_size as number | null, ved: p.ved ?? '', no_discount: !!p.no_discount, no_return: !!p.no_return, warranty_months: p.warranty_months, lead_days: p.lead_days, cover_days: p.cover_days, safety_days: p.safety_days, vat_bp: p.vat_bp, active: !!p.active })
  const work = useWork()
  const put = (x: Partial<typeof v>) => set({ ...v, ...x })
  return (
    <Dialog title={<Drug p={p} />} wide onClose={onClose} onSubmit={() => work.run(async () => { await patch(`products/${p.id}`, { ...v, ved: v.ved || null }); say(t('রাখা হলো।', 'Saved.')); onDone() })} foot={<Btn main type="submit" disabled={work.busy}>{t('রাখুন', 'Save')}</Btn>}>
      <div className="fields">
        <Field label={p.strip_size > 1 ? t('নতুন মালের MRP, এক পাতা', 'MRP of a strip for new stock') : t('নতুন মালের MRP', 'MRP for new stock')} hint={t('পুরোনো ব্যাচ তার গায়ের দামেই থাকে।', 'Old batches keep the price on the pack.')}><Money value={v.mrp} onChange={(mrp) => put({ mrp })} /></Field>
        <Field label={t('সব সময়ের ছাড় (%)', 'Standing discount (%)')}><Percent value={v.discount_bp} onChange={(x) => put({ discount_bp: x ?? 0 })} /></Field>
        <Field label={t('এক পাতায় কয়টি', 'Pieces in a strip')}><Whole value={v.strip_size} onChange={(strip_size) => put({ strip_size })} /></Field>
        <Field label={t('এক বক্সে কয়টি', 'Pieces in a box')}><Whole value={v.box_size} onChange={(box_size) => put({ box_size })} /></Field>
        <Field label={t('কত জরুরি', 'How vital')}><Choose value={v.ved} onChange={(ved) => put({ ved })} of={[['', t('ঠিক করা হয়নি', 'Not set')], ['V', t('V: না থাকলে চলবে না', 'V: vital')], ['E', t('E: দরকারি', 'E: essential')], ['D', t('D: থাকলে ভালো', 'D: desirable')]]} /></Field>
        <Field label={t('মাল আসতে কত দিন', 'Days until it comes')} hint={t('খালি রাখলে দোকানের নিয়ম', "Empty: the shop's rule")}><Whole value={v.lead_days} onChange={(lead_days) => put({ lead_days })} /></Field>
        <Field label={t('কত দিনের মাল রাখব', 'Days of stock to keep')}><Whole value={v.cover_days} onChange={(cover_days) => put({ cover_days })} /></Field>
        <Field label={t('ওয়ারেন্টি (মাস)', 'Warranty (months)')}><Whole value={v.warranty_months} onChange={(x) => put({ warranty_months: x ?? 0 })} /></Field>
        <Field label={t('ভ্যাট (%)', 'VAT (%)')} hint={t('খালি রাখলে সেটিংসের হার', 'Empty: the rate in the settings')}><Percent value={v.vat_bp} onChange={(vat_bp) => put({ vat_bp })} /></Field>
      </div>
      <div className="row wrap"><Check on={v.no_discount} onChange={(no_discount) => put({ no_discount })}>{t('এতে ছাড় চলবে না', 'No discount on this')}</Check><Check on={v.no_return} onChange={(no_return) => put({ no_return })}>{t('ফেরত নেওয়া হবে না', 'Not taken back')}</Check><Check on={v.active} onChange={(active) => put({ active })}>{t('এই দোকানে বিক্রি হয়', 'Sold in this shop')}</Check></div>
      {p.medicine_id !== null && <p className="small soft">{t('নাম, উপাদান ও শ্রেণি কেন্দ্রীয় তালিকা থেকে আসে, এখানে বদলানো যায় না।', 'The name, ingredients and class come from the central list and are not changed here.')}</p>}
      <Problem error={work.error} />
    </Dialog>
  )
}

function Place({ id, at, onClose, onDone }: { id: number; at: number[]; onClose: () => void; onDone: () => void }) {
  const of = useLoad<{ shelves: { id: number; name: string }[] }>('shelves')
  const [on, setOn] = useState(at)
  const work = useWork()
  return (
    <Dialog title={t('কোন তাকে থাকে', 'Which shelf')} onClose={onClose} foot={<Btn main disabled={work.busy} onClick={() => work.run(async () => { await post(`products/${id}/shelves`, { shelves: on }); onDone() })}>{t('রাখুন', 'Save')}</Btn>}>
      <Show of={of} rows={3}>{(d) => (d.shelves.length ? <div className="row wrap">{d.shelves.map((s) => <Check key={s.id} on={on.includes(s.id)} onChange={(v) => setOn(v ? [...on, s.id] : on.filter((x) => x !== s.id))}>{s.name}</Check>)}</div> : <p>{t('আগে তাকের মানচিত্রে তাক বসান।', 'First draw the shelves on the shelf map.')} <Btn small onClick={() => go('stock/map')}>{t('মানচিত্র', 'Shelf map')}</Btn></p>)}</Show>
      <Problem error={work.error} />
    </Dialog>
  )
}

/** F008: labels for what has no barcode of its own. */
function Labels({ p, codes, batch, onClose }: { p: Product; codes: string[]; batch?: Batch; onClose: () => void }) {
  const [copies, setCopies] = useState<number | null>(10)
  const work = useWork()
  const print = () => work.run(async () => { const code = codes[0] ?? (await post(`products/${p.id}/code`)).code; await printCodes([{ name: `${p.name} ${p.strength ?? ''}`, code, mrp: batch?.mrp ?? p.mrp, batch: batch?.batch_no, exp: batch?.exp }], Math.min(500, Math.max(1, copies ?? 1))) })
  return <Dialog title={t('বারকোড লেবেল', 'Barcode labels')} onClose={onClose} onSubmit={print} foot={<Btn main type="submit" disabled={work.busy}>{t('ছাপুন', 'Print')}</Btn>}><p>{codes[0] ? t('এই পণ্যের চেনা বারকোড ছাপা হবে।', 'The known barcode of this product is printed.') : t('এই পণ্যের বারকোড নেই, তাই দোকানের নিজস্ব কোড বানিয়ে ছাপা হবে।', 'This product has no barcode, so one of the shop is made.')}</p><Field label={t('কয়টি', 'How many')}><Whole value={copies} onChange={setCopies} autoFocus /></Field><Problem error={work.error} /></Dialog>
}
