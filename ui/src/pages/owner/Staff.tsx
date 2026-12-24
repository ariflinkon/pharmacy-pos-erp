import { useState } from 'react'
import { get, post } from '../../lib/api'
import { digitsOf, n, percent, t, taka, time } from '../../lib/lang'
import { may, useSession } from '../../lib/session'
import { ask, Btn, Check, Choose, Dialog, Empty, Field, Go, Head, Money, Percent, Pick, Problem, say, sayError, Show, Table, Text, useLoad, useWork } from '../../ui/kit'
import { Day, today, Period, usePeriod } from '../../ui/more'
import { doing, role, ROLES } from './words'

interface S { id: number; name: string; phone: string | null; roles: string[]; branches: number[] | null; pharmacist: boolean; registration_no: string | null; discount_limit_bp: number | null; sees_cost: boolean; joined_on: string | null; active: boolean; owner: boolean; has_pin: boolean; salary?: number }
export function Staff() {
  const [tab, setTab] = useState<'people' | 'duty' | 'history'>('people')
  const of = useLoad<{ staff: S[] }>('staff')
  const [open, setOpen] = useState<S | 'new' | null>(null)
  return (
    <div className="page">
      <Head title={t('কর্মী', 'Staff')}><Pick label={t('দেখান', 'Show')} value={tab} onChange={setTab} of={[['people', t('সবাই', 'People')], ['duty', t('হাজিরা', 'Duty')], ['history', t('কাজের ইতিহাস', 'History')]]} />{may('staff') && <Btn main onClick={() => setOpen('new')}>{t('নতুন কর্মী', 'New staff')}</Btn>}</Head>
      {tab === 'duty' ? <Duty staff={of.data?.staff ?? []} /> : tab === 'history' ? <History staff={of.data?.staff ?? []} /> : <Show of={of}>{(d) => <Table head={[t('নাম', 'Name'), t('কাজ', 'Work'), t('ছাড়ের সীমা', 'Discount limit'), ...(may('staff') ? [{ n: t('বেতন', 'Salary') }] : []), '']}>{d.staff.map((s) => <Go key={s.id} onOpen={() => may('staff') && setOpen(s)}><td className={s.active ? '' : 'soft'}>{s.name}<div className="small soft">{n(s.phone ?? '')}</div></td><td>{s.roles.map(role).join(', ')}{s.pharmacist && <div className="small soft">{t('নিবন্ধন', 'Registration')} {s.registration_no}</div>}</td><td>{s.discount_limit_bp === null ? <span className="soft">{t('ভূমিকার নিয়মে', 'by role')}</span> : percent(s.discount_limit_bp)}</td>{may('staff') && <td className="num">{s.salary ? taka(s.salary) : ''}</td>}<td className="small">{!s.active ? <span className="soft">{t('আর নেই', 'left')}</span> : !s.has_pin && !s.owner ? <span className="amber">{t('PIN দেওয়া হয়নি', 'no PIN yet')}</span> : ''}</td></Go>)}</Table>}</Show>}
      {open && <EditStaff s={open === 'new' ? undefined : open} onClose={() => setOpen(null)} onDone={() => { setOpen(null); of.again() }} />}
    </div>
  )
}

