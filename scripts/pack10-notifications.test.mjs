import test from 'node:test'
import assert from 'node:assert/strict'
import {countNewServiceActivity} from '../business-app/src/operationsAlertTracking.mjs'

test('service alerts establish a baseline without replaying existing work', () => {
  const current = {orders: new Set([3, 4]), requests: new Set([8])}
  assert.deepEqual(countNewServiceActivity(null, current), {orders: 0, requests: 0})
})

test('service alert retries deduplicate already observed orders and requests', () => {
  const observed = {orders: new Set([3, 4]), requests: new Set([8])}
  assert.deepEqual(countNewServiceActivity(observed, {
    orders: new Set([3, 4]), requests: new Set([8]),
  }), {orders: 0, requests: 0})
})

test('service alert polling counts each newly observed order and request once', () => {
  const observed = {orders: new Set([3]), requests: new Set([8])}
  const current = {orders: new Set([3, 4, 5]), requests: new Set([8, 9])}
  assert.deepEqual(countNewServiceActivity(observed, current), {orders: 2, requests: 1})
  assert.deepEqual(countNewServiceActivity(current, current), {orders: 0, requests: 0})
})
