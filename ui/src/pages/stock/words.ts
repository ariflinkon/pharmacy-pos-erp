import { t } from '../../lib/lang'

const WHY: Record<string, [string, string]> = { opening: ['শুরুর মজুদ', 'Opening stock'], sale: ['বিক্রি', 'Sale'], return: ['ক্রেতার ফেরত', 'Customer return'], void: ['বিল বাতিল', 'Cancelled bill'], purchase: ['কেনা', 'Purchase'], purchase_return: ['কেনা ফেরত', 'Purchase return'], shortage: ['ঘাটতি মেলানো', 'Shortage settled'], found: ['পাওয়া গেছে', 'Found'], broken: ['ভাঙা', 'Broken'], lost: ['হারানো', 'Lost'], own_use: ['নিজে ব্যবহার', 'Own use'], gift: ['দান', 'Given away'], expired: ['মেয়াদ শেষ', 'Expired'], held: ['আলাদা রাখা', 'Kept apart'], destroyed: ['ধ্বংস', 'Destroyed'], claim: ['ফেরতের দাবি', 'Claim'], claim_back: ['দাবি থেকে ফিরল', 'Back from claim'], claim_taken: ['কোম্পানি নিয়ে গেছে', 'Taken by the company'], claim_goods: ['ফেরতের বদলে মাল', 'Goods for a claim'], transfer: ['শাখায় পাঠানো', 'Between branches'], count: ['গণনার পার্থক্য', 'Count difference'] }
export const why = (x: string) => t(...(WHY[x] ?? [x, x]))
const PLACE: Record<string, [string, string]> = { shelf: ['তাক', 'Shelf'], held: ['আলাদা', 'Kept apart'], claim: ['ফেরতের জন্য', 'For return'], transit: ['পথে', 'On the way'] }
export const placeName = (x: string) => t(...(PLACE[x] ?? [x, x]))
const CLASS: Record<string, [string, string]> = { otc: ['OTC', 'OTC'], rx: ['প্রেসক্রিপশন লাগে', 'Prescription'], antibiotic: ['অ্যান্টিবায়োটিক', 'Antibiotic'], controlled: ['নিয়ন্ত্রিত', 'Controlled'] }
export const className = (x: string | null) => (x ? t(...(CLASS[x] ?? [x, x])) : t('শ্রেণি জানা নেই, প্রেসক্রিপশন লাগবে', 'Class not known, needs a prescription'))
