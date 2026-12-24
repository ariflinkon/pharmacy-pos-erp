import { useEffect, useState } from 'react'
import { post } from '../../lib/api'
import { date, n, t, taka, takaRound, time } from '../../lib/lang'
import { go, link } from '../../lib/route'
import { may } from '../../lib/session'
import { ask, Btn, Choose, Dialog, Empty, Field, Head, Pick, Problem, say, sayError, Show, Text, useLoad, useWork } from '../../ui/kit'

interface T { day: string; bills: number; sales: number; usual: number | null; profit: { net: number; gross: number; expiry: number; losses: number; expenses: number } | null; money: { cash: number; mfs: number; bank: number } | null; due_today: number; look: { key: string; amount: number | null; bn: string; en: string; to: string; urgent?: boolean }[] }

/** F101: one short account of the day, as a person would tell it, and five things to look at. No cards. */
export function Today() {
  const of = useLoad<T>('today')
  useEffect(() => { const i = setInterval(of.again, 60000); return () => clearInterval(i) }, [])
  return <div className="page today"><Show of={of}>{(d) => <TodayText d={d} />}</Show></div>
}
export function TodayText({ d }: { d: T }) {
  const part = d.usual ? Math.round((d.sales / d.usual) * 100) : null
  const money = d.money ? d.money.cash + d.money.mfs + d.money.bank : 0
  return (
    <>
      <h1 className="small soft" style={{ fontWeight: 500 }}>{t('আজ', 'Today')}, {date(d.day)}</h1>
      <p className="story">{d.bills === 0 ? t('আজ এখনো কোনো বিল হয়নি।', 'No bill yet today.') : <>{t(`${n(d.bills)}টি বিলে`, `${d.bills} bills brought`)} <b>{taka(d.sales)}</b> {t('বিক্রি হয়েছে।', 'in sales.')} {part !== null && <span className="soft">{t(`সাধারণত সারা দিনে ${takaRound(d.usual!)} হয়, আজ এখন পর্যন্ত তার ${n(part)}%।`, `A whole day usually brings ${takaRound(d.usual!)}; so far ${part}% of that.`)}</span>}</>}</p>
      {d.profit && d.bills > 0 && <p className="story">{t('সব বাদ দিয়ে আসল লাভ', 'The real profit after everything is')} <b className={d.profit.net < 0 ? 'red' : ''}>{taka(d.profit.net)}</b>{t('।', '.')} <a {...link('accounts/profit')}>{t('কীভাবে এলো', 'How it came')}</a></p>}
      {d.money && <p className="story">{t('হাতে আছে', 'There is')} <b>{takaRound(money)}</b>{t(':', ':')} <span className="soft">{t('নগদ', 'cash')} {takaRound(d.money.cash)}, MFS {takaRound(d.money.mfs)}, {t('ব্যাংক', 'bank')} {takaRound(d.money.bank)}{t('।', '.')}</span>{d.due_today > 0 && <> {t('আজ বাকি দেওয়া হয়েছে', 'Sold on credit today')} {taka(d.due_today)}{t('।', '.')}</>}</p>}
      <h2 style={{ margin: '26px 0 6px' }}>{d.look.length ? t('আজ যা দেখতে হবে', 'To look at today') : t('আজ আলাদা করে দেখার কিছু নেই', 'Nothing special to look at today')}</h2>
      <ol className="look-list">{d.look.map((x, i) => <li key={x.key + i} className={x.urgent ? 'urgent' : ''}><a {...link(x.to)}><span className="grow">{t(x.bn, x.en)}</span>{!!x.amount && <b>{takaRound(x.amount)}</b>}</a></li>)}</ol>
    </>
  )
}

// ---------------------------------------------------------------------- F109

interface A { id: number; kind: string; summary: string; amount: number | null; reason: string; state: string; at: string; by: string }
export function Approvals() {
  const of = useLoad<{ approvals: A[] }>('approvals')
  useEffect(() => { const i = setInterval(of.again, 8000); return () => clearInterval(i) }, [])
  const decide = (a: A, yes: boolean) => post(`approvals/${a.id}/decide`, { yes }).then(() => { say(yes ? t('অনুমতি দেওয়া হলো।', 'Allowed.') : t('না বলা হলো।', 'Refused.')); of.again() }, sayError)
  return (
    <div className="page" style={{ maxWidth: 760 }}>
      <Head title={t('অনুমতি', 'Approvals')} />
      <Show of={of}>{(d) => (!d.approvals.length ? <Empty title={t('কেউ অনুমতির অপেক্ষায় নেই', 'Nobody is waiting')}><p>{t('সীমার বেশি ছাড়, বিল বাতিল, বড় সমন্বয় বা বাকির সীমা ছাড়ালে এখানে আসে। ফোন থেকেও হ্যাঁ বা না বলা যায়।', 'Discounts over the limit, cancelled bills, large adjustments and credit over the limit come here, also on your phone.')}</p></Empty>
        : d.approvals.map((a) => <div key={a.id} className="sheet pad" style={{ marginBottom: 10 }}><div className="row top wrap"><div className="grow"><b>{a.summary}</b>{!!a.amount && <span className="soft"> {taka(a.amount)}</span>}<div>{a.reason}</div><div className="small soft">{a.by}, {time(a.at)}</div></div>{a.state !== 'open' ? <span className="soft">{a.state === 'no' ? t('না বলা হয়েছে', 'refused') : a.state === 'used' ? t('দেওয়া হয়েছে, কাজ শেষ', 'allowed and done') : t('দেওয়া হয়েছে', 'allowed')}</span> : <div className="row"><Btn onClick={() => decide(a, false)}>{t('না', 'No')}</Btn><Btn main onClick={() => decide(a, true)}>{t('হ্যাঁ, দিন', 'Yes')}</Btn></div>}</div></div>))}</Show>
    </div>
  )
}

