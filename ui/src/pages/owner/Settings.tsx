import { useState } from 'react'
import { post } from '../../lib/api'
import { type Act, keyFor, KEYS, pressed, TAKEN } from '../../lib/keys'
import { date, n, percent, t, time } from '../../lib/lang'
import { refreshMe, useSession } from '../../lib/session'
import { printCodes, printHtml } from '../../lib/print'
import { ask, Btn, Check, Choose, Dialog, Field, Head, Money, Percent, Pick, Problem, say, sayError, Show, Table, Text, useLoad, useWork, Whole } from '../../ui/kit'
import { Day } from '../../ui/more'
import { role } from './words'

type Part = 'shop' | 'counter' | 'limits' | 'stock' | 'devices' | 'online' | 'rules'
/** One page, seven short lists. Each says what happens, not what the switch is called. */
export function Settings() {
  const [part, setPart] = useState<Part>('shop')
  const parts: [Part, string][] = [['shop', t('দোকানের পরিচয়', 'The shop')], ['counter', t('কাউন্টার ও ছাপা', 'Counter and printing')], ['limits', t('সীমা ও অনুমতি', 'Limits and rights')], ['stock', t('মজুদ ও মেয়াদ', 'Stock and expiry')], ['devices', t('শাখা ও যন্ত্র', 'Branches and devices')], ['online', t('অনলাইন ও সেবা', 'Online and services')], ['rules', t('আইনের নিয়ম', 'Rules of law')]]
  return (
    <div className="page"><Head title={t('সেটিংস', 'Settings')} />
      <div className="reports"><nav aria-label={t('সেটিংসের ভাগ', 'Parts')}><span className="only-small"><Choose aria-label={t('সেটিংসের ভাগ', 'Parts')} value={part} onChange={setPart} of={parts} /></span><div className="only-big">{parts.map(([k, name]) => <button key={k} type="button" aria-current={k === part || undefined} onClick={() => setPart(k)}>{name}</button>)}</div></nav>
        <section style={{ maxWidth: 780 }}>{part === 'shop' ? <TheShop /> : part === 'counter' ? <Counter /> : part === 'limits' ? <Limits /> : part === 'stock' ? <Stock /> : part === 'devices' ? <Devices /> : part === 'online' ? <Online /> : <Rules />}</section></div></div>
  )
}

/** What has been changed on this list, and one button that keeps it. */
function useSet() {
  const all = useSession((s) => s.me!.settings)
  const [now, setNow] = useState<Record<string, any>>({})
  const work = useWork()
  const get = (k: string) => (k in now ? now[k] : all[k])
  const set = (k: string, v: unknown) => setNow({ ...now, [k]: v })
  const save = () => work.run(async () => { await post('settings', now); await refreshMe(); setNow({}); say(t('রাখা হলো।', 'Saved.')) })
  const Save = <><Problem error={work.error} /><div><Btn main disabled={!Object.keys(now).length || work.busy} onClick={save}>{t('রাখুন', 'Save')}</Btn></div></>
  const on = (k: string, bn: string, en: string, why?: [string, string]) => <Check on={!!get(k)} onChange={(v) => set(k, v)}>{t(bn, en)}{why && <div className="small soft">{t(...why)}</div>}</Check>
  const whole = (k: string, bn: string, en: string) => <Field label={t(bn, en)}><Whole value={get(k)} onChange={(v) => v !== null && set(k, v)} /></Field>
  return { get, set, Save, on, whole, save }
}

