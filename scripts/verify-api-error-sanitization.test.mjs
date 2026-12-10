import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import test from 'node:test'
import { createRequire } from 'node:module'
import { fileURLToPath } from 'node:url'

const repositoryRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const require = createRequire(path.join(repositoryRoot, 'business-app', 'package.json'))
const ts = require('typescript')
const apps = ['business-app', 'client-app', 'admin-app']
const modules = new Map()

for (const app of apps) {
  const sourcePath = path.join(repositoryRoot, app, 'src', 'apiErrors.ts')
  const javascript = ts.transpile(fs.readFileSync(sourcePath, 'utf8'), {
    module: ts.ModuleKind.ESNext,
    target: ts.ScriptTarget.ES2023,
  })
  const imported = await import(`data:text/javascript;base64,${Buffer.from(javascript).toString('base64')}`)
  modules.set(app, imported)
}

test('sanitizes 5xx response details to localized generic text in all apps', () => {
  const sensitiveBody = 'SQLSTATE failed; Authorization: Bearer secret-value; password=secret-value'
  for (const [app, messages] of modules) {
    const localized = messages.safeApiErrorMessage(500, sensitiveBody, 'en')
    assert.equal(localized, messages.apiErrorMessages.en.serverFailure, app)
    assert.equal(localized.includes('secret-value'), false, app)
    assert.equal(messages.safeApiErrorMessage(503, sensitiveBody, 'ar'), messages.apiErrorMessages.ar.serverFailure, app)
    assert.equal(messages.safeApiErrorMessage(599, sensitiveBody, 'fr'), messages.apiErrorMessages.fr.serverFailure, app)
  }
})

test('preserves specific client validation and conflict messages', () => {
  const detail = 'The amount field must be at least 1.'
  for (const [app, messages] of modules) {
    assert.equal(messages.safeApiErrorMessage(422, detail, 'en'), detail, app)
    assert.equal(messages.safeApiErrorMessage(409, 'This operation was already recorded.', 'fr'), 'This operation was already recorded.', app)
    assert.equal(messages.safeApiErrorMessage(499, detail, 'ar'), detail, app)
  }
})

test('uses the active document locale and falls back safely', () => {
  const previous = Object.getOwnPropertyDescriptor(globalThis, 'document')
  try {
    Object.defineProperty(globalThis, 'document', { configurable: true, value: { documentElement: { lang: 'ar' } } })
    for (const [app, messages] of modules) assert.equal(messages.currentApiErrorLocale(), 'ar', app)

    Object.defineProperty(globalThis, 'document', { configurable: true, value: { documentElement: { lang: 'de' } } })
    for (const [app, messages] of modules) assert.equal(messages.currentApiErrorLocale(), 'fr', app)
  } finally {
    if (previous) Object.defineProperty(globalThis, 'document', previous)
    else delete globalThis.document
  }
})
