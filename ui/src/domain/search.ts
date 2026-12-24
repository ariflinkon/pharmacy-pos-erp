/**
 * Finds a medicine among 40,000 in the browser, without internet: by brand, generic, company, strength, Bangla sound and with a
 * spelling mistake. What this shop sells most stands first.
 */
import { digits } from './calc'

export interface Item {
  key: string
  product?: number
  medicine?: number
  name: string
  bn?: string | null
  generic?: string | null
  strength?: string | null
  company?: string | null
  sold?: number
  have?: number
}

interface Row { item: Item; n: string; words: string[]; s: string; g: string; bn: string; strength: string; company: string }

const LETTERS: Record<string, string> = {
  ক: 'k', খ: 'k', গ: 'g', ঘ: 'g', ঙ: 'ng', চ: 'c', ছ: 's', জ: 'j', ঝ: 'j', ঞ: 'n', ট: 't', ঠ: 't', ড: 'd', ঢ: 'd', ণ: 'n', ত: 't', থ: 't', দ: 'd', ধ: 'd', ন: 'n', প: 'p', ফ: 'f', ব: 'b', ভ: 'b', ম: 'm', য: 'j', র: 'r', ল: 'l',
  শ: 's', ষ: 's', স: 's', হ: 'h', ৎ: 't', 'ং': 'ng', 'ঃ': '', 'ঁ': '', 'ড\u09bc': 'r', 'ঢ\u09bc': 'r', 'য\u09bc': 'y',
  অ: 'o', আ: 'a', ই: 'i', ঈ: 'i', উ: 'u', ঊ: 'u', ঋ: 'ri', এ: 'e', ঐ: 'oi', ও: 'o', ঔ: 'ou', 'া': 'a', 'ি': 'i', 'ী': 'i', 'ু': 'u', 'ূ': 'u', 'ৃ': 'ri', 'ে': 'e', 'ৈ': 'oi', 'ো': 'o', 'ৌ': 'ou', '্': '', '\u09bc': '',
}

const BANGLA = /[\u0980-\u09ff]/

export function latin(text: string): string {
  return text.normalize('NFC').replace(/্য(?!\u09bc)/g, '').replace(/[ডঢয]\u09bc|[\u0980-\u09ff]/g, (c) => LETTERS[c] ?? '')
}

/** How it sounds, without vowels: নাপা, Napa and Nappa are all "np". */
export function sound(word: string): string {
  return word.toLowerCase()
    .replace(/ph/g, 'f').replace(/[ktgdbs]h/g, (m) => m[0]).replace(/ck/g, 'k').replace(/ch/g, 'c').replace(/x/g, 'ks')
    .replace(/c(?=[eiy])/g, 's').replace(/g(?=[eiy])/g, 'j').replace(/z/g, 'j').replace(/v/g, 'b').replace(/q/g, 'k')
    .replace(/c(?![a-z]*$)(?=[aourlkt])/g, 'k').replace(/c$/g, 'k')
    .replace(/[^a-z0-9]/g, '').replace(/(?!^)[aeiouyhw]/g, '').replace(/^[aeiouyhw]+/, (v) => (v ? 'a' : '')).replace(/(.)\1+/g, '$1')
}

const plain = (text?: string | null) => digits(text ?? '').toLowerCase().replace(/[^a-z0-9.%+\u0980-\u09ff]+/g, ' ').trim()

/** Edit distance up to a limit; beyond it the limit + 1. */
export function distance(a: string, b: string, limit: number): number {
  if (Math.abs(a.length - b.length) > limit) return limit + 1
  let before = Array.from({ length: b.length + 1 }, (_, i) => i)
  for (let i = 1; i <= a.length; i++) {
    const row = [i]
    let best = i
    for (let j = 1; j <= b.length; j++) {
      const v = Math.min(before[j] + 1, row[j - 1] + 1, before[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1))
      row.push(v)
      if (v < best) best = v
    }
    if (best > limit) return limit + 1
    before = row
  }
  return before[b.length]
}

export class Finder {
  private rows: Row[] = []
  private at = new Map<string, number>()
  /** Generic names repeat, so each is looked at once. */
  private generics = new Map<string, { words: string[]; sounds: string[] }>()

  get size() { return this.rows.length }

  put(items: Item[]) {
    for (const item of items) {
      const n = plain(item.name)
      const g = plain(item.generic)
      if (g && !this.generics.has(g)) {
        const words = g.split(' ').filter((w) => w.length > 2)
        this.generics.set(g, { words, sounds: words.map(sound) })
      }
      const row = { item, n, words: n.split(' '), s: sound(n.split(' ')[0]), g, bn: (item.bn ?? '').normalize('NFC'), strength: plain(item.strength).replace(/ /g, ''), company: plain(item.company) }
      const old = this.at.get(item.key)
      if (old === undefined) {
        this.at.set(item.key, this.rows.length)
        this.rows.push(row)
      } else this.rows[old] = row
    }
  }

