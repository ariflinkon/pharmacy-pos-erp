import { useEffect, useMemo, useRef, useState } from 'react'
import { ApiError, get, post } from '../../lib/api'
import { change, type BillView, sell } from '../../lib/bills'
import { useData } from '../../lib/data'
import { keyFor, pressed } from '../../lib/keys'
import { t, taka } from '../../lib/lang'
import { type Label, methodName, paper, printHtml, printLabels, printMemo } from '../../lib/print'
import { has, may, setting, useSession } from '../../lib/session'
import { sound } from '../../lib/sound'
import type { Bill, Memo } from '../../lib/types'
import { Btn, Dialog, Field, Money, Problem, say, sayError, Text, useWork } from '../../ui/kit'
import { ScanCheck } from './ScanCheck'
import { shareMemo } from '../../lib/share'

const WAYS = ['cash', 'bkash', 'nagad', 'rocket', 'card', 'due', 'advance'] as const
type Way = (typeof WAYS)[number]

/** F020: the customer pays in any mix. What to give back is the largest thing here. */
export function Pay({ bill, view, onClose, onDone }: { bill: Bill; view: BillView; onClose: () => void; onDone: (m: Memo) => void }) {
  const total = view.sums.total
  const shift = useData((s) => s.meta.shift)
  const [given, setGiven] = useState<Partial<Record<Way, number | null>>>({ cash: total })
  const [trx, setTrx] = useState<Record<string, string>>({})
  const [checked, setChecked] = useState(!setting('scan_check'))
  const [waiting, setWaiting] = useState<{ id: number; kind: string } | null>(null)
  const work = useWork()
  const cash = useRef<HTMLInputElement>(null)
  const other = WAYS.filter((w) => w !== 'cash').reduce((s, w) => s + (given[w] ?? 0), 0)
  const need = Math.max(0, total - other)
  const change_ = (given.cash ?? 0) - need
  const customer = bill.customer ?? (bill.patient ? { id: bill.patient.id } : null)
  const enough = change_ >= 0 && other <= total
  const noTrx = (['bkash', 'nagad', 'rocket'] as const).find((w) => given[w] && !/^[A-Za-z0-9]{6,20}$/.test((trx[w] ?? '').replace(/\s/g, '')))
  const put = (w: Way, v: number | null) => setGiven((g) => {
    const next = { ...g, [w]: v }
    if (w !== 'cash') { const rest = WAYS.filter((x) => x !== 'cash').reduce((s, x) => s + (next[x] ?? 0), 0); next.cash = Math.max(0, total - rest) }
    return next
  })
  const all = (w: Way) => setGiven(w === 'cash' ? { cash: total } : { [w]: total, cash: 0 })
  useEffect(() => { cash.current?.select() }, [])

  const finish = () => work.run(async () => {
    if (!enough || noTrx) return
    const payments = WAYS.map((w) => ({ method: w as string, amount: w === 'cash' ? need : (given[w] ?? 0), trx_id: trx[w]?.replace(/\s/g, '').toUpperCase() })).filter((p) => p.amount > 0)
    try {
      const memo = await sell(bill, payments)
      sound('ok')
      onDone({ ...memo, tendered: given.cash ? (given.cash ?? 0) + other - (given.due ?? 0) - (given.advance ?? 0) : undefined })
    } catch (e) { sound((e as ApiError).code?.startsWith('SAFETY') || (e as ApiError).code === 'EXPIRED' ? 'stop' : 'bad'); throw e }
  })
  const token = () => work.run(async () => {
    const a = await post('sales/token', { ...draftOf(bill, view) })
    const { closeBill } = await import('../../lib/bills')
    closeBill(bill.uuid)
    void printHtml(`<div class="c"><div>${t('ক্যাশে দেখান', 'Show this at the cash desk')}</div><div class="big" style="font-size:42px">${t(String(a.token).replace(/\d/g, (d: string) => String.fromCharCode(0x9e6 + Number(d))), a.token)}</div><div class="b">${taka(total)}</div></div>`, paper(80))
    say(t(`টোকেন ${a.token} দেওয়া হলো।`, `Token ${a.token} is given.`))
    onClose()
  })
  // The owner says yes on a phone; the bill goes on by itself.
  const problem = work.error as ApiError | null
  const askFor = problem?.code === 'NEEDS_APPROVAL' ? (problem.data.ask as { kind: string; amount: number; summary: string }) : null
  useEffect(() => {
    if (!waiting) return
    const i = setInterval(() => get(`approvals/${waiting.id}`).then((a) => {
      if (a.state === 'yes') { change((b) => ({ approvals: { ...b.approvals, [waiting.kind]: waiting.id } }), bill.uuid); setWaiting(null); work.clear(); sound('ok'); say(t('অনুমতি পাওয়া গেছে। টাকা নিন।', 'Approved. Take the payment.')) }
      if (a.state === 'no') { setWaiting(null); sound('bad'); say(t('অনুমতি দেওয়া হয়নি।', 'Not approved.'), { stop: true }) }
    }, () => undefined), 3000)
    return () => clearInterval(i)
  }, [waiting])

  if (setting('cashier_separate') && !bill.token && useSession.getState().online) return (
    <Dialog title={t('ক্যাশে পাঠান', 'Send to the cash desk')} onClose={onClose} foot={<Btn main autoFocus onClick={token}>{t('টোকেন দিন', 'Give a token')}</Btn>}><p>{t('ক্যাশিয়ার টাকা নিলে ওষুধ হস্তান্তর করুন।', 'Hand the medicine over once the cashier has the money.')} <b>{taka(total)}</b></p><Problem error={work.error} /></Dialog>
  )
  if (!checked) return <ScanCheck view={view} onClose={onClose} onDone={() => setChecked(true)} />
  return (
    <Dialog title={<span className="row">{t('টাকা নিন', 'Take payment')}<span className="end num" style={{ fontSize: 'var(--t24)' }}>{taka(total)}</span></span>} onClose={onClose} onSubmit={finish}
      foot={<Btn main type="submit" disabled={work.busy || !enough || !!noTrx || !!waiting}>{t('বিল শেষ', 'Finish the bill')} <kbd>Enter</kbd></Btn>}>
      <div onKeyDown={(e) => { if (pressed(e) === keyFor('pay')) { e.preventDefault(); void finish() } }} className="col">
        <div className="row"><Field label={t('নগদ দিয়েছেন', 'Cash given')}><Cash inputRef={cash} value={given.cash ?? null} onChange={(v) => put('cash', v)} /></Field>
          <div className="grow num" aria-live="polite"><div className="small soft">{change_ >= 0 ? t('ফেরত দিন', 'Give back') : t('আরও লাগবে', 'Still needed')}</div><div data-testid="change" className={change_ < 0 ? 'red' : ''} style={{ fontSize: 'var(--t24)', fontWeight: 650 }}>{taka(Math.abs(change_))}</div></div></div>
        <div className="row wrap">{notes(need).map((v) => <Btn key={v} small onClick={() => put('cash', v)}>{taka(v).replace(/[.][0০]{2}$/, '')}</Btn>)}</div>
        <div className="fields" style={{ gridTemplateColumns: 'repeat(auto-fill, minmax(150px, 1fr))' }}>
          {WAYS.filter((w) => w !== 'cash' && (w !== 'advance' || (bill.customer?.advance ?? 0) > 0)).map((w) => (
            <div key={w} className="col" style={{ gap: 4 }}>
              <Field label={methodName(w)}><Money value={given[w] ?? null} onChange={(v) => put(w, v)} onDoubleClick={() => all(w)} disabled={w === 'due' && !customer} placeholder={w === 'due' && !customer ? t('ক্রেতা লিখুন', 'name the customer') : ''} /></Field>
              {(['bkash', 'nagad', 'rocket'] as Way[]).includes(w) && !!given[w] && <Text value={trx[w] ?? ''} onChange={(v) => setTrx({ ...trx, [w]: v })} placeholder="TrxID" aria-label={`${methodName(w)} TrxID`} aria-invalid={noTrx === w} style={{ fontFamily: 'var(--drug)', textTransform: 'uppercase' }} />}
            </div>
          ))}
        </div>
        {!shift && may('pay') && <p className="small amber">{t('শিফট খোলা নেই, তাই দিন শেষে এই টাকা কোনো শিফটে মিলবে না।', 'No shift is open, so this money will not be in any shift.')}</p>}
        {!!given.due && bill.customer?.credit_limit !== undefined && (bill.customer.balance ?? 0) + given.due > bill.customer.credit_limit && <p className="small amber">{t(`বাকির সীমা ${taka(bill.customer.credit_limit)}, আগের বাকি ${taka(bill.customer.balance ?? 0)}।`, `Credit limit ${taka(bill.customer.credit_limit)}, owes ${taka(bill.customer.balance ?? 0)}.`)}</p>}
        {askFor ? <div className="warn"><p>{problem!.message}</p>{waiting ? <p className="strong">{t('মালিকের ফোনে গেছে। উত্তরের অপেক্ষায়।', 'Sent to the owner. Waiting for the answer.')}</p> : <Btn onClick={async () => { const a = await post('approvals', askFor); setWaiting({ id: a.id, kind: askFor.kind }) }}>{t('অনুমতি চান', 'Ask for approval')}</Btn>}</div> : <Problem error={work.error} />}
      </div>
    </Dialog>
  )
}

