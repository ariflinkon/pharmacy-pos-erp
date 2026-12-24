import { useEffect, useState } from 'react'
import { del, get, patch, post } from '../../lib/api'
import { date, n, percent, t, taka, time } from '../../lib/lang'
import { go, query } from '../../lib/route'
import { may } from '../../lib/session'
import { tell } from '../../lib/share'
import type { Patient } from '../../lib/types'
import { ask, Btn, Check, Choose, Dialog, Empty, Field, Go, Head, Money, Percent, Pick, Problem, say, sayError, Show, Table, Text, useLater, useLoad, useWork, Whole } from '../../ui/kit'
import { Day, Filter, today } from '../../ui/more'
import { Ages, type AgesOf } from '../accounts/Ages'
import { customerKind, rxState, sexName } from './words'

interface Person { id: number; kind: string; name: string | null; phone: string | null; address: string | null; bin: string | null; group_id: number | null; credit_limit: number; balance: number; advance: number; patients: Patient[] }
interface Full extends Person { ages: AgesOf; bills: { id: number; memo_no: string; day: string; total: number; refunded: number; state: string }[]; refills: { id: number; name: string; strength: string | null; last: string; remind: string; per_day: number }[] }
interface Group { id: number; name: string; kind: string; discount_bp: number; active: number }

export function People() {
  const [find, setFind] = useState('')
  const q = useLater(find.trim())
  const of = useLoad<{ customers: Person[] }>('customers', { q })
  const groups = useLoad<{ groups: Group[] }>('groups')
  const [open, setOpen] = useState<number | null>(Number(query('id')) || null)
  const [dialog, setDialog] = useState<'new' | 'groups' | null>(null)
  return (
    <div className="page">
      <Head title={t('রোগী ও ক্রেতা', 'Patients and customers')} note={t('নাম, ফোন ও স্বাস্থ্যের তথ্য তালাবদ্ধ করে রাখা হয়।', 'Names, phones and health are kept locked.')}><Filter value={find} onChange={setFind} label={t('ফোন নম্বর বা নাম', 'Phone or name')} />{may('approve') && <Btn onClick={() => setDialog('groups')}>{t('ছাড়ের দল', 'Discount groups')}</Btn>}<Btn main onClick={() => setDialog('new')}>{t('নতুন ক্রেতা', 'New customer')}</Btn></Head>
      <Show of={of}>{(d) => (!d.customers.length ? <Empty title={q ? t('কাউকে পাওয়া যায়নি', 'Nobody found') : t('এখনো কোনো ক্রেতা লেখা নেই', 'No customer yet')}><p>{q ? t('পুরো ১১ সংখ্যার ফোন নম্বর দিয়ে খুঁজলে সবাইকে পাওয়া যায়।', 'A full 11 digit phone number finds everybody.') : t('কাউন্টারে F4 চেপে বিলের সঙ্গেও ক্রেতা লেখা যায়।', 'A customer can also be written with a bill, with F4 at the counter.')}</p></Empty>
        : <Table head={[t('নাম', 'Name'), t('ফোন', 'Phone'), t('পরিবারে', 'Family'), t('দল', 'Group'), { n: t('বাকি', 'Owes') }, { n: t('জমা', 'Advance') }]}>{d.customers.map((c) => <Go key={c.id} onOpen={() => setOpen(c.id)}><td>{c.name || <span className="soft">{t('নাম নেই', 'no name')}</span>}{c.kind === 'institution' && <span className="small soft"> {customerKind(c.kind)}</span>}</td><td>{n(c.phone ?? '')}</td><td className="small">{c.patients.map((p) => p.name).join(', ')}</td><td className="small">{groups.data?.groups.find((g) => g.id === c.group_id)?.name}</td><td className={`num ${c.balance ? 'amber' : ''}`}>{c.balance ? taka(c.balance) : ''}</td><td className="num">{c.advance ? taka(c.advance) : ''}</td></Go>)}</Table>)}</Show>
      {dialog === 'new' && <EditPerson groups={groups.data?.groups ?? []} onClose={() => setDialog(null)} onDone={(id) => { setDialog(null); setOpen(id); of.again() }} />}
      {dialog === 'groups' && <Groups list={groups.data?.groups ?? []} onClose={() => setDialog(null)} again={groups.again} />}
      {open && <OnePerson id={open} groups={groups.data?.groups ?? []} onClose={() => { setOpen(null); of.again() }} />}
    </div>
  )
}

