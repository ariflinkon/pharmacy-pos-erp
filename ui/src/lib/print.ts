import qr from 'qrcode-generator'
import { businessDay } from '../domain/calc'
import { APP, server } from './api'
import { now } from './data'
import { date, mmyy, n, showQty, t, taka, time } from './lang'
import { setting, useSession } from './session'
import type { Dose, Memo } from './types'

const esc = (s: unknown) => String(s ?? '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]!)

/** A black print needs its own small sheet: thermal paper knows no greys. The fonts are those of the app. */
const BASE_CSS = `
@font-face{font-family:'Anek Bangla';src:url('FONTS/anek-bangla-bengali-wght-normal.woff2');font-weight:100 800;unicode-range:U+0951-0952,U+0964-0965,U+0980-09FE,U+200C-200D,U+25CC}
@font-face{font-family:'Anek Bangla';src:url('FONTS/anek-bangla-latin-wght-normal.woff2');font-weight:100 800;unicode-range:U+0000-00FF,U+2010-2027,U+2212}
@font-face{font-family:'Drug';src:url('FONTS/atkinson-hyperlegible-next-latin-wght-normal.woff2');font-weight:200 800}
*{box-sizing:border-box;margin:0;padding:0}body{font-family:'Anek Bangla',sans-serif;color:#000;background:#fff;font-size:12px;line-height:1.35}
table{width:100%;border-collapse:collapse}td,th{text-align:left;vertical-align:top;padding:1px 0;font-weight:inherit}.r{text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums}.c{text-align:center}.d{font-family:'Drug','Anek Bangla';font-weight:600}.b{font-weight:700}.big{font-size:1.5em;font-weight:700}hr{border:0;border-top:1px dashed #000;margin:4px 0}.s{font-size:.88em}`

export const paper = (width: number) => (width === 210 ? '@page{size:A4;margin:14mm}body{font-size:13px}' : width === 148 ? '@page{size:A5;margin:9mm}body{font-size:12px}' : `@page{size:${width}mm auto;margin:0}body{width:${width}mm;padding:2mm 3mm;font-size:${width === 58 ? 10.5 : 12}px}`)

/** Prints a page of its own, so nothing of the screen gets on the paper. */
export async function printHtml(body: string, css: string): Promise<void> {
  const base = APP ? new URL('.', location.href).href.replace(/\/$/, '') : `${server()}/build`
  const page = `<!doctype html><html lang="bn"><meta charset="utf-8"><title>${esc(document.title)}</title><style>${BASE_CSS.replaceAll('FONTS', `${base}/fonts`)}${css}</style><body>${body}</body></html>`
  const printer = (window as any).__print as ((html: string) => Promise<void>) | undefined
  if (printer) return printer(page) // the phone app prints through the phone
  const frame = Object.assign(document.createElement('iframe'), { title: 'print' })
  frame.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0'
  document.body.append(frame)
  frame.contentDocument!.open()
  frame.contentDocument!.write(page)
  frame.contentDocument!.close()
  await Promise.race([frame.contentDocument!.fonts.ready, new Promise((r) => setTimeout(r, 1500))])
  await Promise.all([...frame.contentDocument!.images].map((i) => (i.complete ? 0 : new Promise((r) => { i.onload = i.onerror = r }))))
  frame.contentWindow!.addEventListener('afterprint', () => setTimeout(() => frame.remove(), 500))
  frame.contentWindow!.print()
}

export function qrSvg(text: string, size = 120): string {
  const q = qr(0, 'M')
  q.addData(text)
  q.make()
  const count = q.getModuleCount()
  let d = ''
  for (let y = 0; y < count; y++) for (let x = 0; x < count; x++) if (q.isDark(y, x)) d += `M${x + 4} ${y + 4}h1v1h-1z`
  return `<svg xmlns="http://www.w3.org/2000/svg" width="${size}" height="${size}" viewBox="0 0 ${count + 8} ${count + 8}" shape-rendering="crispEdges"><rect width="100%" height="100%" fill="#fff"/><path d="${d}" fill="#000"/></svg>`
}

const METHODS: Record<string, [string, string]> = { cash: ['নগদ টাকা', 'Cash'], bkash: ['বিকাশ', 'bKash'], nagad: ['নগদ (MFS)', 'Nagad'], rocket: ['রকেট', 'Rocket'], card: ['কার্ড', 'Card'], due: ['বাকি', 'Due'], advance: ['অগ্রিম থেকে', 'From advance'] }
export const methodName = (m: string) => t(...(METHODS[m] ?? [m, m]))

/** F026. Batch and expiry on every line; an antibiotic memo has the seller, the date and a place to sign. */
export function memoHtml(m: Memo, width: number, copy = false): string {
  const me = useSession.getState().me!
  const shop = { ...me.shop.identity, ...(typeof me.branch.identity === 'string' ? JSON.parse(me.branch.identity) : (me.branch.identity ?? {})) } as Record<string, string>
  const wide = width >= 148
  const antibiotic = m.lines.some((l) => l.schedule === 'antibiotic')
  const paid = m.payments.filter((p) => p.method !== 'due').reduce((s, p) => s + p.amount, 0)
  const due = m.payments.filter((p) => p.method === 'due').reduce((s, p) => s + p.amount, 0)
  const lines = m.lines.map((l) => {
    const w = l.was
    const name = `<span class="d">${esc(w.name)} <b>${esc(w.strength)}</b></span>${w.instead_of ? `<div class="s">${t('বদলে দেওয়া:', 'Instead of:')} <span class="d">${esc(w.instead_of)}</span></div>` : ''}`
    const batch = w.batch ? `<span class="d">${esc(w.batch)}</span> ${mmyy(w.exp)}` : ''
    const off = l.discount + l.share
    return wide
      ? `<tr><td>${n(l.no)}</td><td>${name}<div class="s">${esc(w.generic)}</div></td><td class="s">${batch}</td><td class="r">${showQty(l.qty, w.strip ?? 1, w.form)}</td><td class="r">${taka(l.pack_price, false)}</td><td class="r">${off ? taka(off, false) : ''}</td><td class="r">${taka(l.gross - off, false)}</td></tr>`
      : `<tr><td colspan="2">${name}</td></tr><tr class="s"><td>${batch}<br>${showQty(l.qty, w.strip ?? 1, w.form)} × ${taka(l.pack_price, false)}${l.pack > 1 ? t('/পাতা', '/strip') : ''}</td><td class="r">${taka(l.gross, false)}</td></tr>`
  }).join('')
  const sum = (name: string, v: number, cls = '') => `<tr class="${cls}"><td>${name}</td><td class="r">${taka(v, cls === 'big')}</td></tr>`
  const off = m.line_discount + m.bill_discount
  return `<div class="c">${me.shop.demo || me.shop.training ? `<div class="b">${me.shop.training ? t('প্রশিক্ষণের মেমো, আসল নয়', 'Training memo, not real') : t('ডেমো মেমো', 'Demo memo')}</div>` : ''}
    <div class="b" style="font-size:1.35em">${esc(me.shop.name)}</div>${me.branches.length > 1 ? `<div>${esc(me.branch.name)}</div>` : ''}<div class="s">${esc(shop.address)}</div><div class="s">${shop.phone ? `${t('ফোন', 'Phone')} ${n(esc(shop.phone))}` : ''}${shop.licence ? `, ${t('ড্রাগ লাইসেন্স', 'Drug licence')} ${esc(shop.licence)}` : ''}</div>${shop.bin ? `<div class="s">BIN ${esc(shop.bin)}</div>` : ''}</div><hr>
    <table><tr><td>${t('মেমো', 'Memo')} <span class="d">${esc(m.memo_no)}</span>${copy ? ` (${t('কপি', 'copy')})` : ''}</td><td class="r">${time(m.at)}</td></tr>${m.customer_name ? `<tr><td colspan="2">${t('ক্রেতা', 'Customer')}: ${esc(m.customer_name)}</td></tr>` : ''}</table><hr>
    <table>${wide ? `<tr class="b" style="border-bottom:1px solid #000"><td>#</td><td>${t('ওষুধ', 'Medicine')}</td><td>${t('ব্যাচ, মেয়াদ', 'Batch, expiry')}</td><td class="r">${t('পরিমাণ', 'Quantity')}</td><td class="r">MRP</td><td class="r">${t('ছাড়', 'Discount')}</td><td class="r">${t('মোট', 'Total')}</td></tr>` : ''}${lines}</table><hr>
    <table style="${wide ? 'width:45%;margin-left:auto' : ''}">${off || m.rounding ? sum(t('MRP অনুযায়ী', 'At MRP'), m.gross) : ''}${off ? sum(t('ছাড়', 'Discount'), -off) : ''}${m.rounding ? sum(t('খুচরা round', 'Rounding'), m.rounding) : ''}${sum(t('মোট', 'Total'), m.total, 'big')}
    ${m.vat ? `<tr class="s"><td>${t('দামের ভেতরে ভ্যাট', 'VAT inside the price')}</td><td class="r">${taka(m.vat, false)}</td></tr>` : ''}${m.payments.filter((p) => p.amount > 0).map((p) => sum(methodName(p.method) + (p.trx_id ? ` <span class="s">${esc(p.trx_id)}</span>` : ''), p.amount)).join('')}${m.tendered && m.tendered > paid ? sum(t('দিয়েছেন', 'Given'), m.tendered) + sum(t('ফেরত', 'Change'), m.tendered - paid) : ''}${m.refunded ? sum(t('ফেরত নেওয়া হয়েছে', 'Returned'), -m.refunded) : ''}</table>
    ${due ? `<div class="b">${t('বাকি রইল', 'Due')} ${taka(due)}</div>` : ''}${m.state === 'void' ? `<div class="big c">${t('বাতিল', 'CANCELLED')}</div>` : ''}<hr>
    ${antibiotic ? `<div>${t('অ্যান্টিবায়োটিক আছে। বিক্রেতা', 'Contains an antibiotic. Seller')}: ${esc(m.seller?.staff)}<br>${t('তারিখ', 'Date')}: ${date(m.day)}<br><br>${t('স্বাক্ষর', 'Signature')}: ______________________</div><hr>` : `<div class="s">${t('বিক্রেতা', 'Seller')}: ${esc(m.seller?.staff)}</div>`}
    <div class="s c">${t('ফ্রিজের ওষুধ, খোলা বোতল ও কাটা পাতা ফেরত নেওয়া হয় না।', 'Fridge medicine, opened bottles and cut strips are not taken back.')}${shop.note ? `<br>${esc(shop.note)}` : ''}</div>`
}

export const printMemo = (m: Memo, width = Number(setting('memo_width') ?? 80), copy = false) => printHtml(memoHtml(m, width, copy), paper(width))

// ---------------------------------------------------------------------- F027, F039: sun, plate and moon for those who do not read

const SUN = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#000" stroke-width="2"><circle cx="12" cy="12" r="4.5"/><path d="M12 1v4M12 19v4M1 12h4M19 12h4M4.2 4.2 7 7M17 17l2.8 2.8M4.2 19.8 7 17M17 7l2.8-2.8"/></svg>'
const PLATE = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#000" stroke-width="2"><circle cx="12" cy="12" r="10"/><circle cx="12" cy="12" r="5.5"/></svg>'
const MOON = '<svg width="20" height="20" viewBox="0 0 24 24" fill="#000"><path d="M20 14.5A9 9 0 1 1 9.5 4a7.5 7.5 0 0 0 10.5 10.5z"/></svg>'
const pill = (count: number, form: string) => (count === 0 ? '–' : Array.from({ length: Math.min(count, 4) }, () => `<i style="display:inline-block;border:1.5px solid #000;border-radius:9px;margin:0 1px;width:${form === 'capsule' ? 18 : 11}px;height:11px"></i>`).join(''))

export interface Label { name: string; patient: string; dose: Dose; form: string }
export function labelHtml(l: Label): string {
  const times = [...(l.dose.code ?? '')].map(Number)
  const parts = [[SUN, t('সকাল', 'morning')], [PLATE, t('দুপুর', 'noon')], [MOON, t('রাত', 'night')]]
  const meal = { after: t('খাবারের পরে', 'after food'), before: t('খাবারের আগে', 'before food'), any: t('যেকোনো সময়', 'any time') }[l.dose.meal ?? 'any']
  return `<div class="label"><div class="d b">${esc(l.name)}</div>${l.patient ? `<div class="s">${esc(l.patient)}</div>` : ''}<table><tr>${parts.map(([icon, name], i) => `<td class="c">${icon}<br><span class="big">${n(times[i] ?? 0)}</span><br>${pill(times[i] ?? 0, l.form)}<div class="s">${name}</div></td>`).join('')}</tr></table><div class="b c">${meal}${l.dose.days ? `, ${n(l.dose.days)} ${t('দিন', 'days')}` : ''}</div></div>`
}
export const printLabels = (labels: Label[]) => printHtml(labels.map(labelHtml).join(''), '@page{size:50mm 40mm;margin:0}body{width:50mm;font-size:9.5px;line-height:1.15}.label{height:40mm;padding:1.5mm 2mm;page-break-after:always;overflow:hidden}.label .big{font-size:14px}')

/** F039: a large A5 card for an old patient. */
export const printDoseCard = (patient: string, labels: Label[]) => printHtml(`<h1 style="font-size:24px">${esc(patient)}</h1><p>${esc(useSession.getState().me!.shop.name)}, ${date(businessDay(now(), 0))}</p><table class="card"><tr><th></th><th class="c">${SUN}<br>${t('সকাল', 'Morning')}</th><th class="c">${PLATE}<br>${t('দুপুর', 'Noon')}</th><th class="c">${MOON}<br>${t('রাত', 'Night')}</th></tr>${labels.map((l) => { const x = [...(l.dose.code ?? '000')]; return `<tr><td><span class="d" style="font-size:20px">${esc(l.name)}</span><br>${{ after: t('খাবারের পরে', 'after food'), before: t('খাবারের আগে', 'before food'), any: t('যেকোনো সময়', 'any time') }[l.dose.meal ?? 'any']}${l.dose.days ? `, ${n(l.dose.days)} ${t('দিন', 'days')}` : ''}</td>${[0, 1, 2].map((i) => `<td class="c" style="font-size:30px;font-weight:700">${x[i] && x[i] !== '0' ? n(x[i]) : '–'}</td>`).join('')}</tr>` }).join('')}</table>`,
  '@page{size:A5;margin:10mm}body{font-size:16px}.card{margin-top:12px}.card td,.card th{border:1px solid #000;padding:8px;vertical-align:middle}')

// ---------------------------------------------------------------------- Code 128 for the shop's own labels (F008)

const C128 = '212222222122222221121223121322131222122213122312132212221213221312231212112232122132122231113222123122123221223211221132221231213212223112312131311222321122321221312212322112322211212123212321232121111323131123131321112313132113132311211313231113231311112133112331132131113123113321133121313121211331231131213113213311213131311123311321331121312113312311332111314111221411431111111224111422121124121421141122141221112214112412122114122411142112142211241211221114413111241112134111111242121142121241114212124112124211411212421112421211212141214121412121111143111341131141114113114311411113411311113141114131311141411131211412211214211232'
export function code128(text: string, height = 34): string {
  const values = [104, ...[...text].map((c) => c.charCodeAt(0) - 32)]
  values.push(values.reduce((s, v, i) => s + v * Math.max(1, i), 0) % 103)
  const widths = values.map((v) => C128.slice(v * 6, v * 6 + 6)).join('') + '2331112'
  let x = 10
  let d = ''
  ;[...widths].forEach((w, i) => { if (i % 2 === 0) d += `M${x} 0h${w}v${height}h-${w}z`; x += Number(w) })
  return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${x + 10} ${height}" width="100%" height="${height}" preserveAspectRatio="none" shape-rendering="crispEdges"><path d="${d}"/></svg>`
}
export const printCodes = (items: { name: string; code: string; mrp?: number | null; batch?: string; exp?: string | null }[], copies = 1) => {
  const [w, h] = String(setting('label_size') ?? '38x25').split('x').map(Number)
  return printHtml(items.flatMap((i) => Array.from({ length: copies }, () => `<div class="label"><div class="d b" style="white-space:nowrap;overflow:hidden">${esc(i.name)}</div>${code128(i.code, 30)}<div class="d c">${esc(i.code)}</div><div class="s c">${i.batch ? `<span class="d">${esc(i.batch)}</span> ${mmyy(i.exp)} ` : ''}${i.mrp ? `MRP ${taka(i.mrp)}` : ''}</div></div>`)).join(''),
    `@page{size:${w}mm ${h}mm;margin:0}body{width:${w}mm;font-size:8.5px;line-height:1.2}.label{height:${h}mm;padding:1mm 1.5mm;page-break-after:always;overflow:hidden}`)
}
/** F053 */
export const printExpired = (items: { name: string; batch: string; exp: string | null; qty: string }[]) => printHtml(items.map((i) => `<div class="label"><div class="b c" style="border:2px solid #000;padding:3px">মেয়াদোত্তীর্ণ, বিক্রির জন্য নয়<br>EXPIRED, NOT FOR SALE</div><div class="d b">${esc(i.name)}</div><div class="d">${esc(i.batch)} ${mmyy(i.exp)}</div><div>${esc(i.qty)}</div></div>`).join(''), '@page{size:70mm 40mm;margin:0}body{width:70mm;font-size:12px}.label{height:40mm;padding:2mm;page-break-after:always;overflow:hidden}')
export { esc }