const Cash = ({ inputRef, value, onChange }: { inputRef: React.RefObject<HTMLInputElement | null>; value: number | null; onChange: (v: number | null) => void }) => <span ref={(e) => { inputRef.current = e?.querySelector('input') ?? null }}><Money value={value} onChange={onChange} autoFocus onFocus={(e) => e.target.select()} data-testid="cash" style={{ fontSize: 'var(--t24)', textAlign: 'right', width: 190 }} /></span>

/** The notes a customer is likely to give. */
function notes(need: number): number[] {
  const out = new Set<number>([need])
  for (const note of [10000, 20000, 50000, 100000]) out.add(Math.ceil(need / note) * note)
  return [...out].filter((v) => v > 0).sort((a, b) => a - b).slice(0, 5)
}

function draftOf(bill: Bill, view: BillView) {
  return { uuid: bill.uuid, total: view.sums.total, kind: bill.kind, discount: bill.discount, discount_bp: bill.discountBp, customer: bill.customer ? { id: bill.customer.id, name: bill.customer.name, phone: bill.customer.phone } : null, patient_id: bill.patient?.id ?? null, prescription_id: bill.prescriptionId, rx: bill.rx, safety: Object.entries(bill.safety).map(([rule, a]) => ({ rule, ...a })), flags: { cold_pack: bill.coldPack },
    lines: view.lines.map((l) => ({ product_id: l.product.id, qty: l.line.qty, batch_id: typeof l.line.batch === 'number' ? l.line.batch : undefined, batch_reason: l.line.batchReason, price: l.line.price, discount_bp: l.line.discountBp, dose: l.line.dose, instead_of: l.line.insteadOf })) }
}

