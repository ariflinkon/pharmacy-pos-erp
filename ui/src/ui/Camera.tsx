import { useEffect, useRef, useState } from 'react'
import { t } from '../lib/lang'
import { Btn, Dialog } from './kit'

const FORMATS = ['ean_13', 'ean_8', 'upc_a', 'code_128', 'qr_code', 'data_matrix'] as const
interface Reader { detect(from: HTMLVideoElement): Promise<{ rawValue: string }[]> }

/** The reader of the phone where it has one. Everywhere else one that comes with the app, so nothing is fetched from outside. */
async function reader(): Promise<Reader> {
  const own = (window as any).BarcodeDetector
  if (own) { try { const can: string[] = await own.getSupportedFormats(); if (can.includes('data_matrix') && can.includes('ean_13')) return new own({ formats: FORMATS }) } catch { /* the other one then */ } }
  const [{ BarcodeDetector, prepareZXingModule }, wasm] = await Promise.all([import('barcode-detector/ponyfill'), import('zxing-wasm/reader/zxing_reader.wasm?url')])
  void prepareZXingModule({ overrides: { locateFile: (path: string, prefix: string) => (path.endsWith('.wasm') ? wasm.default : prefix + path) } })
  return new BarcodeDetector({ formats: [...FORMATS] })
}

/** The camera as a scanner. It stays open, so packs can be scanned one after the other. */
export function Camera({ onRead, onClose, note }: { onRead: (code: string) => void; onClose: () => void; note?: string }) {
  const video = useRef<HTMLVideoElement>(null)
  const [error, setError] = useState('')
  const read = useRef(onRead)
  read.current = onRead
  useEffect(() => {
    let on = true
    let stream: MediaStream | undefined
    const last = { code: '', at: 0 }
    void (async () => {
      try {
        stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment', width: { ideal: 1280 } }, audio: false })
        if (!on) return stream.getTracks().forEach((x) => x.stop())
        video.current!.srcObject = stream
        await video.current!.play()
        const eye = await reader()
        while (on) {
          const hit = (await eye.detect(video.current!).catch(() => []))[0]?.rawValue
          const now = Date.now()
          if (on && hit && (hit !== last.code || now - last.at > 2500)) { navigator.vibrate?.(40); read.current(hit) }
          if (hit) { last.code = hit; last.at = now }
          await new Promise((r) => setTimeout(r, 120))
        }
      } catch (e) {
        if (on) setError((e as Error).name === 'NotAllowedError' ? t('ক্যামেরার অনুমতি দেওয়া হয়নি। ফোনের সেটিংস থেকে এই অ্যাপকে ক্যামেরা দিন, বা বারকোডের সংখ্যা হাতে লিখুন।', 'The camera is not allowed. Allow it in the settings of the phone, or type the number.') : t('ক্যামেরা খোলা গেল না। বারকোডের সংখ্যা হাতে লিখুন।', 'The camera could not be opened. Type the number of the barcode.'))
      }
    })()
    return () => { on = false; stream?.getTracks().forEach((x) => x.stop()) }
  }, [])
  return (
    <Dialog title={t('বারকোড স্ক্যান করুন', 'Scan the barcode')} onClose={onClose} foot={<Btn onClick={onClose}>{t('শেষ', 'Finished')}</Btn>}>
      {error ? <p className="warn">{error}</p> : <video ref={video} className="camera" muted playsInline aria-label={t('ক্যামেরা', 'Camera')} />}
      <p className="soft">{note ?? t('প্যাকেটের দাগ বা চারকোনা কোড ফ্রেমের মাঝে ধরুন।', 'Hold the bars or the square code in the middle.')}</p>
    </Dialog>
  )
}
