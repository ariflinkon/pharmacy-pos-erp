import { useState } from 'react'
import { parseQty } from '../../domain/calc'
import { post } from '../../lib/api'
import { date, mmyy, n, percent, showQty, t, taka, toPoisha } from '../../lib/lang'
import { go, query } from '../../lib/route'
import { may } from '../../lib/session'
import type { Product } from '../../lib/types'
import { Drug } from '../../ui/Drug'
import { ask, Btn, Choose, Dialog, Empty, Field, Go, Head, Percent, Problem, say, Show, Table, Text, useLater, useLoad, useWork, Whole } from '../../ui/kit'
import { Files, Filter, FindProduct, type Kept } from '../../ui/more'

// ---------------------------------------------------------------------- F074, F075

interface Row { id: number; invoice_no: string; invoice_on: string; due_on: string | null; supplier: string; total?: number; returned: number; paid?: number }
interface PLine { id: number; product_id: number; batch_id: number; name: string; strength: string | null; form: string; batch_no: string; exp: string | null; packs: number; free: number; per_pack: number; price?: number; mrp: number; pack: number; strip_size: number; qty: number; cost?: number; returned: number }
interface Full extends Row { lines: PLine[]; files: Kept[]; warnings: { bn: string; en: string }[]; discount?: number }

export function Invoices() {
  const [find, setFind] = useState(query('q') ?? '')
  const q = useLater(find.trim())
  const of = useLoad<{ purchases: Row[] }>('purchases', { q })
  const [open, setOpen] = useState<number | null>(Number(query('id')) || null)
  return (
    <div className="page">
      <Head title={t('কেনার চালান', 'Purchase invoices')}><Filter value={find} onChange={setFind} label={t('চালান, কোম্পানি, ওষুধ বা ব্যাচ', 'Invoice, company, medicine or batch')} />{may('buy') && <Btn main onClick={() => go('buy/take')}>{t('নতুন চালান', 'New invoice')}</Btn>}</Head>
      <Show of={of}>{(d) => (!d.purchases.length ? <Empty title={q ? t('এই খোঁজে কোনো চালান নেই', 'No invoice matches') : t('এখনো কোনো চালান তোলা হয়নি', 'No invoice yet')}><p>{t('ওষুধের নাম বা ব্যাচ নম্বর দিয়েও চালান খুঁজে পাওয়া যায়।', 'An invoice is also found by medicine or batch.')}</p></Empty>
        : <Table head={[t('চালান', 'Invoice'), t('কোম্পানি', 'Company'), t('তারিখ', 'Date'), t('দেওয়ার দিন', 'Due'), ...(may('cost') ? [{ n: t('মোট', 'Total') }, { n: t('বাকি', 'Left') }] : [])]}>{d.purchases.map((p) => { const left = (p.total ?? 0) - p.returned - (p.paid ?? 0); return <Go key={p.id} onOpen={() => setOpen(p.id)}><td className="drug strong">{p.invoice_no}</td><td>{p.supplier}</td><td>{date(p.invoice_on)}</td><td>{left > 0 ? date(p.due_on) : ''}</td>{p.total !== undefined && <><td className="num">{taka(p.total)}</td><td className="num">{left > 0 ? taka(left) : ''}</td></>}</Go> })}</Table>)}</Show>
      {open && <One id={open} onClose={() => { setOpen(null); of.again() }} />}
    </div>
  )
}