export const labelsOf = (m: Memo): Label[] => m.lines.filter((l, i, all) => l.dose?.code && all.findIndex((x) => x.product_id === l.product_id) === i).map((l) => ({ name: `${l.was.name} ${l.was.strength ?? ''}`, patient: m.customer_name ?? '', dose: l.dose!, form: l.was.form }))

/** After the sale. Enter goes on with the next customer. */
export function Done({ memo, onClose }: { memo: Memo; onClose: () => void }) {
  const change_ = memo.tendered ? Math.max(0, memo.tendered - memo.payments.filter((p) => p.method !== 'due' && p.method !== 'advance').reduce((s, p) => s + p.amount, 0)) : 0
  const labels = useMemo(() => labelsOf(memo), [memo])
  const topics = useMemo(() => [...new Set(memo.lines.flatMap((l) => (l.schedule === 'antibiotic' ? ['course'] : []).concat(l.was.form === 'inhaler' ? ['inhaler'] : [], l.was.form === 'pen' ? ['pen'] : [])))], [memo])
  const [printed, setPrinted] = useState(0)
  const print = (width?: number) => { setPrinted((c) => c + 1); if (memo.id) void post(`bills/${memo.id}/printed`).catch(() => undefined); return printMemo(memo, width, printed > 0) }
  return (
    <Dialog title={<span className="row">{t('বিল শেষ', 'Bill finished')} <span className="drug soft">{memo.memo_no}</span></span>} onClose={onClose} foot={<Btn main autoFocus onClick={onClose}>{t('পরের ক্রেতা', 'Next customer')} <kbd>Enter</kbd></Btn>}>
      {change_ > 0 && <div><div className="soft">{t('ফেরত দিন', 'Give back')}</div><div style={{ fontSize: 'var(--t40)', fontWeight: 650, lineHeight: 1.1 }}>{taka(change_)}</div></div>}
      {memo.offline && !memo.id && <p className="small soft">{t('ইন্টারনেট নেই, বিলটি এই কম্পিউটারে রাখা আছে। সংযোগ এলে নিজে থেকে যাবে।', 'No internet. The bill is kept on this computer and goes out by itself.')}</p>}
      <div className="row wrap">
        <Btn onClick={() => print()}>{t('মেমো ছাপুন', 'Print memo')}</Btn><Btn onClick={() => print(148)}>A5</Btn><Btn onClick={() => print(210)}>A4</Btn>
        {labels.length > 0 && <Btn onClick={() => printLabels(labels)}>{t('খাওয়ার নিয়মের লেবেল', 'Dose labels')}</Btn>}
        {has('share') && memo.id && <Btn onClick={() => shareMemo(memo)}>{t('মেমো পাঠান', 'Send the memo')}</Btn>}
      </div>
      {topics.length > 0 && memo.id && <Counsel memo={memo} topics={topics} />}
    </Dialog>
  )
}

const TOPICS: Record<string, [string, string]> = { course: ['কোর্স পুরো করতে বলা হয়েছে', 'Told to finish the course'], inhaler: ['ইনহেলার নেওয়ার ধাপ দেখানো হয়েছে', 'Shown how to use the inhaler'], pen: ['ইনসুলিন পেন নেওয়ার ধাপ দেখানো হয়েছে', 'Shown how to use the pen'] }
export const topicName = (x: string) => t(...(TOPICS[x] ?? [x, x]))
function Counsel({ memo, topics }: { memo: Memo; topics: string[] }) {
  const [told, setTold] = useState<string[]>([])
  return <div><h3>{t('পরামর্শ', 'Counselling')}</h3>{topics.map((x) => <label key={x} className="check" style={{ display: 'flex' }}><input type="checkbox" checked={told.includes(x)} disabled={told.includes(x)} onChange={() => { setTold([...told, x]); post(`bills/${memo.id}/counsel`, { topic: x }).catch((e) => { setTold((o) => o.filter((y) => y !== x)); sayError(e) }) }} />{topicName(x)}</label>)}</div>
}
