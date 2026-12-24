import { useMemo, useState } from 'react'
import { post } from '../../lib/api'
import { products } from '../../lib/data'
import { date, n, percent, showQty, t, taka } from '../../lib/lang'
import { esc, paper, printHtml } from '../../lib/print'
import { go, query } from '../../lib/route'
import { may, useSession } from '../../lib/session'
import { share } from '../../lib/share'
import { Drug, edge, Marks } from '../../ui/Drug'
import { ask, Btn, Check, Choose, Dialog, Empty, Field, Go, Head, Problem, say, Show, Table, useLoad, useWork, Whole } from '../../ui/kit'
import { FindProduct, today } from '../../ui/more'
import type { Supplier } from './Suppliers'
import { comes, comesText, orderState, packs } from './words'

// ---------------------------------------------------------------------- F058 to F060: what runs out

interface Need { product_id: number; name: string; strength: string | null; form: string; schedule: string | null; cold: number; strip_size: number; box_size: number; ved: string | null; abc: string | null; stock: number; coming: number; per_day: number; out_days: number; lasts: number | null; need: number; packs: number; wanted: number; season: number | null; price?: number }
interface Group { supplier_id: number | null; supplier: string | null; visit_days: number[] | null; rank: number; lines: Need[] }
const vedName = (x: string | null) => ({ V: t('জীবনরক্ষাকারী', 'vital'), E: t('দরকারি', 'essential'), D: t('সাধারণ', 'ordinary') })[x ?? '']

export function ToBuy() {
  const of = useLoad<{ groups: Group[]; seasonal: boolean }>('tobuy')
  const [set, setSet] = useState<Record<number, number | null>>({})
  const [by, setBy] = useState<'visit' | 'rank'>('visit')
  const d = today()
  const groups = useMemo(() => { const g = [...(of.data?.groups ?? [])]; return by === 'visit' ? g.sort((a, b) => (comes(a.visit_days, d) ?? 9) - (comes(b.visit_days, d) ?? 9) || a.rank - b.rank) : g.sort((a, b) => a.rank - b.rank) }, [of.data, by])
  const all = groups.flatMap((g) => g.lines)
  const total = all.reduce((s, l) => s + (l.price ?? 0) * (set[l.product_id] ?? l.packs), 0)
  return (
    <div className="page">
      <Head title={t('কী কিনতে হবে', 'What to buy')} note={of.data && all.length > 0 && t(`${n(all.length)}টি ওষুধ${total ? `, আনুমানিক ${taka(total)}` : ''}`, `${all.length} medicines${total ? `, about ${taka(total)}` : ''}`)}>
        <Choose aria-label={t('সাজান', 'Sort')} value={by} onChange={setBy} of={[['visit', t('যার প্রতিনিধি আগে আসবেন', 'By next visit')], ['rank', t('সবচেয়ে জরুরি আগে', 'Most urgent first')]]} /></Head>
      <Show of={of}>{() => (!groups.length ? <Empty title={t('এখন কিছু কিনতে হবে না', 'Nothing to buy now')}><p>{t('বিক্রির গতি, হাতে থাকা মজুদ আর আসতে কত দিন লাগে, এই তিনটি দেখে তালিকা নিজে তৈরি হয়।', 'The list is made from how fast things sell, what is left and how long a delivery takes.')}</p></Empty> : <div className="col">{groups.map((g) => <BuyGroup key={g.supplier_id ?? 0} g={g} set={set} setSet={setSet} today={d} again={of.again} />)}</div>)}</Show>
    </div>
  )
}

