import { useEffect, useState } from 'react'
import { get, Offline, post } from '../../lib/api'
import { uuid } from '../../lib/bills'
import { now, setMeta, useData } from '../../lib/data'
import { t, taka } from '../../lib/lang'
import { may, setting } from '../../lib/session'
import { queue } from '../../lib/sync'
import { Btn, Dialog, Field, Money, Problem, say, Text, useWork } from '../../ui/kit'
import type { ApiError } from '../../lib/api'

export function ShiftBar() {
  const shift = useData((s) => s.meta.shift)
  const [open, setOpen] = useState<'open' | 'close' | null>(null)
  if (!may('pay')) return null
  return (
    <section className="row" style={{ paddingTop: 6, paddingBottom: 6 }}>
      <span className={`grow small ${shift ? 'soft' : 'amber'}`}>{shift ? t('শিফট চলছে', 'Shift open') : t('শিফট খোলা হয়নি', 'No shift is open')}</span>
      <Btn small bare onClick={() => setOpen(shift ? 'close' : 'open')}>{shift ? t('শিফট বন্ধ', 'Close shift') : t('শিফট খুলুন', 'Open shift')}</Btn>
      {open === 'open' && <OpenShift onClose={() => setOpen(null)} />}
      {open === 'close' && shift && <CloseShift shift={shift} onClose={() => setOpen(null)} />}
    </section>
  )
}

export function OpenShift({ onClose }: { onClose: () => void }) {
  const [cash, setCash] = useState<number | null>(null)
  const work = useWork()
  useEffect(() => { get('shift').then((a) => a.last_cash !== null && setCash((c) => c ?? a.last_cash), () => undefined) }, [])
  const save = () => work.run(async () => {
    const id = uuid()
    try { const a = await post('shift', { cash: cash ?? 0, uuid: id }); await setMeta({ shift: { id: a.id, uuid: a.uuid } }) } catch (e) {
      if (!(e instanceof Offline)) throw e
      await queue({ uuid: id, type: 'shift.open', data: { cash: cash ?? 0 }, at: now(), title: t('শিফট খোলা', 'Shift opened') })
      await setMeta({ shift: { id: 0, uuid: id } })
    }
    onClose()
  })
  return (
    <Dialog title={t('শিফট খুলুন', 'Open a shift')} onClose={onClose} onSubmit={save} foot={<Btn main type="submit" disabled={work.busy || cash === null}>{t('খুলুন', 'Open')}</Btn>}>
      <Field label={t('বাক্সে এখন কত টাকা আছে', 'Money in the drawer now')}><Money value={cash} onChange={setCash} autoFocus /></Field>
      <Problem error={work.error} />
    </Dialog>
  )
}

const NOTES = [1000, 500, 200, 100, 50, 20, 10, 5, 2, 1]
export function CloseShift({ shift, onClose }: { shift: { id: number; uuid: string }; onClose: () => void }) {
  const [notes, setNotes] = useState<Record<number, string>>({})
  const [typed, setTyped] = useState<number | null>(null)
  const [other, setOther] = useState<Record<string, number | null>>({})
  const [reason, setReason] = useState('')
  const work = useWork()
  const fromNotes = NOTES.reduce((s, v) => s + v * 100 * (Number((notes[v] ?? '').replace(/[০-৯]/g, (d) => String(d.charCodeAt(0) - 0x9e6))) || 0), 0)
  const counted = typed ?? (fromNotes || null)
  const problem = work.error as ApiError | null
  const close = () => work.run(async () => {
    const body = { counted, other: Object.fromEntries(Object.entries(other).filter(([, v]) => v !== null)), reason: reason.trim() || null }
    try {
      const a = await post(`shift/${shift.id}/close`, body)
      say(a.difference ? t(`শিফট বন্ধ হলো। পার্থক্য ${taka(a.difference)}।`, `Shift closed. Difference ${taka(a.difference)}.`) : t('শিফট বন্ধ হলো, টাকা মিলেছে।', 'Shift closed, the money is right.'))
    } catch (e) {
      if (!(e instanceof Offline)) throw e
      await queue({ uuid: uuid(), type: 'shift.close', data: { shift: shift.uuid, ...body }, at: now(), title: t('শিফট বন্ধ', 'Shift closed') })
    }
    await setMeta({ shift: null })
    onClose()
  })
  return (
    <Dialog title={t('শিফট বন্ধ: আগে টাকা গুনুন', 'Close the shift: count the money first')} onClose={onClose} onSubmit={close} foot={<Btn main type="submit" disabled={counted === null || work.busy}>{t('গোনা শেষ, বন্ধ করুন', 'Counted, close it')}</Btn>}>
      {setting('closing_blind') !== false && <p className="soft">{t('হিসাবে কত থাকার কথা, তা গোনার পরে দেখা যাবে।', 'What there should be is shown after the count.')}</p>}
      <div style={{ display: 'grid', gridTemplateColumns: 'repeat(5, 1fr)', gap: 8 }}>{NOTES.map((v) => <Field key={v} label={`৳${t(String(v).replace(/\d/g, (d) => String.fromCharCode(0x9e6 + Number(d))), String(v))} ×`}><Text value={notes[v] ?? ''} inputMode="numeric" onChange={(x) => { setNotes({ ...notes, [v]: x }); setTyped(null) }} /></Field>)}</div>
      <Field label={t('মোট নগদ', 'Cash in all')}><Money value={counted} onChange={setTyped} style={{ fontSize: 'var(--t24)', textAlign: 'right' }} /></Field>
      <div className="fields">{([['bkash', 'bKash'], ['nagad', 'Nagad'], ['rocket', 'Rocket'], ['card', t('কার্ড', 'Card')]] as const).map(([k, name]) => <Field key={k} label={name}><Money value={other[k] ?? null} onChange={(v) => setOther({ ...other, [k]: v })} /></Field>)}</div>
      {problem?.code === 'DIFFERENCE' && <div className="warn"><p>{t('হিসাবে থাকার কথা', 'There should be')} <b>{taka(Number(problem.data.expected))}</b>, {t('পার্থক্য', 'difference')} <b>{taka(Number(problem.data.difference))}</b>.</p><Field label={t('কারণ', 'Reason')}><Text value={reason} onChange={setReason} autoFocus /></Field></div>}
      {problem?.code !== 'DIFFERENCE' && <Problem error={problem} />}
    </Dialog>
  )
}
