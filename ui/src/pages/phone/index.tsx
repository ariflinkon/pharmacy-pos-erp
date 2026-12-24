import { useEffect, useMemo, useState } from 'react'
import { readCode } from '../../domain/scan'
import type { Item } from '../../domain/search'
import { get, post } from '../../lib/api'
import { codes, finder, products } from '../../lib/data'
import { type Act, KEYS, keyFor } from '../../lib/keys'
import { n, t, taka, time } from '../../lib/lang'
import { go, usePath } from '../../lib/route'
import { may, useSession } from '../../lib/session'
import { sound } from '../../lib/sound'
import { Camera } from '../../ui/Camera'
import { Marks } from '../../ui/Drug'
import { Btn, Empty, Head, say, sayError, Show, Text, useLoad } from '../../ui/kit'
import { TodayText } from '../owner/Today'
import { Sheet, type Open } from '../stock/Count'
import { OneProduct } from '../stock/Products'

/** The four things a phone in the pocket is for, and the two pages behind the name. */
export function Phone() {
  const path = usePath()
  return path === 'm/count' ? <CountPhone /> : path === 'm/today' ? <TodayPhone /> : path === 'm/duty' ? <Duty /> : path === 'm/help' ? <Help /> : <Find />
}

function Find() {
  const [text, setText] = useState('')
  const [open, setOpen] = useState<number | null>(null)
  const [camera, setCamera] = useState(false)
  const hits = useMemo(() => (text.trim() ? finder.find(text, 20) : []), [text])
  const pick = (i: Item) => (i.product ? setOpen(i.product) : say(t(`${i.name} এই দোকানে এখনো তোলা হয়নি।`, `${i.name} is not in this shop yet.`)))
  const read = (raw: string) => {
    const s = readCode(raw)
    const id = codes.get(s.code) ?? codes.get(s.gtin ?? '')
    if (!id) { sound('bad'); return say(t('এই বারকোড চেনা নেই। নাম লিখে খুঁজুন।', 'This barcode is not known. Search by name.'), { stop: true }) }
    sound('ok'); setCamera(false); setOpen(id)
  }
  if (open) return <div className="page"><OneProduct id={open} onClose={() => setOpen(null)} again={() => undefined} /></div>
  return (
    <div className="page phone">
      <div className="row"><span className="grow"><Text value={text} onChange={setText} placeholder={t('ওষুধ বা জেনেরিক', 'Medicine or generic')} aria-label={t('ওষুধ খুঁজুন', 'Find a medicine')} type="search" onKeyDown={(e) => { if (e.key === 'Enter' && text) { const s = readCode(text); if (codes.has(s.code)) read(text); else if (hits[0]) pick(hits[0]) } }} /></span><Btn main onClick={() => setCamera(true)}>{t('স্ক্যান', 'Scan')}</Btn></div>
      {hits.map((h) => { const p = h.product ? products.get(h.product) : undefined; return <button key={h.key} type="button" className="found" onClick={() => pick(h)}><span className="grow"><span className="drug">{h.name}</span> <span className="strength">{h.strength}</span> {p && <Marks p={p} />}<span className="small soft" style={{ display: 'block' }}>{h.generic}</span></span><span className="num">{p?.mrp ? taka(p.mrp) : ''}{!p && <span className="small soft">{t('দোকানে নেই', 'not here')}</span>}</span></button> })}
      {text.trim() && !hits.length && <Empty title={t('কিছু মেলেনি', 'Nothing found')}><p>{t('বানান একটু বদলে দেখুন, বা জেনেরিক নাম লিখুন।', 'Try another spelling, or the generic name.')}</p></Empty>}
      {!text && <p className="soft">{t('নাম লিখুন বা প্যাকেট স্ক্যান করুন। কোথায় আছে, কত আছে, মেয়াদ কবে, সব দেখাবে।', 'Write a name or scan a pack. It shows where it is, how much there is and when it expires.')}</p>}
      {camera && <Camera onRead={read} onClose={() => setCamera(false)} />}
    </div>
  )
}

