import { useState } from 'react'
import { post } from '../../lib/api'
import { date, mmyy, n, showQty, t, taka, time } from '../../lib/lang'
import { esc, paper, printHtml } from '../../lib/print'
import { may } from '../../lib/session'
import { go } from '../../lib/route'
import type { Product } from '../../lib/types'
import { Drug } from '../../ui/Drug'
import { ask, Btn, Choose, Dialog, Empty, Field, Go, Head, Money, Percent, Pick, Problem, say, Show, Table, Text, useLoad, useWork, Whole } from '../../ui/kit'
import { Files, FindProduct, FromAccount, type Kept } from '../../ui/more'

interface Claim { id: number; no: string; state: string; supplier: string; amount?: number; due?: number; received?: number; loss?: number; created_at: string; updated_at: string }
interface Full extends Claim { next: string[]; note: string | null; taken_by: string | null; files: Kept[]; lines: { id: number; name: string; strength: string | null; form: string; strip_size: number; batch_no: string; exp: string | null; qty: number; value?: number }[] }
const STEPS = ['list', 'sent', 'taken', 'granted', 'settled'] as const
const step = (x: string) => ({ list: t('তালিকায়', 'Listed'), sent: t('কোম্পানিকে জানানো', 'Company told'), taken: t('মাল নিয়ে গেছে', 'Goods taken'), granted: t('টাকা মেনেছে', 'Amount agreed'), settled: t('মিটে গেছে', 'Settled'), refused: t('নেয়নি', 'Refused'), void: t('বাতিল', 'Cancelled') })[x] ?? x

/** F055: from the shelf to the money, so nothing is forgotten halfway. */
export function Claims() {
  const [tab, setTab] = useState<'claims' | 'destroyed'>('claims')
  const of = useLoad<{ claims: Claim[] }>('claims')
  const [open, setOpen] = useState<number | null>(null)
  const live = (of.data?.claims ?? []).filter((c) => !['settled', 'refused', 'void'].includes(c.state))
  const waiting = live.reduce((s, c) => s + (c.state === 'granted' ? (c.due ?? 0) : (c.amount ?? 0)), 0)
  return (
    <div className="page">
      <Head title={t('ফেরত ও ধ্বংস', 'Claims and destruction')} note={tab === 'claims' && waiting > 0 && t(`কোম্পানির কাছে আটকে ${taka(waiting)}`, `${taka(waiting)} is with the companies`)}><Pick label={t('খাতা', 'Book')} value={tab} onChange={setTab} of={[['claims', t('কোম্পানিতে ফেরত', 'Claims')], ['destroyed', t('ধ্বংসের খাতা', 'Destroyed')]]} /></Head>
      {tab === 'destroyed' ? <Destroyed /> : <Show of={of}>{(d) => (!d.claims.length ? <Empty title={t('কোনো ফেরতের দাবি নেই', 'There are no claims')}><p>{t('মেয়াদের তাক থেকে ব্যাচ বেছে "কোম্পানিতে ফেরত" চাপলে দাবি এখানে আসবে।', 'Choose batches on the expiry shelves and press "Back to the company".')}</p><Btn main onClick={() => go('stock')}>{t('মেয়াদের তাক', 'Expiry shelves')}</Btn></Empty> : (
        <Table head={[t('দাবি', 'Claim'), t('কোম্পানি', 'Company'), t('কোথায় আছে', 'Where it stands'), ...(d.claims[0].amount !== undefined ? [{ n: t('কেনা দামে', 'At cost') }, { n: t('পাওয়ার কথা', 'Agreed') }, { n: t('পেলাম', 'Received') }, { n: t('ক্ষতি', 'Loss') }] : [])]}>
          {d.claims.map((c) => <Go key={c.id} onOpen={() => setOpen(c.id)}><td><span className="drug strong">{c.no}</span><div className="small soft">{date(c.created_at.slice(0, 10))}</div></td><td>{c.supplier}</td><td><Track state={c.state} /></td>
            {c.amount !== undefined && <><td className="num">{taka(c.amount)}</td><td className="num">{c.due ? taka(c.due) : ''}</td><td className="num">{c.received ? taka(c.received) : ''}</td><td className="num">{c.loss ? taka(c.loss) : ''}</td></>}</Go>)}
        </Table>
      ))}</Show>}
      {open && <One id={open} onClose={() => { setOpen(null); of.again() }} />}
    </div>
  )
}

