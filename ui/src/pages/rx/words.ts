import { t } from '../../lib/lang'

export const rxState = (x: string) => ({ received: t('এসেছে', 'Received'), matched: t('মেলানো হয়েছে', 'Matched'), checked: t('ফার্মাসিস্ট দেখেছেন', 'Checked'), ready: t('প্রস্তুত', 'Ready'), part: t('কিছু দেওয়া হয়েছে', 'Partly given'), given: t('দেওয়া হয়েছে', 'Given'), asked: t('চিকিৎসককে জিজ্ঞেস', 'Asking the doctor'), refused: t('দেওয়া হয়নি', 'Refused') })[x] ?? x
export const rxDo = (x: string) => ({ received: t('ফেরত: আবার মেলান', 'Match again'), matched: t('মেলানো হয়েছে', 'Matched'), checked: t('দেখেছি, ঠিক আছে', 'Checked, it is right'), ready: t('প্রস্তুত', 'Ready'), asked: t('চিকিৎসককে জিজ্ঞেস করব', 'Ask the doctor'), refused: t('দেওয়া যাবে না', 'Refuse') })[x] ?? x
export const sexName = (x: string | null) => ({ f: t('নারী', 'Woman'), m: t('পুরুষ', 'Man'), o: t('অন্যান্য', 'Other') })[x ?? ''] ?? ''
export const customerKind = (x: string) => (x === 'institution' ? t('প্রতিষ্ঠান', 'Institution') : t('ব্যক্তি', 'Person'))
