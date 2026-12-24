import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { day, daysBetween, expiryDay, parseQty, splitQty } from '../domain/calc'
import type { Alert } from '../domain/safety'
import { readCode, type Scan } from '../domain/scan'
import type { Item } from '../domain/search'
import { ApiError, call, get, Offline, post } from '../lib/api'
import * as bills from '../lib/bills'
import { change, dropLine, setLine, useBills } from '../lib/bills'
import { codes, finder, left, medicines, moveStock, now, products, stock, useData } from '../lib/data'
import { actOf, type Act, keyFor } from '../lib/keys'
import { mmyy, n, showQty, t, taka } from '../lib/lang'
import { queue } from '../lib/sync'
import { may, setting, useSession } from '../lib/session'
import { sound } from '../lib/sound'
import type { Line, Memo, Product } from '../lib/types'
import { Differ, Drug, edge, Marks } from '../ui/Drug'
import { ask, Btn, Dialog, Field, Money, say, sayError, Text, Whole } from '../ui/kit'
import { StripView } from '../ui/Strip'
import { DiscountDialog, DoseDialog, PatientDialog, RxDialog, ServiceDialog, WantDialog } from './counter/Dialogs'
import { Done, Pay } from './counter/Pay'
import { ShiftBar } from './counter/Shift'
import { useCustomerScreen } from './counter/CustomerScreen'
import { Camera } from '../ui/Camera'

export type Open = null | { what: 'patient' | 'discount' | 'pay' | 'rx' | 'service' } | { what: 'want'; name?: string; item?: Item } | { what: 'dose'; line: string } | { what: 'opening'; product: Product; scan?: Scan } | { what: 'learn'; scan: Scan } | { what: 'alike'; item: Item; other: string; scan?: Scan } | { what: 'done'; memo: Memo } | { what: 'new'; name: string }

const makeLine = (product: Product, scan?: Scan): Line => {
  const batch = scan?.batch ? (stock.get(product.id) ?? []).find((b) => b.batch_no === scan.batch && (!scan.exp || b.exp === scan.exp)) : undefined
  return { id: bills.uuid(), product: product.id, qty: product.strip_size, batch: batch?.id }
}

