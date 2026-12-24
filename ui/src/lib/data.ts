import { create } from 'zustand'
import { trustedNow } from '../domain/calc'
import type { Rule } from '../domain/safety'
import { Finder, type Item } from '../domain/search'
import { get, Offline } from './api'
import { local } from './store'
import type { MedicineRow, Product, Shelf, StockRow } from './types'

/** The part of the shop that is on this computer: medicines, batches and shelves. It is read from memory, so a line appears at once. */
export const products = new Map<number, Product>()
export const byMedicine = new Map<number, number>()
export const stock = new Map<number, StockRow[]>()
export const medicines = new Map<number, MedicineRow>()
export const codes = new Map<string, number>()
export const finder = new Finder()

export interface Meta {
  at: number; shelves: Shelf[]; places: { product_id: number; shelf_id: number }[]; lookalikes: { a: string; b: string; kind: string }[]; groups: { id: number; name: string; kind: string; discount_bp: number }[]
  discounts: { scope: string; value: string; bp: number; starts: string | null; ends: string | null }[]; vat: { medicine_bp: number; other_bp: number }; banned: number[]; safety: { on: boolean }; last_memo: number | null; shift: { id: number; uuid: string } | null; pharmacist_on: boolean
}
const EMPTY: Meta = { at: 0, shelves: [], places: [], lookalikes: [], groups: [], discounts: [], vat: { medicine_bp: 0, other_bp: 0 }, banned: [], safety: { on: false }, last_memo: null, shift: null, pharmacist_on: true }

export const useData = create<{ meta: Meta; version: number; ready: boolean; medicinesAt: number; loading: string | null; rules: Rule[] }>(() => ({ meta: EMPTY, version: 0, ready: false, medicinesAt: 0, loading: null, rules: [] }))
const changed = () => useData.setState((s) => ({ version: s.version + 1 }))

// ---------------------------------------------------------------------- time that does not go back

let lastSeen = Number(localStorage.getItem('ph.seen') ?? 0)
let off = Number(localStorage.getItem('ph.off') ?? 0) // server minus this computer, from the last contact

export function sawServer(now: number) {
  off = now - Math.floor(Date.now() / 1000)
  localStorage.setItem('ph.off', String(off))
  if (now > lastSeen) { lastSeen = now; localStorage.setItem('ph.seen', String(now)) }
}

/** Seconds. Never before the last time the server or this counter saw, so turning back the clock does not bring an expired batch to life. */
export function now(): number {
  const clock = Math.floor(Date.now() / 1000)
  const at = trustedNow(Math.abs(off) > 600 ? clock + off : clock, lastSeen)
  if (at > lastSeen + 60) { lastSeen = at; localStorage.setItem('ph.seen', String(at)) }
  return at
}
export const clockOff = () => off
export const clockBack = () => Math.floor(Date.now() / 1000) + off < lastSeen - 600

// ---------------------------------------------------------------------- memory

const productItem = (p: Product): Item => ({ key: `p${p.id}`, product: p.id, medicine: p.medicine_id ?? undefined, name: p.name, bn: p.name_bn, generic: p.generic, strength: p.strength, company: p.company, sold: p.sold, have: left(p.id) })
const medicineItem = (m: MedicineRow): Item => ({ key: `m${m[0]}`, medicine: m[0], name: m[1], bn: m[2], generic: m[3], strength: m[4], company: m[7] })

export const left = (product: number) => (stock.get(product) ?? []).reduce((sum, b) => sum + (b.state === 'active' ? b.qty : 0), 0)

function remember(list: Product[]) {
  for (const p of list) {
    products.set(p.id, p)
    if (p.medicine_id) { byMedicine.set(p.medicine_id, p.id); finder.drop(`m${p.medicine_id}`) }
    p.active ? finder.put([productItem(p)]) : finder.drop(`p${p.id}`)
  }
}

function rememberMedicines(rows: MedicineRow[]) {
  const fresh: Item[] = []
  for (const m of rows) {
    medicines.set(m[0], m)
    if (!byMedicine.has(m[0])) fresh.push(medicineItem(m))
  }
  finder.put(fresh)
}

export async function loadLocal() {
  const s = local()
  const [meta, ps, st, ms, rules, at] = await Promise.all([s.get<Meta>('meta', 'pull'), s.all<Product>('products'), s.all<StockRow[]>('stock'), s.all<MedicineRow[]>('medicines'), s.get<Rule[]>('meta', 'rules'), s.get<number>('meta', 'medicinesAt')])
  products.clear(); byMedicine.clear(); stock.clear(); medicines.clear(); codes.clear()
  for (const rows of st) if (rows[0]) stock.set(rows[0].product_id, rows)
  remember(ps)
  for (const page of ms) rememberMedicines(page)
  for (const [code, id] of (await s.get<[string, number][]>('meta', 'codes')) ?? []) codes.set(code, id)
  useData.setState({ meta: { ...EMPTY, ...meta }, rules: rules ?? [], medicinesAt: at ?? 0, ready: true })
  changed()
}

