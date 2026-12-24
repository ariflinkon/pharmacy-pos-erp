import { create } from 'zustand'
import * as calc from '../domain/calc'
import { check, type Alert, type Drug, type Health } from '../domain/safety'
import { ApiError, Offline, post } from './api'
import { medicines, moveStock, now, products, setMeta, stock, useData } from './data'
import { queue, sendSoon } from './sync'
import { local } from './store'
import { setting, useSession } from './session'
import type { Bill, Line, Memo, Product, StockRow } from './types'

export type BillRx = Bill['rx']
export const uuid = () => crypto.randomUUID()
export const newBill = (): Bill => ({ uuid: uuid(), name: '', held: false, lines: [], customer: null, patient: null, discount: 0, discountBp: 0, kind: 'retail', rx: null, prescriptionId: null, safety: {}, approvals: {}, coldPack: false, counsels: [], at: Date.now() })

/** The open bills of this counter. They are written down at every change, so a power cut loses nothing. */
export const useBills = create<{ bills: Bill[]; open: string }>(() => { const b = newBill(); return { bills: [b], open: b.uuid } })

export async function loadBills() {
  const kept = await local().get<{ bills: Bill[]; open: string }>('bills', 'open')
  if (kept?.bills.length) useBills.setState(kept)
  else { const b = newBill(); useBills.setState({ bills: [b], open: b.uuid }) }
}
const keep = () => { const { bills, open } = useBills.getState(); void local().put('bills', 'open', { bills, open }) }

export const current = () => { const { bills, open } = useBills.getState(); return bills.find((b) => b.uuid === open) ?? bills[0] }
export function change(what: Partial<Bill> | ((b: Bill) => Partial<Bill>), id = useBills.getState().open) {
  useBills.setState(({ bills }) => ({ bills: bills.map((b) => (b.uuid === id ? { ...b, ...(typeof what === 'function' ? what(b) : what) } : b)) }))
  keep()
}
export function openBill(id: string) { useBills.setState(({ bills }) => ({ open: id, bills: bills.map((b) => (b.uuid === id ? { ...b, held: false } : b)) })); keep() }
export function addBill(bill = newBill()) { useBills.setState(({ bills }) => ({ bills: [...bills, bill], open: bill.uuid })); keep(); return bill }
export function closeBill(id: string) {
  useBills.setState(({ bills, open }) => {
    const at = bills.findIndex((b) => b.uuid === id)
    const rest = bills.filter((b) => b.uuid !== id)
    if (!rest.length) rest.push(newBill())
    return { bills: rest, open: open === id ? rest[Math.min(Math.max(0, at), rest.length - 1)].uuid : open }
  })
  keep()
}
/** Puts the bill aside and goes on with the next customer. */
export function hold(id = useBills.getState().open) {
  const bill = useBills.getState().bills.find((b) => b.uuid === id)
  if (!bill?.lines.length) return
  change({ held: true }, id)
  const free = useBills.getState().bills.find((b) => !b.lines.length && b.uuid !== id)
  free ? openBill(free.uuid) : addBill()
}

export const setLine = (id: string, what: Partial<Line>) => change((b) => ({ lines: b.lines.map((l) => (l.id === id ? { ...l, ...what } : l)) }))
export const dropLine = (id: string) => change((b) => ({ lines: b.lines.filter((l) => l.id !== id) }))

// ---------------------------------------------------------------------- the same sums as the server

export const needsRx = (p: Product) => ['rx', 'antibiotic', 'controlled'].includes(p.schedule ?? '') || (p.schedule === null && p.kind === 'allopathic')
const MEDICINE = ['allopathic', 'unani', 'ayurvedic', 'herbal', 'homeopathic']
const vatBp = (p: Product) => p.vat_bp ?? (MEDICINE.includes(p.kind) ? useData.getState().meta.vat.medicine_bp : useData.getState().meta.vat.other_bp) ?? 0

export function autoDiscount(p: Product, bill: Bill): number {
  const { discounts, groups } = useData.getState().meta
  const day = calc.businessDay(now(), Number(setting('day_ends_at') ?? 0))
  const rules = discounts.filter((d) => (!d.starts || d.starts <= day) && (!d.ends || d.ends >= day) && ((d.scope === 'company' && d.value === p.company) || (d.scope === 'kind' && d.value === p.kind))).map((d) => d.bp)
  const member = ['antibiotic', 'controlled'].includes(p.schedule ?? '') ? 0 : (groups.find((g) => g.id === bill.customer?.group_id)?.discount_bp ?? 0)
  return Math.max(p.discount_bp, member, 0, ...rules)
}

export interface PartView { line: string; batch: StockRow | null; qty: number; price: number; pack: number; gross: number; discount: number; share: number; net: number; vat: number; bp: number }
export interface LineView { line: Line; product: Product; parts: PartView[]; short: number; have: number; expired: boolean; stopped: boolean; total: number; auto: number; otherFirst: boolean; near: boolean }
export interface BillView { lines: LineView[]; sums: ReturnType<typeof calc.bill>; ok: boolean; needRx: Product[]; cold: boolean; antibiotic: boolean }

