import { useMemo, useRef, useState } from 'react'
import { addDays } from '../../domain/calc'
import { post } from '../../lib/api'
import { date, monthName, n, showQty, t, taka, takaRound } from '../../lib/lang'
import { printExpired } from '../../lib/print'
import { may, useSession } from '../../lib/session'
import { go } from '../../lib/route'
import { Drug, edge } from '../../ui/Drug'
import { Btn, Dialog, Empty, Field, Head, Pick, say, Show, Text, useLoad, useWork, Problem, Table, Choose } from '../../ui/kit'

export interface Near { id: number; product_id: number; name: string; strength: string | null; form: string; schedule: string | null; cold: number; company: string | null; batch_no: string; exp: string; qty: number; strip_size: number; place: 'shelf' | 'held'; value: number; days: number; remain: number; supplier_id: number | null; supplier: string | null; takes_back: boolean; return_from: string | null; return_until: string | null; alert: number | null; advice: 'claim' | 'destroy' | 'first' | null }
interface Data { today: string; by_cost: boolean; batches: Near[]; first: number[] }

/** F051. Every month is a shelf. How wide a thing lies there is the money in it, on one scale for the whole rack. */
export function ExpiryShelves() {
  const of = useLoad<Data>('stock/expiry')
  return <div className="page"><Show of={of}>{(d) => <Rack d={d} again={of.again} />}</Show></div>
}

