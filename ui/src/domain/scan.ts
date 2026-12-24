import { expiryDay } from './calc'

export interface Scan { code: string; gtin?: string; batch?: string; exp?: string; serial?: string }

const GS = '\u001d'
/** Fixed lengths of the GS1 identifiers that matter here; the others run to a separator. */
const FIXED: Record<string, number> = { '00': 18, '01': 14, '02': 14, '11': 6, '13': 6, '15': 6, '17': 6, '20': 2 }

/** An ordinary barcode, or a GS1 DataMatrix that holds the product, batch and expiry together (F008). */
export function readCode(raw: string): Scan {
  let s = raw.trim().replace(/^\](d2|C1|Q3|e0)/, '')
  if (s.startsWith(GS)) s = s.slice(1)
  // Some scanners write the identifiers in brackets.
  if (/^\(\d{2,4}\)/.test(s)) s = s.replace(/\((\d{2,4})\)/g, (_, ai, at) => (at === 0 ? '' : GS) + ai)
  if (!/^01\d{14}/.test(s) || s.length < 18) return { code: s.replaceAll(GS, '') }
  const out: Scan = { code: '' }
  while (s) {
    if (s[0] === GS) { s = s.slice(1); continue }
    const ai = s.slice(0, 2)
    const length = FIXED[ai]
    if (length) {
      const v = s.slice(2, 2 + length)
      if (ai === '01') out.gtin = v
      if (ai === '17' && /^\d{6}$/.test(v)) out.exp = gs1Day(v)
      s = s.slice(2 + length)
      continue
    }
    const end = s.indexOf(GS)
    const v = s.slice(2, end < 0 ? undefined : end)
    if (ai === '10') out.batch = v
    else if (ai === '21') out.serial = v
    s = end < 0 ? '' : s.slice(end + 1)
  }
  out.code = out.gtin!.replace(/^0+/, '')
  return out
}

/** YYMMDD; day 00 is the last day of the month. */
function gs1Day(v: string) {
  const [y, m, d] = [v.slice(0, 2), v.slice(2, 4), v.slice(4)]
  if (d !== '00') return `20${y}-${m}-${d}`
  return expiryDay(`${m}/${y}`) ?? undefined
}
