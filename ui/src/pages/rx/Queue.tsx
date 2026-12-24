import { useEffect, useState } from 'react'
import { get, post } from '../../lib/api'
import { addBill, newBill, uuid } from '../../lib/bills'
import { products } from '../../lib/data'
import { date, n, showQty, t, time } from '../../lib/lang'
import { qrSvg } from '../../lib/print'
import { go, query } from '../../lib/route'
import { may, setting } from '../../lib/session'
import type { Product } from '../../lib/types'
import { parseQty } from '../../domain/calc'
import { Drug } from '../../ui/Drug'
import { ask, Btn, Check, Choose, Dialog, Empty, Field, Go, Head, Problem, say, Show, Table, Text, useLater, useLoad, useWork, Whole } from '../../ui/kit'
import { Day, Files, FindProduct, type Kept, today } from '../../ui/more'
import { MEALS } from '../counter/Dialogs'
import { rxDo, rxState } from './words'

interface Row { id: number; state: string; state_note: string | null; patient_name: string; doctor_name: string; written_on: string; created_at: string; lines: number; left: number }
interface RxLine { id: number; product_id: number | null; written: string; dose: string | null; meal: string | null; days: number | null; qty: number; given: number; name: string | null; strength: string | null; form: string; schedule: string | null; cold: number; strip_size: number; box_size: number; generic: string | null }
interface Rx extends Row { next: string[]; bmdc: string | null; patient_id: number | null; customer_id: number | null; steps: { from: string | null; to: string; note: string | null; at: string; by: string }[]; files: Kept[]; lines: RxLine[] & number }

/** The order of work. What waits for somebody comes first. */
const LANES = ['received', 'matched', 'checked', 'ready', 'part', 'asked']

export function Queue() {
  const [all, setAll] = useState(false)
  const of = useLoad<{ prescriptions: Row[] }>('prescriptions', all ? { all: 1 } : undefined)
  const [open, setOpen] = useState<number | null>(Number(query('id')) || null)
  const [making, setMaking] = useState(false)
  useEffect(() => { const i = setInterval(of.again, 30000); return () => clearInterval(i) }, [all])
  return (
    <div className="page">
      <Head title={t('প্রেসক্রিপশনের সারি', 'Prescription queue')}><Check on={all} onChange={setAll}>{t('শেষ হওয়াগুলোও', 'Finished ones too')}</Check><Btn main onClick={() => setMaking(true)}>{t('প্রেসক্রিপশন তুলুন', 'New prescription')}</Btn></Head>
      <Show of={of}>{(d) => (!d.prescriptions.length ? <Empty title={t('কোনো প্রেসক্রিপশন অপেক্ষায় নেই', 'No prescription is waiting')}><p>{t('ছবি তুলে বা হাতে লিখে তুলুন। ফার্মাসিস্ট দেখে ঠিক করলে কাউন্টারে বিল হবে।', 'Take a picture or write it down. Once the pharmacist has checked it, it is billed at the counter.')}</p></Empty>
        : all ? <Table head={[t('রোগী', 'Patient'), t('চিকিৎসক', 'Doctor'), t('তারিখ', 'Date'), { n: t('ওষুধ', 'Items') }, t('অবস্থা', 'State')]}>{d.prescriptions.map((p) => <Go key={p.id} onOpen={() => setOpen(p.id)}><td>{p.patient_name}</td><td>{p.doctor_name}</td><td>{date(p.written_on)}</td><td className="num">{n(p.lines)}</td><td>{rxState(p.state)}{p.state_note && <span className="small soft">: {p.state_note}</span>}</td></Go>)}</Table>
          : <div className="lanes">{LANES.map((s) => { const rows = d.prescriptions.filter((p) => p.state === s).reverse(); return (
            <section key={s} className={rows.length ? '' : 'none'}><h2>{rxState(s)} <span className="soft">{n(rows.length)}</span></h2>
              {rows.map((p) => <button key={p.id} type="button" className="lane-card" onClick={() => setOpen(p.id)}><b>{p.patient_name}</b><span className="small">{p.doctor_name}</span><span className="small soft">{t(`${n(p.lines)}টি ওষুধ`, `${p.lines} items`)}{p.state === 'part' && t(`, বাকি ${n(p.left)}টি`, `, ${p.left} left`)}, {time(p.created_at)}</span>{p.state_note && <span className="small amber">{p.state_note}</span>}</button>)}
            </section>) })}</div>)}</Show>
      {making && <NewRx onClose={() => setMaking(false)} onMade={(id) => { setMaking(false); setOpen(id); of.again() }} />}
      {open && <OneRx id={open} onClose={() => { setOpen(null); of.again() }} />}
    </div>
  )
}