function Rack({ d, again }: { d: Data; again: () => void }) {
  const [chosen, setChosen] = useState<Set<string>>(new Set())
  const [open, setOpen] = useState<null | 'claim' | 'destroy' | 'transfer'>(null)
  const [list, setList] = useState<'rack' | 'list'>('rack')
  const board = useRef<HTMLDivElement>(null)
  const key = (b: Near) => `${b.id}${b.place}`
  const bays = useMemo(() => {
    const month = d.today.slice(0, 7)
    const out = [{ id: 'past', name: t('মেয়াদ শেষ', 'Expired'), items: d.batches.filter((b) => b.exp < d.today || b.place === 'held') }]
    let at = month
    for (let i = 0; i < 12; i++) {
      const m = at
      out.push({ id: m, name: i === 0 ? t('এ মাস', 'This month') : i === 1 ? t('আগামী মাস', 'Next month') : monthName(m), items: d.batches.filter((b) => b.exp >= d.today && b.place !== 'held' && b.exp.slice(0, 7) === m) })
      at = addDays(`${m}-28`, 5).slice(0, 7)
    }
    for (const b of out) b.items.sort((a, z) => z.value - a.value)
    return out
  }, [d])
  if (!d.batches.length) return <><Head title={t('মেয়াদের তাক', 'Expiry shelves')} /><Empty title={t('আগামী ১২ মাসে কোনো মেয়াদ শেষ হচ্ছে না', 'Nothing expires in the next 12 months')}><p>{t('মাল তুললে যার মেয়াদ কাছে, তা মাস অনুযায়ী এখানে সাজানো থাকবে।', 'When you take in stock, what expires soon is laid out here by month.')}</p><Btn onClick={() => go('stock/list')}>{t('মজুদ দেখুন', 'See the stock')}</Btn></Empty></>
  // One taka is equally wide on every shelf; the fullest shelf fills about two rows.
  const most = Math.max(...bays.map((b) => b.items.reduce((s, x) => s + x.value, 0)), 1)
  /** The width is the money in it. A bay with room to spare still gives the smallest one enough for its name. */
  const width = (v: number, together: number) => Math.max(together > 16 ? 12 : 60, (v / most) * 540)
  const picked = d.batches.filter((b) => chosen.has(key(b)))
  const toggle = (b: Near, only = false) => setChosen((old) => { const next = new Set(only ? [] : old); if (!next.delete(key(b))) next.add(key(b)); return next })
  const total = d.batches.reduce((s, b) => s + b.value, 0)
  const lost = d.batches.reduce((s, b) => s + (b.qty ? Math.round((b.value * b.remain) / b.qty) : 0), 0)
  const move = (e: React.KeyboardEvent) => {
    const boxes = [...board.current!.querySelectorAll<HTMLElement>('.box')]
    const i = boxes.indexOf(document.activeElement as HTMLElement)
    if (i < 0) return
    const bay = boxes[i].closest('.bay')!
    let next: HTMLElement | undefined
    if (e.key === 'ArrowRight') next = boxes[i + 1]
    if (e.key === 'ArrowLeft') next = boxes[i - 1]
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { let b: Element | null = bay; do { b = e.key === 'ArrowDown' ? b.nextElementSibling : b.previousElementSibling } while (b && !b.querySelector('.box')); next = b?.querySelector<HTMLElement>('.box') ?? undefined }
    if (next) { e.preventDefault(); next.focus() }
  }
  return (
    <>
      <Head title={t('মেয়াদের তাক', 'Expiry shelves')} note={t(`১২ মাসে ${takaRound(total)} টাকার ওষুধের মেয়াদ শেষ হবে। এভাবে চললে ${takaRound(lost)} টাকার বিক্রি হবে না।`.replaceAll(' টাকার', '-র'), `${takaRound(total)} expires within 12 months. At this speed ${takaRound(lost)} will not be sold.`)}>
        <Pick label={t('দেখা', 'View')} value={list} onChange={setList} of={[['rack', t('তাক', 'Shelves')], ['list', t('তালিকা', 'List')]]} />
      </Head>
      {list === 'rack' ? (
        <div className="rack" ref={board} onKeyDown={move}>
          {bays.map((bay, i) => {
            const sum = bay.items.reduce((s, b) => s + b.value, 0)
            return (
              <section key={bay.id} className={`bay ${i === 0 ? 'past' : i <= 2 ? 'near' : ''} ${bay.items.length ? '' : 'empty'}`} aria-label={bay.name}>
                <div className="bay-items">
                  {bay.items.map((b) => { const w = width(b.value, bay.items.length); return (
                    <button key={key(b)} className={`box ${w < 60 ? 'tiny' : ''} ${edge(b)}`} style={{ width: w }} aria-pressed={chosen.has(key(b))} title={`${b.name} ${b.strength ?? ''}, ${b.batch_no}, ${date(b.exp)}, ${showQty(b.qty, b.strip_size, b.form)}, ${taka(b.value)}`} aria-label={`${b.name} ${b.strength ?? ''}, ${date(b.exp)}, ${showQty(b.qty, b.strip_size, b.form)}, ${taka(b.value)}`} onClick={() => toggle(b)}>
                      {w >= 60 && <><span className="drug">{b.name} <b>{b.strength}</b></span><span className="nowrap">{w > 90 ? `${showQty(b.qty, b.strip_size, b.form)}, ` : ''}{takaRound(b.value)}</span></>}
                    </button>) })}
                </div>
                <div className="board"><b>{bay.name}</b><span className="num small">{bay.items.length ? <>{t(`${n(bay.items.length)}টি ব্যাচ`, `${bay.items.length} batches`)}, <b>{takaRound(sum)}</b></> : <span className="soft">{t('খালি', 'empty')}</span>}</span></div>
              </section>
            )
          })}
        </div>
      ) : <NearList rows={d.batches} first={d.first} chosen={chosen} toggle={toggle} k={key} />}
      <Foot picked={picked} d={d} onClear={() => setChosen(new Set())} onOpen={setOpen} again={() => { setChosen(new Set()); again() }} />
      {open === 'claim' && <ClaimDialog rows={picked} onClose={() => setOpen(null)} onDone={() => { setOpen(null); setChosen(new Set()); again() }} />}
      {open === 'destroy' && <DestroyDialog rows={picked} onClose={() => setOpen(null)} onDone={() => { setOpen(null); setChosen(new Set()); again() }} />}
      {open === 'transfer' && <SendDialog rows={picked} onClose={() => setOpen(null)} onDone={() => { setOpen(null); setChosen(new Set()); again() }} />}
    </>
  )
}

const ADVICE = () => ({ claim: t('কোম্পানিতে ফেরত', 'Back to the company'), destroy: t('ধ্বংসের তালিকা', 'Destroy'), first: t('আগে বিক্রি', 'Sell first') })

