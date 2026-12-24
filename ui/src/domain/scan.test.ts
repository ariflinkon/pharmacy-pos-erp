import { expect, test } from 'vitest'
import { readCode } from './scan'

test('F008: an ordinary barcode stays as it is', () => expect(readCode(' 8941100500123 ')).toEqual({ code: '8941100500123' }))
test('F008: a GS1 DataMatrix gives product, batch and expiry', () => {
  expect(readCode(']d2010894110050012317270630' + '10AB12\u001d21S9')).toEqual({ code: '8941100500123', gtin: '08941100500123', exp: '2027-06-30', batch: 'AB12', serial: 'S9' })
})
test('F008: day 00 is the end of the month, and brackets are read too', () => {
  expect(readCode('(01)08941100500123(17)280200(10)X-7')).toMatchObject({ exp: '2028-02-29', batch: 'X-7' })
})
