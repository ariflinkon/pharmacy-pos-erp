import { useState } from 'react'
import { post } from '../../lib/api'
import { products } from '../../lib/data'
import { date, digitsOf, mmyy, n, showQty, t, taka, time } from '../../lib/lang'
import { go, query } from '../../lib/route'
import { may, useSession } from '../../lib/session'
import type { Product } from '../../lib/types'
import { parseQty } from '../../domain/calc'
import { Drug } from '../../ui/Drug'
import { ask, Btn, Check, Choose, Dialog, Empty, Field, Go, Head, Problem, say, Show, Table, Text, useLoad, useWork } from '../../ui/kit'
import { FindProduct } from '../../ui/more'
import { placeName } from './words'

// ---------------------------------------------------------------------- F066, F100: between branches

interface T { id: number; no: string; state: string; from_branch: number; to_branch: number; from: string; to: string; note: string | null; created_at: string }
interface TLine { id: number; name: string; strength: string | null; form: string; strip_size: number; box_size: number; batch_no: string | null; exp: string | null; asked: number; sent: number; got: number | null }
const tstate = (x: string) => ({ asked: t('চেয়েছে', 'asked'), approved: t('রাজি, পাঠানো বাকি', 'agreed, not sent'), sent: t('পথে', 'on the way'), got: t('পৌঁছেছে', 'arrived'), refused: t('দেওয়া হয়নি', 'refused') })[x] ?? x

export function Transfers() {
  const of = useLoad<{ here: number; transfers: T[] }>('transfers')
  const [open, setOpen] = useState<number | null>(null)
  const [asking, setAsking] = useState(false)
  const mine = (x: T, here: number) => (x.state === 'sent' ? x.to_branch === here : ['asked', 'approved'].includes(x.state) && x.from_branch === here)
  return (
    <div className="page">
      <Head title={t('শাখায় পাঠানো', 'Between branches')}><Btn main onClick={() => setAsking(true)}>{t('অন্য শাখা থেকে চান বা পাঠান', 'Ask for or send medicine')}</Btn></Head>
      <Show of={of}>{(d) => (!d.transfers.length ? <Empty title={t('শাখার মধ্যে এখনো কিছু যায়নি', 'Nothing has moved between branches yet')}><p>{t('এক শাখায় শেষ হলে অন্য শাখা থেকে চেয়ে নিন। মেয়াদ কাছে এলে যে শাখায় বেশি চলে, সেখানে পাঠান।', 'When one branch runs out, ask another. Send what expires soon to where it sells.')}</p></Empty> : (
        <Table head={[t('নম্বর', 'No'), t('কোথা থেকে', 'From'), t('কোথায়', 'To'), t('কবে', 'When'), t('অবস্থা', 'State')]}>{d.transfers.map((x) => <Go key={x.id} onOpen={() => setOpen(x.id)}><td className={`mark drug ${mine(x, d.here) ? 'm-amber' : ''}`}>{x.no}</td><td>{x.from}</td><td>{x.to}</td><td className="small">{time(x.created_at)}</td><td className={mine(x, d.here) ? 'strong' : ''}>{tstate(x.state)}{mine(x, d.here) && <span className="small amber">{' '}{t('আপনার কাজ', 'your turn')}</span>}</td></Go>)}</Table>
      ))}</Show>
      {open && <OneTransfer id={open} onClose={() => { setOpen(null); of.again() }} />}
      {asking && <NewTransfer onClose={() => setAsking(false)} onDone={() => { setAsking(false); of.again() }} />}
    </div>
  )
}