function NewRx({ onClose, onMade }: { onClose: () => void; onMade: (id: number) => void }) {
  const [key] = useState(uuid)
  const [f, setF] = useState({ doctor: '', bmdc: '', date: today() as string | null, patient: '' })
  const [who, setWho] = useState<{ customer: number; patient: number | null } | null>(null)
  const [doctors, setDoctors] = useState<{ name: string; bmdc: string | null }[]>([])
  const [people, setPeople] = useState<{ id: number; name: string | null; patients: { id: number; name: string }[] }[]>([])
  const [url, setUrl] = useState('')
  const [files, setFiles] = useState<number[]>([])
  const doctor = useLater(f.doctor)
  const patient = useLater(f.patient)
  const work = useWork()
  useEffect(() => { if (doctor.trim().length > 1) get('doctors', { q: doctor }).then((a) => setDoctors(a.doctors), () => undefined) }, [doctor])
  useEffect(() => { if (!who && patient.trim().length > 1 && may('customers')) get('customers', { q: patient }).then((a) => setPeople(a.customers), () => undefined); else setPeople([]) }, [patient, who])
  useEffect(() => {
    if (!url) return
    const i = setInterval(() => get<{ files: number[] }>('photos', { key }).then((a) => setFiles(a.files), () => undefined), 3000)
    return () => clearInterval(i)
  }, [url])
  const save = () => work.run(async () => { const a = await post<{ id: number }>('prescriptions', { ...f, customer_id: who?.customer, patient_id: who?.patient ?? undefined, files, lines: [] }); onMade(a.id) })
  return (
    <Dialog title={t('নতুন প্রেসক্রিপশন', 'New prescription')} onClose={onClose} onSubmit={save} foot={<Btn main type="submit" disabled={!f.doctor.trim() || !f.patient.trim() || !f.date || work.busy}>{t('তুলে ওষুধ মেলান', 'Save and match medicines')}</Btn>}>
      <Field label={t('রোগী (নাম বা ফোন)', 'Patient (name or phone)')}><Text value={f.patient} onChange={(patient) => { setF({ ...f, patient }); setWho(null) }} autoFocus /></Field>
      {people.length > 0 && <div className="row wrap">{people.slice(0, 5).flatMap((c) => (c.patients.length ? c.patients.map((p) => ({ c: c.id, p: p.id as number | null, name: p.name })) : [{ c: c.id, p: null, name: c.name ?? '' }])).map((x) => <Btn small key={`${x.c}-${x.p}`} onClick={() => { setWho({ customer: x.c, patient: x.p }); setF({ ...f, patient: x.name }) }}>{x.name}</Btn>)}</div>}
      <div className="fields">
        <Field label={t('চিকিৎসকের নাম', 'Doctor')}><Text value={f.doctor} list="rx-doctors" onChange={(v) => { const k = doctors.find((d) => d.name === v); setF({ ...f, doctor: v, bmdc: k?.bmdc ?? f.bmdc }) }} /><datalist id="rx-doctors">{doctors.map((d) => <option key={d.name + d.bmdc} value={d.name}>{d.bmdc}</option>)}</datalist></Field>
        <Field label={t('BMDC নম্বর', 'BMDC number')}><Text value={f.bmdc} onChange={(bmdc) => setF({ ...f, bmdc })} /></Field>
        <Field label={t('প্রেসক্রিপশনের তারিখ', 'Date on it')}><Day value={f.date} onChange={(date) => setF({ ...f, date })} /></Field>
      </div>
      {!url ? <div><Btn onClick={() => work.run(async () => setUrl((await post<{ url: string }>('links', { kind: 'camera', key })).url))}>{t('ফোন দিয়ে ছবি তুলুন', 'Take the picture with a phone')}</Btn> <span className="small soft">{t('পরে কম্পিউটার থেকেও ছবি যোগ করা যাবে।', 'A picture can also be added later from this computer.')}</span></div>
        : <div className="row"><span dangerouslySetInnerHTML={{ __html: qrSvg(url, 132) }} /><p>{files.length ? t(`${n(files.length)}টি ছবি এসেছে।`, `${files.length} pictures have come.`) : t('ফোনের ক্যামেরায় কোডটি ধরুন, ছবি তুলুন। ছবি এখানে চলে আসবে।', 'Point the camera of the phone at the code and take the picture. It comes here.')}</p></div>}
      <Problem error={work.error} />
    </Dialog>
  )
}

