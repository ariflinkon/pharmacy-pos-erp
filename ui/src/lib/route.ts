import { useSyncExternalStore } from 'react'
import { BASE } from './api'

const listeners = new Set<() => void>()
const tell = () => listeners.forEach((f) => f())
window.addEventListener('popstate', tell)

export const path = () => (location.pathname.startsWith(BASE) ? location.pathname.slice(BASE.length) : location.pathname).replace(/^\/+|\/+$/g, '')
export const usePath = () => useSyncExternalStore((f) => { listeners.add(f); return () => { listeners.delete(f) } }, path)
export const href = (to: string) => `${BASE}/${to.replace(/^\//, '')}`
export function go(to: string, replace = false) {
  history[replace ? 'replaceState' : 'pushState'](null, '', href(to))
  tell()
}
/** For a link that opens inside the app but still may be opened in a new tab. */
export const link = (to: string) => ({ href: href(to), onClick: (e: React.MouseEvent) => { if (e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) return; e.preventDefault(); go(to) } })
export const query = (name: string) => new URLSearchParams(location.search).get(name)
