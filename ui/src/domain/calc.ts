/**
 * The same rules as app/Domain/Calc.php, for the counter. Both are checked against shared/cases/calc.json.
 * Money is an integer in poisha, quantity an integer in the smallest unit, a percentage in basis points (500 = 5%).
 */
export const DHAKA = 21600

export type Id = number | string
export interface Batch { id: Id; exp: string | null; qty: number }
export interface Part { id: Id; qty: number }
export interface Parsed { qty: number; dose?: number[]; days?: number }

const div = (a: number, b: number) => Math.trunc(a / b)
const up = (a: number, b: number) => div(a + b - 1, b)
/** Division with the half rounded away from zero. */
const half = (a: number, b: number): number => (a >= 0 ? div(2 * a + b, 2 * b) : -div(-2 * a + b, 2 * b))

export const linePrice = (qty: number, packPrice: number, packSize: number) => div(qty * packPrice, Math.max(1, packSize))

export function pickBatches(qty: number, batches: Batch[], today: string, first: Id | null = null): { parts: Part[]; short: number } {
  const rank = (b: Batch) => (b.id === first ? '0' : '1') + (b.exp ?? '9999-12-31')
  const usable = batches.filter((b) => b.qty > 0 && (b.exp === null || b.exp >= today))
    .sort((a, b) => (rank(a) < rank(b) ? -1 : rank(a) > rank(b) ? 1 : a.id < b.id ? -1 : a.id > b.id ? 1 : 0))
  const parts: Part[] = []
  for (const batch of usable) {
    if (qty <= 0) break
    const take = Math.min(qty, batch.qty)
    parts.push({ id: batch.id, qty: take })
    qty -= take
  }
  return { parts, short: qty }
}

export function buyCost(i: { packs: number; free: number; perPack: number; price: number; discountBp?: number; discount?: number; vat?: number }) {
  const gross = i.packs * i.price
  return { total: gross - percent(gross, i.discountBp ?? 0) - (i.discount ?? 0) + (i.vat ?? 0), qty: (i.packs + i.free) * i.perPack }
}

export const perPiece = (total: number, qty: number) => (qty === 0 ? 0 : half(total, qty))

export function parseQty(text: string, strip: number, box: number): Parsed | null {
  const s = digits(text).replace(/\s+/g, '').toLowerCase()
  const dose = /^(\d{3,4})[x*](\d{1,3})$/.exec(s)
  if (dose) {
    const each = [...dose[1]].map(Number)
    const qty = each.reduce((a, b) => a + b, 0) * Number(dose[2])
    return qty > 0 ? { qty, dose: each, days: Number(dose[2]) } : null
  }
  const m = /^(?:(\d{1,4})b)?(?:(\d{1,4})p)?(\d{1,6})?$/.exec(s)
  if (!m || s === '') return null
  const qty = Number(m[1] ?? 0) * box + Number(m[2] ?? 0) * strip + Number(m[3] ?? 0)
  return qty > 0 ? { qty } : null
}

export const splitQty = (qty: number, strip: number) => (strip <= 1 ? { strips: 0, loose: qty } : { strips: div(qty, strip), loose: qty % strip })

export function shareOut(amount: number, weights: number[]): number[] {
  const sum = weights.reduce((a, b) => a + b, 0)
  let done = 0
  let seen = 0
  return weights.map((weight) => {
    seen += weight
    const upTo = sum === 0 ? 0 : div(amount * seen, sum)
    const part = upTo - done
    done = upTo
    return part
  })
}

export const refundFor = (net: number, qty: number, back: number, before: number) => div(net * (before + back), qty) - div(net * before, qty)

export const percent = (amount: number, bp: number) => half(amount * bp, 10000)

export function cutStrip(loose: number, take: number, strip: number) {
  const odd = strip > 1 ? take % strip : 0
  return odd <= loose ? loose - odd : loose + strip - odd
}

export interface BillIn {
  lines: { qty: number; packPrice: number; pack: number; discountBp?: number; vatBp?: number; noDiscount?: boolean }[]
  discount?: number
  discountBp?: number
  roundStep?: number
}

const sum = (list: number[]) => list.reduce((a, b) => a + b, 0)