function TheShop() {
  const shop = useSession((s) => s.me!.shop)
  const [f, setF] = useState({ name: shop.name, name_en: shop.name_en ?? '', identity: { address: '', phone: '', licence: '', pharmacist: '', registration: '', bin: '', foot: '', ...shop.identity } as Record<string, string> })
  const work = useWork()
  const one = (k: string, bn: string, en: string, hint?: [string, string]) => <Field label={t(bn, en)} hint={hint && t(...hint)}><Text value={f.identity[k] ?? ''} onChange={(v) => setF({ ...f, identity: { ...f.identity, [k]: v } })} /></Field>
  return (
    <form className="sheet pad col" onSubmit={(e) => { e.preventDefault(); void work.run(async () => { await post('shop', f); await refreshMe(); say(t('রাখা হলো।', 'Saved.')) }) }}>
      <div className="fields"><Field label={t('দোকানের নাম', 'Name')}><Text value={f.name} onChange={(name) => setF({ ...f, name })} /></Field><Field label={t('ইংরেজিতে নাম', 'Name in English')}><Text value={f.name_en} onChange={(name_en) => setF({ ...f, name_en })} /></Field></div>
      {one('address', 'ঠিকানা', 'Address')}<div className="fields">{one('phone', 'ফোন', 'Phone')}{one('licence', 'ড্রাগ লাইসেন্স নম্বর', 'Drug licence number')}{one('pharmacist', 'ফার্মাসিস্টের নাম', 'Pharmacist')}{one('registration', 'ফার্মাসিস্টের নিবন্ধন', 'Registration')}{one('bin', 'BIN (ভ্যাট নিবন্ধন থাকলে)', 'BIN (if registered for VAT)', ['BIN দিলে মেমোতে ভ্যাট আলাদা দেখায়', 'With a BIN the memo shows the VAT'])}</div>
      {one('foot', 'মেমোর নিচের কথা', 'Line under the memo', ['রোগ সারানোর দাবি লেখা যাবে না', 'No claim that something heals'])}
      <Problem error={work.error} /><div><Btn main type="submit" disabled={work.busy || !f.name.trim()}>{t('রাখুন', 'Save')}</Btn></div>
    </form>
  )
}

const ACTS = (): Record<Act, string> => ({ find: t('ওষুধ খোঁজা', 'Find a medicine'), patient: t('রোগী বা ক্রেতা', 'Patient'), discount: t('ছাড়', 'Discount'), same: t('একই জেনেরিক', 'Same generic'), hold: t('বিল ধরে রাখা', 'Hold'), pay: t('টাকা নেওয়া', 'Pay'), next: t('নতুন বিল', 'New bill'), want: t('"নেই" লেখা', 'Not here'), dose: t('খাওয়ার নিয়ম', 'How to take'), service: t('সেবা', 'Service') })
function Counter() {
  const s = useSet()
  const keys = (s.get('keys') ?? {}) as Record<string, string>
  const [catching, setCatching] = useState<Act | null>(null)
  const names = ACTS()
  const press = (e: React.KeyboardEvent, act: Act) => {
    if (['Shift', 'Control', 'Alt', 'Meta', 'Tab'].includes(e.key)) return
    e.preventDefault()
    if (e.key === 'Escape') return setCatching(null)
    const p = pressed(e)
    if (p.length === 1 || TAKEN.includes(p) || /^Alt\+[1-6]$/.test(p) || p === 'Ctrl+K') return say(t(`${p} ব্যবহার করা যাবে না, এটি অন্য কাজে লাগে।`, `${p} is already in use.`), { stop: true })
    const other = (Object.keys(KEYS) as Act[]).find((a) => a !== act && (keys[a] ?? KEYS[a]) === p)
    if (other) return say(t(`${p} এখন "${names[other]}"-এর জন্য।`, `${p} is for "${names[other]}".`), { stop: true })
    s.set('keys', { ...keys, [act]: p })
    setCatching(null)
  }
  const test = () => printHtml(`<div class="c"><b style="font-size:18px">${t('প্রিন্টার ঠিক আছে', 'The printer works')}</b><p>${t('বাংলা: ক্ষ জ্ঞ ঞ্চ স্ত্র, ১২৩৪৫', 'Letters: I l 1 O 0')}</p><p class="d">Il1 O0 500 mg</p></div>`, `@page{size:${s.get('memo_width')}mm auto;margin:2mm}`)
  return (
    <div className="col"><div className="sheet pad col">
      <div className="fields"><Field label={t('মেমোর কাগজ', 'Memo paper')}><Choose value={Number(s.get('memo_width'))} onChange={(v) => s.set('memo_width', v)} of={[[58, t('৫৮ মিমি রোল', '58 mm roll')], [80, t('৮০ মিমি রোল', '80 mm roll')], [148, 'A5'], [210, 'A4']]} /></Field><Field label={t('লেবেলের মাপ', 'Label size')}><Choose value={s.get('label_size')} onChange={(v) => s.set('label_size', v)} of={['38x25', '50x25', '50x40'].map((x) => [x, n(x.replace('x', ' × ')) + t(' মিমি', ' mm')] as [string, string])} /></Field><Field label={t('খুচরা টাকা গোল করা', 'Round cash to')}><Choose value={Number(s.get('round_step'))} onChange={(v) => s.set('round_step', v)} of={[[0, t('গোল নয়', 'no rounding')], [50, t('৫০ পয়সায়', '50 poisha')], [100, t('১ টাকায়', '1 taka')], [500, t('৫ টাকায়', '5 taka')]]} /></Field></div>
      <div className="row"><Btn onClick={test}>{t('প্রিন্টার পরীক্ষা করুন', 'Test the printer')}</Btn><Btn onClick={() => printCodes([{ name: 'TEST 500 mg', code: 'TEST-123' }])}>{t('লেবেল পরীক্ষা', 'Test a label')}</Btn></div>
      {s.on('sounds', 'স্ক্যান ও ভুলের শব্দ', 'Sounds for scans and mistakes')}
      {s.on('scan_check', 'দেওয়ার আগে প্যাকেট স্ক্যান করে মেলানো', 'Scan each pack before handing over', ['ভুল ওষুধ হাতে যাওয়া আটকায়', 'Stops the wrong medicine from leaving'])}
      {s.on('lookalike_ask', 'প্রায় একই নামের ওষুধ হলে জিজ্ঞেস করবে', 'Ask when two names look alike')}
      {s.on('cashier_separate', 'বিল করেন একজন, টাকা নেন আরেকজন', 'One bills, another takes the money', ['বিক্রেতার বিল ক্যাশ কাউন্টারে যায়', 'Bills go to the cash desk'])}
      {s.on('customer_screen', 'ক্রেতার দিকে দ্বিতীয় পর্দা', 'A second screen for the customer')}
      {s.get('customer_screen') && <Field label={t('সেখানে যে বিকাশ বা নগদ নম্বরের QR দেখাবে', 'Number for the payment QR there')}><Text value={s.get('pay_number') ?? ''} onChange={(v) => s.set('pay_number', v)} /></Field>}
      {s.on('rx_queue', 'প্রেসক্রিপশন সারিতে যাবে, ফার্মাসিস্ট দেখার পর বিল', 'Prescriptions queue until the pharmacist has checked them')}
      {s.Save}</div>
      <div className="sheet pad col"><h2>{t('কীবোর্ড শর্টকাট', 'Keyboard shortcuts')}</h2><p className="small soft">{t('ঘরে চাপ দিয়ে নতুন কী চাপুন।', 'Press a box, then the new key.')}</p>
        <div className="fields">{(Object.keys(KEYS) as Act[]).map((a) => <div key={a} className="row"><span className="grow">{names[a]}</span><button type="button" className="btn small" style={{ minWidth: 76 }} onClick={() => setCatching(a)} onBlur={() => setCatching(null)} onKeyDown={(e) => catching === a && press(e, a)}>{catching === a ? t('কী চাপুন', 'press') : <kbd>{keys[a] ?? KEYS[a]}</kbd>}</button></div>)}</div>
        <div className="row"><Btn onClick={() => s.set('keys', {})}>{t('আগের মতো করুন', 'Set back')}</Btn><Btn onClick={() => printHtml(`<h1 style="font-size:20px">${t('কাউন্টারের শর্টকাট', 'Counter shortcuts')}</h1><br><table style="font-size:16px">${(Object.keys(KEYS) as Act[]).map((a) => `<tr style="border-bottom:1px solid #999"><td class="d" style="padding:7px"><b>${keyFor(a)}</b></td><td>${names[a]}</td></tr>`).join('')}</table>`, '@page{size:A5;margin:10mm}')}>{t('কার্ড ছাপুন', 'Print a card')}</Btn>{s.Save}</div></div></div>
  )
}

