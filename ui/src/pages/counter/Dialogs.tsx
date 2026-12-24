import { useEffect, useState } from 'react'
import { addDays, day, parseQty } from '../../domain/calc'
import type { Item } from '../../domain/search'
import { get, Offline, post } from '../../lib/api'
import { change, setLine, uuid, type BillView } from '../../lib/bills'
import { finder, now, products } from '../../lib/data'
import { date, n, percent, showQty, t, taka, toInt } from '../../lib/lang'
import { printLabels } from '../../lib/print'
import { may, useSession } from '../../lib/session'
import { queue } from '../../lib/sync'
import type { Bill, Customer, Line, Patient } from '../../lib/types'
import { Drug } from '../../ui/Drug'
import { Day } from '../../ui/more'
import { Btn, Check, Dialog, Field, Money, Percent, Pick, Problem, say, Text, useLater, useWork, Whole } from '../../ui/kit'

// ---------------------------------------------------------------------- F4

export function PatientDialog({ bill, onClose }: { bill: Bill; onClose: () => void }) {
  const [find, setFind] = useState('')
  const [list, setList] = useState<Customer[]>([])
  const [offline, setOffline] = useState(false)
  const [adding, setAdding] = useState<Customer | null>(null)
  const [patientName, setPatientName] = useState('')
  const [name, setName] = useState('')
  const work = useWork()
  const q = useLater(find.trim())
  const phone = find.replace(/[০-৯]/g, (d) => String(d.charCodeAt(0) - 0x9e6)).replace(/[^\d]/g, '').replace(/^880/, '0')
  const isPhone = /^01\d{9}$/.test(phone)
  useEffect(() => {
    if (q.length < 2) return setList([])
    get<{ customers: Customer[] }>('customers', { q }).then((a) => { setList(a.customers); setOffline(false) }, (e) => { if (e instanceof Offline) setOffline(true) })
  }, [q])
  const take = async (customer: Customer, patient: Patient | null) => {
    let full = patient
    if (patient) try { full = await get<Patient>(`patients/${patient.id}`) } catch (e) { if (!(e instanceof Offline)) throw e }
    change({ customer, patient: full })
    onClose()
  }
  const make = () => work.run(async () => {
    const who = { name: name.trim() || (isPhone ? null : find.trim()), phone: isPhone ? phone : null }
    try { await take(await post<Customer>('customers', who), null) } catch (e) {
      if (!(e instanceof Offline)) throw e
      change({ customer: who, patient: null }) // goes to the server with the bill
      onClose()
    }
  })
  return (
    <Dialog title={t('রোগী বা ক্রেতা', 'Patient or customer')} onClose={onClose} onSubmit={() => { const c = list[0]; if (c && !adding) void take(c, c.patients?.length === 1 ? c.patients[0] : null); else if (!adding) void make() }}
      foot={(bill.customer || bill.patient) && <Btn onClick={() => { change({ customer: null, patient: null }); onClose() }}>{t('বিল থেকে সরান', 'Take off the bill')}</Btn>}>
      <Text value={find} onChange={setFind} placeholder={t('ফোন নম্বর বা নাম', 'Phone number or name')} aria-label={t('ফোন নম্বর বা নাম', 'Phone number or name')} autoFocus autoComplete="off" />
      {offline && <p className="small soft">{t('ইন্টারনেট নেই, তাই আগের ক্রেতা খোঁজা যাচ্ছে না। নাম ও ফোন লিখে দিন, পরে মিলে যাবে।', 'No internet, so known customers cannot be found. Write the name and phone; they are matched later.')}</p>}
      {list.map((c) => (
        <div key={c.id} style={{ borderTop: '1px solid var(--line)', paddingTop: 8 }}>
          <div className="row"><button type="button" className="btn bare grow" style={{ justifyContent: 'flex-start' }} onClick={() => take(c, null)}><b>{c.name || n(c.phone ?? '')}</b><span className="soft">{c.name ? n(c.phone ?? '') : ''}</span></button>
            {!!c.balance && <span className="amber small">{t('বাকি', 'owes')} {taka(c.balance)}</span>}</div>
          <div className="row wrap">
            {c.patients?.map((p) => <Btn key={p.id} small onClick={() => take(c, p)}>{p.name}</Btn>)}
            {adding?.id === c.id
              ? <><input className="input" style={{ width: 170 }} autoFocus value={patientName} aria-label={t('রোগীর নাম', 'Name of the patient')} placeholder={t('পরিবারের কে', 'Who in the family')} onChange={(e) => setPatientName(e.target.value)} /><Btn small onClick={async () => take(c, await post<Patient>(`customers/${c.id}/patients`, { name: patientName }))} disabled={!patientName.trim()}>{t('যোগ', 'Add')}</Btn></>
              : <Btn small bare onClick={() => { setAdding(c); setPatientName('') }}>{t('+ পরিবারের আরেকজন', '+ Another of the family')}</Btn>}
          </div>
        </div>
      ))}
      {q.length > 1 && !list.length && <div className="col">{isPhone && <Field label={t('নাম (না দিলেও চলে)', 'Name (optional)')}><Text value={name} onChange={setName} /></Field>}<Btn main type="submit">{isPhone ? t(`${n(phone)} নতুন ক্রেতা`, `New customer ${phone}`) : t(`"${find.trim()}" নামে নতুন ক্রেতা`, `New customer "${find.trim()}"`)}</Btn></div>}
      <Problem error={work.error} />
    </Dialog>
  )
}

