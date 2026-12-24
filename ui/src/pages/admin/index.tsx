import { type ReactNode, useEffect, useRef, useState } from 'react'
import { type ApiError, BASE, call, get, post } from '../../lib/api'
import { date, n, t, taka, time } from '../../lib/lang'
import { link } from '../../lib/route'
import { wear } from '../../lib/session'
import type { Brand } from '../../lib/types'
import { ask, Btn, Check, Choose, Dialog, Empty, Field, Go, Head, Money, Pick, Problem, say, sayError, Show, Table, Text, useLater, useLoad, useWork, Whole } from '../../ui/kit'
import { Day } from '../../ui/more'
import { className } from '../stock/words'

const TABS: [string, () => string][] = [['admin', () => t('দোকান', 'Shops')], ['admin/medicines', () => t('ওষুধের তথ্যভাণ্ডার', 'Medicines')], ['admin/asked', () => t('দোকান যা তুলেছে', 'Added by shops')], ['admin/rules', () => t('নিরাপত্তা ও আইন', 'Safety and law')], ['admin/look', () => t('ব্র্যান্ড ও বার্তা', 'Brand and messages')], ['admin/history', () => t('ইতিহাস', 'History')]]

interface Over { name: string; brand: Brand; shops: number; live: number; idle: number; plans: Record<string, number>; trials: number; bought: number; medicines: number; asked: number; safety: { on: boolean; name?: string; version?: string }; backup: string | null; proved: string | null; ignored: { rule: string; level: number; text: string; shown: number; went_on: number }[] }

/** The office of the maker. It sees shops and their packages, never a patient or a bill, unless an owner opens the door for a day. */
export function Admin({ path }: { path: string }) {
  const [over, setOver] = useState<Over | null>(null)
  const [error, setError] = useState<ApiError | null>(null)
  useEffect(() => { get<Over>('admin/overview').then((o) => { wear(o.brand); setOver(o) }, (e) => { setError(e as ApiError); void get('boot').then((b) => wear(b.brand)).catch(() => undefined) }) }, [path])
  const local = () => post('local/admin').then(() => location.reload(), sayError)
  if (error) return <div className="door"><Empty title={error.status === 401 || error.status === 403 ? t('সুপার অ্যাডমিন হিসেবে ঢুকুন', 'Sign in as the administrator') : error.message}><div className="row"><a className="btn main" href={`${BASE}/admin/login`}>{t('মূল ওয়েবসাইট দিয়ে ঢুকুন', 'Sign in through the website')}</a>{(import.meta.env.DEV || ['localhost', '127.0.0.1'].includes(location.hostname)) && <Btn onClick={local}>{t('লোকাল পরীক্ষার দরজা', 'Local test door')}</Btn>}</div></Empty></div>
  if (!over) return null
  const Page = path === 'admin/medicines' ? Medicines : path === 'admin/asked' ? Asked : path === 'admin/rules' ? Rules : path === 'admin/look' ? Look : path === 'admin/history' ? History : null
  return (
    <div className="shell">
      <header className="bar"><b style={{ paddingInline: 16, alignSelf: 'center' }}>{over.brand.name}</b><span className="soft" style={{ alignSelf: 'center' }}>{t('সুপার অ্যাডমিন', 'Administrator')}</span><div className="end row" style={{ paddingInline: 12 }}><span>{over.name}</span><Btn bare onClick={() => post('admin/out').then(() => location.reload())}>{t('বের হন', 'Sign out')}</Btn></div></header>
      <nav className="tabs">{TABS.map(([to, name]) => <a key={to} {...link(to)} aria-current={to === path ? 'page' : undefined}>{name()}{to === 'admin/asked' && over.asked > 0 && ` ${n(over.asked)}`}</a>)}</nav>
      <main className="main">{Page ? <Page key={path} /> : <Shops over={over} />}</main>
    </div>
  )
}

interface Shop { id: number; name: string; owner: string | null; plan: string | null; state: string; trial: boolean; ends_at: string | null; since: string; last: string | null; idle: boolean; branches: number; staff: number; bills: number }
const PLAN: Record<string, () => string> = { starter: () => t('স্টার্টার', 'Starter'), pro: () => t('প্রো', 'Pro'), chain: () => t('চেইন', 'Chain') }
const STATE = (s: string) => ({ active: t('চলছে', 'active'), grace: t('বাড়তি সময়ে', 'in grace'), expired: t('মেয়াদ শেষ', 'expired'), suspended: t('স্থগিত', 'suspended'), revoked: t('বাতিল', 'revoked'), none: t('প্যাকেজ নেই', 'no package'), demo: t('ডেমো', 'demo') })[s] ?? s

