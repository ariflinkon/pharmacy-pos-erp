import { useState } from 'react'
import { post } from '../../lib/api'
import { date, n, percent, t, taka } from '../../lib/lang'
import { go, query } from '../../lib/route'
import { may } from '../../lib/session'
import { ask, Btn, Check, Choose, Dialog, Empty, Field, Go, Head, Money, Percent, Pick, Problem, say, Show, Table, Text, useLoad, useWork, Whole } from '../../ui/kit'
import { Day, FromAccount, today } from '../../ui/more'
import { comes, comesText, DAYS, supplierKind, visits } from './words'

export interface Supplier { id: number; name: string; kind: string; rep_name: string | null; phone: string | null; visit_days: number[] | null; credit_days: number; early_bp: number; early_days: number; return_before_days: number; return_after_days: number; return_bp: number; lead_days: number | null; licence_no: string | null; alert_days: number[] | null; active: number; owed?: number }
interface Full extends Supplier { purchases: { id: number; invoice_no: string; invoice_on: string; due_on: string | null; total?: number; returned: number; paid: number; void_at: string | null }[]; judge?: { orders: number; days: number | null; full_bp: number | null; claims_bp: number | null; profit: number; margin_bp: number | null }; payments?: { id: number; amount: number; early_discount: number; cheque_no: string | null; cheque_on: string | null; cheque_state: string | null; day: string }[] }
interface Debt { id: number; supplier_id: number; name: string; invoice_no: string; due_on: string | null; total: number; left: number; late: number; early: number }
interface Cheque { id: number; name: string; amount: number; cheque_no: string; cheque_on: string | null }

export function Suppliers() {
  const [tab, setTab] = useState<'list' | 'debts'>(query('tab') === 'debts' && may('cost') ? 'debts' : 'list')
  const of = useLoad<{ suppliers: Supplier[] }>('suppliers')
  const [open, setOpen] = useState<number | null>(Number(query('id')) || null)
  const [adding, setAdding] = useState(false)
  const d = today()
  const owed = (of.data?.suppliers ?? []).reduce((s, x) => s + (x.owed ?? 0), 0)
  return (
    <div className="page">
      <Head title={t('কোম্পানি ও দেনা', 'Suppliers')} note={owed > 0 && t(`মোট দেনা ${taka(owed)}`, `Owed in all ${taka(owed)}`)}>{may('cost') && <Pick label={t('দেখান', 'Show')} value={tab} onChange={setTab} of={[['list', t('সবাই', 'All')], ['debts', t('কাকে কবে দিতে হবে', 'What falls due')]]} />}{may('buy') && <Btn main onClick={() => setAdding(true)}>{t('নতুন কোম্পানি', 'New supplier')}</Btn>}</Head>
      {tab === 'debts' ? <Debts /> : <Show of={of}>{(a) => (!a.suppliers.length ? <Empty title={t('এখনো কোনো কোম্পানি নেই', 'No supplier yet')}><p>{t('যাদের কাছ থেকে কেনেন তাদের নাম, প্রতিনিধির ফোন ও ফেরতের শর্ত লিখুন।', 'Write from whom you buy, the phone of the representative and the terms of return.')}</p></Empty>
        : <Table head={[t('নাম', 'Name'), t('প্রতিনিধি', 'Representative'), t('কবে আসেন', 'Visits'), t('মেয়াদ ফেরত', 'Expiry returns'), ...(may('cost') ? [{ n: t('দেনা', 'Owed') }] : [])]}>{a.suppliers.map((s) => <Go key={s.id} onOpen={() => setOpen(s.id)}><td>{s.name} <span className="small soft">{s.kind !== 'company' && supplierKind(s.kind)}{!s.active && t(' বন্ধ', ' off')}</span></td><td>{s.rep_name}<div className="small soft">{n(s.phone ?? '')}</div></td><td>{visits(s.visit_days)}<div className={`small ${(comes(s.visit_days, d) ?? 9) <= 1 ? 'amber' : 'soft'}`}>{(comes(s.visit_days, d) ?? 9) <= 1 && comesText(comes(s.visit_days, d))}</div></td>
          <td className="small">{s.return_bp ? t(`${n(s.return_before_days)} দিন আগে থেকে ${n(s.return_after_days)} দিন পর পর্যন্ত, ${percent(s.return_bp)}`, `${s.return_before_days} days before to ${s.return_after_days} after, ${percent(s.return_bp)}`) : t('নেয় না', 'none')}</td>{may('cost') && <td className="num">{s.owed ? taka(s.owed) : ''}</td>}</Go>)}</Table>)}</Show>}
      {adding && <EditSupplier onClose={() => setAdding(false)} onDone={(id) => { setAdding(false); of.again(); setOpen(id) }} />}
      {open && <OneSupplier id={open} onClose={() => { setOpen(null); of.again() }} />}
    </div>
  )
}

