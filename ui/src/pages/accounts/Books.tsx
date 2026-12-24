import { useRef, useState } from 'react'
import { call, get, post } from '../../lib/api'
import { date, monthName, n, percent, t, taka, time } from '../../lib/lang'
import { may, useSession } from '../../lib/session'
import { ask, Btn, Check, Choose, Dialog, Empty, Field, Go, Head, Money, Percent, Pick, Problem, say, Show, Table, Text, useLoad, useWork } from '../../ui/kit'
import { type Account, Day, Downloads, FromAccount, Period, type Sheet, Sheets, today, usePeriod } from '../../ui/more'

// ---------------------------------------------------------------------- F090, F096: bank and MFS

const kindName = (k: string) => ({ drawer: t('ক্যাশ বাক্স', 'Drawer'), cash: t('সিন্দুক', 'Safe'), bank: t('ব্যাংক', 'Bank'), mfs: 'MFS', card: t('কার্ড', 'Card') })[k] ?? k
interface BookLine { id: number; day: string; amount: number; bn: string; en: string; note: string | null; by: string | null; matched: number | null }

export function MoneyPlaces() {
  const of = useLoad<{ accounts: Account[] }>('accounts')
  const [open, setOpen] = useState<number | null>(null)
  const [dialog, setDialog] = useState<'move' | 'owner' | 'before' | 'new' | null>(null)
  const done = () => { setDialog(null); of.again() }
  const all = of.data?.accounts ?? []
  return (
    <div className="page">
      <Head title={t('টাকা কোথায় আছে', 'Where the money is')} note={of.data && taka(all.reduce((s, a) => s + (a.balance ?? 0), 0))}>{may('books') && <><Btn onClick={() => setDialog('before')}>{t('শুরুর বাকি ও দেনা', 'Opening dues')}</Btn><Btn onClick={() => setDialog('owner')}>{t('মালিকের টাকা', "Owner's money")}</Btn><Btn onClick={() => setDialog('new')}>{t('নতুন অ্যাকাউন্ট', 'New account')}</Btn><Btn main onClick={() => setDialog('move')}>{t('টাকা সরান', 'Move money')}</Btn></>}</Head>
      <Show of={of}>{() => <div className={open ? 'two' : ''} style={open ? { gridTemplateColumns: 'minmax(0, 1fr) minmax(420px, 1.4fr)' } : undefined}>
        <Table head={[t('কোথায়', 'Where'), ...(open ? [] : [t('নম্বর', 'Number'), { n: t('খরচ কাটে', 'Fee') }]), { n: t('আছে', 'Balance') }]}>{all.map((a) => <Go key={a.id} selected={a.id === open} onOpen={() => setOpen(a.id === open ? null : a.id)}><td>{a.name}<div className="small soft">{kindName(a.kind)}{!a.active && t(', বন্ধ', ', off')}</div></td>{!open && <><td>{a.number}</td><td className="num">{a.fee_bp ? percent(a.fee_bp) : ''}</td></>}<td className="num strong">{taka(a.balance ?? 0)}</td></Go>)}</Table>
        {open && <Lines key={open} a={all.find((a) => a.id === open)!} onClose={() => setOpen(null)} again={of.again} />}</div>}</Show>
      {dialog === 'move' && <Move list={all} onClose={() => setDialog(null)} onDone={done} />}
      {dialog === 'owner' && <OwnerMoney onClose={() => setDialog(null)} onDone={done} />}
      {dialog === 'before' && <Before onClose={() => setDialog(null)} onDone={done} />}
      {dialog === 'new' && <EditAccount onClose={() => setDialog(null)} onDone={done} />}
    </div>
  )
}

