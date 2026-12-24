import { useEffect, useState } from 'react'
import { del, get, post } from '../../lib/api'
import * as bills from '../../lib/bills'
import { useBills } from '../../lib/bills'
import { n, t, taka, time } from '../../lib/lang'
import { sound } from '../../lib/sound'
import type { Bill, Memo } from '../../lib/types'
import { ask, Btn, Empty, Head, say, sayError, Show, useLoad } from '../../ui/kit'
import { Done, Pay } from './Pay'
import { ShiftBar } from './Shift'

interface Wait { id: number; uuid: string; token: string | null; state: string; total: number; seller: string; memo_no: string | null; at: string }

/** The bill of a seller as the cash desk opens it. */
export function fromDraft(uuid: string, token: string, d: any): Bill {
  return { ...bills.newBill(), uuid, token, kind: d.kind ?? 'retail', discount: d.discount ?? 0, discountBp: d.discount_bp ?? 0, customer: d.customer ?? null, patient: d.patient_id ? { id: d.patient_id, name: d.customer?.name ?? '', born: null, sex: null } : null, prescriptionId: d.prescription_id ?? null, rx: d.rx ?? null, coldPack: !!d.flags?.cold_pack,
    safety: Object.fromEntries((d.safety ?? []).map((s: any) => [s.rule, { reason: s.reason }])), lines: d.lines.map((l: any) => ({ id: bills.uuid(), product: l.product_id, qty: l.qty, batch: l.batch_id, batchReason: l.batch_reason, price: l.price, discountBp: l.discount_bp, dose: l.dose, insteadOf: l.instead_of })) }
}

/** F033 seen from the till: who brings the token pays here, and who has paid gets the medicine. */
export function CashDesk() {
  useBills()
  const of = useLoad<{ bills: Wait[] }>('waiting')
  const [open, setOpen] = useState<string | null>(null)
  const [memo, setMemo] = useState<Memo | null>(null)
  const bill = bills.useBills.getState().bills.find((b) => b.uuid === open)
  useEffect(() => { const i = setInterval(of.again, 5000); return () => clearInterval(i) }, [])
  const take = async (w: Wait) => { try { const a = await get(`waiting/${w.uuid}`); if (!bills.useBills.getState().bills.some((b) => b.uuid === w.uuid)) bills.addBill(fromDraft(w.uuid, w.token ?? '', a.draft)); setOpen(w.uuid) } catch (e) { sayError(e) } }
  const drop = async (w: Wait) => { if (await ask({ title: t(`টোকেন ${n(w.token ?? '')} বাদ দেবেন?`, `Drop token ${w.token}?`), yes: t('বাদ দিন', 'Drop'), stop: true })) del(`waiting/${w.uuid}`).then(of.again, sayError) }
  const give = (w: Wait) => post(`bills/${w.id}/give`).then(() => { sound('ok'); say(t('ওষুধ দেওয়া হলো।', 'Handed over.')); of.again() }, sayError)
  const lane = (title: string, rows: Wait[], empty: string, acts: (w: Wait) => React.ReactNode) => (
    <section className={rows.length ? '' : 'none'}><h2>{title} <span className="soft">{n(rows.length)}</span></h2>
      {rows.map((w) => <div key={w.id} className="lane-card" style={{ marginBottom: 8 }}><div className="row"><b className="grow" style={{ fontSize: 'var(--t24)' }}>{w.token ? n(w.token) : <span className="drug" style={{ fontSize: 'var(--t15)' }}>{w.memo_no}</span>}</b><b>{taka(w.total)}</b></div><div className="small soft">{w.seller}, {time(w.at)}</div><div className="row wrap">{acts(w)}</div></div>)}
      {!rows.length && <p className="small soft">{empty}</p>}</section>)
  return (
    <div className="page">
      <Head title={t('ক্যাশ ও হস্তান্তর', 'Cash desk')} /><ShiftBar />
      <Show of={of}>{(d) => (!d.bills.length ? <Empty title={t('কেউ অপেক্ষায় নেই', 'Nobody is waiting')}><p>{t('বিক্রেতা টোকেন দিলে এখানে আসে।', 'A bill comes here when a seller gives a token.')}</p></Empty> : <div className="lanes">
        {lane(t('টাকা নিতে হবে', 'To be paid'), d.bills.filter((b) => b.state !== 'paid'), t('কেউ নেই', 'None'), (w) => <><Btn main onClick={() => take(w)}>{t('টাকা নিন', 'Take payment')}</Btn><Btn bare onClick={() => drop(w)}>{t('বাদ', 'Drop')}</Btn></>)}
        {lane(t('ওষুধ দিতে হবে', 'To hand over'), d.bills.filter((b) => b.state === 'paid'), t('কেউ নেই', 'None'), (w) => <Btn main onClick={() => give(w)}>{t('ওষুধ দেওয়া হয়েছে', 'Handed over')}</Btn>)}
      </div>)}</Show>
      {bill && <Pay bill={bill} view={bills.view(bill)} onClose={() => { bills.closeBill(bill.uuid); setOpen(null) }} onDone={(m) => { setOpen(null); setMemo(m); of.again() }} />}
      {memo && <Done memo={memo} onClose={() => setMemo(null)} />}
    </div>
  )
}
