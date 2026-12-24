import { useEffect, useState } from 'react'
import * as bills from '../../lib/bills'
import { showQty, t, taka } from '../../lib/lang'
import { qrSvg } from '../../lib/print'
import { setting, useSession } from '../../lib/session'

export interface Shown { shop: string; lines: { name: string; strength: string | null; qty: string; amount: number }[]; total: number; off: number; paid?: { back: number }; pay?: string }
const NAME = 'ph.customer'

/** What the customer may see goes to the second window of the same computer. Nothing travels over the net, so it works offline too. */
export function useCustomerScreen(view: bills.BillView, paid?: { total: number; back: number } | null) {
  const on = !!setting('customer_screen')
  const text = !on ? '' : JSON.stringify(paid
    ? { shop: useSession.getState().me!.shop.name, lines: [], total: paid.total, off: 0, paid: { back: paid.back } }
    : { shop: useSession.getState().me!.shop.name, total: view.sums.total, off: view.sums.lineDiscount + view.sums.billDiscount, pay: setting('pay_number') || undefined, lines: view.lines.map((l) => ({ name: l.product.name, strength: l.product.strength, qty: showQty(l.line.qty, l.product.strip_size, l.product.form), amount: l.total })) } satisfies Shown)
  useEffect(() => {
    if (!on) return
    const line = new BroadcastChannel(NAME)
    line.postMessage(text)
    line.onmessage = (e) => { if (e.data === 'hello') line.postMessage(text) }
    return () => line.close()
  }, [on, text])
}

/** F031: lines, total and the number to pay to, in letters that can be read from across the counter. */
export function CustomerScreen() {
  const [s, setS] = useState<Shown | null>(null)
  useEffect(() => { const line = new BroadcastChannel(NAME); line.onmessage = (e) => { if (e.data !== 'hello') setS(JSON.parse(e.data)) }; line.postMessage('hello'); return () => line.close() }, [])
  return (
    <main className="facing">
      <h1>{s?.shop}</h1>
      {!s || (!s.lines.length && !s.paid) ? <p className="soft hello">{t('স্বাগতম', 'Welcome')}</p> : s.paid ? <div className="end"><p>{t('ধন্যবাদ', 'Thank you')}</p>{s.paid.back > 0 && <><p className="soft">{t('ফেরত পাবেন', 'You get back')}</p><b>{taka(s.paid.back)}</b></>}</div>
        : <><ul>{s.lines.map((l, i) => <li key={i}><span><span className="drug">{l.name}</span> <span className="strength">{l.strength}</span></span><span className="soft">{l.qty}</span><span className="num">{taka(l.amount)}</span></li>)}</ul>
          <div className="row foot">{s.pay && <div className="row"><span dangerouslySetInnerHTML={{ __html: qrSvg(s.pay, 120) }} /><span className="soft">{t('বিকাশ বা নগদে দিতে', 'To pay by phone')}<br /><b className="drug">{s.pay}</b></span></div>}<div className="end num">{s.off > 0 && <p className="soft">{t('ছাড়', 'Discount')} {taka(s.off)}</p>}<b>{taka(s.total)}</b></div></div></>}
    </main>
  )
}