function One({ id, onClose }: { id: number; onClose: () => void }) {
  const of = useLoad<Full>(`purchases/${id}`)
  const [back, setBack] = useState<PLine | null>(null)
  const x = of.data
  return (
    <Dialog title={x ? <><span className="drug">{x.invoice_no}</span> {x.supplier}</> : ''} wide onClose={onClose}>
      <Show of={of} rows={5}>{(x) => <><p>{date(x.invoice_on)}{x.total !== undefined && <>, {t('মোট', 'total')} <b>{taka(x.total)}</b>{!!x.discount && <span className="soft"> ({t('ছাড়', 'discount')} {taka(x.discount)})</span>}</>}</p>
        <Files subject="purchase" id={x.id} files={x.files} again={of.again} label={t('চালানের ছবি বা PDF রাখুন', 'Keep a picture or PDF of it')} />
        <Table head={[t('ওষুধ', 'Medicine'), t('ব্যাচ', 'Batch'), { n: t('এসেছে', 'Came') }, { n: t('ফ্রি', 'Free') }, ...(x.total !== undefined ? [{ n: t('পড়েছে', 'Cost') }] : []), { n: 'MRP' }, '']}>{x.lines.map((l) => <tr key={l.id}><td><Drug p={l} /></td><td><span className="drug">{l.batch_no}</span> <span className="small soft">{mmyy(l.exp)}</span></td><td className="num">{showQty(l.qty, l.strip_size, l.form)}{l.returned > 0 && <div className="small amber">{t('ফেরত', 'returned')} {showQty(l.returned, l.strip_size, l.form)}</div>}</td><td className="num">{l.free ? n(l.free * l.per_pack) : ''}</td>{l.cost !== undefined && <td className="num">{taka(l.cost)}</td>}<td className="num">{taka(l.mrp)}</td><td className="num">{may('buy') && l.qty > l.returned && <Btn small bare onClick={() => setBack(l)}>{t('ফেরত দিন', 'Return')}</Btn>}</td></tr>)}</Table>
        {x.warnings.length > 0 && <details><summary>{t('তোলার সময় যা দেখানো হয়েছিল', 'What was shown when taking it in')}</summary>{x.warnings.map((w, i) => <div key={i} className="small">{t(w.bn, w.en)}</div>)}</details>}</>}</Show>
      {back && <Back l={back} onClose={() => setBack(null)} onDone={() => { setBack(null); of.again() }} />}
    </Dialog>
  )
}

function Back({ l, onClose, onDone }: { l: PLine; onClose: () => void; onDone: () => void }) {
  const [qty, setQty] = useState('')
  const [reason, setReason] = useState('')
  const work = useWork()
  const pieces = parseQty(qty, l.strip_size, l.per_pack)?.qty ?? 0
  return (
    <Dialog title={<>{t('কোম্পানিকে ফেরত', 'Return to the company')}: <Drug p={l} /></>} onClose={onClose} onSubmit={() => work.run(async () => { const a = await post<{ amount: number }>('purchases/back', { line: l.id, qty: pieces, reason }); say(t(`ফেরত লেখা হলো, দেনা থেকে ${taka(a.amount)} কমল।`, `Returned; ${taka(a.amount)} less is owed.`)); onDone() })} foot={<Btn main type="submit" disabled={!pieces || !reason.trim() || work.busy}>{t('ফেরত লিখুন', 'Write the return')}</Btn>}>
      <p className="small soft">{t('মেয়াদের কারণে ফেরত হলে "মেয়াদের তাক" থেকে দাবি বানান।', 'For expiry, make a claim from the expiry shelves instead.')}</p>
      <Field label={t('কত', 'How many')} hint={pieces ? showQty(pieces, l.strip_size, l.form) : undefined}><Text value={qty} onChange={setQty} autoFocus /></Field><Field label={t('কারণ', 'Reason')}><Text value={reason} onChange={setReason} placeholder={t('ভাঙা, ভুল মাল, বেশি এসেছে', 'Broken, wrong, too many')} /></Field><Problem error={work.error} />
    </Dialog>
  )
}

// ---------------------------------------------------------------------- F062