// ---------------------------------------------------------------------- F6

export function DiscountDialog({ bill, view, onClose }: { bill: Bill; view: BillView; onClose: () => void }) {
  const [kind, setKind] = useState<'bp' | 'taka'>(bill.discount ? 'taka' : 'bp')
  const [bp, setBp] = useState<number | null>(bill.discountBp || null)
  const [amount, setAmount] = useState<number | null>(bill.discount || null)
  const limit = useSession.getState().me!.staff.discount_limit
  const after = view.sums.gross ? Math.round(((view.sums.lineDiscount + (kind === 'bp' ? Math.round((view.sums.gross - view.sums.lineDiscount) * (bp ?? 0) / 10000) : (amount ?? 0))) * 10000) / view.sums.gross) : 0
  return (
    <Dialog title={t('পুরো বিলে ছাড়', 'Discount on the bill')} onClose={onClose} onSubmit={() => { change({ discountBp: kind === 'bp' ? Math.min(10000, bp ?? 0) : 0, discount: kind === 'taka' ? (amount ?? 0) : 0 }); onClose() }} foot={<Btn main type="submit">{t('ঠিক আছে', 'Set')}</Btn>}>
      <Pick label={t('ধরন', 'Kind')} value={kind} onChange={setKind} of={[['bp', t('শতাংশ', 'Percent')], ['taka', t('টাকা', 'Taka')]]} />
      {kind === 'bp' ? <Field label={t('ছাড় %', 'Discount %')}><Percent key="bp" value={bp} onChange={setBp} autoFocus /></Field> : <Field label={t('ছাড়ের টাকা', 'Discount in taka')}><Money key="tk" value={amount} onChange={setAmount} autoFocus /></Field>}
      {after > limit && <p className="amber">{t(`আপনার সীমা ${percent(limit)}। এর বেশি হলে মালিক বা ম্যানেজারের অনুমতি লাগবে।`, `Your limit is ${percent(limit)}. Above it the owner or manager must approve.`)}</p>}
      <p className="small soft">{t('যেসব পণ্যে ছাড় বন্ধ, সেগুলো বাদ থাকবে।', 'Products without discounts are left out.')}</p>
    </Dialog>
  )
}

// ---------------------------------------------------------------------- how to take it