function NearList({ rows, first, chosen, toggle, k }: { rows: Near[]; first: number[]; chosen: Set<string>; toggle: (b: Near) => void; k: (b: Near) => string }) {
  return (
    <Table head={['', t('ওষুধ', 'Medicine'), t('ব্যাচ', 'Batch'), t('মেয়াদ', 'Expiry'), { n: t('আছে', 'In stock') }, { n: t('থেকে যাবে', 'Will be left') }, { n: t('টাকা', 'Money') }, t('ফেরত নেয়', 'Taken back'), t('পরামর্শ', 'Advice')]}>
      {rows.map((b) => (
        <tr key={k(b)} aria-selected={chosen.has(k(b))} onClick={() => toggle(b)} className="go">
          <td className={`mark ${edge(b)}`}><input type="checkbox" checked={chosen.has(k(b))} onChange={() => toggle(b)} onClick={(e) => e.stopPropagation()} aria-label={b.name} /></td>
          <td><Drug p={b} /></td><td className="drug">{b.batch_no}</td><td className="nowrap">{b.days < 0 ? <span className="tag void">{date(b.exp)}</span> : <span className={b.alert ? 'amber' : ''}>{date(b.exp)}</span>}</td><td className="num">{showQty(b.qty, b.strip_size, b.form)}</td>
          <td className="num">{b.remain ? <span className="amber">{t(`${showQty(b.remain, b.strip_size, b.form)}`, showQty(b.remain, b.strip_size, b.form))}</span> : t('থাকবে না', 'none')}</td><td className="num">{taka(b.value)}</td>
          <td className="small">{b.supplier ? <>{b.supplier}<br /><span className="soft">{date(b.return_from)} – {date(b.return_until)}</span></> : <span className="soft">{t('কোম্পানি লেখা নেই', 'no supplier')}</span>}</td>
          <td className="small">{first.includes(b.id) ? t('আগে বিক্রির তালিকায়', 'on the sell-first list') : b.advice ? ADVICE()[b.advice] : ''}</td>
        </tr>
      ))}
    </Table>
  )
}

