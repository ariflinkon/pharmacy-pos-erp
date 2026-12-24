import { useState } from 'react'
import { post } from '../../lib/api'
import { products } from '../../lib/data'
import { date, n, showQty, t, taka } from '../../lib/lang'
import { go } from '../../lib/route'
import { has, may } from '../../lib/session'
import { tell } from '../../lib/share'
import { Btn, Dialog, Empty, Head, sayError, Show, Table, useLoad } from '../../ui/kit'
import { WantDialog } from './Dialogs'

interface W { name: string; product_id: number | null; state: string; times: number; qty: number; value: number; last: string; waiting: number }
const STATE = (s: string) => ({ open: '', ordered: t('অর্ডারে আছে', 'on order'), arrived: t('এসে গেছে', 'has come') })[s] ?? ''

/** F030: what people asked for and did not get. The most asked for stands first, with the money that walked out. */
export function Wants() {
  const of = useLoad<{ wants: W[] }>('wants')
  const [who, setWho] = useState<string | null>(null)
  const [adding, setAdding] = useState(false)
  const set = (w: W, state: string) => post('wants/state', { name: w.name, state }).then(of.again, sayError)
  return (
    <div className="page">
      <Head title={t('"নেই" তালিকা', 'Asked for and not here')} note={of.data && of.data.wants.length > 0 && t(`বিক্রি হতে পারত ${taka(of.data.wants.reduce((s, w) => s + w.value, 0))}`, `could have sold ${taka(of.data.wants.reduce((s, w) => s + w.value, 0))}`)}>{may('sell') && <Btn main onClick={() => setAdding(true)}>{t('লিখে রাখুন', 'Write one down')}</Btn>}</Head>
      <Show of={of}>{(d) => (!d.wants.length ? <Empty title={t('তালিকা খালি', 'The list is empty')}><p>{t('কাউন্টারে কেউ চেয়ে না পেলে Alt+M চেপে লিখে রাখুন। কেনার সময় কাজে লাগে।', 'When somebody asks for a thing that is not here, press Alt+M at the counter. It helps when buying.')}</p></Empty>
        : <Table head={[t('কী চেয়েছেন', 'What'), { n: t('কতবার', 'Times') }, { n: t('মোট পরিমাণ', 'Quantity') }, { n: t('বিক্রি হতো', 'Worth') }, t('শেষ চাওয়া', 'Last'), '']}>{d.wants.map((w) => { const p = w.product_id ? products.get(w.product_id) : undefined; return <tr key={w.name + w.state}><td><span className="drug">{w.name}</span>{STATE(w.state) && <div className="small amber">{STATE(w.state)}</div>}</td><td className="num">{n(w.times)}</td><td className="num">{p ? showQty(w.qty, p.strip_size, p.form) : n(w.qty)}</td><td className="num">{w.value ? taka(w.value) : ''}</td><td className="small">{date(w.last)}</td>
          <td><div className="row wrap" style={{ justifyContent: 'flex-end' }}>{w.waiting > 0 && <Btn small onClick={() => setWho(w.name)}>{t(`${n(w.waiting)} জন অপেক্ষায়`, `${w.waiting} waiting`)}</Btn>}{may('stock') && w.state === 'open' && <Btn small onClick={() => set(w, 'ordered')}>{t('অর্ডার দিয়েছি', 'Ordered')}</Btn>}{may('stock') && <Btn small bare onClick={() => set(w, 'dropped')}>{t('বাদ দিন', 'Drop')}</Btn>}</div></td></tr> })}</Table>)}</Show>
      {may('buy') && of.data && of.data.wants.length > 0 && <p style={{ marginTop: 12 }}><Btn onClick={() => go('buy')}>{t('কী কিনতে হবে দেখুন', 'See what to buy')}</Btn></p>}
      {who && <People name={who} onClose={() => setWho(null)} onTold={() => post('wants/state', { name: who, state: 'told' }).then(() => { setWho(null); of.again() }, sayError)} />}
      {adding && <WantDialog name="" onClose={() => { setAdding(false); of.again() }} />}
    </div>
  )
}

function People({ name, onClose, onTold }: { name: string; onClose: () => void; onTold: () => void }) {
  const of = useLoad<{ people: { id: number; qty: number; day: string; name: string | null; phone: string | null }[] }>('wants/people', { name })
  return <Dialog title={name} onClose={onClose} foot={may('stock') && <Btn onClick={onTold}>{t('সবাইকে জানানো হয়েছে', 'Everybody was told')}</Btn>}><Show of={of} rows={2}>{(d) => <>{d.people.map((p) => <div key={p.id} className="row"><span className="grow">{p.name || t('নাম নেই', 'no name')} <span className="soft">{n(p.phone ?? '')}, {date(p.day)}</span></span>{p.phone && <a className="btn small" href={`tel:${p.phone}`}>{t('কল', 'Call')}</a>}{p.phone && has('share') && <Btn small onClick={() => tell('arrived', { phone: p.phone }).catch((e) => { sayError(e) })}>{t('বার্তা', 'Message')}</Btn>}</div>)}<p className="small soft">{t('বার্তায় ওষুধের নাম থাকে না।', 'The message does not name the medicine.')}</p></>}</Show></Dialog>
}