function OneSupplier({ id, onClose }: { id: number; onClose: () => void }) {
  const of = useLoad<Full>(`suppliers/${id}`)
  const [edit, setEdit] = useState(false)
  const [pay, setPay] = useState(false)
  const s = of.data
  return (
    <Dialog title={s?.name ?? ''} wide onClose={onClose} foot={s && <>{may('buy') && <Btn onClick={() => setEdit(true)}>{t('শর্ত বদলান', 'Change the terms')}</Btn>}{may('supplier.pay') && !!s.owed && <Btn main onClick={() => setPay(true)}>{t('টাকা দিন', 'Pay')}</Btn>}</>}>
      <Show of={of} rows={5}>{(s) => <>
        <p>{supplierKind(s.kind)}{s.rep_name && `, ${s.rep_name}`} {s.phone && <a href={`tel:${s.phone}`}>{n(s.phone)}</a>} {visits(s.visit_days) && <span className="soft">{t('আসেন', 'comes')} {visits(s.visit_days)}</span>}</p>
        <p className="small soft">{t(`বাকি ${n(s.credit_days)} দিন`, `${s.credit_days} days credit`)}{s.early_bp > 0 && t(`, ${n(s.early_days)} দিনের মধ্যে দিলে ${percent(s.early_bp)} ছাড়`, `, ${percent(s.early_bp)} off within ${s.early_days} days`)}{s.licence_no && `, ${t('লাইসেন্স', 'licence')} ${s.licence_no}`}</p>
        {s.judge && <div className="facts"><Fact name={t('বাকি আছে', 'Owed')} v={taka(s.owed ?? 0)} /><Fact name={t('পৌঁছাতে লাগে', 'Delivers in')} v={s.judge.days === null ? '–' : t(`${n(s.judge.days)} দিন`, `${s.judge.days} days`)} /><Fact name={t('যা চাই তার দেয়', 'Of what is ordered')} v={s.judge.full_bp === null ? '–' : percent(s.judge.full_bp)} /><Fact name={t('মেয়াদ ফেরতে দেয়', 'Pays on returns')} v={s.judge.claims_bp === null ? '–' : percent(s.judge.claims_bp)} /><Fact name={t('এর মালে লাভ', 'Profit on its goods')} v={`${taka(s.judge.profit)}${s.judge.margin_bp === null ? '' : ` (${percent(s.judge.margin_bp)})`}`} /></div>}
        <h3>{t('চালান', 'Invoices')}</h3>
        {!s.purchases.length ? <p className="soft">{t('এখনো কিছু কেনা হয়নি।', 'Nothing bought yet.')}</p> : <Table head={[t('চালান', 'Invoice'), t('তারিখ', 'Date'), t('দেওয়ার দিন', 'Due'), ...(may('cost') ? [{ n: t('মোট', 'Total') }, { n: t('বাকি', 'Left') }] : [])]}>{s.purchases.slice(0, 30).map((p) => <Go key={p.id} onOpen={() => go(`buy/invoices?id=${p.id}`)}><td className="drug">{p.invoice_no}</td><td>{date(p.invoice_on)}</td><td>{date(p.due_on)}</td>{p.total !== undefined && <><td className="num">{taka(p.total)}</td><td className="num">{p.total - p.returned - p.paid ? taka(p.total - p.returned - p.paid) : ''}</td></>}</Go>)}</Table>}
        {!!s.payments?.length && <><h3>{t('যা দেওয়া হয়েছে', 'Payments')}</h3><Table head={[t('তারিখ', 'Date'), { n: t('টাকা', 'Amount') }, t('চেক', 'Cheque')]}>{s.payments.slice(0, 20).map((p) => <tr key={p.id}><td>{date(p.day)}</td><td className="num">{taka(p.amount)}{p.early_discount > 0 && <span className="small soft"> {t('ছাড়', 'off')} {taka(p.early_discount)}</span>}</td><td className="small">{p.cheque_no && `${p.cheque_no}, ${chequeState(p.cheque_state)}`}</td></tr>)}</Table></>}
      </>}</Show>
      {edit && s && <EditSupplier s={s} onClose={() => setEdit(false)} onDone={() => { setEdit(false); of.again() }} />}
      {pay && s && <PaySupplier id={s.id} name={s.name} owed={s.owed ?? 0} onClose={() => setPay(false)} onDone={() => { setPay(false); of.again() }} />}
    </Dialog>
  )
}
export const Fact = ({ name, v }: { name: string; v: string }) => <div><span className="small soft">{name}</span><b>{v}</b></div>
const chequeState = (x: string | null) => ({ given: t('দেওয়া হয়েছে', 'given'), passed: t('পাস হয়েছে', 'passed'), returned: t('ফেরত এসেছে', 'returned') })[x ?? ''] ?? ''

