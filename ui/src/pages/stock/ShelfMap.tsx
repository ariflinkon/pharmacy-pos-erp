import { useMemo, useState } from 'react'
import { del, post } from '../../lib/api'
import { finder, pull } from '../../lib/data'
import { n, t } from '../../lib/lang'
import { go } from '../../lib/route'
import { may } from '../../lib/session'
import type { Shelf } from '../../lib/types'
import { ask, Btn, Choose, Dialog, Empty, Field, Head, Problem, say, Show, Text, useLoad, useWork, Whole } from '../../ui/kit'
import { Filter } from '../../ui/more'

interface Data { shelves: Shelf[]; places: { shelf_id: number; id: number; name: string; strength: string | null }[] }

/** F009. The shop as it stands. Looking for a medicine lights its shelf. */
export function ShelfMap() {
  const of = useLoad<Data>('shelves')
  const [find, setFind] = useState('')
  const [open, setOpen] = useState<number | null>(null)
  const [edit, setEdit] = useState<Partial<Shelf> | null>(null)
  const hits = useMemo(() => new Set(find.trim() ? finder.find(find, 5).map((i) => i.product) : []), [find])
  const lit = new Set((of.data?.places ?? []).filter((p) => hits.has(p.id)).map((p) => p.shelf_id))
  const done = () => { setEdit(null); of.again(); void pull().catch(() => undefined) }
  return (
    <div className="page">
      <Head title={t('তাকের মানচিত্র', 'Shelf map')}>
        <Filter value={find} onChange={setFind} label={t('কোন ওষুধ কোথায়', 'Where is a medicine')} />
        {may('stock') && <Btn main onClick={() => setEdit({ kind: 'shelf', name: '', x: 0, y: Math.max(0, ...(of.data?.shelves ?? []).map((s) => s.y + s.h)), w: 3, h: 1 })}>{t('তাক যোগ করুন', 'Add a shelf')}</Btn>}
      </Head>
      <Show of={of}>{(d) => (!d.shelves.length ? <Empty title={t('এখনো কোনো তাক বসানো হয়নি', 'No shelf has been drawn yet')}><p>{t('দোকানে তাক যেভাবে আছে, সেভাবে বসান। ওষুধ খুঁজলে তার তাক জ্বলে উঠবে।', 'Draw the shelves as they stand. Looking for a medicine lights its shelf.')}</p></Empty> : (
        <div className="two">
          <div>
            <div className="map"><div className="map-in" style={{ '--cols': Math.max(14, ...d.shelves.map((s) => s.x + s.w)) } as React.CSSProperties}>
              {d.shelves.map((s) => { const count = d.places.filter((p) => p.shelf_id === s.id).length; return <button key={s.id} className={`place ${s.kind} ${lit.has(s.id) ? 'lit' : ''}`} style={{ gridColumn: `${s.x + 1} / span ${s.w}`, gridRow: `${s.y + 1} / span ${s.h}` }} aria-pressed={open === s.id} onClick={() => setOpen(s.id)}><div className="cut strong">{s.name}</div><div>{count ? t(`${n(count)}টি ওষুধ`, `${count} medicines`) : t('খালি', 'empty')}</div></button> })}
            </div></div>
            {find.trim() && !lit.size && <p className="amber" style={{ marginTop: 10 }}>{hits.size ? t('এই ওষুধ কোনো তাকে বসানো হয়নি।', 'This medicine has not been given a shelf.') : t('এই নামে কিছু নেই।', 'Nothing by this name.')}</p>}
          </div>
          <Inside d={d} shelf={d.shelves.find((s) => s.id === (open ?? [...lit][0]))} hits={hits} onEdit={setEdit} />
        </div>
      ))}</Show>
      {edit && <EditShelf s={edit} onClose={() => setEdit(null)} onDone={done} />}
    </div>
  )
}

function Inside({ d, shelf, hits, onEdit }: { d: Data; shelf?: Shelf; hits: Set<number | undefined>; onEdit: (s: Shelf) => void }) {
  if (!shelf) return <aside className="sheet pad soft">{t('একটি তাক বাছলে ভেতরে কী আছে দেখা যাবে।', 'Choose a shelf to see what is on it.')}</aside>
  const inside = d.places.filter((p) => p.shelf_id === shelf.id)
  return (
    <aside className="sheet"><h2>{shelf.name}{may('stock') && <span className="end"><Btn small onClick={() => onEdit(shelf)}>{t('বদলান', 'Change')}</Btn></span>}</h2>
      {inside.length ? inside.map((p) => <div key={p.id} style={{ borderBottom: '1px solid var(--line)', background: hits.has(p.id) ? 'var(--brand-wash)' : undefined }}><Btn bare onClick={() => go(`stock/list?id=${p.id}`)}><span className="drug">{p.name} <b>{p.strength}</b></span></Btn></div>) : <p className="pad soft">{t('এই তাকে এখনো কিছু বসানো হয়নি। ওষুধের পেজ থেকে "তাক" বেছে দিন।', 'Nothing is on this shelf yet. Choose "Shelf" on the page of a medicine.')}</p>}</aside>
  )
}

function EditShelf({ s, onClose, onDone }: { s: Partial<Shelf>; onClose: () => void; onDone: () => void }) {
  const [v, set] = useState(s)
  const work = useWork()
  const num = (k: 'x' | 'y' | 'w' | 'h', label: string) => <Field label={label}><Whole value={v[k] ?? null} onChange={(x) => set({ ...v, [k]: x ?? 0 })} /></Field>
  return (
    <Dialog title={s.id ? t('তাক বদলান', 'Change the shelf') : t('নতুন তাক', 'New shelf')} onClose={onClose} onSubmit={() => work.run(async () => { await post('shelves', v); say(t('তাক রাখা হলো।', 'The shelf is saved.')); onDone() })}
      foot={<>{s.id && <Btn stop onClick={async () => { if (await ask({ title: t(`${s.name} সরাবেন?`, `Remove ${s.name}?`), text: t('এতে রাখা ওষুধের তাক খালি দেখাবে। মজুদ বদলাবে না।', 'The medicines on it will have no shelf. Stock does not change.'), yes: t('সরান', 'Remove'), stop: true })) await work.run(async () => { await del(`shelves/${s.id}`); onDone() }) }}>{t('সরান', 'Remove')}</Btn>}<Btn main type="submit" disabled={work.busy}>{t('রাখুন', 'Save')}</Btn></>}>
      <div className="fields"><Field label={t('নাম', 'Name')}><Text value={v.name ?? ''} onChange={(name) => set({ ...v, name })} autoFocus placeholder={t('ক-৩', 'A-3')} /></Field><Field label={t('ধরন', 'Kind')}><Choose value={v.kind ?? 'shelf'} onChange={(kind) => set({ ...v, kind })} of={[['shelf', t('তাক', 'Shelf')], ['rack', t('র‍্যাক', 'Rack')], ['drawer', t('ড্রয়ার', 'Drawer')], ['fridge', t('ফ্রিজ', 'Fridge')]]} /></Field></div>
      <div className="fields" style={{ gridTemplateColumns: 'repeat(4, 1fr)' }}>{num('x', t('বাঁ থেকে', 'From left'))}{num('y', t('ওপর থেকে', 'From top'))}{num('w', t('চওড়া', 'Width'))}{num('h', t('উঁচু', 'Height'))}</div>
      <Problem error={work.error} />
    </Dialog>
  )
}