function Lines({ a, onClose, again }: { a: Account; onClose: () => void; again: () => void }) {
  const of = useLoad<{ lines: BookLine[] }>(`accounts/${a.id}/lines`)
  const [tab, setTab] = useState<'lines' | 'match'>('lines')
  const [edit, setEdit] = useState(false)
  const more = async () => { const d = of.data!; const next = await get(`accounts/${a.id}/lines`, { before: d.lines.at(-1)!.id }); of.set({ ...d, lines: [...d.lines, ...next.lines] }) }
  return (
    <aside className="sheet">
      <div className="sheet-head row wrap"><span className="grow">{a.name}</span>{['bank', 'mfs', 'card'].includes(a.kind) && <Pick label={t('দেখান', 'Show')} value={tab} onChange={setTab} of={[['lines', t('লেনদেন', 'Entries')], ['match', t('স্টেটমেন্ট মেলান', 'Match a statement')]]} />}{may('books') && <Btn small onClick={() => setEdit(true)}>{t('বদলান', 'Change')}</Btn>}<button className="x" aria-label={t('বন্ধ করুন', 'Close')} onClick={onClose}>×</button></div>
      {tab === 'match' ? <Match a={a} again={() => { of.again(); again() }} /> : <Show of={of}>{(d) => (!d.lines.length ? <p className="pad soft">{t('এখনো কোনো লেনদেন নেই।', 'No entry yet.')}</p> : <><div className="table" style={{ border: 0 }}><table><tbody>{d.lines.map((l) => <tr key={l.id}><td className="small">{date(l.day)}</td><td>{t(l.bn, l.en)}<div className="small soft">{[l.note, l.by].filter(Boolean).join(', ')}</div></td><td className="num">{l.amount > 0 ? '+' : ''}{taka(l.amount)}</td></tr>)}</tbody></table></div>{d.lines.length % 100 === 0 && <div className="pad"><Btn onClick={more}>{t('আরও আগের', 'Earlier')}</Btn></div>}</>)}</Show>}
      {edit && <EditAccount a={a} onClose={() => setEdit(false)} onDone={() => { setEdit(false); again() }} />}
    </aside>
  )
}