function Shops({ over }: { over: Over }) {
  const of = useLoad<{ shops: Shop[] }>('admin/shops')
  const [seen, setSeen] = useState<any>(null)
  const look = async (s: Shop) => { if (await ask({ title: t(`${s.name}-এর তথ্য দেখবেন?`, `Look at ${s.name}?`), text: t('মালিকের অনুমতি থাকলে তবেই খুলবে। আপনি দেখেছেন, তা মালিকের ইতিহাসে লেখা থাকবে।', 'It opens only when the owner allowed it, and the owner sees that you looked.'), yes: t('দেখুন', 'Look') })) post(`admin/shops/${s.id}/support`).then(setSeen, sayError) }
  const facts: [string, ReactNode][] = [[t('চালু দোকান', 'Shops in use'), n(over.live)], [t('ট্রায়ালে', 'On trial'), n(over.trials)], [t('ট্রায়াল থেকে কিনেছে', 'Bought after the trial'), n(over.bought)], ...Object.entries(over.plans).map(([k, v]) => [PLAN[k](), n(v)] as [string, ReactNode]), [t('সাত দিন চুপ', 'Silent for a week'), n(over.idle)], [t('শেষ ব্যাকআপ', 'Last backup'), over.backup ? time(over.backup) : <span className="red">{t('হয়নি', 'none')}</span>], [t('ফেরানো পরীক্ষা', 'Restore proved'), over.proved ? time(over.proved) : <span className="amber">{t('হয়নি', 'not yet')}</span>], [t('নিরাপত্তার তথ্য', 'Safety data'), over.safety.on ? `${over.safety.name} ${over.safety.version}` : <span className="amber">{t('সেট করা হয়নি', 'not set up')}</span>]]
  return (
    <div className="page"><Head title={t('দোকান', 'Shops')} />
      <div className="two" style={{ gridTemplateColumns: 'minmax(0, 1fr) 280px' }}><div><Show of={of}>{(d) => (!d.shops.length ? <Empty title={t('এখনো কোনো দোকান নেই', 'No shops yet')}><p>{t('মূল ওয়েবসাইট থেকে কেউ প্যাকেজ নিলে এখানে আসে।', 'A shop comes here when somebody takes a package on the website.')}</p></Empty> : <Table head={[t('দোকান', 'Shop'), t('প্যাকেজ', 'Package'), { n: t('শাখা', 'Branches') }, { n: t('কর্মী', 'Staff') }, { n: t('৩০ দিনের বিল', 'Bills in 30 days') }, t('শেষ দেখা', 'Last seen')]}>{d.shops.map((s) => <Go key={s.id} onOpen={() => look(s)}><td><b>{s.name}</b><div className="small soft">{s.owner}</div></td><td>{PLAN[s.plan ?? '']?.()} <span className={['expired', 'suspended', 'revoked'].includes(s.state) ? 'red' : 'soft'}>{STATE(s.state)}{s.trial && t(', ট্রায়াল', ', trial')}</span>{s.ends_at && <div className="small soft">{t('শেষ', 'ends')} {time(s.ends_at)}</div>}</td><td className="num">{n(s.branches)}</td><td className="num">{n(s.staff)}</td><td className="num">{n(s.bills)}</td><td className="small">{s.last ? time(s.last) : ''}{s.idle && <div className="amber">{t('চুপ', 'silent')}</div>}</td></Go>)}</Table>)}</Show></div>
        <aside className="sheet pad"><dl style={{ margin: 0 }}>{facts.map(([k, v]) => <div key={k} className="row" style={{ padding: '5px 0' }}><dt className="grow soft">{k}</dt><dd style={{ margin: 0 }}>{v}</dd></div>)}</dl></aside></div>
      {over.ignored.length > 0 && <><h2 style={{ margin: '20px 0 8px' }}>{t('যে সতর্কতা সবচেয়ে বেশি উপেক্ষা হয়', 'Warnings that are passed over most')}</h2><Table head={[t('সতর্কতা', 'Warning'), { n: t('দেখানো', 'Shown') }, { n: t('উপেক্ষা', 'Passed over') }]}>{over.ignored.map((x) => <tr key={x.rule}><td>{x.text}</td><td className="num">{n(x.shown)}</td><td className="num">{n(x.went_on)}</td></tr>)}</Table></>}
      {seen && <Dialog title={seen.name} wide onClose={() => setSeen(null)}><p className="soft">{t(`${time(seen.until)} পর্যন্ত অনুমতি আছে। রোগী ও ক্রেতার নাম এখানে নেই।`, `Allowed until ${time(seen.until)}. No names of patients or customers here.`)}</p><p>{Object.entries(seen.counts).map(([k, v]) => `${k} ${n(String(v))}`).join(', ')}</p><h3>{t('যন্ত্র', 'Devices')}</h3>{seen.devices.map((x: any, i: number) => <div key={i} className="row"><span className="grow">{x.name}</span><span className="soft">{x.seen_at && time(x.seen_at)}</span></div>)}{seen.differences?.length > 0 && <p className="warn">{t(`হিসাবে ${n(seen.differences.length)}টি অমিল আছে।`, `${seen.differences.length} differences in the books.`)}</p>}<h3>{t('শেষ বিল', 'Last bills')}</h3><Table head={[t('মেমো', 'Memo'), t('অবস্থা', 'State'), { n: t('টাকা', 'Amount') }, t('সময়', 'Time')]}>{seen.bills.map((b: any, i: number) => <tr key={i}><td className="drug">{b.memo_no}</td><td>{b.state}</td><td className="num">{taka(b.total)}</td><td className="small">{time(b.at)}</td></tr>)}</Table></Dialog>}
    </div>
  )
}

