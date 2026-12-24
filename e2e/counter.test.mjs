import assert from 'node:assert/strict'
import { after, test } from 'node:test'
import { BASE, go, latin, open, PH, poisha, quit } from './open.mjs'

after(quit)
const total = async (p) => poisha(await p.getByTestId('total').innerText())
/** OTC things that both demo shops keep: no prescription is asked. */
const add = async (p, name, qty) => { await p.keyboard.type(name, { delay: 45 }); await p.keyboard.press('Enter'); await p.waitForFunction(() => document.activeElement?.closest('.b-line')); await p.keyboard.type(qty); await p.keyboard.press('Enter'); await p.waitForFunction(() => !document.activeElement?.closest('.b-line')) }

test('29: three medicines, the money and the memo with the keyboard alone', async () => {
  const { page: p, context } = await open()
  await go(p, 'counter')
  await add(p, 'নাপিতল', '2p')
  await add(p, 'antacil plus', '1p3')
  await add(p, 'cetrinor', '101x7')
  assert.equal(await p.getByTestId('line').count(), 3)
  const sum = await total(p)
  assert.ok(sum > 0)
  await p.keyboard.press('F9')
  await p.waitForSelector('dialog[open]')
  await p.keyboard.type(String(Math.ceil(sum / 100000) * 1000))
  assert.equal(poisha(await p.getByTestId('change').innerText()), Math.ceil(sum / 100000) * 100000 - sum)
  const sold = p.waitForResponse((r) => r.url().endsWith('/api/v1/sales') && r.request().method() === 'POST')
  await p.keyboard.press('Enter')
  const memo = await (await sold).json()
  assert.equal(memo.total, sum)
  assert.equal(memo.lines.reduce((s, l) => s + l.net, 0) + memo.rounding, sum)
  await p.waitForFunction((no) => document.querySelector('dialog[open]')?.textContent.includes(no), memo.memo_no)
  await p.keyboard.press('Enter')
  assert.equal(await p.getByTestId('line').count(), 0)
  assert.deepEqual(p.problems, [])
  await context.close()
})

test('33: at 1366 by 768 eight lines and the total are in sight, and nothing scrolls sideways', async () => {
  const { page: p, context } = await open()
  await go(p, 'counter')
  for (const name of ['napitol', 'gasverin', 'cetrinor', 'ecosprol', 'antacil plus', 'fexolor', 'seclor', 'calcivit']) await add(p, name, '1p')
  assert.equal(await p.getByTestId('line').count(), 8)
  const seen = await p.evaluate(() => [...document.querySelectorAll('[data-testid=line],[data-testid=total]')].map((e) => { const r = e.getBoundingClientRect(); const box = e.closest('.c-bill')?.getBoundingClientRect() ?? { top: 0, bottom: innerHeight }; return r.top >= box.top - 1 && r.bottom <= box.bottom + 1 && r.right <= innerWidth && r.bottom <= innerHeight }))
  assert.deepEqual(seen, Array(9).fill(true))
  // A strength that is cut short is a wrong medicine.
  assert.deepEqual(await p.evaluate(() => [...document.querySelectorAll('.b-line .strength')].filter((e) => e.scrollWidth > e.clientWidth + 1 || e.scrollHeight > 44).map((e) => e.textContent)), [])
  assert.equal(await p.evaluate(() => document.documentElement.scrollWidth > innerWidth), false)
  await context.close()
})

test('25: the browser is closed in the middle of a bill, and the bill is there again', async () => {
  const { page: p, context } = await open()
  await go(p, 'counter')
  await add(p, 'napitol', '2p')
  await add(p, 'cetrinor', '4')
  const before = await total(p)
  await p.close({ runBeforeUnload: false })
  const again = await context.newPage()
  await go(again, 'counter')
  await again.waitForSelector('[data-testid=line]')
  assert.equal(await again.getByTestId('line').count(), 2)
  assert.equal(await total(again), before)
  await context.close()
})

