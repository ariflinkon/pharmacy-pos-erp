import { t, taka } from '../../lib/lang'

export interface AgesOf { d7: number; d15: number; d30: number; older: number }
export const AGE = [['d7', () => t('৭ দিন পর্যন্ত', 'up to 7 days')], ['d15', () => t('৮-১৫ দিন', '8-15 days')], ['d30', () => t('১৬-৩০ দিন', '16-30 days')], ['older', () => t('৩০ দিনের বেশি', 'over 30 days')]] as const
/** One bar for what is owed: the older the money, the darker its part. The words and amounts stand under it. */
export function Ages({ ages, total, limit, words = true }: { ages: AgesOf; total: number; limit?: number; words?: boolean }) {
  const parts = AGE.map(([k, name], i) => ({ k, name: name(), v: ages[k], ink: [0.18, 0.4, 0.65, 1][i] })).filter((p) => p.v > 0)
  return (
    <div className="ages" role="img" aria-label={parts.map((p) => `${p.name} ${taka(p.v)}`).join(', ')}>
      <div className="ages-bar">{parts.map((p) => <i key={p.k} style={{ flex: p.v, opacity: p.ink }} title={`${p.name}: ${taka(p.v)}`} />)}</div>
      {words && <div className="row wrap small">{parts.map((p) => <span key={p.k}><span className="soft">{p.name}</span> {taka(p.v)}</span>)}<b className="end">{t('মোট বাকি', 'Owes')} {taka(total)}{!!limit && <span className="soft"> / {t('সীমা', 'limit')} {taka(limit)}</span>}</b></div>}
    </div>
  )
}
