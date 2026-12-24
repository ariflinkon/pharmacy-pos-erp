import { expect, test } from 'vitest'
import cases from '../../../shared/cases/safety.json'
import { check, type Drug, type Health, type Rule } from './safety'

test.each(cases as unknown as { name: string; args: [Drug[], Health, Rule[]]; want: unknown }[])('$name', ({ args, want }) => {
  expect(check(...args).map((a) => [a.rule, a.level, a.keys])).toEqual(want)
})
