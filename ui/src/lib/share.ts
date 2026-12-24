import { APP, post, server } from './api'
import { t } from './lang'
import { useSession } from './session'
import type { Memo } from './types'

/** Opens the share sheet of the phone, or WhatsApp with the text ready. A person presses send; nothing goes out by itself. */
export async function share(text: string, phone?: string | null): Promise<void> {
  if (!phone && navigator.share) { try { await navigator.share({ text }); return } catch (e) { if ((e as Error).name === 'AbortError') return } }
  const to = phone ? '88' + phone.replace(/^(\+?88)/, '') : ''
  window.open(`https://wa.me/${to}?text=${encodeURIComponent(text)}`, APP ? '_system' : '_blank', 'noopener')
}

/** Never a medicine or an illness in the text: only the shop, the amount and a link that ends. */
export async function shareMemo(m: Memo, phone?: string | null) {
  const { token } = await post<{ token: string }>('links', { kind: 'memo', id: m.id })
  await share(t(`${useSession.getState().me!.shop.name}: আপনার মেমো ${linkTo(token)}`, `${useSession.getState().me!.shop.name}: your memo ${linkTo(token)}`), phone)
}
export const linkTo = (token: string) => `${APP ? server() : location.origin + server()}/l/${token}`
