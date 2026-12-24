import { useEffect, useState } from 'react'
import { file as fetchFile } from '../../lib/api'
import { post } from '../../lib/api'
import { n, t, taka, time } from '../../lib/lang'
import { go } from '../../lib/route'
import { ask, Btn, Choose, Dialog, Empty, Field, Head, Money, Pick, Problem, sayError, Show, Text, useLoad, useWork } from '../../ui/kit'

interface D { id: number; state: string; next: string[]; name: string; phone: string; address: string; collect: number; cold: boolean; note: string | null; at: string; memo_no?: string; bill_id?: number; rider?: string | null; rider_id?: number | null }
interface Req { id: number; state: string; name: string; phone: string; address?: string; list?: string; file?: number; price: number | null; answer: string | null; at: string }
const LANE = (): [string, string][] => [['ordered', t('প্রস্তুত করতে হবে', 'To get ready')], ['ready', t('রাইডারের অপেক্ষায়', 'Waits for a rider')], ['rider', t('পথে', 'On the way')], ['arrived', t('পৌঁছেছে, টাকা জমা বাকি', 'Arrived, money to hand in')], ['back', t('ফেরত এসেছে', 'Came back')]]
const DO: Record<string, () => string> = { ready: () => t('প্রস্তুত', 'Ready'), arrived: () => t('পৌঁছেছে', 'Arrived'), settled: () => t('মিটে গেছে', 'Settled'), back: () => t('ফেরত', 'Came back') }

const step = async (d: D, to: string, again: () => void, rider?: number) => {
  let note: string | undefined
  if (to === 'back') { const why = await ask({ title: t('কেন ফেরত এলো?', 'Why did it come back?'), yes: t('লিখে রাখুন', 'Write it down'), reason: true }); if (!why) return; note = why }
  if (to === 'settled' && d.collect > 0 && !(await ask({ title: t(`রাইডার ${taka(d.collect)} জমা দিয়েছেন?`, `Did the rider hand in ${taka(d.collect)}?`), text: t('টাকা এই শিফটের ক্যাশে উঠবে, ক্রেতার বাকি কমবে।', 'It goes into the cash of this shift and off the dues of the customer.'), yes: t('হ্যাঁ, পেয়েছি', 'Yes, received') }))) return
  post(`deliveries/${d.id}/step`, { to, rider, note }).then(again, sayError)
}

/** F098. Only name, address and money: the rider never sees what is inside. */
export function Delivery() {
  const of = useLoad<{ deliveries: D[]; riders: { id: number; name: string }[]; requests: Req[] | null }>('deliveries')
  const [part, setPart] = useState<'go' | 'asked'>('go')
  const [open, setOpen] = useState<Req | null>(null)
  useEffect(() => { const i = setInterval(of.again, 20000); return () => clearInterval(i) }, [])
  const fresh = of.data?.requests?.filter((r) => ['new', 'accepted'].includes(r.state)).length ?? 0
  return (
    <div className="page">
      <Head title={t('ডেলিভারি', 'Delivery')}>{of.data?.requests && <Pick label={t('কী দেখবেন', 'What')} value={part} onChange={setPart} of={[['go', t('পাঠানো', 'Going out')], ['asked', t(`অনলাইনের অর্ডার ${fresh ? n(fresh) : ''}`, `Online orders ${fresh || ''}`)]]} />}</Head>
      <Show of={of}>{(d) => {
        if (part === 'asked') return !d.requests?.length ? <Empty title={t('কোনো অর্ডার আসেনি', 'No orders yet')} /> : <>{d.requests.map((r) => <div key={r.id} className={`sheet pad mark ${r.state === 'new' ? 'm-amber' : ''}`} style={{ marginBottom: 8 }}><div className="row wrap"><div className="grow"><b>{r.name}</b> <span className="soft">{n(r.phone)}, {time(r.at)}</span><div>{REQ(r)}</div></div>{r.state === 'accepted' ? <Btn main onClick={() => go('counter')}>{t('বিল করুন', 'Make the bill')}</Btn> : null}<Btn onClick={() => setOpen(r)}>{t('দেখুন', 'See')}</Btn></div></div>)}</>
        const live = d.deliveries.filter((x) => x.state !== 'settled')
        if (!live.length) return <Empty title={t('পাঠানোর কিছু নেই', 'Nothing to deliver')}><p>{t('আগের বিল খুলে "বাসায় পাঠান" চাপুন।', 'Open a past bill and press "Deliver".')}</p><Btn onClick={() => go('counter/bills')}>{t('আগের বিল', 'Past bills')}</Btn></Empty>
        return <div className="lanes">{LANE().map(([key, title]) => { const rows = live.filter((x) => x.state === key); return <section key={key} className={rows.length ? '' : 'none'}><h2>{title} <span className="soft">{n(rows.length)}</span></h2>{rows.map((x) => <div key={x.id} className="lane-card" style={{ marginBottom: 8 }}><Who d={x} /><div className="small soft"><span className="drug">{x.memo_no}</span>{x.rider && `, ${x.rider}`}, {time(x.at)}</div><div className="row wrap">{x.next.map((to) => to === 'rider' ? <Choose key={to} aria-label={t('রাইডার', 'Rider')} value={0} onChange={(id) => id && step(x, 'rider', of.again, id)} of={[[0, d.riders.length ? t('রাইডারকে দিন', 'Give to a rider') : t('রাইডার নেই, কর্মী পেজে যোগ করুন', 'No rider, add one under Staff')], ...d.riders.map((r) => [r.id, r.name] as [number, string])]} /> : <Btn key={to} small main={to !== 'back'} onClick={() => step(x, to, of.again)}>{DO[to]()}</Btn>)}</div></div>)}</section> })}</div>
      }}</Show>
      {open && <Answer r={open} onClose={() => setOpen(null)} onDone={() => { setOpen(null); of.again() }} />}
    </div>
  )
}
const Who = ({ d }: { d: D }) => <><b>{d.name}</b><span>{d.address}</span>{d.cold && <span className="mark m-cold small strong" style={{ paddingLeft: 8 }}>{t('ঠান্ডা রাখতে হবে', 'Keep cold')}</span>}{d.collect > 0 && <span>{t('নিতে হবে', 'Collect')} <b>{taka(d.collect)}</b></span>}{d.note && <span className="small">{d.note}</span>}</>
const REQ = (r: Req) => ({ new: t('নতুন, দাম জানান', 'New, tell the price'), priced: t(`${taka(r.price ?? 0)} জানানো হয়েছে, উত্তরের অপেক্ষায়`, `${taka(r.price ?? 0)} told, waiting`), accepted: t(`${taka(r.price ?? 0)} দামে রাজি`, `Agreed at ${taka(r.price ?? 0)}`), refused: t('না বলা হয়েছে', 'Refused') })[r.state] ?? r.state