function Limits() {
  const s = useSet()
  const limit = s.get('discount_limit_bp') as Record<string, number>
  return (
    <div className="sheet pad col"><h2>{t('নিজে কত ছাড় দিতে পারবেন', 'Discount without asking')}</h2>
      <div className="fields">{['manager', 'pharmacist', 'seller'].map((r) => <Field key={r} label={`${role(r)} %`}><Percent value={limit[r]} onChange={(v) => v !== null && s.set('discount_limit_bp', { ...limit, [r]: v })} /></Field>)}</div>
      <h2>{t('এর বেশি হলে অনুমতি লাগবে', 'Above this, permission is needed')}</h2>
      <div className="fields"><Field label={t('বিল বাতিল', 'Cancelling a bill')}><Money value={s.get('void_limit')} onChange={(v) => v !== null && s.set('void_limit', v)} /></Field><Field label={t('মজুদ সমন্বয়', 'Stock adjustment')}><Money value={s.get('adjust_limit')} onChange={(v) => v !== null && s.set('adjust_limit', v)} /></Field><Field label={t('নতুন ক্রেতার বাকির সীমা', 'Credit of a new customer')}><Money value={s.get('default_credit_limit')} onChange={(v) => v !== null && s.set('default_credit_limit', v)} /></Field>{s.whole('return_days', 'কত দিনের মধ্যে ফেরত', 'Returns within days')}</div>
      <h2>{t('কে কী দেখবেন', 'Who sees what')}</h2>
      {s.on('manager_sees_cost', 'ম্যানেজার কেনা দাম ও লাভ দেখবেন', 'The manager sees cost and profit')}{s.on('store_sees_cost', 'স্টোরকিপার কেনা দাম দেখবেন', 'The storekeeper sees cost')}{s.on('owner_sees_health', 'মালিক রোগীর স্বাস্থ্যের তথ্য দেখবেন', 'The owner sees the health of patients', ['কে কখন দেখলেন তা লেখা থাকে', 'Who looked is written down'])}
      {s.on('one_person', 'দোকানে একজনই কাজ করেন', 'One person runs the shop', ['নিজের কাজে নিজেই অনুমতি দিতে পারবেন, ইতিহাসে তা লেখা থাকবে', 'May approve their own work; the history says so'])}{s.on('closing_blind', 'শিফট বন্ধে আগে গুনতে হবে, থাকার কথা কত তা পরে দেখাবে', 'Count first when closing a shift, then see what should be there')}
      <h2>{t('ছাড় ও বোনাস', 'Discounts and bonus')}</h2>
      <div className="fields"><Field label={t('সদস্যদের ছাড় %', 'Members %')}><Percent value={s.get('member_discount_bp')} onChange={(v) => v !== null && s.set('member_discount_bp', v)} /></Field><Field label={t('বিক্রির বোনাস %', 'Sales bonus %')} hint={t('শুধু OTC পণ্যে। প্রেসক্রিপশনের ওষুধে বোনাস দেওয়া যায় না।', 'On OTC goods only, never on prescription medicine.')}><Percent value={s.get('bonus_bp')} onChange={(v) => v !== null && s.set('bonus_bp', v)} /></Field></div>
      {s.Save}<Discounts /></div>
  )
}
const KIND = (): [string, string][] => [['allopathic', t('অ্যালোপ্যাথিক', 'Allopathic')], ['unani', t('ইউনানি', 'Unani')], ['ayurvedic', t('আয়ুর্বেদিক', 'Ayurvedic')], ['herbal', t('হারবাল', 'Herbal')], ['homeopathic', t('হোমিও', 'Homeopathic')], ['device', t('যন্ত্র', 'Devices')], ['surgical', t('সার্জিক্যাল', 'Surgical')], ['food', t('খাবার', 'Food')], ['cosmetic', t('প্রসাধনী', 'Cosmetics')], ['other', t('অন্যান্য', 'Other')]]
function Discounts() {
  const of = useLoad<{ discounts: { id: number; scope: string; value: string; bp: number; starts: string | null; ends: string | null; active: number }[]; companies: string[] }>('discounts')
  const [f, setF] = useState({ scope: 'company', value: '', bp: null as number | null, starts: null as string | null, ends: null as string | null })
  const work = useWork()
  const name = (x: { scope: string; value: string }) => (x.scope === 'kind' ? (KIND().find((k) => k[0] === x.value)?.[1] ?? x.value) : x.value)
  return (
    <><h2>{t('কোম্পানি বা ধরন ধরে ছাড়', 'Discount by company or kind')}</h2><Show of={of} rows={2}>{(d) => <>{d.discounts.map((x) => <div key={x.id} className="row"><span className="grow">{name(x)} <b>{percent(x.bp)}</b> <span className="small soft">{x.starts && date(x.starts)}{x.ends && ` – ${date(x.ends)}`}</span></span><Btn small onClick={() => post('discounts', { ...x, active: !x.active }).then(of.again, sayError)}>{x.active ? t('বন্ধ করুন', 'Switch off') : t('চালু করুন', 'Switch on')}</Btn></div>)}
      <form className="row wrap" style={{ alignItems: 'end' }} onSubmit={(e) => { e.preventDefault(); void work.run(async () => { await post('discounts', f); setF({ ...f, value: '', bp: null }); of.again() }) }}><Pick label={t('কী ধরে', 'By')} value={f.scope} onChange={(scope) => setF({ ...f, scope, value: '' })} of={[['company', t('কোম্পানি', 'Company')], ['kind', t('ধরন', 'Kind')]]} /><Choose aria-label={t('কোনটি', 'Which')} value={f.value} onChange={(value) => setF({ ...f, value })} of={[['', t('বাছুন', 'Choose')], ...(f.scope === 'kind' ? KIND() : d.companies.map((c) => [c, c] as [string, string]))]} /><span style={{ width: 80 }}><Field label="%"><Percent value={f.bp} onChange={(bp) => setF({ ...f, bp })} /></Field></span><span style={{ width: 118 }}><Field label={t('শুরু', 'From')}><Day value={f.starts} onChange={(starts) => setF({ ...f, starts })} /></Field></span><span style={{ width: 118 }}><Field label={t('শেষ', 'To')}><Day value={f.ends} onChange={(ends) => setF({ ...f, ends })} /></Field></span><Btn type="submit" disabled={!f.value || !f.bp}>{t('যোগ করুন', 'Add')}</Btn></form></>}</Show><Problem error={work.error} /></>
  )
}