export function Counter() {
  useBills()
  useData((s) => s.version)
  const loading = useData((s) => s.loading)
  const bill = bills.current()
  const view = bills.view(bill)
  const [open, setOpen] = useState<Open>(null)
  const [focus, setFocus] = useState<string | null>(null)
  const [text, setText] = useState('')
  const [at, setAt] = useState(0)
  const find = useRef<HTMLInputElement>(null)
  const typed = useRef<number[]>([])
  const hits = useMemo(() => (text.trim().length > 0 ? finder.find(text, 12) : []), [text, useData.getState().version])
  const alerts = useAlerts(bill, view)
  const unanswered = alerts.filter((a) => a.level < 3 && !bill.safety[a.rule])
  const today = day(now())
  const [camera, setCamera] = useState(false)
  useCustomerScreen(view, open?.what === 'done' ? { total: open.memo.total, back: Math.max(0, (open.memo.tendered ?? 0) - open.memo.payments.filter((p) => !['due', 'advance'].includes(p.method)).reduce((s, p) => s + p.amount, 0)) } : null)

  const toFind = useCallback(() => { setFocus(null); setTimeout(() => find.current?.focus()) }, [])
  useEffect(() => { if (matchMedia('(pointer: fine)').matches) toFind() }, [bill.uuid])

  const put = useCallback(async (item: Item, scan?: Scan, sure = false) => {
    setText('')
    setAt(0)
    try {
      // Offline a medicine of the central list can still be opened: its stock is entered now and goes along with the bill.
      const product = await bills.productOf(item)
      if (['banned', 'recalled'].includes(product.state)) { sound('stop'); say(product.state === 'banned' ? t(`${product.name} নিষিদ্ধ, বিক্রি বন্ধ। আলাদা রাখুন।`, `${product.name} is banned and may not be sold. Keep it apart.`) : t(`${product.name} প্রত্যাহার করা হয়েছে, বিক্রি বন্ধ।`, `${product.name} is recalled and may not be sold.`), { stop: true }); return toFind() }
      const twin = !scan && !sure && setting('lookalike_ask') !== false ? alike(product.name) : null
      if (twin) return setOpen({ what: 'alike', item: { ...item, product: product.id }, other: twin })
      const have = bills.current().lines.find((l) => l.product === product.id && l.batch === undefined)
      if (have) { setLine(have.id, { qty: have.qty + (scan ? product.strip_size : 0) }); sound('ok'); return setFocus(have.id) }
      const rows = stock.get(product.id) ?? []
      if (product.kind !== 'service' && !rows.some((b) => b.qty > 0)) { sound('bad'); return setOpen({ what: 'opening', product, scan }) }
      const line = makeLine(product, scan)
      change((b) => ({ lines: [...b.lines, line] }))
      sound('ok')
      setFocus(line.id)
    } catch (e) { sound('bad'); sayError(e) }
  }, [])

  const scanned = useCallback((raw: string) => {
    const scan = readCode(raw)
    const id = codes.get(scan.code) ?? (scan.gtin ? codes.get(scan.gtin) : undefined)
    if (id && products.has(id)) { if (scan.exp && scan.exp < today) { sound('stop'); say(t('মেয়াদ শেষ, বিক্রি করা যাবে না। ফেরতের তালিকায় দিন।', 'It has expired and may not be sold. Put it on the return list.'), { stop: true }) } else void put({ key: `p${id}`, product: id, name: products.get(id)!.name }, scan); return true }
    return false
  }, [today])

  const enter = () => {
    const raw = text.trim()
    if (!raw) { if (bill.lines.length) act('pay'); return }
    const fast = typed.current.length > 5 && typed.current.at(-1)! - typed.current[0] < typed.current.length * 35
    typed.current = []
    if (scanned(raw)) { setText(''); return }
    if (hits.length && !(fast && /^[\dA-Z\-()\u001d]{8,}$/.test(raw))) { void put(hits[at] ?? hits[0]); return }
    if (/^[\d()\]][\x1d-\x7e]{6,}$/.test(raw)) { sound('bad'); setOpen({ what: 'learn', scan: readCode(raw) }); setText(''); return }
    sound('bad')
    setOpen({ what: 'want', name: raw })
  }

  const act = useCallback((what: Act) => {
    const b = bills.current()
    const line = b.lines.find((l) => l.id === focus) ?? b.lines.at(-1)
    if (what === 'find') { find.current?.focus(); find.current?.select() }
    if (what === 'patient') setOpen({ what: 'patient' })
    if (what === 'discount' && b.lines.length) setOpen({ what: 'discount' })
    if (what === 'same' && line) setFocus(line.id)
    if (what === 'hold') { bills.hold(); say(t('বিলটি ধরে রাখা হলো।', 'The bill is on hold.')) }
    if (what === 'next') { bills.addBill(); toFind() }
    if (what === 'want') setOpen({ what: 'want', name: text })
    if (what === 'dose' && line) setOpen({ what: 'dose', line: line.id })
    if (what === 'service') setOpen({ what: 'service' })
    if (what === 'pay') {
      const v = bills.view(b)
      if (!b.lines.length) return
      const bad = v.lines.find((l) => l.short || l.stopped)
      if (bad) { sound('stop'); setFocus(bad.line.id); return say(bad.expired ? t(`${bad.product.name}: মেয়াদ শেষ, বিক্রি করা যাবে না। ফেরতের তালিকায় দিন।`, `${bad.product.name} has expired and may not be sold. Put it on the return list.`) : t(`${bad.product.name}: মজুদে আছে ${showQty(bad.have, bad.product.strip_size, bad.product.form)}। পরিমাণ কমান বা বিকল্প নিন।`, `${bad.product.name}: only ${showQty(bad.have, bad.product.strip_size, bad.product.form)} left. Take fewer or an alternative.`), { stop: true }) }
      const why = v.lines.find((l) => l.otherFirst && !l.line.batchReason)
      if (why) { setFocus(why.line.id); return say(t('আগে মেয়াদ শেষ হবে এমন ব্যাচ আছে। অন্যটি দেওয়ার কারণ লিখুন।', 'Another batch expires earlier. Write why this one goes out.'), { stop: true }) }
      if (alertsNow.current.some((a) => a.level < 3 && !b.safety[a.rule])) { sound('stop'); document.querySelector<HTMLElement>('.c-safe button')?.focus(); return say(t('আগে পাশের সতর্কতাগুলো দেখুন।', 'Look at the warnings on the side first.'), { stop: true }) }
      if (v.needRx.length && !b.prescriptionId && !rxReady(b.rx, v.needRx, b.patient?.name)) return setOpen({ what: 'rx' })
      setOpen({ what: 'pay' })
    }
  }, [focus, text])
  const alertsNow = useRef(alerts)
  alertsNow.current = alerts

  useEffect(() => {
    const down = (e: KeyboardEvent) => {
      if (document.querySelector('dialog[open]')) return
      const what = actOf(e)
      if (what) { e.preventDefault(); act(what) }
      if (e.key === 'Escape' && document.activeElement !== find.current) { e.preventDefault(); toFind() }
    }
    addEventListener('keydown', down)
    return () => removeEventListener('keydown', down)
  }, [act])

  const close = () => { setOpen(null); if (!focus) toFind() }
  return (
    <>
      <Bills />
      <div className="counter">
        <div className="c-find">
          <input ref={find} role="combobox" aria-expanded={hits.length > 0} aria-controls="hits" aria-activedescendant={hits[at] ? `hit${at}` : undefined} aria-label={t('ওষুধ খুঁজুন', 'Find a medicine')} autoComplete="off" spellCheck={false}
            placeholder={loading ? t(`ওষুধের তালিকা আসছে, ${n(loading)}টি এসেছে`, `The list of medicines is coming, ${loading} so far`) : t('ওষুধ, জেনেরিক, বাংলা নাম বা বারকোড', 'Brand, generic, Bangla name or barcode')} value={text}
            onChange={(e) => { setText(e.target.value); setAt(0); typed.current.push(performance.now()) }}
            onKeyDown={(e) => {
              if (e.key === 'ArrowDown' && hits.length) { e.preventDefault(); setAt((i) => Math.min(i + 1, hits.length - 1)) }
              else if (e.key === 'ArrowUp' && hits.length) { e.preventDefault(); setAt((i) => Math.max(0, i - 1)) }
              else if (e.key === 'ArrowDown' && bill.lines.length) { e.preventDefault(); setFocus(bill.lines[0].id) }
              else if (e.key === 'Enter') { e.preventDefault(); enter() }
              else if (e.key === 'Escape') { setText(''); typed.current = [] }
              else if (e.key.length === 1 && typed.current.length > 60) typed.current = []
            }} />
          <kbd>{keyFor('find')}</kbd>
          <span className="only-touch"><Btn onClick={() => setCamera(true)}>{t('স্ক্যান', 'Scan')}</Btn></span>
          {text.trim() !== '' && <Hits hits={hits} at={at} text={text} onPick={(i) => put(i)} onWant={() => setOpen({ what: 'want', name: text })} onNew={() => setOpen({ what: 'new', name: text })} />}
        </div>
        <div className="c-bill" role="grid" aria-label={t('বিলের লাইন', 'Lines of the bill')}>
          <div className="b-head" role="row">{['#', t('ওষুধ', 'Medicine'), t('শক্তি', 'Strength'), t('ব্যাচ', 'Batch'), t('মেয়াদ', 'Expiry'), t('পরিমাণ', 'Quantity'), t('দাম', 'Price'), t('ছাড় %', 'Disc. %'), t('মোট', 'Total'), ''].map((h, i) => <span key={i} role="columnheader" className={i > 5 && i < 9 ? 'num' : ''} style={i === 2 || i === 5 ? { textAlign: 'right' } : undefined}>{h}</span>)}</div>
          {view.lines.map((l, i) => <BillLine key={l.line.id} no={i + 1} l={l} on={focus === l.line.id} today={today} onFocus={() => setFocus(l.line.id)} onDone={toFind} onMove={(by) => { const next = bill.lines[i + by]; next ? setFocus(next.id) : toFind() }} onDose={() => setOpen({ what: 'dose', line: l.line.id })} />)}
          {!view.lines.length && <EmptyBill />}
        </div>
        <aside className="c-side">
          <ShiftBar />
          <PatientBox bill={bill} view={view} onOpen={() => setOpen({ what: 'patient' })} onRx={() => setOpen({ what: 'rx' })} />
          <Safety alerts={alerts} bill={bill} view={view} />
          <section className="c-total">
            {(view.sums.lineDiscount + view.sums.billDiscount > 0 || view.sums.rounding !== 0) && <>
              <div className="sum"><span>{t('MRP অনুযায়ী', 'At MRP')}</span><span className="num">{taka(view.sums.gross)}</span></div>
              <div className="sum"><span>{t('ছাড়', 'Discount')}</span><span className="num">{taka(-view.sums.lineDiscount - view.sums.billDiscount)}</span></div>
              {view.sums.rounding !== 0 && <div className="sum"><span>{t('খুচরা round', 'Rounding')}</span><span className="num">{taka(view.sums.rounding)}</span></div>}
            </>}
            <div className="big" aria-live="polite" data-testid="total">{taka(view.sums.total)}</div>
            <Btn main keyName={keyFor('pay')} disabled={!bill.lines.length || unanswered.some((a) => a.level === 1 && !may('safety.pass') && !useSession.getState().online)} onClick={() => act('pay')}>{t('টাকা নিন', 'Take payment')}</Btn>
          </section>
        </aside>
        <div className="c-keys">
          {([['find', t('খোঁজ', 'Search')], ['patient', t('রোগী', 'Patient')], ['discount', t('ছাড়', 'Discount')], ['same', t('বিকল্প', 'Alternatives')], ['dose', t('খাওয়ার নিয়ম', 'Dose')], ['want', t('নেই', 'Not here')], ['service', t('সেবা', 'Service')], ['hold', t('ধরে রাখা', 'Hold')], ['pay', t('টাকা', 'Pay')]] as [Act, string][]).map(([a, name]) => <button key={a} tabIndex={-1} onClick={() => act(a)}><kbd>{keyFor(a)}</kbd>{name}</button>)}
        </div>
      </div>
      {open?.what === 'patient' && <PatientDialog bill={bill} onClose={close} />}
      {open?.what === 'discount' && <DiscountDialog bill={bill} view={view} onClose={close} />}
      {open?.what === 'dose' && <DoseDialog bill={bill} line={bill.lines.find((l) => l.id === open.line)!} onClose={() => { setOpen(null); toFind() }} />}
      {open?.what === 'want' && <WantDialog name={open.name ?? ''} item={open.item} onClose={() => { setText(''); close() }} />}
      {open?.what === 'service' && <ServiceDialog onPick={(i) => { setOpen(null); void put(i) }} onClose={close} />}
      {camera && <Camera onRead={(raw) => { if (!scanned(raw)) { sound('bad'); setCamera(false); setOpen({ what: 'learn', scan: readCode(raw) }) } }} onClose={() => setCamera(false)} />}
      {open?.what === 'rx' && <RxDialog bill={bill} view={view} onClose={close} onDone={() => { setOpen(null); setTimeout(() => act('pay')) }} />}
      {open?.what === 'pay' && <Pay bill={bill} view={view} onClose={close} onDone={(memo) => setOpen({ what: 'done', memo })} />}
      {open?.what === 'done' && <Done memo={open.memo} onClose={() => { setOpen(null); toFind() }} />}
      {open?.what === 'opening' && <OpeningDialog product={open.product} scan={open.scan} onClose={close} onWant={() => setOpen({ what: 'want', item: { key: '', name: open.product.name, product: open.product.id } })} onDone={(line) => { setOpen(null); change((b) => ({ lines: [...b.lines, line] })); setFocus(line.id) }} />}
      {open?.what === 'learn' && <LearnDialog scan={open.scan} onClose={close} onPick={(i) => { setOpen(null); void put(i, open.scan) }} />}
      {open?.what === 'new' && <NewProduct name={open.name} onClose={close} onMade={(product) => { setText(''); setOpen({ what: 'opening', product }) }} />}
      {open?.what === 'alike' && (
        <Dialog title={t('নাম দুটি কাছাকাছি। কোনটি?', 'These names are close. Which one?')} onClose={close} foot={<Btn onClick={() => { setOpen(null); setText(open.other); find.current?.focus() }}>{open.other}</Btn>}>
          <p><Differ a={open.item.name} b={open.other} /></p><p className="soft"><Differ a={open.other} b={open.item.name} /></p>
          <Btn main autoFocus onClick={() => { const i = open.item; setOpen(null); void put(i, open.scan, true) }}>{t(`হ্যাঁ, ${open.item.name}`, `Yes, ${open.item.name}`)}</Btn>
        </Dialog>
      )}
    </>
  )
}

