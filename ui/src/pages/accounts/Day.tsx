import { useState } from 'react'
import { ask, Btn, Choose, Dialog, Empty, Field, Head, Money, Problem, say, sayError, Show, Table, Text, useLoad, useWork, Whole } from '../../ui/kit'
import { addDays } from '../../domain/calc'
import { post } from '../../lib/api'
import { uuid } from '../../lib/bills'
import { date, monthName, n, t, taka, time } from '../../lib/lang'
import { esc, methodName, paper, printHtml } from '../../lib/print'
import { may } from '../../lib/session'
import { Day as DayField, Files, FromAccount, type Kept, Period, today, usePeriod } from '../../ui/more'

// ---------------------------------------------------------------------- F088, F089: closing the day

interface Place { id: number; name: string; kind: string; in: number; out: number; end: number }
interface D { day: string; places: Place[]; methods: Record<string, number>; open_shifts: { id: number; counter: string; by: string; opened_at: string }[]; shifts: { id: number; counter: string; by: string; expected: number; counted: number; difference: number }[]; closed: { at: string; lines: { id: number; name: string; expected: number; counted: number; difference: number; reason: string }[] } | null }

export function Day() {
  const [day, setDay] = useState(today())
  const of = useLoad<D>('day', { day })
  const [closing, setClosing] = useState(false)
  const print = (d: D) => printHtml(`<h1 style="font-size:20px">${t('দিনের হিসাব', 'The day')} ${date(d.day)}</h1><br><table>${d.places.map((p) => `<tr style="border-bottom:1px solid #bbb"><td style="padding:5px 0">${esc(p.name)}</td><td class="r">${taka(p.in)}</td><td class="r">${taka(p.out)}</td><td class="r"><b>${taka(p.end)}</b></td></tr>`).join('')}</table>`, paper(210))
  return (
    <div className="page">
      <Head title={t('দিন বন্ধ', 'The day')} note={of.data?.closed ? t(`বন্ধ হয়েছে ${time(of.data.closed.at)}`, `Closed ${time(of.data.closed.at)}`) : undefined}>
        <span className="row"><Btn onClick={() => setDay(addDays(day, -1))} title={t('আগের দিন', 'The day before')}>‹</Btn><span style={{ width: 118 }}><DayField value={day} onChange={(v) => v && v <= today() && setDay(v)} aria-label={t('কোন দিন', 'Which day')} /></span><Btn disabled={day >= today()} onClick={() => setDay(addDays(day, 1))} title={t('পরের দিন', 'The next day')}>›</Btn></span>
        {of.data && <Btn onClick={() => print(of.data!)}>{t('ছাপুন', 'Print')}</Btn>}{of.data && !of.data.closed && <Btn main disabled={of.data.open_shifts.length > 0} onClick={() => setClosing(true)}>{t('গুনে দিন বন্ধ করুন', 'Count and close')}</Btn>}{may('books') && <Months />}</Head>
      <Show of={of}>{(d) => <div className="col">
        {d.open_shifts.length > 0 && <div className="warn">{t('আগে এই শিফটগুলো বন্ধ করতে হবে', 'These shifts must be closed first')}: {d.open_shifts.map((s) => `${s.counter}, ${s.by} (${time(s.opened_at)})`).join('; ')}</div>}
        <Table head={[t('কোথায়', 'Where'), { n: t('এসেছে', 'In') }, { n: t('গেছে', 'Out') }, { n: t('থাকার কথা', 'Should be there') }, ...(d.closed ? [{ n: t('গুনে পাওয়া', 'Counted') }, { n: t('কম বা বেশি', 'Difference') }] : [])]}>{d.places.map((p) => { const c = d.closed?.lines.find((l) => l.id === p.id); return <tr key={p.id}><td>{p.name}</td><td className="num">{p.in ? taka(p.in) : ''}</td><td className="num">{p.out ? taka(p.out) : ''}</td><td className="num strong">{taka(p.end)}</td>{d.closed && <><td className="num">{c ? taka(c.counted) : ''}</td><td className={`num ${c?.difference ? 'red' : ''}`}>{c?.difference ? taka(c.difference) : c ? t('মিলেছে', 'agrees') : ''}{c?.reason && <div className="small soft">{c.reason}</div>}</td></>}</tr> })}</Table>
        <div className="half">
          <section className="sheet"><h2>{t('কীভাবে টাকা এলো', 'How it was paid')}</h2><div className="pad">{Object.keys(d.methods).length ? Object.entries(d.methods).map(([m, v]) => <div key={m} className="row"><span className="grow">{methodName(m)}</span><b>{taka(v)}</b></div>) : <span className="soft">{t('এই দিনে বিক্রির টাকা আসেনি।', 'No sales money on this day.')}</span>}</div></section>
          <section className="sheet"><h2>{t('সাম্প্রতিক শিফট', 'Recent shifts')}</h2><div className="pad">{d.shifts.length ? d.shifts.map((s) => <div key={s.id} className="row"><span className="grow">{s.counter}, {s.by}</span><span>{taka(s.counted)}</span><span className={s.difference ? 'red' : 'soft'}>{s.difference ? taka(s.difference) : t('মিলেছে', 'agrees')}</span></div>) : <span className="soft">{t('দুই দিনে কোনো শিফট বন্ধ হয়নি।', 'No shift closed in two days.')}</span>}</div></section>
        </div></div>}</Show>
      {closing && of.data && <Close d={of.data} onClose={() => setClosing(false)} onDone={(x) => { setClosing(false); of.set(x); say(t('দিন বন্ধ হলো।', 'The day is closed.')) }} />}
    </div>
  )
}

