// Every page a person can open, for the pictures and for the measuring of contrast.
export const PAGES = ['counter', 'counter/bills', 'counter/wants', 'counter/delivery', 'rx', 'rx/people', 'rx/refills', 'rx/registers', 'rx/inspection', 'rx/reaction', 'stock', 'stock/list', 'stock/map', 'stock/count', 'stock/claims', 'stock/transfers', 'stock/fridge', 'stock/recalls', 'stock/still',
  'buy', 'buy/orders', 'buy/take', 'buy/invoices', 'buy/suppliers', 'buy/prices', 'buy/offers', 'accounts', 'accounts/spend', 'accounts/dues', 'accounts/money', 'accounts/profit', 'accounts/books', 'accounts/wages',
  'owner', 'owner/approvals', 'owner/reports', 'owner/unusual', 'owner/staff', 'owner/feedback', 'owner/data', 'owner/settings', 'm/find', 'm/count', 'm/today', 'm/duty', 'm/help']
export const ADMIN = ['admin', 'admin/medicines', 'admin/asked', 'admin/rules', 'admin/look', 'admin/history']

/** Runs in the page: every piece of text with less contrast than WCAG AA asks for (4.5, or 3 for large letters). */
export function weak() {
  const c = document.createElement('canvas').getContext('2d', { willReadFrequently: true })
  const rgba = (css) => { c.clearRect(0, 0, 1, 1); c.fillStyle = css; c.fillRect(0, 0, 1, 1); const d = c.getImageData(0, 0, 1, 1).data; return [d[0], d[1], d[2], d[3] / 255] }
  const over = (a, b) => [0, 1, 2].map((i) => a[i] * a[3] + b[i] * (1 - a[3])).concat(1)
  const light = (x) => { const f = x.slice(0, 3).map((v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4 }); return 0.2126 * f[0] + 0.7152 * f[1] + 0.0722 * f[2] }
  const out = new Map()
  const walk = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT)
  while (walk.nextNode()) {
    const text = walk.currentNode.textContent.trim()
    const e = walk.currentNode.parentElement
    if (!text || !e || e.closest('script,style,noscript,.hide,:disabled,[aria-disabled=true]') || !e.checkVisibility({ opacityProperty: true, visibilityProperty: true })) continue
    const layers = []
    let faded = 1
    for (let p = e; p; p = p.parentElement) { const s = getComputedStyle(p); layers.push(rgba(s.backgroundColor)); faded *= Number(s.opacity) }
    if (faded < 1 && e.closest('tr[style*=opacity],section[style*=opacity]')) continue // struck out on purpose, and readable when switched on
    const ground = layers.reverse().reduce((b, a) => over(a, b), [255, 255, 255, 1])
    const s = getComputedStyle(e)
    const ink = rgba(s.color); ink[3] *= faded
    const [x, y] = [light(over(ink, ground)), light(ground)].sort((a, b) => b - a)
    const ratio = (x + 0.05) / (y + 0.05)
    const size = parseFloat(s.fontSize)
    const need = size >= 24 || (size >= 18.6 && Number(s.fontWeight) >= 700) ? 3 : 4.5
    if (ratio < need) out.set(`${e.tagName}.${e.className}`, `${ratio.toFixed(2)} ${s.color} "${text.slice(0, 30)}"`)
  }
  return [...out].map(([k, v]) => `${k} ${v}`)
}