function EditSupplier({ s, onClose, onDone }: { s?: Supplier; onClose: () => void; onDone: (id: number) => void }) {
  const [f, setF] = useState({ name: s?.name ?? '', kind: s?.kind ?? 'company', rep_name: s?.rep_name ?? '', phone: s?.phone ?? '', visit_days: s?.visit_days ?? [], credit_days: s?.credit_days ?? 0, early_bp: s?.early_bp ?? 0, early_days: s?.early_days ?? 0, return_before_days: s?.return_before_days ?? 90, return_after_days: s?.return_after_days ?? 0, return_bp: s?.return_bp ?? 0, lead_days: s?.lead_days ?? 2, licence_no: s?.licence_no ?? '', active: s?.active ?? 1 } as Record<string, any>)
  const work = useWork()
  const text = (key: string, label: string, more: object = {}) => <Field label={label}><Text value={f[key]} onChange={(v) => setF({ ...f, [key]: v })} {...more} /></Field>
  const num = (key: string, label: string) => <Field label={label}><Whole value={f[key]} onChange={(v) => setF({ ...f, [key]: v })} /></Field>
  return (
    <Dialog title={s ? s.name : t('নতুন কোম্পানি', 'New supplier')} wide onClose={onClose} onSubmit={() => work.run(async () => onDone((await post('suppliers', { id: s?.id, ...f })).id))} foot={<Btn main type="submit" disabled={!f.name.trim() || work.busy}>{t('রাখুন', 'Save')}</Btn>}>
      <div className="fields">{text('name', t('নাম', 'Name'), { autoFocus: true })}<Field label={t('ধরন', 'Kind')}><Choose value={f.kind} onChange={(kind) => setF({ ...f, kind })} of={['company', 'depot', 'wholesaler', 'neighbour'].map((k) => [k, supplierKind(k)] as [string, string])} /></Field>{text('rep_name', t('প্রতিনিধি', 'Representative'))}{text('phone', t('ফোন', 'Phone'), { inputMode: 'tel' })}{text('licence_no', t('লাইসেন্স নম্বর', 'Licence number'))}</div>
      <div><span className="small soft">{t('কোন দিন আসেন', 'Comes on')}</span><div className="row wrap">{DAYS().map((name, i) => <Check key={i} on={f.visit_days.includes(i)} onChange={(v) => setF({ ...f, visit_days: v ? [...f.visit_days, i].sort() : f.visit_days.filter((x: number) => x !== i) })}>{name}</Check>)}</div></div>
      <h3>{t('টাকার শর্ত', 'Terms of payment')}</h3><div className="fields">{num('credit_days', t('বাকি কত দিন', 'Days of credit'))}<Field label={t('আগাম দিলে ছাড় %', 'Early payment %')}><Percent value={f.early_bp} onChange={(early_bp) => setF({ ...f, early_bp })} /></Field>{num('early_days', t('কত দিনের মধ্যে', 'Within days'))}{num('lead_days', t('অর্ডারের কত দিনে আসে', 'Delivers in days'))}</div>
      <h3>{t('মেয়াদোত্তীর্ণ মাল ফেরতের শর্ত', 'Terms of expiry returns')}</h3><div className="fields">{num('return_before_days', t('মেয়াদের কত দিন আগে থেকে', 'From days before expiry'))}{num('return_after_days', t('মেয়াদের কত দিন পর পর্যন্ত', 'Until days after'))}<Field label={t('দামের কত % ফেরত দেয়', 'Pays back %')}><Percent value={f.return_bp} onChange={(return_bp) => setF({ ...f, return_bp })} /></Field></div>
      {s && <Check on={!!f.active} onChange={(v) => setF({ ...f, active: v ? 1 : 0 })}>{t('এখান থেকে কেনা হয়', 'We buy from here')}</Check>}
      <Problem error={work.error} />
    </Dialog>
  )
}

