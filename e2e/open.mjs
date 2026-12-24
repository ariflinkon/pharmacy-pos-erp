// What every browser test begins with: the app at a size, signed in at a demo shop.
import { createRequire } from 'node:module'
const { chromium } = createRequire(import.meta.url)('playwright')

export const BASE = (process.env.E2E_BASE ?? 'http://localhost:8010').replace(/\/$/, '')
export const PH = { 'X-PH': '1' }
let browser
export const launch = async () => (browser ??= await chromium.launch())
export const quit = async () => { await browser?.close(); browser = undefined }

/** Puts one medicine on the bill, as a seller does it. */
export async function add(p, name, qty) { await p.locator(".c-find input").click(); await p.keyboard.type(name, { delay: 40 }); await p.keyboard.press("Enter"); await p.waitForFunction(() => document.activeElement?.closest(".b-line")); await p.keyboard.type(qty); await p.keyboard.press("Enter") }

export async function doors() {
  const r = await fetch(`${BASE}/api/v1/local/doors`)
  if (!r.ok) throw new Error(`No demo at ${BASE}. Start the server with APP_ENV=local and run: php artisan pharmacy:demo`)
  return (await r.json()).shops
}
/** role: owner, seller, pharmacist, ... or admin */
export async function open({ shop = 0, role = 'seller', width = 1366, height = 768, theme = 'light', lang = 'bn', scale = 1, worker = false } = {}) {
  const b = await launch()
  const context = await b.newContext({ viewport: { width, height }, deviceScaleFactor: scale, hasTouch: width < 800, timezoneId: 'Asia/Dhaka', locale: 'bn-BD', serviceWorkers: worker ? 'allow' : 'block' })
  await context.addInitScript(([t, l]) => { localStorage.setItem('ph.theme', t); localStorage.setItem('ph.lang', l); window.print = () => { window.__printed = (window.__printed ?? 0) + 1 } }, [theme, lang])
  if (role === 'admin') await context.request.post(`${BASE}/api/v1/local/admin`, { headers: PH })
  else {
    const s = (await doors())[shop]
    const staff = s.staff.find((x) => x.role === role)
    const r = await context.request.post(`${BASE}/api/v1/local/enter`, { headers: PH, data: { shop: s.shop, staff: staff.id } })
    if (!r.ok()) throw new Error('local/enter: ' + r.status())
  }
  const page = await context.newPage()
  page.problems = []
  page.on('pageerror', (e) => page.problems.push(e.message))
  page.on('console', (m) => { if (m.type() === 'error' && !/Failed to load resource/.test(m.text())) page.problems.push(m.text()) })
  return { context, page }
}
export async function go(page, path) {
  await page.goto(`${BASE}/${path}`)
  await page.waitForSelector('main', { timeout: 20000 })
  await page.waitForFunction(() => !document.querySelector('.bones'), null, { timeout: 20000 })
  await page.waitForTimeout(250)
}
/** Digits as a person reads them, whatever language they are written in. */
export const latin = (s) => s.replace(/[০-৯]/g, (d) => String(d.charCodeAt(0) - 0x9e6))
export const poisha = (s) => Math.round(Number(latin(s).replace(/[^\d.-]/g, '')) * 100)
