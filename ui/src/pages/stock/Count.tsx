import { useEffect, useRef, useState } from 'react'
import { parseQty } from '../../domain/calc'
import { readCode } from '../../domain/scan'
import { get, post } from '../../lib/api'
import { codes } from '../../lib/data'
import { mmyy, n, showQty, t, taka, time } from '../../lib/lang'
import { sound } from '../../lib/sound'
import { may } from '../../lib/session'
import { go } from '../../lib/route'
import { Camera } from '../../ui/Camera'
import { Drug, edge } from '../../ui/Drug'
import { Btn, Go, Head, Problem, say, Show, Table, Text, useLoad, useWork } from '../../ui/kit'

interface Row { id: number; kind: string; state: string; at: string; done_at: string | null; shelf_id: number | null; shelf: string | null; by: string }
export interface CountLine { batch_id: number; counted: number | null; expected?: number; difference?: number | null; value?: number; at: string | null; by: string | null; product_id: number; name: string; strength: string | null; form: string; schedule: string | null; cold: number; strip_size: number; box_size: number; batch_no: string; exp: string | null }
export interface Open { id: number; kind: string; state: string; shelf: string | null; at: string; lines: CountLine[] }
const STATE = (x: string) => ({ open: t('চলছে', 'going on'), wait: t('অনুমোদনের অপেক্ষায়', 'waits for approval'), done: t('শেষ', 'done') })[x] ?? x

/** F059. A shelf a day, while selling goes on. What the books say is not shown before the count is over. */
export function Count() {
  const of = useLoad<{ counts: Row[]; shelves: { id: number; name: string; kind: string; last: string | null }[] }>('counts')
  const [open, setOpen] = useState<Open | null>(null)
  const start = async (what: object) => setOpen(await post('counts', what))
  if (open) return <Sheet c={open} onBack={() => { setOpen(null); of.again() }} />
  return (
    <div className="page">
      <Head title={t('গণনা', 'Count')} note={t('প্রতিদিন একটি তাক গুনলে দোকান বন্ধ করতে হয় না।', 'One shelf a day, and the shop never has to close for it.')}>{may('stock') && <Btn onClick={() => start({ kind: 'controlled' })}>{t('নিয়ন্ত্রিত ওষুধ গুনুন', 'Count controlled medicine')}</Btn>}</Head>
      <Show of={of}>{(d) => (
        <div className="half">
          <section><h2 style={{ marginBottom: 8 }}>{t('পরের তাক', 'Next shelf')}</h2>
            {d.shelves.length ? <div className="sheet">{d.shelves.slice(0, 10).map((s, i) => <div key={s.id} className="row pad" style={{ borderBottom: '1px solid var(--line)' }}><span className="grow"><b>{s.name}</b><div className="small soft">{s.last ? t(`শেষ গোনা ${time(s.last)}`, `Last counted ${time(s.last)}`) : t('কখনো গোনা হয়নি', 'Never counted')}</div></span><Btn main={i === 0} onClick={() => start({ shelf: s.id })}>{t('গুনুন', 'Count')}</Btn></div>)}</div>
              : <p className="soft">{t('আগে তাকের মানচিত্রে তাক বসান।', 'First draw the shelves.')} <Btn small onClick={() => go('stock/map')}>{t('মানচিত্র', 'Shelf map')}</Btn></p>}</section>
          <section><h2 style={{ marginBottom: 8 }}>{t('আগের গণনা', 'Earlier counts')}</h2>
            {d.counts.length ? <Table head={[t('তাক', 'Shelf'), t('কে', 'Who'), t('অবস্থা', 'State')]}>{d.counts.map((c) => <Go key={c.id} onOpen={async () => setOpen(await get(`counts/${c.id}`))}><td>{c.kind === 'controlled' ? t('নিয়ন্ত্রিত ওষুধ', 'Controlled medicine') : (c.shelf ?? t('বাছাই করা ওষুধ', 'Chosen medicines'))}<div className="small soft">{time(c.at)}</div></td><td>{c.by}</td><td className={c.state === 'done' ? 'soft' : 'amber'}>{STATE(c.state)}</td></Go>)}</Table> : <p className="soft">{t('এখনো কোনো গণনা হয়নি।', 'No count yet.')}</p>}</section>
        </div>
      )}</Show>
    </div>
  )
}