function Foot({ picked, d, onClear, onOpen, again }: { picked: Near[]; d: Data; onClear: () => void; onOpen: (w: 'claim' | 'destroy' | 'transfer') => void; again: () => void }) {
  if (!picked.length) return <p className="small soft" style={{ marginTop: 10 }}>{d.by_cost ? t('জিনিসের চওড়া তাতে আটকে থাকা কেনা দামের সমান। বেছে নিতে চাপুন; কীবোর্ডে তীর চিহ্ন ও Space।', 'The width is the money in it, at cost. Press to choose; on the keyboard, arrows and Space.') : t('জিনিসের চওড়া MRP অনুযায়ী টাকার সমান। বেছে নিতে চাপুন; কীবোর্ডে তীর চিহ্ন ও Space।', 'The width is the money in it, at MRP. Press to choose; on the keyboard, arrows and Space.')}</p>
  const sum = picked.reduce((s, b) => s + b.value, 0)
  const remain = picked.reduce((s, b) => s + b.remain, 0)
  const one = picked.length === 1 ? picked[0] : null
  const live = picked.filter((b) => b.days >= 0 && b.place === 'shelf')
  return (
    <div className="sheet pad" style={{ position: 'sticky', bottom: 0, marginTop: 14, borderColor: 'var(--line-strong)' }} role="region" aria-label={t('বেছে নেওয়া ব্যাচ', 'Chosen batches')}>
      <div className="row wrap">
        <div className="grow">
          {one ? <><Drug p={one} /> <span className="drug soft">{one.batch_no}</span>, {t('মেয়াদ', 'expires')} {date(one.exp)}, {showQty(one.qty, one.strip_size, one.form)}, <b>{taka(one.value)}</b></> : <><b>{t(`${n(picked.length)}টি ব্যাচ`, `${picked.length} batches`)}</b>, {taka(sum)}</>}
          <div className="small soft">{one ? (one.days < 0 ? t('মেয়াদ শেষ, বিক্রি বন্ধ আছে।', 'Expired, may not be sold.') : one.remain ? t(`এই গতিতে বিক্রি হলে ${showQty(one.remain, one.strip_size, one.form)} থেকে যাবে।`, `At this speed ${showQty(one.remain, one.strip_size, one.form)} will be left.`) : t('এই গতিতে মেয়াদের আগেই বিক্রি হয়ে যাবে।', 'At this speed it is sold in time.')) : remain ? t('এর একটি অংশ বিক্রি হবে না।', 'Part of this will not be sold.') : ''}{one?.supplier && ` ${one.supplier}: ${one.takes_back ? t(`${date(one.return_until)} পর্যন্ত ফেরত নেয়।`, `takes it back until ${date(one.return_until)}.`) : t(`ফেরত নেয় ${date(one.return_from)} থেকে ${date(one.return_until)}।`, `takes it back from ${date(one.return_from)} to ${date(one.return_until)}.`)}`}</div>
        </div>
        {may('stock') && <><Btn main onClick={() => onOpen('claim')}>{t('কোম্পানিতে ফেরত', 'Back to the company')}</Btn>
          {live.length > 0 && <Btn onClick={async () => { await post('stock/first', { batches: live.map((b) => b.id), on: !live.every((b) => d.first.includes(b.id)) }); say(t('আগে বিক্রির তালিকা বদলানো হলো।', 'The sell-first list is changed.')); again() }}>{live.every((b) => d.first.includes(b.id)) ? t('আগে বিক্রি থেকে সরান', 'Not first any more') : t('আগে বিক্রি', 'Sell first')}</Btn>}
          {live.length > 0 && useSession.getState().me!.branches.length > 1 && <Btn onClick={() => onOpen('transfer')}>{t('শাখায় পাঠান', 'Send to a branch')}</Btn>}
          <Btn onClick={() => onOpen('destroy')}>{t('ধ্বংস', 'Destroy')}</Btn></>}
        {picked.some((b) => b.days < 0) && <Btn onClick={() => printExpired(picked.filter((b) => b.days < 0).map((b) => ({ name: `${b.name} ${b.strength ?? ''}`, batch: b.batch_no, exp: b.exp, qty: showQty(b.qty, b.strip_size, b.form) })))}>{t('লেবেল', 'Labels')}</Btn>}
        <Btn bare onClick={onClear}>{t('বাছাই মুছুন', 'Clear')}</Btn>
      </div>
    </div>
  )
}

/** F054: one claim for each company, since each takes back its own. */
export function ClaimDialog({ rows, onClose, onDone }: { rows: Near[]; onClose: () => void; onDone: () => void }) {
  const suppliers = useLoad<{ suppliers: { id: number; name: string }[] }>('suppliers')
  const [to, setTo] = useState<number>(rows.find((r) => r.supplier_id)?.supplier_id ?? 0)
  const work = useWork()
  const lines = rows.map((r) => ({ batch_id: r.id, qty: r.qty, place: r.place }))
  return (
    <Dialog title={t('কোম্পানিতে ফেরতের দাবি', 'A claim at the company')} onClose={onClose} onSubmit={() => work.run(async () => { await post('claims', { supplier_id: to || null, lines }); say(t('দাবির তালিকায় রাখা হলো, মাল তাক থেকে আলাদা।', 'It is on the claim list, and the goods are off the shelf.'), { does: t('দেখুন', 'See'), do: () => go('stock/claims') }); onDone() })} foot={<Btn main type="submit" disabled={work.busy}>{t('দাবি তৈরি করুন', 'Make the claim')}</Btn>}>
      <Show of={suppliers} rows={2}>{(d) => <Field label={t('কোন কোম্পানি বা ডিপো', 'Which company or depot')} hint={t('প্রতি ব্যাচ নিজের কোম্পানিতে যাবে; যার কোম্পানি লেখা নেই, সেটি এখানে।', 'Each batch goes to its own company; those without one go here.')}><Choose value={to} onChange={setTo} of={[[0, t('ব্যাচে যেমন লেখা', 'As on the batch')], ...d.suppliers.map((s) => [s.id, s.name] as [number, string])]} /></Field>}</Show>
      {rows.map((r) => <div key={`${r.id}${r.place}`} className="row"><span className="grow"><Drug p={r} /> <span className="small drug soft">{r.batch_no}</span></span><span className="small">{showQty(r.qty, r.strip_size, r.form)}</span><span className="num">{taka(r.value)}</span></div>)}
      {rows.some((r) => !r.takes_back) && <p className="amber small">{t('কয়েকটির ফেরত নেওয়ার সময় এখন নয়, কোম্পানি নাও নিতে পারে।', 'Some are outside the time the company takes them back; it may refuse.')}</p>}
      <Problem error={work.error} />
    </Dialog>
  )
}

