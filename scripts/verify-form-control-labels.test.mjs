import assert from 'node:assert/strict'
import path from 'node:path'
import test from 'node:test'
import { createRequire } from 'node:module'
import { fileURLToPath } from 'node:url'
import { inspectFormControlLabels, inspectInteractiveNames } from './form-control-labels.mjs'

const repositoryRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const require = createRequire(path.join(repositoryRoot, 'business-app', 'package.json'))
const ts = require('typescript')

function inspect(source) {
  return inspectFormControlLabels('fixture.tsx', source, ts)
}

function inspectActions(source) {
  return inspectInteractiveNames('fixture.tsx', source, ts)
}

test('accepts a control nested inside a visible label', () => {
  assert.deepEqual(inspect('<label>Email <input type="email" /></label>'), [])
})

test('accepts a programmatically named control', () => {
  assert.deepEqual(inspect('<input aria-label={t("email")} />'), [])
  assert.deepEqual(inspect('<select aria-labelledby={paymentModeLabelId} />'), [])
})

test('accepts a control labelled by visible text in the same file', () => {
  assert.deepEqual(inspect('<><span id="payment-mode-label">Payment mode</span><select aria-labelledby="payment-mode-label" /></>'), [])
})

test('rejects missing and hidden static aria-labelledby targets on controls', () => {
  assert.equal(inspect('<input aria-labelledby="missing-label" />').length, 1)
  assert.equal(inspect('<><span id="hidden-label" aria-hidden="true">Email</span><input aria-labelledby="hidden-label" /></>').length, 1)
})

test('accepts a control linked to a separate label', () => {
  assert.deepEqual(inspect('<><label htmlFor="email">Email</label><input id="email" /></>'), [])
})

test('matches equivalent dynamic id and label expressions', () => {
  assert.deepEqual(inspect('<><label htmlFor={`payment-${id}`}>Payment</label><select id={`payment-${id}`} /></>'), [])
})

test('reports a visible control without an accessible name', () => {
  const failures = inspect('<div><input type="text" /></div>')
  assert.equal(failures.length, 1)
  assert.match(failures[0], /Form control <input> in fixture\.tsx:1/)
})

test('does not accept an empty accessible name', () => {
  assert.equal(inspect('<textarea aria-label="" />').length, 1)
})

test('does not accept an empty linked label target', () => {
  assert.equal(inspect('<><label htmlFor=""> </label><input id="" /></>').length, 1)
})

test('ignores hidden inputs', () => {
  assert.deepEqual(inspect('<input type="hidden" name="token" />'), [])
})

test('reports TSX parse errors', () => {
  assert.ok(inspect('<input type="text"').some(failure => failure.includes('Could not parse fixture.tsx')))
})

test('accepts action buttons and links with visible text or ARIA names', () => {
  assert.deepEqual(inspectActions('<><button>Save</button><button>{t("refresh")}</button><a href="/help">Help</a><a href="/settings" aria-label={t("settings")} /></>'), [])
})

test('accepts a button labelled by visible text in the same file', () => {
  assert.deepEqual(inspectActions('<><span id="save-label">Save</span><button aria-labelledby="save-label" /></>'), [])
})

test('rejects a missing or hidden static aria-labelledby target', () => {
  assert.equal(inspectActions('<button aria-labelledby="missing-label" />').length, 1)
  assert.equal(inspectActions('<><span id="hidden-label" aria-hidden="true">Save</span><button aria-labelledby="hidden-label" /></>').length, 1)
})

test('rejects icon-only action buttons and links', () => {
  assert.equal(inspectActions('<><button><svg aria-hidden="true" /></button><a href="/help"><svg aria-hidden="true" /></a></>').length, 2)
})

test('does not count decorative hidden text as an accessible name', () => {
  assert.equal(inspectActions('<button><span aria-hidden="true">×</span></button>').length, 1)
  assert.equal(inspectActions('<button><span aria-hidden={true}>×</span></button>').length, 1)
})

test('ignores anchors without an href', () => {
  assert.deepEqual(inspectActions('<a onClick={openMenu}>Menu</a>'), [])
})
