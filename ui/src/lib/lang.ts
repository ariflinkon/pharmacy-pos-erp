import { addDays, DHAKA, digits, splitQty } from '../domain/calc'

export type Lang = 'bn' | 'en'
let lang: Lang = (localStorage.getItem('ph.lang') as Lang) || 'bn'

export const getLang = () => lang
export function setLang(to: Lang) {
  lang = to
  localStorage.setItem('ph.lang', to)
  document.documentElement.lang = to
}

/** Both languages stand side by side in the code, so neither is ever forgotten. */
export const t = (bn: string, en: string) => (lang === 'bn' ? bn : en)

export const bn = (text: string | number) => String(text).replace(/\d/g, (d) => String.fromCharCode(0x09e6 + Number(d)))
export const n = (value: string | number) => (lang === 'bn' ? bn(value) : String(value))

const group = (whole: string) => {
  const head = whole.slice(0, -3)
  return (head ? head.replace(/\B(?=(\d{2})+$)/g, ',') + ',' : '') + whole.slice(-3)
}

/** ৳১২,৩৪,৫৬৭.৫০ */
export function taka(poisha: number, sign = true): string {
  const abs = Math.abs(poisha)
  return (poisha < 0 ? '−' : '') + (sign ? '৳' : '') + n(`${group(String(Math.floor(abs / 100)))}.${String(abs % 100).padStart(2, '0')}`)
}

/** ৳12,345 for a sentence, where poisha only disturb. */
export const takaRound = (poisha: number) => (poisha < 0 ? '−' : '') + '৳' + n(group(String(Math.round(Math.abs(poisha) / 100))))

/** "১২.৫" or "12.5" to poisha. Null when it is not an amount. */
export function toPoisha(text: string): number | null {
  const s = digits(text).replace(/[,৳\s]/g, '')
  const m = /^(\d{1,10})(?:\.(\d{0,2}))?$/.exec(s)
  return m ? Number(m[1]) * 100 + Number((m[2] ?? '').padEnd(2, '0')) : null
}

export const toInt = (text: string) => { const s = digits(text).replace(/[,\s]/g, ''); return /^\d{1,9}$/.test(s) ? Number(s) : null }
export const plainTaka = (poisha: number) => n((poisha / 100).toFixed(2).replace(/\.00$/, ''))
export const percent = (bp: number) => n((bp / 100).toFixed(2).replace(/\.?0+$/, '')) + '%'

const UNIT: Record<string, [string, string]> = {
  syrup: ['বোতল', 'bottle'], suspension: ['বোতল', 'bottle'], drops: ['বোতল', 'bottle'], solution: ['বোতল', 'bottle'], lotion: ['বোতল', 'bottle'], spray: ['বোতল', 'bottle'], vial: ['ভায়াল', 'vial'], injection: ['অ্যাম্পুল', 'ampoule'],
  cream: ['টিউব', 'tube'], ointment: ['টিউব', 'tube'], gel: ['টিউব', 'tube'], pen: ['পেন', 'pen'], inhaler: ['ইনহেলার', 'inhaler'], sachet: ['স্যাশে', 'sachet'], powder: ['প্যাকেট', 'pack'],
}

/** "২ পাতা ৩টি" */
export function showQty(qty: number, strip: number, form = 'tablet'): string {
  if (strip <= 1) {
    const unit = UNIT[form]
    return lang === 'bn' ? (unit ? `${bn(qty)} ${unit[0]}` : `${bn(qty)}টি`) : `${qty}${unit ? ` ${unit[1]}${qty === 1 ? '' : 's'}` : ''}`
  }
  const { strips, loose } = splitQty(qty, strip)
  if (lang === 'bn') return [strips ? `${bn(strips)} পাতা` : '', loose ? `${bn(loose)}টি` : ''].filter(Boolean).join(' ') || '০'
  return [strips ? `${strips} strip${strips === 1 ? '' : 's'}` : '', loose ? `${loose} pc` : ''].filter(Boolean).join(' ') || '0'
}

const MONTHS = ['জানুয়ারি', 'ফেব্রুয়ারি', 'মার্চ', 'এপ্রিল', 'মে', 'জুন', 'জুলাই', 'আগস্ট', 'সেপ্টেম্বর', 'অক্টোবর', 'নভেম্বর', 'ডিসেম্বর']
const MONTHS_EN = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December']
export const monthName = (ym: string) => { const [y, m] = ym.split('-'); return lang === 'bn' ? `${MONTHS[Number(m) - 1]} ${bn(y)}` : `${MONTHS_EN[Number(m) - 1]} ${y}` }
export const mmyy = (day: string | null | undefined) => (day ? n(`${day.slice(5, 7)}/${day.slice(2, 4)}`) : '–')
export const date = (day: string | null | undefined) => (day ? n(`${day.slice(8, 10)}/${day.slice(5, 7)}/${day.slice(0, 4)}`) : '–')

/** A UTC time of the server, or seconds, as Dhaka reads it. */
export function time(at: string | number | null | undefined, only = false): string {
  if (at === null || at === undefined || at === '') return '–'
  const seconds = typeof at === 'number' ? at : Date.parse(at.replace(' ', 'T') + (at.endsWith('Z') ? '' : 'Z')) / 1000
  const d = new Date((seconds + DHAKA) * 1000)
  const h = d.getUTCHours()
  const clock = `${h % 12 || 12}:${String(d.getUTCMinutes()).padStart(2, '0')}`
  const part = lang === 'bn' ? (h < 4 ? 'রাত' : h < 12 ? 'সকাল' : h < 16 ? 'দুপুর' : h < 18 ? 'বিকেল' : h < 20 ? 'সন্ধ্যা' : 'রাত') : h < 12 ? 'AM' : 'PM'
  const text = lang === 'bn' ? `${part} ${bn(clock)}` : `${clock} ${part}`
  return only ? text : `${date(d.toISOString().slice(0, 10))}, ${text}`
}

export { addDays, digits as digitsOf }