function CountPhone() {
  const of = useLoad<{ counts: { id: number; state: string; shelf: string | null; at: string }[]; shelves: { id: number; name: string; last: string | null }[] }>(may('stock.count') ? 'counts' : null)
  const [open, setOpen] = useState<Open | null>(null)
  if (!may('stock.count')) return <Empty title={t('গণনার অনুমতি আপনার নেই', 'You may not count stock')} />
  if (open) return <Sheet c={open} onBack={() => { setOpen(null); of.again() }} />
  const start = (what: object) => post<Open>('counts', what).then(setOpen, sayError)
  return (
    <div className="page phone"><Head title={t('গণনা', 'Count')} />
      <Show of={of}>{(d) => <>{d.counts.filter((c) => c.state === 'open').map((c) => <button key={c.id} type="button" className="found" onClick={() => get<Open>(`counts/${c.id}`).then(setOpen, sayError)}><span className="grow"><b>{c.shelf}</b><span className="small amber" style={{ display: 'block' }}>{t(`${time(c.at)} থেকে চলছে`, `going on since ${time(c.at)}`)}</span></span><span>{t('চালিয়ে যান', 'Go on')}</span></button>)}
        <h2>{t('কোন তাক গুনবেন', 'Which shelf')}</h2>{d.shelves.map((s) => <button key={s.id} type="button" className="found" onClick={() => start({ shelf: s.id })}><span className="grow">{s.name}</span><span className="small soft">{s.last ? time(s.last) : t('কখনো গোনা হয়নি', 'never counted')}</span></button>)}{!d.shelves.length && <Empty title={t('তাক বসানো হয়নি', 'No shelves yet')}><p>{t('কম্পিউটার থেকে মজুদের "তাকের মানচিত্র"-এ তাক বসান।', 'Draw the shelves on a computer, under Stock, Shelf map.')}</p></Empty>}</>}</Show></div>
  )
}

function TodayPhone() {
  const of = useLoad(may('today') ? 'today' : null)
  if (!may('today')) return may('ride') ? <Go to="counter/rides" /> : <Duty />
  return <div className="page phone"><Show of={of}>{(d) => <TodayText d={d} />}</Show>{may('approve') && <Btn main onClick={() => go('owner/approvals')}>{t('অনুমতি চাওয়া দেখুন', 'See who asks')}</Btn>}</div>
}
const Go = ({ to }: { to: string }) => { useEffect(() => go(to), []); return null }

/** F112: who is here. The pharmacist on duty is what an inspector asks for first. */
function Duty() {
  const of = useLoad<{ mine: { from_at: string; kind: string } | null; now: { name: string; pharmacist: number; from_at: string; kind: string }[] }>('duty')
  const me = useSession((s) => s.me!)
  const clock = (go_: boolean, kind: string) => post('duty', { in: go_, kind }).then((a) => of.set(a), sayError)
  return (
    <div className="page phone"><Head title={t('হাজিরা', 'Duty')} />
      <Show of={of} rows={3}>{(d) => <><div className="sheet pad col">{d.mine ? <><p>{t(`${me.staff.name}, ${time(d.mine.from_at)} থেকে কাজে আছেন।`, `${me.staff.name}, here since ${time(d.mine.from_at)}.`)}</p><div><Btn main onClick={() => clock(false, d.mine!.kind)}>{t('কাজ শেষ, যাচ্ছি', 'Leaving')}</Btn></div></> : <><p>{t('এখন হাজিরা দেওয়া নেই।', 'Not on duty now.')}</p><div><Btn main onClick={() => clock(true, 'work')}>{t('কাজে এসেছি', 'I am here')}</Btn></div></>}</div>
        <h2>{t('এখন দোকানে', 'Here now')}</h2>{d.now.map((x, i) => <div key={i} className="found"><span className="grow">{x.name}{!!x.pharmacist && <b> {t('ফার্মাসিস্ট', 'pharmacist')}</b>}</span><span className="small soft">{time(x.from_at)}</span></div>)}{!d.now.some((x) => x.pharmacist) && <p className="warn">{t('এখন কোনো ফার্মাসিস্ট হাজিরা দেননি। প্রেসক্রিপশনের ওষুধ ফার্মাসিস্টের তত্ত্বাবধানে দিতে হয়।', 'No pharmacist is on duty. Prescription medicine is given under the eye of a pharmacist.')}</p>}</>}</Show></div>
  )
}