interface M { id: number; brand: string; brand_bn: string | null; generic: string | null; strength: string | null; form: string; company: string | null; dar_no: string | null; schedule: string | null; cold: number; storage: string | null; strip_size: number; box_size: number; breakable: number; state: string; state_source: string | null; source: string | null; same?: { id: number; brand: string; strength: string | null; company: string | null }[]; shop?: string }
const CLASSES = (): [string, string][] => [['', t('জানা নেই', 'not known')], ...['otc', 'rx', 'antibiotic', 'controlled'].map((x) => [x, className(x)] as [string, string])]
const STATES = (): [string, string][] => [['active', t('চলছে', 'active')], ['off_market', t('বাজারে নেই', 'off the market')], ['recalled', t('প্রত্যাহার', 'recalled')], ['banned', t('নিষিদ্ধ', 'banned')]]
function Medicines() {
  const [q, setQ] = useState('')
  const [only, setOnly] = useState<'all' | 'unknown' | 'stopped'>('all')
  const of = useLoad<{ medicines: M[]; all: number; unknown: number }>('admin/medicines', { q: useLater(q.trim()), unknown: only === 'unknown' ? 1 : undefined, stopped: only === 'stopped' ? 1 : undefined })
  const [open, setOpen] = useState<M | null>(null)
  const [adding, setAdding] = useState(false)
  return (
    <div className="page"><Head title={t('ওষুধের তথ্যভাণ্ডার', 'Medicines')} note={of.data && t(`${n(of.data.all)}টি ওষুধ, ${n(of.data.unknown)}টির শ্রেণি জানা নেই`, `${of.data.all} medicines, class of ${of.data.unknown} not known`)}><span style={{ width: 230 }}><Text type="search" value={q} onChange={setQ} placeholder={t('ব্র্যান্ড, জেনেরিক বা DAR', 'Brand, generic or DAR')} aria-label={t('খুঁজুন', 'Find')} /></span><Pick label={t('কোনগুলো', 'Which')} value={only} onChange={setOnly} of={[['all', t('সব', 'All')], ['unknown', t('শ্রেণি জানা নেই', 'Class not known')], ['stopped', t('বন্ধ', 'Stopped')]]} /><Btn main onClick={() => setAdding(true)}>{t('তালিকা আনুন', 'Bring in a list')}</Btn></Head>
      <Show of={of}>{(d) => (!d.medicines.length ? <Empty title={t('কিছু পাওয়া যায়নি', 'Nothing found')} /> : <Table head={[t('ওষুধ', 'Medicine'), t('জেনেরিক', 'Generic'), t('কোম্পানি', 'Company'), t('শ্রেণি', 'Class'), t('অবস্থা', 'State'), t('সূত্র', 'Source')]}>{d.medicines.map((m) => <Go key={m.id} onOpen={() => setOpen(m)}><td><span className="drug">{m.brand}</span> <span className="strength">{m.strength}</span></td><td className="drug soft">{m.generic}</td><td className="small">{m.company}</td><td>{m.schedule ? className(m.schedule) : <span className="amber">{t('জানা নেই', 'not known')}</span>}</td><td className={m.state === 'active' ? '' : 'red'}>{STATES().find((s) => s[0] === m.state)?.[1]}</td><td className="small soft">{m.source}</td></Go>)}</Table>)}</Show>
      {open && <One m={open} onClose={() => setOpen(null)} onDone={() => { setOpen(null); of.again() }} />}{adding && <Bring onClose={() => setAdding(false)} onDone={() => { setAdding(false); of.again() }} />}
    </div>
  )
}
function One({ m, onClose, onDone, approve }: { m: M; onClose: () => void; onDone: () => void; approve?: boolean }) {
  const [f, setF] = useState(m)
  const [mrp, setMrp] = useState<number | null>(null)
  const [source, setSource] = useState('')
  const [reason, setReason] = useState('')
  const work = useWork()
  const changed = Object.fromEntries(Object.entries(f).filter(([k, v]) => v !== (m as any)[k]))
  const save = () => work.run(async () => { approve ? await post(`admin/asked/${m.id}`, { set: { ...changed, schedule: f.schedule || null } }) : await post(`admin/medicines/${m.id}`, { ...changed, reason }); say(t('রাখা হলো। সব দোকানে যাবে।', 'Saved. It goes to all shops.')); onDone() })
  const text = (k: 'brand' | 'brand_bn' | 'generic' | 'strength' | 'dar_no' | 'storage', label: string) => <Field label={label}><Text value={f[k] ?? ''} onChange={(v) => setF({ ...f, [k]: v || null })} /></Field>
  return (
    <Dialog title={<><span className="drug">{m.brand}</span> <span className="strength">{m.strength}</span></>} wide onClose={onClose} onSubmit={save} foot={<Btn main type="submit" disabled={work.busy || (!approve && !Object.keys(changed).length)}>{approve ? t('তালিকায় নিন', 'Take into the list') : t('রাখুন', 'Save')}</Btn>}>
      <div className="fields">{text('brand', t('ব্র্যান্ড', 'Brand'))}{text('brand_bn', t('বাংলায়', 'In Bangla'))}{text('generic', t('জেনেরিক', 'Generic'))}{text('strength', t('শক্তি', 'Strength'))}{text('dar_no', 'DAR')}{text('storage', t('সংরক্ষণ', 'Storage'))}<Field label={t('পাতায় কয়টি', 'In a strip')}><Whole value={f.strip_size} onChange={(v) => setF({ ...f, strip_size: v ?? 1 })} /></Field><Field label={t('বাক্সে কয়টি', 'In a box')}><Whole value={f.box_size} onChange={(v) => setF({ ...f, box_size: v ?? 1 })} /></Field><Field label={t('শ্রেণি', 'Class')} hint={t('DGDA-এর তালিকা দেখে দিন, অনুমানে নয়', 'From the DGDA list, never a guess')}><Choose value={f.schedule ?? ''} onChange={(v) => setF({ ...f, schedule: v || null })} of={CLASSES()} /></Field><Field label={t('অবস্থা', 'State')}><Choose value={f.state} onChange={(state) => setF({ ...f, state })} of={STATES()} /></Field></div>
      <div className="row"><Check on={!!f.cold} onChange={(v) => setF({ ...f, cold: v ? 1 : 0 })}>{t('ফ্রিজে রাখতে হয়', 'Needs a fridge')}</Check><Check on={!!f.breakable} onChange={(v) => setF({ ...f, breakable: v ? 1 : 0 })}>{t('পাতা কেটে বিক্রি হয়', 'Sold in pieces')}</Check></div>
      {['recalled', 'banned'].includes(f.state) && <Field label={t('কোন আদেশ, তারিখ ও সূত্র', 'Which order, date and source')}><Text value={f.state_source ?? ''} onChange={(v) => setF({ ...f, state_source: v })} /></Field>}
      {!approve && <Field label={t('কেন বদলালেন', 'Why')}><Text value={reason} onChange={setReason} /></Field>}<Problem error={work.error} />
      {!approve && <><h3>{t('নতুন MRP জানান', 'Announce a new MRP')}</h3><p className="small soft">{t('দোকান দাম বদলের পেজে দেখবে। আগের ব্যাচ নিজের গায়ে লেখা দামেই থাকে।', 'Shops see it under price changes. A batch keeps the price printed on it.')}</p><div className="row wrap" style={{ alignItems: 'end' }}><span style={{ width: 130 }}><Field label={t('এক পাতার দাম', 'Of one pack')}><Money value={mrp} onChange={setMrp} /></Field></span><span className="grow"><Field label={t('সূত্র', 'Source')}><Text value={source} onChange={setSource} /></Field></span><Btn disabled={!mrp || !source.trim()} onClick={() => work.run(async () => { await post(`admin/medicines/${m.id}/price`, { mrp, source }); say(t('জানানো হলো।', 'Announced.')); setMrp(null) })}>{t('জানান', 'Announce')}</Btn></div></>}
    </Dialog>
  )
}
function Bring({ onClose, onDone }: { onClose: () => void; onDone: () => void }) {
  const [source, setSource] = useState('')
  const [file, setFile] = useState<File>()
  const [out, setOut] = useState<{ added: number; changed: number; skipped: any[] } | null>(null)
  const work = useWork()
  const send = () => work.run(async () => { const f = new FormData(); f.append('file', file!); f.append('source', source); setOut(await call('POST', 'admin/medicines/import', f, 300)) })
  return <Dialog title={t('ওষুধের তালিকা আনুন', 'Bring in medicines')} onClose={out ? onDone : onClose} foot={out ? <Btn main onClick={onDone}>{t('শেষ', 'Finished')}</Btn> : <Btn main disabled={work.busy || !source.trim() || !file} onClick={send}>{work.busy ? t('আনা হচ্ছে', 'Working') : t('আনুন', 'Bring in')}</Btn>}>{out ? <><p>{t(`নতুন ${n(out.added)}টি, বদলেছে ${n(out.changed)}টি, বাদ গেছে ${n(out.skipped.length)}টি।`, `${out.added} new, ${out.changed} changed, ${out.skipped.length} left out.`)}</p>{out.skipped.slice(0, 30).map((s, i) => <div key={i} className="small soft">{typeof s === 'string' ? s : t(s.bn ?? JSON.stringify(s), s.en ?? JSON.stringify(s))}</div>)}</> : <><p className="soft">{t('Excel, CSV বা FHIR JSON। শুধু সেই তালিকা আনুন যা ব্যবহারের অনুমতি আপনার আছে।', 'Excel, CSV or FHIR JSON. Only a list that you are allowed to use.')}</p><Choosefile accept=".xlsx,.csv,.json" onPick={setFile} /><Field label={t('উৎস ও তারিখ', 'Source and date')}><Text value={source} onChange={setSource} /></Field></>}<Problem error={work.error} /></Dialog>
}