function Stock() {
  const s = useSet()
  const deg = (k: string, bn: string, en: string) => <Field label={t(bn, en)}><Text value={n(String(Number(s.get(k)) / 10))} inputMode="decimal" onChange={(v) => { const x = Number(v.replace(/[০-৯]/g, (d) => String(d.charCodeAt(0) - 0x9e6))); if (Number.isFinite(x)) s.set(k, Math.round(x * 10)) }} /></Field>
  const days = s.get('alert_days') as number[]
  return (
    <div className="sheet pad col"><h2>{t('মেয়াদের কত দিন আগে জানাবে', 'Warn this many days before expiry')}</h2>
      <div className="row wrap">{[180, 120, 90, 60, 45, 30, 15].map((d) => <Check key={d} on={days.includes(d)} onChange={(v) => s.set('alert_days', v ? [...days, d].sort((a, b) => b - a) : days.filter((x) => x !== d))}>{t(`${n(d)} দিন`, `${d} days`)}</Check>)}</div>
      <h2>{t('কত কিনতে হবে তার হিসাব', 'How much to buy')}</h2><div className="fields">{s.whole('lead_days', 'মাল আসতে কত দিন', 'Days for a delivery')}{s.whole('cover_days', 'কত দিনের মাল রাখবেন', 'Days to have in stock')}{s.whole('safety_days', 'হাতে বাড়তি কত দিন', 'Days to spare')}{s.whole('refill_before', 'নিয়মিত ওষুধ শেষের কত দিন আগে মনে করাবে', 'Remind of refills, days before')}</div>
      <h2>{t('তাপমাত্রার সীমা (°সে.)', 'Limits of temperature (°C)')}</h2><div className="fields">{deg('fridge_min', 'ফ্রিজ, সবচেয়ে কম', 'Fridge, lowest')}{deg('fridge_max', 'ফ্রিজ, সবচেয়ে বেশি', 'Fridge, highest')}{deg('room_max', 'ঘর, সবচেয়ে বেশি', 'Room, highest')}</div>
      <h2>{t('ছবি কত মাস থাকবে', 'Pictures are kept, in months')}</h2><div className="fields">{s.whole('rx_photo_months', 'প্রেসক্রিপশন', 'Prescriptions')}{s.whole('invoice_months', 'চালান', 'Invoices')}</div>
      {s.Save}</div>
  )
}

