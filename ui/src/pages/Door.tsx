import { useEffect, useState } from 'react'
import { ApiError, APP, call, keepTokens, post, server } from '../lib/api'
import { n, t } from '../lib/lang'
import { href } from '../lib/route'
import { pinIn, start, useSession } from '../lib/session'
import { Btn, Field, Problem, Text, useWork } from '../ui/kit'

/** The owner comes from geckox.net; everybody else writes a PIN on a computer that belongs to the shop. */
export function Door() {
  const { boot, error } = useSession()
  const [who, setWho] = useState<{ id: number; name: string } | null>(null)
  const [pin, setPin] = useState('')
  const work = useWork()
  const brand = boot?.brand
  const picture = (document.documentElement.dataset.theme === 'dark' ? brand?.pictures.dark : null) ?? brand?.pictures.light
  useEffect(() => {
    if (pin.length === 6 && who) void work.run(async () => { try { await pinIn(who.id, pin) } catch (e) { setPin(''); throw e } })
  }, [pin])
  useEffect(() => {
    if (!who) return
    const down = (e: KeyboardEvent) => {
      const d = e.key.replace(/[০-৯]/, (x) => String(x.charCodeAt(0) - 0x9e6))
      if (/^\d$/.test(d)) setPin((p) => (p + d).slice(0, 6))
      if (e.key === 'Backspace') setPin((p) => p.slice(0, -1))
      if (e.key === 'Escape') setWho(null)
    }
    addEventListener('keydown', down)
    return () => removeEventListener('keydown', down)
  }, [who])
  return (
    <div className="door"><div>
      <div className="wordmark">{picture ? <img src={picture} alt={brand!.name} /> : t(brand?.name ?? '', brand?.name_en ?? '')}</div>
      <div className="sheet">
        {!boot ? <><h1>{t('সার্ভারে পৌঁছানো যাচ্ছে না', 'The server cannot be reached')}</h1><p className="soft" style={{ margin: '8px 0' }}>{error}</p>{APP && <Pair />}<Btn onClick={start}>{t('আবার চেষ্টা', 'Try again')}</Btn></>
          : boot.device ? who ? (
            <>
              <div className="row"><h1 className="grow">{who.name}</h1><Btn bare onClick={() => { setWho(null); setPin(''); work.clear() }}>{t('অন্য কেউ', 'Someone else')}</Btn></div>
              <p className="soft">{t('৬ সংখ্যার PIN লিখুন।', 'Write your 6-digit PIN.')}</p>
              <div className="pin" aria-label="PIN" role="status">{[0, 1, 2, 3, 4, 5].map((i) => <i key={i}>{i < pin.length ? '•' : ''}</i>)}</div>
              <div className="pad-keys">{['1', '2', '3', '4', '5', '6', '7', '8', '9', '', '0', '←'].map((k, i) => k === '' ? <span key={i} /> : <button key={i} disabled={work.busy} onClick={() => setPin((p) => (k === '←' ? p.slice(0, -1) : (p + k).slice(0, 6)))} aria-label={k === '←' ? t('মুছুন', 'Delete') : undefined}>{k === '←' ? k : n(k)}</button>)}</div>
              <div style={{ marginTop: 12 }}><Problem error={work.error} /></div>
            </>
          ) : (
            <>
              <h1>{boot.device.shop}</h1><p className="soft" style={{ marginBottom: 14 }}>{boot.device.branch}. {t('কে কাজ করবেন?', 'Who is working?')}</p>
              <div className="names">{boot.staff.map((s) => <button key={s.id} onClick={() => { setWho(s); setPin('') }}>{s.name}</button>)}</div>
              {!boot.staff.length && <p className="soft">{t('এখনো কারও PIN নেই। মালিক ঢুকে কর্মী পেজ থেকে PIN দিন।', 'Nobody has a PIN yet. The owner signs in and sets one under Staff.')}</p>}
              <Owner site={boot.site} />
            </>
          ) : (
            <>
              <h1>{APP ? t('ফোনটি দোকানে যুক্ত করুন', 'Pair this phone with the shop') : t('দোকানে ঢুকুন', 'Sign in to the shop')}</h1>
              <Owner site={boot.site} />
              <Pair />
              {boot.demo && !APP && <p className="small" style={{ marginTop: 14 }}><a href={href('demo')}>{t('আগে নমুনা দোকানটি চালিয়ে দেখুন', 'Try the demo shop first')}</a></p>}
            </>
          )}
        {boot?.local && !APP && <LocalDoors />}
      </div>
    </div></div>
  )
}

const Owner = ({ site }: { site: boolean }) => APP ? null : site
  ? <p style={{ marginTop: 16 }}><a className="btn main-btn" href={href('login')}>{t('মালিক হিসেবে ঢুকুন', 'Sign in as the owner')}</a></p>
  : <p className="small soft" style={{ marginTop: 16 }}>{t('মালিকের অ্যাকাউন্টের সংযোগ এখনো সেট করা হয়নি।', 'The connection for owner accounts has not been set up yet.')}</p>

function Pair() {
  const [code, setCode] = useState('')
  const [where, setWhere] = useState(server())
  const work = useWork()
  return (
    <form className="col" style={{ marginTop: 18 }} onSubmit={(e) => { e.preventDefault(); void work.run(async () => {
      if (APP) { if (!/^https:\/\//.test(where) && !/^http:\/\/(localhost|10\.|192\.168\.)/.test(where)) throw new ApiError(422, { bn: 'ঠিকানা https:// দিয়ে শুরু হবে।', en: 'The address starts with https://.' }); localStorage.setItem('ph.server', where.replace(/\/$/, '')) }
      const a = await call<{ device?: string }>('POST', 'pair', { code: code.trim(), kind: APP ? 'app' : 'web' })
      if (a.device) keepTokens({ device: a.device })
      await start()
    }) }}>
      {APP && <Field label={t('দোকানের ঠিকানা', 'Address of the shop')}><Text value={where} onChange={setWhere} placeholder="https://" inputMode="url" /></Field>}
      <Field label={t('মালিকের দেওয়া কোড', 'Code from the owner')} hint={t('মালিক → সেটিংস → যন্ত্র থেকে কোড পাওয়া যায়।', 'The code is under Owner, Settings, Devices.')}><Text value={code} onChange={setCode} autoComplete="one-time-code" inputMode="numeric" /></Field>
      <Btn type="submit" disabled={code.trim().length < 6 || work.busy}>{t('যুক্ত করুন', 'Pair')}</Btn>
      <Problem error={work.error} />
    </form>
  )
}

/** Only on a developer's computer: a door for every role of the demo shops. The server refuses it anywhere else. */
function LocalDoors() {
  const [doors, setDoors] = useState<{ shop: number; name: string; staff: { id: number; name: string; role: string }[] }[]>([])
  useEffect(() => { call('GET', 'local/doors').then((a) => setDoors(a.shops), () => undefined) }, [])
  return doors.length ? <details style={{ marginTop: 18 }}><summary className="small soft">{t('ডেমো দোকান (শুধু এই কম্পিউটারে)', 'Demo shops (on this computer only)')}</summary>{doors.map((d) => <div key={d.shop} style={{ marginTop: 8 }}><b className="small">{d.name}</b><div className="row wrap">{d.staff.map((s) => <Btn key={s.id} small onClick={async () => { await post('local/enter', { staff: s.id, shop: d.shop }); await start() }}>{s.name}, {s.role}</Btn>)}</div></div>)}</details> : null
}
