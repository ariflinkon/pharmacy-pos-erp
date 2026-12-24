import { useState } from 'react'
import { post } from '../../lib/api'
import { date, n, showQty, t, time } from '../../lib/lang'
import { go } from '../../lib/route'
import { may, useSession } from '../../lib/session'
import { Drug } from '../../ui/Drug'
import { Btn, Check, Choose, Dialog, Empty, Field, Go, Head, Pick, Problem, say, sayError, Show, Table, Text, useLoad, useWork } from '../../ui/kit'
import { Day, Downloads, file, Files, type Kept, Period, type Sheet, Sheets, usePeriod } from '../../ui/more'

// ---------------------------------------------------------------------- F079, F080, F081

type Book = 'antibiotic' | 'controlled' | 'rx'
export function Registers() {
  const [book, setBook] = useState<Book>('antibiotic')
  const p = usePeriod(30)
  const of = useLoad<{ sheets: Sheet[] }>(`registers/${book}`, { from: p.from, to: p.to })
  const now = useLoad<{ products: { id: number; name: string; strength: string | null; form: string; strip_size: number; qty: number }[]; last: string | null }>(book === 'controlled' ? 'controlled' : null)
  return (
    <div className="page">
      <Head title={t('রেজিস্টার', 'Registers')} note={t('বিক্রি ও কেনার সঙ্গে নিজে লেখা হয়। মোছা বা বদলানো যায় না।', 'Written by itself with each sale and purchase. It cannot be changed or erased.')}><Downloads path={`registers/${book}`} query={`&from=${p.from}&to=${p.to}`} /></Head>
      <div className="row wrap"><Pick label={t('কোন রেজিস্টার', 'Which register')} value={book} onChange={setBook} of={[['antibiotic', t('অ্যান্টিবায়োটিক', 'Antibiotics')], ['controlled', t('নিয়ন্ত্রিত ওষুধ', 'Controlled')], ['rx', t('প্রেসক্রিপশনের ওষুধ', 'Prescription only')]]} /><Period from={p.from} to={p.to} onChange={p.set} /></div>
      {now.data && now.data.products.length > 0 && <div className="sheet pad row wrap"><b>{t('খাতায় এখন আছে', 'On the books now')}</b>{now.data.products.map((x) => <span key={x.id}><Drug p={x} /> {showQty(x.qty, x.strip_size, x.form)}</span>)}<span className="end small soft">{now.data.last ? t(`শেষ গোনা ${time(now.data.last)}`, `last counted ${time(now.data.last)}`) : t('এখনো গোনা হয়নি', 'never counted')}</span>{may('stock.count') && <Btn small onClick={() => go('stock/count')}>{t('আজ গুনুন', 'Count today')}</Btn>}</div>}
      <Sheets of={of} empty={t('এই সময়ে রেজিস্টারে কিছু নেই।', 'Nothing in the register for this period.')} />
    </div>
  )
}

// ---------------------------------------------------------------------- F083 to F086

interface PaperRow { id: number; kind: string; bn: string; en: string; number: string | null; issued_on: string | null; ends_on: string | null; note?: string | null; days: number | null; files: Kept[] }
interface Papers { papers: PaperRow[]; kinds: Record<string, { bn: string; en: string }>; ready: { key: string; bn: string; en: string; ok: boolean; to: string }[] }

