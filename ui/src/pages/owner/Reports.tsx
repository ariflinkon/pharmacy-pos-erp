import { useState } from 'react'
import { post } from '../../lib/api'
import { digitsOf, n, t } from '../../lib/lang'
import { useSession } from '../../lib/session'
import { ask, Btn, Check, Choose, Dialog, Field, Head, Problem, say, sayError, Show, Text, useLoad, useWork } from '../../ui/kit'
import { cell, Downloads, Period, type Sheet, SheetView, usePeriod } from '../../ui/more'

interface Own { id: number; name: string; source: string; columns: string[]; every: string | null; on: number | null }
interface List { list: Record<string, { bn: string; en: string }>; sources: Record<string, { bn: string; en: string; columns: Record<string, { bn: string; en: string; kind: string }> }>; own: Own[] }
/** F103 to F107, and the comparison of branches (F108). */
const GROUPS: [() => string, RegExp][] = [[() => t('বিক্রি', 'Sales'), /^sales/], [() => t('মজুদ', 'Stock'), /^stock|^lost|^diff/], [() => t('কোম্পানি ও লাভ', 'Companies and profit'), /^compan/], [() => t('অন্য', 'Other'), /./]]

export function Reports() {
  const of = useLoad<List>('reports')
  const [key, setKey] = useState('sales_day')
  const [making, setMaking] = useState(false)
  const p = usePeriod(30)
  const own = key.startsWith('own:') ? of.data?.own.find((o) => `own:${o.id}` === key) : undefined
  const path = key.startsWith('own:') ? `own-reports/${key.slice(4)}` : `reports/${key}`
  const report = useLoad<{ sheets: Sheet[] }>(path, { from: p.from, to: p.to })
  const drop = async (o: Own) => { if (await ask({ title: t(`"${o.name}" মুছবেন?`, `Remove "${o.name}"?`), yes: t('মুছুন', 'Remove'), stop: true })) post('own-reports', { id: o.id, drop: true }).then(() => { setKey('sales_day'); of.again() }, sayError) }
  return (
    <div className="page">
      <Head title={t('রিপোর্ট', 'Reports')}><Period from={p.from} to={p.to} onChange={p.set} /><Downloads path={path} query={`&from=${p.from}&to=${p.to}`} /></Head>
      <Show of={of}>{(d) => { const keys = Object.keys(d.list); const used = new Set<string>(); return (
        <div className="reports">
          <nav aria-label={t('কোন রিপোর্ট', 'Which report')}>
            <span className="only-small"><Choose aria-label={t('কোন রিপোর্ট', 'Which report')} value={key} onChange={setKey} of={[...keys.map((k) => [k, t(d.list[k].bn, d.list[k].en)] as [string, string]), ...d.own.map((o) => [`own:${o.id}`, o.name] as [string, string])]} /></span>
            <div className="only-big">{GROUPS.map(([name, like], i) => { const mine = keys.filter((k) => !used.has(k) && like.test(k)); mine.forEach((k) => used.add(k)); return mine.length > 0 && <div key={i}><h3>{name()}</h3>{mine.map((k) => <button key={k} type="button" aria-current={k === key || undefined} onClick={() => setKey(k)}>{t(d.list[k].bn, d.list[k].en)}</button>)}</div> })}
              <div><h3>{t('নিজের রিপোর্ট', 'Your own')}</h3>{d.own.map((o) => <button key={o.id} type="button" aria-current={key === `own:${o.id}` || undefined} onClick={() => setKey(`own:${o.id}`)}>{o.name}</button>)}<button type="button" onClick={() => setMaking(true)}>{t('+ নতুন বানান', '+ Make one')}</button></div></div>
            <span className="only-small"><Btn small bare onClick={() => setMaking(true)}>{t('+ নিজের রিপোর্ট', '+ Your own')}</Btn></span>
          </nav>
          <section>{own && <div className="row" style={{ marginBottom: 8 }}><span className="grow small soft">{own.every ? t(`${{ day: 'প্রতিদিন', week: 'প্রতি সপ্তাহে', month: 'প্রতি মাসে' }[own.every]} আপনার কাছে আসে`, `Comes to you every ${own.every}`) : ''}</span><Btn small bare onClick={() => drop(own)}>{t('মুছুন', 'Remove')}</Btn></div>}
            <Show of={report}>{(r) => <div className="col">{r.sheets.map((s, i) => <div key={i}><h2>{t(s.bn, s.en)}</h2>{s.note && <p className="small soft">{s.note}</p>}<Bars s={s} /><SheetView s={s} /></div>)}</div>}</Show></section>
          {making && <Make d={d} onClose={() => setMaking(false)} onDone={(id) => { setMaking(false); of.again(); setKey(`own:${id}`) }} />}
        </div>) }}</Show>
    </div>
  )
}

