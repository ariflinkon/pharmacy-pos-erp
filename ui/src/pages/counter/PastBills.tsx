import { useState } from 'react'
import { type ApiError, get, post } from '../../lib/api'
import * as bills from '../../lib/bills'
import { products } from '../../lib/data'
import { mmyy, n, showQty, t, taka, time } from '../../lib/lang'
import { methodName, printLabels, printMemo } from '../../lib/print'
import { go, query } from '../../lib/route'
import { has, may, useSession } from '../../lib/session'
import { shareMemo } from '../../lib/share'
import type { Memo } from '../../lib/types'
import { Btn, Check, Choose, Dialog, Empty, Field, Go, Head, Money, Problem, say, sayError, Show, Table, Text, useLater, useLoad, useWork, Whole } from '../../ui/kit'
import { Day, file, Filter } from '../../ui/more'
import { NewFeedback } from '../owner/Today'
import { labelsOf } from './Pay'

interface Row { id: number; memo_no: string; state: string; total: number; refunded: number; customer_name: string | null; seller: { staff?: string }; at: string; offline: number }
const STATE = (s: string) => ({ paid: t('ওষুধ দেওয়া বাকি', 'not handed over'), part_back: t('কিছু ফেরত', 'part returned'), back: t('সব ফেরত', 'returned'), void: t('বাতিল', 'cancelled') })[s] ?? ''

/** F021 to F024: find a bill by memo, phone or batch, print it again, sell the same again, take things back. */
export function PastBills() {
  const [find, setFind] = useState(query('q') ?? '')
  const [day, setDay] = useState<string | null>(useSession.getState().me!.day)
  const q = useLater(find.trim())
  const of = useLoad<{ bills: Row[] }>('bills', q.length > 2 ? { q } : { day })
  const [open, setOpen] = useState<number | null>(Number(query('id')) || null)
  return (
    <div className="page">
      <Head title={t('আগের বিল', 'Past bills')}><Filter value={find} onChange={setFind} label={t('মেমো, ফোন বা ব্যাচ নম্বর', 'Memo, phone or batch')} /><span style={{ width: 130 }}><Day value={day} onChange={(d) => { setDay(d); setFind('') }} aria-label={t('দিন', 'Day')} /></span></Head>
      <Show of={of}>{(d) => (!d.bills.length ? <Empty title={q ? t('এই খোঁজে কোনো বিল নেই', 'No bill found') : t('এই দিনে কোনো বিল নেই', 'No bills on this day')} />
        : <Table head={[t('মেমো', 'Memo'), t('সময়', 'Time'), t('ক্রেতা', 'Customer'), t('কে বিক্রি করেছেন', 'Sold by'), { n: t('টাকা', 'Amount') }]}>{d.bills.map((b) => <Go key={b.id} selected={b.id === open} onOpen={() => setOpen(b.id)}><td className="drug">{b.memo_no}</td><td className="small">{time(b.at)}{!!b.offline && <span className="soft"> {t('অফলাইনে', 'offline')}</span>}</td><td>{b.customer_name}</td><td>{b.seller?.staff}</td><td className="num"><span style={b.state === 'void' ? { textDecoration: 'line-through' } : undefined}>{taka(b.total)}</span>{STATE(b.state) && <div className="small amber">{STATE(b.state)}{b.state === 'part_back' && ` ${taka(b.refunded)}`}</div>}</td></Go>)}</Table>)}</Show>
      {open && <One id={open} onClose={() => setOpen(null)} onChanged={of.again} />}
    </div>
  )
}