function BuyGroup({ g, set, setSet, today: d, again }: { g: Group; set: Record<number, number | null>; setSet: (x: Record<number, number | null>) => void; today: string; again: () => void }) {
  const work = useWork()
  const [off, setOff] = useState<number[]>([])
  const [to, setTo] = useState(0)
  const suppliers = useLoad<{ suppliers: Supplier[] }>(g.supplier_id ? null : 'suppliers')
  const lines = g.lines.filter((l) => !off.includes(l.product_id) && (set[l.product_id] ?? l.packs) > 0)
  const when = comes(g.visit_days, d)
  const total = lines.reduce((s, l) => s + (l.price ?? 0) * (set[l.product_id] ?? l.packs), 0)
  const make = () => work.run(async () => {
    const o = await post<{ id: number }>('orders', { supplier_id: g.supplier_id ?? to, lines: lines.map((l) => ({ product_id: l.product_id, packs: set[l.product_id] ?? l.packs, per_pack: l.box_size, price: l.price ?? 0, why: why(l) })) })
    again()
    go(`buy/orders?id=${o.id}`)
  })
  return (
    <section className="sheet">
      <div className="sheet-head row wrap"><span className="grow">{g.supplier ?? t('আগে কোথাও থেকে কেনা হয়নি', 'Never bought before')} <span className={`small ${when !== null && when <= 1 ? 'amber' : 'soft'}`}>{comesText(when)}</span></span>
        {!g.supplier_id && <Choose aria-label={t('কার কাছে', 'From whom')} value={to} onChange={setTo} of={[[0, t('কার কাছে অর্ডার', 'Order from')], ...(suppliers.data?.suppliers ?? []).filter((s) => s.active && s.kind !== 'neighbour').map((s) => [s.id, s.name] as [number, string])]} />}
        {total > 0 && <span className="small soft">{taka(total)}</span>}<Btn main small disabled={!lines.length || work.busy || (!g.supplier_id && !to)} onClick={make}>{t(`${n(lines.length)}টির অর্ডার বানান`, `Order ${lines.length}`)}</Btn></div>
      <Problem error={work.error} />
      <div className="table" style={{ border: 0 }}><table><thead><tr><th /><th>{t('ওষুধ', 'Medicine')}</th><th className="num">{t('আছে', 'In stock')}</th><th>{t('কেন', 'Why')}</th><th className="num">{t('কয় প্যাক', 'Packs')}</th></tr></thead><tbody>
        {g.lines.map((l) => { const on = !off.includes(l.product_id); return (
          <tr key={l.product_id} style={on ? undefined : { opacity: 0.55 }}><td style={{ width: 30 }}><Check on={on} onChange={(v) => setOff(v ? off.filter((x) => x !== l.product_id) : [...off, l.product_id])}><span className="hide">{l.name}</span></Check></td>
            <td className={`mark ${edge(l)}`}><Drug p={l} /> <Marks p={l} />{l.ved === 'V' && <span className="small red"> {vedName('V')}</span>}</td><td className={`num ${l.stock ? '' : 'red'}`}>{l.stock ? showQty(l.stock, l.strip_size, l.form) : t('শেষ', 'out')}</td>
            <td className="small">{why(l)}</td><td className="num"><span className="row" style={{ justifyContent: 'flex-end' }}><span style={{ width: 66 }}><Whole value={set[l.product_id] === undefined ? l.packs : set[l.product_id]} onChange={(v) => setSet({ ...set, [l.product_id]: v })} aria-label={t('কয় প্যাক', 'Packs')} style={{ textAlign: 'right' }} /></span><span className="small soft" style={{ width: 74, textAlign: 'left' }}>× {n(l.box_size)}{t('টি', '')}</span></span></td></tr>) })}
      </tbody></table></div>
    </section>
  )
}
/** In words, how the number came about. */
function why(l: Need): string {
  const parts = []
  if (l.per_day > 0) parts.push(t(`দিনে ${n(+l.per_day.toFixed(1))}টি যায়`, `${+l.per_day.toFixed(1)} a day`))
  if (l.stock > 0 && l.lasts !== null) parts.push(t(`আর ${n(l.lasts)} দিন চলবে`, `lasts ${l.lasts} days`))
  if (l.out_days > 0) parts.push(t(`${n(l.out_days)} দিন ছিল না`, `out for ${l.out_days} days`))
  if (l.wanted) parts.push(t(`${n(l.wanted)} জন চেয়ে পাননি`, `${l.wanted} asked in vain`))
  if (l.coming) parts.push(t(`${n(l.coming)}টি আসছে`, `${l.coming} on the way`))
  if (l.season) parts.push(t(`গত বছর এ সময়ে ${percent((l.season - 100) * 100)} বেশি`, `${l.season - 100}% more at this time last year`))
  return parts.join(', ')
}

// ---------------------------------------------------------------------- F069

interface Order { id: number; no: string; state: string; created_at: string; due_on: string | null; supplier: string; supplier_id: number; items: number }
interface OrderLine { id: number; product_id: number; name: string; strength: string | null; form: string; schedule: string | null; cold: number; strip_size: number; box_size: number; packs: number; per_pack: number; got: number; price?: number; why: string | null }
export interface FullOrder extends Order { rep_name: string | null; phone: string | null; note: string | null; lines: OrderLine[] }