interface Priced { id: number; name: string; strength: string | null; form: string; strip_size: number; mrp: number; batches: { batch_no: string; exp: string | null; mrp: number; pack: number; qty: number }[] }
export function Prices() {
  const of = useLoad<{ news: { bn: string; en: string; mrp: number; source: string | null; starts_at: string; medicine_id: number }[]; products: Priced[]; companies: string[] }>('stock/prices')
  const [company, setCompany] = useState('')
  const [bp, setBp] = useState<number | null>(null)
  const [way, setWay] = useState<1 | -1>(1)
  const [seen, setSeen] = useState<{ id: number; name: string; strength: string | null; old: number; new: number }[] | null>(null)
  const work = useWork()
  const run = (write: boolean) => work.run(async () => { const a = await post('stock/reprice', { company, bp: (bp ?? 0) * way, write }); if (write) { setSeen(null); setBp(null); say(t(`${n(a.products.length)}টির দাম বদলানো হলো।`, `${a.products.length} prices changed.`)); of.again() } else setSeen(a.products) })
  return (
    <div className="page">
      <Head title={t('দাম বদল', 'Price changes')} note={t('পুরোনো ব্যাচ তার গায়ের দামেই বিক্রি হয়।', 'An old batch is sold at the price printed on it.')} />
      <Show of={of}>{(d) => <div className="two"><div className="col">
        <section><h2 style={{ marginBottom: 10 }}>{t('একই ওষুধ, দুই দাম', 'One medicine, two prices')}</h2>
          {!d.products.length ? <Empty title={t('সব ব্যাচের দাম এক', 'All batches have one price')}><p>{t('নতুন চালানে MRP আলাদা এলে কোন ব্যাচ কোন দামে আছে, এখানে দেখা যাবে।', 'When a new invoice brings another MRP, the batches are shown here side by side.')}</p></Empty> : <Table head={[t('ওষুধ', 'Medicine'), { n: t('এখনকার MRP', 'MRP now') }, t('হাতে থাকা ব্যাচ', 'Batches in stock')]}>{d.products.map((p) => <Go key={p.id} onOpen={() => go(`stock/list?id=${p.id}`)}><td><Drug p={p} /></td><td className="num strong">{taka(p.mrp)}</td><td>{p.batches.map((b) => <div key={b.batch_no} className="small"><span className="drug">{b.batch_no}</span> <span className="soft">{mmyy(b.exp)}</span> <b className={b.mrp * p.strip_size !== p.mrp * b.pack ? 'amber' : ''}>{taka(b.mrp)}</b>, {showQty(b.qty, p.strip_size, p.form)}</div>)}</td></Go>)}</Table>}</section>
        {d.news.length > 0 && <section><h2 style={{ marginBottom: 10 }}>{t('দাম বদলের খবর', 'News of prices')}</h2>{d.news.map((x, i) => <div key={i} className="sheet pad" style={{ marginBottom: 8 }}>{t(x.bn, x.en)}<div className="small soft">{date(x.starts_at.slice(0, 10))}{x.source && `, ${t('সূত্র', 'source')}: ${x.source}`}</div></div>)}</section>}
      </div>
      {may('approve') && <aside className="sheet pad col"><h2>{t('কোম্পানি ধরে দাম বদলান', 'Change prices of a company')}</h2><p className="small soft">{t('শুধু এরপর যা আসবে তার দাম। আগে ফল দেখুন, তারপর বদলান।', 'Only for what comes from now on. See the result first.')}</p>
        <Field label={t('কোম্পানি', 'Company')}><Choose value={company} onChange={(c) => { setCompany(c); setSeen(null) }} of={[['', t('বাছুন', 'Choose')], ...d.companies.map((c) => [c, c] as [string, string])]} /></Field>
        <div className="row"><Choose aria-label={t('বাড়ল না কমল', 'Up or down')} value={way} onChange={(w) => { setWay(w as 1 | -1); setSeen(null) }} of={[[1, t('বাড়ল', 'Up by')], [-1, t('কমল', 'Down by')]]} /><span style={{ width: 80 }}><Percent value={bp} onChange={(v) => { setBp(v); setSeen(null) }} aria-label={t('কত শতাংশ', 'Percent')} /></span>%</div>
        <Btn disabled={!company || !bp || work.busy} onClick={() => run(false)}>{t('ফল দেখুন', 'See the result')}</Btn>
        {seen && <><div style={{ maxHeight: 300, overflow: 'auto' }}>{seen.map((p) => <div key={p.id} className="row small"><span className="grow drug cut">{p.name} {p.strength}</span><span className="soft">{taka(p.old)}</span><b>{taka(p.new)}</b></div>)}</div>
          <Btn main disabled={!seen.length || work.busy} onClick={async () => { if (await ask({ title: t(`${n(seen.length)}টি ওষুধের দাম বদলাবেন?`, `Change ${seen.length} prices?`), yes: t('বদলান', 'Change them') })) await run(true) }}>{t(`${n(seen.length)}টির দাম বদলান`, `Change ${seen.length} prices`)}</Btn></>}
        <Problem error={work.error} /></aside>}</div>}</Show>
    </div>
  )
}

// ---------------------------------------------------------------------- F072