function Asked() {
  const of = useLoad<{ asked: M[] }>('admin/asked')
  const [open, setOpen] = useState<M | null>(null)
  const into = async (m: M, s: NonNullable<M['same']>[number]) => { if (await ask({ title: t(`"${m.brand}" আসলে "${s.brand} ${s.strength ?? ''}"?`, `Is "${m.brand}" really "${s.brand} ${s.strength ?? ''}"?`), text: t('দুটি এক হয়ে যাবে, দোকানের মজুদ ও বিক্রি ঠিক থাকবে।', 'The two become one; stock and sales of the shop stay.'), yes: t('এক করুন', 'Make one') })) post(`admin/asked/${m.id}`, { into: s.id }).then(of.again, sayError) }
  return (
    <div className="page"><Head title={t('দোকান যা তুলেছে', 'Added by shops')} note={t('দেখে নিলে সব দোকান পাবে।', 'Once checked, every shop gets it.')} />
      <Show of={of}>{(d) => (!d.asked.length ? <Empty title={t('যাচাইয়ের কিছু নেই', 'Nothing to check')} /> : <>{d.asked.map((m) => <div key={m.id} className="sheet pad" style={{ marginBottom: 8 }}><div className="row wrap"><div className="grow"><span className="drug">{m.brand}</span> <span className="strength">{m.strength}</span> <span className="soft">{m.generic}, {m.company}</span><div className="small soft">{m.shop}</div></div><Btn main onClick={() => setOpen(m)}>{t('দেখে তালিকায় নিন', 'Check and take in')}</Btn></div>{!!m.same?.length && <div className="row wrap"><span className="small soft">{t('নাকি এটি:', 'Or is it:')}</span>{m.same.map((s) => <Btn key={s.id} small onClick={() => into(m, s)}><span className="drug">{s.brand} {s.strength}</span> {s.company}</Btn>)}</div>}</div>)}</>)}</Show>
      {open && <One m={open} approve onClose={() => setOpen(null)} onDone={() => { setOpen(null); of.again() }} />}
    </div>
  )
}