function Devices() {
  const of = useLoad<{ devices: { id: number; name: string; kind: string; branch_id: number; counter_id: number | null; seen_at: string | null; clock_off: number }[]; counters: { id: number; branch_id: number; name: string; letter: string }[] }>('devices')
  const shops = useLoad<{ branches: { id: number; name: string; active: number; identity: Record<string, string> }[]; may: Record<string, any> }>('branches')
  const [code, setCode] = useState<string | null>(null)
  const [pair, setPair] = useState<'here' | 'phone' | null>(null)
  const [branch, setBranch] = useState<{ id?: number; name: string; identity: Record<string, string> } | null>(null)
  const work = useWork()
  const name = (id: number) => shops.data?.branches.find((b) => b.id === id)?.name ?? ''
  const drop = async (id: number, what: string) => { if (await ask({ title: t(`${what} বাদ দেবেন?`, `Remove ${what}?`), text: t('এই যন্ত্র থেকে আর ঢোকা যাবে না। আগে এর জমা থাকা বিল পাঠিয়ে নিন।', 'Nobody can sign in from it any more. Let it send its waiting bills first.'), yes: t('বাদ দিন', 'Remove'), stop: true })) await work.run(async () => { const { del } = await import('../../lib/api'); await del(`devices/${id}`); of.again() }) }
  return (
    <div className="col"><section className="sheet pad col"><div className="row"><h2 className="grow">{t('শাখা', 'Branches')}</h2><Btn small onClick={() => setBranch({ name: '', identity: {} })}>{t('নতুন শাখা', 'New branch')}</Btn></div>
      <Show of={shops} rows={2}>{(d) => <>{d.branches.map((b) => <div key={b.id} className="row"><span className="grow">{b.name} <span className="small soft">{b.identity?.address}</span></span><Btn small bare onClick={() => setBranch({ id: b.id, name: b.name, identity: b.identity ?? {} })}>{t('বদলান', 'Change')}</Btn></div>)}</>}</Show></section>
      <section className="sheet pad col"><h2>{t('কাউন্টার ও যন্ত্র', 'Counters and devices')}</h2><p className="small soft">{t('যে কম্পিউটার বা ফোন একবার যুক্ত করবেন, সেখান থেকে কর্মীরা PIN দিয়ে ঢুকবেন।', 'Staff sign in with a PIN on a computer or phone that was paired once.')}</p>
        <div className="row wrap"><Btn main onClick={() => setPair('here')}>{t('এই কম্পিউটার যুক্ত করুন', 'Pair this computer')}</Btn><Btn onClick={() => setPair('phone')}>{t('ফোন বা অন্য কম্পিউটার', 'A phone or another computer')}</Btn><Btn onClick={() => work.run(async () => { await post('counters', {}); of.again() })}>{t('আরেকটি কাউন্টার', 'Another counter')}</Btn></div><Problem error={work.error} />
        <Show of={of} rows={3}>{(d) => <Table head={[t('যন্ত্র', 'Device'), t('কোথায়', 'Where'), t('শেষ দেখা', 'Last seen'), '']}>{d.devices.map((x) => { const c = d.counters.find((k) => k.id === x.counter_id); return <tr key={x.id}><td>{x.name}</td><td>{name(x.branch_id)}{c && `, ${c.name} (${c.letter})`}</td><td className="small">{x.seen_at ? time(x.seen_at) : ''}{Math.abs(x.clock_off) > 300 && <div className="amber">{t(`ঘড়ি ${n(Math.round(Math.abs(x.clock_off) / 60))} মিনিট ভুল`, `clock is ${Math.round(Math.abs(x.clock_off) / 60)} minutes off`)}</div>}</td><td className="num"><Btn small bare onClick={() => drop(x.id, x.name)}>{t('বাদ দিন', 'Remove')}</Btn></td></tr> })}</Table>}</Show></section>
      {pair && of.data && <PairDialog how={pair} counters={of.data.counters.map((c) => ({ ...c, taken: of.data!.devices.some((x) => x.counter_id === c.id), where: name(c.branch_id) }))} onClose={() => setPair(null)} onCode={(c) => { setPair(null); setCode(c) }} onDone={() => { setPair(null); void refreshMe(); of.again() }} />}
      {code && <Dialog title={t('যন্ত্র যুক্ত করার কোড', 'Pairing code')} onClose={() => { setCode(null); of.again() }}><p>{t('অন্য যন্ত্রে এই অ্যাপ খুলে কোডটি লিখুন। দশ মিনিট চলবে, একবারই।', 'Open the app on the other device and write this code. It works once, for ten minutes.')}</p><p className="drug" style={{ fontSize: 'var(--t24)', letterSpacing: '.2em', textAlign: 'center' }}><b>{code}</b></p></Dialog>}
      {branch && <BranchDialog b={branch} onClose={() => setBranch(null)} onDone={() => { setBranch(null); shops.again(); of.again(); void refreshMe() }} />}</div>
  )
}
function PairDialog({ how, counters, onClose, onCode, onDone }: { how: 'here' | 'phone'; counters: { id: number; name: string; letter: string; taken: boolean; where: string }[]; onClose: () => void; onCode: (c: string) => void; onDone: () => void }) {
  const [counter, setCounter] = useState(how === 'here' ? (counters.find((c) => !c.taken)?.id ?? 0) : 0)
  const [name, setName] = useState(how === 'here' ? t('কাউন্টারের কম্পিউটার', 'Counter computer') : t('ফোন', 'Phone'))
  const work = useWork()
  return <Dialog title={how === 'here' ? t('এই কম্পিউটার যুক্ত করুন', 'Pair this computer') : t('ফোন বা অন্য কম্পিউটার', 'A phone or another computer')} onClose={onClose} onSubmit={() => work.run(async () => { const a = await post(how === 'here' ? 'devices/here' : 'devices/code', { counter: counter || null, name }); how === 'here' ? onDone() : onCode(a.code) })} foot={<Btn main type="submit" disabled={work.busy}>{how === 'here' ? t('যুক্ত করুন', 'Pair') : t('কোড দিন', 'Get a code')}</Btn>}><Field label={t('যন্ত্রের নাম', 'Name of the device')}><Text value={name} onChange={setName} /></Field><Field label={t('কোন কাউন্টার', 'Which counter')} hint={t('মেমোর নম্বর কাউন্টার ধরে চলে, তাই এক কাউন্টারে এক যন্ত্র', 'Memo numbers run by counter, so one device for each')}><Choose value={counter} onChange={setCounter} of={[[0, t('কাউন্টার নয় (গণনা, মালিকের ফোন)', 'Not a counter')], ...counters.map((c) => [c.id, `${c.where}, ${c.name} (${c.letter})${c.taken ? t(', যন্ত্র আছে', ', has a device') : ''}`] as [number, string])]} /></Field><Problem error={work.error} /></Dialog>
}
function BranchDialog({ b, onClose, onDone }: { b: { id?: number; name: string; identity: Record<string, string> }; onClose: () => void; onDone: () => void }) {
  const [f, setF] = useState(b)
  const work = useWork()
  return <Dialog title={b.id ? b.name : t('নতুন শাখা', 'New branch')} onClose={onClose} onSubmit={() => work.run(async () => { await post('branches', f); onDone() })} foot={<Btn main type="submit" disabled={!f.name.trim() || work.busy}>{t('রাখুন', 'Save')}</Btn>}><Field label={t('শাখার নাম', 'Name')}><Text value={f.name} onChange={(name) => setF({ ...f, name })} autoFocus /></Field>{([['address', t('ঠিকানা', 'Address')], ['phone', t('ফোন', 'Phone')], ['licence', t('এই শাখার ড্রাগ লাইসেন্স', 'Drug licence of this branch')]] as const).map(([k, label]) => <Field key={k} label={label}><Text value={f.identity[k] ?? ''} onChange={(v) => setF({ ...f, identity: { ...f.identity, [k]: v } })} /></Field>)}<Problem error={work.error} /></Dialog>
}