function EditPerson({ c, groups, onClose, onDone }: { c?: Person; groups: Group[]; onClose: () => void; onDone: (id: number) => void }) {
  const [f, setF] = useState({ kind: c?.kind ?? 'person', name: c?.name ?? '', phone: c?.phone ?? '', address: c?.address ?? '', bin: c?.bin ?? '', group_id: c?.group_id ?? 0, credit_limit: (c?.credit_limit ?? 0) as number | null })
  const work = useWork()
  const save = () => work.run(async () => { const body = { ...f, group_id: f.group_id || null, credit_limit: f.credit_limit ?? 0 }; onDone((c ? await patch(`customers/${c.id}`, body) : await post('customers', body)).id) })
  return (
    <Dialog title={c ? t('ক্রেতার তথ্য', 'Customer') : t('নতুন ক্রেতা', 'New customer')} onClose={onClose} onSubmit={save} foot={<Btn main type="submit" disabled={work.busy || (!f.name.trim() && !f.phone.trim())}>{t('রাখুন', 'Save')}</Btn>}>
      <Pick label={t('ধরন', 'Kind')} value={f.kind} onChange={(kind) => setF({ ...f, kind })} of={[['person', customerKind('person')], ['institution', customerKind('institution')]]} />
      <div className="fields"><Field label={t('নাম', 'Name')}><Text value={f.name} onChange={(name) => setF({ ...f, name })} autoFocus /></Field><Field label={t('ফোন', 'Phone')}><Text value={f.phone} onChange={(phone) => setF({ ...f, phone })} inputMode="tel" /></Field></div>
      <Field label={t('ঠিকানা (ডেলিভারির জন্য)', 'Address (for delivery)')}><Text value={f.address} onChange={(address) => setF({ ...f, address })} /></Field>
      <div className="fields"><Field label={t('ছাড়ের দল', 'Group')}><Choose value={f.group_id} onChange={(group_id) => setF({ ...f, group_id })} of={[[0, t('নেই', 'none')], ...groups.filter((g) => g.active).map((g) => [g.id, `${g.name} (${percent(g.discount_bp)})`] as [number, string])]} /></Field>
        {may('approve') && <Field label={t('বাকির সীমা', 'Credit limit')} hint={t('০ মানে বাকিতে নয়', '0 means no credit')}><Money value={f.credit_limit} onChange={(credit_limit) => setF({ ...f, credit_limit })} /></Field>}
        {f.kind === 'institution' && <Field label="BIN"><Text value={f.bin} onChange={(bin) => setF({ ...f, bin })} /></Field>}</div>
      <Problem error={work.error} />
    </Dialog>
  )
}