function EditStaff({ s, onClose, onDone }: { s?: S; onClose: () => void; onDone: () => void }) {
  const branches = useSession((x) => x.me!.branches)
  const [f, setF] = useState({ name: s?.name ?? '', phone: s?.phone ?? '', roles: s?.roles ?? ['seller'], branches: s?.branches ?? [], pharmacist: s?.pharmacist ?? false, registration_no: s?.registration_no ?? '', discount_limit_bp: s?.discount_limit_bp ?? null, joined_on: s?.joined_on ?? null, salary: (s?.salary ?? null) as number | null, pin: '' })
  const work = useWork()
  const pin = digitsOf(f.pin)
  const save = () => work.run(async () => { await post('staff', { id: s?.id, ...f, salary: f.salary ?? 0, pin: pin || undefined }); say(t('রাখা হলো।', 'Saved.')); onDone() })
  const leave = async () => { if (s && await ask({ title: s.active ? t(`${s.name} আর কাজ করেন না?`, `${s.name} no longer works here?`) : t(`${s.name} আবার কাজে এলেন?`, `${s.name} is back?`), text: s.active ? t('সব যন্ত্র থেকে এখনই বেরিয়ে যাবেন, PIN আর চলবে না। পুরোনো হিসাব থাকবে।', 'Signed out everywhere at once and the PIN stops. Old records stay.') : t('নতুন PIN দিতে হবে।', 'A new PIN is needed.'), yes: s.active ? t('বন্ধ করুন', 'Shut out') : t('চালু করুন', 'Bring back'), stop: s.active })) await work.run(async () => { await post(`staff/${s.id}/leave`, { back: !s.active }); onDone() }) }
  return (
    <Dialog title={s?.name ?? t('নতুন কর্মী', 'New staff')} wide onClose={onClose} onSubmit={save} foot={<>{s && !s.owner && <Btn stop={s.active} onClick={leave}>{s.active ? t('আর কাজ করেন না', 'No longer here') : t('আবার কাজে এলেন', 'Back at work')}</Btn>}<Btn main type="submit" disabled={!f.name.trim() || !f.roles.length || (pin !== '' && !/^\d{6}$/.test(pin)) || work.busy}>{t('রাখুন', 'Save')}</Btn></>}>
      <div className="fields"><Field label={t('নাম', 'Name')}><Text value={f.name} onChange={(name) => setF({ ...f, name })} autoFocus /></Field><Field label={t('ফোন', 'Phone')}><Text value={f.phone} onChange={(phone) => setF({ ...f, phone })} inputMode="tel" /></Field><Field label={s?.has_pin ? t('নতুন PIN (বদলাতে চাইলে)', 'New PIN (to change it)') : t('PIN, ৬ সংখ্যা', 'PIN, 6 digits')}><Text value={f.pin} onChange={(v) => setF({ ...f, pin: v })} inputMode="numeric" autoComplete="off" /></Field><Field label={t('কবে থেকে', 'Since')}><Day value={f.joined_on} onChange={(joined_on) => setF({ ...f, joined_on })} /></Field></div>
      <div><span className="small soft">{t('কী কী কাজ করেন', 'What work')}</span><div className="row wrap">{ROLES.filter((r) => r !== 'owner').map((r) => <Check key={r} on={f.roles.includes(r)} onChange={(v) => setF({ ...f, roles: v ? [...f.roles, r] : f.roles.filter((x) => x !== r) })}>{role(r)}</Check>)}</div></div>
      <Check on={f.pharmacist} onChange={(pharmacist) => setF({ ...f, pharmacist })}>{t('নিবন্ধিত ফার্মাসিস্ট', 'A registered pharmacist')}</Check>{f.pharmacist && <Field label={t('নিবন্ধন নম্বর', 'Registration number')}><Text value={f.registration_no} onChange={(registration_no) => setF({ ...f, registration_no })} /></Field>}
      {branches.length > 1 && <div><span className="small soft">{t('কোন শাখায় (কিছু না বাছলে সবগুলোয়)', 'Which branches (all, if none is ticked)')}</span><div className="row wrap">{branches.map((b) => <Check key={b.id} on={f.branches.includes(b.id)} onChange={(v) => setF({ ...f, branches: v ? [...f.branches, b.id] : f.branches.filter((x) => x !== b.id) })}>{b.name}</Check>)}</div></div>}
      <div className="fields"><Field label={t('নিজে কত % ছাড় দিতে পারবেন', 'Own discount limit %')} hint={t('খালি রাখলে ভূমিকার নিয়ম', 'empty: the rule of the role')}><Percent value={f.discount_limit_bp} onChange={(discount_limit_bp) => setF({ ...f, discount_limit_bp })} /></Field><Field label={t('মাসের বেতন', 'Monthly salary')}><Money value={f.salary} onChange={(salary) => setF({ ...f, salary })} /></Field></div>
      <Problem error={work.error} />
    </Dialog>
  )
}

