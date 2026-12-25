import { create } from 'zustand'
import { APP, ApiError, call, get, keepTokens, Offline, onReach, post, setBranch } from './api'
import { getLang } from './lang'
import { loadLocal, pull, pullMedicines, pullRules, sawServer, useData } from './data'
import { forgetKey, local, openStore } from './store'
import type { Brand, Me } from './types'

export interface Boot { brand: Brand; now: number; device: { name: string; shop: string; branch: string } | null; staff: { id: number; name: string }[]; in: boolean; site: boolean; demo: boolean; local: boolean }

interface Session { me: Me | null; boot: Boot | null; online: boolean; sent: boolean; waiting: number; refused: number; state: 'start' | 'door' | 'in'; error: string | null }
export const useSession = create<Session>(() => ({ me: null, boot: null, online: navigator.onLine, sent: true, waiting: 0, refused: 0, state: 'start', error: null }))

onReach((online) => { if (useSession.getState().online !== online) useSession.setState({ online }) })
window.addEventListener('offline', () => useSession.setState({ online: false }))

export const may = (what: string) => useSession.getState().me?.may.includes(what) ?? false
export const setting = (key: string) => useSession.getState().me?.settings[key]
export const has = (channel: string) => useSession.getState().me?.channels.includes(channel) ?? false

export function wear(brand: Brand) {
  const put = (sheet: string) => { let s = document.getElementById('brand') as HTMLStyleElement | null; if (!s) { s = Object.assign(document.createElement('style'), { id: 'brand' }); document.head.append(s) } s.textContent = sheet }
  // Also in resources/views/app.blade.php. A brand kept by an older version has only its colours.
  put(`:root{--brand:${brand.colour};--accent:${brand.accent ?? brand.colour};${brand.stack ? `--letters:${brand.stack}` : ''}}[data-theme=dark]{--brand:${brand.colour_dark};--accent:${brand.accent_dark ?? brand.colour_dark}}`)
  document.title = getLang() === 'bn' ? brand.title ?? brand.name : brand.title_en ?? brand.name_en
  const icon = brand.pictures.favicon ?? brand.pictures.icon ?? brand.pictures.mark
  // The phone app has no tab to put it in.
  if (icon && !APP) { let l = document.querySelector<HTMLLinkElement>('link[rel=icon]'); if (!l) { l = Object.assign(document.createElement('link'), { rel: 'icon' }); document.head.append(l) } l.href = icon }
  localStorage.setItem('ph.brand', JSON.stringify(brand))
}

/** Opens the app: with the server when it answers, else as the last person who was here. */
export async function start() {
  const kept = localStorage.getItem('ph.me')
  try {
    const boot = await call<Boot>('GET', 'boot', undefined, 8)
    sawServer(boot.now)
    wear(boot.brand)
    useSession.setState({ boot })
    if (!boot.in) { localStorage.removeItem('ph.me'); useSession.setState({ state: 'door' }); return }
    await enter()
  } catch (e) {
    if (!(e instanceof Offline)) { useSession.setState({ state: 'door', error: (e as Error).message }); return }
    const brand = localStorage.getItem('ph.brand')
    if (brand) wear(JSON.parse(brand))
    if (kept) await settle(JSON.parse(kept), false)
    else useSession.setState({ state: 'door', error: e.message })
  }
}

export async function enter() {
  const chosen = sessionStorage.getItem('ph.branch')
  if (chosen) setBranch(Number(chosen))
  let me: Me
  try { me = await get<Me>('me') } catch (e) {
    if (chosen && e instanceof ApiError && [403, 404].includes(e.status)) { sessionStorage.removeItem('ph.branch'); setBranch(null); me = await get<Me>('me') } else throw e
  }
  await settle(me, true)
}

async function settle(me: Me, online: boolean) {
  wear(me.brand)
  localStorage.setItem('ph.me', JSON.stringify(me))
  forgetKey()
  await openStore(`${me.shop.id}-${me.branch.id}`)
  await loadLocal()
  const { loadBills } = await import('./bills')
  await loadBills()
  const { countOps } = await import('./sync')
  await countOps()
  useSession.setState({ me, state: 'in', online, error: null })
  if (!online) return
  try {
    await pull()
    if (me.may.includes('sell') || me.may.includes('stock.count')) {
      void pullMedicines().catch(() => useData.setState({ loading: null }))
      if (me.may.includes('sell') && me.safety.on) void pullRules().catch(() => undefined)
    }
  } catch (e) { if (!(e instanceof Offline)) throw e }
}

export async function switchBranch(id: number) {
  sessionStorage.setItem('ph.branch', String(id))
  setBranch(id)
  await enter()
}

export async function refreshMe() {
  const me = await get<Me>('me')
  localStorage.setItem('ph.me', JSON.stringify(me))
  wear(me.brand)
  useSession.setState({ me })
}

// ------------------------------------------------------------------ PIN, also without internet

/** After a good PIN the device remembers a slow hash of it, tied to a key the browser never gives out, for the hours without internet. */
async function pinHash(staff: number, pin: string): Promise<string> {
  let key = await local().get<CryptoKey>('meta', 'pinkey')
  if (!key) { key = await crypto.subtle.generateKey({ name: 'HMAC', hash: 'SHA-256' }, false, ['sign']) as CryptoKey; await local().put('meta', 'pinkey', key) }
  const slow = await crypto.subtle.deriveBits({ name: 'PBKDF2', hash: 'SHA-256', salt: new TextEncoder().encode(`staff-${staff}`), iterations: 400000 }, await crypto.subtle.importKey('raw', new TextEncoder().encode(pin), 'PBKDF2', false, ['deriveBits']), 256)
  return [...new Uint8Array(await crypto.subtle.sign('HMAC', key, slow))].map((b) => b.toString(16).padStart(2, '0')).join('')
}

export async function pinIn(staff: number, pin: string) {
  try {
    const a = await call<{ login?: string }>('POST', 'pin', { staff, pin }, 10)
    if (APP && a.login) keepTokens({ login: a.login })
    await enter()
    if (!APP) await local().put('meta', `pin${staff}`, { hash: await pinHash(staff, pin), me: useSession.getState().me, tries: 0, until: 0 })
  } catch (e) {
    if (!(e instanceof Offline) || APP) throw e
    const kept = await local().get<{ hash: string; me: Me; tries: number; until: number }>('meta', `pin${staff}`)
    if (!kept) throw e
    if (kept.until > Date.now()) throw new ApiError(423, { bn: '৫ বার ভুল হয়েছে। ১৫ মিনিট পর আবার চেষ্টা করুন।', en: 'Wrong five times. Try again in 15 minutes.' })
    if ((await pinHash(staff, pin)) !== kept.hash) {
      const tries = kept.tries + 1
      await local().put('meta', `pin${staff}`, { ...kept, tries: tries >= 5 ? 0 : tries, until: tries >= 5 ? Date.now() + 900000 : 0 })
      throw new ApiError(401, { bn: 'PIN মেলেনি। আবার লিখুন।', en: 'The PIN is wrong. Try again.' })
    }
    await settle(kept.me, false)
  }
}

export async function leave() {
  let to: string | null = null
  try { to = (await post<{ site: string | null }>('out')).site } catch (e) { if (!(e instanceof Offline)) throw e }
  localStorage.removeItem('ph.me')
  if (APP) keepTokens({ login: undefined })
  if (to) { location.href = to; return }
  const boot = useSession.getState().boot
  useSession.setState({ me: null, state: 'door', boot })
  await start()
}
