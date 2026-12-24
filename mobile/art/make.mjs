// Every size of the icon from mark.svg: node art/make.mjs   (needs Playwright's Chromium)
import { readFileSync, writeFileSync } from 'node:fs'
import { createRequire } from 'node:module'
const { chromium } = createRequire(import.meta.url)('playwright')
const mark = readFileSync(new URL('mark.svg', import.meta.url), 'utf8')
const res = (s) => new URL(`../android/app/src/main/res/${s}`, import.meta.url)
const ios = (s) => new URL(`../ios/App/App/Assets.xcassets/${s}`, import.meta.url)
const browser = await chromium.launch()
const page = await browser.newPage()
/** ground: '' = see-through, shape: radius in percent, zoom: 1 = with the border an Android mask cuts away */
async function draw(to, size, { ground = '', radius = 0, zoom = 1, inner = 1 }) {
  await page.setViewportSize({ width: size, height: size })
  await page.setContent(`<style>*{margin:0}body{width:${size}px;height:${size}px;overflow:hidden;background:transparent}i{position:absolute;inset:${(1 - inner) * 50}%;overflow:hidden;background:${ground || 'transparent'};border-radius:${radius}%}svg{position:absolute;inset:0;width:100%;height:100%;transform:scale(${zoom})}</style><i>${mark}</i>`)
  writeFileSync(to, await page.screenshot({ omitBackground: true }))
}
for (const [name, k] of [['mdpi', 1], ['hdpi', 1.5], ['xhdpi', 2], ['xxhdpi', 3], ['xxxhdpi', 4]]) {
  await draw(res(`mipmap-${name}/ic_launcher_foreground.png`), 108 * k, {})
  await draw(res(`mipmap-${name}/ic_launcher.png`), 48 * k, { ground: '#007A5E', radius: 12, zoom: 1.35, inner: 0.92 })
  await draw(res(`mipmap-${name}/ic_launcher_round.png`), 48 * k, { ground: '#007A5E', radius: 50, zoom: 1.25, inner: 0.92 })
}
await draw(ios('AppIcon.appiconset/AppIcon-512@2x.png'), 1024, { ground: '#007A5E', zoom: 1.35 })
for (const end of ['', '-1', '-2']) await draw(ios(`Splash.imageset/splash-2732x2732${end}.png`), 2732, { ground: '#EEF2F1', zoom: 0 })
await browser.close()