const dutyName = (k: string) => ({ work: t('ডিউটি', 'Duty'), night: t('রাতের ডিউটি', 'Night duty'), leave: t('ছুটি', 'Leave') })[k] ?? k
function Duty({ staff }: { staff: S[] }) {
  const p = usePeriod(7)
  const of = useLoad<{ duties: { id: number; name: string; kind: string; from_at: string; to_at: string | null; note: string | null }[] }>('duties', { from: p.from, to: p.to })
  const [adding, setAdding] = useState(false)
  return (
    <><div className="row wrap" style={{ marginBottom: 12 }}><Period from={p.from} to={p.to} onChange={p.set} /><span className="end"><Btn onClick={() => setAdding(true)}>{t('ছুটি বা বাদ পড়া হাজিরা লিখুন', 'Write leave or a missed duty')}</Btn></span></div>
      <Show of={of}>{(d) => (!d.duties.length ? <Empty title={t('এই সময়ে হাজিরা নেই', 'No duty in this period')}><p>{t('কর্মী নিজের নাম চেপে "আমার হাজিরা" থেকে কাজে আসা ও যাওয়া লেখেন।', 'Staff press their own name and then "My duty".')}</p></Empty> : <Table head={[t('কর্মী', 'Staff'), t('কী', 'Kind'), t('শুরু', 'From'), t('শেষ', 'To'), { n: t('ঘণ্টা', 'Hours') }, '']}>{d.duties.map((x) => <tr key={x.id}><td>{x.name}</td><td>{dutyName(x.kind)}</td><td>{time(x.from_at)}</td><td>{x.to_at ? time(x.to_at) : <span className="amber">{t('চলছে', 'now')}</span>}</td><td className="num">{x.to_at && x.kind !== 'leave' ? n(((Date.parse(x.to_at) - Date.parse(x.from_at)) / 3600000).toFixed(1)) : ''}</td><td className="small soft">{x.note}</td></tr>)}</Table>)}</Show>
      {adding && <NewDuty staff={staff} onClose={() => setAdding(false)} onDone={() => { setAdding(false); of.again() }} />}</>
  )
}
function NewDuty({ staff, onClose, onDone }: { staff: S[]; onClose: () => void; onDone: () => void }) {
  const live = staff.filter((s) => s.active)
  const [f, setF] = useState({ staff_id: live[0]?.id ?? 0, kind: 'leave', day: today() as string | null, from: '09:00', to: '17:00', note: '' })
  const work = useWork()
  const clock = (x: string) => /^([01]?\d|2[0-3]):[0-5]\d$/.test(digitsOf(x))
  return <Dialog title={t('ছুটি বা হাজিরা', 'Leave or duty')} onClose={onClose} onSubmit={() => work.run(async () => { await post('duties', { staff_id: f.staff_id, kind: f.kind, note: f.note, from: `${f.day} ${f.kind === 'leave' ? '00:00' : digitsOf(f.from)}`, to: f.kind === 'leave' ? undefined : `${f.day} ${digitsOf(f.to)}` }); onDone() })} foot={<Btn main type="submit" disabled={!f.day || !f.staff_id || (f.kind !== 'leave' && (!clock(f.from) || !clock(f.to))) || work.busy}>{t('লিখে রাখুন', 'Write it down')}</Btn>}><div className="fields"><Field label={t('কে', 'Who')}><Choose value={f.staff_id} onChange={(staff_id) => setF({ ...f, staff_id })} of={live.map((s) => [s.id, s.name] as [number, string])} /></Field><Field label={t('কী', 'Kind')}><Choose value={f.kind} onChange={(kind) => setF({ ...f, kind })} of={['leave', 'work', 'night'].map((k) => [k, dutyName(k)] as [string, string])} /></Field><Field label={t('কোন দিন', 'Day')}><Day value={f.day} onChange={(day) => setF({ ...f, day })} /></Field>{f.kind !== 'leave' && <><Field label={t('শুরু', 'From')}><Text value={f.from} onChange={(from) => setF({ ...f, from })} /></Field><Field label={t('শেষ', 'To')}><Text value={f.to} onChange={(to) => setF({ ...f, to })} /></Field></>}</div><Field label={t('মন্তব্য', 'Note')}><Text value={f.note} onChange={(note) => setF({ ...f, note })} /></Field><Problem error={work.error} /></Dialog>
}

interface H { id: number; action: string; subject: string | null; subject_id: number | null; before: Record<string, unknown> | null; after: Record<string, unknown> | null; reason: string | null; own_approval: number; at: string; by: string | null }
/** F113. Written by the server with each change; nobody can remove a line. */
function History({ staff }: { staff: S[] }) {
  const [who, setWho] = useState(0)
  const of = useLoad<{ history: H[] }>('history', { staff: who || undefined })
  const more = () => get('history', { staff: who || undefined, before: of.data!.history.at(-1)!.id }).then((a) => of.set({ history: [...of.data!.history, ...a.history] }), sayError)
  const words = (x: Record<string, unknown> | null) => (x ? Object.entries(x).filter(([, v]) => v !== null && v !== '').map(([k, v]) => `${k}: ${typeof v === 'object' ? JSON.stringify(v) : v}`).join(', ') : '')
  return (
    <><div style={{ marginBottom: 12, maxWidth: 260 }}><Choose aria-label={t('কার', 'Whose')} value={who} onChange={setWho} of={[[0, t('সবার', 'Everybody')], ...staff.map((s) => [s.id, s.name] as [number, string])]} /></div>
      <Show of={of}>{(d) => (!d.history.length ? <Empty title={t('কিছু নেই', 'Nothing')} /> : <><Table head={[t('কখন', 'When'), t('কে', 'Who'), t('কী', 'What'), t('আগে', 'Before'), t('পরে', 'After')]}>{d.history.map((h) => <tr key={h.id}><td className="small">{time(h.at)}</td><td>{h.by}</td><td>{doing(h.action)}{h.reason && <div className="small soft">{h.reason}</div>}{!!h.own_approval && <div className="small amber">{t('নিজেই অনুমতি দিয়েছেন', 'approved by the same person')}</div>}</td><td className="small soft" style={{ maxWidth: 260, overflowWrap: 'anywhere' }}>{words(h.before)}</td><td className="small" style={{ maxWidth: 260, overflowWrap: 'anywhere' }}>{words(h.after)}</td></tr>)}</Table>{d.history.length % 100 === 0 && <p style={{ marginTop: 10 }}><Btn onClick={more}>{t('আরও আগের', 'Earlier')}</Btn></p>}</>)}</Show></>
  )
}
