import { useState } from 'react'
import { patch, post } from '../../lib/api'
import { uuid } from '../../lib/bills'
import { date, n, t, taka } from '../../lib/lang'
import { esc, methodName, paper, printHtml } from '../../lib/print'
import { go, query } from '../../lib/route'
import { useSession } from '../../lib/session'
import { tell } from '../../lib/share'
import { Btn, Choose, Dialog, Empty, Field, Go, Head, Money, Pick, Problem, say, sayError, Show, Table, Text, useLoad, useWork } from '../../ui/kit'
import { Day, file, Filter, today } from '../../ui/more'
import { AGE, Ages, type AgesOf } from './Ages'

interface Plan { on: string; amount: number }
interface C { id: number; name: string | null; phone: string | null; kind: string; balance: number; credit_limit: number; ages: AgesOf; plan: Plan[] | null; instalments: Plan[] | null }

/** F091: everybody who owes, the oldest money first. */
export function Dues() {
  const of = useLoad<{ customers: C[] }>('customers/dues')
  const [find, setFind] = useState('')
  const [by, setBy] = useState<'old' | 'most'>('old')
  const [open, setOpen] = useState<number | null>(Number(query('id')) || null)
  const all = of.data?.customers ?? []
  const sum = all.reduce<AgesOf>((s, c) => ({ d7: s.d7 + c.ages.d7, d15: s.d15 + c.ages.d15, d30: s.d30 + c.ages.d30, older: s.older + c.ages.older }), { d7: 0, d15: 0, d30: 0, older: 0 })
  const rows = all.filter((c) => !find.trim() || `${c.name ?? ''} ${c.phone ?? ''}`.toLowerCase().includes(find.trim().toLowerCase())).sort((a, b) => (by === 'most' ? b.balance - a.balance : b.ages.older - a.ages.older || b.ages.d30 - a.ages.d30 || b.balance - a.balance))
  const one = all.find((c) => c.id === open)
  return (
    <div className="page">
      <Head title={t('ক্রেতার বাকি', 'Customer dues')}><Filter value={find} onChange={setFind} label={t('নাম বা ফোন', 'Name or phone')} /><Choose aria-label={t('সাজান', 'Sort')} value={by} onChange={setBy} of={[['old', t('পুরোনো বাকি আগে', 'Oldest first')], ['most', t('বেশি বাকি আগে', 'Largest first')]]} /></Head>
      <Show of={of}>{() => (!all.length ? <Empty title={t('কারও কাছে বাকি নেই', 'Nobody owes anything')}><p>{t('কাউন্টারে "বাকি" দিয়ে বিল করলে এখানে আসে।', 'Bills sold on credit at the counter come here.')}</p></Empty> : <div className="col">
        <div className="sheet pad"><Ages ages={sum} total={all.reduce((s, c) => s + c.balance, 0)} /></div>
        <Table head={[t('ক্রেতা', 'Customer'), ...AGE.map(([, name]) => ({ n: name() })), { n: t('মোট', 'Total') }]}>{rows.map((c) => { const late = c.plan?.find((p) => p.on < today()); return <Go key={c.id} onOpen={() => setOpen(c.id)}><td>{c.name ?? <span className="soft">{t('নাম নেই', 'no name')}</span>}<div className="small soft">{n(c.phone ?? '')}{late && <span className="amber"> {t(`কিস্তি ছিল ${date(late.on)}`, `instalment was due ${date(late.on)}`)}</span>}</div></td>{AGE.map(([k]) => <td key={k} className={`num ${k === 'older' && c.ages[k] ? 'amber' : ''}`}>{c.ages[k] ? taka(c.ages[k]) : ''}</td>)}<td className="num strong">{taka(c.balance)}</td></Go> })}</Table></div>)}</Show>
      {one && <OneDue c={one} onClose={() => setOpen(null)} onDone={() => { setOpen(null); of.again() }} />}
    </div>
  )
}

