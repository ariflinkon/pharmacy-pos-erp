import { APP, post } from './api'
import { t } from './lang'
import { useSession } from './session'
import type { Memo } from './types'

/** Opens the share sheet of the phone, or WhatsApp with the text ready. A person presses send; nothing goes out by itself. */
export async function share(text: string, phone?: string | null): Promise<void> {
  if (!phone && APP) { const here = await import('./phone'); if (here.NATIVE) return here.shareHere(text) }
  if (!phone && navigator.share) { try { await navigator.share({ text }); return } catch (e) { if ((e as Error).name === 'AbortError') return } }
  const to = phone ? '88' + phone.replace(/^(\+?88)/, '') : ''
  window.open(`https://wa.me/${to}?text=${encodeURIComponent(text)}`, APP ? '_system' : '_blank', 'noopener')
}

/** Never a medicine or an illness in the text: only the shop, the amount and a link that ends. The words come from the server. */
export async function tell(kind: 'refill' | 'arrived' | 'due' | 'recall' | 'memo', who: { customer_id?: number | null; bill_id?: number; phone?: string | null }) {
  const a = await post<{ text: { bn: string; en: string }; phone: string | null }>('messages', { kind, ...who })
  await share(t(a.text.bn, a.text.en), who.phone ?? a.phone)
}
export async function shareMemo(m: Memo, phone?: string | null) {
  const { url } = await post<{ url: string }>('links', { kind: 'memo', id: m.id })
  const shop = useSession.getState().me!.shop.name
  await share(t(`${shop}: আপনার মেমো ${url}`, `${shop}: your memo ${url}`), phone)
}
