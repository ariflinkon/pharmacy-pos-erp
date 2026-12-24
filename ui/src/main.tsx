import { createRoot } from 'react-dom/client'
import './app.css'
import { App, setTheme, theme } from './App'
import { APP, BASE } from './lib/api'
import { getLang } from './lib/lang'

document.documentElement.lang = getLang()
setTheme(theme())
matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => { if (theme() === 'auto') setTheme('auto') })
createRoot(document.getElementById('app')!).render(<App />)
if (APP) void import('./lib/phone').then((p) => p.backButton())
if (!APP && 'serviceWorker' in navigator && import.meta.env.PROD) addEventListener('load', () => { void navigator.serviceWorker.register(`${BASE}/sw.js`, { scope: `${BASE}/` }).catch(() => undefined) })