/** Is everything that the law asks for written down? The server asks the same again. */
export const rxReady = (rx: bills.BillRx, need: Product[], patient?: string) => !!rx?.doctor.trim() && !!rx.date && !!(rx.patient.trim() || patient) && (!need.some((p) => p.schedule === 'controlled') || !!rx.bmdc.trim())

function alike(name: string): string | null {
  const low = name.toLowerCase()
  for (const l of useData.getState().meta.lookalikes) {
    const other = l.a.toLowerCase() === low ? l.b : l.b.toLowerCase() === low ? l.a : null
    if (other) return other
  }
  return null
}

/** The rules on this computer, and online also those that use health data this person may not see. */
function useAlerts(bill: ReturnType<typeof bills.current>, view: bills.BillView): Alert[] {
  const mine = bills.alerts(bill, view)
  const [more, setMore] = useState<{ key: string; alerts: Alert[] }>({ key: '', alerts: [] })
  const key = bill.patient ? `${bill.patient.id}:${view.lines.map((l) => `${l.product.id}/${l.line.dose?.per_day ?? ''}`).sort()}` : ''
  useEffect(() => {
    if (!key || !view.lines.length) return
    const i = setTimeout(() => call<{ alerts: Alert[] }>('POST', 'sales/check', { patient_id: bill.patient!.id, lines: view.lines.map((l) => ({ product_id: l.product.id, dose: l.line.dose })) }, 6).then((a) => setMore({ key, alerts: a.alerts }), () => undefined), 200)
    return () => clearTimeout(i)
  }, [key])
  const all = new Map([...mine, ...(more.key === key ? more.alerts : [])].map((a) => [a.rule + a.keys.join(), a]))
  return [...all.values()].sort((a, b) => a.level - b.level)
}

function Bills() {
  const { bills: list, open } = useBills()
  const [naming, setNaming] = useState<string | null>(null)
  return (
    <div className="bills" role="tablist" aria-label={t('খোলা বিল', 'Open bills')}>
      {list.map((b, i) => {
        const name = b.name || b.patient?.name || b.customer?.name
        return naming === b.uuid
          ? <input key={b.uuid} className="input" style={{ width: 130, minHeight: 28 }} autoFocus defaultValue={b.name} aria-label={t('বিলের নাম', 'Name of the bill')} onBlur={(e) => { change({ name: e.target.value.trim() }, b.uuid); setNaming(null) }} onKeyDown={(e) => { if (e.key === 'Enter' || e.key === 'Escape') e.currentTarget.blur() }} />
          : <button key={b.uuid} role="tab" aria-selected={b.uuid === open} aria-current={b.uuid === open || undefined} className={b.held ? 'held' : ''} onClick={() => bills.openBill(b.uuid)} onDoubleClick={() => setNaming(b.uuid)} title={t('নাম দিতে দুবার চাপুন', 'Double-click to name it')}>
            {t('বিল', 'Bill')} {n(i + 1)}{name ? `, ${name}` : ''}{b.held ? t(' (ধরে রাখা)', ' (on hold)') : ''}
          </button>
      })}
      <button onClick={() => bills.addBill()} aria-label={t('নতুন বিল', 'New bill')} title={keyFor('next')}>+</button>
      {list.length > 1 && <button style={{ marginLeft: 'auto' }} onClick={async () => { const b = bills.current(); if (!b.lines.length || await ask({ title: t('এই বিলটি বাদ দেবেন?', 'Drop this bill?'), text: t('টাকা নেওয়া হয়নি, তাই মজুদে কিছু বদলাবে না।', 'Nothing was paid, so the stock does not change.'), yes: t('বাদ দিন', 'Drop it'), stop: true })) bills.closeBill(b.uuid) }}>{t('বিল বাদ', 'Drop bill')}</button>}
    </div>
  )
}