function Close({ d, onClose, onDone }: { d: D; onClose: () => void; onDone: (d: D) => void }) {
  const [counted, setCounted] = useState<Record<number, number | null>>({})
  const [why, setWhy] = useState<Record<number, string>>({})
  const work = useWork()
  const cash = d.places.filter((p) => ['drawer', 'cash'].includes(p.kind))
  const rest = d.places.filter((p) => !['drawer', 'cash'].includes(p.kind))
  const all = [...cash, ...rest].filter((p) => cash.includes(p) || counted[p.id] !== undefined)
  const off = (p: Place) => (counted[p.id] === undefined || counted[p.id] === null ? 0 : counted[p.id]! - p.end)
  const one = (p: Place) => <div key={p.id}><div className="row" style={{ alignItems: 'end' }}><span className="grow">{p.name}<div className="small soft">{t('থাকার কথা', 'should be')} {taka(p.end)}</div></span><span style={{ width: 130 }}><Money value={counted[p.id] ?? null} onChange={(v) => setCounted({ ...counted, [p.id]: v })} aria-label={p.name} /></span></div>
    {off(p) !== 0 && <Field label={t(`${taka(Math.abs(off(p)))} ${off(p) < 0 ? 'কম' : 'বেশি'}। কারণ`, `${taka(Math.abs(off(p)))} ${off(p) < 0 ? 'short' : 'over'}. Why`)}><Text value={why[p.id] ?? ''} onChange={(v) => setWhy({ ...why, [p.id]: v })} /></Field>}</div>
  return (
    <Dialog title={t(`${date(d.day)} বন্ধ করুন`, `Close ${date(d.day)}`)} onClose={onClose} onSubmit={() => work.run(async () => onDone(await post('day/close', { day: d.day, counted: all.map((p) => ({ id: p.id, counted: counted[p.id], reason: why[p.id] })) })))} foot={<Btn main type="submit" disabled={work.busy || cash.some((p) => counted[p.id] === undefined || counted[p.id] === null) || all.some((p) => off(p) !== 0 && !why[p.id]?.trim())}>{t('দিন বন্ধ করুন', 'Close the day')}</Btn>}>
      {cash.map(one)}{rest.length > 0 && <details><summary>{t('ব্যাংক ও MFS-ও মেলাতে চাই', 'Compare bank and MFS too')}</summary><div className="col">{rest.map(one)}</div></details>}<Problem error={work.error} />
    </Dialog>
  )
}

/** F095: a month that is closed stays as it is. What comes later is written on the first open day. */
function Months() {
  const [open, setOpen] = useState(false)
  const of = useLoad<{ months: { month: string; at: string; opened_at: string | null; by: string }[]; first: string; now: string }>(open ? 'months' : null)
  const list: string[] = []
  if (of.data) for (let m = of.data.now; m >= of.data.first && list.length < 24;) { const [y, k] = m.split('-').map(Number); m = k === 1 ? `${y - 1}-12` : `${y}-${String(k - 1).padStart(2, '0')}`; if (m >= of.data.first) list.push(m) }
  const lock = async (month: string, on: boolean) => { const reason = await ask(on ? { title: t(`${monthName(month)} বন্ধ করবেন?`, `Lock ${monthName(month)}?`), text: t('এই মাসের হিসাব আর বদলানো যাবে না।', 'The books of this month can no longer change.'), yes: t('মাস বন্ধ করুন', 'Lock it') } : { title: t(`${monthName(month)} আবার খুলবেন?`, `Open ${monthName(month)} again?`), reason: true, yes: t('খুলুন', 'Open it'), stop: true }); if (reason) post('months', { month, on, reason }).then(of.set, sayError) }
  return <><Btn onClick={() => setOpen(true)}>{t('মাস বন্ধ', 'Months')}</Btn>{open && <Dialog title={t('মাসের হিসাব বন্ধ', 'Locked months')} onClose={() => setOpen(false)}><Show of={of} rows={3}>{(d) => (!list.length ? <p className="soft">{t('পুরো একটি মাস শেষ হলে এখান থেকে বন্ধ করা যাবে।', 'A month can be locked here when it is over.')}</p> : list.map((m) => { const x = d.months.find((k) => k.month === m); const shut = !!x && !x.opened_at; return <div key={m} className="row"><span className="grow">{monthName(m)}{shut && <span className="small soft"> {t('বন্ধ', 'locked')} {time(x.at)}, {x.by}</span>}</span><Btn small onClick={() => lock(m, !shut)}>{shut ? t('খুলুন', 'Open') : t('বন্ধ করুন', 'Lock')}</Btn></div> }))}</Show></Dialog>}</>
}