function Track({ state }: { state: string }) {
  const at = STEPS.indexOf(state as (typeof STEPS)[number])
  if (at < 0) return <span className={state === 'refused' ? 'red' : 'soft'}>{step(state)}</span>
  return <span className="row" style={{ gap: 6 }}><span aria-hidden className="row" style={{ gap: 2 }}>{STEPS.map((s, i) => <i key={s} style={{ width: 16, height: 6, background: i <= at ? 'var(--ink)' : 'var(--foil)' }} />)}</span><span>{step(state)}</span></span>
}

function One({ id, onClose }: { id: number; onClose: () => void }) {
  const of = useLoad<Full>(`claims/${id}`)
  const work = useWork()
  const [by, setBy] = useState('')
  const [bp, setBp] = useState<number | null>(10000)
  const [how, setHow] = useState<'money' | 'debt' | 'goods'>('money')
  const [got, setGot] = useState<number | null>(null)
  const [account, setAccount] = useState<number | null>(null)
  const [p, setP] = useState<Product | null>(null)
  const [b, setB] = useState({ batch_no: '', exp: '', qty: null as number | null, mrp: null as number | null })
  const to = (state: string, more: object = {}) => work.run(async () => { of.set(await post(`claims/${id}`, { to: state, ...more })); say(step(state)) })
  const c = of.data
  const paperOf = (c: Full) => printHtml(`<h1 style="font-size:20px">${t('কোম্পানিতে ফেরতের তালিকা', 'Return list')} <span class="d">${esc(c.no)}</span></h1><p>${esc(c.supplier)}, ${time(c.created_at)}</p><br><table>${c.lines.map((l) => `<tr style="border-bottom:1px solid #000"><td class="d">${esc(l.name)} ${esc(l.strength)}</td><td class="d">${esc(l.batch_no)}</td><td>${mmyy(l.exp)}</td><td class="r">${showQty(l.qty, l.strip_size, l.form)}</td></tr>`).join('')}</table><br><br><p>${t('বুঝে নিলাম (নাম, স্বাক্ষর, তারিখ)', 'Received (name, signature, date)')}: ____________________________</p>`, paper(210))
  return (
    <Dialog title={c ? <><span className="drug">{c.no}</span> {c.supplier}</> : t('দাবি', 'Claim')} wide onClose={onClose} foot={c && <><Btn onClick={() => paperOf(c)}>{t('তালিকা ছাপুন', 'Print the list')}</Btn>
      {may('stock') && c.next.includes('void') && <Btn onClick={async () => { if (await ask({ title: t('দাবি বাতিল করবেন?', 'Cancel the claim?'), text: t('মাল আলাদা রাখার জায়গায় ফিরবে।', 'The goods go back to "kept apart".'), yes: t('বাতিল করুন', 'Cancel it'), stop: true })) await to('void') }}>{t('বাতিল', 'Cancel')}</Btn>}
      {may('stock') && c.next.includes('refused') && <Btn stop onClick={async () => { if (await ask({ title: t('কোম্পানি নেয়নি?', 'The company refused?'), text: c.state === 'taken' ? t('পুরো টাকা ক্ষতিতে যাবে।', 'The whole amount becomes a loss.') : t('মাল আলাদা রাখার জায়গায় ফিরবে, পরে ধ্বংস করা যাবে।', 'The goods are kept apart and may be destroyed later.'), yes: t('হ্যাঁ, নেয়নি', 'Yes, refused'), stop: true })) await to('refused') }}>{t('কোম্পানি নেয়নি', 'Refused')}</Btn>}
      {may('stock') && c.next.includes('sent') && <Btn main onClick={() => to('sent')}>{t('কোম্পানিকে জানানো হয়েছে', 'The company has been told')}</Btn>}</>}>
      <Show of={of} rows={4}>{(c) => (
        <>
          <Track state={c.state} />
          <Table head={[t('ওষুধ', 'Medicine'), t('ব্যাচ', 'Batch'), t('মেয়াদ', 'Expiry'), { n: t('পরিমাণ', 'Quantity') }, ...(c.lines[0]?.value !== undefined ? [{ n: t('কেনা দামে', 'At cost') }] : [])]}>{c.lines.map((l) => <tr key={l.id}><td><Drug p={l} /></td><td className="drug">{l.batch_no}</td><td>{mmyy(l.exp)}</td><td className="num">{showQty(l.qty, l.strip_size, l.form)}</td>{l.value !== undefined && <td className="num">{taka(l.value)}</td>}</tr>)}</Table>
          {c.taken_by && <p className="soft">{t('নিয়ে গেছেন', 'Taken by')}: {c.taken_by}</p>}
          {may('stock') && c.next.includes('taken') && <form className="row" style={{ alignItems: 'end' }} onSubmit={(e) => { e.preventDefault(); void to('taken', { taken_by: by }) }}><Field label={t('কে মাল নিয়ে গেলেন', 'Who took the goods')}><Text value={by} onChange={setBy} /></Field><Btn main type="submit" disabled={!by.trim() || work.busy}>{t('মাল দিয়ে দেওয়া হলো', 'The goods are handed over')}</Btn></form>}
          {(may('approve') || may('books')) && c.next.includes('granted') && <form className="row" style={{ alignItems: 'end' }} onSubmit={(e) => { e.preventDefault(); void to('granted', { bp: bp ?? 0 }) }}><Field label={t('কোম্পানি কত শতাংশ দেবে', 'The company pays (%)')} hint={bp !== null && c.amount !== undefined ? taka(Math.floor((c.amount * bp) / 10000)) : undefined}><Percent value={bp} onChange={setBp} /></Field><Btn main type="submit" disabled={work.busy}>{t('মেনে নিয়েছে', 'Agreed')}</Btn></form>}
          {(may('approve') || may('books')) && c.next.includes('settled') && <form className="col" onSubmit={(e) => { e.preventDefault(); void to('settled', { how, received: got ?? c.due, money_account_id: account, batch: how === 'goods' ? { ...b, product_id: p?.id } : undefined }) }}>
            <Pick label={t('কীভাবে পেলাম', 'How it came')} value={how} onChange={setHow} of={[['money', t('টাকা', 'Money')], ['debt', t('দেনা থেকে বাদ', 'Off the debt')], ['goods', t('বদলে মাল', 'Other goods')]]} />
            <div className="fields"><Field label={t('কত পেলাম', 'How much came')}><Money value={got ?? c.due ?? null} onChange={setGot} /></Field>{how === 'money' && <FromAccount label={t('কোথায় রাখলাম', 'Where it is kept')} value={account} onChange={setAccount} />}</div>
            {how === 'goods' && <div className="fields"><Field label={t('কোন ওষুধ', 'Which medicine')}><FindProduct value={p} onPick={setP} /></Field><Field label={t('ব্যাচ', 'Batch')}><Text value={b.batch_no} onChange={(batch_no) => setB({ ...b, batch_no })} /></Field><Field label={t('মেয়াদ', 'Expiry')}><Text value={b.exp} onChange={(exp) => setB({ ...b, exp })} placeholder="06/27" /></Field><Field label={t('কয়টি (পিস)', 'Pieces')}><Whole value={b.qty} onChange={(qty) => setB({ ...b, qty })} /></Field><Field label={t('পাতার MRP', 'MRP of a strip')}><Money value={b.mrp} onChange={(mrp) => setB({ ...b, mrp })} /></Field></div>}
            <div><Btn main type="submit" disabled={work.busy || (how === 'goods' && !p)}>{t('মিটিয়ে ফেলুন', 'Settle')}</Btn></div></form>}
          <Problem error={work.error} />
          <Files subject="claim" id={c.id} files={c.files} again={of.again} label={t('কোম্পানির কাগজের ছবি', "Picture of the company's paper")} />
        </>
      )}</Show>
    </Dialog>
  )
}