export function OneRx({ id, onClose }: { id: number; onClose: () => void }) {
  const of = useLoad<Rx>(`prescriptions/${id}`)
  const work = useWork()
  const [seen, setSeen] = useState<Guess[]>([])
  const [taken, setTaken] = useState<Guess | null>(null)
  const x = of.data
  const read = () => work.run(async () => {
    const a = await post<{ lines: Omit<Guess, 'key'>[] }>(`prescriptions/${id}/read`)
    setSeen(a.lines.map((l) => ({ ...l, key: uuid() })))
    if (!a.lines.length) say(t('ছবি থেকে কিছু পড়া যায়নি। হাতে লিখুন।', 'Nothing could be read. Write it by hand.'))
  })
  const line = (body: object) => work.run(async () => of.set(await post(`prescriptions/${id}/lines`, body)))
  const step = (to: string) => work.run(async () => {
    let note: string | null = null
    if (['asked', 'refused'].includes(to)) { note = await ask({ title: rxDo(to), reason: true, yes: t('লিখে রাখুন', 'Write it down'), stop: to === 'refused' }); if (!note) return }
    of.set(await post(`prescriptions/${id}/step`, { to, note }))
    say(rxState(to))
  })
  const bill = (x: Rx) => work.run(async () => {
    const c = x.customer_id && may('customers') ? await get(`customers/${x.customer_id}`) : null
    const lines = (x.lines as RxLine[]).filter((l) => l.product_id && l.qty > l.given)
    addBill({ ...newBill(), prescriptionId: x.id, customer: c ? { id: c.id, name: c.name, phone: c.phone, balance: c.balance, advance: c.advance, credit_limit: c.credit_limit, group_id: c.group_id, patients: c.patients } : null,
      patient: c?.patients.find((p: { id: number }) => p.id === x.patient_id) ?? null, rx: { doctor: x.doctor_name, bmdc: x.bmdc ?? '', date: x.written_on, patient: x.patient_name, qty: Object.fromEntries(lines.map((l) => [l.product_id!, l.qty - l.given])) },
      lines: lines.map((l) => ({ id: uuid(), product: l.product_id!, qty: l.qty - l.given, dose: l.dose ? { code: l.dose, per_day: [...l.dose].reduce((s, d) => s + Number(d), 0), days: l.days ?? undefined, meal: (l.meal ?? undefined) as 'after' | undefined } : undefined })) })
    go('counter')
  })
  const canEdit = !!x && ['received', 'matched', 'asked'].includes(x.state)
  const mine = (to: string) => !['part', 'given'].includes(to) && (may('rx.check') || !['checked', 'refused'].includes(to))
  return (
    <Dialog title={x ? <>{x.patient_name} <span className="soft">{x.doctor_name}, {date(x.written_on)}</span></> : ''} wide onClose={onClose} foot={x && <>
      {x.next.filter(mine).filter((s) => s === 'refused').map((s) => <Btn key={s} stop onClick={() => step(s)}>{rxDo(s)}</Btn>)}
      {x.next.filter(mine).filter((s) => ['asked', 'received'].includes(s)).map((s) => <Btn key={s} onClick={() => step(s)}>{rxDo(s)}</Btn>)}
      {x.next.filter(mine).filter((s) => ['matched', 'checked', 'ready'].includes(s)).map((s) => <Btn key={s} main disabled={work.busy || !(x.lines as RxLine[]).length} onClick={() => step(s)}>{rxDo(s)}</Btn>)}
      {['ready', 'part'].includes(x.state) && may('sell') && <Btn main onClick={() => bill(x)}>{t('কাউন্টারে বিল করুন', 'Bill it at the counter')}</Btn>}</>}>
      <Show of={of} rows={4}>{(x) => <>
        <p><b>{rxState(x.state)}</b>{x.state_note && <span className="amber">: {x.state_note}</span>}{x.bmdc && <span className="soft">. BMDC {x.bmdc}</span>}</p>
        <Files subject="prescription" id={x.id} files={x.files} again={of.again} label={t('প্রেসক্রিপশনের ছবি যোগ করুন', 'Add a picture of it')} />
        {(x.lines as RxLine[]).length > 0 && <Table head={[t('লেখা আছে', 'Written'), t('দোকানের ওষুধ', 'Medicine of the shop'), t('নিয়ম', 'How to take'), { n: t('কয়টি', 'How many') }, { n: t('দেওয়া', 'Given') }, ...(canEdit ? [''] : [])]}>{(x.lines as RxLine[]).map((l) => (
          <tr key={l.id}><td className="small">{l.written}</td><td>{l.name ? <><Drug p={{ name: l.name, strength: l.strength }} /><div className="small soft drug">{l.generic}</div></> : canEdit ? <div style={{ minWidth: 190 }}><FindProduct onPick={(p) => line({ line: l.id, product_id: p.id })} /></div> : <span className="amber">{t('মেলানো হয়নি', 'not matched')}</span>}</td>
            <td className="small">{l.dose ? n([...l.dose].join('+')) : ''}{l.days ? t(`, ${n(l.days)} দিন`, `, ${l.days} days`) : ''}{l.meal && l.dose ? `, ${MEALS().find((m) => m[0] === l.meal)?.[1] ?? ''}` : ''}</td><td className="num">{showQty(l.qty, l.strip_size ?? 1, l.form)}</td><td className="num">{l.given ? showQty(l.given, l.strip_size ?? 1, l.form) : ''}</td>
            {canEdit && <td className="num"><button type="button" className="x" aria-label={t('লাইন সরান', 'Remove the line')} onClick={() => line({ line: l.id, drop: true })}>×</button></td>}</tr>))}</Table>}
        {canEdit && setting('reader_on') && x.files.length > 0 && <div className="col">
          <div><Btn onClick={read} disabled={work.busy}>{t('ছবি থেকে পড়ুন', 'Read the picture')}</Btn> <span className="small soft">{t('প্রতিটি লাইন ছবির সঙ্গে মিলিয়ে একটি একটি করে নিন।', 'Compare each line with the picture and take them one by one.')}</span></div>
          {seen.length > 0 && <Table head={[t('পড়া হয়েছে', 'What was read'), t('নিয়ম', 'How to take'), t('কতটা নিশ্চিত', 'How certain'), '']}>{seen.map((g) => (
            <tr key={g.key}><td>{g.name} <b>{g.strength}</b></td><td>{[g.dose, g.days && t(`${n(g.days)} দিন`, `${g.days} days`), g.qty && t(`${n(g.qty)}টি`, `${g.qty} pieces`)].filter(Boolean).join(', ')}</td>
              <td className={g.sure != null && g.sure >= 0.9 ? '' : 'amber'}>{g.sure == null ? t('জানা নেই, মিলিয়ে দেখুন', 'Not known, compare it') : `${n(Math.round(g.sure * 100))}%`}</td>
              <td className="num"><Btn small onClick={() => { setTaken(g); setSeen(seen.filter((o) => o !== g)) }}>{t('নিচে বসান', 'Put it below')}</Btn> <button type="button" className="x" aria-label={t('বাদ দিন', 'Leave it out')} onClick={() => setSeen(seen.filter((o) => o !== g))}>×</button></td></tr>))}</Table>}
        </div>}
        {canEdit && <AddLine key={taken?.key ?? 'own'} from={taken} onAdd={line} />}
        <Problem error={work.error} />
        <details><summary>{t('কে কখন কী করেছেন', 'Who did what')}</summary>{x.steps.map((s, i) => <div key={i} className="small row"><span className="soft">{time(s.at)}</span><span>{rxState(s.to)}</span><span className="soft">{s.by}{s.note && `: ${s.note}`}</span></div>)}</details>
      </>}</Show>
    </Dialog>
  )
}