function Answer({ r, onClose, onDone }: { r: Req; onClose: () => void; onDone: () => void }) {
  const [price, setPrice] = useState<number | null>(r.price)
  const [answer, setAnswer] = useState(r.answer ?? '')
  const work = useWork()
  const send = (refuse: boolean) => work.run(async () => { await post(`requests/${r.id}`, { price, answer, refuse }); onDone() })
  const live = ['new', 'priced'].includes(r.state)
  return (
    <Dialog title={r.name} onClose={onClose} onSubmit={() => live && send(false)} foot={live && <><Btn onClick={() => send(true)}>{t('দিতে পারব না', 'Cannot give it')}</Btn><Btn main type="submit" disabled={!price || work.busy}>{t('দাম জানান', 'Tell the price')}</Btn></>}>
      <p>{r.address}<br /><a href={`tel:${r.phone}`}>{n(r.phone)}</a></p>{r.list && <p className="sheet pad" style={{ whiteSpace: 'pre-wrap' }}>{r.list}</p>}{r.file && <div><Btn onClick={() => fetchFile(`requests/${r.id}/photo`).catch(sayError)}>{t('প্রেসক্রিপশনের ছবি দেখুন', 'See the prescription')}</Btn></div>}
      {live && <><Field label={t('মোট দাম', 'Price of all')}><Money value={price} onChange={setPrice} autoFocus /></Field><Field label={t('ক্রেতাকে লিখুন', 'To the customer')} hint={t('কোনটি নেই, কখন পাবেন', 'What is missing, when it comes')}><Text value={answer} onChange={setAnswer} /></Field></>}<Problem error={work.error} />
    </Dialog>
  )
}

/** What a rider sees on the phone. */
export function Rides() {
  const of = useLoad<{ deliveries: D[] }>('rides')
  useEffect(() => { const i = setInterval(of.again, 20000); return () => clearInterval(i) }, [])
  return (
    <div className="page" style={{ maxWidth: 560 }}><Head title={t('আমার ডেলিভারি', 'My deliveries')} />
      <Show of={of} rows={2}>{(d) => (!d.deliveries.length ? <Empty title={t('এখন কোনো ডেলিভারি নেই', 'No deliveries now')} /> : <>{d.deliveries.map((x) => <div key={x.id} className="sheet pad col" style={{ marginBottom: 12 }}><Who d={x} />
        <div className="row"><a className="btn" href={`tel:${x.phone}`}>{t('কল করুন', 'Call')}</a><a className="btn" target="_blank" rel="noreferrer" href={`https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(x.address)}`}>{t('মানচিত্র', 'Map')}</a></div>
        {x.state === 'arrived' ? <p className="soft">{x.collect > 0 ? t(`পৌঁছেছে। ${taka(x.collect)} দোকানে জমা দিন।`, `Arrived. Hand in ${taka(x.collect)} at the shop.`) : t('পৌঁছেছে।', 'Arrived.')}</p> : <div className="row"><Btn main onClick={() => step(x, 'arrived', of.again)}>{x.collect > 0 ? t('পৌঁছেছে, টাকা পেয়েছি', 'Arrived and paid') : t('পৌঁছেছে', 'Arrived')}</Btn><Btn onClick={() => step(x, 'back', of.again)}>{t('দেওয়া যায়নি', 'Could not deliver')}</Btn></div>}</div>)}</>)}</Show></div>
  )
}