const HELP: [[string, string], [string, string]][] = [
  [['একটি বিল', 'One bill'], ['নামের কয়েকটি অক্ষর লিখে Enter, পরিমাণ লিখে Enter, শেষে F9। পরিমাণ লেখা যায় "2p" (২ পাতা), "2p 3" (২ পাতা ৩টি) বা শুধু সংখ্যা।', 'A few letters and Enter, the quantity and Enter, then F9. Write "2p" for two strips, "2p 3" for two strips and three, or a number.']],
  [['ইন্টারনেট গেলে', 'Without internet'], ['বিক্রি করতে থাকুন। বিল এই কম্পিউটারে জমা থাকে আর সংযোগ এলে নিজে থেকে যায়। উপরে "জমা" লেখা সংখ্যা শূন্য হলে সব গেছে।', 'Go on selling. Bills are kept on this computer and go out by themselves. When the number of waiting ones at the top is zero, all have gone.']],
  [['মেয়াদ', 'Expiry'], ['আগে মেয়াদ শেষ হবে এমন ব্যাচ নিজে থেকে বাছা হয়। মেয়াদ শেষ হলে বিক্রি আটকে যায়; "মজুদ" থেকে কোম্পানিকে ফেরত দিন।', 'The batch that expires first is chosen by itself. Expired stock cannot be sold; return it to the company under Stock.']],
  [['ভুল বিল', 'A wrong bill'], ['"আগের বিল" থেকে বিল খুলে ওষুধ ফেরত নিন বা পুরো বিল বাতিল করুন। মোছা যায় না, কারণসহ লেখা থাকে।', 'Open it under Past bills and take things back or cancel it. Nothing is erased; the reason stays.']],
  [['বারকোড চেনে না', 'An unknown barcode'], ['একবার ওষুধটি দেখিয়ে দিন, এরপর মনে থাকবে।', 'Show once which medicine it is. It is remembered.']],
]
const ACT: Record<Act, [string, string]> = { find: ['ওষুধ খোঁজা', 'Find a medicine'], patient: ['রোগী বা ক্রেতা', 'Patient'], discount: ['ছাড়', 'Discount'], same: ['একই জেনেরিক', 'Same generic'], hold: ['বিল ধরে রাখা', 'Hold'], pay: ['টাকা নেওয়া', 'Pay'], next: ['নতুন বিল', 'New bill'], want: ['"নেই" লেখা', 'Not here'], dose: ['খাওয়ার নিয়ম', 'How to take'], service: ['সেবা', 'Service'] }
/** Works without internet, because it is part of the app. */
function Help() {
  return (
    <div className="page" style={{ maxWidth: 860 }}><Head title={t('শর্টকাট ও সাহায্য', 'Shortcuts and help')} />
      <div className="half"><section>{HELP.map(([a, b]) => <div key={a[0]} style={{ marginBottom: 16 }}><h2>{t(...a)}</h2><p>{t(...b)}</p></div>)}</section>
        <section><h2>{t('কীবোর্ড', 'Keyboard')}</h2><div className="sheet">{(Object.keys(KEYS) as Act[]).map((a) => <div key={a} className="row pad" style={{ borderBottom: '1px solid var(--line)', paddingBlock: 9 }}><span className="grow">{t(...ACT[a])}</span><kbd>{keyFor(a)}</kbd></div>)}<div className="row pad" style={{ paddingBlock: 9 }}><span className="grow">{t(`ছয়টি জায়গা, ${n(1)} থেকে ${n(6)}`, 'The six places')}</span><kbd>Alt+1</kbd></div><div className="row pad" style={{ paddingBlock: 9 }}><span className="grow">{t('সবকিছু খোঁজা', 'Find anything')}</span><kbd>Ctrl+K</kbd></div></div></section></div></div>
  )
}