function Hits({ hits, at, text, onPick, onWant, onNew }: { hits: Item[]; at: number; text: string; onPick: (i: Item) => void; onWant: () => void; onNew: () => void }) {
  const today = day(now())
  useEffect(() => { document.getElementById(`hit${at}`)?.scrollIntoView({ block: 'nearest' }) }, [at])
  return (
    <div className="c-drop" id="hits" role="listbox">
      {hits.map((h, i) => {
        const p = h.product ? products.get(h.product) : undefined
        const m = p ? undefined : medicines.get(h.medicine!)
        const strip = p?.strip_size ?? m?.[10] ?? 1
        const form = p?.form ?? m?.[5] ?? 'tablet'
        const rows = p ? (stock.get(p.id) ?? []).filter((b) => b.state === 'active' && b.qty > 0 && (b.exp === null || b.exp >= today)) : []
        const have = rows.reduce((s, b) => s + b.qty, 0)
        const first = rows.map((b) => b.exp).filter(Boolean).sort()[0]
        const near = !!first && daysBetween(today, first) <= 60
        const kind = { schedule: p?.schedule ?? m?.[8], cold: p?.cold ?? m?.[9] }
        const stopped = ['banned', 'recalled'].includes(p?.state ?? m?.[13] ?? '')
        return (
          <div key={h.key} id={`hit${i}`} role="option" aria-selected={i === at} className={`c-hit ${edge(kind, near)}`} onPointerDown={(e) => e.preventDefault()} onClick={() => onPick(h)}>
            <span className="cut"><span className="drug">{h.name}</span> {h.bn && <span className="small soft">{h.bn}</span>}{kind.schedule === 'controlled' && <> <span className="seal">C</span></>}</span>
            <span className={long(h.strength)}>{h.strength}</span>
            <span className="cut small soft">{h.generic}<br />{h.company}</span>
            <span className="num small">{stopped ? <span className="tag void">{t('বিক্রি বন্ধ', 'stopped')}</span> : have > 0 ? showQty(have, strip, form) : <span className="soft">{p ? t('নেই', 'none') : t('তালিকায়', 'in the list')}</span>}</span>
            <span className="num">{rows[0] ? taka(rows[0].mrp) : p?.mrp ? taka(p.mrp) : ''}</span>
          </div>
        )
      })}
      <div className="row" style={{ padding: '8px 16px' }}>
        {!hits.length && <span className="soft">{t(`"${text}" পাওয়া গেল না।`, `"${text}" was not found.`)}</span>}
        <Btn small bare onClick={onWant}>{t('"নেই" তালিকায় লিখুন', 'Write it as "not here"')}</Btn>
        {may('stock.count') && <Btn small bare onClick={onNew}>{t('নতুন ওষুধ যোগ', 'Add a new medicine')}</Btn>}
      </div>
    </div>
  )
}

function EmptyBill() {
  const last = useData.getState().meta
  return (
    <div className="state">
      <h2>{t('ওষুধের নাম লিখুন বা প্যাকেট স্ক্যান করুন', 'Write a medicine or scan its pack')}</h2>
      <p>{t('বাংলায় বা ভুল বানানে লিখলেও চলবে। পরিমাণে 2p মানে দুই পাতা, 2p3 মানে দুই পাতা তিনটি, 1b এক বক্স, 101x7 সকালে ও রাতে একটি করে ৭ দিন।', 'Bangla or a wrong spelling works too. In the quantity, 2p is two strips, 2p3 two strips and three, 1b a box, 101x7 one in the morning and at night for 7 days.')}</p>
      {!products.size && last.at > 0 && <p style={{ marginTop: 10 }}>{t('দোকানে এখনো কোনো ওষুধ তোলা হয়নি। প্রথম পাতাটি বিক্রির সময়ই তার মজুদ বসানো যাবে।', 'No medicine has been entered yet. Its stock can be set while you sell the first strip.')}</p>}
    </div>
  )
}

// ---------------------------------------------------------------------- one line

function BillLine({ no, l, on, today, onFocus, onDone, onMove, onDose }: { no: number; l: bills.LineView; on: boolean; today: string; onFocus: () => void; onDone: () => void; onMove: (by: number) => void; onDose: () => void }) {
  const { product: p, line } = l
  const strip = p.kind === 'service' ? 1 : (l.parts[0]?.batch?.strip_size ?? p.strip_size)
  const [text, setText] = useState(() => write(line.qty, strip))
  const [bad, setBad] = useState(false)
  const qty = useRef<HTMLInputElement>(null)
  const row = useRef<HTMLDivElement>(null)
  useEffect(() => { if (document.activeElement !== qty.current) setText(write(line.qty, strip)) }, [line.qty, strip])
  useEffect(() => { if (on) { if (!row.current?.contains(document.activeElement)) { qty.current?.focus(); qty.current?.select() } row.current?.scrollIntoView({ block: 'nearest' }) } }, [on])
  const read = (v: string) => {
    setText(v)
    const q = parseQty(v, strip, p.box_size)
    const wrong = !q || q.qty <= 0 || (!p.breakable && q.qty % p.strip_size !== 0)
    setBad(v.trim() !== '' && wrong)
    if (!q || wrong) return
    setLine(line.id, { qty: q.qty, ...(q.dose ? { dose: { ...line.dose, code: q.dose.join(''), per_day: q.dose.reduce((a, b) => a + b, 0), days: q.days } } : {}) })
  }
  const first = l.parts[0]
  const expired = l.expired || l.stopped
  return (
    <>
      <div ref={row} className={`b-line ${edge(p, l.near)}`} role="row" aria-current={on || undefined} onFocus={onFocus} onClick={onFocus} data-testid="line">
        <span className="soft small">{n(no)}</span>
        <span className="cut"><span className="drug">{p.name}</span> <Marks p={p} near={l.near} />{line.insteadOf && <span className="small soft"> {t('বদলে:', 'instead of')} {products.get(line.insteadOf)?.name}</span>}</span>
        <span className={long(p.strength)}>{p.strength}</span>
        <span className="cut small drug">{expired ? <span className="tag void">{l.stopped ? t('বন্ধ', 'stopped') : t('মেয়াদ শেষ', 'expired')}</span> : first?.batch?.batch_no}{l.parts.length > 1 && <span className="soft"> +{n(l.parts.length - 1)}</span>}</span>
        <span className={`small nowrap ${l.near ? 'amber strong' : ''}`}>{first?.batch ? mmyy(first.batch.exp) : ''}</span>
        <span className="b-qty">
          <input ref={qty} aria-label={t(`${p.name} কয়টি`, `Quantity of ${p.name}`)} aria-invalid={bad || l.short > 0} value={text} onChange={(e) => read(e.target.value)} onFocus={(e) => e.target.select()} onBlur={() => { setText(write(line.qty, strip)); setBad(false) }}
            onKeyDown={(e) => {
              if (e.key === 'Enter') { e.preventDefault(); onDone() }
              else if (e.key === 'ArrowDown') { e.preventDefault(); onMove(1) }
              else if (e.key === 'ArrowUp') { e.preventDefault(); onMove(-1) }
              else if (e.key === 'Delete' && e.ctrlKey) { e.preventDefault(); dropLine(line.id); onDone() }
            }} />
        </span>
        <span className="num small">{first ? taka(first.price, false) : ''}</span>
        <span><input aria-label={t('ছাড় শতাংশ', 'Discount percent')} tabIndex={-1} disabled={!!p.no_discount} defaultValue={line.discountBp !== undefined ? line.discountBp / 100 : l.auto ? l.auto / 100 : ''} key={`${line.discountBp ?? ''}-${l.auto}`} onBlur={(e) => { const v = e.target.value.trim(); const bp = v === '' ? undefined : Math.min(10000, Math.round(Number(v.replace(/[০-৯]/g, (d) => String(d.charCodeAt(0) - 0x9e6))) * 100)); if (bp === undefined || Number.isFinite(bp)) setLine(line.id, { discountBp: bp === l.auto ? undefined : bp }) }} onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); e.currentTarget.blur(); onDone() } }} /></span>
        <span className="num strong">{taka(l.total, false)}</span>
        <button className="x" tabIndex={-1} aria-label={t(`${p.name} বাদ দিন`, `Remove ${p.name}`)} onClick={(e) => { e.stopPropagation(); dropLine(line.id); onDone() }}>×</button>
      </div>
      {on && <LineOpen l={l} strip={strip} today={today} onDose={onDose} onDone={onDone} />}
    </>
  )
}