function OneTransfer({ id, onClose }: { id: number; onClose: () => void }) {
  const of = useLoad<T & { lines: TLine[] }>(`transfers/${id}`)
  const here = useSession((s) => s.me!.branch.id)
  const [typed, setTyped] = useState<Record<number, string>>({})
  const [note, setNote] = useState('')
  const work = useWork()
  const x = of.data
  const step = (to: string, x: { lines: TLine[] }) => work.run(async () => {
    const figures = Object.fromEntries(x.lines.map((l) => [l.id, typed[l.id] === undefined ? (to === 'got' ? l.sent : l.asked) : /^[0০]*$/.test(typed[l.id]) ? 0 : (parseQty(typed[l.id], l.strip_size, l.box_size)?.qty ?? 0)]))
    of.set(await post(`transfers/${id}`, { to, figures, note }))
    say(tstate(to))
  })
  const write = x && ((x.state === 'approved' && x.from_branch === here) || (x.state === 'sent' && x.to_branch === here))
  return (
    <Dialog title={x ? <><span className="drug">{x.no}</span> {x.from} {t('থেকে', 'to')} {x.to}</> : ''} wide onClose={onClose} foot={x && may('stock') && <>
      {x.from_branch === here && ['asked', 'approved'].includes(x.state) && <Btn stop onClick={() => step('refused', x)}>{t('দেওয়া যাবে না', 'Refuse')}</Btn>}
      {x.state === 'asked' && x.from_branch === here && <Btn main onClick={() => step('approved', x)}>{t('দেব', 'Agree')}</Btn>}
      {x.state === 'approved' && x.from_branch === here && <Btn main onClick={() => step('sent', x)}>{t('মাল পাঠানো হলো', 'The goods are sent')}</Btn>}
      {x.state === 'sent' && x.to_branch === here && <Btn main onClick={() => step('got', x)}>{t('মাল বুঝে নিলাম', 'The goods have arrived')}</Btn>}</>}>
      <Show of={of} rows={3}>{(x) => <><p>{tstate(x.state)}{x.note && <span className="soft">. {x.note}</span>}</p>
        <Table head={[t('ওষুধ', 'Medicine'), t('ব্যাচ', 'Batch'), { n: t('চেয়েছে', 'Asked') }, { n: t('গেছে', 'Sent') }, { n: t('পৌঁছেছে', 'Arrived') }]}>{x.lines.map((l) => <tr key={l.id}><td><Drug p={l} /></td><td className="drug">{l.batch_no} {l.exp && mmyy(l.exp)}</td><td className="num">{showQty(l.asked, l.strip_size, l.form)}</td>
          <td className="num">{x.state === 'approved' && write ? <Text value={typed[l.id] ?? String(l.asked)} onChange={(v) => setTyped({ ...typed, [l.id]: v })} style={{ width: 90, textAlign: 'right' }} aria-label={t('কত পাঠাচ্ছেন', 'How many are sent')} /> : l.sent ? showQty(l.sent, l.strip_size, l.form) : ''}</td>
          <td className="num">{x.state === 'sent' && write ? <Text value={typed[l.id] ?? String(l.sent)} onChange={(v) => setTyped({ ...typed, [l.id]: v })} style={{ width: 90, textAlign: 'right' }} aria-label={t('কত পেলেন', 'How many came')} /> : l.got === null ? '' : <span className={l.got < l.sent ? 'amber' : ''}>{showQty(l.got, l.strip_size, l.form)}</span>}</td></tr>)}</Table>
        {write && <Field label={t('মন্তব্য (কম হলে কারণ লিখুন)', 'Note (write why, if fewer came)')}><Text value={note} onChange={setNote} /></Field>}
        <Problem error={work.error} /></>}</Show>
    </Dialog>
  )
}

function NewTransfer({ onClose, onDone }: { onClose: () => void; onDone: () => void }) {
  const me = useSession((s) => s.me!)
  const others = me.branches.filter((b) => b.id !== me.branch.id)
  const [send, setSend] = useState(false)
  const [other, setOther] = useState(others[0]?.id ?? 0)
  const [lines, setLines] = useState<{ p: Product; qty: string }[]>([])
  const work = useWork()
  const ready = lines.map((l) => ({ product_id: l.p.id, qty: parseQty(l.qty, l.p.strip_size, l.p.box_size)?.qty ?? 0 })).filter((l) => l.qty)
  return (
    <Dialog title={send ? t('অন্য শাখায় পাঠান', 'Send to a branch') : t('অন্য শাখা থেকে চান', 'Ask another branch')} wide onClose={onClose} onSubmit={() => work.run(async () => { await post('transfers', { from_branch: send ? me.branch.id : other, to_branch: send ? other : me.branch.id, lines: ready, send }); say(send ? t('পাঠানো হলো। ওই শাখা বুঝে নিলে মজুদে উঠবে।', 'Sent. It goes into stock there when it arrives.') : t('চাওয়া হলো।', 'Asked.')); onDone() })} foot={<Btn main type="submit" disabled={!ready.length || work.busy}>{send ? t('পাঠান', 'Send') : t('চান', 'Ask')}</Btn>}>
      <div className="row wrap">{may('stock') && <Check on={send} onChange={setSend}>{t('আমি পাঠাচ্ছি', 'I am sending')}</Check>}<Field label={t('কোন শাখা', 'Which branch')}><Choose value={other} onChange={setOther} of={others.map((b) => [b.id, b.name] as [number, string])} /></Field></div>
      <FindProduct autoFocus onPick={(p) => setLines((l) => (l.some((x) => x.p.id === p.id) ? l : [...l, { p, qty: p.strip_size > 1 ? '1p' : '1' }]))} />
      {lines.map((l, i) => <div key={l.p.id} className="row"><span className="grow"><Drug p={l.p} /></span><Text value={l.qty} onChange={(qty) => setLines(lines.map((x, k) => (k === i ? { ...x, qty } : x)))} style={{ width: 100, textAlign: 'right' }} aria-label={t('পরিমাণ', 'Quantity')} /><button type="button" className="x" aria-label={t('সরান', 'Remove')} onClick={() => setLines(lines.filter((_, k) => k !== i))}>×</button></div>)}
      <Problem error={work.error} />
    </Dialog>
  )
}