interface RulesOf { laws: { key: string; value: unknown; starts: string; source: string; confirmed: number; note: string | null }[]; support: string | null; reader: boolean; plans: string | null }
function Online() {
  const s = useSet()
  const me = useSession((x) => x.me!)
  const of = useLoad<RulesOf>('rules')
  const work = useWork()
  const [slow] = useState(me.package)
  const support = (on: boolean) => work.run(async () => { await post('support', { on }); of.again() })
  const url = s.get('order_slug') ? `${location.origin}${document.querySelector<HTMLMetaElement>('meta[name=base]')?.content ?? ''}/o/${s.get('order_slug')}` : ''
  return (
    <div className="col"><div className="sheet pad col"><h2>{t('প্যাকেজ', 'Package')}</h2><p>{slow.name ?? slow.plan ?? ''} {slow.ends_at ? t(`${time(slow.ends_at)} পর্যন্ত`, `until ${time(slow.ends_at)}`) : ''}{slow.trial && t(', ট্রায়াল চলছে', ', trial')}</p>{of.data?.plans && <div><a className="btn" href={of.data.plans}>{t('আমার অ্যাকাউন্ট খুলুন', 'Open my account')}</a></div>}</div>
      <div className="sheet pad col"><h2>{t('অনলাইনে অর্ডার নেওয়া', 'Orders online')}</h2>{s.on('order_page', 'ক্রেতা লিংকে তালিকা বা প্রেসক্রিপশনের ছবি পাঠাতে পারবেন', 'Customers send a list or a prescription through a link', ['ড্রাগ লাইসেন্স তোলা থাকলে তবেই চালু হয় (আইন ২০২৩, ধারা ১৪)', 'Only with a drug licence entered (Act of 2023, section 14)'])}
        {me.settings.order_page && url && <div className="row"><span className="drug cut grow">{url}</span><Btn small onClick={() => navigator.clipboard.writeText(url).then(() => say(t('লিংক কপি হলো।', 'Copied.')))}>{t('কপি', 'Copy')}</Btn></div>}
        <h2>{t('ছবি থেকে পড়া', 'Reading pictures')}</h2>{of.data && !of.data.reader && <p className="small amber">{t('সেট করা হয়নি। সেবা চালু করলে সুপার অ্যাডমিন জানাবেন।', 'Not set up. The administrator has to connect the service.')}</p>}{s.on('reader_on', 'প্রেসক্রিপশন ও চালানের ছবি থেকে লাইন পড়া', 'Read lines from pictures of prescriptions and invoices', ['চালু করলে ছবিটি পড়ার জন্য এই দোকানের বাইরের একটি সেবায় যায়। দোকান বা রোগীর নাম আলাদা করে পাঠানো হয় না, তবে ছবিতে লেখা থাকলে সেটি যায়। কোনো AI শেখানোর কাজে লাগানো হয় না।', 'The picture goes to a service outside this shop to be read. No name is sent beside it, but what is written on the picture goes with it. It is not used to train any AI.'])}{s.Save}</div>
      <div className="sheet pad col"><h2>{t('সাপোর্টকে দেখতে দেওয়া', 'Letting support look')}</h2><p className="small soft">{t('আপনি অনুমতি না দিলে কেউ দোকানের তথ্য দেখতে পারেন না। অনুমতি ২৪ ঘণ্টার, আর তখনও রোগী ও ক্রেতার নাম দেখা যায় না।', 'Nobody sees the data of the shop unless you allow it. It lasts 24 hours, and names of patients and customers stay hidden.')}</p>{of.data?.support ? <div className="row"><span className="grow">{t(`${time(of.data.support)} পর্যন্ত দেখতে পারবেন`, `Allowed until ${time(of.data.support)}`)}</span><Btn stop onClick={() => support(false)}>{t('এখনই বন্ধ করুন', 'Stop now')}</Btn></div> : <div><Btn onClick={() => support(true)}>{t('২৪ ঘণ্টার জন্য অনুমতি দিন', 'Allow for 24 hours')}</Btn></div>}<Problem error={work.error} /></div>
      {!me.shop.training && !me.shop.demo && <div className="sheet pad col"><h2>{t('শেখার মোড', 'Practice')}</h2><p className="small soft">{t('ভুয়া তথ্যে বিক্রি, গণনা, ফেরত সব অনুশীলন করুন। আসল হিসাবে কিছু লেখা হয় না।', 'Practise with invented data. Nothing reaches the real books.')}</p><div><Btn onClick={() => work.run(async () => { await post('training/enter'); location.reload() })}>{t('অনুশীলন শুরু করুন', 'Start to practise')}</Btn></div></div>}</div>
  )
}

