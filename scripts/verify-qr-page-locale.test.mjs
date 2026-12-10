import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import test from 'node:test'
import { createRequire } from 'node:module'
import { fileURLToPath } from 'node:url'

const repositoryRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const businessRoot = path.join(repositoryRoot, 'business-app')
const require = createRequire(path.join(businessRoot, 'package.json'))
const ts = require('typescript')
const localePath = path.join(businessRoot, 'src', 'qrPageLocale.ts')
const compiled = ts.transpile(fs.readFileSync(localePath, 'utf8'), {
  module: ts.ModuleKind.ESNext,
  target: ts.ScriptTarget.ES2023,
})
const localeModule = await import(`data:text/javascript;base64,${Buffer.from(compiled).toString('base64')}`)

function withBrowserEnvironment({ saved, language, storageDenied }, callback) {
  const priorStorage = Object.getOwnPropertyDescriptor(globalThis, 'localStorage')
  const priorNavigator = Object.getOwnPropertyDescriptor(globalThis, 'navigator')
  const reads = []

  Object.defineProperty(globalThis, 'localStorage', {
    configurable: true,
    value: {
      getItem(key) {
        reads.push(key)
        if (storageDenied) throw new Error('storage unavailable')
        return saved
      },
    },
  })
  Object.defineProperty(globalThis, 'navigator', {
    configurable: true,
    value: language === undefined ? undefined : { language },
  })

  try {
    return callback(reads)
  } finally {
    if (priorStorage) Object.defineProperty(globalThis, 'localStorage', priorStorage)
    else delete globalThis.localStorage
    if (priorNavigator) Object.defineProperty(globalThis, 'navigator', priorNavigator)
    else delete globalThis.navigator
  }
}

test('uses a valid saved Business locale before the browser language', () => {
  assert.equal(localeModule.resolveLocale('ar', 'en-US'), 'ar')
  assert.equal(localeModule.resolveLocale('en', 'fr-FR'), 'en')
})

test('falls back to the browser language for an invalid saved preference', () => {
  assert.equal(localeModule.resolveLocale('de', 'ar-TN'), 'ar')
  assert.equal(localeModule.resolveLocale(null, 'en-US'), 'en')
})

test('defaults unsupported and missing browser languages to French', () => {
  assert.equal(localeModule.resolveLocale(undefined, 'de-DE'), 'fr')
  assert.equal(localeModule.resolveLocale(null, null), 'fr')
})

test('reads only the existing Business locale preference', () => {
  withBrowserEnvironment({ saved: 'ar', language: 'en-US' }, reads => {
    assert.equal(localeModule.detectLocale(), 'ar')
    assert.deepEqual(reads, ['restoflow-business-locale'])
  })
})

test('falls back to browser language when locale storage is unavailable', () => {
  withBrowserEnvironment({ language: 'en-US', storageDenied: true }, () => {
    assert.equal(localeModule.detectLocale(), 'en')
  })
})

test('QR controls and local errors have French, English, and Arabic copy', () => {
  for (const key of ['menuAddress', 'generate', 'print', 'invalidAddress', 'generateFailure']) {
    assert.equal(typeof localeModule.qrPageMessages.fr[key], 'string')
    assert.notEqual(localeModule.qrPageMessages.fr[key], localeModule.qrPageMessages.en[key])
    assert.notEqual(localeModule.qrPageMessages.en[key], localeModule.qrPageMessages.ar[key])
  }
})