interface Law { id: number; key: string; value: any; starts: string; source: string; confirmed: number; note: string | null; entered_by: string }
function Rules() {
  const of = useLoad<{ sets: any[]; lookalikes: any[]; laws: Law[] }>('admin/rules')
  const [law, setLaw] = useState<Law | null>(null)
  const [pair, setPair] = useState({ a: '', b: '', source: '', kind: 'look' })
  const [data, setData] = useState(false)
  const work = useWork()
  const use = async (id: number | null) => { if (await ask({ title: id ? t('এই তথ্যভাণ্ডার চালু করবেন?', 'Use this data?') : t('ওষুধের নিরাপত্তার সতর্কতা বন্ধ করবেন?', 'Switch the safety warnings off?'), text: id ? t('সব দোকানের কাউন্টারে এই নিয়মে সতর্কতা আসবে। ফার্মাসিস্ট দেখে অনুমোদন করেছেন?', 'Every counter warns by these rules. Has a pharmacist approved them?') : undefined, yes: id ? t('হ্যাঁ, চালু করুন', 'Yes, use it') : t('বন্ধ করুন', 'Switch off'), stop: !id })) post('admin/safety', { use: id }).then(of.again, sayError) }
  return (
    <div className="page"><Head title={t('নিরাপত্তা ও আইন', 'Safety and law')} />
      <Show of={of}>{(d) => <div className="col" style={{ gap: 22 }}>
        <section><div className="row"><h2 className="grow">{t('ওষুধের নিরাপত্তার তথ্য', 'Medicine safety data')}</h2><Btn onClick={() => setData(true)}>{t('নতুন তথ্য তুলুন', 'Add data')}</Btn></div>{!d.sets.length ? <p className="warn">{t('সেট করা হয়নি। মিথস্ক্রিয়া, অ্যালার্জি ও বয়সের সতর্কতা এখন বন্ধ, দোকানেও তা লেখা থাকে। লাইসেন্স করা তথ্যভাণ্ডার লাগবে।', 'Not set up. Warnings of interactions, allergies and age are off, and shops see that. Licensed data is needed.')}</p> : <Table head={[t('নাম', 'Name'), t('উৎস ও লাইসেন্স', 'Source and licence'), { n: t('নিয়ম', 'Rules') }, '']}>{d.sets.map((s) => <tr key={s.id}><td>{s.name} {s.version}</td><td className="small">{s.source}, {s.licence}, {date(s.dated)}</td><td className="num">{n(s.rules)}</td><td className="num">{s.active ? <Btn small onClick={() => use(null)}>{t('চালু আছে, বন্ধ করুন', 'In use, switch off')}</Btn> : <Btn small main onClick={() => use(s.id)}>{t('চালু করুন', 'Use')}</Btn>}</td></tr>)}</Table>}</section>
        <section><h2>{t('আইনের নিয়ম', 'Rules of law')}</h2><p className="small soft">{t('নিয়ম বদলানো হয় না, নতুন তারিখে নতুন নিয়ম যোগ হয়। পুরোনো বিল তার দিনের নিয়মেই থাকে।', 'A rule is not changed; a new one starts on a new day. Old bills keep the rule of their day.')}</p><Table head={[t('নিয়ম', 'Rule'), t('মান', 'Value'), t('কার্যকর', 'In force'), t('সূত্র', 'Source'), '']}>{d.laws.map((l) => <tr key={l.id}><td className="drug">{l.key}{!l.confirmed && <div className="small amber">{t('যাচাই করুন', 'check')}</div>}</td><td className="small">{Object.entries(l.value).map(([k, v]) => `${k}: ${Array.isArray(v) ? v.join(', ') : v}`).join('; ')}</td><td className="small">{date(l.starts)}</td><td className="small">{l.source}{l.note && <div className="soft">{l.note}</div>}</td><td><div className="row">{!l.confirmed && <Btn small onClick={() => post('admin/laws', { confirm: true, id: l.id, key: l.key, note: '' }).then(of.again, sayError)}>{t('মিলিয়ে দেখেছি', 'Checked')}</Btn>}<Btn small bare onClick={() => setLaw(l)}>{t('নতুন নিয়ম', 'New rule')}</Btn></div></td></tr>)}</Table></section>
        <section><h2>{t('প্রায় একই নামের ওষুধ', 'Names that look or sound alike')}</h2><form className="row wrap" style={{ alignItems: 'end' }} onSubmit={(e) => { e.preventDefault(); void work.run(async () => { await post('admin/lookalikes', pair); setPair({ ...pair, a: '', b: '' }); of.again() }) }}><Field label={t('একটি', 'One')}><Text value={pair.a} onChange={(a) => setPair({ ...pair, a })} /></Field><Field label={t('আরেকটি', 'The other')}><Text value={pair.b} onChange={(b) => setPair({ ...pair, b })} /></Field><Field label={t('সূত্র', 'Source')}><Text value={pair.source} onChange={(source) => setPair({ ...pair, source })} /></Field><Btn type="submit" disabled={!pair.a || !pair.b || !pair.source}>{t('যোগ করুন', 'Add')}</Btn></form><Problem error={work.error} />{d.lookalikes.map((x) => <div key={x.id} className="row" style={{ padding: '6px 0' }}><span className="drug grow">{x.a} / {x.b} <span className="small soft">{x.source}</span></span><Btn small bare onClick={() => post('admin/lookalikes', { drop: x.id }).then(of.again, sayError)}>{t('সরান', 'Remove')}</Btn></div>)}</section>
      </div>}</Show>
      {law && <LawDialog l={law} onClose={() => setLaw(null)} onDone={() => { setLaw(null); of.again() }} />}{data && <SafetyDialog onClose={() => setData(false)} onDone={() => { setData(false); of.again() }} />}
    </div>
  )
}
function LawDialog({ l, onClose, onDone }: { l: Law; onClose: () => void; onDone: () => void }) {
  const [value, setValue] = useState<Record<string, any>>(l.value)
  const [f, setF] = useState({ starts: null as string | null, source: '', note: '' })
  const work = useWork()
  return <Dialog title={l.key} onClose={onClose} onSubmit={() => work.run(async () => { await post('admin/laws', { key: l.key, value, ...f }); onDone() })} foot={<Btn main type="submit" disabled={!f.starts || !f.source.trim() || work.busy}>{t('নতুন নিয়ম যোগ করুন', 'Add the rule')}</Btn>}>
    {Object.entries(value).map(([k, v]) => typeof v === 'boolean' ? <Check key={k} on={v} onChange={(x) => setValue({ ...value, [k]: x })}>{k}</Check> : typeof v === 'number' || v === null ? <Field key={k} label={k}><Whole value={v} onChange={(x) => setValue({ ...value, [k]: x })} /></Field> : <Field key={k} label={k}><Text value={Array.isArray(v) ? v.join(', ') : String(v)} onChange={(x) => setValue({ ...value, [k]: Array.isArray(v) ? x.split(',').map((s) => s.trim()).filter(Boolean) : x })} /></Field>)}
    <Field label={t('কবে থেকে', 'From')}><Day value={f.starts} onChange={(starts) => setF({ ...f, starts })} /></Field><Field label={t('সূত্র (SRO বা বিজ্ঞপ্তি নম্বর)', 'Source (number of the notice)')}><Text value={f.source} onChange={(source) => setF({ ...f, source })} /></Field><Field label={t('দোকান যা পড়বে', 'What shops read')}><Text value={f.note} onChange={(note) => setF({ ...f, note })} /></Field><Problem error={work.error} /></Dialog>
}
function SafetyDialog({ onClose, onDone }: { onClose: () => void; onDone: () => void }) {
  const [f, setF] = useState<Record<string, string>>({ name: '', version: '', source: '', licence: '' })
  const [dated, setDated] = useState<string | null>(null)
  const [file, setFile] = useState<File>()
  const work = useWork()
  const labels: Record<string, string> = { name: t('নাম', 'Name'), version: 'Version', source: t('উৎস', 'Source'), licence: t('লাইসেন্স', 'Licence') }
  return <Dialog title={t('নিরাপত্তার তথ্য তুলুন', 'Add safety data')} onClose={onClose} onSubmit={() => work.run(async () => { const b = new FormData(); Object.entries({ ...f, dated: dated ?? '' }).forEach(([k, v]) => b.append(k, v)); if (file) b.append('file', file); await call('POST', 'admin/safety', b, 120); onDone() })} foot={<Btn main type="submit" disabled={work.busy}>{t('তুলুন', 'Add')}</Btn>}><p className="small soft">{t('কলাম: type, a, b, level, limits, text_bn, text_en। তোলার পর আলাদা করে চালু করতে হয়।', 'Columns: type, a, b, level, limits, text_bn, text_en. It is switched on in a separate step.')}</p><Choosefile accept=".xlsx,.csv" onPick={setFile} />{Object.keys(f).map((k) => <Field key={k} label={labels[k]}><Text value={f[k]} onChange={(v) => setF({ ...f, [k]: v })} /></Field>)}<Field label={t('তথ্যের তারিখ', 'Date of the data')}><Day value={dated} onChange={setDated} /></Field><Problem error={work.error} /></Dialog>
}

