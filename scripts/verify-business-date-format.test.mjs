import assert from 'node:assert/strict'
import test from 'node:test'
import { businessDateLocale, formatBusinessDateTime } from '../business-app/src/dateFormat.ts'

test('Business date format uses the selected French, English, or Arabic locale', () => {
  assert.equal(businessDateLocale('fr'), 'fr-TN')
  assert.equal(businessDateLocale('en'), 'en-GB')
  assert.equal(businessDateLocale('ar'), 'ar-TN')

  const value = '2026-12-10T10:15:00+01:00'
  for (const locale of ['fr', 'en', 'ar']) {
    assert.equal(formatBusinessDateTime(value, locale),
      new Date(value).toLocaleString(businessDateLocale(locale)))
  }
})