interface Loose { statement: { id: number; day: string; amount: number; text: string }[]; books: { id: number; day: string; amount: number; bn?: string; en?: string; type: string; note: string | null }[] }
function Match({ a, again }: { a: Account; again: () => void }) {
  const of = useLoad<Loose>(`accounts/${a.id}/unmatched`)
  const [order, setOrder] = useState<'one' | 'out_in' | 'in_out'>('out_in')
  const [at, setAt] = useState<number | null>(null)
  const pick = useRef<HTMLInputElement>(null)
  const work = useWork()
  const send = (f?: File) => f && work.run(async () => { const form = new FormData(); form.append('file', f); form.append('order', order); const x = await call<Loose & { added: number; matched: number }>('POST', `accounts/${a.id}/statement`, form, 60); of.set(x); say(t(`${n(x.added)}টি লাইন এলো, ${n(x.matched)}টি নিজে মিলেছে।`, `${x.added} lines came, ${x.matched} matched by themselves.`)); if (pick.current) pick.current.value = '' })
  const match = (body: object) => work.run(async () => { await post('accounts/match', body); setAt(null); of.again(); again() })
  return (
    <div className="pad col">
      {may('books') && <div className="row wrap" style={{ alignItems: 'end' }}><Field label={t('ফাইলে টাকার কলাম', 'Amount columns in the file')}><Choose value={order} onChange={setOrder} of={[['out_in', t('আগে তোলা, পরে জমা', 'Withdrawal, then deposit')], ['in_out', t('আগে জমা, পরে তোলা', 'Deposit, then withdrawal')], ['one', t('একটিই কলাম, বিয়োগসহ', 'One column with minus')]]} /></Field><input ref={pick} type="file" hidden accept=".xlsx,.csv" onChange={(e) => send(e.target.files?.[0])} /><Btn onClick={() => pick.current?.click()} disabled={work.busy}>{t('স্টেটমেন্ট দিন (Excel, CSV)', 'Give the statement (Excel, CSV)')}</Btn></div>}
      <Problem error={work.error} />
      <Show of={of} rows={3}>{(d) => (!d.statement.length ? <p className="soft">{t('স্টেটমেন্টের সব লাইন মিলে গেছে, বা এখনো কোনো স্টেটমেন্ট দেওয়া হয়নি।', 'All lines agree, or no statement was given yet.')}</p> : <><p>{t(`${n(d.statement.length)}টি লাইন খাতায় মেলেনি। একটি বাছুন, তারপর খাতার লাইন বাছুন।`, `${d.statement.length} lines are not in the books. Choose one, then its line in the books.`)}</p>
        <div className="half" style={{ gridTemplateColumns: '1fr 1fr' }}><div><h3>{t('স্টেটমেন্টে', 'Statement')}</h3>{d.statement.map((s) => <button key={s.id} type="button" className="lane-card" aria-pressed={at === s.id} onClick={() => setAt(at === s.id ? null : s.id)}><span className="row"><span className="small">{date(s.day)}</span><b className="end">{taka(s.amount)}</b></span><span className="small soft">{s.text}</span></button>)}</div>
          <div><h3>{t('খাতায়', 'Books')}</h3>{at === null ? <p className="soft small">{t('আগে বাঁ পাশ থেকে একটি লাইন বাছুন।', 'First choose a line on the left.')}</p> : (() => { const s = d.statement.find((x) => x.id === at)!; const near = d.books.slice().sort((x, y) => Math.abs(x.amount - s.amount) - Math.abs(y.amount - s.amount)).slice(0, 12); return <>{near.map((b) => <button key={b.id} type="button" className="lane-card" onClick={() => match({ statement: at, line: b.id })}><span className="row"><span className="small">{date(b.day)}</span><b className="end">{taka(b.amount)}</b></span><span className="small soft">{t(b.bn ?? b.type, b.en ?? b.type)} {b.note}</span></button>)}<Btn onClick={() => match({ statement: at, write: true })}>{s.amount < 0 ? t('খাতায় নেই, ব্যাংকের খরচ লিখুন', 'Not in the books: write as a bank charge') : t('খাতায় নেই, অন্য আয় লিখুন', 'Not in the books: write as other income')}</Btn></> })()}</div></div></>)}</Show>
    </div>
  )
}