// ---------------------------------------------------------------------- F063, F064: fridge, room, power

interface Cold { places: { id: number; name: string }[]; limits: { min: number; max: number; room: number }; readings: { id: number; shelf_id: number | null; tenths: number; outside: number; source: string; decision: string | null; at: string; by: string | null; decided_by: string | null }[]; outages: { id: number; from_at: string; to_at: string | null; note: string | null; decision: string | null; by: string | null }[]; risk: { id: number; name: string; strength: string | null; form: string; strip_size: number; batch_no: string; exp: string | null; qty: number; value?: number }[] }
const deg = (tenths: number) => `${n((tenths / 10).toFixed(1))}°`

export function Fridge() {
  const of = useLoad<Cold>('cold')
  const [text, setText] = useState('')
  const [where, setWhere] = useState<number | null>(null)
  const [decide, setDecide] = useState<{ kind: 'temperature' | 'outage'; id: number } | null>(null)
  const [sensor, setSensor] = useState('')
  const work = useWork()
  const typed = digitsOf(text).trim()
  const tenths = /^-?\d{1,2}([.]\d)?$/.test(typed) ? Math.round(Number(typed) * 10) : null
  return (
    <div className="page">
      <Head title={t('ফ্রিজের খাতা', 'Fridge log')} note={of.data && t(`ফ্রিজ ${deg(of.data.limits.min)} থেকে ${deg(of.data.limits.max)}, ঘর ${deg(of.data.limits.room)}-এর নিচে`, `Fridge ${deg(of.data.limits.min)} to ${deg(of.data.limits.max)}, room below ${deg(of.data.limits.room)}`)} />
      <Show of={of}>{(d) => {
        const place = where ?? d.places[0]?.id ?? 0
        const off = d.outages.find((o) => !o.to_at)
        const undecided = [...d.readings.filter((r) => r.outside && !r.decision).map((r) => ({ kind: 'temperature' as const, id: r.id, text: `${deg(r.tenths)}, ${time(r.at)}` })), ...d.outages.filter((o) => o.to_at && !o.decision && Date.parse(o.to_at) - Date.parse(o.from_at) >= 3600000).map((o) => ({ kind: 'outage' as const, id: o.id, text: `${t('বিদ্যুৎ ছিল না', 'Power was off')} ${time(o.from_at)}` }))]
        return (
          <div className="col">
            {undecided.length > 0 && d.risk.length > 0 && <div className="warn"><b>{t('ফার্মাসিস্টের সিদ্ধান্ত দরকার', 'The pharmacist must decide')}</b>{undecided.slice(0, 4).map((u) => <div key={u.kind + u.id} className="row"><span className="grow">{u.text}</span>{may('rx.check') && <Btn small onClick={() => setDecide(u)}>{t('সিদ্ধান্ত লিখুন', 'Decide')}</Btn>}</div>)}</div>}
            <div className="two"><div>
              <form className="sheet pad row wrap" style={{ alignItems: 'end' }} onSubmit={(e) => { e.preventDefault(); void work.run(async () => { await post('cold', { shelf: place || null, tenths }); setText(''); of.again() }) }}>
                <Field label={t('কোথাকার', 'Where')}><Choose value={place} onChange={setWhere} of={[...d.places.map((p) => [p.id, p.name] as [number, string]), [0, t('ঘর', 'Room')]]} /></Field>
                <Field label={t('তাপমাত্রা (°সে.)', 'Temperature (°C)')}><Text value={text} onChange={setText} inputMode="decimal" style={{ width: 110, fontSize: 'var(--t18)' }} placeholder={n('4.5')} /></Field>
                <Btn main type="submit" disabled={tenths === null || work.busy}>{t('খাতায় তুলুন', 'Write it down')}</Btn>
                <span className="end">{off ? <Btn stop onClick={() => work.run(async () => { const a = await post('outages', { id: off.id }); say(t(`বিদ্যুৎ ${n(a.minutes)} মিনিট ছিল না।`, `The power was off for ${a.minutes} minutes.`)); of.again() })}>{t('বিদ্যুৎ এসেছে', 'The power is back')}</Btn> : <Btn onClick={() => work.run(async () => { await post('outages', {}); of.again() })}>{t('বিদ্যুৎ গেছে', 'The power is off')}</Btn>}</span>
                <Problem error={work.error} />
              </form>
              {off && <p className="amber" style={{ marginTop: 8 }}>{t(`${time(off.from_at)} থেকে বিদ্যুৎ নেই। ফ্রিজের দরজা কম খুলুন।`, `No power since ${time(off.from_at)}. Keep the fridge shut.`)}</p>}
              {d.readings.length > 0 ? <><Trace d={d} place={place} /><Table head={[t('কখন', 'When'), t('কোথায়', 'Where'), { n: t('তাপমাত্রা', 'Temperature') }, t('কে', 'By'), t('সিদ্ধান্ত', 'Decision')]}>{d.readings.slice(0, 60).map((r) => <tr key={r.id}><td>{time(r.at)}</td><td>{d.places.find((p) => p.id === r.shelf_id)?.name ?? t('ঘর', 'Room')}</td><td className={`num ${r.outside ? 'red strong' : ''}`}>{deg(r.tenths)}</td><td>{r.by ?? t('সেন্সর', 'sensor')}</td><td className="small">{r.decision ? `${r.decision} (${r.decided_by})` : r.outside ? <span className="amber">{t('লেখা হয়নি', 'not written')}</span> : ''}</td></tr>)}</Table></>
                : <Empty title={t('এখনো কোনো মাপ লেখা হয়নি', 'No reading yet')}><p>{t('দিনে দুবার, সকালে ও রাতে থার্মোমিটার দেখে লিখুন।', 'Read the thermometer twice a day, in the morning and at night.')}</p></Empty>}
            </div>
            <aside className="sheet"><h2>{t('এখন ফ্রিজে যা আছে', 'In the fridge now')}</h2>{d.risk.length ? d.risk.map((b) => <div key={b.id} className="pad" style={{ borderBottom: '1px solid var(--line)' }}><Drug p={b} /><div className="small soft"><span className="drug">{b.batch_no}</span>, {mmyy(b.exp)}, {showQty(b.qty, b.strip_size, b.form)}{b.value !== undefined && `, ${taka(b.value)}`}</div></div>) : <p className="pad soft">{t('ঠান্ডায় রাখার কোনো ওষুধ মজুদে নেই।', 'No cold medicine in stock.')}</p>}</aside></div>
            {may('settings') && <div className="row wrap small"><Btn small onClick={async () => { if (await ask({ title: t('সেন্সর যুক্ত করবেন?', 'Connect a sensor?'), text: t('এই জায়গার আগের সেন্সর থাকলে তার ঠিকানা বন্ধ হবে।', 'If this place has a sensor already, its address stops working.'), yes: t('যুক্ত করুন', 'Connect') }) !== null) void work.run(async () => setSensor((await post<{ url: string }>('links', { kind: 'sensor', id: place })).url)) }}>{t('তাপমাত্রার সেন্সর যুক্ত করুন', 'Connect a temperature sensor')}</Btn><span className="soft">{t('সেন্সর না থাকলে হাতে লিখলেই চলে।', 'Without one, writing by hand is enough.')}</span></div>}
            {sensor && <Dialog title={t('সেন্সরের ঠিকানা', 'Address for the sensor')} onClose={() => setSensor('')}><p>{t('সেন্সর এই ঠিকানায় POST করে temp=4.5 পাঠাবে। ঠিকানাটি একবারই দেখানো হয়, গোপন রাখুন।', 'The sensor sends temp=4.5 with POST to this address. It is shown once. Keep it private.')}</p><Text value={`${sensor}/t`} onChange={() => undefined} aria-label={t('ঠিকানা', 'Address')} /></Dialog>}
            {decide && <Decide what={decide} risk={d.risk} onClose={() => setDecide(null)} onDone={() => { setDecide(null); of.again() }} />}
          </div>
        )
      }}</Show>
    </div>
  )
}