export function Orders() {
  const of = useLoad<{ orders: Order[] }>('orders')
  const [open, setOpen] = useState<number | null>(Number(query('id')) || null)
  const [making, setMaking] = useState(false)
  return (
    <div className="page">
      <Head title={t('অর্ডার', 'Orders')}>{may('buy') && <Btn main onClick={() => setMaking(true)}>{t('নতুন অর্ডার', 'New order')}</Btn>}</Head>
      <Show of={of}>{(d) => (!d.orders.length ? <Empty title={t('এখনো কোনো অর্ডার নেই', 'No order yet')}><p>{t('"কী কিনতে হবে" থেকে এক চাপে কোম্পানি ধরে অর্ডার বানানো যায়।', 'Orders are made in one press from "What to buy".')}</p></Empty>
        : <Table head={[t('নম্বর', 'No'), t('কোম্পানি', 'Company'), t('তারিখ', 'Date'), { n: t('ওষুধ', 'Items') }, t('অবস্থা', 'State')]}>{d.orders.map((o) => <Go key={o.id} onOpen={() => setOpen(o.id)}><td className="drug strong">{o.no}</td><td>{o.supplier}</td><td>{date(o.created_at.slice(0, 10))}</td><td className="num">{n(o.items)}</td><td className={o.state === 'draft' ? 'amber' : ''}>{orderState(o.state)}</td></Go>)}</Table>)}</Show>
      {open && <OneOrder id={open} onClose={() => { setOpen(null); of.again() }} />}
      {making && <EditOrder onClose={() => setMaking(false)} onDone={(id) => { setMaking(false); of.again(); setOpen(id) }} />}
    </div>
  )
}

function OneOrder({ id, onClose }: { id: number; onClose: () => void }) {
  const of = useLoad<FullOrder>(`orders/${id}`)
  const [edit, setEdit] = useState(false)
  const work = useWork()
  const step = (to: string) => work.run(async () => { of.set(await post(`orders/${id}/step`, { to })); say(orderState(to)) })
  const shop = useSession((s) => s.me!.shop.name)
  const text = (o: FullOrder, url: string) => `${shop}, ${t('অর্ডার', 'order')} ${o.no}\n${o.lines.map((l) => `${l.name} ${l.strength ?? ''}: ${packs(l.packs, l.per_pack)}`).join('\n')}\n${url}`
  const send = (o: FullOrder) => work.run(async () => { const { url } = await post<{ url: string }>(`orders/${id}/link`); await share(text(o, url), o.phone); if (o.state === 'draft') of.set(await post(`orders/${id}/step`, { to: 'sent' })) })
  const print = (o: FullOrder) => printHtml(`<h1 style="font-size:20px">${esc(shop)}</h1><p>${t('অর্ডার', 'Order')} <span class="d">${esc(o.no)}</span>, ${date(o.created_at.slice(0, 10))}<br>${esc(o.supplier)}${o.rep_name ? `, ${esc(o.rep_name)}` : ''}</p><br><table>${o.lines.map((l, i) => `<tr style="border-bottom:1px solid #bbb"><td style="padding:5px 0">${n(i + 1)}</td><td class="d">${esc(`${l.name} ${l.strength ?? ''}`)}</td><td class="r">${packs(l.packs, l.per_pack)}</td></tr>`).join('')}</table>`, paper(210))
  const o = of.data
  return (
    <Dialog title={o ? <><span className="drug">{o.no}</span> {o.supplier}</> : ''} wide onClose={onClose} foot={o && may('buy') && <>
      {['draft', 'sent'].includes(o.state) && <Btn stop onClick={async () => { if (await ask({ title: t('অর্ডার বাতিল করবেন?', 'Cancel the order?'), yes: t('বাতিল করুন', 'Cancel it'), stop: true })) await step('void') }}>{t('বাতিল', 'Cancel')}</Btn>}
      {o.state === 'draft' && <Btn onClick={() => setEdit(true)}>{t('বদলান', 'Change')}</Btn>}<Btn onClick={() => print(o)}>{t('ছাপুন বা PDF', 'Print or PDF')}</Btn>
      {['draft', 'sent'].includes(o.state) && <Btn main={o.state === 'draft'} onClick={() => send(o)}>{t('প্রতিনিধিকে পাঠান', 'Send to the representative')}</Btn>}
      {['part'].includes(o.state) && <Btn onClick={() => step('full')}>{t('বাকিটা আর আসবে না', 'The rest will not come')}</Btn>}
      {['sent', 'part'].includes(o.state) && <Btn main onClick={() => go(`buy/take?order=${o.id}`)}>{t('মাল বুঝে নিন', 'Take in the goods')}</Btn>}</>}>
      <Show of={of} rows={5}>{(o) => <><p>{orderState(o.state)}{o.rep_name && <span className="soft">. {t('প্রতিনিধি', 'Representative')} {o.rep_name}</span>} {o.phone && <a href={`tel:${o.phone}`}>{n(o.phone)}</a>}</p>
        {o.state === 'draft' && <p className="small soft">{t('পাঠানোর লিংকে শুধু নাম ও পরিমাণ থাকে, দাম থাকে না।', 'The link shows names and quantities only, never prices.')}</p>}
        <Table head={[t('ওষুধ', 'Medicine'), { n: t('চাওয়া', 'Ordered') }, { n: t('এসেছে', 'Came') }, t('কেন', 'Why')]}>{o.lines.map((l) => <tr key={l.id}><td className={`mark ${edge(l)}`}><Drug p={l} /></td><td className="num">{packs(l.packs, l.per_pack)}</td><td className={`num ${o.state === 'full' && l.got < l.packs * l.per_pack ? 'amber' : ''}`}>{l.got ? showQty(l.got, l.strip_size, l.form) : ''}</td><td className="small soft">{l.why}</td></tr>)}</Table><Problem error={work.error} /></>}</Show>
      {edit && o && <EditOrder o={o} onClose={() => setEdit(false)} onDone={() => { setEdit(false); of.again() }} />}
    </Dialog>
  )
}