export function view(bill: Bill): BillView {
  const today = calc.day(now())
  const used = new Map<string, number>()
  const flat: { line: Line; product: Product; batch: StockRow | null; qty: number; price: number; pack: number; bp: number }[] = []
  const lines: Omit<LineView, 'parts' | 'total'>[] = []
  for (const line of bill.lines) {
    const product = products.get(line.product)
    if (!product) continue
    const auto = autoDiscount(product, bill)
    const stopped = ['banned', 'recalled'].includes(product.state)
    if (product.kind === 'service') {
      flat.push({ line, product, batch: null, qty: line.qty, price: Math.min(line.price ?? product.mrp ?? 0, product.mrp ?? 0), pack: 1, bp: line.discountBp ?? auto })
      lines.push({ line, product, short: 0, have: 0, expired: false, stopped, auto, otherFirst: false, near: false })
      continue
    }
    const rows = (stock.get(product.id) ?? []).filter((b) => b.state === 'active')
    const free = rows.map((b) => ({ id: b.id, exp: b.exp, qty: b.qty - (used.get(String(b.id)) ?? 0) }))
    const picked = stopped ? { parts: [], short: line.qty } : calc.pickBatches(line.qty, free, today, line.batch ?? null)
    const natural = calc.pickBatches(line.qty, free, today)
    for (const part of picked.parts) {
      const batch = rows.find((b) => b.id === part.id)!
      used.set(String(part.id), (used.get(String(part.id)) ?? 0) + part.qty)
      flat.push({ line, product, batch, qty: part.qty, price: Math.min(line.price ?? batch.mrp, batch.mrp), pack: batch.pack, bp: line.discountBp ?? auto })
    }
    const have = free.reduce((s, b) => s + (b.exp === null || b.exp >= today ? Math.max(0, b.qty) : 0), 0)
    const first = picked.parts[0] ? rows.find((b) => b.id === picked.parts[0].id) : undefined
    lines.push({ line, product, short: picked.short, have, stopped, auto, expired: have === 0 && rows.some((b) => b.qty > 0 && b.exp !== null && b.exp < today), otherFirst: line.batch !== undefined && natural.parts[0]?.id !== picked.parts[0]?.id, near: !!first?.exp && calc.daysBetween(today, first.exp) <= 60 })
  }
  const sums = calc.bill({ lines: flat.map((f) => ({ qty: f.qty, packPrice: f.price, pack: f.pack, discountBp: f.bp, vatBp: vatBp(f.product), noDiscount: !!f.product.no_discount })), discount: bill.discount, discountBp: bill.discountBp, roundStep: Number(setting('round_step') ?? 0) })
  const parts: PartView[] = flat.map((f, i) => ({ line: f.line.id, batch: f.batch, qty: f.qty, price: f.price, pack: f.pack, bp: f.bp, ...sums.lines[i] }))
  const full = lines.map((l) => { const mine = parts.filter((p) => p.line === l.line.id); return { ...l, parts: mine, total: mine.reduce((s, p) => s + p.gross - p.discount, 0) } })
  return {
    lines: full, sums, ok: full.length > 0 && full.every((l) => l.short === 0 && !l.stopped && (!l.otherFirst || !!l.line.batchReason)),
    needRx: [...new Set(full.map((l) => l.product))].filter(needsRx), cold: full.some((l) => l.product.cold), antibiotic: full.some((l) => l.product.schedule === 'antibiotic'),
  }
}

export function alerts(bill: Bill, v: BillView, current: Drug[] = []): Alert[] {
  const h = bill.patient?.health
  const born = bill.patient?.born
  const today = calc.day(now())
  const health: Health = { allergies: h?.allergies, pregnant: h?.pregnant, lactating: h?.lactating, ageMonths: born ? Math.floor(calc.daysBetween(born, today) / 30.4375) : null }
  const drugs: Drug[] = v.lines.map((l) => ({ key: l.product.id, name: [l.product.name, l.product.strength].filter(Boolean).join(' '), ingredients: l.product.ingredients ?? [], perDay: l.line.dose?.per_day }))
  return check([...new Map(drugs.map((d) => [d.key, d])).values(), ...current], health, useData.getState().rules)
}

// ---------------------------------------------------------------------- the end of a bill

export interface Pay { method: string; amount: number; trx_id?: string }

function payload(bill: Bill, v: BillView, payments: Pay[], memo: string) {
  return {
    uuid: bill.uuid, memo_no: memo, total: v.sums.total, kind: bill.kind, discount: bill.discount, discount_bp: bill.discountBp, payments, shift: useData.getState().meta.shift?.uuid,
    customer: bill.customer ? { id: bill.customer.id, name: bill.customer.name, phone: bill.customer.phone } : null, patient_id: bill.patient?.id ?? null, prescription_id: bill.prescriptionId, rx: bill.prescriptionId ? null : bill.rx,
    safety: Object.entries(bill.safety).map(([rule, a]) => ({ rule, ...a })), approvals: bill.approvals, counsels: bill.counsels, flags: { cold_pack: bill.coldPack }, device_at: now(),
    lines: v.lines.map((l) => {
      const opening = l.parts.find((p) => p.batch?.opening)?.batch?.opening
      return { product_id: l.product.id, qty: l.line.qty, batch_id: typeof l.line.batch === 'number' ? l.line.batch : undefined, batch_reason: l.line.batchReason, price: l.line.price, discount_bp: l.line.discountBp, dose: l.line.dose, instead_of: l.line.insteadOf, opening, parts: opening ? undefined : l.parts.filter((p) => p.batch).map((p) => ({ batch_id: p.batch!.id, qty: p.qty })) }
    }),
  }
}

