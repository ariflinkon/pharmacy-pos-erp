import { type ComponentType, lazy, type LazyExoticComponent, Suspense, useEffect, useState } from 'react'
import { APP, get, post } from './lib/api'
import { finder, useData } from './lib/data'
import { n, setLang, t, time } from './lib/lang'
import { go, href, link, usePath } from './lib/route'
import { leave, may, setting, start, switchBranch, useSession } from './lib/session'
import { countOps, keepSyncing, type Op, retry, sync } from './lib/sync'
import { Counter } from './pages/Counter'
import { Door } from './pages/Door'
import { Asker, Bones, Btn, Dialog, Empty, Pick, sayError, Table, Text, Toasts } from './ui/kit'
import { Drug } from './ui/Drug'

type Page = ComponentType | LazyExoticComponent<ComponentType>
interface Tab { path: string; name: () => string; needs: string; page: Page; when?: () => boolean }
interface Place { id: string; name: () => string; tabs: Tab[] }

const of = <M extends Record<string, any>>(from: () => Promise<M>, name: keyof M) => lazy(async () => ({ default: (await from())[name] as ComponentType }))
const stock = () => import('./pages/stock/index')
const rx = () => import('./pages/rx/index')
const buy = () => import('./pages/buy/index')
const accounts = () => import('./pages/accounts/index')
const owner = () => import('./pages/owner/index')