export function Inspection() {
  const of = useLoad<Papers>('papers')
  const p = usePeriod(90)
  const [edit, setEdit] = useState<PaperRow | 'new' | null>(null)
  const [check, setCheck] = useState(false)
  const [busy, setBusy] = useState(false)
  const get = async () => { setBusy(true); try { await file(`inspection?from=${p.from}&to=${p.to}`) } catch (e) { sayError(e) } finally { setBusy(false) } }
  return (
    <div className="page">
      <Head title={t('কাগজ ও পরিদর্শন', 'Papers and inspection')}><Btn onClick={() => setCheck(true)}>{t('মডেল ফার্মেসির তালিকা', 'Model pharmacy list')}</Btn><Btn onClick={() => setEdit('new')}>{t('কাগজ যোগ করুন', 'Add a paper')}</Btn></Head>
      <Show of={of}>{(d) => { const missing = d.ready.filter((r) => !r.ok); return (
        <div className="two">
          <section className="col">
            <div className="sheet pad col"><h2>{missing.length ? t(`পরিদর্শক এলে ${n(missing.length)}টি জিনিসের ঘাটতি আছে`, `${missing.length} things are missing for an inspection`) : t('পরিদর্শনের সব কাগজ গোছানো', 'Everything for an inspection is in order')}</h2>
              {missing.map((r) => <div key={r.key} className="row mark m-amber" style={{ paddingLeft: 10 }}><span className="grow">{t(r.bn, r.en)} <span className="amber small">{t('হয়নি', 'not yet')}</span></span><Btn small onClick={() => go(r.to)}>{t('ঠিক করুন', 'Put right')}</Btn></div>)}
              {d.ready.length > missing.length && <details><summary>{t(`${n(d.ready.length - missing.length)}টি ঠিক আছে`, `${d.ready.length - missing.length} are in order`)}</summary>{d.ready.filter((r) => r.ok).map((r) => <div key={r.key} className="small">{t(r.bn, r.en)}</div>)}</details>}
            </div>
            <div className="sheet pad col"><h2>{t('পরিদর্শনের ফাইল', 'Inspection file')}</h2><p className="small soft">{t('লাইসেন্স, ফার্মাসিস্ট, রেজিস্টার, তাপমাত্রা, মেয়াদোত্তীর্ণ মাল, ধ্বংস ও চালান, সব এক PDF-এ।', 'Licences, pharmacists, registers, temperatures, expired goods, destruction and invoices in one PDF.')}</p><Period from={p.from} to={p.to} onChange={p.set} /><div><Btn main disabled={busy} onClick={get}>{busy ? t('বানানো হচ্ছে', 'Being made') : t('ফাইল বানান', 'Make the file')}</Btn></div></div>
          </section>
          <section>
            <h2>{t('লাইসেন্স ও কাগজ', 'Licences and papers')}</h2>
            {!d.papers.length ? <Empty title={t('এখনো কোনো কাগজ তোলা হয়নি', 'No paper yet')}><p>{t('ড্রাগ লাইসেন্স দিয়ে শুরু করুন। মেয়াদ শেষের আগে মনে করানো হবে।', 'Start with the drug licence. You will be reminded before it ends.')}</p></Empty>
              : d.papers.map((x) => <div key={x.id} className="sheet pad" style={{ marginBottom: 8 }}><div className="row"><b className="grow">{t(x.bn, x.en)}</b><Btn small onClick={() => setEdit(x)}>{t('বদলান', 'Change')}</Btn></div><div>{x.number}</div><div className={x.days !== null && x.days < 0 ? 'red' : x.days !== null && x.days <= 60 ? 'amber' : 'soft'}>{x.ends_on ? (x.days! < 0 ? t(`মেয়াদ শেষ হয়েছে ${date(x.ends_on)}`, `Ended ${date(x.ends_on)}`) : t(`${date(x.ends_on)} পর্যন্ত, আর ${n(x.days!)} দিন`, `Until ${date(x.ends_on)}, ${x.days} days left`)) : t('মেয়াদ নেই', 'No end date')}</div><Files subject="paper" id={x.id} files={x.files} again={of.again} /></div>)}
          </section>
        </div>) }}</Show>
      {edit && of.data && <EditPaper p={edit === 'new' ? null : edit} kinds={of.data.kinds} onClose={() => setEdit(null)} onDone={() => { setEdit(null); of.again() }} />}
      {check && <ModelList onClose={() => setCheck(false)} />}
    </div>
  )
}