/** F056 */
function Destroyed() {
  const of = useLoad<{ destructions: { id: number; day: string; method: string; witness: string; value?: number; lines: { name: string; batch: string; qty: number; strip?: number }[]; files: Kept[] }[] }>('destructions')
  return <Show of={of}>{(d) => (!d.destructions.length ? <Empty title={t('এখনো কিছু ধ্বংস করা হয়নি', 'Nothing has been destroyed yet')}><p>{t('কোম্পানি যা ফেরত নেয় না, তা সাক্ষী রেখে ধ্বংস করলে এখানে থাকবে। পরিদর্শনের ফাইলেও এটি যায়।', 'What a company does not take back is destroyed before a witness and stays here. It is in the inspection file too.')}</p></Empty> : <Table head={[t('তারিখ', 'Date'), t('কী', 'What'), t('পদ্ধতি', 'How'), t('সাক্ষী', 'Witness'), { n: t('ক্ষতি', 'Loss') }, t('ছবি', 'Pictures')]}>{d.destructions.map((x) => <tr key={x.id}><td className="nowrap">{date(x.day)}</td><td>{x.lines.map((l, i) => <div key={i}><span className="drug">{l.name}</span> <span className="small drug soft">{l.batch}</span> {t(`${n(l.qty)}টি`, `${l.qty} pc`)}</div>)}</td><td>{x.method}</td><td>{x.witness}</td><td className="num">{x.value !== undefined && taka(x.value)}</td><td><Files subject="destruction" id={x.id} files={x.files} again={of.again} /></td></tr>)}</Table>)}</Show>
}
