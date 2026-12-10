import test from 'node:test';
import assert from 'node:assert/strict';
import { findFloatingActionReferences } from './verify-github-actions-pinned.mjs';

test('accepts full commit SHA references and local actions', () => {
  const workflow = [
    '      - uses: actions/checkout@3d3c42e5aac5ba805825da76410c181273ba90b1 # v7.0.1',
    '        uses: ./.github/actions/local-check',
  ].join('\n');

  assert.deepEqual(findFloatingActionReferences(workflow), []);
});

test('rejects floating and malformed action refs with line numbers', () => {
  const workflow = [
    '      - uses: actions/checkout@v7',
    '        uses: owner/action@1234abcd',
    '        uses: owner/action@3d3c42e5aac5ba805825da76410c181273ba90b1-extra',
  ].join('\n');

  assert.deepEqual(findFloatingActionReferences(workflow, 'quality.yml'), [
    'quality.yml:1: action reference must use a full 40-character commit SHA',
    'quality.yml:2: action reference must use a full 40-character commit SHA',
    'quality.yml:3: action reference must use a full 40-character commit SHA',
  ]);
});