// ---------------------------------------------------------------------- F076

function Debts() {
  const of = useLoad<{ debts: Debt[]; week: number; cheques: Cheque[] }>('debts')
  const [pay, setPay] = useState<Debt | null>(null)
  const work = useWork()
  const d = today()
  const cheque = async (c: Cheque, to: 'passed' | 'returned') => { if (await ask({ title: to === 'passed' ? t('চেক পাস হয়েছে?', 'Has the cheque passed?') : t('চেক ফেরত এসেছে?', 'Was the cheque returned?'), text: `${c.name}, ${c.cheque_no}, ${taka(c.amount)}`, yes: to === 'passed' ? t('পাস হয়েছে', 'It passed') : t('ফেরত এসেছে', 'It came back'), stop: to === 'returned' })) await work.run(async () => { await post(`cheques/${c.id}`, { to }); of.again() }) }
  return (
    <Show of={of}>{(a) => <div className="col">
      <Problem error={work.error} />
      {a.debts.length > 0 && <p style={{ fontSize: 'var(--t18)' }}>{t('এই সপ্তাহে দিতে হবে', 'To pay this week')} <b>{taka(a.week)}</b></p>}
      {!a.debts.length ? <Empty title={t('কারও কাছে দেনা নেই', 'Nothing is owed')} /> : <Table head={[t('কোম্পানি', 'Company'), t('চালান', 'Invoice'), t('দেওয়ার দিন', 'Due'), { n: t('বাকি', 'Left') }, '']}>{a.debts.map((x) => <tr key={x.id}><td className={`mark ${x.late ? 'm-red' : ''}`}>{x.name}</td><td className="drug">{x.invoice_no}</td><td className={x.late ? 'red' : ''}>{date(x.due_on)}{x.late > 0 && <span className="small"> {t(`${n(x.late)} দিন পার`, `${x.late} days late`)}</span>}{x.due_on === d && <span className="small amber"> {t('আজ', 'today')}</span>}</td><td className="num">{taka(x.left)}{x.early > 0 && <div className="small soft">{t(`এখন দিলে ${taka(x.early)} ছাড়`, `${taka(x.early)} off if paid now`)}</div>}</td><td className="num">{may('supplier.pay') && <Btn small onClick={() => setPay(x)}>{t('দিন', 'Pay')}</Btn>}</td></tr>)}</Table>}
      {a.cheques.length > 0 && <section><h2 style={{ margin: '10px 0' }}>{t('যে চেক এখনো পাস হয়নি', 'Cheques not yet passed')}</h2><Table head={[t('কোম্পানি', 'Company'), t('চেক', 'Cheque'), t('তারিখ', 'Date'), { n: t('টাকা', 'Amount') }, '']}>{a.cheques.map((c) => <tr key={c.id}><td>{c.name}</td><td>{c.cheque_no}</td><td>{date(c.cheque_on)}</td><td className="num">{taka(c.amount)}</td><td>{may('supplier.pay') && <span className="row" style={{ justifyContent: 'flex-end' }}><Btn small onClick={() => cheque(c, 'passed')}>{t('পাস', 'Passed')}</Btn><Btn small bare onClick={() => cheque(c, 'returned')}>{t('ফেরত', 'Returned')}</Btn></span>}</td></tr>)}</Table></section>}
      {pay && <PaySupplier id={pay.supplier_id} name={pay.name} owed={a.debts.filter((x) => x.supplier_id === pay.supplier_id).reduce((s, x) => s + x.left, 0)} one={pay} onClose={() => setPay(null)} onDone={() => { setPay(null); of.again() }} />}
    </div>}</Show>
  )
}