export function bill(i: BillIn) {
  const first = i.lines.map((l) => {
    const gross = linePrice(l.qty, l.packPrice, l.pack)
    return { gross, discount: l.noDiscount ? 0 : percent(gross, l.discountBp ?? 0) }
  })
  const open = first.map((l, n) => (i.lines[n].noDiscount ? 0 : l.gross - l.discount))
  const billDiscount = Math.min(sum(open), (i.discount ?? 0) + percent(sum(open), i.discountBp ?? 0))
  const shares = shareOut(billDiscount, open)
  const lines = first.map((l, n) => {
    const net = l.gross - l.discount - shares[n]
    return { ...l, share: shares[n], net, vat: vatInside(net, i.lines[n].vatBp ?? 0) }
  })
  const gross = sum(lines.map((l) => l.gross))
  const net = sum(lines.map((l) => l.net))
  const step = i.roundStep ?? 0
  let rounding = roundCash(net, step)
  if (net + rounding > gross) rounding -= step // never above the MRP of the packs
  if (net + rounding <= 0) rounding = 0
  return { lines, gross, lineDiscount: sum(lines.map((l) => l.discount)), billDiscount, vat: sum(lines.map((l) => l.vat)), rounding, total: net + rounding }
}

export function drawer(i: Partial<Record<'open' | 'sales' | 'dues' | 'added' | 'expenses' | 'suppliers' | 'refunds' | 'taken', number>>) {
  const g = (k: keyof typeof i) => i[k] ?? 0
  return g('open') + g('sales') + g('dues') + g('added') - g('expenses') - g('suppliers') - g('refunds') - g('taken')
}

export function reorder(i: { sold: number; days: number; outDays: number; lead: number; cover: number; safety: number; stock: number; pack: number }) {
  const days = i.days - i.outDays
  if (days <= 0 || i.sold <= 0) return { perDay: 0, need: 0, packs: 0 }
  const need = Math.max(0, up(i.sold * (i.lead + i.cover + i.safety), days) - i.stock)
  return { perDay: Math.round((i.sold / days) * 100) / 100, need, packs: up(need, Math.max(1, i.pack)) }
}

export function refill(i: { qty: number; perDay: number; start: string; before: number }) {
  const last = addDays(i.start, Math.max(1, div(i.qty, Math.max(1, i.perDay))) - 1)
  return { last, remind: addDays(last, -i.before) }
}

export function claim(amount: number, bp: number) {
  const due = percent(amount, bp)
  return { due, loss: amount - due }
}

export function expiryDay(text: string): string | null {
  const s = digits(text).trim()
  const iso = (y: number, m: number, d: number) => `${String(y).padStart(4, '0')}-${String(m).padStart(2, '0')}-${String(d).padStart(2, '0')}`
  const lastOf = (y: number, m: number) => new Date(Date.UTC(y, m, 0)).getUTCDate()
  const full = /^(\d{4})-(\d{1,2})-(\d{1,2})$/.exec(s)
  if (full) {
    const [y, m, d] = [Number(full[1]), Number(full[2]), Number(full[3])]
    return m >= 1 && m <= 12 && d >= 1 && d <= lastOf(y, m) ? iso(y, m, d) : null
  }
  const short = /^(\d{1,2})\s*[/.-]\s*(\d{4}|\d{2})$/.exec(s)
  if (!short || Number(short[1]) < 1 || Number(short[1]) > 12) return null
  const y = short[2].length === 2 ? 2000 + Number(short[2]) : Number(short[2])
  return iso(y, Number(short[1]), lastOf(y, Number(short[1])))
}

/** `now` is in seconds, as everywhere in this file. */
export const isSellable = (exp: string | null, now: number) => exp === null || day(now) <= exp
export const trustedNow = (clock: number, lastSeen: number) => Math.max(clock, lastSeen)
export const day = (now: number) => new Date((now + DHAKA) * 1000).toISOString().slice(0, 10)
export const businessDay = (now: number, endsAtMinute: number) => day(now - endsAtMinute * 60)
export const roundCash = (total: number, step: number) => (step <= 0 ? 0 : div(total + div(step, 2), step) * step - total)
export const vatInside = (total: number, bp: number) => half(total * bp, 10000 + bp)
export const willRemain = (qty: number, perDay: number, daysLeft: number) => Math.max(0, qty - Math.floor(perDay * Math.max(0, daysLeft)))

export function payOldest(amount: number, dues: { id: Id; day: string; due: number }[]) {
  const paid: { id: Id; pay: number }[] = []
  for (const one of [...dues].sort((a, b) => (a.day < b.day ? -1 : a.day > b.day ? 1 : a.id < b.id ? -1 : 1))) {
    const pay = Math.min(amount, one.due)
    if (pay > 0) {
      paid.push({ id: one.id, pay })
      amount -= pay
    }
  }
  return paid
}

export const addDays = (from: string, days: number) => new Date(Date.parse(from + 'T00:00:00Z') + days * 86400000).toISOString().slice(0, 10)
export const daysBetween = (from: string, to: string) => Math.round((Date.parse(to + 'T00:00:00Z') - Date.parse(from + 'T00:00:00Z')) / 86400000)
export const digits = (text: string) => text.replace(/[০-৯]/g, (d) => String(d.charCodeAt(0) - 0x09e6))