function Groups({ list, onClose, again }: { list: Group[]; onClose: () => void; again: () => void }) {
  const [f, setF] = useState({ name: '', kind: 'member', discount_bp: null as number | null })
  const work = useWork()
  return (
    <Dialog title={t('ছাড়ের দল', 'Discount groups')} onClose={onClose}>
      <p className="small soft">{t('দলের ক্রেতা বিলে এলে ছাড় নিজে বসে। কোন ওষুধে ছাড় নেই, তা ওষুধের পাতায় ঠিক করা যায়।', 'The discount is applied by itself. Medicines without a discount are set on the medicine.')}</p>
      {list.map((g) => <div key={g.id} className="row"><span className="grow">{g.name} <span className="small soft">{g.kind === 'wholesale' ? t('পাইকারি', 'wholesale') : ''}</span></span><span>{percent(g.discount_bp)}</span><Btn small onClick={() => post('groups', { ...g, active: !g.active }).then(again, sayError)}>{g.active ? t('বন্ধ করুন', 'Switch off') : t('চালু করুন', 'Switch on')}</Btn></div>)}
      <form className="row wrap" style={{ alignItems: 'end' }} onSubmit={(e) => { e.preventDefault(); void work.run(async () => { await post('groups', f); setF({ ...f, name: '', discount_bp: null }); again() }) }}>
        <Field label={t('নতুন দলের নাম', 'New group')}><Text value={f.name} onChange={(name) => setF({ ...f, name })} /></Field><Field label={t('ধরন', 'Kind')}><Choose value={f.kind} onChange={(kind) => setF({ ...f, kind })} of={[['member', t('সদস্য', 'Member')], ['wholesale', t('পাইকারি', 'Wholesale')]]} /></Field><span style={{ width: 90 }}><Field label={t('ছাড় %', 'Discount %')}><Percent value={f.discount_bp} onChange={(discount_bp) => setF({ ...f, discount_bp })} /></Field></span><Btn type="submit" disabled={!f.name.trim() || work.busy}>{t('যোগ করুন', 'Add')}</Btn></form>
      <Problem error={work.error} />
    </Dialog>
  )
}

export function OnePerson({ id, groups, onClose }: { id: number; groups: Group[]; onClose: () => void }) {
  const of = useLoad<Full>(`customers/${id}`)
  const [edit, setEdit] = useState(false)
  const [patient, setPatient] = useState<number | 'new' | null>(null)
  const c = of.data
  return (
    <Dialog title={c ? c.name || n(c.phone ?? '') : ''} wide onClose={onClose} foot={c && <>{c.balance > 0 && <><Btn onClick={() => tell('due', { customer_id: c.id }).catch(sayError)}>{t('বাকির কথা মনে করান', 'Remind of the dues')}</Btn><Btn onClick={() => go(`accounts/dues?id=${c.id}`)}>{t('টাকা নিন', 'Take money')}</Btn></>}<Btn main onClick={() => setEdit(true)}>{t('তথ্য বদলান', 'Change')}</Btn></>}>
      <Show of={of} rows={5}>{(c) => <>
        <p>{c.phone && <a href={`tel:${c.phone}`}>{n(c.phone)}</a>}{c.address && <span className="soft">, {c.address}</span>}{c.advance > 0 && <>. {t('জমা আছে', 'Advance')} {taka(c.advance)}</>}</p>
        {c.balance > 0 && <Ages ages={c.ages} total={c.balance} limit={c.credit_limit} />}
        <h3>{t('পরিবারের সদস্য', 'Family')}</h3>
        <div className="row wrap">{c.patients.map((p) => <Btn key={p.id} onClick={() => setPatient(p.id)}>{p.name} <span className="small soft">{sexName(p.sex)}{p.born && `, ${ageOf(p.born)}`}</span></Btn>)}<Btn bare onClick={() => setPatient('new')}>{t('+ আরেকজন', '+ Another')}</Btn></div>
        {c.refills.length > 0 && <><h3>{t('প্রতি মাসে লাগে', 'Taken all the time')}</h3>{c.refills.map((r) => <div key={r.id} className="row"><span className="drug grow">{r.name} <span className="soft">{r.strength}</span></span><span className="small">{t(`${date(r.last)} পর্যন্ত চলবে`, `lasts until ${date(r.last)}`)}</span></div>)}</>}
        <h3>{t('আগের বিল', 'Bills')}</h3>
        {!c.bills.length ? <p className="soft">{t('এখনো কোনো বিল নেই।', 'No bill yet.')}</p> : <Table head={[t('মেমো', 'Memo'), t('তারিখ', 'Date'), { n: t('টাকা', 'Amount') }]}>{c.bills.map((b) => <Go key={b.id} onOpen={() => go(`counter/bills?id=${b.id}`)}><td className="drug">{b.memo_no}</td><td>{date(b.day)}</td><td className="num">{b.state === 'void' ? <s>{taka(b.total)}</s> : taka(b.total - b.refunded)}</td></Go>)}</Table>}
      </>}</Show>
      {edit && c && <EditPerson c={c} groups={groups} onClose={() => setEdit(false)} onDone={() => { setEdit(false); of.again() }} />}
      {patient && c && <OnePatient customer={c.id} id={patient === 'new' ? null : patient} onClose={() => { setPatient(null); of.again() }} />}
    </Dialog>
  )
}