test('without internet the sale goes on, and the bill reaches the server by itself later', async () => {
  const { page: p, context } = await open({ worker: true })
  await go(p, 'counter')
  await p.evaluate(() => navigator.serviceWorker.ready)
  await p.waitForTimeout(1500)
  await context.setOffline(true)
  await p.reload()
  await p.waitForSelector('.counter')
  await add(p, 'napitol', '1p')
  await p.keyboard.press('F9')
  await p.waitForSelector('dialog[open]')
  await p.keyboard.press('Enter')
  await p.waitForFunction(() => /[A-Z]-\d{6}/.test(document.querySelector('dialog[open]')?.textContent ?? ''))
  const memo = (await p.locator('dialog[open]').innerText()).match(/[A-Z]-\d{6}/)[0]
  await context.setOffline(false)
  const r = await p.waitForResponse((x) => x.url().includes('/sync/push') && x.ok(), { timeout: 40000 })
  assert.ok(r.ok())
  const found = await context.request.get(p.url().split('/counter')[0] + `/api/v1/bills?q=${memo}`)
  assert.equal((await found.json()).bills.length, 1)
  await context.close()
})

test('while the server is closed for maintenance the sale goes on, and the bill is sent when it is back', async () => {
  const { page: p, context } = await open()
  await go(p, 'counter')
  await add(p, 'napitol', '1p')
  // What "php artisan down" answers.
  await context.route('**/api/v1/**', (r) => r.fulfill({ status: 503, contentType: 'application/json', body: '{"message":"Service Unavailable"}' }))
  await p.keyboard.press('F9')
  await p.waitForSelector('dialog[open]')
  await p.keyboard.press('Enter')
  await p.waitForFunction(() => /[A-Z]-\d{6}/.test(document.querySelector('dialog[open]')?.textContent ?? ''))
  await context.unroute('**/api/v1/**')
  assert.ok((await p.waitForResponse((x) => x.url().includes('/sync/push') && x.ok(), { timeout: 40000 })).ok())
  await context.close()
})

test('13: a price above the MRP cannot be written, and 17: an antibiotic asks for its prescription', async () => {
  const { page: p, context } = await open()
  await go(p, 'counter')
  await add(p, 'azinor', '1p')
  await p.keyboard.press('F9')
  await p.waitForSelector('dialog[open]')
  assert.match(await p.locator('dialog[open]').innerText(), /চিকিৎসক/)
  const refused = await context.request.post(p.url().split('/counter')[0] + '/api/v1/sales', { headers: { 'X-PH': '1' }, data: { uuid: crypto.randomUUID(), total: 100, payments: [{ method: 'cash', amount: 100 }], lines: [{ product_id: await p.evaluate(() => 1), qty: 1, price: 99999900 }] } })
  assert.equal(refused.status(), 422)
  await context.close()
})

test('21: a seller finds no cost and no profit anywhere on the screen', async () => {
  const { page: p, context } = await open()
  for (const path of ['counter', 'counter/bills', 'stock', 'stock/list']) {
    await go(p, path)
    assert.doesNotMatch(await p.locator('body').innerText(), /কেনা দাম|আসল লাভ|মুনাফা/)
  }
  for (const path of ['owner', 'accounts/profit']) { await p.goto(p.url().split('/stock')[0].split('/owner')[0].split('/accounts')[0] + '/' + path); await p.waitForTimeout(600); assert.doesNotMatch(await p.locator('body').innerText(), /আসল লাভ/) }
  assert.ok(latin('১') === '1')
  await context.close()
})

test('F031 and F048: the customer reads along, and a pack that is not on the bill stops the sale', async () => {
  const owner = await open({ role: 'owner' })
  const set = (on) => owner.context.request.post(`${BASE}/api/v1/settings`, { headers: PH, data: { customer_screen: on, scan_check: on } })
  assert.ok((await set(true)).ok())
  try {
    const { page: p, context } = await open()
    await go(p, 'counter')
    const facing = await context.newPage()
    await facing.goto(`${BASE}/screen`)
    await p.bringToFront()
    await add(p, 'napitol', '2p')
    await facing.getByText('Napitol').first().waitFor()
    assert.equal(poisha(await facing.locator('.foot .end').innerText()), await total(p))
    assert.doesNotMatch(await facing.locator('body').innerText(), /GeckoX|কেনা/)
    await p.keyboard.press('F9')
    const scan = p.getByPlaceholder('প্যাকেট স্ক্যান করুন')
    await scan.fill('2990000000019')
    await scan.press('Enter')
    await p.getByText('এই প্যাকেট বিলে নেই').waitFor()
    await scan.fill('2990000000002')
    await scan.press('Enter')
    await p.getByTestId('change').waitFor({ state: 'attached' }).catch(() => p.getByText('টাকা').first().waitFor())
    assert.equal(await scan.count(), 0)
    assert.deepEqual([...p.problems, ...(facing.problems ?? [])], [])
    await context.close()
  } finally { await set(false); await owner.context.close() }
})