/** The month as one line, with the band where it has to stay. */
function Trace({ d, place }: { d: Cold; place: number }) {
  const rows = d.readings.filter((r) => (r.shelf_id ?? 0) === place).slice().reverse()
  if (rows.length < 3) return null
  const [lo, hi] = place ? [d.limits.min, d.limits.max] : [150, d.limits.room]
  const bottom = Math.min(lo - 20, ...rows.map((r) => r.tenths))
  const top = Math.max(hi + 20, ...rows.map((r) => r.tenths))
  const t0 = Date.parse(rows[0].at)
  const t1 = Math.max(t0 + 1, Date.parse(rows.at(-1)!.at))
  const x = (at: string) => 44 + ((Date.parse(at) - t0) / (t1 - t0)) * 740
  const y = (v: number) => 8 + ((top - v) / (top - bottom)) * 120
  return (
    <figure className="sheet pad" style={{ margin: '12px 0' }}><svg viewBox="0 0 800 140" width="100%" role="img" aria-label={t(`${n(rows.length)}টি মাপ, ${deg(Math.min(...rows.map((r) => r.tenths)))} থেকে ${deg(Math.max(...rows.map((r) => r.tenths)))}`, `${rows.length} readings`)}>
      <rect x={44} width={740} y={y(hi)} height={y(lo) - y(hi)} fill="var(--cold-wash)" />
      {[lo, hi].map((v) => <g key={v}><line x1={44} x2={784} y1={y(v)} y2={y(v)} stroke="var(--cold)" strokeDasharray="3 4" /><text x={38} y={y(v) + 4} textAnchor="end" fontSize={13} fill="var(--soft)">{deg(v)}</text></g>)}
      <polyline fill="none" stroke="var(--ink)" strokeWidth={2} points={rows.map((r) => `${x(r.at)},${y(r.tenths)}`).join(' ')} />
      {rows.filter((r) => r.outside).map((r) => <circle key={r.id} cx={x(r.at)} cy={y(r.tenths)} r={5} fill="var(--rx)"><title>{`${deg(r.tenths)}, ${time(r.at)}`}</title></circle>)}
    </svg></figure>
  )
}

