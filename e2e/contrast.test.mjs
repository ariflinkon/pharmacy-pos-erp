import assert from 'node:assert/strict'
import { after, test } from 'node:test'
import { go, open, quit } from './open.mjs'
import { ADMIN, PAGES, weak } from './pages.mjs'

after(quit)
for (const theme of ['light', 'dark']) {
  test(`33: all text can be read, nothing runs out of the page, no errors (${theme})`, async () => {
    const bad = []
    for (const [role, pages] of [['owner', PAGES], ['admin', ADMIN]]) {
      const { page, context } = await open({ shop: 1, role, theme })
      for (const path of pages) {
        await go(page, path)
        for (const x of await page.evaluate(weak)) bad.push(`${path}: ${x}`)
        if (await page.evaluate(() => document.documentElement.scrollWidth > innerWidth)) bad.push(`${path}: wider than the page`)
        for (const x of page.problems.splice(0)) bad.push(`${path}: ${x}`)
      }
      await context.close()
    }
    assert.deepEqual(bad, [])
  })
}
test('33: phones too, 360 wide', async () => {
  const bad = []
  const { page, context } = await open({ shop: 1, role: 'owner', width: 360, height: 740 })
  for (const path of PAGES) {
    await go(page, path)
    if (await page.evaluate(() => document.documentElement.scrollWidth > innerWidth)) bad.push(`${path}: wider than the page`)
    for (const x of page.problems.splice(0)) bad.push(`${path}: ${x}`)
  }
  await context.close()
  assert.deepEqual(bad, [])
})