const ageOf = (born: string) => { const y = Number(today().slice(0, 4)) - Number(born.slice(0, 4)) - (today().slice(5) < born.slice(5) ? 1 : 0); return t(`${n(y)} বছর`, `${y} years`) }

type Seen = Patient & { consent: boolean; prescriptions: { id: number; doctor_name: string; written_on: string; state: string }[] }
/** Health is shown only to the pharmacist, and who has opened it is written down. A seller may write it, not read it. */
function OnePatient({ customer, id, onClose }: { customer: number; id: number | null; onClose: () => void }) {
  const of = useLoad<Seen>(id ? `patients/${id}` : null)
  const sees = may('health')
  const [f, setF] = useState({ name: '', born: null as string | null, sex: '' })
  const [h, setH] = useState({ allergies: '', conditions: '', pregnant: false, lactating: false, weight: '' })
  const [write, setWrite] = useState(false)
  const [consent, setConsent] = useState(false)
  const [views, setViews] = useState<{ name: string; what: string; at: string }[] | null>(null)
  const work = useWork()
  useEffect(() => {
    const p = of.data
    if (!p) return
    setF({ name: p.name, born: p.born, sex: p.sex ?? '' })
    if (p.health) setH({ allergies: (p.health.allergies ?? []).join(', '), conditions: (p.health.conditions ?? []).join(', '), pregnant: !!p.health.pregnant, lactating: !!p.health.lactating, weight: String(p.health.weight ?? '') })
    setConsent(p.consent)
  }, [of.data])
  const list = (x: string) => x.split(/[,،\n]/).map((v) => v.trim()).filter(Boolean)
  const save = () => work.run(async () => {
    const body = { name: f.name, born: f.born, sex: f.sex || null, ...(write ? { consent, health: { allergies: list(h.allergies), conditions: list(h.conditions), pregnant: h.pregnant, lactating: h.lactating, weight: h.weight } } : {}) }
    await (id ? patch(`patients/${id}`, body) : post(`customers/${customer}/patients`, body))
    say(t('রাখা হলো।', 'Saved.'))
    onClose()
  })
  const erase = async () => { if (id && await ask({ title: t('রোগীর তথ্য মুছবেন?', 'Erase this patient?'), text: t('নাম, স্বাস্থ্যের তথ্য ও প্রেসক্রিপশনের ছবি মুছে যাবে। আইনে যে রেজিস্টার রাখতে হয় তা থাকবে। এটি ফেরানো যায় না।', 'The name, health and pictures are erased. Registers that the law requires stay. This cannot be undone.'), yes: t('মুছে দিন', 'Erase'), stop: true })) await work.run(async () => { await del(`patients/${id}`); onClose() }) }
  const Fields = (
    <>
      <div className="fields"><Field label={t('রোগীর নাম', 'Name')}><Text value={f.name} onChange={(name) => setF({ ...f, name })} autoFocus={!id} /></Field><Field label={t('জন্মতারিখ', 'Date of birth')}><Day value={f.born} onChange={(born) => setF({ ...f, born })} /></Field><Field label={t('নারী বা পুরুষ', 'Sex')}><Choose value={f.sex} onChange={(sex) => setF({ ...f, sex })} of={[['', t('লেখা নেই', 'not written')], ['f', sexName('f')], ['m', sexName('m')], ['o', sexName('o')]]} /></Field></div>
      {id && !sees && <p className="small soft">{t('স্বাস্থ্যের তথ্য শুধু ফার্মাসিস্ট দেখতে পান। আপনি নতুন করে লিখতে পারবেন, তবে আগেরটি দেখা যাবে না এবং নতুনটি তার জায়গায় বসবে।', 'Only the pharmacist sees health data. You may write it anew, which replaces what was there.')}</p>}
      <Check on={write} onChange={setWrite}>{t('স্বাস্থ্যের তথ্য লিখব', 'Write health data')}</Check>
      {(write || (sees && of.data?.health && Object.values(of.data.health).some((v) => (Array.isArray(v) ? v.length : v)))) && <fieldset disabled={!write} className="col" style={{ border: 0, padding: 0, margin: 0 }}>
        <Field label={t('কিসে অ্যালার্জি (কমা দিয়ে)', 'Allergies (with commas)')}><Text value={h.allergies} onChange={(allergies) => setH({ ...h, allergies })} /></Field>
        <Field label={t('রোগ (কমা দিয়ে)', 'Conditions (with commas)')}><Text value={h.conditions} onChange={(conditions) => setH({ ...h, conditions })} /></Field>
        <div className="row wrap"><Check on={h.pregnant} onChange={(pregnant) => setH({ ...h, pregnant })}>{t('গর্ভবতী', 'Pregnant')}</Check><Check on={h.lactating} onChange={(lactating) => setH({ ...h, lactating })}>{t('বুকের দুধ খাওয়ান', 'Breastfeeding')}</Check><Field label={t('ওজন (কেজি)', 'Weight (kg)')}><Text value={h.weight} onChange={(weight) => setH({ ...h, weight })} style={{ width: 80 }} /></Field></div>
        <Check on={consent} onChange={setConsent}>{t('রোগী এই তথ্য রাখতে রাজি হয়েছেন', 'The patient agrees that this is kept')}</Check></fieldset>}
      {of.data && of.data.prescriptions.length > 0 && <><h3>{t('প্রেসক্রিপশন', 'Prescriptions')}</h3>{of.data.prescriptions.map((p) => <button key={p.id} type="button" className="btn bare" style={{ justifyContent: 'flex-start' }} onClick={() => go(`rx?id=${p.id}`)}>{date(p.written_on)} {p.doctor_name} <span className="soft">{rxState(p.state)}</span></button>)}</>}
      {views && <div className="sheet pad">{views.length ? views.map((v, i) => <div key={i} className="small row"><span className="soft">{time(v.at)}</span>{v.name}<span className="soft">{({ health: t('স্বাস্থ্যের তথ্য', 'health'), prescription: t('প্রেসক্রিপশন', 'prescription') })[v.what] ?? v.what}</span></div>) : t('কেউ দেখেননি।', 'Nobody has looked.')}</div>}
      <Problem error={work.error} />
    </>
  )
  return (
    <Dialog title={id ? f.name : t('পরিবারের আরেকজন', 'Another of the family')} onClose={onClose} onSubmit={save} foot={<>{id && may('approve') && <Btn stop onClick={erase}>{t('সব তথ্য মুছুন', 'Erase')}</Btn>}{id && may('approve') && !views && <Btn onClick={() => get(`patients/${id}/views`).then((a) => setViews(a.views), sayError)}>{t('কে দেখেছেন', 'Who has looked')}</Btn>}<Btn main type="submit" disabled={!f.name.trim() || work.busy || (write && !consent)}>{t('রাখুন', 'Save')}</Btn></>}>
      {id ? <Show of={of} rows={3}>{() => Fields}</Show> : Fields}
    </Dialog>
  )
}