function EditAccount({ a, onClose, onDone }: { a?: Account; onClose: () => void; onDone: () => void }) {
  const [f, setF] = useState({ kind: a?.kind ?? 'bank', method: a?.method ?? 'bkash', name: a?.name ?? '', number: a?.number ?? '', fee_bp: (a?.fee_bp ?? 0) as number | null, active: !!(a?.active ?? 1) })
  const work = useWork()
  return (
    <Dialog title={a ? a.name : t('নতুন অ্যাকাউন্ট', 'New account')} onClose={onClose} onSubmit={() => work.run(async () => { await post('accounts', { id: a?.id, ...f, fee_bp: f.fee_bp ?? 0 }); onDone() })} foot={<Btn main type="submit" disabled={!f.name.trim() || work.busy}>{t('রাখুন', 'Save')}</Btn>}>
      {!a && <div className="row wrap"><Pick label={t('ধরন', 'Kind')} value={f.kind} onChange={(kind) => setF({ ...f, kind })} of={[['bank', kindName('bank')], ['mfs', 'MFS'], ['card', kindName('card')]]} />{f.kind === 'mfs' && <Choose aria-label="MFS" value={f.method} onChange={(method) => setF({ ...f, method })} of={[['bkash', t('বিকাশ', 'bKash')], ['nagad', t('নগদ', 'Nagad')], ['rocket', t('রকেট', 'Rocket')]]} />}</div>}
      <div className="fields"><Field label={t('নাম', 'Name')}><Text value={f.name} onChange={(name) => setF({ ...f, name })} autoFocus /></Field><Field label={t('নম্বর', 'Number')}><Text value={f.number} onChange={(number) => setF({ ...f, number })} /></Field>{(a?.kind ?? f.kind) !== 'bank' && <Field label={t('প্রতি বিক্রিতে খরচ কাটে %', 'Fee on each sale %')}><Percent value={f.fee_bp} onChange={(fee_bp) => setF({ ...f, fee_bp })} /></Field>}</div>
      {a && <Check on={f.active} onChange={(active) => setF({ ...f, active })}>{t('চালু আছে', 'In use')}</Check>}<Problem error={work.error} />
    </Dialog>
  )
}
function Move({ list, onClose, onDone }: { list: Account[]; onClose: () => void; onDone: () => void }) {
  const live = list.filter((a) => a.active)
  const [f, setF] = useState({ from: live[0]?.id ?? 0, to: live.find((a) => a.kind === 'bank')?.id ?? live[1]?.id ?? 0, amount: null as number | null, charge: null as number | null, note: '' })
  const work = useWork()
  const of = live.map((a) => [a.id, `${a.name} (${taka(a.balance ?? 0)})`] as [number, string])
  return (
    <Dialog title={t('টাকা সরান', 'Move money')} onClose={onClose} onSubmit={() => work.run(async () => { await post('accounts/move', { ...f, charge: f.charge ?? 0 }); say(t('সরানো হলো।', 'Moved.')); onDone() })} foot={<Btn main type="submit" disabled={!f.amount || f.from === f.to || work.busy}>{t('সরান', 'Move')}</Btn>}>
      <div className="fields"><Field label={t('কোথা থেকে', 'From')}><Choose value={f.from} onChange={(from) => setF({ ...f, from })} of={of} /></Field><Field label={t('কোথায়', 'To')}><Choose value={f.to} onChange={(to) => setF({ ...f, to })} of={of} /></Field><Field label={t('কত', 'Amount')}><Money value={f.amount} onChange={(amount) => setF({ ...f, amount })} autoFocus /></Field><Field label={t('খরচ (ক্যাশ আউট, ব্যাংক)', 'Charge')}><Money value={f.charge} onChange={(charge) => setF({ ...f, charge })} /></Field></div><Field label={t('মন্তব্য', 'Note')}><Text value={f.note} onChange={(note) => setF({ ...f, note })} /></Field><Problem error={work.error} />
    </Dialog>
  )
}
function OwnerMoney({ onClose, onDone }: { onClose: () => void; onDone: () => void }) {
  const [what, setWhat] = useState('draw')
  const [amount, setAmount] = useState<number | null>(null)
  const [account, setAccount] = useState<number | null>(null)
  const [note, setNote] = useState('')
  const work = useWork()
  return (
    <Dialog title={t('মালিকের টাকা', "Owner's money")} onClose={onClose} onSubmit={() => work.run(async () => { await post('owner-money', { what, amount, money_account_id: account, note }); onDone() })} foot={<Btn main type="submit" disabled={!amount || work.busy}>{t('খাতায় তুলুন', 'Write it down')}</Btn>}>
      <Pick label={t('কী', 'What')} value={what} onChange={setWhat} of={[['draw', t('তুললাম', 'Taken out')], ['capital', t('মূলধন দিলাম', 'Put in')], ['loan', t('ধার নিলাম', 'Borrowed')], ['repay', t('ধার শোধ', 'Repaid')]]} />
      <p className="small soft">{t('এগুলো লাভ বা খরচ নয়, তাই লাভের হিসাবে আসে না।', 'None of these is profit or expense, so the profit does not change.')}</p>
      <div className="fields"><Field label={t('কত', 'Amount')}><Money value={amount} onChange={setAmount} autoFocus /></Field><FromAccount value={account} onChange={setAccount} label={['draw', 'repay'].includes(what) ? undefined : t('কোথায় রাখলেন', 'Into')} /></div><Field label={t('মন্তব্য', 'Note')}><Text value={note} onChange={setNote} /></Field><Problem error={work.error} />
    </Dialog>
  )
}
/** What was owed before the shop began to use this. */
function Before({ onClose, onDone }: { onClose: () => void; onDone: () => void }) {
  const [who, setWho] = useState<'customer' | 'supplier'>('customer')
  const people = useLoad<{ customers?: { id: number; name: string | null; phone: string | null }[]; suppliers?: { id: number; name: string }[] }>(who === 'customer' ? 'customers' : 'suppliers')
  const [id, setId] = useState(0)
  const [amount, setAmount] = useState<number | null>(null)
  const [day, setDay] = useState<string | null>(today())
  const work = useWork()
  const list = (who === 'customer' ? people.data?.customers : people.data?.suppliers) ?? []
  return (
    <Dialog title={t('শুরুর বাকি ও দেনা', 'Opening dues')} onClose={onClose} onSubmit={() => work.run(async () => { await post('before', { who, id, amount, day }); say(t('লেখা হলো।', 'Written.')); onDone() })} foot={<Btn main type="submit" disabled={!id || !amount || !day || work.busy}>{t('খাতায় তুলুন', 'Write it down')}</Btn>}>
      <p className="small soft">{t('এই সফটওয়্যার শুরুর আগের পাওনা ও দেনা। অনেক হলে Excel থেকে একবারে আনুন।', 'What was owed before starting here. Many at once come from Excel.')}</p>
      <Pick label={t('কার', 'Whose')} value={who} onChange={(w) => { setWho(w); setId(0) }} of={[['customer', t('ক্রেতার কাছে পাব', 'A customer owes')], ['supplier', t('কোম্পানিকে দেব', 'We owe a supplier')]]} />
      <Field label={t('নাম', 'Name')}><Choose value={id} onChange={setId} of={[[0, t('বাছুন', 'Choose')], ...list.map((x) => [x.id, `${x.name ?? ''}${'phone' in x && x.phone ? ` ${n(x.phone)}` : ''}`] as [number, string])]} /></Field><div className="fields"><Field label={t('কত', 'Amount')}><Money value={amount} onChange={setAmount} /></Field><Field label={t('কবে থেকে', 'Since')}><Day value={day} onChange={setDay} /></Field></div><Problem error={work.error} />
    </Dialog>
  )
}