function EditOrder({ o, onClose, onDone }: { o?: FullOrder; onClose: () => void; onDone: (id: number) => void }) {
  const list = useLoad<{ suppliers: Supplier[] }>('suppliers')
  const [supplier, setSupplier] = useState(o?.supplier_id ?? 0)
  const [lines, setLines] = useState<{ id: number; packs: number | null; per: number; price: number; why?: string | null }[]>(o?.lines.map((l) => ({ id: l.product_id, packs: l.packs, per: l.per_pack, price: l.price ?? 0, why: l.why })) ?? [])
  const work = useWork()
  const ready = lines.filter((l) => l.packs)
  return (
    <Dialog title={o ? t('অর্ডার বদলান', 'Change the order') : t('নতুন অর্ডার', 'New order')} wide onClose={onClose} onSubmit={() => work.run(async () => onDone((await post('orders', { id: o?.id, supplier_id: supplier, lines: ready.map((l) => ({ product_id: l.id, packs: l.packs, per_pack: l.per, price: l.price, why: l.why })) })).id))} foot={<Btn main type="submit" disabled={!supplier || !ready.length || work.busy}>{t('খসড়া রাখুন', 'Keep as a draft')}</Btn>}>
      <Field label={t('কোম্পানি', 'Company')}><Choose value={supplier} disabled={!!o} onChange={setSupplier} of={[[0, t('বাছুন', 'Choose')], ...(list.data?.suppliers ?? []).filter((s) => s.active && s.kind !== 'neighbour').map((s) => [s.id, s.name] as [number, string])]} /></Field>
      <FindProduct onPick={(p) => setLines((l) => (l.some((x) => x.id === p.id) ? l : [...l, { id: p.id, packs: 1, per: p.box_size, price: 0 }]))} />
      {lines.map((l, i) => { const p = products.get(l.id); return <div key={l.id} className="row"><span className="grow">{p ? <Drug p={p} /> : l.id}</span><span style={{ width: 66 }}><Whole value={l.packs} onChange={(v) => setLines(lines.map((x, k) => (k === i ? { ...x, packs: v } : x)))} aria-label={t('কয় প্যাক', 'Packs')} /></span><span className="small soft" style={{ width: 70 }}>× {n(l.per)}</span><button type="button" className="x" aria-label={t('সরান', 'Remove')} onClick={() => setLines(lines.filter((_, k) => k !== i))}>×</button></div> })}
      <Problem error={work.error} />
    </Dialog>
  )
}