function OneDue({ c, onClose, onDone }: { c: C; onClose: () => void; onDone: () => void }) {
  const [id] = useState(uuid)
  const [amount, setAmount] = useState<number | null>(null)
  const [method, setMethod] = useState('cash')
  const [trx, setTrx] = useState('')
  const [plan, setPlan] = useState<Plan[] | null>(null)
  const work = useWork()
  const shop = useSession((s) => s.me!.shop.name)
  const month = today().slice(0, 7)
  const take = () => work.run(async () => {
    await post('dues', { uuid: id, customer_id: c.id, amount, method, trx_id: trx.replace(/\s/g, '').toUpperCase() || undefined })
    const left = c.balance - amount!
    say(left < 0 ? t(`নেওয়া হলো। ${taka(-left)} জমা রইল।`, `Taken. ${taka(-left)} stays as an advance.`) : t(`নেওয়া হলো। বাকি রইল ${taka(left)}।`, `Taken. ${taka(left)} is left.`), { does: t('রসিদ ছাপুন', 'Print a receipt'), do: () => printHtml(`<div class="c"><b>${esc(shop)}</b><p>${t('বাকি আদায়ের রসিদ', 'Receipt')}</p></div><br><p>${esc(c.name ?? c.phone ?? '')}<br>${date(today())}, ${methodName(method)}</p><p style="font-size:18px"><b>${taka(amount!)}</b></p><p>${t('এখন বাকি', 'Still owed')} ${taka(Math.max(0, left))}</p>`, paper(80)) })
    onDone()
  })
  return (
    <Dialog title={c.name ?? n(c.phone ?? '')} onClose={onClose} onSubmit={take} foot={<><Btn onClick={() => tell('due', { customer_id: c.id }).catch(sayError)}>{t('মনে করান', 'Remind')}</Btn>{c.kind === 'institution' && <Btn onClick={() => file(`customers/${c.id}/monthly?month=${month}`).catch(sayError)}>{t('এ মাসের বিল (PDF)', 'Bill of this month')}</Btn>}<Btn main type="submit" disabled={!amount || work.busy}>{amount ? t(`${taka(amount)} নিলাম`, `Take ${taka(amount)}`) : t('টাকা নিন', 'Take money')}</Btn></>}>
      <Ages ages={c.ages} total={c.balance} limit={c.credit_limit} />
      <Field label={t('কত টাকা দিলেন', 'Amount')}><Money value={amount} onChange={setAmount} autoFocus /></Field>
      <div className="row wrap"><Btn small onClick={() => setAmount(c.balance)}>{t('সব', 'All')} {taka(c.balance)}</Btn></div>
      <Pick label={t('কীভাবে', 'How')} value={method} onChange={setMethod} of={['cash', 'bkash', 'nagad', 'rocket', 'card'].map((m) => [m, methodName(m)] as [string, string])} />
      {['bkash', 'nagad', 'rocket'].includes(method) && <Field label="TrxID"><Text value={trx} onChange={setTrx} style={{ fontFamily: 'var(--drug)' }} /></Field>}
      <p className="small soft">{t('সবচেয়ে পুরোনো বিল আগে শোধ হয়।', 'The oldest bill is paid first.')} <button type="button" className="btn bare small" onClick={() => go(`rx/people?id=${c.id}`)}>{t('ক্রেতার পাতা', 'The customer')}</button></p>
      {plan === null ? <div className="row"><span className="grow small">{c.plan?.length ? c.plan.map((p) => `${date(p.on)}: ${taka(p.amount)}`).join(', ') : ''}</span><Btn small bare onClick={() => setPlan(c.plan ?? [{ on: today(), amount: c.balance }])}>{t('কিস্তি ঠিক করুন', 'Set instalments')}</Btn></div>
        : <div className="sheet pad col">{plan.map((p, i) => <div key={i} className="row"><span style={{ width: 120 }}><Day value={p.on} onChange={(on) => on && setPlan(plan.map((x, k) => (k === i ? { ...x, on } : x)))} /></span><span className="grow"><Money value={p.amount} onChange={(v) => setPlan(plan.map((x, k) => (k === i ? { ...x, amount: v ?? 0 } : x)))} aria-label={t('কিস্তি', 'Instalment')} /></span><button type="button" className="x" aria-label={t('সরান', 'Remove')} onClick={() => setPlan(plan.filter((_, k) => k !== i))}>×</button></div>)}
          <div className="row"><Btn small onClick={() => setPlan([...plan, { on: today(), amount: 0 }])}>{t('আরেক কিস্তি', 'Another')}</Btn><Btn small onClick={() => work.run(async () => { await patch(`customers/${c.id}`, { instalments: plan.filter((p) => p.amount).sort((a, b) => (a.on < b.on ? -1 : 1)) }); onDone() })}>{t('কিস্তি রাখুন', 'Keep the plan')}</Btn></div></div>}
      <Problem error={work.error} />
    </Dialog>
  )
}
