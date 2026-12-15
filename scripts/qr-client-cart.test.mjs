import assert from 'node:assert/strict';
import test from 'node:test';
import {
  addConfiguration,
  changeLineQuantity,
  clearGroupSelection,
  configuredUnitPrice,
  orderItems,
  toggleOptionSelection,
} from '../client-app/src/cart.ts';

const without = { id: 10, price_delta_millimes: 0 };
const cheese = { id: 11, price_delta_millimes: 2500 };
const sauce = { id: 12, price_delta_millimes: 600 };
const extra = { selection_mode: 'single', min_selections: 0, max_selections: 1, options: [without, cheese] };
const flatbread = { id: 1, name: 'Demo Flatbread', price_millimes: 18000, options: [without, cheese, sauce] };

test('an optional single choice can be toggled off without clearing other extras', () => {
  const chosen = toggleOptionSelection([sauce.id], cheese.id, extra);
  assert.deepEqual(chosen, [sauce.id, cheese.id]);
  assert.deepEqual(toggleOptionSelection(chosen, cheese.id, extra), [sauce.id]);
  assert.deepEqual(clearGroupSelection(chosen, extra), [sauce.id]);
});

test('switching single choices keeps only the new choice and respects required groups', () => {
  const chosen = toggleOptionSelection([cheese.id, sauce.id], without.id, extra);
  assert.deepEqual(chosen, [sauce.id, without.id]);
  assert.deepEqual(toggleOptionSelection(chosen, without.id, { ...extra, min_selections: 1 }), chosen);
  assert.equal(configuredUnitPrice(flatbread, [without.id]), flatbread.price_millimes);
});

test('an optional group capped at one can switch choices in multiple-choice mode', () => {
  const cappedGroup = { ...extra, selection_mode: 'multiple' };
  const chosen = toggleOptionSelection([without.id, sauce.id], cheese.id, cappedGroup);
  assert.deepEqual(chosen, [sauce.id, cheese.id]);
  assert.deepEqual(toggleOptionSelection(chosen, cheese.id, cappedGroup), [sauce.id]);
});

test('different configurations of one product create separate lines with independent prices', () => {
  let cart = addConfiguration([], flatbread, [cheese.id]);
  cart = addConfiguration(cart, flatbread, []);
  assert.deepEqual(orderItems(cart), [
    { product_id: flatbread.id, quantity: 1, option_ids: [cheese.id] },
    { product_id: flatbread.id, quantity: 1, option_ids: [] },
  ]);
  assert.equal(cart.reduce((sum, line) =>
    sum + configuredUnitPrice(flatbread, line.option_ids) * line.quantity, 0), 38500);

  cart = changeLineQuantity(cart, cart[1].key, -1);
  assert.deepEqual(orderItems(cart), [{ product_id: flatbread.id, quantity: 1, option_ids: [cheese.id] }]);
});

test('identical option sets merge even when supplied in different orders', () => {
  let cart = addConfiguration([], flatbread, [cheese.id, sauce.id]);
  cart = addConfiguration(cart, flatbread, [sauce.id, cheese.id]);
  assert.deepEqual(orderItems(cart), [{ product_id: flatbread.id, quantity: 2, option_ids: [cheese.id, sauce.id] }]);
});

test('the existing per-product quantity cap applies across configurations', () => {
  let cart = addConfiguration([], flatbread, [cheese.id]);
  for (let quantity = 1; quantity < 20; quantity++) cart = addConfiguration(cart, flatbread, []);
  assert.equal(cart.reduce((sum, line) => sum + line.quantity, 0), 20);
  assert.strictEqual(addConfiguration(cart, flatbread, [without.id]), cart);
  assert.strictEqual(changeLineQuantity(cart, cart[0].key, 1), cart);
});
