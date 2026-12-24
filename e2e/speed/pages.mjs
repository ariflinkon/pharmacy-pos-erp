// How long every page of the owner takes on the big database, as the server answers it.
//   DB_DATABASE=pharmacy_big php artisan serve --port 8011    then    node e2e/speed/pages.mjs http://localhost:8011
import { execSync } from 'node:child_process'
const base = process.argv[2] ?? 'http://localhost:8011'
const head = { 'X-PH': '1', 'Content-Type': 'application/json', Accept: 'application/json' }
const { shops } = await (await fetch(`${base}/api/v1/local/doors`)).json()
const chain = shops[1]
const enter = await fetch(`${base}/api/v1/local/enter`, { method: 'POST', headers: head, body: JSON.stringify({ shop: chain.shop, staff: chain.staff.find((s) => s.role === 'owner').id }) })
const cookie = enter.headers.getSetCookie().map((c) => c.split(';')[0]).join('; ')
const routes = JSON.parse(execSync('php artisan route:list --json --path=api/v1', { maxBuffer: 1e8 }))
const skip = /admin|local|\{id\}|\{uuid\}|\{kind\}|export/
const paths = routes.filter((r) => r.method.includes('GET') && !skip.test(r.uri)).flatMap((r) => (r.uri.includes('{book}') ? ['antibiotic', 'controlled'].map((b) => r.uri.replace('{book}', b)) : r.uri.includes('{key}') ? [] : [r.uri]))
const { list } = await (await fetch(`${base}/api/v1/reports`, { headers: { ...head, cookie } })).json()
paths.push(...Object.keys(list).map((k) => `api/v1/reports/${k}`), 'api/v1/products?q=napa', 'api/v1/bills?q=1')
const out = []
for (const p of paths) {
  let best = Infinity, size = 0, status = 0
  for (let i = 0; i < 2; i++) { const t = performance.now(); const r = await fetch(`${base}/${p}`, { headers: { ...head, cookie } }); size = (await r.arrayBuffer()).byteLength; status = r.status; best = Math.min(best, performance.now() - t) }
  out.push([Math.round(best), p.slice(7), status, `${Math.round(size / 1024)} KB`])
}
out.sort((a, b) => b[0] - a[0])
for (const o of out.slice(0, 25)) console.log(o.join('\t'))
console.log(`${out.length} pages, ${out.filter((o) => o[0] > 1000).length} slower than a second, middle ${out[out.length >> 1][0]} ms`)
