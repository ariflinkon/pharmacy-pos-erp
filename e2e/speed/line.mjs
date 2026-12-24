// The counter with 40,000 medicines on a slow computer (four times slower than this one): from the key to the picture.
//   E2E_BASE=http://localhost:8011 node e2e/speed/line.mjs
import { go, open, quit } from '../open.mjs'
const { page: p, context } = await open({ shop: 1 })
await go(p, 'counter')
await p.waitForFunction(async () => { const m = await indexedDB.databases(); return m.length > 0 })
await p.waitForTimeout(12000) // the central list comes in pages behind the work
const cdp = await context.newCDPSession(p)
await cdp.send('Emulation.setCPUThrottlingRate', { rate: 4 })
// Time from the key going down until the frame after the change.
await p.evaluate(() => { window.__t = []; addEventListener('keydown', () => { const s = performance.now(); requestAnimationFrame(() => setTimeout(() => window.__t.push(performance.now() - s))) }, true) })
const middle = (a) => a.sort((x, y) => x - y)[a.length >> 1]
const take = async () => { await p.waitForTimeout(300); return p.evaluate(() => window.__t.splice(0)) }
const search = [], line = []
console.log('medicines on this computer:', await p.evaluate(() => new Promise((ok) => { let sum = 0; indexedDB.databases().then(async (all) => { for (const d of all) await new Promise((next) => { const r = indexedDB.open(d.name); r.onsuccess = () => { const db = r.result; const names = [...db.objectStoreNames]; if (!names.length) return next(); const tx = db.transaction(names); let left = names.length; for (const n of names) tx.objectStore(n).count().onsuccess = (e) => { sum = Math.max(sum, e.target.result); if (!--left) { db.close(); next() } } } }); ok(sum) }) })))
for (const name of ['napitol', 'antacil plus', 'cetrinor', 'নাপিতল', 'antacil', 'napitol', 'cetrinor']) {
  await p.keyboard.type(name, { delay: 120 }); search.push(...await take())
  await p.keyboard.press('Enter'); line.push(...await take())
  await p.waitForFunction(() => document.activeElement?.closest('.b-line'), null, { timeout: 4000 }).catch(async () => { await p.screenshot({ path: '/tmp/look/line.png' }); throw new Error(name) }); await p.keyboard.type('4'); await p.keyboard.press('Enter'); await take()
}
const memory = await p.evaluate(() => Math.round(performance.memory.usedJSHeapSize / 1048576))
console.log('each line:', line.map((x) => Math.round(x)).join(' '))
console.log(`search: middle ${middle(search).toFixed(0)} ms, slowest ${Math.max(...search).toFixed(0)} ms (${search.length} keys)`)
console.log(`line added: middle ${middle(line).toFixed(0)} ms, slowest ${Math.max(...line).toFixed(0)} ms (${line.length} lines)`)
console.log(`memory of the page: ${memory} MB`)
await p.screenshot({ path: '/tmp/look/line.png' })
await context.close(); await quit()
