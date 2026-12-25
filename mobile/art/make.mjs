// Every size of the icon: node art/make.mjs   (needs Playwright's Chromium)
// With BRAND_FROM=https://…/pharmacy the name, colour and icon are those that the super admin has saved there. Without it: mark.svg.
import { readFileSync, writeFileSync } from 'node:fs'
import { createRequire } from 'node:module'
const { chromium } = createRequire(import.meta.url)('playwright')
let mark = readFileSync(new URL('mark.svg', import.meta.url), 'utf8')
let colour = '#007A5E'
let own = false
if (process.env.BRAND_FROM) {
  const answer = await fetch(`${process.env.BRAND_FROM.replace(/\/$/, '')}/api/v1/boot`, { headers: { Accept: 'application/json' } })
  if (!answer.ok) throw new Error(`The brand did not come: HTTP ${answer.status}`)
  const { brand } = await answer.json()
  if (!/^#[0-9a-f]{6}$/i.test(brand.colour)) throw new Error('The brand has no colour')
  colour = brand.colour
  const picture = brand.pictures.icon ?? brand.pictures.app
  if (picture) {
    const file = await fetch(picture)
    if (!file.ok) throw new Error(`The icon did not come: HTTP ${file.status}`)
    const kind = picture.endsWith('.png') ? 'image/png' : 'image/svg+xml'
    mark = `<img src="data:${kind};base64,${Buffer.from(await file.arrayBuffer()).toString('base64')}">`
    own = true
  }
  const change = (path, swaps) => { const at = new URL(path, import.meta.url); let text = readFileSync(at, 'utf8'); for (const [find, put] of swaps) text = text.replace(find, () => put); writeFileSync(at, text) }
  const name = brand.name.replace(/[<>&"'\\]/g, '').trim()
  const values = '../android/app/src/main/res/values/'
  change(values + 'strings.xml', ['app_name', 'title_activity_main'].map((k) => [new RegExp(`<string name="${k}">.*?</string>`), `<string name="${k}">${name}</string>`]))
  change(values + 'colors.xml', ['colorPrimary', 'colorAccent'].map((k) => [new RegExp(`<color name="${k}">.*?</color>`), `<color name="${k}">${colour}</color>`]))
  change(values + 'ic_launcher_background.xml', [[/#[0-9a-f]{6}/i, own ? '#FFFFFF' : colour]])
  change('../capacitor.config.json', [[/"appName": ".*?"/, `"appName": "${name}"`]])
  change('../ios/App/App/Info.plist', [[/(?<=<key>CFBundleDisplayName<\/key>\s*<string>).*?(?=<\/string>)/, name]])
}
const res = (s) => new URL(`../android/app/src/main/res/${s}`, import.meta.url)
const ios = (s) => new URL(`../ios/App/App/Assets.xcassets/${s}`, import.meta.url)
const browser = await chromium.launch()
const page = await browser.newPage()
/** ground: '' = see-through, shape: radius in percent, zoom: 1 = with the border an Android mask cuts away */
async function draw(to, size, { ground = '', radius = 0, zoom = 1, inner = 1 }) {
  await page.setViewportSize({ width: size, height: size })
  await page.setContent(`<style>*{margin:0}body{width:${size}px;height:${size}px;overflow:hidden;background:transparent}i{position:absolute;inset:${(1 - inner) * 50}%;overflow:hidden;background:${ground || 'transparent'};border-radius:${radius}%}svg{position:absolute;inset:0;width:100%;height:100%;transform:scale(${zoom})}img{position:absolute;inset:0;width:100%;height:100%;object-fit:contain;transform:scale(${own && zoom ? Math.min(1, zoom * (zoom === 1 ? 0.6 : 1)) : zoom})}</style><i>${mark}</i>`)
  await page.evaluate(() => Promise.all([...document.images].map((i) => i.decode())))
  writeFileSync(to, await page.screenshot({ omitBackground: true }))
}
for (const [name, k] of [['mdpi', 1], ['hdpi', 1.5], ['xhdpi', 2], ['xxhdpi', 3], ['xxxhdpi', 4]]) {
  await draw(res(`mipmap-${name}/ic_launcher_foreground.png`), 108 * k, {})
  await draw(res(`mipmap-${name}/ic_launcher.png`), 48 * k, { ground: own ? '#FFFFFF' : colour, radius: 12, zoom: 1.35, inner: 0.92 })
  await draw(res(`mipmap-${name}/ic_launcher_round.png`), 48 * k, { ground: own ? '#FFFFFF' : colour, radius: 50, zoom: 1.25, inner: 0.92 })
}
await draw(ios('AppIcon.appiconset/AppIcon-512@2x.png'), 1024, { ground: own ? '#FFFFFF' : colour, zoom: 1.35 })
for (const end of ['', '-1', '-2']) await draw(ios(`Splash.imageset/splash-2732x2732${end}.png`), 2732, { ground: '#EEF2F1', zoom: 0 })
await browser.close()