export function DestroyDialog({ rows, onClose, onDone }: { rows: Near[]; onClose: () => void; onDone: () => void }) {
  const [method, setMethod] = useState('')
  const [witness, setWitness] = useState('')
  const [photo, setPhoto] = useState<File | null>(null)
  const work = useWork()
  return (
    <Dialog title={t('ধ্বংসের রেকর্ড', 'A record of destruction')} onClose={onClose} onSubmit={() => work.run(async () => {
      const a = await post('destructions', { method, witness, lines: rows.map((r) => ({ batch_id: r.id, qty: r.qty, place: r.place })) })
      if (photo && a.id) { const f = new FormData(); f.set('file', photo); await post(`files/destruction/${a.id}`, f) }
      say(a.waiting ? t('মালিকের অনুমতির জন্য পাঠানো হলো।', 'Sent to the owner for approval.') : t('ধ্বংসের রেকর্ড রাখা হলো।', 'The destruction is on record.'))
      onDone()
    })} foot={<Btn stop type="submit" disabled={work.busy || !method.trim() || !witness.trim()}>{t('ধ্বংস হয়েছে, লিখুন', 'Destroyed, write it down')}</Btn>}>
      <p>{t(`${n(rows.length)}টি ব্যাচ মজুদ থেকে বাদ যাবে।`, `${rows.length} batches leave the stock.`)} <b>{taka(rows.reduce((s, r) => s + r.value, 0))}</b></p>
      <Field label={t('কীভাবে ধ্বংস করা হলো', 'How it was destroyed')}><Text value={method} onChange={setMethod} maxLength={200} /></Field>
      <Field label={t('সাক্ষীর নাম', 'Witness')}><Text value={witness} onChange={setWitness} maxLength={200} /></Field>
      <Field label={t('ছবি (ঐচ্ছিক)', 'Picture (optional)')}><input className="input" type="file" accept="image/*,application/pdf" capture="environment" onChange={(e) => setPhoto(e.target.files?.[0] ?? null)} /></Field>
      <Problem error={work.error} />
    </Dialog>
  )
}

export function SendDialog({ rows, onClose, onDone }: { rows: Near[]; onClose: () => void; onDone: () => void }) {
  const me = useSession.getState().me!
  const others = me.branches.filter((b) => b.id !== me.branch.id)
  const [to, setTo] = useState(others[0]?.id ?? 0)
  const work = useWork()
  return (
    <Dialog title={t('অন্য শাখায় পাঠান', 'Send to another branch')} onClose={onClose} onSubmit={() => work.run(async () => { await post('transfers', { to_branch: to, send: true, lines: rows.map((r) => ({ product_id: r.product_id, batch_id: r.id, qty: r.qty })) }); say(t('পাঠানো হলো। ওই শাখা বুঝে নিলে তাদের মজুদে উঠবে।', 'It is on the way. It joins their stock when they take it in.')); onDone() })} foot={<Btn main type="submit" disabled={work.busy || !to}>{t('পাঠান', 'Send')}</Btn>}>
      <Field label={t('কোন শাখা', 'Which branch')}><Choose value={to} onChange={setTo} of={others.map((b) => [b.id, b.name])} /></Field>
      {rows.map((r) => <div key={r.id} className="row"><span className="grow"><Drug p={r} /></span><span>{showQty(r.qty, r.strip_size, r.form)}</span></div>)}
      <Problem error={work.error} />
    </Dialog>
  )
}