function One({ id, onClose, onChanged }: { id: number; onClose: () => void; onChanged: () => void }) {
  const of = useLoad<Memo & { branch_id: number; offline: boolean }>(`bills/${id}`)
  const [what, setWhat] = useState<'back' | 'void' | 'send' | 'said' | null>(null)
  const m = of.data
  const again = async () => {
    try {
      const a = await get<{ lines: { product_id: number; name: string; qty: number; have: number; stopped: boolean; dose: any }[]; customer_id: number | null }>(`bills/${id}/again`)
      const good = a.lines.filter((l) => products.has(l.product_id) && !l.stopped && l.have > 0)
      const less = a.lines.filter((l) => !good.includes(l) || l.have < l.qty)
      if (!good.length) return say(t('এগুলোর কোনোটি এখন মজুদে নেই।', 'None of these is in stock now.'), { stop: true })
      bills.addBill({ ...bills.newBill(), customer: a.customer_id ? { id: a.customer_id, name: m?.customer_name ?? null, phone: null } : null, lines: good.map((l) => ({ id: bills.uuid(), product: l.product_id, qty: Math.min(l.qty, l.have), dose: l.dose ?? undefined })) })
      if (less.length) say(t(`কম বা নেই: ${less.map((l) => l.name).join(', ')}`, `Short or missing: ${less.map((l) => l.name).join(', ')}`), { stop: true })
      go('counter')
    } catch (e) { sayError(e) }
  }
  const print = (width?: number) => { void post(`bills/${id}/printed`).catch(() => undefined); void printMemo(m!, width, true) }
  const alive = m && ['paid', 'given', 'part_back'].includes(m.state)
  const done = () => { setWhat(null); of.again(); onChanged() }
  return (
    <Dialog title={<span className="row"><span className="drug">{m?.memo_no ?? ''}</span>{m && STATE(m.state) && <span className="amber small">{STATE(m.state)}</span>}</span>} wide onClose={onClose}>
      <Show of={of}>{(b) => <>
        <p className="soft">{time(b.at)}, {b.seller?.staff}{b.seller?.cashier && b.seller.cashier !== b.seller.staff && t(`, টাকা নিয়েছেন ${b.seller.cashier}`, `, paid to ${b.seller.cashier}`)}{b.customer_name && `, ${b.customer_name}`}</p>
        <Table head={[t('ওষুধ', 'Medicine'), t('ব্যাচ ও মেয়াদ', 'Batch and expiry'), { n: t('পরিমাণ', 'Quantity') }, { n: t('টাকা', 'Amount') }]}>{b.lines.map((l) => <tr key={l.no}><td><span className="drug">{l.was.name}</span> <span className="strength">{l.was.strength}</span></td><td className="drug small">{l.was.batch} {l.was.exp && mmyy(l.was.exp)}</td><td className="num">{showQty(l.qty, l.was.strip, l.was.form)}{l.returned > 0 && <div className="small amber">{t('ফেরত', 'returned')} {showQty(l.returned, l.was.strip, l.was.form)}</div>}</td><td className="num">{taka(l.net)}</td></tr>)}</Table>
        <div className="row wrap"><span className="grow">{b.payments.map((p, i) => <span key={i} className="soft">{methodName(p.method)} {taka(p.amount)}{p.trx_id && <span className="drug"> {p.trx_id}</span>}  </span>)}</span><b style={{ fontSize: 'var(--t24)' }}>{taka(b.total)}</b></div>
        {b.void_reason && <p className="warn">{t('বাতিলের কারণ', 'Why it was cancelled')}: {b.void_reason}</p>}
        <div className="row wrap"><Btn onClick={() => print()}>{t('মেমো ছাপুন', 'Print memo')}</Btn><Btn onClick={() => print(210)}>A4</Btn>{labelsOf(b).length > 0 && <Btn onClick={() => printLabels(labelsOf(b))}>{t('নিয়মের লেবেল', 'Dose labels')}</Btn>}{b.kind === 'wholesale' && <Btn onClick={() => file(`bills/${id}/challan`).catch(sayError)}>{t('চালান', 'Challan')}</Btn>}{has('share') && <Btn onClick={() => shareMemo(b).catch(sayError)}>{t('মেমো পাঠান', 'Send the memo')}</Btn>}{may('sell') && <Btn onClick={again}>{t('আবার একই বিল', 'Same again')}</Btn>}</div>
        <div className="row wrap">{alive && may('undo.ask') && <Btn onClick={() => setWhat('back')}>{t('ওষুধ ফেরত নিন', 'Take medicine back')}</Btn>}{alive && may('undo.ask') && b.refunded === 0 && <Btn stop onClick={() => setWhat('void')}>{t('পুরো বিল বাতিল', 'Cancel the bill')}</Btn>}{alive && may('deliver') && useSession.getState().me!.package.allows.delivery !== false && <Btn onClick={() => setWhat('send')}>{t('বাসায় পাঠান', 'Deliver')}</Btn>}{may('sell') && <Btn bare onClick={() => setWhat('said')}>{t('ক্রেতার কথা লিখুন', 'Write what the customer said')}</Btn>}</div>
      </>}</Show>
      {m && (what === 'back' || what === 'void') && <Back memo={m} whole={what === 'void'} onClose={() => setWhat(null)} onDone={done} />}
      {m && what === 'send' && <Send memo={m} onClose={() => setWhat(null)} onDone={() => { setWhat(null); go('counter/delivery') }} />}
      {m && what === 'said' && <NewFeedback memo={m.memo_no} onClose={() => setWhat(null)} onDone={() => setWhat(null)} />}
    </Dialog>
  )
}

