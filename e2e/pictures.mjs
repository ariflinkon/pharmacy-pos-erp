// The pictures in docs/design: every size, light and dark, with the demo chain. node e2e/pictures.mjs
import { mkdirSync } from 'node:fs'
import { add, go, open, quit } from './open.mjs'
const TO = process.argv[2] ?? 'docs/design'
mkdirSync(TO, { recursive: true })
const EVERYWHERE = [['stock', 'expiry-shelves'], ['owner', 'today'], ['rx/inspection', 'inspection']]
const LARGE = [['rx', 'prescriptions'], ['rx/registers', 'registers'], ['stock/list', 'medicines'], ['stock/map', 'shelf-map'], ['buy/take', 'delivery'], ['accounts/profit', 'profit'], ['owner/reports', 'reports'], ['owner/settings', 'settings']]
const PHONE = [['m/find', 'phone-find'], ['m/today', 'phone-today'], ['m/count', 'phone-count']]
const one = async ([width, height], theme) => {
  const { page: p, context } = await open({ shop: 1, role: 'owner', width, height, theme, scale: 2 })
  const shot = (name) => p.screenshot({ path: `${TO}/${name}-${width}-${theme}.jpg`, type: 'jpeg', quality: 80 })
  await go(p, 'counter')
  await add(p, 'napitol', '2p')
  await add(p, 'antacil plus', '1p3')
  await add(p, 'cetrinor', '4')
  await p.waitForTimeout(400)
  await shot('counter')
  for (const [path, name] of [...EVERYWHERE, ...(width === 1366 ? LARGE : []), ...(width === 360 ? PHONE : [])]) { await go(p, path); await shot(name) }
  if (p.problems.length) console.log(width, theme, p.problems)
  await context.close()
}
const all = [[1366, 768], [1920, 1080], [768, 1024], [360, 740]].flatMap((s) => ['light', 'dark'].map((t) => [s, t]))
for (let i = 0; i < all.length; i += 2) await Promise.all(all.slice(i, i + 2).map((x) => one(...x)))
await quit()
