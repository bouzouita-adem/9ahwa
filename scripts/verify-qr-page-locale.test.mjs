import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import test from 'node:test'
import vm from 'node:vm'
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
const qrScriptPath = path.join(businessRoot, 'src', 'qr.ts')
const qrScript = ts.transpile(fs.readFileSync(qrScriptPath, 'utf8'), {
  module: ts.ModuleKind.CommonJS,
  target: ts.ScriptTarget.ES2023,
})

function runQrPage({ locale = 'fr', token = 'A'.repeat(48), address = 'https://client.example/menu', contextAvailable = true, qrFails = false } = {}) {
  let qrCreated = false
  const handlers = {}
  const drawingContext = { fillStyle: '', fillRect() {} }
  const elements = {
    form: { addEventListener: (name, callback) => { handlers[`form:${name}`] = callback } },
    '#base': { value: address },
    '#canvas': { hidden: true, width: 0, height: 0, getContext: () => contextAvailable ? drawingContext : null },
    '#link': { textContent: '', dir: '' },
    '#print': { disabled: true, textContent: '', addEventListener: (name, callback) => { handlers[`print:${name}`] = callback } },
    '#heading': { textContent: '' },
    '#address-label': { textContent: '' },
    '#generate': { textContent: '' },
  }
  const document = {
    documentElement: { lang: '', dir: '' },
    title: '',
    querySelector(selector) {
      if (!elements[selector]) throw new Error(`Unexpected selector: ${selector}`)
      return elements[selector]
    },
  }
  const sandbox = {
    exports: {},
    require(modulePath) {
      if (modulePath === './clientMenuUrl') {
        return {
          clientAppUrl: 'https://client.example/menu',
          menuUrl(menuAddress, tableToken) {
            const url = new URL(menuAddress)
            if (!['http:', 'https:'].includes(url.protocol) || url.username || url.password) throw new Error('invalid')
            url.searchParams.set('t', tableToken)
            return url
          },
        }
      }
      if (modulePath === './qrPageLocale') {
        return { detectLocale: () => locale, qrPageMessages: localeModule.qrPageMessages }
      }
      throw new Error(`Unexpected module: ${modulePath}`)
    },
    document,
    location: { search: token === null ? '' : `?t=${token}` },
    URL,
    URLSearchParams,
    window: { print() {} },
    LocalQRError: { M: 0 },
    LocalQRCode: class {
      constructor() { qrCreated = true }
      addData() {}
      make() { if (qrFails) throw new Error('internal QR failure') }
      getModuleCount() { return 2 }
      isDark(row, column) { return row === column }
    },
  }

  vm.runInNewContext(qrScript, sandbox)
  return { document, elements, handlers, get qrCreated() { return qrCreated } }
}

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

test('renders a valid QR URL and applies Arabic page direction', () => {
  const page = runQrPage({ locale: 'ar' })
  assert.equal(page.document.documentElement.lang, 'ar')
  assert.equal(page.document.documentElement.dir, 'rtl')
  assert.equal(page.elements['#link'].dir, 'ltr')
  assert.match(page.elements['#link'].textContent, /https:\/\/client\.example\/menu\?t=A{48}/)
  assert.equal(page.elements['#canvas'].hidden, false)
  assert.equal(page.elements['#print'].disabled, false)
  assert.equal(page.qrCreated, true)
})

test('shows a localized invalid-table message without creating a QR code', () => {
  const page = runQrPage({ locale: 'en', token: 'bad' })
  assert.equal(page.elements['#link'].textContent, localeModule.qrPageMessages.en.invalidTable)
  assert.equal(page.qrCreated, false)
})

test('localizes invalid-address, drawing, and generation failures', () => {
  const badAddress = runQrPage({ locale: 'fr' })
  badAddress.elements['#base'].value = 'javascript:alert(1)'
  badAddress.handlers['form:submit']({ preventDefault() {} })
  assert.equal(badAddress.elements['#link'].textContent, localeModule.qrPageMessages.fr.invalidAddress)

  const noCanvasContext = runQrPage({ locale: 'ar', contextAvailable: false })
  assert.equal(noCanvasContext.elements['#link'].textContent, localeModule.qrPageMessages.ar.drawFailure)

  const failedGeneration = runQrPage({ locale: 'en', qrFails: true })
  assert.equal(failedGeneration.elements['#link'].textContent, localeModule.qrPageMessages.en.generateFailure)
})