const LAW = (): Record<string, string> => ({ vat: t('ভ্যাট', 'VAT'), prescription: t('প্রেসক্রিপশন', 'Prescriptions'), never_sold: t('যা কখনো বিক্রি নয়', 'Never sold'), mrp: 'MRP', supervision: t('ফার্মাসিস্টের তত্ত্বাবধান', 'Supervision'), licence: t('ড্রাগ লাইসেন্স', 'Drug licence'), online: t('অনলাইনে বিক্রি', 'Selling online'), antibiotic: t('অ্যান্টিবায়োটিক', 'Antibiotics'), shop_care: t('দোকানের যত্ন', 'Care of the shop'), model: t('মডেল ফার্মেসি', 'Model pharmacy'), controlled: t('নিয়ন্ত্রিত ওষুধ', 'Controlled medicine'), keeping: t('সংরক্ষণ', 'Keeping'), otc_list: t('OTC তালিকা', 'OTC list') })
function Rules() {
  const of = useLoad<RulesOf>('rules')
  const today = useSession((s) => s.me!.today)
  return (
    <div className="col"><p className="warn">{t('এটি আইনি পরামর্শ নয়। নিয়মগুলো বদলায়; "যাচাই করুন" লেখা থাকলে মূল বিজ্ঞপ্তি বা আপনার পরামর্শকের সঙ্গে মিলিয়ে নিন।', 'This is not legal advice. Rules change; where it says "check", compare with the notice itself or ask your adviser.')}</p>
      <Show of={of}>{(d) => <>{d.laws.map((l, i) => { const first = d.laws.findIndex((x) => x.key === l.key && x.starts <= today) === i; return <section key={i} className="sheet pad" style={first ? undefined : { opacity: 0.7 }}><div className="row"><h2 className="grow">{LAW()[l.key] ?? l.key}</h2>{!l.confirmed && <span className="amber small strong">{t('যাচাই করুন', 'Check')}</span>}</div><p>{(l.note ?? '').replace(/^যাচাই করুন:\s*/, '')}</p><p className="small soft">{t('কার্যকর', 'In force')} {date(l.starts)}{!first && (l.starts > today ? t(' থেকে', ' onwards') : t(', এখন আর নয়', ', no longer'))}. {t('সূত্র', 'Source')}: {l.source}</p></section> })}</>}</Show></div>
  )
}