  /** A medicine of the central list that the shop now has as its own. */
  drop(key: string) {
    const i = this.at.get(key)
    if (i === undefined) return
    const last = this.rows.pop()!
    this.at.delete(key)
    if (i < this.rows.length) {
      this.rows[i] = last
      this.at.set(last.item.key, i)
    }
  }

  get(key: string) {
    const i = this.at.get(key)
    return i === undefined ? undefined : this.rows[i].item
  }

  find(query: string, most = 12): Item[] {
    const tokens = plain(query.normalize('NFC')).split(' ').filter(Boolean)
    if (tokens.length === 0) return []
    let hits: { row: Row; score: number }[] | null = null
    for (const token of tokens) {
      const pool: Iterable<{ row: Row; score: number }> = hits ?? this.all()
      const test = this.tester(token)
      const next: { row: Row; score: number }[] = []
      for (const { row, score } of pool) {
        const s = test(row)
        if (s > 0) next.push({ row, score: score + s })
      }
      hits = next
    }
    if (hits!.length === 0) hits = this.close(tokens[0])
    const rank = (h: { row: Row; score: number }) => h.score + Math.min(90, Math.log2(1 + (h.row.item.sold ?? 0)) * 15) + ((h.row.item.have ?? 0) > 0 ? 40 : 0) - h.row.n.length * 0.2
    return hits!.map((h) => ({ item: h.row.item, r: rank(h) })).sort((a, b) => b.r - a.r || (a.item.name < b.item.name ? -1 : 1)).slice(0, most).map((h) => h.item)
  }

  private *all() { for (const row of this.rows) yield { row, score: 0 } }

  private tester(token: string): (row: Row) => number {
    const bangla = BANGLA.test(token)
    const word = bangla ? latin(token) : token
    const s = sound(word)
    const number = /^[\d.]+/.test(token)
    const far = Math.min(4, Math.max(1, Math.floor(word.length / 2)))
    const good = new Map<string, number>()
    for (const [g, { words, sounds }] of this.generics) {
      let score = 0
      if (!bangla && g.startsWith(token)) score = 420
      else if (!bangla && words.some((w) => w.startsWith(token))) score = 380
      else if (s.length >= 3 && sounds.some((x) => x === s || (s.length >= 4 && x.startsWith(s)))) score = 330
      if (score) good.set(g, score)
    }
    return (row) => {
      if (number) {
        if (row.strength.startsWith(token)) return 300
        return row.words.some((w) => w === token) ? 320 : row.n.includes(token) ? 60 : 0
      }
      if (row.n === token) return 1000
      if (bangla && row.bn && row.bn.startsWith(token)) return row.bn === token ? 980 : 850
      if (!bangla && row.n.startsWith(token)) return 800
      let score = 0
      // It must also look a little alike: "np" is Napa, but also a hundred other names.
      if (s && row.s === s) {
        const d = distance(word, row.words[0], far)
        if (d <= far) score = 640 - 60 * d
      } else if (s.length >= 2 && row.s.startsWith(s)) {
        const d = distance(word, row.words[0].slice(0, word.length), far)
        if (d <= far) score = 400 - 30 * d
      }
      if (!bangla && row.words.length > 1 && row.words.some((w) => w.startsWith(token))) score = Math.max(score, 500)
      const g = good.get(row.g)
      if (g) score = Math.max(score, g)
      if (!bangla && token.length >= 3 && row.company.startsWith(token)) score = Math.max(score, 200)
      return Math.max(0, score)
    }
  }

  /** Nothing was found, so a letter or two may be wrong. */
  private close(token: string) {
    const word = BANGLA.test(token) ? latin(token) : token
    const limit = word.length <= 4 ? 1 : 2
    const good = new Set<string>()
    for (const [g, { words }] of this.generics) if (words.some((w) => distance(word, w.slice(0, word.length + 1), limit) <= limit)) good.add(g)
    const hits: { row: Row; score: number }[] = []
    for (const row of this.rows) {
      const d = distance(word, row.words[0].slice(0, word.length + 1), limit)
      if (d <= limit) hits.push({ row, score: 300 - d * 60 })
      else if (good.has(row.g)) hits.push({ row, score: 150 })
    }
    return hits
  }
}

/** Where two names differ, for writing those letters larger (F006). */
export function differing(a: string, b: string): boolean[] {
  const [x, y] = [a.toLowerCase(), b.toLowerCase()]
  let from = 0
  while (from < x.length && from < y.length && x[from] === y[from]) from++
  let end = 0
  while (end < x.length - from && end < y.length - from && x[x.length - 1 - end] === y[y.length - 1 - end]) end++
  return [...a].map((_, i) => i >= from && i < a.length - end)
}
