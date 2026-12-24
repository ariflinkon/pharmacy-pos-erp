import { App } from '@capacitor/app'
import { Capacitor, registerPlugin } from '@capacitor/core'
import { Share } from '@capacitor/share'

/** What a page inside an app cannot do by itself (mobile/android/.../PhonePlugin.java, mobile/ios/.../PhonePlugin.swift). */
interface Phone {
  /** The print dialogue of the phone. The page finds its fonts next to the interface. */
  print(o: { html: string; name: string }): Promise<void>
  /** Keeps the file in the cache of the app and opens it, or offers the apps that can. */
  open(o: { name: string; type: string; data: string }): Promise<void>
}
const plugin = registerPlugin<Phone>('Phone')

/** False in a browser, where the interface of the app is tested. */
export const NATIVE = Capacitor.isNativePlatform()

export const printHere = (html: string) => plugin.print({ html, name: document.title || 'memo' })
export async function openHere(blob: Blob, name: string) {
  const bytes = new Uint8Array(await blob.arrayBuffer())
  let text = ''
  for (let i = 0; i < bytes.length; i += 32768) text += String.fromCharCode(...bytes.subarray(i, i + 32768))
  await plugin.open({ name: name.replace(/[\\/:*?"<>|]+/g, '-').slice(-80), type: blob.type || 'application/octet-stream', data: btoa(text) })
}
export async function shareHere(text: string) {
  try { await Share.share({ text }) } catch { /* closed without choosing */ }
}

/** The back button of Android closes what is open, then goes back, and leaves the app only from the first page. */
export function backButton() {
  if (!NATIVE) return
  void App.addListener('backButton', ({ canGoBack }) => {
    const open = [...document.querySelectorAll<HTMLDialogElement>('dialog[open]')].at(-1)
    if (open) { if (open.dispatchEvent(new Event('cancel', { cancelable: true }))) open.close(); return }
    if (canGoBack) history.back()
    else void App.minimizeApp()
  })
}