function Decide({ what, risk, onClose, onDone }: { what: { kind: string; id: number }; risk: Cold['risk']; onClose: () => void; onDone: () => void }) {
  const [text, setText] = useState('')
  const [hold, setHold] = useState<number[]>([])
  const work = useWork()
  return (
    <Dialog title={t('ঠান্ডার ওষুধ নিয়ে সিদ্ধান্ত', 'Deciding about cold medicine')} onClose={onClose} onSubmit={() => work.run(async () => { await post('cold/decision', { ...what, decision: text, hold }); onDone() })} foot={<Btn main type="submit" disabled={!text.trim() || work.busy}>{t('লিখে রাখুন', 'Write it down')}</Btn>}>
      <p>{t('কোম্পানির নির্দেশ দেখে ঠিক করুন কোন ব্যাচ আর বিক্রি হবে না।', "Decide from the company's instructions which batches may not be sold.")}</p>
      {risk.map((b) => <Check key={b.id} on={hold.includes(b.id)} onChange={(v) => setHold(v ? [...hold, b.id] : hold.filter((x) => x !== b.id))}><Drug p={b} /> <span className="small drug soft">{b.batch_no}</span> {t('আলাদা রাখুন', 'keep apart')}</Check>)}
      <Field label={t('সিদ্ধান্ত ও কারণ', 'The decision and why')}><Text value={text} onChange={setText} autoFocus /></Field>
      <Problem error={work.error} />
    </Dialog>
  )
}

// ---------------------------------------------------------------------- F065