// ---------------------------------------------------------------------- F092

interface E { id: number; category: string; amount: number; note: string | null; day: string; void_at: string | null; account: string; by: string; files: Kept[] }
interface Ex { expenses: E[]; categories: Record<string, { bn: string; en: string }>; regular: { id: number; category: string; amount: number; day_of_month: number; note: string; done_month: string | null }[]; month: string }
export function Expenses() {
  const p = usePeriod(31)
  const of = useLoad<Ex>('expenses', { from: p.from, to: p.to })
  const [adding, setAdding] = useState<Partial<Ex['regular'][number]> | null>(null)
  const [regular, setRegular] = useState(false)
  const name = (d: Ex, k: string) => (d.categories[k] ? t(d.categories[k].bn, d.categories[k].en) : k)
  const drop = async (e: E) => { const reason = await ask({ title: t('এই খরচ বাতিল করবেন?', 'Cancel this expense?'), text: t(`${taka(e.amount)}, টাকা আগের জায়গায় ফিরবে।`, `${taka(e.amount)} goes back to where it came from.`), reason: true, yes: t('বাতিল করুন', 'Cancel it'), stop: true }); if (reason) post(`expenses/${e.id}/void`, { reason }).then(of.again, sayError) }
  return (
    <div className="page">
      <Head title={t('খরচ', 'Expenses')}><Period from={p.from} to={p.to} onChange={p.set} /><Btn main onClick={() => setAdding({})}>{t('খরচ লিখুন', 'Write an expense')}</Btn></Head>
      <Show of={of}>{(d) => { const live = d.expenses.filter((e) => !e.void_at); const sums = Object.entries(live.reduce<Record<string, number>>((s, e) => ({ ...s, [e.category]: (s[e.category] ?? 0) + e.amount }), {})).sort((a, b) => b[1] - a[1]); const total = live.reduce((s, e) => s + e.amount, 0); const due = d.regular.filter((r) => r.done_month !== d.month); return (
        <div className="two"><div className="col">
          {due.length > 0 && <div className="warn"><b>{t('এই মাসে এখনো দেওয়া হয়নি', 'Not paid yet this month')}</b>{due.map((r) => <div key={r.id} className="row"><span className="grow">{name(d, r.category)}{r.note && `, ${r.note}`}, {taka(r.amount)} <span className="small soft">{t(`${n(r.day_of_month)} তারিখ`, `on the ${r.day_of_month}`)}</span></span><Btn small onClick={() => setAdding(r)}>{t('দেওয়া হলো', 'Paid')}</Btn></div>)}</div>}
          {!d.expenses.length ? <Empty title={t('এই সময়ে কোনো খরচ লেখা নেই', 'No expense in this period')}><p>{t('ভাড়া, বিদ্যুৎ, নাশতা, যা দোকান থেকে যায় লিখে রাখলে আসল লাভ জানা যায়।', 'Write what leaves the shop, and the real profit is known.')}</p></Empty>
            : <Table head={[t('তারিখ', 'Date'), t('কিসে', 'For'), t('কোথা থেকে', 'From'), { n: t('টাকা', 'Amount') }, '']}>{d.expenses.map((e) => <tr key={e.id} className={e.void_at ? 'soft' : ''}><td>{date(e.day)}</td><td>{name(d, e.category)}<div className="small soft">{e.note}</div></td><td className="small">{e.account}<div className="soft">{e.by}</div></td><td className="num">{e.void_at ? <s>{taka(e.amount)}</s> : taka(e.amount)}</td><td>{!e.void_at && <span className="row" style={{ justifyContent: 'flex-end' }}><Files subject="expense" id={e.id} files={e.files} again={of.again} label={t('রসিদ', 'Receipt')} />{may('books') && <Btn small bare onClick={() => drop(e)}>{t('বাতিল', 'Cancel')}</Btn>}</span>}</td></tr>)}</Table>}</div>
          <aside className="col"><section className="sheet"><h2>{t('কোথায় কত', 'Where it went')}<span className="end">{taka(total)}</span></h2><div className="pad bars">{sums.map(([k, v]) => [<span key={k}>{name(d, k)}</span>, <i key={k + 'i'} style={{ width: `${(v / Math.max(1, sums[0][1])) * 100}%` }} title={taka(v)} />, <span key={k + 'v'} className="num">{taka(v)}</span>])}</div></section>
            {may('books') && <Btn onClick={() => setRegular(true)}>{t('প্রতি মাসের খরচ ঠিক করুন', 'Monthly expenses')}</Btn>}</aside>
          {adding && <Spend d={d} from={adding} onClose={() => setAdding(null)} onDone={() => { setAdding(null); of.again() }} />}
          {regular && <Regular d={d} onClose={() => setRegular(false)} again={of.again} />}</div>) }}</Show>
    </div>
  )
}
function Spend({ d, from, onClose, onDone }: { d: Ex; from: Partial<Ex['regular'][number]>; onClose: () => void; onDone: () => void }) {
  const [id] = useState(uuid)
  const [f, setF] = useState({ category: from.category ?? 'electricity', amount: from.amount ?? null as number | null, note: from.note ?? '' })
  const [account, setAccount] = useState<number | null>(null)
  const work = useWork()
  const any = may('books') || may('approve')
  return (
    <Dialog title={t('খরচ লিখুন', 'Write an expense')} onClose={onClose} onSubmit={() => work.run(async () => { await post('expenses', { uuid: id, ...f, money_account_id: any ? account : undefined, regular_id: from.id }); onDone() })} foot={<Btn main type="submit" disabled={!f.amount || work.busy}>{t('লিখে রাখুন', 'Write it down')}</Btn>}>
      <div className="fields"><Field label={t('কিসে', 'For')}><Choose value={f.category} onChange={(category) => setF({ ...f, category })} of={Object.entries(d.categories).filter(([k]) => k !== 'salary').map(([k, v]) => [k, t(v.bn, v.en)] as [string, string])} /></Field><Field label={t('কত টাকা', 'Amount')}><Money value={f.amount} onChange={(amount) => setF({ ...f, amount })} autoFocus /></Field></div>
      <Field label={t('মন্তব্য', 'Note')}><Text value={f.note} onChange={(note) => setF({ ...f, note })} /></Field>{any ? <FromAccount value={account} onChange={setAccount} /> : <p className="small soft">{t('আপনার ক্যাশ বাক্স থেকে যাবে।', 'It leaves your drawer.')}</p>}<Problem error={work.error} />
    </Dialog>
  )
}
function Regular({ d, onClose, again }: { d: Ex; onClose: () => void; again: () => void }) {
  const [f, setF] = useState({ category: 'rent', amount: null as number | null, day_of_month: 5 as number | null, note: '' })
  const work = useWork()
  return (
    <Dialog title={t('প্রতি মাসের খরচ', 'Monthly expenses')} onClose={onClose}>
      {d.regular.map((r) => <div key={r.id} className="row"><span className="grow">{t(d.categories[r.category]?.bn, d.categories[r.category]?.en)}, {taka(r.amount)} <span className="small soft">{t(`${n(r.day_of_month)} তারিখ`, `on the ${r.day_of_month}`)} {r.note}</span></span><Btn small bare onClick={() => work.run(async () => { await post('expenses/regular', { id: r.id, drop: true }); again() })}>{t('বাদ দিন', 'Drop')}</Btn></div>)}
      <form className="row wrap" style={{ alignItems: 'end' }} onSubmit={(e) => { e.preventDefault(); void work.run(async () => { await post('expenses/regular', f); setF({ ...f, amount: null, note: '' }); again() }) }}><Field label={t('কিসে', 'For')}><Choose value={f.category} onChange={(category) => setF({ ...f, category })} of={Object.entries(d.categories).filter(([k]) => k !== 'salary').map(([k, v]) => [k, t(v.bn, v.en)] as [string, string])} /></Field><span style={{ width: 120 }}><Field label={t('কত টাকা', 'Amount')}><Money value={f.amount} onChange={(amount) => setF({ ...f, amount })} /></Field></span><span style={{ width: 90 }}><Field label={t('কত তারিখে', 'Day')}><Whole value={f.day_of_month} onChange={(day_of_month) => setF({ ...f, day_of_month })} /></Field></span><Btn type="submit" disabled={!f.amount || !f.day_of_month}>{t('যোগ করুন', 'Add')}</Btn></form>
      <p className="small soft">{t('তারিখ এলে মনে করানো হবে। টাকা নিজে কাটে না।', 'You are reminded on the day. No money leaves by itself.')}</p><Problem error={work.error} />
    </Dialog>
  )
}