function asMemo(bill: Bill, v: BillView, payments: Pay[], memo: string): Memo {
  const me = useSession.getState().me!
  let no = 0
  return {
    uuid: bill.uuid, memo_no: memo, state: 'given', kind: bill.kind, customer_name: bill.patient?.name ?? bill.customer?.name ?? bill.rx?.patient ?? null, customer_id: bill.customer?.id, gross: v.sums.gross, line_discount: v.sums.lineDiscount, bill_discount: v.sums.billDiscount, vat: v.sums.vat, rounding: v.sums.rounding, total: v.sums.total, refunded: 0,
    seller: { staff: me.staff.name, cashier: me.staff.name }, day: calc.businessDay(now(), Number(setting('day_ends_at') ?? 0)), at: now(), offline: true, payments,
    lines: v.lines.flatMap((l) => l.parts.map((p) => ({ no: ++no, product_id: l.product.id, batch_id: p.batch?.id ?? null, qty: p.qty, pack_price: p.price, pack: p.pack, gross: p.gross, discount: p.discount, share: p.share, net: p.net, vat: p.vat, returned: 0, dose: l.line.dose ?? null, schedule: l.product.schedule,
      was: { name: l.product.name, name_bn: l.product.name_bn, strength: l.product.strength, generic: l.product.generic, company: l.product.company, form: l.product.form, strip: p.batch?.strip_size ?? 1, batch: p.batch?.batch_no ?? null, exp: p.batch?.exp ?? null, cold: !!l.product.cold, kind: l.product.kind, instead_of: l.line.insteadOf ? products.get(l.line.insteadOf)?.name : undefined } }))),
  }
}

export async function nextMemo(): Promise<string> {
  const counter = useSession.getState().me?.device?.counter
  if (!counter) throw new ApiError(422, { code: 'NO_COUNTER', bn: 'এই কম্পিউটার কোনো কাউন্টারে যুক্ত নয়। মালিক → যন্ত্র থেকে যুক্ত করুন।', en: 'This computer is not paired with a counter. Pair it under Owner, Devices.' })
  const no = Math.max(counter.last_memo ?? 0, useData.getState().meta.last_memo ?? 0) + 1
  await setMeta({ last_memo: no })
  return `${counter.letter}-${String(no).padStart(6, '0')}`
}

const takeOut = async (v: BillView) => {
  for (const l of v.lines) {
    if (l.product.kind === 'service') continue
    await moveStock(l.product.id, (rows) => rows.map((r) => {
      const qty = l.parts.filter((p) => p.batch?.id === r.id).reduce((s, p) => s + p.qty, 0)
      return qty ? { ...r, qty: r.qty - qty, loose: l.product.breakable ? Math.min(r.qty - qty, calc.cutStrip(r.loose, qty, r.strip_size)) : 0 } : r
    }).filter((r) => r.qty > 0))
  }
}

/** Sells with the server when it answers. When it does not, the bill is just as good and goes there later under the same number. */
export async function sell(bill: Bill, payments: Pay[]): Promise<Memo> {
  const v = view(bill)
  const memo = await nextMemo()
  const body = payload(bill, v, payments, memo)
  let done: Memo
  if (useSession.getState().online) {
    try {
      done = bill.token ? await post<Memo>('sales/pay', body) : await post<Memo>('sales', body)
    } catch (e) {
      if (!(e instanceof Offline)) {
        if (['NOT_ENOUGH', 'PRICE_CHANGED', 'EXPIRED', 'RECALLED', 'HELD', 'BANNED'].includes((e as ApiError).code)) sendSoon(0)
        throw e
      }
      done = await later()
    }
  } else done = await later()
  await takeOut(v)
  await local().put('done', bill.uuid, done)
  closeBill(bill.uuid)
  sendSoon()
  return done

  async function later() {
    const made = asMemo(bill, v, payments, memo)
    await queue({ uuid: bill.uuid, type: 'sale', data: { ...body, by: useSession.getState().me!.staff.id }, at: now(), title: memo, products: v.lines.map((l) => l.product.id) })
    return made
  }
}

/** The product of the shop for a found item. A medicine of the central list becomes one the first time, which needs the server once. */
export async function productOf(item: { product?: number; medicine?: number }): Promise<Product> {
  if (item.product) return products.get(item.product)!
  const { get } = await import('./api')
  const { addProduct } = await import('./data')
  const { id } = await post<{ id: number }>('products', { medicine_id: item.medicine })
  const a = await get<{ product: Product }>(`products/${id}`)
  await addProduct(a.product)
  return a.product
}
export const medicineOf = (id: number) => medicines.get(id)
