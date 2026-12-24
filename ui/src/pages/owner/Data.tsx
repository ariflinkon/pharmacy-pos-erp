import { useRef, useState } from 'react'
import { call, post } from '../../lib/api'
import { sync } from '../../lib/sync'
import { n, t, time } from '../../lib/lang'
import { useSession } from '../../lib/session'
import { ask, Btn, Check, Choose, Dialog, Empty, Head, Pick, Problem, say, sayError, Show, Table, useLoad, useWork } from '../../ui/kit'
import { file } from '../../ui/more'

interface Seen { id: number; kind: string; name: string; heading: string[]; columns: Record<string, number | null>; bijoy: number[]; fields: Record<string, { bn: string; en: string; need: boolean }>; good: number; show: Record<string, any>[]; bad: { line: number; bn: string; en: string; text: string }[]; bad_count: number }
const kinds = (): [string, string][] => [['products', t('ওষুধ ও মজুদ', 'Medicines and stock')], ['customers', t('ক্রেতা ও বাকি', 'Customers and dues')], ['suppliers', t('কোম্পানি ও দেনা', 'Suppliers and debts')]]

/** F117 to F120: in from Excel after a look, and everything out at any time. */
export function DataPage() {
  const of = useLoad<{ imports: { id: number; kind: string; name: string; state: string; at: string; by: string }[] }>('imports')
  const [kind, setKind] = useState('products')
  const [seen, setSeen] = useState<Seen | null>(null)
  const [busy, setBusy] = useState('')
  const pick = useRef<HTMLInputElement>(null)
  const work = useWork()
  const may = useSession((s) => s.me!.may.includes('export'))
  const send = (f?: File) => f && work.run(async () => { const form = new FormData(); form.append('file', f); form.append('kind', kind); try { setSeen(await call('POST', 'imports', form, 120)) } finally { if (pick.current) pick.current.value = '' } })
  const get = async (as: string) => { setBusy(as); try { await file(`export?as=${as}`) } catch (e) { sayError(e) } finally { setBusy('') } }
  const undo = async (id: number) => { if (await ask({ title: t('পুরোটা ফিরিয়ে নেবেন?', 'Take it all back?'), text: t('এই ফাইল থেকে যা যা এসেছিল সব সরে যাবে। এর কিছু বিক্রি হয়ে থাকলে ফেরানো যাবে না।', 'Everything that came from this file goes. It is refused if any of it was already sold.'), yes: t('ফিরিয়ে নিন', 'Take back'), stop: true })) post(`imports/${id}/undo`).then(() => { of.again(); void sync() }, sayError) }
  return (
    <div className="page">
      <Head title={t('তথ্য আনা-নেওয়া', 'Data in and out')} />
      <div className="half">
        <section className="sheet pad col"><h2>{t('Excel থেকে আনুন', 'Bring in from Excel')}</h2>
          <p className="soft">{t('আপনার নিজের ফাইল যেমন আছে তেমনই দিন। কলাম চিনে নেওয়া হয়, বিজয়ে লেখা নাম ও বাংলা অঙ্কও। GeckoX-এর Pharmacy Stock & Expiry Manager Pro-এর ফাইলও দেওয়া যায়।', 'Give your own file as it is. The columns are recognised, also Bijoy text and Bangla digits. The file of Pharmacy Stock & Expiry Manager Pro works too.')}</p>
          <Pick label={t('কী আনছেন', 'What')} value={kind} onChange={setKind} of={kinds()} />
          <input ref={pick} type="file" hidden accept=".xlsx,.csv" onChange={(e) => send(e.target.files?.[0])} /><div><Btn main disabled={work.busy} onClick={() => pick.current?.click()}>{work.busy ? t('পড়া হচ্ছে', 'Reading') : t('ফাইল বাছুন (.xlsx, .csv)', 'Choose a file (.xlsx, .csv)')}</Btn></div><p className="small soft">{t('আগে ফল দেখাবে, আপনি রাজি হলে তবে লেখা হবে।', 'You see the result first; nothing is written until you agree.')}</p><Problem error={work.error} /></section>
        {may && <section className="sheet pad col"><h2>{t('সব তথ্য নামান', 'Take everything out')}</h2><p className="soft">{t('ওষুধ, মজুদ, বিল, ক্রেতা, কেনা, রেজিস্টার ও খাতা। তথ্য আপনার, প্যাকেজের মেয়াদ শেষ হলেও নামানো যাবে।', 'Medicines, stock, bills, customers, purchases, registers and books. The data is yours, also after the package has ended.')}</p><div className="row"><Btn main disabled={!!busy} onClick={() => get('xlsx')}>{busy === 'xlsx' ? t('বানানো হচ্ছে', 'Being made') : 'Excel'}</Btn><Btn disabled={!!busy} onClick={() => get('pdf')}>{busy === 'pdf' ? t('বানানো হচ্ছে', 'Being made') : 'PDF'}</Btn></div><p className="small soft">{t('এতে ক্রেতার নাম ও ফোন থাকে। ফাইলটি সাবধানে রাখুন।', 'It holds names and phones of customers. Keep the file safe.')}</p></section>}
      </div>
      <h2 style={{ margin: '22px 0 10px' }}>{t('আগে যা আনা হয়েছে', 'Brought in before')}</h2>
      <Show of={of} rows={3}>{(d) => (!d.imports.length ? <Empty title={t('এখনো কোনো ফাইল আনা হয়নি', 'No file yet')} /> : <Table head={[t('ফাইল', 'File'), t('কী', 'What'), t('কখন', 'When'), '']}>{d.imports.map((x) => <tr key={x.id}><td>{x.name}</td><td>{kinds().find((k) => k[0] === x.kind)?.[1]}</td><td className="small">{time(x.at)}, {x.by}</td><td className="num">{x.state === 'done' ? <Btn small bare onClick={() => undo(x.id)}>{t('পুরোটা ফেরান', 'Undo all')}</Btn> : <span className="soft">{t('ফেরানো হয়েছে', 'undone')}</span>}</td></tr>)}</Table>)}</Show>
      {seen && <Look x={seen} onClose={() => setSeen(null)} onDone={() => { setSeen(null); of.again(); void sync() }} />}
    </div>
  )
}