/** A strength is never cut short: 200 mg + 28.5 mg goes on two lines in smaller letters. */
const long = (s?: string | null) => `strength ${(s ?? '').length > 9 ? 'long' : ''}`
const write = (qty: number, strip: number) => { if (strip <= 1) return n(qty); const { strips, loose } = splitQty(qty, strip); return strips ? `${n(strips)}p${loose ? n(loose) : ''}` : n(loose) }

function LineOpen({ l, strip, today, onDose, onDone }: { l: bills.LineView; strip: number; today: string; onDose: () => void; onDone: () => void }) {
  const { product: p, line } = l
  const meta = useData((s) => s.meta)
  const rows = (stock.get(p.id) ?? []).filter((b) => b.state === 'active' && b.qty > 0 && (b.exp === null || b.exp >= today)).sort((a, b) => (a.exp ?? '9') < (b.exp ?? '9') ? -1 : 1)
  const loose = rows.find((b) => b.id === l.parts[0]?.batch?.id)?.loose ?? 0
  const places = meta.places.filter((x) => x.product_id === p.id).map((x) => meta.shelves.find((s) => s.id === x.shelf_id)).filter((s) => s !== undefined)
  const same = p.same_key ? [...products.values()].filter((x) => x.id !== p.id && x.same_key === p.same_key && x.active && !['banned', 'recalled'].includes(x.state)).map((x) => ({ p: x, have: left(x.id) })).sort((a, b) => b.have - a.have).slice(0, 4) : []
  if (p.kind === 'service') return null
  return (
    <div className="b-open">
      <div>
        <h3>{showQty(line.qty, strip, p.form)}{line.dose?.code && `, ${n([...line.dose.code].join('+'))}`}{line.dose?.days ? t(`, ${n(line.dose.days)} দিন`, `, ${line.dose.days} days`) : ''}</h3>
        <StripView qty={line.qty} strip={strip} form={p.form} loose={loose} breakable={!!p.breakable} />
        {l.short > 0 && <p className="red" role="alert" style={{ marginTop: 6 }}>{l.expired ? t('মেয়াদ শেষ, বিক্রি করা যাবে না। ফেরতের তালিকায় দিন।', 'It has expired and may not be sold. Put it on the return list.') : t(`মজুদে আছে ${showQty(l.have, strip, p.form)}।`, `Only ${showQty(l.have, strip, p.form)} left.`)}</p>}
        <Btn small bare onClick={onDose}>{t('খাওয়ার নিয়ম ও লেবেল', 'Dose and label')}</Btn>
      </div>
      {rows.length > 0 && (
        <div>
          <h3>{t('ব্যাচ', 'Batches')}</h3>
          {rows.slice(0, 4).map((b) => (
            <label key={b.id} className="check small" style={{ display: 'flex', minHeight: 26 }}>
              <input type="radio" name={`b${line.id}`} checked={line.batch === b.id || (line.batch === undefined && l.parts[0]?.batch?.id === b.id)} onChange={() => setLine(line.id, { batch: b.id === rows[0].id ? undefined : b.id, batchReason: undefined })} />
              <span className="drug">{b.batch_no}</span><span className={b.exp && daysBetween(today, b.exp) <= 60 ? 'amber' : 'soft'}>{mmyy(b.exp)}</span><span>{showQty(b.qty, b.strip_size, p.form)}</span><span className="soft">{taka(b.mrp)}</span>
            </label>
          ))}
          {l.otherFirst && <Text value={line.batchReason ?? ''} onChange={(v) => setLine(line.id, { batchReason: v })} placeholder={t('পরের ব্যাচ দেওয়ার কারণ', 'Why the later batch')} aria-label={t('পরের ব্যাচ দেওয়ার কারণ', 'Why the later batch')} aria-invalid={!line.batchReason} />}
        </div>
      )}
      <div>
        <h3>{t('একই উপাদান, শক্তি ও ধরন', 'Same ingredients, strength and form')}</h3>
        {same.length === 0 && <span className="small soft">{p.same_key ? t('দোকানে আর কোনোটি নেই।', 'No other in this shop.') : t('উপাদান লেখা নেই, তাই মেলানো যায় না।', 'Its ingredients are not known, so nothing can be matched.')}</span>}
        {same.map((s) => (
          <div key={s.p.id} className="row small" style={{ minHeight: 28 }}>
            <button className="btn bare small" disabled={!s.have} onClick={() => { setLine(line.id, { product: s.p.id, batch: undefined, batchReason: undefined, insteadOf: line.insteadOf ?? p.id, qty: line.qty }); onDone() }}><Drug p={s.p} /></button>
            <span className="soft">{s.p.company}</span><span>{s.have ? showQty(s.have, s.p.strip_size, s.p.form) : t('নেই', 'none')}</span><span className="soft">{s.p.mrp ? taka(s.p.mrp) : ''}</span>
          </div>
        ))}
        {l.short > 0 && <Elsewhere product={p} />}
      </div>
      {places.length > 0 && (
        <div>
          <h3>{t('রাখা আছে', 'It is in')}: <b style={{ color: 'var(--ink)' }}>{places.map((s) => s.name).join(', ')}</b></h3>
          <LittleMap lit={places.map((s) => s.id)} />
        </div>
      )}
    </div>
  )
}