interface Recalled { id: number; product: { name: string; strength: string | null; form: string; strip_size: number }; batch_no: string; reason: string; source: string | null; at: string; left: { branch: string; place: string; qty: number }[]; sold: { bill_id: number; memo_no: string; day: string; qty: number; name: string | null; phone: string | null; branch: string }[]; sold_qty: number; left_qty: number }

export function Recalls() {
  const of = useLoad<{ recalls: { id: number; name: string; strength: string | null; batch_no: string; reason: string; at: string }[] }>('recalls')
  const [open, setOpen] = useState<Recalled | null>(null)
  const [making, setMaking] = useState(false)
  const see = async (id: number) => setOpen(await (await import('../../lib/api')).get(`recalls/${id}`))
  return (
    <div className="page">
      <Head title={t('প্রত্যাহার', 'Recalls')} note={t('প্রত্যাহার করা ব্যাচ সব শাখায় সঙ্গে সঙ্গে বিক্রি বন্ধ হয়।', 'A recalled batch stops at once in every branch.')}>{may('stock') && <Btn stop onClick={() => setMaking(true)}>{t('ব্যাচ প্রত্যাহার করুন', 'Recall a batch')}</Btn>}</Head>
      <Show of={of}>{(d) => (!d.recalls.length ? <Empty title={t('কোনো ব্যাচ প্রত্যাহার করা হয়নি', 'No batch has been recalled')}><p>{t('কোম্পানি বা ঔষধ প্রশাসনের চিঠি এলে ব্যাচ নম্বর দিয়ে বন্ধ করুন। কার কাছে বিক্রি হয়েছে, তালিকা পাবেন।', 'When a letter comes from the company or the administration, stop the batch by its number and see who bought it.')}</p></Empty>
        : <Table head={[t('ওষুধ', 'Medicine'), t('ব্যাচ', 'Batch'), t('কারণ', 'Reason'), t('কবে', 'When')]}>{d.recalls.map((r) => <Go key={r.id} onOpen={() => may('stock') && see(r.id)}><td className="mark m-red"><Drug p={r} /></td><td className="drug">{r.batch_no}</td><td>{r.reason}</td><td className="small">{time(r.at)}</td></Go>)}</Table>)}</Show>
      {making && <NewRecall onClose={() => setMaking(false)} onDone={(r) => { setMaking(false); setOpen(r); of.again() }} />}
      {open && <Dialog title={<><Drug p={open.product} /> <span className="drug soft">{open.batch_no}</span></>} wide onClose={() => setOpen(null)}>
        <p>{open.reason}{open.source && <span className="soft">. {t('সূত্র', 'Source')}: {open.source}</span>}</p>
        <div className="half"><div><h3>{t('এখনো দোকানে', 'Still in the shop')}: {showQty(open.left_qty, open.product.strip_size, open.product.form)}</h3>{open.left.map((l, i) => <div key={i}>{l.branch}, {placeName(l.place)}: {showQty(l.qty, open.product.strip_size, open.product.form)}</div>)}</div><div><h3>{t('বিক্রি হয়েছে', 'Sold')}: {showQty(open.sold_qty, open.product.strip_size, open.product.form)}</h3><p className="small soft">{t('ক্রেতাদের ফোন করে ফেরত আনতে বলুন।', 'Phone the customers and ask them to bring it back.')}</p></div></div>
        {open.sold.length > 0 && <Table head={[t('মেমো', 'Memo'), t('তারিখ', 'Date'), t('ক্রেতা', 'Customer'), t('ফোন', 'Phone'), { n: t('পরিমাণ', 'Quantity') }]}>{open.sold.map((s, i) => <Go key={i} onOpen={() => go(`counter/bills?id=${s.bill_id}`)}><td className="drug">{s.memo_no}</td><td>{date(s.day)}</td><td>{s.name ?? <span className="soft">{t('নাম নেই', 'no name')}</span>}</td><td>{s.phone ? <a href={`tel:${s.phone}`}>{n(s.phone)}</a> : ''}</td><td className="num">{showQty(s.qty, open.product.strip_size, open.product.form)}</td></Go>)}</Table>}
      </Dialog>}
    </div>
  )
}