function Look({ x: first, onClose, onDone }: { x: Seen; onClose: () => void; onDone: () => void }) {
  const [x, setX] = useState(first)
  const work = useWork()
  const again = (columns: Seen['columns'], bijoy: number[]) => work.run(async () => setX(await post(`imports/${x.id}/look`, { columns, bijoy })))
  const run = () => work.run(async () => { const a = await call<Record<string, unknown>>('POST', `imports/${x.id}/run`, {}, 300); say(t(`${n(x.good)}টি লাইন আনা হলো।`, `${x.good} lines came in.`)); void a; onDone() })
  const used = Object.entries(x.columns).filter(([, c]) => c !== null)
  const missing = Object.entries(x.fields).filter(([k, f]) => f.need && x.columns[k] === null)
  return (
    <Dialog title={x.name} wide onClose={onClose} foot={<Btn main disabled={!x.good || missing.length > 0 || work.busy} onClick={run}>{work.busy ? t('কাজ চলছে', 'Working') : t(`${n(x.good)}টি লাইন আনুন`, `Bring in ${x.good} lines`)}</Btn>}>
      <h3>{t('কোন কলামে কী', 'Which column is what')}</h3>
      <div className="fields">{Object.entries(x.fields).map(([k, f]) => <label key={k} className="field"><span>{t(f.bn, f.en)}{f.need && <span className="amber"> {t('লাগবেই', 'needed')}</span>}</span><Choose value={x.columns[k] ?? -1} disabled={work.busy} onChange={(c) => again({ ...x.columns, [k]: c === -1 ? null : c }, x.bijoy)} of={[[-1, t('নেই', 'none')], ...x.heading.map((h, i) => [i, h || t(`কলাম ${n(i + 1)}`, `Column ${i + 1}`)] as [number, string])]} /></label>)}</div>
      {used.length > 0 && <details open={x.bijoy.length > 0}><summary>{t('কোন কলাম বিজয়ে লেখা', 'Columns in Bijoy')}</summary><div className="row wrap">{used.map(([k, c]) => <Check key={k} on={x.bijoy.includes(c!)} onChange={(v) => again(x.columns, v ? [...x.bijoy, c!] : x.bijoy.filter((b) => b !== c))}>{x.heading[c!] || t(x.fields[k].bn, x.fields[k].en)}</Check>)}</div></details>}
      {x.show.length > 0 && <><h3>{t('এভাবে আসবে', 'It will come like this')}</h3><Table head={used.map(([k]) => t(x.fields[k].bn, x.fields[k].en))}>{x.show.slice(0, 6).map((r, i) => <tr key={i}>{used.map(([k]) => <td key={k} className={['name', 'generic', 'strength', 'batch_no'].includes(k) ? 'drug' : ''}>{r[k] === null || r[k] === undefined ? '' : ['mrp', 'cost', 'due'].includes(k) ? n((Number(r[k]) / 100).toFixed(2)) : n(String(r[k]))}</td>)}</tr>)}</Table></>}
      {x.bad_count > 0 && <><h3 className="amber">{t(`${n(x.bad_count)}টি লাইন আসবে না`, `${x.bad_count} lines will not come`)}</h3><div style={{ maxHeight: 220, overflow: 'auto' }}>{x.bad.map((b, i) => <div key={i} className="small row"><span className="soft">{t('লাইন', 'line')} {n(b.line)}</span><span className="grow">{t(b.bn, b.en)} <span className="soft">{b.text}</span></span></div>)}</div><p className="small soft">{t('ফাইল ঠিক করে আবার দিতে পারেন, বা এগুলো বাদ দিয়ে এগোতে পারেন।', 'Correct the file and give it again, or go on without these.')}</p></>}
      <Problem error={work.error} />
    </Dialog>
  )
}