// ---------------------------------------------------------------------- F093, F094

interface P { sales: number; discounts: number; returns: number; rounding: number; cost: number; expiry: number; losses: number; claims_lost: number; cash_short: number; other_income: number; expenses: number; expense_list: { code: string; bn: string; en: string; amount: number }[]; gross: number; net: number }
/** From sales down to what is really left, one step under the other, all on one scale. */
export function Profit() {
  const d = today()
  const [p, setP] = useState({ from: `${d.slice(0, 7)}-01`, to: d })
  const many = useSession((s) => s.me!.branches.length > 1)
  const [branch, setBranch] = useState(many ? 'all' : 'one')
  const of = useLoad<P>('profit', { ...p, branch: branch === 'all' ? 'all' : undefined })
  return (
    <div className="page">
      <Head title={t('আসল লাভ', 'Real profit')} note={t('মেয়াদ, ভাঙা, কম পাওয়া দাবি আর খরচ বাদ দিয়ে', 'After expiry, breakage, claims not paid and expenses')}>{many && <Pick label={t('শাখা', 'Branch')} value={branch} onChange={setBranch} of={[['one', t('এই শাখা', 'This branch')], ['all', t('সব শাখা', 'All branches')]]} />}<Period from={p.from} to={p.to} onChange={(from, to) => setP({ from, to })} /></Head>
      <Show of={of}>{(x) => {
        if (!x.sales && !x.expenses && !x.expiry && !x.cost) return <Empty title={t('এই সময়ে কোনো হিসাব নেই', 'Nothing in this period')} />
        const steps: { name: string; amount: number; how: string; sum?: boolean; sub?: { name: string; amount: number }[] }[] = [
          { name: t('বিক্রি', 'Sales'), amount: x.sales, how: t('প্রতিটি মেমোর MRP যোগ করে, ছাড়ের আগে।', 'The MRP of every memo, before discounts.'), sum: true }, { name: t('ছাড়', 'Discounts'), amount: -x.discounts, how: t('লাইনে ও বিলে দেওয়া সব ছাড়।', 'All discounts on lines and bills.') }, { name: t('ফেরত', 'Returns'), amount: -x.returns, how: t('ফেরত ও বাতিল মেমোর টাকা।', 'Money of returned and cancelled memos.') }, { name: t('গোল করা', 'Rounding'), amount: x.rounding, how: t('খুচরা না থাকায় মেমো যত গোল করা হয়েছে।', 'What memos were rounded by.') }, { name: t('মালের কেনা দাম', 'Cost of goods'), amount: -x.cost, how: t('যে ব্যাচ বিক্রি হয়েছে ঠিক সেই ব্যাচের কেনা দাম, ফ্রি মাল ধরে।', 'What the very batch that was sold had cost, free goods counted.') },
          { name: t('বিক্রি থেকে লাভ', 'Profit on sales'), amount: x.gross, how: t('বিক্রি থেকে ছাড়, ফেরত ও কেনা দাম বাদ।', 'Sales less discounts, returns and cost.'), sum: true }, { name: t('মেয়াদ শেষের ক্ষতি', 'Expired'), amount: -x.expiry, how: t('মেয়াদ শেষ হয়ে ধ্বংস করা মালের কেনা দাম।', 'The cost of expired goods destroyed.') }, { name: t('ভাঙা, হারানো, নষ্ট', 'Broken, lost, spoilt'), amount: -x.losses, how: t('গণনায় কম পাওয়া, ভাঙা ও নষ্ট মালের কেনা দাম।', 'The cost of what was missing, broken or spoilt.') }, { name: t('কোম্পানি যে দাবি দেয়নি', 'Claims not paid'), amount: -x.claims_lost, how: t('ফেরত দেওয়া মালের যত টাকা কোম্পানি মানেনি।', 'What the companies did not grant on returned goods.') }, { name: t('ক্যাশে কম', 'Cash short'), amount: -x.cash_short, how: t('শিফট ও দিন বন্ধের সময় গুনে যত কম পাওয়া গেছে, বেশি বাদ দিয়ে।', 'What was missing when shifts and days were closed, less what was over.') }, { name: t('অন্য আয় ও আগাম ছাড়', 'Other income'), amount: x.other_income, how: t('আগাম টাকা দেওয়ায় কোম্পানির ছাড় ও ব্যাংকের আয়।', 'Early payment discounts and income at the bank.') },
          { name: t('খরচ', 'Expenses'), amount: -x.expenses, how: t('খরচের পাতা ও বেতনে যা লেখা হয়েছে।', 'What is written under expenses and wages.'), sub: x.expense_list.map((e) => ({ name: t(e.bn, e.en), amount: e.amount })) }, { name: x.net < 0 ? t('আসলে ক্ষতি', 'Real loss') : t('আসলে হাতে রইল', 'Really left'), amount: x.net, how: t('ওপরের সব যোগ-বিয়োগের ফল। মালিকের তোলা টাকা এতে নেই।', 'The result of all above. What the owner took is not in it.'), sum: true }]
        const most = Math.max(1, x.sales, Math.abs(x.gross), Math.abs(x.net))
        let run = 0
        return <div className="sheet pad falls" role="table">{steps.filter((s) => s.sum || s.amount).map((s) => { const start = s.sum ? 0 : run; const end = s.sum ? s.amount : run + s.amount; run = end; const [a, b] = [Math.min(start, end), Math.max(start, end)]; return <div role="row" key={s.name} className={s.sum ? 'sum' : ''} title={`${s.name}: ${taka(s.amount)}`}><span role="cell"><details><summary>{s.name}</summary><span className="small soft">{s.how}</span>{s.sub?.map((e) => <div key={e.name} className="row small"><span className="grow">{e.name}</span>{taka(e.amount)}</div>)}</details></span><span role="cell" className="falls-track"><i style={{ left: `${(Math.max(0, a) / most) * 100}%`, width: `${Math.max(0.3, ((b - Math.max(0, a)) / most) * 100)}%` }} /></span><span role="cell" className={`num ${s.sum && s.amount < 0 ? 'red' : ''}`}>{taka(s.amount)}</span><span role="cell" className="num small soft">{x.sales > 0 && percent(Math.round((s.amount / x.sales) * 10000))}</span></div> })}</div>
      }}</Show>
    </div>
  )
}