function NewRecall({ onClose, onDone }: { onClose: () => void; onDone: (r: Recalled) => void }) {
  const [p, setP] = useState<Product | null>(products.get(Number(query('product'))) ?? null)
  const [batch, setBatch] = useState('')
  const [reason, setReason] = useState('')
  const [source, setSource] = useState('')
  const work = useWork()
  const save = async () => { if (await ask({ title: t(`${p!.name}, ব্যাচ ${batch} প্রত্যাহার করবেন?`, `Recall ${p!.name}, batch ${batch}?`), text: t('সব শাখায় এই ব্যাচের বিক্রি বন্ধ হবে। এটি আর চালু করা যায় না।', 'This batch stops in every branch. It cannot be put back on sale.'), yes: t('প্রত্যাহার করুন', 'Recall it'), stop: true })) await work.run(async () => onDone(await post('recalls', { product_id: p!.id, batch_no: batch, reason, source }))) }
  return (
    <Dialog title={t('ব্যাচ প্রত্যাহার', 'Recall a batch')} onClose={onClose} onSubmit={save} foot={<Btn stop type="submit" disabled={!p || !batch.trim() || !reason.trim() || work.busy}>{t('প্রত্যাহার করুন', 'Recall')}</Btn>}>
      <Field label={t('ওষুধ', 'Medicine')}><FindProduct value={p} onPick={setP} autoFocus /></Field><Field label={t('ব্যাচ নম্বর', 'Batch number')}><Text value={batch} onChange={setBatch} style={{ fontFamily: 'var(--drug)' }} /></Field><Field label={t('কারণ', 'Reason')}><Text value={reason} onChange={setReason} /></Field><Field label={t('সূত্র (চিঠি বা বিজ্ঞপ্তি)', 'Source (letter or notice)')}><Text value={source} onChange={setSource} /></Field>
      <Problem error={work.error} />
    </Dialog>
  )
}

// ---------------------------------------------------------------------- F057

export function Slow() {
  const [days, setDays] = useState(60)
  const of = useLoad<{ by_cost: boolean; products: { id: number; name: string; strength: string | null; form: string; strip_size: number; company: string | null; qty: number; value: number; still: number; sold_before: boolean; lasts: number | null }[] }>('stock/slow', { days })
  const total = (of.data?.products ?? []).reduce((s, p) => s + p.value, 0)
  return (
    <div className="page">
      <Head title={t('পড়ে থাকা মাল', 'Slow stock')} note={of.data && (of.data.by_cost ? t(`আটকে আছে ${taka(total)} (কেনা দামে)`, `${taka(total)} tied up, at cost`) : t(`আটকে আছে ${taka(total)} (MRP-তে)`, `${taka(total)} tied up, at MRP`))}>
        <Choose aria-label={t('কত দিন বিক্রি নেই', 'Not sold for')} value={days} onChange={setDays} of={[30, 60, 90, 180].map((d) => [d, t(`${n(d)} দিন বিক্রি নেই`, `Not sold for ${d} days`)] as [number, string])} /></Head>
      <Show of={of}>{(d) => (!d.products.length ? <Empty title={t('পড়ে থাকা মাল নেই', 'No slow stock')}><p>{t('যে মাল এই সময়ে বিক্রি হয়নি, বা যা ছয় মাসের বেশি চলবে, তা এখানে আসে।', 'What has not sold for this long, or would last more than six months, comes here.')}</p></Empty>
        : <Table head={[t('ওষুধ', 'Medicine'), t('কোম্পানি', 'Company'), { n: t('আছে', 'In stock') }, { n: t('শেষ বিক্রি', 'Last sale') }, { n: t('আরও চলবে', 'Will last') }, { n: t('টাকা', 'Money') }]}>{d.products.map((p) => <Go key={p.id} onOpen={() => go(`stock/list?id=${p.id}`)}><td><Drug p={p} /></td><td className="small">{p.company}</td><td className="num">{showQty(p.qty, p.strip_size, p.form)}</td><td className="num">{p.sold_before ? t(`${n(p.still)} দিন আগে`, `${p.still} days ago`) : t(`বিক্রি হয়নি, ${n(p.still)} দিন`, `never, ${p.still} days`)}</td><td className="num">{p.lasts === null ? '–' : t(`${n(p.lasts)} দিন`, `${p.lasts} days`)}</td><td className="num">{taka(p.value)}</td></Go>)}</Table>)}</Show>
    </div>
  )
}