function Elsewhere({ product }: { product: Product }) {
  const [list, setList] = useState<{ id: number; name: string; qty: number }[] | null>(null)
  if (useSession.getState().me!.branches.length < 2 && !list) return null
  return list ? <p className="small">{list.filter((b) => b.id !== useSession.getState().me!.branch.id).map((b) => `${b.name}: ${showQty(b.qty, product.strip_size, product.form)}`).join(', ') || t('অন্য শাখায়ও নেই।', 'The other branches have none either.')}</p>
    : <Btn small bare onClick={async () => setList((await get(`products/${product.id}/elsewhere`)).branches)}>{t('অন্য শাখায় আছে কি না', 'Do other branches have it')}</Btn>
}

export function LittleMap({ lit }: { lit: number[] }) {
  const shelves = useData((s) => s.meta.shelves)
  const cols = Math.max(12, ...shelves.map((s) => s.x + s.w))
  return <div className="map little" aria-hidden><div className="map-in" style={{ '--cols': cols } as React.CSSProperties}>{shelves.map((s) => <div key={s.id} className={`place ${s.kind} ${lit.includes(s.id) ? 'lit' : ''}`} style={{ gridColumn: `${s.x + 1} / span ${s.w}`, gridRow: `${s.y + 1} / span ${s.h}` }} />)}</div></div>
}

// ---------------------------------------------------------------------- the side

function PatientBox({ bill, view, onOpen, onRx }: { bill: ReturnType<typeof bills.current>; view: bills.BillView; onOpen: () => void; onRx: () => void }) {
  const p = bill.patient
  const age = p?.born ? Math.floor(daysBetween(p.born, day(now())) / 365.25) : null
  const facts = [age !== null && t(`${n(age)} বছর`, `${age} years`), ...(p?.health?.conditions ?? [])].filter(Boolean)
  const ready = bill.prescriptionId || (view.needRx.length && rxReady(bill.rx, view.needRx, p?.name))
  return (
    <section>
      {p || bill.customer ? (
        <div className="row top"><div className="grow"><b>{p?.name ?? bill.customer?.name ?? n(bill.customer?.phone ?? '')}</b>{facts.length > 0 && <div className="small soft">{facts.join(', ')}</div>}
          {!!p?.health?.allergies?.length && <div className="small red">{t('অ্যালার্জি', 'Allergy')}: <span className="drug">{p.health.allergies.join(', ')}</span></div>}
          {(p?.health?.pregnant || p?.health?.lactating) && <div className="small amber">{p.health.pregnant ? t('গর্ভবতী', 'Pregnant') : t('স্তন্যদান করছেন', 'Breastfeeding')}</div>}
          {!!bill.customer?.balance && <div className="small amber">{t('আগের বাকি', 'Owes')} {taka(bill.customer.balance)}</div>}{!!bill.customer?.advance && <div className="small soft">{t('অগ্রিম জমা', 'Advance')} {taka(bill.customer.advance)}</div>}</div>
          <Btn small bare onClick={onOpen}>{t('বদলান', 'Change')}</Btn></div>
      ) : <div className="row"><span className="soft grow">{t('রোগী বা ক্রেতা লেখা নেই', 'No patient or customer')}</span><Btn small bare onClick={onOpen}>{t('লিখুন', 'Add')} <kbd>{keyFor('patient')}</kbd></Btn></div>}
      {view.needRx.length > 0 && <div className="row" style={{ marginTop: 6 }}><span className="grow small">{ready ? t(`প্রেসক্রিপশন: ${bill.rx?.doctor || 'তোলা আছে'}`, `Prescription: ${bill.rx?.doctor || 'on file'}`) : <span className="red">{t('প্রেসক্রিপশনের তথ্য লাগবে', 'A prescription is needed')}</span>}</span><Btn small bare onClick={onRx}>{ready ? t('দেখুন', 'View') : t('লিখুন', 'Write')}</Btn></div>}
    </section>
  )
}

function Safety({ alerts, bill, view }: { alerts: Alert[]; bill: ReturnType<typeof bills.current>; view: bills.BillView }) {
  const meta = useData((s) => s.meta)
  const lang = t('bn', 'en') as 'bn' | 'en'
  const answer = async (a: Alert) => {
    if (a.level === 1) {
      const reason = await ask({ title: a[lang], text: t('ফার্মাসিস্ট হিসেবে কারণ লিখলে তবেই এগোনো যাবে। কারণটি থেকে যাবে।', 'As the pharmacist, write a reason to go on. It is kept.'), yes: t('কারণসহ এগোন', 'Go on with this reason'), reason: true, stop: true })
      if (reason) change((b) => ({ safety: { ...b.safety, [a.rule]: { reason } } }))
    } else change((b) => ({ safety: { ...b.safety, [a.rule]: {} } }))
  }
  return (
    <section className="c-safe col" style={{ gap: 8 }}>
      {alerts.map((a) => (
        <div key={a.rule + a.keys} className={`warn ${a.level === 1 ? 'stop' : a.level === 3 ? 'know' : ''}`} role={a.level === 1 ? 'alert' : undefined}>
          <div className="small strong">{a.level === 1 ? t('থামুন', 'Stop') : a.level === 2 ? t('দেখুন', 'Look') : t('জেনে রাখুন', 'Know')}</div>
          <div>{a[lang]}</div>
          {a.level < 3 && (bill.safety[a.rule] ? <span className="small soft">{t('দেখা হয়েছে', 'Seen')}{bill.safety[a.rule].reason && `: ${bill.safety[a.rule].reason}`}</span>
            : a.level === 1 && !may('safety.pass') ? <span className="small">{t('ফার্মাসিস্টকে ডাকুন।', 'Call the pharmacist.')}</span>
            : <Btn small onClick={() => answer(a)}>{a.level === 1 ? t('কারণ লিখুন', 'Write a reason') : t('দেখেছি', 'I have seen it')}</Btn>)}
        </div>
      ))}
      {view.cold && <label className="check cold"><input type="checkbox" checked={bill.coldPack} onChange={(e) => change({ coldPack: e.target.checked })} />{t('ফ্রিজের ওষুধ, আইসপ্যাক দেওয়া হলো', 'Fridge medicine, ice pack given')}</label>}
      {view.needRx.length > 0 && !meta.pharmacist_on && !may('rx.check') && <p className="small amber">{t('এখন কোনো ফার্মাসিস্ট দায়িত্বে নেই।', 'No pharmacist is on duty now.')}</p>}
      {view.needRx.length > 0 && <p className="small soft">{t('১২ বছরের কম শিশুর হাতে ওষুধ দেবেন না।', 'Do not hand medicine to a child under 12.')}</p>}
      {!meta.safety.on && bill.lines.length > 0 && <p className="small soft">{t('মিথস্ক্রিয়া যাচাই চালু নেই।', 'Interaction checking is not on.')}</p>}
    </section>
  )
}