// ---------------------------------------------------------------------- F038

interface Refill { id: number; customer_id: number; customer: string | null; phone: string | null; patient: string | null; name: string; strength: string | null; last: string; per_day: number; told_at: string | null }
export function Refills() {
  const [days, setDays] = useState(3)
  const of = useLoad<{ refills: Refill[] }>('refills', { days })
  const [edit, setEdit] = useState<Refill | null>(null)
  const told = async (r: Refill) => { await patch(`refills/${r.id}`, { told: true }); of.again() }
  const d = today()
  return (
    <div className="page">
      <Head title={t('নিয়মিত ওষুধ শেষ হচ্ছে', 'Refills due')} note={t('বার্তায় ওষুধের নাম যায় না।', 'The message never names the medicine.')}><Choose aria-label={t('কত দিনের মধ্যে', 'Within')} value={days} onChange={setDays} of={[[0, t('আজ মনে করাতে হবে', 'To remind today')], [3, t('৩ দিনের মধ্যে', 'Within 3 days')], [7, t('৭ দিনের মধ্যে', 'Within 7 days')], [30, t('৩০ দিনের মধ্যে', 'Within 30 days')]]} /></Head>
      <Show of={of}>{(a) => (!a.refills.length ? <Empty title={t('এখন কাউকে মনে করাতে হবে না', 'Nobody to remind now')}><p>{t('কাউন্টারে ওষুধের নিয়ম লেখার সময় "প্রতি মাসে লাগে" টিক দিলে, শেষ হওয়ার আগে ক্রেতা এখানে আসেন।', 'Tick "taken all the time" with the dose at the counter, and the customer comes here before it runs out.')}</p></Empty>
        : <Table head={[t('ক্রেতা', 'Customer'), t('ওষুধ', 'Medicine'), t('শেষ হবে', 'Runs out'), '', '']}>{a.refills.map((r) => <tr key={r.id}><td>{r.patient ?? r.customer}<div className="small soft">{n(r.phone ?? '')}</div></td><td className="drug">{r.name} <span className="soft">{r.strength}</span></td><td className={r.last < d ? 'red' : r.last <= d ? 'amber' : ''}>{date(r.last)}</td>
          <td className="small soft">{r.told_at && t(`জানানো হয়েছে ${time(r.told_at)}`, `told ${time(r.told_at)}`)}</td><td><span className="row" style={{ justifyContent: 'flex-end' }}>{r.phone && <a className="btn small" href={`tel:${r.phone}`} onClick={() => void told(r).catch(sayError)}>{t('ফোন', 'Phone')}</a>}<Btn small onClick={() => tell('refill', { customer_id: r.customer_id }).then(() => told(r)).catch(sayError)}>{t('বার্তা', 'Message')}</Btn><Btn small bare onClick={() => setEdit(r)}>{t('বদলান', 'Change')}</Btn></span></td></tr>)}</Table>)}</Show>
      {edit && <EditRefill r={edit} onClose={() => { setEdit(null); of.again() }} />}
    </div>
  )
}
function EditRefill({ r, onClose }: { r: Refill; onClose: () => void }) {
  const [perDay, setPerDay] = useState<number | null>(r.per_day)
  const [before, setBefore] = useState<number | null>(3)
  const work = useWork()
  const save = (body: object) => work.run(async () => { await patch(`refills/${r.id}`, body); onClose() })
  return (
    <Dialog title={<span className="drug">{r.name} {r.strength}</span>} onClose={onClose} onSubmit={() => save({ per_day: perDay, before })} foot={<><Btn stop onClick={() => save({ active: false })}>{t('আর লাগে না', 'No longer taken')}</Btn><Btn main type="submit" disabled={!perDay || before === null}>{t('রাখুন', 'Save')}</Btn></>}>
      <div className="fields"><Field label={t('দিনে কয়টি', 'A day')}><Whole value={perDay} onChange={setPerDay} /></Field><Field label={t('কত দিন আগে মনে করাবেন', 'Remind how many days before')}><Whole value={before} onChange={setBefore} /></Field></div><Problem error={work.error} />
    </Dialog>
  )
}