function EditPaper({ p, kinds, onClose, onDone }: { p: PaperRow | null; kinds: Papers['kinds']; onClose: () => void; onDone: () => void }) {
  const [f, setF] = useState({ kind: p?.kind ?? Object.keys(kinds)[0], number: p?.number ?? '', issued_on: p?.issued_on ?? null, ends_on: p?.ends_on ?? null, note: p?.note ?? '' })
  const work = useWork()
  return (
    <Dialog title={t('লাইসেন্স বা কাগজ', 'Licence or paper')} onClose={onClose} onSubmit={() => work.run(async () => { await post('papers', { id: p?.id, ...f }); onDone() })} foot={<Btn main type="submit" disabled={work.busy}>{t('রাখুন', 'Save')}</Btn>}>
      <Field label={t('কোন কাগজ', 'Which')}><Choose value={f.kind} onChange={(kind) => setF({ ...f, kind })} of={Object.entries(kinds).map(([k, v]) => [k, t(v.bn, v.en)] as [string, string])} /></Field>
      <Field label={t('নম্বর', 'Number')}><Text value={f.number} onChange={(number) => setF({ ...f, number })} autoFocus /></Field>
      <div className="fields"><Field label={t('দেওয়ার তারিখ', 'Issued')}><Day value={f.issued_on} onChange={(issued_on) => setF({ ...f, issued_on })} /></Field><Field label={t('মেয়াদ শেষ', 'Ends')}><Day value={f.ends_on} onChange={(ends_on) => setF({ ...f, ends_on })} /></Field></div>
      <Field label={t('মন্তব্য', 'Note')}><Text value={f.note ?? ''} onChange={(note) => setF({ ...f, note })} /></Field><Problem error={work.error} />
    </Dialog>
  )
}

function ModelList({ onClose }: { onClose: () => void }) {
  const [kind, setKind] = useState<'model_pharmacy' | 'model_shop'>('model_pharmacy')
  const of = useLoad<{ source: string | { bn: string; en: string }; at: string | null; items: { key: string; bn: string; en: string; need: string | null; seen: boolean | null; answer: boolean | null }[] }>(`checklists/${kind}`)
  const [said, setSaid] = useState<Record<string, boolean>>({})
  const work = useWork()
  const on = (i: { key: string; seen: boolean | null; answer: boolean | null }) => said[i.key] ?? i.answer ?? i.seen ?? false
  const items = of.data?.items ?? []
  return (
    <Dialog title={t('মডেল ফার্মেসির তালিকা', 'Model pharmacy list')} wide onClose={onClose} foot={<Btn main disabled={!items.length || work.busy} onClick={() => work.run(async () => { of.set(await post(`checklists/${kind}`, { answers: Object.fromEntries(items.map((i) => [i.key, on(i)])) })); setSaid({}); say(t('রাখা হলো।', 'Saved.')) })}>{t('রাখুন', 'Save')}</Btn>}>
      <Pick label={t('কোনটি হতে চান', 'Which one')} value={kind} onChange={(k) => { setKind(k); setSaid({}) }} of={[['model_pharmacy', t('মডেল ফার্মেসি', 'Model pharmacy')], ['model_shop', t('মডেল মেডিসিন শপ', 'Model medicine shop')]]} />
      <Show of={of}>{(d) => <><p>{t(`${n(d.items.length)}টির মধ্যে ${n(d.items.filter(on).length)}টি আছে।`, `${d.items.filter(on).length} of ${d.items.length} are there.`)}{d.at && <span className="soft small"> {t('শেষ দেখা', 'Last')} {time(d.at)}</span>}</p>
        {d.items.map((i) => <div key={i.key}><Check on={on(i)} onChange={(v) => setSaid({ ...said, [i.key]: v })}>{t(i.bn, i.en)}{i.need && <span className="small soft"> {i.need}</span>}</Check></div>)}
        <p className="small soft">{t('সূত্র', 'Source')}: {typeof d.source === 'string' ? d.source : t(d.source.bn, d.source.en)}. {t('এটি আইনি পরামর্শ নয়। আবেদনের আগে অধিদপ্তরের বর্তমান তালিকা মিলিয়ে নিন।', 'This is not legal advice. Compare with the current list of the administration before applying.')}</p></>}</Show>
      <Problem error={work.error} />
    </Dialog>
  )
}

// ---------------------------------------------------------------------- F043

