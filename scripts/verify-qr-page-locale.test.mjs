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