export const MEALS = () => [['after', t('খাবারের পরে', 'after food')], ['before', t('খাবারের আগে', 'before food')], ['any', t('যেকোনো সময়', 'any time')]] as [NonNullable<Line['dose']>['meal'] & string, string][]

export function DoseDialog({ bill, line, onClose }: { bill: Bill; line: Line; onClose: () => void }) {
  const p = products.get(line.product)!
  const code = [...(line.dose?.code ?? '')]
  const [times, setTimes] = useState([code[0] ?? '', code[1] ?? '', code[2] ?? ''])
  const [days, setDays] = useState<number | null>(line.dose?.days ?? null)
  const [meal, setMeal] = useState(line.dose?.meal ?? 'after')
  const [regular, setRegular] = useState(line.dose?.regular ?? false)
  const [match, setMatch] = useState(true)
  const perDay = times.reduce((s, x) => s + (toInt(x || '0') ?? 0), 0)
  const save = () => {
    const dose = { code: times.map((x) => String(toInt(x || '0') ?? 0)).join(''), per_day: perDay, days: days ?? undefined, meal, regular }
    setLine(line.id, { dose, ...(match && days && perDay && p.strip_size > 1 ? { qty: perDay * days } : {}) })
    return dose
  }
  return (
    <Dialog title={<Drug p={p} />} onClose={onClose} onSubmit={() => { save(); onClose() }}
      foot={<><Btn onClick={() => { const dose = save(); printLabels([{ name: `${p.name} ${p.strength ?? ''}`, patient: bill.patient?.name ?? bill.customer?.name ?? '', dose, form: p.form }]); onClose() }}>{t('লেবেল ছাপুন', 'Print label')}</Btn><Btn main type="submit">{t('ঠিক আছে', 'Set')}</Btn></>}>
      <p className="small soft">{t('প্রেসক্রিপশনে যেমন লেখা আছে তেমনই তুলুন।', 'Copy it as the prescription says.')}</p>
      <div className="fields" style={{ gridTemplateColumns: 'repeat(3, 1fr)' }}>
        {[t('সকাল', 'Morning'), t('দুপুর', 'Noon'), t('রাত', 'Night')].map((name, i) => <Field key={i} label={name}><Text value={times[i]} inputMode="numeric" style={{ textAlign: 'center', fontSize: 'var(--t18)' }} autoFocus={i === 0} onChange={(v) => setTimes((old) => old.map((x, k) => (k === i ? v.slice(-1) : x)))} /></Field>)}
      </div>
      <Field label={t('কত দিন', 'How many days')}><Whole value={days} onChange={setDays} /></Field>
      <Pick label={t('খাবারের সঙ্গে', 'With food')} value={meal} onChange={setMeal} of={MEALS()} />
      {p.strip_size > 1 && !!days && perDay > 0 && <Check on={match} onChange={setMatch}>{t(`বিলে পরিমাণ হবে ${showQty(perDay * days, p.strip_size, p.form)}`, `The bill will have ${showQty(perDay * days, p.strip_size, p.form)}`)}</Check>}
      <Check on={regular} onChange={setRegular} disabled={!bill.customer}>{t('প্রতি মাসে লাগে, শেষ হওয়ার আগে মনে করাবেন', 'Taken all the time: remind before it runs out')}{!bill.customer && <span className="small soft"> {t('(আগে ক্রেতা লিখুন)', '(name the customer first)')}</span>}</Check>
    </Dialog>
  )
}

// ---------------------------------------------------------------------- asked for and not here