/** Changes stock here at once; the server says the final word at the next contact. */
export async function moveStock(product: number, change: (rows: StockRow[]) => StockRow[]) {
  const rows = change([...(stock.get(product) ?? [])].map((r) => ({ ...r })))
  stock.set(product, rows)
  const p = products.get(product)
  if (p) finder.put([productItem(p)])
  await local().put('stock', String(product), rows)
  changed()
}

export async function addProduct(p: Product) {
  remember([p])
  await local().put('products', String(p.id), p)
  changed()
}

// ---------------------------------------------------------------------- the server

export async function pull(): Promise<void> {
  const s = local()
  const since = useData.getState().meta.at
  const a = await get('sync/pull', { since: since || undefined, clock: Math.floor(Date.now() / 1000) })
  sawServer(a.now)
  if (a.full) { products.clear(); stock.clear(); byMedicine.clear(); await s.clear('products'); await s.clear('stock') }
  const touched = new Set<number>()
  const waiting = new Set<number>((await s.all<{ products?: number[] }>('ops')).flatMap((o) => o.products ?? []))
  for (const row of a.stock as StockRow[]) {
    // Bills that are not sent yet are not in the server's figure; that medicine is taken over after they are.
    if (waiting.has(row.product_id)) continue
    const rows = (stock.get(row.product_id) ?? []).filter((r) => r.id !== row.id && typeof r.id === 'number')
    if (row.qty > 0) rows.push(row)
    stock.set(row.product_id, rows)
    touched.add(row.product_id)
  }
  for (const b of a.batches as { id: number; state: string; mrp: number }[]) {
    for (const [product, rows] of stock) {
      const row = rows.find((r) => r.id === b.id)
      if (row && (row.state !== b.state || row.mrp !== b.mrp)) { Object.assign(row, b); touched.add(product) }
    }
  }
  remember(a.products)
  for (const id of touched) { const p = products.get(id); if (p?.active) finder.put([productItem(p)]) }
  await s.putAll('products', (a.products as Product[]).map((p) => [String(p.id), p]))
  await s.putAll('stock', [...touched].map((id) => [String(id), stock.get(id)!]))
  codes.clear()
  for (const c of a.codes) codes.set(c.code, c.product_id)
  await s.put('meta', 'codes', [...codes])
  const { products: _p, stock: _s, batches: _b, codes: _c, now: _n, full: _f, ...rest } = a
  const meta: Meta = { ...EMPTY, ...rest, at: a.now, last_memo: Math.max(a.last_memo ?? 0, useData.getState().meta.last_memo ?? 0) }
  // While bills wait, the server's stock for those medicines was skipped, so the same time is asked for again.
  if (waiting.size) meta.at = since
  await s.put('meta', 'pull', meta)
  useData.setState({ meta })
  changed()
}

export async function setMeta(change: Partial<Meta>) {
  const meta = { ...useData.getState().meta, ...change }
  useData.setState({ meta })
  await local().put('meta', 'pull', meta)
}

/** The central list: whole the first time, later only what changed. */
export async function pullMedicines(): Promise<void> {
  const s = local()
  const since = useData.getState().medicinesAt
  let after = 0
  let at = 0
  let page = since ? Date.now() : 0
  for (;;) {
    const a = await get<{ rows: MedicineRow[]; next: number | null; now: number }>('sync/medicines', { after, since: since || undefined })
    at ||= a.now
    if (a.rows.length) {
      await s.put('medicines', `${since ? 'b' : 'a'}${String(page++).padStart(16, '0')}`, a.rows)
      rememberMedicines(a.rows)
      useData.setState({ loading: String(medicines.size) })
      changed()
      await new Promise((r) => setTimeout(r)) // the counter stays usable meanwhile
    }
    if (a.next === null) break
    after = a.next
  }
  await s.put('meta', 'medicinesAt', at)
  useData.setState({ medicinesAt: at, loading: null })
}

export async function pullRules(): Promise<void> {
  const a = await get<{ rules: Rule[] }>('sync/rules')
  await local().put('meta', 'rules', a.rules)
  useData.setState({ rules: a.rules })
}

export const offline = (e: unknown): e is Offline => e instanceof Offline