export function Ledger() {
  const p = usePeriod(31)
  const many = useSession((s) => s.me!.branches.length > 1)
  const [all, setAll] = useState(false)
  const [journal, setJournal] = useState(false)
  const q = { from: p.from, to: p.to, ...(all ? { branch: 'all' } : {}), ...(journal ? { journal: 1 } : {}) }
  const of = useLoad<{ sheets: Sheet[] }>('ledger', q)
  return (
    <div className="page">
      <Head title={t('খাতা', 'Books')} note={t('হিসাবরক্ষকের জন্য: প্রতিটি হিসাবের যোগফল ও দুই পাশের লেখা', 'For the accountant: the balance of each account and both sides of each entry')}><Period from={p.from} to={p.to} onChange={p.set} />{many && <Check on={all} onChange={setAll}>{t('সব শাখা', 'All branches')}</Check>}<Check on={journal} onChange={setJournal}>{t('প্রতিটি লেখা', 'Every entry')}</Check><Downloads path="ledger" query={Object.entries(q).map(([k, v]) => `&${k}=${v}`).join('')} /></Head>
      <Sheets of={of} />
    </div>
  )
}

// ---------------------------------------------------------------------- F104: wages

interface W { id: number; name: string; salary: number; sales: number; bonus: number; owes: number; days: number; leave: number; paid: { paid: number; advance: number; cut: number; at: string } | null }
export function Wages() {
  const now = today().slice(0, 7)
  const months = Array.from({ length: 12 }, (_, i) => { const [y, m] = now.split('-').map(Number); const d = new Date(Date.UTC(y, m - 1 - i, 1)); return d.toISOString().slice(0, 7) })
  const [month, setMonth] = useState(Number(today().slice(8)) > 20 ? months[0] : months[1])
  const of = useLoad<{ bonus_bp: number; staff: W[] }>('wages', { month })
  const [pay, setPay] = useState<W | null>(null)
  const [advance, setAdvance] = useState<W | null>(null)
  const done = () => { setPay(null); setAdvance(null); of.again() }
  return (
    <div className="page">
      <Head title={t('বেতন', 'Wages')} note={!!of.data?.bonus_bp && t(`শুধু OTC পণ্যের বিক্রিতে ${percent(of.data.bonus_bp)} বোনাস`, `${percent(of.data.bonus_bp)} bonus, on OTC goods only`)}><Choose aria-label={t('মাস', 'Month')} value={month} onChange={setMonth} of={months.map((m) => [m, monthName(m)] as [string, string])} /></Head>
      <Show of={of}>{(d) => <Table head={[t('কর্মী', 'Staff'), { n: t('এসেছেন', 'Days') }, { n: t('ছুটি', 'Leave') }, { n: t('বেতন', 'Salary') }, { n: t('বোনাস', 'Bonus') }, { n: t('অগ্রিম নেওয়া', 'Advance') }, '']}>{d.staff.map((s) => <tr key={s.id}><td>{s.name}</td><td className="num">{n(s.days)}</td><td className="num">{s.leave ? n(s.leave) : ''}</td><td className="num">{s.salary ? taka(s.salary) : <span className="soft">{t('লেখা নেই', 'not set')}</span>}</td><td className="num">{s.bonus ? taka(s.bonus) : ''}</td><td className={`num ${s.owes ? 'amber' : ''}`}>{s.owes ? taka(s.owes) : ''}</td><td className="num">{s.paid ? <>{t('দেওয়া হয়েছে', 'Paid')} <b>{taka(s.paid.paid)}</b><div className="small soft">{time(s.paid.at)}</div></> : <span className="row" style={{ justifyContent: 'flex-end' }}><Btn small bare onClick={() => setAdvance(s)}>{t('অগ্রিম', 'Advance')}</Btn><Btn small disabled={!s.salary && !s.bonus} onClick={() => setPay(s)}>{t('বেতন দিন', 'Pay')}</Btn></span>}</td></tr>)}</Table>}</Show>
      {pay && <PayWage w={pay} month={month} onClose={() => setPay(null)} onDone={done} />}
      {advance && <Advance w={advance} onClose={() => setAdvance(null)} onDone={done} />}
    </div>
  )
}
function PayWage({ w, month, onClose, onDone }: { w: W; month: string; onClose: () => void; onDone: () => void }) {
  const [bonus, setBonus] = useState<number | null>(w.bonus)
  const [advance, setAdvance] = useState<number | null>(Math.min(w.owes, w.salary))
  const [cut, setCut] = useState<number | null>(null)
  const [account, setAccount] = useState<number | null>(null)
  const work = useWork()
  const paid = w.salary + (bonus ?? 0) - (advance ?? 0) - (cut ?? 0)
  const save = async () => { if (await ask({ title: t(`${w.name}: ${taka(paid)} দেবেন?`, `Pay ${w.name} ${taka(paid)}?`), text: monthName(month), yes: t('দেওয়া হলো', 'Paid') })) await work.run(async () => { await post('wages', { staff_id: w.id, month, bonus, advance, cut, money_account_id: account }); onDone() }) }
  return (
    <Dialog title={`${w.name}, ${monthName(month)}`} onClose={onClose} onSubmit={save} foot={<Btn main type="submit" disabled={paid < 0 || work.busy}>{taka(paid)} {t('দিন', 'to pay')}</Btn>}>
      <div className="row"><span className="grow">{t('বেতন', 'Salary')}</span><b>{taka(w.salary)}</b></div><div className="fields"><Field label={t('বোনাস', 'Bonus')}><Money value={bonus} onChange={setBonus} /></Field><Field label={t('অগ্রিম থেকে কাটা', 'Less advance')} hint={w.owes ? `${t('বাকি', 'left')} ${taka(w.owes)}` : undefined}><Money value={advance} onChange={setAdvance} /></Field><Field label={t('অন্য কাটা', 'Other cut')}><Money value={cut} onChange={setCut} /></Field></div><FromAccount value={account} onChange={setAccount} /><Problem error={work.error} />
    </Dialog>
  )
}
function Advance({ w, onClose, onDone }: { w: W; onClose: () => void; onDone: () => void }) {
  const [amount, setAmount] = useState<number | null>(null)
  const [account, setAccount] = useState<number | null>(null)
  const work = useWork()
  return <Dialog title={t(`${w.name}-কে অগ্রিম`, `Advance to ${w.name}`)} onClose={onClose} onSubmit={() => work.run(async () => { await post('wages/advance', { staff_id: w.id, amount, money_account_id: account }); onDone() })} foot={<Btn main type="submit" disabled={!amount || work.busy}>{t('দেওয়া হলো', 'Paid')}</Btn>}><Field label={t('কত', 'Amount')}><Money value={amount} onChange={setAmount} autoFocus /></Field><FromAccount value={account} onChange={setAccount} /><Problem error={work.error} /></Dialog>
}