// ---------------------------------------------------------------------- a medicine that is not in the books yet

/** F116: the first strip of a medicine is sold and its stock is written at the same moment. */
export function OpeningDialog({ product: p, scan, onClose, onDone, onWant }: { product: Product; scan?: Scan; onClose: () => void; onDone: (line: Line) => void; onWant?: () => void }) {
  const [batch, setBatch] = useState(scan?.batch ?? '')
  const [exp, setExp] = useState(scan?.exp ? `${scan.exp.slice(5, 7)}/${scan.exp.slice(2, 4)}` : '')
  const [mrp, setMrp] = useState<number | null>(p.mrp)
  const [cost, setCost] = useState<number | null>(null)
  const [qty, setQty] = useState('')
  const [error, setError] = useState('')
  const expDay = scan?.exp ?? expiryDay(exp)
  const parsed = parseQty(qty, p.strip_size, p.box_size)
  const medicine = !['device', 'cosmetic', 'surgical', 'sanitary'].includes(p.kind)
  const save = async () => {
    if (medicine && !expDay) return setError(t('মেয়াদ লিখুন, যেমন 06/27।', 'Write the expiry, such as 06/27.'))
    if (expDay && expDay < day(now())) return setError(t('এই পাতার মেয়াদ শেষ, বিক্রি করা যাবে না। আলাদা রাখুন।', 'This strip has expired and may not be sold. Keep it apart.'))
    if (!mrp || !parsed) return setError(t('গায়ের দাম ও কয়টি আছে লিখুন।', 'Write the price on the pack and how many there are.'))
    const opening = { uuid: bills.uuid(), batch_no: batch.trim() || '-', exp: expDay!, mrp, qty: parsed.qty, pack: p.strip_size, ...(cost ? { cost } : {}) }
    let id: number | string = `new-${opening.uuid}`
    try { id = (await post<{ batch_id: number }>(`products/${p.id}/opening`, opening)).batch_id } catch (e) {
      if (!(e instanceof Offline)) return setError((e as ApiError).message)
      await queue({ uuid: opening.uuid, type: 'opening', data: { ...opening, product_id: p.id }, at: now(), title: p.name, products: [p.id] })
    }
    await moveStock(p.id, (rows) => [...rows, { id, product_id: p.id, batch_no: opening.batch_no, exp: expDay, mrp, pack: p.strip_size, strip_size: p.strip_size, box_size: p.box_size, state: 'active', qty: opening.qty, loose: opening.qty % p.strip_size, ...(typeof id === 'string' ? { opening } : {}) }])
    onDone(makeLine(p))
  }
  return (
    <Dialog title={<><Drug p={p} />: {t('মজুদে লেখা নেই', 'not in the books')}</>} onClose={onClose} onSubmit={save} foot={<>{onWant && <Btn onClick={onWant}>{t('আসলেই নেই', 'It is really not here')}</Btn>}<Btn main type="submit">{t('মজুদ বসিয়ে বিলে নিন', 'Set the stock and sell')}</Btn></>}>
      <p className="soft">{t('হাতের পাতাটি দেখে একবার লিখুন। তাকে মোট কয়টি আছে তা-ও দিন।', 'Look at the strip in your hand and write this once, with how many are on the shelf in all.')}</p>
      <div className="fields">
        <Field label={t('ব্যাচ নম্বর', 'Batch number')}><Text value={batch} onChange={setBatch} style={{ fontFamily: 'var(--drug)' }} /></Field>
        <Field label={t('মেয়াদ (মাস/বছর)', 'Expiry (month/year)')}><Text value={exp} onChange={setExp} placeholder="06/27" /></Field>
        <Field label={p.strip_size > 1 ? t(`এক পাতার MRP (${n(p.strip_size)}টি)`, `MRP of a strip (${p.strip_size})`) : t('MRP', 'MRP')}><Money value={mrp} onChange={setMrp} /></Field>
        <Field label={t('কয়টি আছে (যেমন 5p3)', 'How many (such as 5p3)')} hint={parsed ? showQty(parsed.qty, p.strip_size, p.form) : undefined}><Text value={qty} onChange={setQty} /></Field>
        {may('cost') && <Field label={t('এক পাতার কেনা দাম (জানা থাকলে)', 'Cost of a strip (if known)')}><Money value={cost} onChange={setCost} /></Field>}
      </div>
      {error && <p className="error" role="alert">{error}</p>}
    </Dialog>
  )
}

function LearnDialog({ scan, onClose, onPick }: { scan: Scan; onClose: () => void; onPick: (i: Item) => void }) {
  const [text, setText] = useState('')
  const hits = text ? finder.find(text, 6) : []
  const pick = async (item: Item) => {
    const p = await bills.productOf(item)
    await post(`products/${p.id}/codes`, { code: scan.code })
    codes.set(scan.code, p.id)
    onPick({ ...item, product: p.id })
  }
  return (
    <Dialog title={t('এই বারকোড চেনা নেই', 'This barcode is not known')} onClose={onClose}>
      <p className="soft"><span className="drug">{scan.code}</span>. {t('কোন ওষুধ, একবার দেখিয়ে দিন। এরপর মনে থাকবে।', 'Show once which medicine it is. It is remembered from then on.')}</p>
      <Text value={text} onChange={setText} placeholder={t('ওষুধের নাম', 'Name of the medicine')} autoFocus onKeyDown={(e) => { if (e.key === 'Enter' && hits[0]) { e.preventDefault(); void pick(hits[0]).catch(sayError) } }} />
      {hits.map((h) => <Btn key={h.key} onClick={() => pick(h)}><span className="drug">{h.name}</span> <span className="strength">{h.strength}</span> <span className="soft">{h.company}</span></Btn>)}
    </Dialog>
  )
}