/** Six places of work, and in each one row of pages. Never a third level. */
export const PLACES: Place[] = [
  { id: 'counter', name: () => t('কাউন্টার', 'Counter'), tabs: [
    { path: '', name: () => t('বিক্রি', 'Sell'), needs: 'sell', page: Counter },
    { path: 'cash', name: () => t('ক্যাশ ও হস্তান্তর', 'Cash desk'), needs: 'pay', page: of(() => import('./pages/counter/Cash'), 'CashDesk'), when: () => !!setting('cashier_separate') || !may('sell') },
    { path: 'bills', name: () => t('আগের বিল', 'Past bills'), needs: 'bills', page: of(() => import('./pages/counter/PastBills'), 'PastBills') },
    { path: 'wants', name: () => t('"নেই" তালিকা', 'Not here'), needs: 'stock.see', page: of(() => import('./pages/counter/Wants'), 'Wants') },
    { path: 'delivery', name: () => t('ডেলিভারি', 'Delivery'), needs: 'deliver', page: of(() => import('./pages/counter/Delivery'), 'Delivery') },
    { path: 'rides', name: () => t('আমার ডেলিভারি', 'My rides'), needs: 'ride', page: of(() => import('./pages/counter/Delivery'), 'Rides'), when: () => !may('deliver') },
  ] },
  { id: 'rx', name: () => t('প্রেসক্রিপশন', 'Prescriptions'), tabs: [
    { path: '', name: () => t('সারি', 'Queue'), needs: 'rx', page: of(rx, 'Queue') },
    { path: 'people', name: () => t('রোগী ও ক্রেতা', 'Patients'), needs: 'customers', page: of(rx, 'People') },
    { path: 'refills', name: () => t('নিয়মিত ওষুধ', 'Refills'), needs: 'customers', page: of(rx, 'Refills') },
    { path: 'registers', name: () => t('রেজিস্টার', 'Registers'), needs: 'register.see', page: of(rx, 'Registers') },
    { path: 'inspection', name: () => t('কাগজ ও পরিদর্শন', 'Papers'), needs: 'papers', page: of(rx, 'Inspection') },
    { path: 'reaction', name: () => t('বিরূপ প্রতিক্রিয়া', 'Reactions'), needs: 'rx', page: of(rx, 'Reactions') },
  ] },
  { id: 'stock', name: () => t('মজুদ', 'Stock'), tabs: [
    { path: '', name: () => t('মেয়াদের তাক', 'Expiry'), needs: 'stock.see', page: of(() => import('./pages/stock/Shelves'), 'ExpiryShelves') },
    { path: 'list', name: () => t('সব ওষুধ', 'All medicines'), needs: 'stock.see', page: of(stock, 'Products') },
    { path: 'map', name: () => t('তাকের মানচিত্র', 'Shelf map'), needs: 'stock.see', page: of(stock, 'ShelfMap') },
    { path: 'count', name: () => t('গণনা', 'Count'), needs: 'stock.count', page: of(stock, 'Count') },
    { path: 'claims', name: () => t('ফেরত ও ধ্বংস', 'Claims'), needs: 'stock.see', page: of(stock, 'Claims') },
    { path: 'transfers', name: () => t('শাখায় পাঠানো', 'Transfers'), needs: 'stock.see', page: of(stock, 'Transfers'), when: () => (useSession.getState().me?.branches.length ?? 0) > 1 },
    { path: 'fridge', name: () => t('ফ্রিজের খাতা', 'Fridge'), needs: 'stock.count', page: of(stock, 'Fridge') },
    { path: 'recalls', name: () => t('প্রত্যাহার', 'Recalls'), needs: 'stock.see', page: of(stock, 'Recalls') },
    { path: 'still', name: () => t('পড়ে থাকা মাল', 'Slow stock'), needs: 'stock.see', page: of(stock, 'Slow') },
  ] },
  { id: 'buy', name: () => t('কেনা', 'Buying'), tabs: [
    { path: '', name: () => t('কী কিনতে হবে', 'What to buy'), needs: 'buy', page: of(buy, 'ToBuy') },
    { path: 'orders', name: () => t('অর্ডার', 'Orders'), needs: 'buy.see', page: of(buy, 'Orders') },
    { path: 'take', name: () => t('মাল বুঝে নেওয়া', 'Take in goods'), needs: 'buy', page: of(buy, 'TakeIn') },
    { path: 'invoices', name: () => t('চালান', 'Invoices'), needs: 'buy.see', page: of(buy, 'Invoices') },
    { path: 'suppliers', name: () => t('কোম্পানি ও দেনা', 'Suppliers'), needs: 'buy.see', page: of(buy, 'Suppliers') },
    { path: 'prices', name: () => t('দাম বদল', 'Price changes'), needs: 'buy.see', page: of(buy, 'Prices') },
    { path: 'offers', name: () => t('ফ্রি ও বোনাস', 'Offers'), needs: 'cost', page: of(buy, 'Offers') },
  ] },
  { id: 'accounts', name: () => t('হিসাব', 'Accounts'), tabs: [
    { path: '', name: () => t('দিন বন্ধ', 'Day'), needs: 'books.see', page: of(accounts, 'Day') },
    { path: 'spend', name: () => t('খরচ', 'Expenses'), needs: 'spend', page: of(accounts, 'Expenses') },
    { path: 'dues', name: () => t('ক্রেতার বাকি', 'Customer dues'), needs: 'customers', page: of(accounts, 'Dues') },
    { path: 'money', name: () => t('ব্যাংক ও MFS', 'Bank and MFS'), needs: 'books.see', page: of(accounts, 'MoneyPlaces') },
    { path: 'profit', name: () => t('আসল লাভ', 'Real profit'), needs: 'cost', page: of(accounts, 'Profit'), when: () => may('books.see') },
    { path: 'books', name: () => t('খাতা', 'Books'), needs: 'books.see', page: of(accounts, 'Ledger') },
    { path: 'wages', name: () => t('বেতন', 'Wages'), needs: 'books', page: of(accounts, 'Wages') },
  ] },
  { id: 'owner', name: () => t('মালিক', 'Owner'), tabs: [
    { path: '', name: () => t('আজ', 'Today'), needs: 'today', page: of(owner, 'Today') },
    { path: 'approvals', name: () => t('অনুমতি', 'Approvals'), needs: 'approve', page: of(owner, 'Approvals') },
    { path: 'reports', name: () => t('রিপোর্ট', 'Reports'), needs: 'reports', page: of(owner, 'Reports') },
    { path: 'unusual', name: () => t('নজর দেওয়ার ঘটনা', 'Unusual events'), needs: 'staff.see', page: of(owner, 'Unusual') },
    { path: 'staff', name: () => t('কর্মী', 'Staff'), needs: 'staff.see', page: of(owner, 'Staff') },
    { path: 'feedback', name: () => t('মতামত', 'Feedback'), needs: 'approve', page: of(owner, 'Feedback') },
    { path: 'data', name: () => t('তথ্য আনা-নেওয়া', 'Data'), needs: 'import', page: of(owner, 'DataPage') },
    { path: 'settings', name: () => t('সেটিংস', 'Settings'), needs: 'settings', page: of(owner, 'Settings') },
  ] },
]