export function WantDialog({ name, item, onClose }: { name: string; item?: Item; onClose: () => void }) {
  const [text, setText] = useState(item?.name ?? name)
  const [chosen, setChosen] = useState<Item | undefined>(item)
  const [qty, setQty] = useState<number | null>(chosen?.product ? (products.get(chosen.product)?.strip_size ?? 1) : 1)
  const [phone, setPhone] = useState('')
  const work = useWork()
  const hits = !chosen && text.trim() ? finder.find(text, 4) : []
  const save = () => work.run(async () => {
    const data = { product_id: chosen?.product, medicine_id: chosen?.product ? undefined : chosen?.medicine, name: text.trim(), qty: qty ?? 1, customer: phone.trim() ? { phone: phone.trim(), name: null } : undefined }
    const id = uuid()
    try { await post('wants', { uuid: id, ...data }) } catch (e) { if (!(e instanceof Offline)) throw e; await queue({ uuid: id, type: 'want', data, at: now(), title: text }) }
    say(t(`"নেই" তালিকায় লেখা হলো: ${text}`, `Written down as not here: ${text}`))
    onClose()
  })
  return (
    <Dialog title={t('ক্রেতা চেয়ে পাননি', 'Asked for and not here')} onClose={onClose} onSubmit={save} foot={<Btn main type="submit" disabled={!text.trim() || work.busy}>{t('লিখে রাখুন', 'Write it down')}</Btn>}>
      <Field label={t('কোন ওষুধ', 'Which medicine')}><Text value={text} onChange={(v) => { setText(v); setChosen(undefined) }} autoFocus /></Field>
      {hits.length > 0 && <div className="row wrap">{hits.map((h) => <Btn small key={h.key} onClick={() => { setChosen(h); setText(`${h.name} ${h.strength ?? ''}`.trim()) }}><span className="drug">{h.name}</span> <span className="strength">{h.strength}</span></Btn>)}</div>}
      <div className="fields"><Field label={t('কয়টি', 'How many')}><Whole value={qty} onChange={setQty} /></Field><Field label={t('এলে জানাতে ফোন (ঐচ্ছিক)', 'Phone, to tell when it comes (optional)')}><Text value={phone} onChange={setPhone} inputMode="tel" /></Field></div>
      <Problem error={work.error} />
    </Dialog>
  )
}

export function ServiceDialog({ onPick, onClose }: { onPick: (i: Item) => void; onClose: () => void }) {
  const list = [...products.values()].filter((p) => p.kind === 'service' && p.active)
  const [name, setName] = useState('')
  const [price, setPrice] = useState<number | null>(null)
  const work = useWork()
  const make = () => work.run(async () => {
    const { id } = await post<{ id: number }>('products', { name, kind: 'service', form: 'other', strip_size: 1, box_size: 1, mrp: price })
    const { addProduct } = await import('../../lib/data')
    const { product } = await get(`products/${id}`)
    await addProduct(product)
    onPick({ key: `p${id}`, product: id, name })
  })
  return (
    <Dialog title={t('সেবা', 'Services')} onClose={onClose}>
      {!list.length && <p className="soft">{t('রক্তচাপ মাপা, গ্লুকোজ, নেবুলাইজার বা ড্রেসিংয়ের মতো সেবা এখানে যোগ করুন।', 'Add services such as blood pressure, glucose, nebuliser or dressing.')}</p>}
      <div className="row wrap">{list.map((p) => <Btn key={p.id} onClick={() => onPick({ key: `p${p.id}`, product: p.id, name: p.name })}>{p.name} <span className="soft">{taka(p.mrp ?? 0)}</span></Btn>)}</div>
      {may('stock.count') && <div className="row top wrap"><Field label={t('নতুন সেবার নাম', 'A new service')}><Text value={name} onChange={setName} /></Field><Field label={t('দাম', 'Price')}><Money value={price} onChange={setPrice} /></Field><Btn onClick={make} disabled={!name.trim() || price === null}>{t('যোগ করুন', 'Add')}</Btn></div>}
      <Problem error={work.error} />
    </Dialog>
  )
}

// ---------------------------------------------------------------------- what the law asks for