export const FORMS: [string, string, string][] = [['tablet', 'ট্যাবলেট', 'Tablet'], ['capsule', 'ক্যাপসুল', 'Capsule'], ['syrup', 'সিরাপ', 'Syrup'], ['suspension', 'সাসপেনশন', 'Suspension'], ['drops', 'ড্রপ', 'Drops'], ['injection', 'ইনজেকশন', 'Injection'], ['vial', 'ভায়াল', 'Vial'], ['cream', 'ক্রিম', 'Cream'], ['ointment', 'মলম', 'Ointment'], ['gel', 'জেল', 'Gel'], ['inhaler', 'ইনহেলার', 'Inhaler'], ['pen', 'পেন', 'Pen'], ['sachet', 'স্যাশে', 'Sachet'], ['suppository', 'সাপোজিটরি', 'Suppository'], ['powder', 'পাউডার', 'Powder'], ['solution', 'সলিউশন', 'Solution'], ['lotion', 'লোশন', 'Lotion'], ['spray', 'স্প্রে', 'Spray'], ['patch', 'প্যাচ', 'Patch'], ['other', 'অন্য', 'Other']]
export const KINDS: [string, string, string][] = [['allopathic', 'অ্যালোপ্যাথিক', 'Allopathic'], ['unani', 'ইউনানি', 'Unani'], ['ayurvedic', 'আয়ুর্বেদিক', 'Ayurvedic'], ['herbal', 'হারবাল', 'Herbal'], ['homeopathic', 'হোমিওপ্যাথিক', 'Homeopathic'], ['device', 'যন্ত্র', 'Device'], ['food', 'শিশুখাদ্য', 'Baby food'], ['sanitary', 'স্যানিটারি', 'Sanitary'], ['surgical', 'সার্জিক্যাল', 'Surgical'], ['cosmetic', 'প্রসাধনী', 'Cosmetic'], ['service', 'সেবা', 'Service']]
export const names = (list: [string, string, string][]) => list.map(([v, bn, en]) => [v, t(bn, en)] as [string, string])

export function NewProduct({ name, onClose, onMade }: { name: string; onClose: () => void; onMade: (p: Product) => void }) {
  const [f, setF] = useState({ name: name.replace(/^./, (c) => c.toUpperCase()), name_bn: '', generic: '', strength: '', form: 'tablet', release: '', company: '', kind: 'allopathic', schedule: '', cold: false, strip_size: 10 as number | null, box_size: 100 as number | null, breakable: true, mrp: null as number | null })
  const [error, setError] = useState<ApiError | null>(null)
  const put = (what: Partial<typeof f>) => setF((old) => ({ ...old, ...what }))
  const save = async () => {
    try {
      const generic = f.generic.split('+').map((s) => s.trim()).filter(Boolean)
      const strengths = f.strength.split('+').map((s) => s.trim())
      const { id } = await post<{ id: number }>('products', { ...f, schedule: f.schedule || null, ingredients: generic.map((g, i) => ({ name: g, strength: strengths[i] ?? null })) })
      const a = await get<{ product: Product }>(`products/${id}`)
      await (await import('../lib/data')).addProduct(a.product)
      onMade(a.product)
    } catch (e) { setError(e as ApiError) }
  }
  const medicine = ['allopathic', 'unani', 'ayurvedic', 'herbal', 'homeopathic'].includes(f.kind)
  return (
    <Dialog title={t('নতুন ওষুধ বা পণ্য', 'A new medicine or product')} wide onClose={onClose} onSubmit={save} foot={<Btn main type="submit">{t('যোগ করুন', 'Add')}</Btn>}>
      <div className="fields">
        <Field label={t('নাম, প্যাকেটে যেমন', 'Name as on the pack')}><Text value={f.name} onChange={(v) => put({ name: v })} required /></Field>
        <Field label={t('বাংলা উচ্চারণ', 'Bangla spelling')}><Text value={f.name_bn} onChange={(v) => put({ name_bn: v })} /></Field>
        <Field label={t('ধরন', 'Kind')}><select className="input" value={f.kind} onChange={(e) => put({ kind: e.target.value, ...(['device', 'food', 'sanitary', 'surgical', 'cosmetic', 'service'].includes(e.target.value) ? { form: 'other', strip_size: 1, box_size: 1 } : {}) })}>{names(KINDS).map(([v, x]) => <option key={v} value={v}>{x}</option>)}</select></Field>
        {medicine && <><Field label={t('জেনেরিক (একাধিক হলে + দিয়ে)', 'Generic (join several with +)')}><Text value={f.generic} onChange={(v) => put({ generic: v })} /></Field>
          <Field label={t('শক্তি (একই ক্রমে)', 'Strength (in the same order)')}><Text value={f.strength} onChange={(v) => put({ strength: v })} placeholder="500 mg" /></Field>
          <Field label={t('আকার', 'Form')}><select className="input" value={f.form} onChange={(e) => { const loose = ['tablet', 'capsule', 'suppository'].includes(e.target.value); put({ form: e.target.value, strip_size: loose ? f.strip_size : 1, box_size: loose ? f.box_size : 1 }) }}>{names(FORMS).map(([v, x]) => <option key={v} value={v}>{x}</option>)}</select></Field>
          <Field label={t('ধীরে ছাড়ে (SR, ER)', 'Release (SR, ER)')}><Text value={f.release} onChange={(v) => put({ release: v.toUpperCase().slice(0, 10) })} /></Field>
          <Field label={t('প্যাকেটে কী লেখা', 'What the pack says')}><select className="input" value={f.schedule} onChange={(e) => put({ schedule: e.target.value })}><option value="">{t('জানা নেই (প্রেসক্রিপশন লাগবে)', 'Not known (prescription needed)')}</option><option value="otc">{t('প্রেসক্রিপশন ছাড়া', 'Without prescription')}</option><option value="rx">{t('প্রেসক্রিপশন লাগে', 'Prescription')}</option><option value="antibiotic">{t('অ্যান্টিবায়োটিক (লাল চিহ্ন)', 'Antibiotic (red mark)')}</option><option value="controlled">{t('নিয়ন্ত্রিত', 'Controlled')}</option></select></Field></>}
        <Field label={t('কোম্পানি', 'Company')}><Text value={f.company} onChange={(v) => put({ company: v })} /></Field>
        {f.kind !== 'service' && <><Field label={t('এক পাতায় কয়টি', 'Pieces in a strip')}><Whole value={f.strip_size} onChange={(v) => put({ strip_size: v })} /></Field><Field label={t('এক বক্সে মোট কয়টি', 'Pieces in a box')}><Whole value={f.box_size} onChange={(v) => put({ box_size: v })} /></Field></>}
        <Field label={f.kind === 'service' ? t('দাম', 'Price') : t('এক পাতার MRP', 'MRP of a strip')}><Money value={f.mrp} onChange={(v) => put({ mrp: v })} /></Field>
      </div>
      {f.kind !== 'service' && <div className="row wrap"><label className="check"><input type="checkbox" checked={f.cold} onChange={(e) => put({ cold: e.target.checked })} />{t('ফ্রিজে রাখতে হয়', 'Keep in the fridge')}</label><label className="check"><input type="checkbox" checked={f.breakable} onChange={(e) => put({ breakable: e.target.checked })} />{t('পাতা কেটে বিক্রি করা যায়', 'A strip may be cut')}</label></div>}
      {error && <p className="error" role="alert">{error.message}</p>}
    </Dialog>
  )
}

