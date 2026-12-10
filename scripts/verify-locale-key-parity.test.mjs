import assert from 'node:assert/strict'
import path from 'node:path'
import test from 'node:test'
import { createRequire } from 'node:module'
import { fileURLToPath } from 'node:url'
import { inspectLocaleSource } from './locale-key-parity.mjs'

const repositoryRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const require = createRequire(path.join(repositoryRoot, 'business-app', 'package.json'))
const ts = require('typescript')

function inspect(source) {
  return inspectLocaleSource('fixture.ts', source, ts)
}

test('accepts matching keys and placeholders in all supported locales', () => {
  const result = inspect(`const messages = {
    fr: { greeting: 'Bonjour {name}', count: '{count} articles' },
    en: { greeting: 'Hello {name}', count: '{count} items' },
    ar: { greeting: 'مرحباً {name}', count: '{count} عناصر' },
  }`)

  assert.deepEqual(result.dictionaryNames, ['messages'])
  assert.deepEqual(result.failures, [])
})

test('reports a message key missing from a locale', () => {
  const result = inspect(`const messages = {
    fr: { greeting: 'Bonjour' },
    en: { greeting: 'Hello', checkout: 'Checkout' },
    ar: { greeting: 'مرحباً' },
  }`)

  assert.ok(result.failures.some(failure => failure.includes('messages.fr is missing: checkout')))
})

test('reports mismatched interpolation placeholder names', () => {
  const result = inspect(`const messages = {
    fr: { greeting: 'Bonjour {name}' },
    en: { greeting: 'Hello {customer}' },
    ar: { greeting: 'مرحباً {name}' },
  }`)

  assert.ok(result.failures.some(failure => failure.includes('greeting placeholder names differ')))
})

test('requires French, English, and Arabic dictionaries', () => {
  const result = inspect(`const messages = {
    fr: { greeting: 'Bonjour' },
    en: { greeting: 'Hello' },
  }`)

  assert.ok(result.failures.some(failure => failure.includes('missing locale dictionaries: ar')))
})

test('fails closed when a locale object uses unsupported spreads', () => {
  const result = inspect(`const messages = {
    fr: { ...base },
    en: { greeting: 'Hello' },
    ar: { greeting: 'مرحباً' },
  }`)

  assert.ok(result.failures.some(failure => failure.includes('messages.fr contains a spread')))
})

test('reports TypeScript syntax errors', () => {
  const result = inspect('const messages = { fr: {')

  assert.ok(result.failures.some(failure => failure.includes('Could not parse fixture.ts')))
})