interface Offer { name: string; packs: number | null; free: number | null; per: number | null; price: string; bp: number | null }
interface Judged { name: string; total: number; qty: number; per_piece: number; profit: number | null; days: number | null }
export function Offers() {
  const [p, setP] = useState<Product | null>(null)
  const [list, setList] = useState<Offer[]>([])
  const [out, setOut] = useState<Judged[] | null>(null)
  const work = useWork()
  const one = (i: number, x: Partial<Offer>) => { setList(list.map((o, k) => (k === i ? { ...o, ...x } : o))); setOut(null) }
  const add = (q = p) => setList((l) => [...l, { name: '', packs: null, free: null, per: q?.box_size ?? 1, price: '', bp: null }])
  const ready = list.filter((o) => o.packs && o.price)
  const most = Math.max(1, ...(out ?? []).map((o) => o.per_piece))
  return (
    <div className="page">
      <Head title={t('ফ্রি ও বোনাস মেলান', 'Compare offers')} note={t('"১০-এ ১ ফ্রি" ধরে পিসপ্রতি আসল দাম', 'The real price of a piece, free goods counted')} />
      <div className="sheet pad col">
        <Field label={t('কোন ওষুধ', 'Which medicine')}><FindProduct value={p} autoFocus onPick={(x) => { setP(x); setOut(null); if (!list.length) { add(x); add(x) } }} /></Field>
        {p && list.map((o, i) => <div key={i} className="row wrap" style={{ alignItems: 'end' }}><Field label={t('কার অফার', 'Whose offer')}><Text value={o.name} onChange={(name) => one(i, { name })} placeholder={t(`অফার ${n(i + 1)}`, `Offer ${i + 1}`)} /></Field>{([['packs', t('কয় প্যাক', 'Packs')], ['free', t('ফ্রি প্যাক', 'Free packs')], ['per', t('প্যাকে কয়টি', 'In a pack')]] as const).map(([k, name]) => <span key={k} style={{ width: 84 }}><Field label={name}><Whole value={o[k]} onChange={(v) => one(i, { [k]: v })} /></Field></span>)}<span style={{ width: 110 }}><Field label={t('প্যাকের দাম', 'Pack price')}><Text value={o.price} onChange={(price) => one(i, { price })} inputMode="decimal" /></Field></span><span style={{ width: 80 }}><Field label={t('ছাড় %', 'Off %')}><Percent value={o.bp} onChange={(bp) => one(i, { bp })} /></Field></span><button type="button" className="x" aria-label={t('সরান', 'Remove')} onClick={() => { setList(list.filter((_, k) => k !== i)); setOut(null) }}>×</button></div>)}
        {p && <div className="row"><Btn onClick={() => add()}>{t('আরেকটি অফার', 'Another offer')}</Btn><Btn main disabled={!ready.length || work.busy} onClick={() => work.run(async () => setOut((await post('offers', { product_id: p.id, offers: ready.map((o, i) => ({ name: o.name || t(`অফার ${n(i + 1)}`, `Offer ${i + 1}`), packs: o.packs, free: o.free ?? 0, per_pack: o.per ?? 1, price: toPoisha(o.price) ?? 0, discount_bp: o.bp ?? 0 })) })).offers))}>{t('মেলান', 'Compare')}</Btn></div>}
        <Problem error={work.error} />
      </div>
      {out && p && <div style={{ marginTop: 14 }}><Table head={[t('অফার', 'Offer'), t('পিসপ্রতি আসল দাম', 'Real price of a piece'), { n: t('মোট পাবেন', 'You get') }, { n: t('মোট দেবেন', 'You pay') }, { n: t('সব বিক্রিতে লাভ', 'Profit when sold') }, { n: t('কত দিন চলবে', 'Lasts') }]}>{out.map((o, i) => <tr key={i}><td className={i === 0 ? 'strong' : ''}>{o.name}{i === 0 && out.length > 1 && <div className="small">{t('সবচেয়ে সস্তা', 'the cheapest')}</div>}</td><td><span className="row"><i aria-hidden style={{ display: 'block', height: 12, width: `${(o.per_piece / most) * 160}px`, background: 'var(--foil-dark)' }} /><b>{taka(o.per_piece)}</b></span></td><td className="num">{showQty(o.qty, p.strip_size, p.form)}</td><td className="num">{taka(o.total)}</td><td className="num">{o.profit === null ? '–' : `${taka(o.profit)}${o.total ? ` (${percent(Math.round((o.profit / (o.total + o.profit)) * 10000))})` : ''}`}</td><td className={`num ${(o.days ?? 0) > 180 ? 'amber' : ''}`}>{o.days === null ? t('বিক্রির তথ্য নেই', 'no sales yet') : t(`${n(o.days)} দিন`, `${o.days} days`)}{(o.days ?? 0) > 180 && <div className="small">{t('ছয় মাসের বেশি, টাকা আটকে থাকবে', 'over six months, money is tied up')}</div>}</td></tr>)}</Table></div>}
    </div>
  )
}
