import { n, t } from '../../lib/lang'

export const DAYS = () => [t('রবি', 'Sun'), t('সোম', 'Mon'), t('মঙ্গল', 'Tue'), t('বুধ', 'Wed'), t('বৃহ', 'Thu'), t('শুক্র', 'Fri'), t('শনি', 'Sat')]
export const visits = (days: number[] | null) => (days?.length ? days.map((d) => DAYS()[d]).join(', ') : '')
/** How many days until the representative comes. */
export function comes(days: number[] | null, today: string): number | null {
  if (!days?.length) return null
  const w = new Date(today + 'T00:00:00Z').getUTCDay()
  return Math.min(...days.map((d) => (d - w + 7) % 7))
}
export const comesText = (d: number | null) => (d === null ? '' : d === 0 ? t('প্রতিনিধি আজ আসবেন', 'The representative comes today') : d === 1 ? t('প্রতিনিধি কাল আসবেন', 'The representative comes tomorrow') : t(`প্রতিনিধি ${n(d)} দিন পরে আসবেন`, `The representative comes in ${d} days`))
export const orderState = (x: string) => ({ draft: t('খসড়া', 'Draft'), sent: t('পাঠানো হয়েছে', 'Sent'), part: t('কিছু এসেছে', 'Partly here'), full: t('সব এসেছে', 'All here'), paid: t('শোধ হয়েছে', 'Paid'), void: t('বাতিল', 'Cancelled') })[x] ?? x
export const supplierKind = (x: string) => ({ company: t('কোম্পানি', 'Company'), depot: t('ডিপো', 'Depot'), wholesaler: t('পাইকার', 'Wholesaler'), neighbour: t('পাশের দোকান', 'Nearby shop') })[x] ?? x
export const packs = (count: number, per: number) => (per > 1 ? t(`${n(count)} প্যাক (${n(count * per)}টি)`, `${count} packs (${count * per})`) : t(`${n(count)}টি`, `${count}`))