export function Reactions() {
  const of = useLoad<{ reactions: { id: number; at: string; medicine: string }[] }>('reactions')
  const [making, setMaking] = useState(false)
  return (
    <div className="page">
      <Head title={t('বিরূপ প্রতিক্রিয়া', 'Adverse reactions')} note={t('ফর্ম PDF হয়ে নামে, আপনি নিজে অধিদপ্তরে পাঠাবেন। নিজে কোথাও যায় না।', 'The form is a PDF which you send to the administration. Nothing is sent by itself.')}>{may('rx.check') && <Btn main onClick={() => setMaking(true)}>{t('প্রতিক্রিয়া লিখুন', 'Write a report')}</Btn>}</Head>
      <Show of={of}>{(d) => (!d.reactions.length ? <Empty title={t('এখনো কোনো প্রতিক্রিয়া লেখা হয়নি', 'No report yet')}><p>{t('ওষুধ খেয়ে রোগীর অস্বাভাবিক কিছু হলে এখানে লিখুন।', 'Write here when something unusual happens to a patient after a medicine.')}</p></Empty> : <Table head={[t('কবে', 'When'), t('ওষুধ', 'Medicine')]}>{d.reactions.map((r) => <Go key={r.id} onOpen={() => file(`reactions/${r.id}/pdf`).catch(sayError)}><td>{time(r.at)}</td><td className="drug">{r.medicine}</td></Go>)}</Table>)}</Show>
      {making && <NewReaction onClose={() => setMaking(false)} onDone={() => { setMaking(false); of.again() }} />}
    </div>
  )
}
function NewReaction({ onClose, onDone }: { onClose: () => void; onDone: () => void }) {
  const [f, setF] = useState<Record<string, string>>({ reporter: useSession.getState().me!.staff.name })
  const work = useWork()
  const text = (key: string, bn: string, en: string, more: object = {}) => <Field key={key} label={t(bn, en)}><Text value={f[key] ?? ''} onChange={(v) => setF({ ...f, [key]: v })} {...more} /></Field>
  return (
    <Dialog title={t('বিরূপ প্রতিক্রিয়ার ফর্ম', 'Adverse reaction form')} wide onClose={onClose} onSubmit={() => work.run(async () => { const { id } = await post('reactions', f); await file(`reactions/${id}/pdf`); onDone() })} foot={<Btn main type="submit" disabled={!f.medicine?.trim() || !f.what?.trim() || work.busy}>{t('রেখে PDF নামান', 'Save and get the PDF')}</Btn>}>
      <h3>{t('রোগী', 'Patient')}</h3><div className="fields">{text('patient', 'নামের আদ্যক্ষর', 'Initials')}{text('age', 'বয়স', 'Age')}{text('sex', 'নারী বা পুরুষ', 'Sex')}{text('weight', 'ওজন', 'Weight')}</div>
      <h3>{t('ওষুধ', 'Medicine')}</h3><div className="fields">{text('medicine', 'কোন ওষুধে', 'Which medicine', { autoFocus: true })}{text('batch', 'ব্যাচ', 'Batch')}{text('company', 'কোম্পানি', 'Company')}{text('dose', 'কীভাবে খেয়েছেন', 'How taken')}{text('started', 'শুরু', 'Started')}{text('stopped', 'বন্ধ', 'Stopped')}</div>{text('other', 'সঙ্গে আর কী ওষুধ', 'Other medicines')}
      <h3>{t('কী হয়েছে', 'What happened')}</h3>{text('what', 'লক্ষণ', 'Signs')}<div className="fields">{text('began', 'কবে শুরু', 'Began')}{text('serious', 'কত গুরুতর', 'How serious')}{text('result', 'এখন কেমন', 'Now')}</div>{text('history', 'আগের অসুখ', 'Medical history')}
      <h3>{t('কে জানাচ্ছেন', 'Reported by')}</h3><div className="fields">{text('reporter', 'নাম', 'Name')}{text('phone', 'ফোন', 'Phone')}</div><Problem error={work.error} />
    </Dialog>
  )
}
