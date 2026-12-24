import { useEffect, useRef, useState } from 'react'
import { readCode } from '../../domain/scan'
import type { BillView } from '../../lib/bills'
import { codes } from '../../lib/data'
import { t } from '../../lib/lang'
import { sound } from '../../lib/sound'
import { Drug } from '../../ui/Drug'
import { Btn, Dialog } from '../../ui/kit'

/** F048: every pack is scanned before it goes in the bag. A wrong medicine or batch stops. */
export function ScanCheck({ view, onClose, onDone }: { view: BillView; onClose: () => void; onDone: () => void }) {
  const [seen, setSeen] = useState<number[]>([])
  const [wrong, setWrong] = useState('')
  const [text, setText] = useState('')
  const input = useRef<HTMLInputElement>(null)
  const lines = view.lines.filter((l) => l.product.kind !== 'service')
  const known = new Set(codes.values())
  const left = lines.filter((l) => !seen.includes(l.product.id) && known.has(l.product.id))
  useEffect(() => { if (!left.length) onDone() }, [left.length])
  const read = () => {
    const scan = readCode(text)
    setText('')
    const line = lines.find((l) => l.product.id === (codes.get(scan.code) ?? codes.get(scan.gtin ?? '')))
    if (!line) { sound('stop'); return setWrong(t('এই প্যাকেট বিলে নেই। ব্যাগে দেবেন না।', 'This pack is not on the bill. Do not put it in the bag.')) }
    if (scan.batch && !line.parts.some((p) => p.batch?.batch_no === scan.batch)) { sound('stop'); return setWrong(t(`${line.product.name}: বিলে ব্যাচ ${line.parts[0]?.batch?.batch_no}, হাতে ${scan.batch}।`, `${line.product.name}: the bill has batch ${line.parts[0]?.batch?.batch_no}, this one is ${scan.batch}.`)) }
    sound('ok')
    setWrong('')
    setSeen([...seen, line.product.id])
  }
  return (
    <Dialog title={t('প্যাকেট মিলিয়ে নিন', 'Check the packs')} onClose={onClose} onSubmit={read}>
      <input ref={input} className="input" autoFocus value={text} onChange={(e) => setText(e.target.value)} placeholder={t('প্যাকেট স্ক্যান করুন', 'Scan the pack')} aria-label={t('প্যাকেট স্ক্যান করুন', 'Scan the pack')} />
      {wrong && <div className="warn stop" role="alert">{wrong}</div>}
      {lines.map((l) => <div key={l.line.id} className="row"><span className="grow"><Drug p={l.product} /></span>{seen.includes(l.product.id) ? <span className="soft">{t('মিলেছে', 'matches')}</span> : known.has(l.product.id) ? <Btn small bare onClick={() => setSeen([...seen, l.product.id])}>{t('চোখে দেখে মিলিয়েছি', 'Checked by eye')}</Btn> : <span className="small soft">{t('বারকোড নেই', 'no barcode')}</span>}</div>)}
    </Dialog>
  )
}