// ---------------------------------------------------------------------- F102

export function Unusual() {
  const [days, setDays] = useState(7)
  const of = useLoad<{ list: { key: string; bn: string; en: string; who: string | null; n: number; amount: number | null; to: string; usual: number | null }[] }>('unusual', { days })
  return (
    <div className="page">
      <Head title={t('নজর দেওয়ার ঘটনা', 'Unusual events')} note={t('শুধু সাধারণের চেয়ে আলাদা যা, তা দেখানো হয়। এর মানে কেউ দোষী নয়।', 'Only what differs from the usual. It does not mean that anybody did wrong.')}><Choose aria-label={t('সময়', 'Period')} value={days} onChange={setDays} of={[7, 30, 90].map((d) => [d, t(`${n(d)} দিন`, `${d} days`)] as [number, string])} /></Head>
      <Show of={of}>{(d) => (!d.list.length ? <Empty title={t('এই সময়ে অস্বাভাবিক কিছু নেই', 'Nothing unusual in this period')} /> : <div className="sheet">{d.list.map((x, i) => <button key={i} type="button" className="lane-card" style={{ border: 0, borderBottom: '1px solid var(--line)', borderRadius: 0, margin: 0 }} onClick={() => go(x.to)}><span className="row wrap"><b className="grow">{t(x.bn, x.en)}</b>{!!x.amount && <span>{taka(x.amount)}</span>}</span><span className="soft">{x.who && `${x.who}: `}{t(`${n(x.n)} বার`, `${x.n} times`)}{x.usual !== null && x.usual !== undefined && t(`, অন্যদের গড় ${n(x.usual)}`, `, others ${x.usual} on average`)}</span></button>)}</div>)}</Show>
    </div>
  )
}

// ---------------------------------------------------------------------- F100

interface F { id: number; kind: string; text: string; solution: string | null; state: string; at: string; solved_at: string | null; memo_no: string | null; bill_id: number | null }
export function Feedback() {
  const of = useLoad<{ feedback: F[] }>('feedback')
  const [adding, setAdding] = useState(false)
  const solve = async (f: F) => { const solution = await ask({ title: t('কী সমাধান হলো?', 'How was it solved?'), reason: true, yes: t('লিখে রাখুন', 'Write it down') }); if (solution) post('feedback', { id: f.id, solution }).then(of.again, sayError) }
  return (
    <div className="page">
      <Head title={t('মতামত ও অভিযোগ', 'Feedback')}><Btn main onClick={() => setAdding(true)}>{t('ক্রেতার কথা লিখুন', 'Write what a customer said')}</Btn></Head>
      <Show of={of}>{(d) => (!d.feedback.length ? <Empty title={t('এখনো কিছু লেখা হয়নি', 'Nothing yet')}><p>{t('ক্রেতা যা বলেন, বিলের নম্বরসহ লিখে রাখলে পরে খুঁজে পাওয়া যায়।', 'Written with its memo number, it can be found later.')}</p></Empty>
        : d.feedback.map((f) => <div key={f.id} className={`sheet pad mark ${f.kind === 'complaint' && f.state === 'open' ? 'm-amber' : ''}`} style={{ marginBottom: 8 }}><div className="row top wrap"><div className="grow"><div>{f.text}</div><div className="small soft">{f.kind === 'complaint' ? t('অভিযোগ', 'Complaint') : t('মতামত', 'Opinion')}, {time(f.at)}{f.memo_no && <>, <a {...link(`counter/bills?id=${f.bill_id}`)} className="drug">{f.memo_no}</a></>}</div>{f.solution && <div>{t('সমাধান', 'Solved')}: {f.solution}</div>}</div>{f.state === 'open' && may('approve') && <Btn small onClick={() => solve(f)}>{t('সমাধান লিখুন', 'Write the solution')}</Btn>}</div></div>))}</Show>
      {adding && <NewFeedback onClose={() => setAdding(false)} onDone={() => { setAdding(false); of.again() }} />}
    </div>
  )
}
export function NewFeedback({ memo = '', onClose, onDone }: { memo?: string; onClose: () => void; onDone: () => void }) {
  const [f, setF] = useState({ kind: 'complaint', text: '', memo })
  const work = useWork()
  return <Dialog title={t('ক্রেতা কী বলেছেন', 'What the customer said')} onClose={onClose} onSubmit={() => work.run(async () => { await post('feedback', f); say(t('লেখা হলো।', 'Written.')); onDone() })} foot={<Btn main type="submit" disabled={!f.text.trim() || work.busy}>{t('লিখে রাখুন', 'Write it down')}</Btn>}><Pick label={t('ধরন', 'Kind')} value={f.kind} onChange={(kind) => setF({ ...f, kind })} of={[['complaint', t('অভিযোগ', 'Complaint')], ['opinion', t('মতামত', 'Opinion')]]} /><Field label={t('কথা', 'Words')}><textarea className="input" rows={4} value={f.text} autoFocus onChange={(e) => setF({ ...f, text: e.target.value })} /></Field><Field label={t('মেমো নম্বর (থাকলে)', 'Memo number (if any)')}><Text value={f.memo} onChange={(m) => setF({ ...f, memo: m })} /></Field><Problem error={work.error} /></Dialog>
}