export const tabsOf = (p: Place) => p.tabs.filter((x) => may(x.needs) && (x.when?.() ?? true))
const full = (p: Place, x: Tab) => (x.path ? `${p.id}/${x.path}` : p.id)

export function App() {
  const state = useSession((s) => s.state)
  const path = usePath()
  const [, again] = useState(0)
  const admin = /^admin(\/|$)/.test(path)
  useEffect(() => { if (!admin) void start(); const f = () => again((x) => x + 1); addEventListener('ph-lang', f); return () => removeEventListener('ph-lang', f) }, [])
  if (path === 'screen') return <Suspense fallback={null}><CustomerScreen /></Suspense>
  if (admin) return <><Suspense fallback={<Bones />}><Admin path={path} /></Suspense><Asker /><Toasts /></>
  return <>{state === 'start' ? <Bones /> : state === 'door' ? <Door /> : <Shell path={path} />}<Asker /><Toasts /></>
}
const Admin = lazy(async () => ({ default: (await import('./pages/admin/index')).Admin }))
const CustomerScreen = of(() => import('./pages/counter/CustomerScreen'), 'CustomerScreen')
const Phone = of(() => import('./pages/phone/index'), 'Phone')

function Shell({ path }: { path: string }) {
  const s = useSession()
  const me = s.me!
  const [open, setOpen] = useState<'find' | 'news' | 'me' | 'sync' | null>(null)
  const places = PLACES.map((p) => ({ p, tabs: tabsOf(p) })).filter((x) => x.tabs.length)
  const [id, sub = ''] = path.split('/')
  const here = places.find((x) => x.p.id === id)
  const tab = here?.tabs.find((x) => x.path === sub)
  const [notices, setNotices] = useState<{ id: number; level: number; bn: string; en: string; to: string | null; at: string }[]>([])
  useEffect(() => keepSyncing(), [])
  useEffect(() => { if (id === 'm') return; if (!here && places[0]) go(full(places[0].p, places[0].tabs[0]), true); else if (here && !tab) go(full(here.p, here.tabs[0]), true) }, [path, me])
  useEffect(() => {
    const load = () => get('notices').then((a) => setNotices(a.notices), () => undefined)
    void load()
    const i = setInterval(load, 60000)
    return () => clearInterval(i)
  }, [me])
  useEffect(() => {
    const down = (e: KeyboardEvent) => {
      if (document.querySelector('dialog[open]')) return
      if (e.altKey && /^Digit[1-6]$/.test(e.code)) { const x = places.find((y) => y.p === PLACES[Number(e.code.slice(5)) - 1]); if (x) { e.preventDefault(); go(full(x.p, x.tabs[0])) } }
      if ((e.ctrlKey || e.metaKey) && e.code === 'KeyK') { e.preventDefault(); setOpen('find') }
    }
    addEventListener('keydown', down)
    return () => removeEventListener('keydown', down)
  }, [me])
  const Page = tab?.page
  const pack = me.package
  const logo = (document.documentElement.dataset.theme === 'dark' ? me.brand.pictures.dark : null) ?? me.brand.pictures.light
  return (
    <div className="shell">
      <header className="bar">
        <div className="bar-shop">{logo && <img src={logo} alt={me.brand.name} />}<span className="cut"><b className="cut">{me.shop.name}</b><span className="small soft">{me.branch.name}{me.device?.counter ? `, ${me.device.counter.name}` : ''}</span></span></div>
        <nav className="bar-places" aria-label={t('কাজের জায়গা', 'Places of work')}>{places.map(({ p, tabs }) => <a key={p.id} {...link(full(p, tabs[0]))} aria-current={p.id === id ? 'page' : undefined} title={`Alt+${PLACES.indexOf(p) + 1}`}>{p.name()}</a>)}</nav>
        <div className="bar-end">
          <button className="find" onClick={() => setOpen('find')} aria-label={t('খুঁজুন', 'Find')}><span className="word soft">{t('খুঁজুন', 'Find')}</span><kbd>Ctrl K</kbd></button>
          <button onClick={() => setOpen('sync')} aria-label={t('সংযোগের অবস্থা', 'Connection')}><i className={`sync-dot ${!s.online ? 'off' : s.waiting || s.refused ? 'wait' : ''}`} /><span className="word small">{!s.online ? t('অফলাইন', 'Offline') : s.refused ? t(`${n(s.refused)}টি আটকে আছে`, `${s.refused} stuck`) : s.waiting ? t(`${n(s.waiting)}টি যাচ্ছে`, `${s.waiting} going`) : t('সব পৌঁছেছে', 'All sent')}</span></button>
          <button onClick={() => setOpen('news')} aria-label={t('সতর্কতা', 'Notices')}><span className="word">{t('সতর্কতা', 'Notices')}</span>{notices.length > 0 ? <span className="count">{n(notices.length)}</span> : <span className="soft small">{n(0)}</span>}</button>
          <button onClick={() => setOpen('me')}><span className="cut" style={{ maxWidth: 110 }}>{me.staff.name}</span></button>
        </div>
      </header>
      <div>
        {me.shop.open && <div className="strip-note"><b>{t('নমুনা দোকান', 'Demo shop')}</b>{t('সব নাম ও ওষুধ বানানো। অন্যরাও একই দোকান দেখছেন, তাই আসল নাম বা ফোন লিখবেন না। প্রতি রাতে নতুন করে শুরু হয়।', 'Every name and medicine is invented. Others see the same shop, so write no real name or phone. It begins anew every night.')}</div>}
        {me.shop.training && <div className="strip-note"><b>{t('প্রশিক্ষণ মোড', 'Training')}</b>{t('এখানকার বিক্রি ও মজুদ আসল হিসাবে যাবে না।', 'Nothing here reaches the real books.')}<Btn small onClick={async () => { await post('training/leave'); location.href = href('') }}>{t('আসল দোকানে ফিরুন', 'Back to the real shop')}</Btn></div>}
        {pack.state === 'grace' && may('settings') && <div className="strip-note">{t(`প্যাকেজের মেয়াদ শেষ। ${time(pack.grace_until)} পর্যন্ত সব চলবে।`, `The package has ended. Everything works until ${time(pack.grace_until)}.`)}</div>}
        {!['active', 'grace', 'demo'].includes(pack.state) && <div className="strip-note stop">{t('প্যাকেজের মেয়াদ শেষ, তাই নতুন বিল বন্ধ। আগের সব তথ্য, রেজিস্টার ও পরিদর্শনের ফাইল দেখা ও নামানো যাবে।', 'The package has ended, so no new bills. All data, registers and inspection files can still be seen and downloaded.')}</div>}
        {s.refused > 0 && <div className="strip-note stop">{t(`অফলাইনের ${n(s.refused)}টি কাজ সার্ভার নেয়নি।`, `The server did not take ${s.refused} things done offline.`)}<Btn small onClick={() => setOpen('sync')}>{t('দেখুন', 'See')}</Btn></div>}
        {here && here.tabs.length > 1 && <nav className="tabs" aria-label={here.p.name()} ref={(e) => { const on = e?.querySelector<HTMLElement>('[aria-current]'); if (e && on) e.scrollLeft = on.offsetLeft - (e.clientWidth - on.offsetWidth) / 2 }}>{here.tabs.map((x) => <a key={x.path} {...link(full(here.p, x))} aria-current={x === tab ? 'page' : undefined}>{x.name()}</a>)}</nav>}
      </div>
      <main className="main" style={tab?.page === Counter ? { display: 'grid', gridTemplateRows: 'auto minmax(0, 1fr)' } : undefined}>
        <Suspense fallback={<Bones />}>{id === 'm' ? <Phone /> : Page ? <Page key={path + me.branch.id} /> : !places.length ? <Empty title={t('আপনার জন্য কোনো কাজ ঠিক করা হয়নি', 'No work has been set for you')}><p>{t('মালিককে কর্মী পেজ থেকে ভূমিকা দিতে বলুন।', 'Ask the owner to give you a role under Staff.')}</p></Empty> : null}</Suspense>
      </main>
      <nav className="bottom" aria-label={t('মোবাইলের কাজ', 'Phone work')}>
        <a {...link('counter')} aria-current={id === 'counter' ? 'page' : undefined}>{t('বিক্রি', 'Sell')}</a><a {...link('m/find')} aria-current={path === 'm/find' ? 'page' : undefined}>{t('খোঁজ', 'Find')}</a><a {...link('m/count')} aria-current={path === 'm/count' ? 'page' : undefined}>{t('গণনা', 'Count')}</a><a {...link('m/today')} aria-current={path === 'm/today' ? 'page' : undefined}>{t('আজ', 'Today')}</a>
      </nav>
      {open === 'find' && <FindAll places={places} onClose={() => setOpen(null)} />}
      {open === 'news' && <Notices list={notices} onClose={() => setOpen(null)} />}
      {open === 'sync' && <SyncState onClose={() => setOpen(null)} />}
      {open === 'me' && <MeDialog places={places} onClose={() => setOpen(null)} />}
    </div>
  )
}