function Back({ memo, whole, onClose, onDone }: { memo: Memo; whole: boolean; onClose: () => void; onDone: () => void }) {
  const [qty, setQty] = useState<Record<number, number | null>>({})
  const [opened, setOpened] = useState<number[]>([])
  const [reason, setReason] = useState('')
  const [never, setNever] = useState(false)
  const [method, setMethod] = useState(memo.payments.find((p) => p.method !== 'due')?.method ?? 'cash')
  const [trx, setTrx] = useState('')
  const [asked, setAsked] = useState<number | null>(null)
  const [uuid] = useState(bills.uuid)
  const work = useWork()
  const wants = (work.error as ApiError | null)?.code === 'NEEDS_APPROVAL' ? ((work.error as ApiError).data.ask as { kind: string; amount: number; summary: string }) : null
  const lines = Object.entries(qty).filter(([, q]) => q).map(([id, q]) => ({ line_id: Number(id), qty: q, opened: opened.includes(Number(id)) }))
  const send = () => work.run(async () => {
    const a = await post('returns', { uuid, bill_id: memo.id, kind: whole ? 'void' : 'back', reason, method, trx_id: trx || undefined, never_left: never, lines: whole ? undefined : lines, approval: asked ?? undefined })
    say(t(`${taka(a.amount)} ফেরত দিন।`, `Give back ${taka(a.amount)}.`))
    onDone()
  })
  const askOwner = () => work.run(async () => { const a = await post<{ id: number }>('approvals', { ...wants, reason }); setAsked(a.id); say(t('মালিকের কাছে গেছে। তিনি হ্যাঁ বললে আবার চাপুন।', 'Sent to the owner. Press again once it is allowed.')) })
  return (
    <Dialog title={whole ? t(`${memo.memo_no} বাতিল`, `Cancel ${memo.memo_no}`) : t('কী ফেরত এলো', 'What comes back')} wide onClose={onClose} onSubmit={send} foot={<Btn main={!whole} stop={whole} type="submit" disabled={work.busy || !reason.trim() || (!whole && !lines.length)}>{whole ? t('বিল বাতিল করুন', 'Cancel the bill') : t('ফেরত নিন', 'Take back')}</Btn>}>
      {!whole && <Table head={[t('ওষুধ', 'Medicine'), { n: t('নেওয়া যাবে', 'At most') }, t('কয়টি ফেরত', 'How many'), '']}>{memo.lines.filter((l) => l.qty > l.returned && l.was.kind !== 'service').map((l) => <tr key={l.id}><td><span className="drug">{l.was.name}</span> <span className="strength">{l.was.strength}</span></td><td className="num">{n(l.qty - l.returned)}</td><td style={{ width: 100 }}><Whole value={qty[l.id!] ?? null} onChange={(v) => setQty({ ...qty, [l.id!]: v === null ? null : Math.min(v, l.qty - l.returned) })} aria-label={t('কয়টি ফেরত', 'How many')} /></td><td><Check on={opened.includes(l.id!)} onChange={(v) => setOpened(v ? [...opened, l.id!] : opened.filter((x) => x !== l.id))}>{t('খোলা বা কাটা', 'opened or cut')}</Check></td></tr>)}</Table>}
      {!whole && <p className="small soft">{t('পুরো বন্ধ পাতা তাকে ফেরে। খোলা, কাটা বা ফ্রিজের ওষুধ আলাদা রাখা হয়, আবার বিক্রি হয় না।', 'Only whole closed strips go back on the shelf. Opened, cut or fridge medicine is kept apart and not sold again.')}</p>}
      {whole && <Check on={never} onChange={setNever}>{t('ওষুধ দোকান থেকে বেরই হয়নি', 'The medicine never left the shop')}<div className="small soft">{t('তাহলে সব সরাসরি তাকে ফিরবে', 'Then all of it goes straight back on the shelf')}</div></Check>}
      <Field label={t('কারণ', 'Reason')}><Text value={reason} onChange={setReason} /></Field>
      <div className="fields"><Field label={t('টাকা কীভাবে ফেরত', 'Give back by')} hint={t('এই বিলে বাকি থাকলে আগে সেটি কমে', 'What is still owed on this bill goes first')}><Choose value={method} onChange={setMethod} of={['cash', 'bkash', 'nagad', 'rocket', 'card'].map((x) => [x, methodName(x)] as [string, string])} /></Field>{method !== 'cash' && <Field label="TrxID"><Text value={trx} onChange={setTrx} /></Field>}</div>
      <Problem error={work.error} />{wants && !asked && <div><Btn onClick={askOwner} disabled={!reason.trim()}>{t('মালিকের অনুমতি চান', 'Ask the owner')}</Btn></div>}
    </Dialog>
  )
}