const CHANNEL: Record<string, () => string> = { whatsapp: () => 'WhatsApp', sms: () => 'SMS', email: () => t('ইমেইল', 'E-mail'), share: () => t('শেয়ার লিংক', 'Share link') }
const SWITCH: Record<string, [string, string]> = { order_page: ['দোকানের অনলাইন অর্ডারের পাতা', 'Order pages of shops'], reader: ['ছবি থেকে পড়া', 'Reading pictures'], training: ['শেখার মোড', 'Practice mode'] }
function Look() {
  const [month, setMonth] = useState('')
  const of = useLoad<any>('admin/look', { month: month || undefined })
  const [f, setF] = useState<Record<string, any>>({})
  const [ch, setCh] = useState<any>(null)
  const [keys, setKeys] = useState<any>({ sms: {}, whatsapp: {} })
  const [news, setNews] = useState({ bn: '', en: '', days: 14 as number | null })
  const work = useWork()
  const d = of.data
  const brand = d && { ...d.brand, ...f }
  const channels = ch ?? d?.channels.channels
  const put = (path: string, body: unknown, done?: () => void) => work.run(async () => { const a = await post(path, body); of.set(a); wear(a.brand); done?.(); say(t('রাখা হলো।', 'Saved.')) })
  const picture = (key: string, file?: File) => { if (!file) return; const r = new FileReader(); r.onload = () => setF((o) => ({ ...o, pictures: { ...o.pictures, [key]: String(r.result).split(',')[1] } })); r.readAsDataURL(file) }
  const one = (name: string, what: object) => setCh({ ...channels, [name]: { ...channels[name], ...what } })
  const sms = d && { ...d.channels.carriers.sms, ...keys.sms }, wa = d && { ...d.channels.carriers.whatsapp, ...keys.whatsapp }
  return (
    <div className="page"><Head title={t('ব্র্যান্ড ও বার্তা', 'Brand and messages')} /><Problem error={work.error} />
      <Show of={of}>{() => <div className="col" style={{ gap: 22 }}>
        <section className="sheet pad col"><h2>{t('সফটওয়্যারের নাম ও রং', 'Name and colours')}</h2><div className="fields"><Field label={t('নাম', 'Name')}><Text value={brand.name} onChange={(name) => setF({ ...f, name })} /></Field><Field label={t('ইংরেজিতে', 'In English')}><Text value={brand.name_en} onChange={(name_en) => setF({ ...f, name_en })} /></Field><Field label={t('রং, দিনে', 'Colour by day')}><Text type="color" value={brand.colour} onChange={(colour) => setF({ ...f, colour })} /></Field><Field label={t('রং, রাতে', 'Colour by night')}><Text type="color" value={brand.colour_dark} onChange={(colour_dark) => setF({ ...f, colour_dark })} /></Field></div>
          <div className="fields">{([['light', t('লোগো, দিনে', 'Logo by day')], ['dark', t('লোগো, রাতে', 'Logo by night')], ['icon', t('আইকন', 'Icon')], ['favicon', 'Favicon'], ['mail', t('ইমেইলের লোগো', 'Logo in e-mail')]] as const).map(([k, label]) => <label key={k} className="field"><span>{label}</span><Choosefile accept="image/png,image/svg+xml" onPick={(x) => picture(k, x)} />{f.pictures?.[k] ? <span className="small amber">{t('রাখলে বদলাবে', 'changes when saved')}</span> : brand.pictures[k] && <img src={brand.pictures[k]} alt="" style={{ height: 28, width: 'auto' }} />}</label>)}</div>
          <div className="row"><Btn main disabled={!Object.keys(f).length || work.busy} onClick={() => put('admin/brand', f, () => setF({}))}>{t('রাখুন', 'Save')}</Btn>{d.before && <Btn onClick={() => put('admin/brand', { back: true }, () => setF({}))}>{t('আগেরটিতে ফিরুন', 'Go back to the one before')}</Btn>}</div></section>
        <section className="sheet pad col"><h2>{t('বার্তার চ্যানেল', 'Channels')}</h2><Table head={[t('চ্যানেল', 'Channel'), t('অবস্থা', 'State'), t('একটির খরচ (৳)', 'Cost of one (৳)'), ...d.channels.plans.map((p: string) => t(`${PLAN[p]()}: মাসে`, `${PLAN[p]()}: a month`))]}>{Object.keys(channels).map((name) => { const c = channels[name]; return <tr key={name}><td>{CHANNEL[name]?.() ?? name}</td><td><Choose aria-label={t('অবস্থা', 'State')} value={c.mode} onChange={(mode) => one(name, { mode })} of={[['off', t('বন্ধ', 'off')], ['test', t('পরীক্ষা', 'test')], ['on', t('চালু', 'on')]]} /></td><td style={{ width: 110 }}><Money aria-label={t('খরচ', 'Cost')} value={c.cost} onChange={(cost) => one(name, { cost: cost ?? 0 })} /></td>{d.channels.plans.map((p: string) => <td key={p}><div className="row"><Check on={c.plans[p].on} onChange={(on) => one(name, { plans: { ...c.plans, [p]: { ...c.plans[p], on } } })}><span className="small">{t('আছে', 'yes')}</span></Check><span style={{ width: 80 }}><Whole aria-label={t('সংখ্যা', 'Number')} placeholder="∞" value={c.plans[p].quota} onChange={(quota) => one(name, { plans: { ...c.plans, [p]: { ...c.plans[p], quota } } })} /></span></div></td>)}</tr> })}</Table>
          <div className="half"><div className="col"><h3>SMS {!d.channels.carriers.sms.ready && <span className="amber small">{t('সেট করা হয়নি', 'not set up')}</span>}</h3><Field label={t('ঠিকানা (https)', 'Address (https)')}><Text value={sms.url ?? ''} onChange={(url) => setKeys({ ...keys, sms: { ...keys.sms, url } })} /></Field><Field label={t('ঘরগুলো', 'Fields')} hint="to={to}&msg={text}&key={key}"><Text value={sms.fields ?? ''} onChange={(fields) => setKeys({ ...keys, sms: { ...keys.sms, fields } })} /></Field><Field label={t('প্রেরকের নাম', 'Sender')}><Text value={sms.sender ?? ''} onChange={(sender) => setKeys({ ...keys, sms: { ...keys.sms, sender } })} /></Field><Field label={t('গোপন কী', 'Secret key')} hint={sms.has_key ? t('আছে, দেখানো হয় না', 'present, not shown') : undefined}><Text type="password" autoComplete="off" value={keys.sms.key ?? ''} onChange={(key) => setKeys({ ...keys, sms: { ...keys.sms, key } })} /></Field></div>
            <div className="col"><h3>WhatsApp {!d.channels.carriers.whatsapp.ready && <span className="amber small">{t('সেট করা হয়নি', 'not set up')}</span>}</h3><Field label="Phone number ID"><Text value={wa.phone_id ?? ''} onChange={(phone_id) => setKeys({ ...keys, whatsapp: { ...keys.whatsapp, phone_id } })} /></Field><Field label="Template"><Text value={wa.template ?? ''} onChange={(template) => setKeys({ ...keys, whatsapp: { ...keys.whatsapp, template } })} /></Field><Field label={t('গোপন টোকেন', 'Secret token')} hint={wa.has_key ? t('আছে, দেখানো হয় না', 'present, not shown') : undefined}><Text type="password" autoComplete="off" value={keys.whatsapp.key ?? ''} onChange={(key) => setKeys({ ...keys, whatsapp: { ...keys.whatsapp, key } })} /></Field></div></div>
          <div><Btn main disabled={work.busy} onClick={() => put('admin/channels', { channels, carriers: keys }, () => { setCh(null); setKeys({ sms: {}, whatsapp: {} }) })}>{t('চ্যানেল রাখুন', 'Save channels')}</Btn></div></section>
        <section><div className="row"><h2 className="grow">{t('কোন দোকান কত পাঠিয়েছে', 'What each shop sent')}</h2><Choose aria-label={t('মাস', 'Month')} value={month || d.months[0]} onChange={setMonth} of={d.months.map((m: string) => [m, n(m)] as [string, string])} /></div>{!d.report.length ? <p className="soft">{t('এই মাসে কোনো বার্তা যায়নি।', 'No messages this month.')}</p> : <Table head={[t('দোকান', 'Shop'), t('চ্যানেল', 'Channel'), { n: t('বার্তা', 'Messages') }, { n: t('SMS অংশ', 'Parts') }]}>{d.report.map((r: any, i: number) => <tr key={i}><td>{r.agency}</td><td>{CHANNEL[r.channel]?.()}</td><td className="num">{n(r.messages)}</td><td className="num">{n(r.parts)}</td></tr>)}</Table>}</section>
        <section className="half"><div className="sheet pad col"><h2>{t('সব দোকানের জন্য চালু বা বন্ধ', 'On or off for every shop')}</h2>{Object.entries(d.switches as Record<string, boolean>).map(([k, v]) => <Check key={k} on={v} onChange={(on) => put('admin/switches', { name: k, on })}>{t(...(SWITCH[k] ?? [k, k]))}{k === 'reader' && !d.reader && <span className="amber small"> {t('সেবা সেট করা হয়নি', 'service not set up')}</span>}</Check>)}</div>
          <div className="sheet pad col"><h2>{t('ঘোষণা', 'Announcement')}</h2><Field label={t('বাংলায়', 'Bangla')}><Text value={news.bn} onChange={(bn) => setNews({ ...news, bn })} /></Field><Field label={t('ইংরেজিতে', 'English')}><Text value={news.en} onChange={(en) => setNews({ ...news, en })} /></Field><Field label={t('কত দিন', 'Days')}><Whole value={news.days} onChange={(days) => setNews({ ...news, days })} /></Field><div><Btn disabled={!news.bn.trim()} onClick={() => put('admin/news', news, () => setNews({ bn: '', en: '', days: 14 }))}>{t('সব দোকানে দেখান', 'Show to all shops')}</Btn></div>{d.news.map((x: any) => <div key={x.id} className="row small"><span className="grow">{x.text_bn} <span className="soft">{time(x.starts_at)}</span></span>{(!x.ends_at || new Date(x.ends_at.replace(' ', 'T') + 'Z') > new Date()) && <Btn small bare onClick={() => put('admin/news', { end: x.id })}>{t('থামান', 'End')}</Btn>}</div>)}</div></section>
      </div>}</Show>
    </div>
  )
}