/** Days, hours and months as bars, one measure and one hue. The table under it holds the figures. */
function Bars({ s }: { s: Sheet }) {
  const [at, setAt] = useState<number | null>(null)
  const x = 0
  const y = s.columns.findIndex((c, i) => i > 0 && c.kind === 'money')
  if (y < 0 || !(['date', 'month'].includes(s.columns[0]?.kind) || /hour|ঘণ্টা/.test(s.columns[0]?.key + s.columns[0]?.bn)) || s.rows.length < 3 || s.rows.length > 62) return null
  const rows = s.columns[0].kind === 'date' && s.rows.length > 1 && String(s.rows[0][0]) > String(s.rows.at(-1)![0]) ? [...s.rows].reverse() : s.rows
  const most = Math.max(1, ...rows.map((r) => Number(r[y])))
  const w = 800 / rows.length
  const name = (r: any[]) => (s.columns[x].kind === 'text' ? String(r[x]) : String(cell(r[x], s.columns[x].kind)))
  return (
    <figure className="sheet pad" style={{ margin: '8px 0 12px' }}><figcaption className="row small"><span className="soft grow">{t(s.columns[y].bn, s.columns[y].en)}</span><span aria-live="polite">{at === null ? '' : `${name(rows[at])}: ${cell(rows[at][y], 'money')}`}</span></figcaption>
      <svg viewBox="0 0 800 150" width="100%" role="img" aria-label={t(`সবচেয়ে বেশি ${cell(most, 'money')}`, `Highest ${cell(most, 'money')}`)} onMouseLeave={() => setAt(null)}>
        {rows.map((r, i) => { const h = Math.max(0, (Number(r[y]) / most) * 138); return <g key={i} onMouseEnter={() => setAt(i)}><rect x={i * w} width={w} y={0} height={150} fill="transparent" /><path d={`M${i * w + 1} 149v${-Math.max(0, h - 3)}q0 -3 3 -3h${Math.max(0, w - 8)}q3 0 3 3v${Math.max(0, h - 3)}z`} fill={at === i ? 'var(--ink)' : 'var(--soft)'} /></g> })}
        <line x1={0} x2={800} y1={149.5} y2={149.5} stroke="var(--line-strong)" />
      </svg><div className="row small soft"><span className="grow">{name(rows[0])}</span><span>{name(rows.at(-1)!)}</span></div></figure>
  )
}

function Make({ d, onClose, onDone }: { d: List; onClose: () => void; onDone: (id: number) => void }) {
  const [f, setF] = useState({ name: '', source: Object.keys(d.sources)[0], columns: [] as string[], every: '', on: '1' })
  const work = useWork()
  const all = d.sources[f.source]?.columns ?? {}
  const shop = useSession((s) => s.me!.shop.name)
  return (
    <Dialog title={t('নিজের রিপোর্ট', 'Your own report')} wide onClose={onClose} onSubmit={() => work.run(async () => { const a = await post('own-reports', { ...f, every: f.every || null, on: f.every && f.every !== 'day' ? Number(digitsOf(f.on)) : null }); say(t('রাখা হলো।', 'Saved.')); onDone(a.id) })} foot={<Btn main type="submit" disabled={!f.name.trim() || !f.columns.length || work.busy}>{t('বানান', 'Make it')}</Btn>}>
      <div className="fields"><Field label={t('নাম', 'Name')}><Text value={f.name} onChange={(name) => setF({ ...f, name })} autoFocus placeholder={shop} /></Field><Field label={t('কিসের', 'About')}><Choose value={f.source} onChange={(source) => setF({ ...f, source, columns: [] })} of={Object.entries(d.sources).map(([k, v]) => [k, t(v.bn, v.en)] as [string, string])} /></Field></div>
      <div><span className="small soft">{t('কোন কোন কলাম, যে ক্রমে টিক দেবেন সেই ক্রমে', 'Which columns, in the order you tick them')}</span><div className="fields">{Object.entries(all).map(([k, c]) => <Check key={k} on={f.columns.includes(k)} onChange={(v) => setF({ ...f, columns: v ? [...f.columns, k] : f.columns.filter((x) => x !== k) })}>{t(c.bn, c.en)}{f.columns.includes(k) && <span className="small soft"> {n(f.columns.indexOf(k) + 1)}</span>}</Check>)}</div></div>
      <div className="fields"><Field label={t('নিজে আসবে', 'Comes by itself')}><Choose value={f.every} onChange={(every) => setF({ ...f, every })} of={[['', t('না', 'No')], ['day', t('প্রতিদিন', 'Every day')], ['week', t('প্রতি সপ্তাহে', 'Every week')], ['month', t('প্রতি মাসে', 'Every month')]]} /></Field>
        {f.every === 'week' && <Field label={t('কোন দিন', 'On')}><Choose value={f.on} onChange={(on) => setF({ ...f, on })} of={[t('রবিবার', 'Sunday'), t('সোমবার', 'Monday'), t('মঙ্গলবার', 'Tuesday'), t('বুধবার', 'Wednesday'), t('বৃহস্পতিবার', 'Thursday'), t('শুক্রবার', 'Friday'), t('শনিবার', 'Saturday')].map((x, i) => [String(i), x] as [string, string])} /></Field>}{f.every === 'month' && <Field label={t('কত তারিখে', 'On day')}><Text value={f.on} onChange={(on) => setF({ ...f, on })} inputMode="numeric" /></Field>}</div>
      <Problem error={work.error} />
    </Dialog>
  )
}
