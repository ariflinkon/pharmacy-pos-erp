import { n, showQty, t } from '../lib/lang'

const CAPSULE = ['capsule', 'suppository']
const BOTTLE = ['syrup', 'suspension', 'drops', 'solution', 'lotion', 'spray', 'inhaler']
const TUBE = ['cream', 'ointment', 'gel']

interface Piece { x: number; y: number }
/** Two rows as on most strips, one row for four or fewer. */
function places(size: number, capsule: boolean) {
  const rows = size <= 4 ? 1 : 2
  const cols = Math.ceil(size / rows)
  const [w, h] = capsule ? [15, 29] : [21, 21]
  const cells: Piece[] = Array.from({ length: size }, (_, i) => ({ x: 8 + (i % cols) * (w + 6), y: 8 + Math.floor(i / cols) * (h + 7) }))
  return { cells, w, h, width: 10 + cols * (w + 6), height: 9 + rows * (h + 7) }
}

/** One strip: how many cells are taken now, and how many were cut away before. */
function One({ size, take, gone, capsule, label }: { size: number; take: number; gone: number; capsule: boolean; label: string }) {
  const { cells, w, h, width, height } = places(size, capsule)
  return (
    <figure className="strip">
      <svg width={width} viewBox={`0 0 ${width} ${height}`} role="img" aria-label={label}>
        <rect className="foil" x=".5" y=".5" width={width - 1} height={height - 1} rx="4" />
        {cells.map((c, i) => {
          const state = i < gone ? 'gone' : i < gone + take ? 'take' : ''
          return <rect key={i} className={`cell ${state}`} style={state === 'take' ? { transitionDelay: `${Math.min(i, 12) * 8}ms` } : undefined} x={c.x} y={c.y} width={w} height={h} rx={capsule ? w / 2 : w / 2} />
        })}
        {cells.length > 4 && <path className="seam" d={`M4 ${height / 2}H${width - 4}`} />}
      </svg>
      <figcaption>{label}</figcaption>
    </figure>
  )
}

const SHAPES: Record<string, string> = {
  bottle: 'M14 3h12v8l5 7v35a4 4 0 0 1-4 4H13a4 4 0 0 1-4-4V18l5-7z', vial: 'M13 3h14v7h-2v5l5 5v33a4 4 0 0 1-4 4H14a4 4 0 0 1-4-4V20l5-5v-5h-2z', tube: 'M9 5h22l-4 40H13zM15 45h10v10H15z', pack: 'M7 8h26v46H7zM7 16h26',
}

/** The real strip in front of the seller: 13 fills one strip and three cells of the next. */
export function StripView({ qty, strip, form, loose = 0, breakable = true }: { qty: number; strip: number; form: string; loose?: number; breakable?: boolean }) {
  if (strip <= 1 || !breakable) {
    const shape = BOTTLE.includes(form) ? 'bottle' : TUBE.includes(form) ? 'tube' : ['vial', 'injection', 'pen'].includes(form) ? 'vial' : 'pack'
    const units = strip > 1 ? Math.ceil(qty / strip) : qty
    return (
      <div className="strips" aria-label={showQty(qty, strip, form)}>
        {Array.from({ length: Math.min(units, 6) }, (_, i) => <figure className="strip" key={i}><svg width="40" viewBox="0 0 40 60" aria-hidden><path className="cell take" d={SHAPES[shape]} /></svg></figure>)}
        <span className="soft">{units > 6 ? `+ ${n(units - 6)}` : ''}</span>
      </div>
    )
  }
  const capsule = CAPSULE.includes(form)
  // Pieces that are already loose go first, then whole strips, and at last a strip is cut.
  const rest = qty % strip
  const fromLoose = Math.min(rest, loose)
  const cut = rest - fromLoose
  const whole = Math.floor(qty / strip)
  return (
    <div className="strips">
      {Array.from({ length: Math.min(whole, 4) }, (_, i) => <One key={`w${i}`} size={strip} take={strip} gone={0} capsule={capsule} label={t('পুরো পাতা', 'whole strip')} />)}
      {whole > 4 && <span className="strong">+ {n(whole - 4)} {t('পাতা', 'strips')}</span>}
      {loose > 0 && <One size={strip} take={fromLoose} gone={Math.max(0, strip - (loose % strip || strip))} capsule={capsule} label={fromLoose ? t(`কাটা পাতা থেকে ${n(fromLoose)}টি`, `${fromLoose} from the cut strip`) : t(`ড্রয়ারে কাটা পাতায় ${n(loose)}টি`, `${loose} loose in the drawer`)} />}
      {cut > 0 && <One size={strip} take={cut} gone={0} capsule={capsule} label={t(`নতুন পাতা কেটে ${n(cut)}টি`, `cut ${cut} from a new strip`)} />}
    </div>
  )
}