type Places = { p: Place; tabs: Tab[] }[]
/** Ctrl+K: pages, medicines and memo numbers from anywhere. */
function FindAll({ places, onClose }: { places: Places; onClose: () => void }) {
  const [text, setText] = useState('')
  const low = text.trim().toLowerCase()
  const pages = low ? places.flatMap(({ p, tabs }) => tabs.map((x) => ({ to: full(p, x), name: `${p.name()}: ${x.name()}` }))).filter((x) => x.name.toLowerCase().includes(low)).slice(0, 5) : []
  const drugs = low ? finder.find(text, 6).filter((i) => i.product) : []
  const memo = /^[a-z]{1,3}-?\d+$/i.test(low)
  const open = (to: string) => { onClose(); go(to) }
  return (
    <Dialog title={t('সব জায়গায় খুঁজুন', 'Find anywhere')} onClose={onClose} onSubmit={() => { if (memo) open(`counter/bills?q=${encodeURIComponent(text.trim())}`); else if (drugs[0]) open(`stock/list?id=${drugs[0].product}`); else if (pages[0]) open(pages[0].to) }}>
      <Text value={text} onChange={setText} autoFocus placeholder={t('পেজ, ওষুধ বা মেমো নম্বর', 'A page, medicine or memo number')} aria-label={t('খুঁজুন', 'Find')} />
      <div>
        {memo && <Btn bare onClick={() => open(`counter/bills?q=${encodeURIComponent(text.trim())}`)}>{t('মেমো', 'Memo')} {text.toUpperCase()}</Btn>}
        {drugs.map((d) => <div key={d.key}><Btn bare onClick={() => open(`stock/list?id=${d.product}`)}><Drug p={d} /></Btn></div>)}
        {pages.map((x) => <div key={x.to}><Btn bare onClick={() => open(x.to)}>{x.name}</Btn></div>)}
        {low && !memo && !drugs.length && !pages.length && <p className="soft">{t('কিছু পাওয়া গেল না।', 'Nothing was found.')}</p>}
      </div>
    </Dialog>
  )
}

