import { setting } from './session'

export type Act = 'find' | 'patient' | 'discount' | 'same' | 'hold' | 'pay' | 'next' | 'want' | 'dose' | 'service'
/** None of these is taken by a browser. Every one may be changed in the settings. */
export const KEYS: Record<Act, string> = { find: 'F2', patient: 'F4', discount: 'F6', same: 'F7', hold: 'F8', pay: 'F9', next: 'Alt+N', want: 'Alt+M', dose: 'Alt+D', service: 'Alt+S' }
export const TAKEN = ['F1', 'F3', 'F5', 'F11', 'F12', 'Ctrl+W', 'Ctrl+T', 'Ctrl+N', 'Ctrl+R', 'Alt+F4']

export const keyFor = (act: Act): string => { const own = (setting('keys') as Record<string, unknown> | undefined)?.[act]; return typeof own === 'string' ? own : KEYS[act] }
export const pressed = (e: KeyboardEvent | React.KeyboardEvent) => `${e.ctrlKey || e.metaKey ? 'Ctrl+' : ''}${e.altKey ? 'Alt+' : ''}${e.code.startsWith('Key') ? e.code.slice(3) : e.code.startsWith('Digit') ? e.code.slice(5) : e.key}`
export const actOf = (e: KeyboardEvent): Act | null => { const p = pressed(e); return (Object.keys(KEYS) as Act[]).find((a) => keyFor(a) === p) ?? null }
