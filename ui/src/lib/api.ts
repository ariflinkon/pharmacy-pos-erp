import { t } from './lang'

export const APP = import.meta.env.MODE === 'app'
/** The folder this app is served from, such as /pharmacy. The phone app talks to the server it was paired with. */
export const BASE = APP ? '' : (document.querySelector<HTMLMetaElement>('meta[name=base]')?.content ?? '').replace(/\/$/, '')
export const server = () => (APP ? (localStorage.getItem('ph.server') ?? '') : BASE)

export class ApiError extends Error {
  code: string
  data: Record<string, unknown>
  status: number
  constructor(status: number, error: { code?: string; bn?: string; en?: string } & Record<string, unknown>) {
    super(t(error.bn ?? 'কাজটি হয়নি। আবার চেষ্টা করুন।', error.en ?? 'That did not work. Try again.'))
    this.code = error.code ?? 'UNKNOWN'
    this.data = error
    this.status = status
  }
}

/** The server was not reached at all: the counter goes on by itself. */
export class Offline extends Error {
  constructor() { super(t('ইন্টারনেট নেই। এই পেজের জন্য সংযোগ লাগবে।', 'No internet. This page needs a connection.')) }
}

let tokens: { login?: string; device?: string } = APP ? JSON.parse(localStorage.getItem('ph.tokens') ?? '{}') : {}
export function keepTokens(more: typeof tokens) {
  tokens = { ...tokens, ...more }
  if (APP) localStorage.setItem('ph.tokens', JSON.stringify(tokens))
}

let branch: number | null = null
export const setBranch = (id: number | null) => { branch = id }

const listeners = new Set<(online: boolean) => void>()
export const onReach = (f: (online: boolean) => void) => { listeners.add(f); return () => { listeners.delete(f) } }

export async function call<T = any>(method: string, path: string, body?: unknown, seconds = 20): Promise<T> {
  const headers: Record<string, string> = { Accept: 'application/json', 'X-PH': '1' }
  if (branch !== null) headers['X-PH-Branch'] = String(branch)
  if (APP) headers.Authorization = `Bearer ${tokens.login ?? ''}.${tokens.device ?? ''}`
  const form = body instanceof FormData
  if (body !== undefined && !form) headers['Content-Type'] = 'application/json'
  let response: Response
  try {
    response = await fetch(`${server()}/api/v1/${path}`, { method, headers, credentials: 'same-origin', signal: AbortSignal.timeout(seconds * 1000), body: body === undefined ? undefined : form ? body : JSON.stringify(body) })
  } catch {
    listeners.forEach((f) => f(false))
    throw new Offline()
  }
  const answer = await response.json().catch(() => ({}))
  // A gateway in between, or a server closed for maintenance, is no answer from the shop's server: ours always says what is wrong.
  if ([502, 503, 504].includes(response.status) && !answer.error) {
    listeners.forEach((f) => f(false))
    throw new Offline()
  }
  listeners.forEach((f) => f(true))
  if (!response.ok) throw new ApiError(response.status, answer.error ?? { bn: answer.message, en: answer.message })
  return answer as T
}

export const get = <T = any>(path: string, query?: Record<string, unknown>) => {
  const q = new URLSearchParams()
  for (const [k, v] of Object.entries(query ?? {})) if (v !== undefined && v !== null && v !== '') q.set(k, String(v))
  return call<T>('GET', q.size ? `${path}?${q}` : path)
}
export const post = <T = any>(path: string, body: unknown = {}) => call<T>('POST', path, body)
export const patch = <T = any>(path: string, body: unknown) => call<T>('PATCH', path, body)
export const del = <T = any>(path: string) => call<T>('DELETE', path)

/** Gets a file and opens or saves it. */
export async function file(path: string, name?: string) {
  const headers: Record<string, string> = { 'X-PH': '1' }
  if (branch !== null) headers['X-PH-Branch'] = String(branch)
  if (APP) headers.Authorization = `Bearer ${tokens.login ?? ''}.${tokens.device ?? ''}`
  let response: Response
  try { response = await fetch(`${server()}/api/v1/${path}`, { headers, credentials: 'same-origin' }) } catch { throw new Offline() }
  if (!response.ok) throw new ApiError(response.status, (await response.json().catch(() => ({}))).error ?? {})
  const blob = await response.blob()
  const wanted = name ?? /filename="?([^";]+)/.exec(response.headers.get('content-disposition') ?? '')?.[1] ?? 'file'
  if (APP) { const phone = await import('./phone'); if (phone.NATIVE) return phone.openHere(blob, decodeURIComponent(wanted)) }
  const url = URL.createObjectURL(blob)
  if (blob.type === 'application/pdf' || blob.type.startsWith('image/')) {
    if (window.open(url, '_blank')) { setTimeout(() => URL.revokeObjectURL(url), 60000); return }
  }
  const a = Object.assign(document.createElement('a'), { href: url, download: decodeURIComponent(wanted) })
  a.click()
  setTimeout(() => URL.revokeObjectURL(url), 60000)
}
