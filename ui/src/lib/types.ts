export interface Product {
  id: number; medicine_id: number | null; name: string; name_bn: string | null; generic: string | null; ingredients: { name: string; strength?: string | null }[]; same_key: string | null; strength: string | null
  form: string; release: string; company: string | null; kind: string; schedule: string | null; cold: number; strip_size: number; box_size: number; breakable: number; state: string; mrp: number | null
  discount_bp: number; no_discount: number; no_return: number; vat_bp: number | null; sold: number; active: number
}
export interface StockRow { id: number | string; product_id: number; batch_no: string; exp: string | null; mrp: number; pack: number; strip_size: number; box_size: number; state: string; qty: number; loose: number; opening?: Opening }
export interface Opening { uuid: string; batch_no: string; exp: string; mrp: number; qty: number; pack: number; cost?: number }
/** id, brand, brand_bn, generic, strength, form, release, company, schedule, cold, strip, box, same_key, state, kind, breakable */
export type MedicineRow = [number, string, string | null, string | null, string | null, string, string, string | null, string | null, number, number, number, string | null, string, string, number]

export interface Dose { code?: string; per_day?: number; days?: number; meal?: 'before' | 'after' | 'any'; regular?: boolean }
export interface Line {
  id: string; product: number; qty: number; batch?: number | string; batchReason?: string; price?: number; discountBp?: number; dose?: Dose; insteadOf?: number
}
export interface Rx { doctor: string; bmdc: string; date: string; patient: string; qty: Record<number, number> }
export interface Customer { id?: number; name: string | null; phone: string | null; balance?: number; advance?: number; credit_limit?: number; group_id?: number | null; patients?: Patient[] }
export interface Patient { id: number; name: string; born: string | null; sex: string | null; health?: { allergies?: string[]; conditions?: string[]; pregnant?: boolean; lactating?: boolean; weight?: string } }
export interface Bill {
  uuid: string; name: string; held: boolean; lines: Line[]; customer: Customer | null; patient: Patient | null; discount: number; discountBp: number; kind: 'retail' | 'wholesale'
  rx: Rx | null; prescriptionId: number | null; safety: Record<string, { reason?: string }>; approvals: Record<string, number>; coldPack: boolean; counsels: string[]; token?: string; at: number
}
export interface MemoLine { id?: number; no: number; product_id: number; batch_id: number | string | null; was: Record<string, any>; qty: number; pack_price: number; pack: number; gross: number; discount: number; share: number; net: number; vat: number; returned: number; dose: Dose | null; schedule: string | null }
export interface Memo {
  id?: number; uuid: string; memo_no: string; state: string; kind?: string; customer_id?: number | null; patient_id?: number | null; prescription_id?: number | null; customer_name: string | null; gross: number; line_discount: number; bill_discount: number; vat: number; rounding: number; total: number; refunded: number
  seller: { staff?: string; cashier?: string } | null; day: string; at: string | number; offline: boolean; lines: MemoLine[]; payments: { method: string; amount: number; trx_id?: string | null }[]; printed?: number; void_reason?: string | null; flags?: Record<string, unknown>; tendered?: number
}
export interface Me {
  now: number; day: string; today: string; brand: Brand; shop: { id: number; name: string; name_en: string | null; identity: Record<string, any>; demo: boolean; training: boolean; open?: boolean }; settings: Record<string, any>
  staff: { id: number; name: string; roles: string[]; pharmacist: boolean; owner: boolean; discount_limit: number }; may: string[]; branch: { id: number; name: string; identity: string | null }; branches: { id: number; name: string }[]
  device: { id: number; name: string; counter: { id: number; name: string; letter: string; last_memo: number } | null } | null
  package: { plan: string | null; name: string | null; state: string; trial: boolean; ends_at: number | null; grace_until: number | null; allows: Record<string, any> }; channels: string[]; safety: { on: boolean; name?: string; version?: string; dated?: string }
  news: { id: number; bn: string; en: string | null }[]
}
export interface Brand { name: string; name_en: string; colour: string; colour_dark: string; title?: string; title_en?: string; accent?: string; accent_dark?: string; stack?: string; pictures: Record<string, string | null> }
export interface Shelf { id: number; kind: string; name: string; x: number; y: number; w: number; h: number; parent_id: number | null }