/** What the reading service thinks a line says. A person picks the medicine and adds the line. */
interface Guess { key: string; name?: string | null; strength?: string | null; dose?: string | number | null; days?: number | null; qty?: number | null; sure?: number | null }

function AddLine({ onAdd, from }: { onAdd: (l: object) => Promise<unknown>; from?: Guess | null }) {
  const [p, setP] = useState<Product | null>(null)
  const [written, setWritten] = useState([from?.name, from?.strength].filter(Boolean).join(' '))
  const [dose, setDose] = useState(String(from?.dose ?? ''))
  const [days, setDays] = useState<number | null>(from?.days ?? null)
  const [meal, setMeal] = useState<string>('after')
  const [qty, setQty] = useState(from?.qty ? String(from.qty) : '')
  const code = dose.replace(/[০-৯]/g, (d) => String(d.charCodeAt(0) - 0x09e6)).replace(/\D/g, '')
  const perDay = [...code].reduce((s, d) => s + Number(d), 0)
  const pieces = qty ? (parseQty(qty, p?.strip_size ?? 1, p?.box_size ?? 1)?.qty ?? 0) : perDay && days && (p?.strip_size ?? 1) > 1 ? perDay * days : 0
  const add = async () => { await onAdd({ product_id: p?.id, written, dose: code.length === 3 ? code : null, days, meal, qty: pieces }); setP(null); setWritten(''); setDose(''); setDays(null); setQty('') }
  return (
    <div className="sheet pad col">
      <div className="fields"><Field label={t('দোকানের ওষুধ', 'Medicine of the shop')}><FindProduct value={p} onPick={(x) => setP(products.get(x.id) ?? x)} /></Field><Field label={t('প্রেসক্রিপশনে যা লেখা', 'As written on it')}><Text value={written} onChange={setWritten} placeholder={p ? `${p.name} ${p.strength ?? ''}` : ''} /></Field></div>
      <div className="row wrap" style={{ alignItems: 'end' }}><span style={{ width: 110 }}><Field label={t('সকাল-দুপুর-রাত', 'Morning-noon-night')}><Text value={dose} onChange={setDose} placeholder={n('1-0-1')} /></Field></span><span style={{ width: 80 }}><Field label={t('দিন', 'Days')}><Whole value={days} onChange={setDays} /></Field></span><Field label={t('খাবার', 'Food')}><Choose value={meal} onChange={setMeal} of={MEALS() as [string, string][]} /></Field><span style={{ width: 100 }}><Field label={t('কয়টি', 'How many')}><Text value={qty} onChange={setQty} placeholder={pieces ? n(pieces) : ''} /></Field></span><Btn onClick={add} disabled={!pieces || (!p && !written.trim())}>{t('লাইন যোগ করুন', 'Add the line')}</Btn></div>
    </div>
  )
}
