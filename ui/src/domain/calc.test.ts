import { expect, test } from 'vitest'
import cases from '../../../shared/cases/calc.json'
import * as calc from './calc'

test.each(cases as { name: string; fn: string; args: unknown[]; want: unknown }[])('$name', ({ fn, args, want }) => {
  expect((calc as unknown as Record<string, (...a: unknown[]) => unknown>)[fn](...args)).toEqual(want)
})

test('random amounts shared out add up, and pieces sold apart never pass the price of the pack', () => {
  for (let i = 0; i < 2000; i++) {
    const r = (n: number) => Math.floor(Math.random() * n)
    const weights = Array.from({ length: 1 + r(8) }, () => r(100000) + 1)
    const amount = r(50000)
    expect(calc.shareOut(amount, weights).reduce((a, b) => a + b, 0)).toBe(amount)
    const [size, price] = [1 + r(30), r(100000)]
    const cut = r(size + 1)
    expect(calc.linePrice(cut, price, size) + calc.linePrice(size - cut, price, size)).toBeLessThanOrEqual(price)
  }
})