export function Sheet({ c: first, onBack }: { c: Open; onBack: () => void }) {
  const [c, setC] = useState(first)
  const [typed, setTyped] = useState<Record<number, string>>({})
  const [scan, setScan] = useState('')
  const [lit, setLit] = useState<number | null>(null)
  const work = useWork()
  const body = useRef<HTMLDivElement>(null)
  const live = c.state === 'open'
  const left = c.lines.filter((l) => l.counted === null).length
  const refresh = async () => setC(await get(`counts/${c.id}`))
  const put = async (l: CountLine, text: string) => {
    if (text.trim() === '') return
    const qty = /^[0০]+$/.test(text.trim()) ? 0 : parseQty(text, l.strip_size, l.box_size)?.qty
    if (qty === undefined) return
    if (qty === l.counted) return
    await work.run(async () => { await post(`counts/${c.id}`, { batch_id: l.batch_id, counted: qty }); setC((o) => ({ ...o, lines: o.lines.map((x) => (x.batch_id === l.batch_id ? { ...x, counted: qty } : x)) })) })
  }
  const [camera, setCamera] = useState(false)
  const read = (raw = scan) => {
    const s = readCode(raw)
    setCamera(false)
    const product = codes.get(s.code) ?? codes.get(s.gtin ?? '')
    const line = c.lines.find((l) => l.product_id === product && (!s.batch || l.batch_no === s.batch))
    setScan('')
    if (!line) { sound('bad'); return say(t('এই প্যাকেট এই তাকের তালিকায় নেই।', 'This pack is not on the list of this shelf.'), { stop: true }) }
    sound('ok')
    setLit(line.batch_id)
    body.current?.querySelector<HTMLInputElement>(`[data-b="${line.batch_id}"]`)?.focus()
  }
  useEffect(() => { if (live) body.current?.querySelector<HTMLInputElement>('input[data-b]')?.focus() }, [])
  return (
    <div className="page">
      <Head title={c.kind === 'controlled' ? t('নিয়ন্ত্রিত ওষুধের গণনা', 'Count of controlled medicine') : (c.shelf ?? t('গণনা', 'Count'))} note={live ? t(`${n(left)}টি ব্যাচ বাকি`, `${left} batches left`) : STATE(c.state)}>
        {live && <Btn onClick={() => setCamera(true)}>{t('ক্যামেরা', 'Camera')}</Btn>}{camera && <Camera onRead={read} onClose={() => setCamera(false)} />}{live && <form onSubmit={(e) => { e.preventDefault(); read() }} style={{ width: 200 }}><Text value={scan} onChange={setScan} placeholder={t('প্যাকেট স্ক্যান', 'Scan a pack')} aria-label={t('প্যাকেট স্ক্যান', 'Scan a pack')} /></form>}
        <Btn onClick={onBack}>{t('ফিরে যান', 'Back')}</Btn>
        {live && <Btn main disabled={work.busy || left === c.lines.length} onClick={() => work.run(async () => { const a = await post(`counts/${c.id}/finish`); say(a.differences ? t(`${n(a.differences)}টি পার্থক্য অনুমোদনের জন্য গেল।`, `${a.differences} differences sent for approval.`) : t('সব মিলেছে।', 'Everything matches.')); if (a.differences) await refresh(); else onBack() })}>{t('গণনা শেষ', 'Finish the count')}</Btn>}
      </Head>
      <Problem error={work.error} />
      {live && <p className="soft" style={{ marginBottom: 10 }}>{t('যেমন আছে তেমন লিখুন: 5p3 মানে ৫ পাতা ৩টি। খালি তাক হলে 0। হিসাবে কত থাকার কথা, তা গোনা শেষ হলে দেখা যাবে।', 'Write what is there: 5p3 is 5 strips and 3 pieces; 0 for none. What the books say is shown after the count.')}</p>}
      {!c.lines.length ? <p className="soft">{t('এই তাকে এখন কোনো মজুদ নেই।', 'This shelf has no stock now.')}</p> : <div ref={body}><Table head={[t('ওষুধ', 'Medicine'), t('ব্যাচ', 'Batch'), t('মেয়াদ', 'Expiry'), t('গুনে পেলাম', 'Counted'), ...(c.lines[0].expected !== undefined ? [{ n: t('খাতায়', 'In the books') }, { n: t('পার্থক্য', 'Difference') }, { n: t('টাকা', 'Money') }] : [])]}>
        {c.lines.map((l, i) => <tr key={l.batch_id} aria-selected={lit === l.batch_id}>
          <td className={`mark ${edge(l)}`}><Drug p={l} /></td><td className="drug">{l.batch_no}</td><td>{mmyy(l.exp)}</td>
          <td style={{ minWidth: 150 }}>{live ? <span className="row"><input data-b={l.batch_id} className="input" style={{ width: 92 }} aria-label={`${l.name} ${l.batch_no}`} value={typed[l.batch_id] ?? (l.counted === null ? '' : String(l.counted))} onChange={(e) => setTyped({ ...typed, [l.batch_id]: e.target.value })} onBlur={(e) => put(l, e.target.value)} onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); void put(l, e.currentTarget.value); body.current?.querySelectorAll<HTMLInputElement>('input[data-b]')[i + 1]?.focus() } }} />{l.counted !== null && <span className="small soft nowrap">{showQty(l.counted, l.strip_size, l.form)}</span>}</span> : l.counted === null ? <span className="soft">{t('গোনা হয়নি', 'not counted')}</span> : showQty(l.counted, l.strip_size, l.form)}</td>
          {l.expected !== undefined && <><td className="num">{l.counted === null ? '' : showQty(l.expected, l.strip_size, l.form)}</td><td className={`num ${l.difference ? 'amber strong' : 'soft'}`}>{l.difference ? `${l.difference > 0 ? '+' : '−'}${showQty(Math.abs(l.difference), l.strip_size, l.form)}` : l.counted === null ? '' : t('মিলেছে', 'same')}</td><td className="num">{l.value ? taka(l.value) : ''}</td></>}
        </tr>)}
      </Table></div>}
      {c.state === 'wait' && may('approve') && <p style={{ marginTop: 12 }}><Btn main onClick={() => go('owner/approvals')}>{t('অনুমোদনের পেজে যান', 'Go to approvals')}</Btn></p>}
    </div>
  )
}