function Notices({ list, onClose }: { list: { id: number; level: number; bn: string; en: string; to: string | null; at: string }[]; onClose: () => void }) {
  return (
    <Dialog title={t('যা দেখা দরকার', 'What needs a look')} onClose={onClose} wide>
      {!list.length && <p className="soft">{t('এখন দেখার মতো কিছু নেই।', 'Nothing needs a look now.')}</p>}
      <div>{list.map((x) => { const inside = <><span className={`small strong ${x.level === 1 ? 'red' : x.level === 2 ? 'amber' : 'soft'}`}>{x.level === 1 ? t('এখনই', 'now') : x.level === 2 ? t('দেখুন', 'look') : t('জানুন', 'know')}</span><span>{t(x.bn, x.en)}</span><span className="small soft">{time(x.at)}</span></>; return x.to ? <a key={x.id} className="look" style={{ gridTemplateColumns: '48px minmax(0,1fr) auto' }} href={href(x.to)} onClick={(e) => { e.preventDefault(); onClose(); go(x.to!) }}>{inside}</a> : <div key={x.id} className="look" style={{ gridTemplateColumns: '48px minmax(0,1fr) auto' }}>{inside}</div> })}</div>
    </Dialog>
  )
}

const KIND: Record<string, () => string> = { sale: () => t('বিক্রি', 'Sale'), due: () => t('বাকি আদায়', 'Due paid'), opening: () => t('মজুদ বসানো', 'Opening stock'), want: () => t('"নেই" তালিকা', 'Not here'), 'shift.open': () => t('শিফট খোলা', 'Shift opened'), 'shift.close': () => t('শিফট বন্ধ', 'Shift closed'), return: () => t('ফেরত', 'Return'), count: () => t('গণনা', 'Count') }
function SyncState({ onClose }: { onClose: () => void }) {
  const s = useSession()
  const at = useData((d) => d.meta.at)
  const [ops, setOps] = useState<Op[]>([])
  useEffect(() => { void countOps().then(setOps) }, [s.waiting, s.refused])
  return (
    <Dialog title={t('সংযোগ ও জমা থাকা কাজ', 'Connection and waiting work')} wide onClose={onClose} foot={<Btn main onClick={sync}>{t('এখন পাঠান', 'Send now')}</Btn>}>
      <p>{s.online ? t('সার্ভারের সঙ্গে সংযোগ আছে।', 'Connected to the server.') : t('ইন্টারনেট নেই। বিক্রি চলবে, সব এই কম্পিউটারে জমা থাকছে।', 'No internet. Selling goes on; everything is kept on this computer.')} <span className="soft">{at > 0 && t(`শেষ মিলেছে ${time(at)}`, `Last match ${time(at)}`)}</span></p>
      {ops.length > 0 && <Table head={[t('কাজ', 'Work'), t('কোনটি', 'Which'), t('কখন', 'When'), t('অবস্থা', 'State')]}>{ops.map((o) => <tr key={o.uuid}><td>{(KIND[o.type] ?? (() => o.type))()}</td><td className="drug">{o.title}</td><td className="small">{time(o.at)}</td><td>{o.error ? <><span className="red">{t(o.error.bn, o.error.en)}</span> <Btn small onClick={() => retry(o)}>{t('আবার পাঠান', 'Send again')}</Btn></> : <span className="soft">{t('অপেক্ষায়', 'waiting')}</span>}</td></tr>)}</Table>}
      {!ops.length && <p className="soft">{t('কোনো কাজ জমা নেই।', 'Nothing is waiting.')}</p>}
    </Dialog>
  )
}

