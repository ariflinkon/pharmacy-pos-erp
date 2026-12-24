import { t } from '../lib/lang'
import { differing } from '../domain/search'

interface Named { name: string; name_bn?: string | null; strength?: string | null; schedule?: string | null; cold?: number | boolean | null }

/** The coloured edge of a row. A controlled medicine carries a seal instead. */
export const edge = (p: { schedule?: string | null; cold?: number | boolean | null }, near = false) => (p.schedule === 'antibiotic' ? 'm-red' : p.cold ? 'm-cold' : near ? 'm-amber' : '')

export function Marks({ p, near }: { p: Named; near?: boolean }) {
  return (
    <>
      {p.schedule === 'controlled' && <span className="seal" title={t('নিয়ন্ত্রিত ওষুধ', 'Controlled medicine')}>C</span>}
      {p.schedule === 'antibiotic' && <span className="small red">{t('অ্যান্টিবায়োটিক', 'antibiotic')}</span>}
      {!!p.cold && <span className="small cold">{t('ফ্রিজ', 'fridge')}</span>}
      {near && <span className="small amber">{t('মেয়াদ কাছে', 'near expiry')}</span>}
    </>
  )
}

export const Drug = ({ p, form }: { p: Named; form?: boolean }) => <><span className="drug">{p.name}</span> {p.strength && <span className="strength">{p.strength}</span>}{form && p.name_bn && <span className="small soft"> {p.name_bn}</span>}</>

/** Two names that are easily mixed up, with the letters that differ in capitals and bold. */
export function Differ({ a, b }: { a: string; b: string }) {
  const marks = differing(a, b)
  return <span className="drug" style={{ fontSize: 'var(--t24)' }}>{[...a].map((c, i) => (marks[i] ? <b key={i} style={{ fontWeight: 800, textDecoration: 'underline' }}>{c.toUpperCase()}</b> : <span key={i}>{c.toLowerCase()}</span>))}</span>
}