export function RxDialog({ bill, view, onClose, onDone }: { bill: Bill; view: BillView; onClose: () => void; onDone: () => void }) {
  const today = day(now())
  const [rx, setRx] = useState(bill.rx ?? { doctor: '', bmdc: '', date: today, patient: bill.patient?.name ?? bill.customer?.name ?? '', qty: {} as Record<number, number> })
  const [known, setKnown] = useState<{ name: string; bmdc: string | null }[]>([])
  const q = useLater(rx.doctor)
  const strict = view.needRx.some((p) => p.schedule === 'controlled')
  const missing = !rx.doctor.trim() || !rx.patient.trim() || !rx.date || rx.date > today || (strict && !rx.bmdc.trim())
  useEffect(() => { if (q.trim().length > 1) get<{ doctors: typeof known }>('doctors', { q }).then((a) => setKnown(a.doctors), () => undefined) }, [q])
  const old = rx.date && rx.date < addDays(today, -30)
  const sold = (id: number) => view.lines.filter((l) => l.product.id === id).reduce((s, l) => s + l.line.qty, 0)
  return (
    <Dialog title={t('প্রেসক্রিপশনের তথ্য', 'The prescription')} onClose={onClose} onSubmit={() => { if (!missing) { change({ rx }); onDone() } }} foot={<Btn main type="submit" disabled={missing}>{t('লিখে এগোন', 'Write and go on')}</Btn>}>
      <p>{view.needRx.map((p) => p.name).join(', ')}: {t('প্রেসক্রিপশন ছাড়া বিক্রি করা যাবে না। এই নিয়ম বন্ধ করা যায় না।', 'may not be sold without a prescription. This rule cannot be switched off.')}</p>
      <div className="fields">
        <Field label={t('চিকিৎসকের নাম', 'Doctor')}><Text value={rx.doctor} onChange={(v) => { const k = known.find((d) => d.name === v); setRx({ ...rx, doctor: v, bmdc: k?.bmdc ?? rx.bmdc }) }} list="doctors" autoFocus /><datalist id="doctors">{known.map((d) => <option key={d.name + d.bmdc} value={d.name}>{d.bmdc}</option>)}</datalist></Field>
        <Field label={strict ? t('BMDC নম্বর (নিয়ন্ত্রিত ওষুধে লাগবেই)', 'BMDC number (needed for a controlled medicine)') : t('BMDC নম্বর', 'BMDC number')}><Text value={rx.bmdc} onChange={(v) => setRx({ ...rx, bmdc: v })} /></Field>
        <Field label={t('রোগীর নাম', 'Patient')}><Text value={rx.patient} onChange={(v) => setRx({ ...rx, patient: v })} /></Field>
        <Field label={t('প্রেসক্রিপশনের তারিখ', 'Date on the prescription')}><Day value={rx.date || null} onChange={(d) => { const v = d ?? ''; setRx({ ...rx, date: v }) }} /></Field>
      </div>
      {old && <p className="amber small">{t(`তারিখ ${date(rx.date)}, এক মাসের বেশি পুরোনো।`, `Dated ${date(rx.date)}, more than a month old.`)}</p>}
      {view.needRx.map((p) => (
        <div key={p.id} className="row"><span className="grow"><Drug p={p} /></span><span className="small soft">{t('দিচ্ছেন', 'giving')} {showQty(sold(p.id), p.strip_size, p.form)}</span>
          <label className="row small">{t('লেখা আছে', 'written')}<input className="input" style={{ width: 84 }} defaultValue={rx.qty[p.id] ? n(rx.qty[p.id]) : ''} placeholder={n(sold(p.id))} onChange={(e) => { const v = parseQty(e.target.value, p.strip_size, p.box_size); setRx((r) => ({ ...r, qty: { ...r.qty, [p.id]: v?.qty ?? 0 } })) }} /></label></div>
      ))}
      <p className="small soft">{t('লেখার চেয়ে কম দিলে বাকিটা প্রেসক্রিপশনের তালিকায় থাকবে।', 'If you give fewer than written, the rest stays on the prescription.')}</p>
    </Dialog>
  )
}

