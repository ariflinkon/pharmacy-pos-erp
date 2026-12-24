import { beforeAll, expect, test } from 'vitest'
import { differing, Finder, latin, sound, type Item } from './search'

const finder = new Finder()

beforeAll(() => {
  // 40,000 names that look like medicines, and the few real words that the test asks for.
  const heads = ['Ab', 'Be', 'Co', 'Da', 'El', 'Fi', 'Ga', 'Hy', 'In', 'Jo', 'Ke', 'Lo', 'Mu', 'Ne', 'Os', 'Pi', 'Qu', 'Ro', 'Si', 'Te', 'Ul', 'Vi', 'Wa', 'Xe', 'Ze']
  const mids = ['ri', 'lo', 'ma', 'ne', 'tu', 'vo', 'ze', 'ca', 'do', 'fe', 'gi', 'pra', 'sto', 'bri', 'cla', 'dre', 'xi', 'mo', 'na', 'pe']
  const ends = ['x', 'cin', 'dol', 'fen', 'gen', 'lin', 'mox', 'nac', 'pam', 'ril', 'set', 'tab', 'vit', 'zol', 'mate', 'cort']
  const items: Item[] = []
  for (let i = 0; items.length < 40000; i++) {
    const name = heads[i % 25] + mids[Math.floor(i / 25) % 20] + ends[Math.floor(i / 500) % 16]
    items.push({ key: `m${i}`, medicine: i, name, generic: `${mids[i % 20]}${mids[(i >> 3) % 20]}${ends[i % 16]}ine`, strength: `${[5, 10, 50, 250, 500][i % 5]} mg`, company: `Company ${i % 200}` })
  }
  items.push({ key: 'p1', product: 1, name: 'Napa', bn: 'নাপা', generic: 'Paracetamol', strength: '500 mg', company: 'Demo A', sold: 900, have: 200 },
    { key: 'p2', product: 2, name: 'Napa Extra', generic: 'Paracetamol + Caffeine', strength: '500 mg + 65 mg', company: 'Demo A', sold: 300, have: 50 },
    { key: 'p3', product: 3, name: 'Ace', generic: 'Paracetamol', strength: '500 mg', company: 'Demo B', sold: 500, have: 80 },
    { key: 'p4', product: 4, name: 'Seclo', generic: 'Omeprazole', strength: '20 mg', company: 'Demo B', sold: 700, have: 80 })
  finder.put(items)
})

const names = (q: string) => finder.find(q).map((i) => i.name)

test('30: Bangla, English, a spelling mistake and the generic find the right medicine', () => {
  expect(names('নাপা')[0]).toBe('Napa')
  expect(names('napa')[0]).toBe('Napa')
  expect(names('napa')).toContain('Napa Extra')
  expect(names('parasitamol').slice(0, 3).sort()).toEqual(['Ace', 'Napa', 'Napa Extra'])
  expect(names('paracetamol').slice(0, 3).sort()).toEqual(['Ace', 'Napa', 'Napa Extra'])
  expect(names('প্যারাসিটামল').slice(0, 3).sort()).toEqual(['Ace', 'Napa', 'Napa Extra'])
  expect(names('সেকলো')[0]).toBe('Seclo')
  expect(names('omeprazol')[0]).toBe('Seclo')
  expect(names('napa ex')[0]).toBe('Napa Extra')
  expect(names('ace ৫০০')[0]).toBe('Ace')
  expect(names('zzzzqqqq')).toEqual([])
})

test('30: every search takes less than 100 ms among 40,000', () => {
  for (const q of ['নাপা', 'napa', 'parasitamol', 'paracetamol', 'n', 'co 50', 'প্যারাসিটামল', 'omiprazul']) {
    const times = Array.from({ length: 7 }, () => { const t = performance.now(); finder.find(q); return performance.now() - t }).sort((a, b) => a - b)
    expect(times[3], q).toBeLessThan(100)
  }
})

test('sounds', () => {
  expect(latin('নাপা')).toBe('napa')
  expect(sound('parasitamol')).toBe(sound('paracetamol'))
  expect(sound(latin('সেফিক্সিম'))).toBe(sound('Cefixime'))
})

test('the letters that tell two names apart', () => {
  expect(differing('Losectil', 'Losartil').map(Number).join('')).toBe('00011000')
})
