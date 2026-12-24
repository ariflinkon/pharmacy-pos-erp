import { setting } from './session'

let audio: AudioContext | null = null
/** Three sounds that are told apart without looking: fine, wrong, stop. */
export function sound(kind: 'ok' | 'bad' | 'stop') {
  if (setting('sounds') === false) return
  try {
    audio ??= new AudioContext()
    const tones: [number, number, number][] = kind === 'ok' ? [[1320, 0, 0.06]] : kind === 'bad' ? [[330, 0, 0.12], [262, 0.14, 0.16]] : [[880, 0, 0.09], [880, 0.14, 0.09], [880, 0.28, 0.22]]
    for (const [pitch, from, length] of tones) {
      const o = audio.createOscillator()
      const g = audio.createGain()
      o.type = kind === 'stop' ? 'square' : 'sine'
      o.frequency.value = pitch
      g.gain.value = kind === 'stop' ? 0.06 : 0.12
      o.connect(g).connect(audio.destination)
      o.start(audio.currentTime + from)
      o.stop(audio.currentTime + from + length)
    }
  } catch { /* A computer without sound sells as well. */ }
}