function Send({ memo, onClose, onDone }: { memo: Memo; onClose: () => void; onDone: () => void }) {
  const due = memo.payments.filter((p) => p.method === 'due').reduce((s, p) => s + p.amount, 0)
  const [f, setF] = useState({ name: memo.customer_name ?? '', phone: '', address: '', collect: due as number | null, note: '' })
  const work = useWork()
  return (
    <Dialog title={t('বাসায় পাঠান', 'Deliver')} onClose={onClose} onSubmit={() => work.run(async () => { await post('deliveries', { ...f, bill_id: memo.id }); onDone() })} foot={<Btn main type="submit" disabled={work.busy || !f.name.trim() || !f.phone.trim() || !f.address.trim()}>{t('ডেলিভারিতে দিন', 'Make a delivery')}</Btn>}>
      <div className="fields"><Field label={t('নাম', 'Name')}><Text value={f.name} onChange={(name) => setF({ ...f, name })} autoFocus /></Field><Field label={t('ফোন', 'Phone')}><Text value={f.phone} onChange={(phone) => setF({ ...f, phone })} inputMode="tel" /></Field></div>
      <Field label={t('ঠিকানা', 'Address')}><Text value={f.address} onChange={(address) => setF({ ...f, address })} /></Field>
      {due > 0 && <Field label={t('দরজায় নিতে হবে', 'To collect at the door')} hint={t(`এই বিলে বাকি ${taka(due)}`, `Open on this bill ${taka(due)}`)}><Money value={f.collect} onChange={(collect) => setF({ ...f, collect })} /></Field>}
      <Field label={t('রাইডারকে কিছু বলার আছে', 'For the rider')} hint={t('ওষুধের নাম লিখবেন না', 'No names of medicines')}><Text value={f.note} onChange={(note) => setF({ ...f, note })} /></Field><Problem error={work.error} />
    </Dialog>
  )
}