export function PaySupplier({ id, name, owed, one, onClose, onDone }: { id: number; name: string; owed: number; one?: Debt; onClose: () => void; onDone: () => void }) {
  const [amount, setAmount] = useState<number | null>(one ? one.left - one.early : null)
  const [early, setEarly] = useState<number | null>(one?.early ?? 0)
  const [how, setHow] = useState<'money' | 'cheque'>('money')
  const [account, setAccount] = useState<number | null>(null)
  const [no, setNo] = useState('')
  const [on, setOn] = useState<string | null>(today())
  const work = useWork()
  const save = () => work.run(async () => { const a = await post<{ owed: number }>('debts/pay', { supplier_id: id, amount, early_discount: early ?? 0, money_account_id: account, covers: one ? [one.id] : [], ...(how === 'cheque' ? { cheque_no: no, cheque_on: on } : {}) }); say(t(`দেওয়া হলো। বাকি ${taka(a.owed)}।`, `Paid. ${taka(a.owed)} is left.`)); onDone() })
  return (
    <Dialog title={t(`${name}-কে টাকা`, `Pay ${name}`)} onClose={onClose} onSubmit={save} foot={<Btn main type="submit" disabled={!amount || amount + (early ?? 0) > owed || (how === 'cheque' && !no.trim()) || work.busy}>{t('দেওয়া হলো', 'Paid')} {amount ? taka(amount) : ''}</Btn>}>
      <p>{t('মোট দেনা', 'Owed in all')} <b>{taka(owed)}</b>{one && <span className="soft">, {t('এই চালানে', 'on this invoice')} {taka(one.left)}</span>}</p>
      <div className="fields"><Field label={t('কত দিলেন', 'Amount')}><Money value={amount} onChange={setAmount} autoFocus /></Field><Field label={t('আগাম দেওয়ার ছাড়', 'Early payment discount')}><Money value={early} onChange={setEarly} /></Field></div>
      <Pick label={t('কীভাবে', 'How')} value={how} onChange={setHow} of={[['money', t('নগদ, ব্যাংক বা MFS', 'Cash, bank or MFS')], ['cheque', t('চেক', 'Cheque')]]} />
      <FromAccount key={how} value={account} onChange={setAccount} kinds={how === 'cheque' ? ['bank'] : undefined} />
      {how === 'cheque' && <div className="fields"><Field label={t('চেক নম্বর', 'Cheque number')}><Text value={no} onChange={setNo} /></Field><Field label={t('চেকের তারিখ', 'Date on it')}><Day value={on} onChange={setOn} /></Field></div>}
      <Problem error={work.error} />
    </Dialog>
  )
}