function History() {
  const of = useLoad<any>('admin/look')
  return <div className="page"><Head title={t('ইতিহাস', 'History')} note={t('কে কখন কী বদলেছেন। মোছা যায় না।', 'Who changed what and when. It cannot be erased.')} /><Show of={of}>{(d) => (!d.history.length ? <Empty title={t('এখনো কিছু বদলানো হয়নি', 'Nothing changed yet')} /> : <Table head={[t('কখন', 'When'), t('কে', 'Who'), t('কী', 'What'), t('কারণ', 'Reason')]}>{d.history.map((h: any, i: number) => <tr key={i}><td className="small">{time(h.at)}</td><td>{h.who}</td><td className="drug">{h.action}</td><td>{h.reason}</td></tr>)}</Table>)}</Show></div>
}

function Choosefile({ accept, onPick }: { accept: string; onPick: (f: File) => void }) {
  const pick = useRef<HTMLInputElement>(null)
  const [name, setName] = useState('')
  return <span className="row"><input ref={pick} type="file" hidden accept={accept} onChange={(e) => { const f = e.target.files?.[0]; if (f) { setName(f.name); onPick(f) } }} /><Btn small onClick={() => pick.current?.click()}>{t('ফাইল বাছুন', 'Choose a file')}</Btn><span className="small soft">{name}</span></span>
}
