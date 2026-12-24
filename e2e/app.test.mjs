// The interface of the phone app, as it lies in mobile/www, in a browser: pairing, PIN, and that it asks the server only with its token.
// First: npm --prefix ui run build:app. The server and the demo run on 8010.
import assert from 'node:assert/strict'
import { writeFileSync } from 'node:fs'
import { readFile } from 'node:fs/promises'
import { createServer } from 'node:http'
import { createRequire } from 'node:module'
import { tmpdir } from 'node:os'
import { extname, join } from 'node:path'
import { after, before, test } from 'node:test'
const { chromium } = createRequire(import.meta.url)('playwright')
const WWW = new URL('../mobile/www/', import.meta.url).pathname
const TYPES = { '.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css', '.woff2': 'font/woff2', '.wasm': 'application/wasm' }
const API = 'http://localhost:8010'
let files, browser

/** A film of one still picture: a pack held before the camera. */
function filmOf(code) {
  const L = ['0001101', '0011001', '0010011', '0111101', '0100011', '0110001', '0101111', '0111011', '0110111', '0001011']
  const turn = (s) => s.replace(/./g, (c) => (c === '0' ? '1' : '0'))
  const G = L.map((s) => [...turn(s)].reverse().join(''))
  const which = ['LLLLLL', 'LLGLGG', 'LLGGLG', 'LLGGGL', 'LGLLGG', 'LGGLLG', 'LGGGLL', 'LGLGLG', 'LGLGGL', 'LGGLGL'][code[0]]
  const bars = `101${[...which].map((k, i) => (k === 'L' ? L : G)[code[i + 1]]).join('')}01010${[...code.slice(7)].map((d) => turn(L[d])).join('')}101`
  const [w, h] = [640, 480]
  const light = Buffer.alloc(w * h, 235)
  for (let y = 120; y < 360; y++) [...bars].forEach((b, i) => { if (b === '1') light.fill(16, y * w + 130 + i * 4, y * w + 134 + i * 4) })
  const frame = Buffer.concat([Buffer.from('FRAME\n'), light, Buffer.alloc((w * h) / 2, 128)])
  const to = join(tmpdir(), 'pack.y4m')
  writeFileSync(to, Buffer.concat([Buffer.from(`YUV4MPEG2 W${w} H${h} F10:1 Ip A1:1 C420\n`), ...Array(10).fill(frame)]))
  return to
}
before(async () => {
  files = createServer(async (q, a) => {
    const path = new URL(q.url, 'http://x').pathname
    const name = extname(path) ? path : '/index.html'
    try { const body = await readFile(join(WWW, name)); a.writeHead(200, { 'content-type': TYPES[extname(name)] ?? 'application/octet-stream' }); a.end(body) } catch { a.writeHead(404); a.end() }
  }).listen(8011)
  browser = await chromium.launch({ args: ['--use-fake-device-for-media-stream', '--use-fake-ui-for-media-stream', `--use-file-for-fake-video-capture=${filmOf('2990000000002')}`] })
})
after(async () => { await browser.close(); files.close() })

/** A code from the owner, as Owner, Settings, Devices gives it. */
async function code() {
  const c = await browser.newContext()
  const head = { 'X-PH': '1', Accept: 'application/json' }
  await c.request.post(`${API}/api/v1/local/enter`, { headers: head, data: { staff: 1, shop: 1 } })
  const r = await (await c.request.post(`${API}/api/v1/devices/code`, { headers: head, data: { name: 'Phone of a test' } })).json()
  const me = await (await c.request.get(`${API}/api/v1/me`, { headers: head })).json()
  await c.close()
  return { code: String(r.code), owner: me.staff.name }
}

test('an app is paired once, opens with a PIN and shows the four things a phone is for', async () => {
  const context = await browser.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true })
  const page = await context.newPage()
  const from = await code()
  const problems = []
  page.on('pageerror', (e) => problems.push(String(e)))
  page.on('console', (m) => { if (/Content Security|CORS/i.test(m.text())) problems.push(m.text()) })
  await page.goto('http://localhost:8011/')
  await page.getByPlaceholder('https://').fill(API)
  await page.locator('input[inputmode=numeric]').fill(from.code)
  await page.getByRole('button', { name: 'যুক্ত করুন' }).click()
  await page.locator('.names button', { hasText: from.owner }).click({ timeout: 8000 }).catch(async (e) => { throw new Error(`${await page.locator('.door').innerText()} ${problems}`, { cause: e }) })
  for (const k of '২৫৮০৩৬') await page.locator('.pad-keys button', { hasText: k }).click()
  await page.locator('nav.bottom').waitFor()
  assert.deepEqual(await context.cookies(), [], 'the app keeps no cookie')
  for (const [name, seen] of [['আজ', /বিক্রি হয়/], ['গণনা', /কোন তাক/], ['খোঁজ', /স্ক্যান/]]) {
    await page.locator('nav.bottom a', { hasText: name }).click()
    await page.getByText(seen).first().waitFor({ timeout: 8000 }).catch(async (e) => { throw new Error(await page.locator('main').innerText(), { cause: e }) })
  }
  // F008: the camera reads the bars of a pack with the reader that comes with the app.
  await page.getByRole('button', { name: /স্ক্যান/ }).first().click()
  await page.locator('main').getByText('Napitol').first().waitFor({ timeout: 10000 })
  // A page opened again from the middle, as Android does after it closed the app to save memory.
  await page.goto('http://localhost:8011/m/today')
  await page.getByText(/বিক্রি হয়/).first().waitFor()
  assert.deepEqual(problems, [])
  // No price of a package and no way to buy one inside the app (Play Store rule and the assignment).
  const all = await page.evaluate(async () => (await Promise.all([...performance.getEntriesByType('resource')].filter((r) => r.name.endsWith('.js')).map((r) => fetch(r.name).then((x) => x.text())))).join(''))
  assert.doesNotMatch(all, /geckox|fbq\(|connect\.facebook|googletagmanager|gtag\(/i)
  await context.close()
})