export const theme = () => (localStorage.getItem('ph.theme') as 'auto' | 'light' | 'dark') ?? 'auto'
export function setTheme(to: 'auto' | 'light' | 'dark') {
  localStorage.setItem('ph.theme', to)
  document.documentElement.dataset.theme = to === 'auto' ? (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light') : to
}
function MeDialog({ places, onClose }: { places: Places; onClose: () => void }) {
  const me = useSession((s) => s.me)!
  const [look, setLook] = useState(theme())
  const [lang, put] = useState(localStorage.getItem('ph.lang') ?? 'bn')
  return (
    <Dialog title={me.staff.name} onClose={onClose} foot={<Btn onClick={() => { onClose(); void leave().catch(sayError) }}>{t('বের হন', 'Sign out')}</Btn>}>
      {me.branches.length > 1 && <div><h3>{t('শাখা', 'Branch')}</h3><div className="row wrap">{me.branches.map((b) => <Btn key={b.id} main={b.id === me.branch.id} onClick={() => switchBranch(b.id).then(onClose)}>{b.name}</Btn>)}</div></div>}
      <div className="row wrap"><Pick label={t('ভাষা', 'Language')} value={lang as 'bn' | 'en'} onChange={(v) => { put(v); setLang(v); dispatchEvent(new Event('ph-lang')) }} of={[['bn', 'বাংলা'], ['en', 'English']]} /><Pick label={t('আলো', 'Light')} value={look} onChange={(v) => { setLook(v); setTheme(v) }} of={[['auto', t('নিজে থেকে', 'Automatic')], ['light', t('দিন', 'Day')], ['dark', t('রাত', 'Night')]]} /></div>
      <div className="row wrap"><Btn onClick={() => { onClose(); go('m/duty') }}>{t('আমার হাজিরা', 'My duty')}</Btn><Btn onClick={() => { onClose(); go('m/help') }}>{t('শর্টকাট ও সাহায্য', 'Shortcuts and help')}</Btn>{!APP && setting('customer_screen') && <Btn onClick={() => window.open(href('screen'), 'customer', 'width=900,height=600')}>{t('ক্রেতার স্ক্রিন', 'Customer screen')}</Btn>}</div>
      {innerWidth <= 720 && <div>{places.map(({ p, tabs }) => <details key={p.id} style={{ borderTop: '1px solid var(--line)' }}><summary style={{ minHeight: 48, display: 'flex', alignItems: 'center', fontWeight: 600 }}>{p.name()}</summary>{tabs.map((x) => <Btn key={x.path} bare onClick={() => { onClose(); go(full(p, x)) }}>{x.name()}</Btn>)}</details>)}</div>}
    </Dialog>
  )
}
