import test from 'node:test';
import assert from 'node:assert/strict';
import { findFloatingActionReferences } from './verify-github-actions-pinned.mjs';

test('accepts full SHA refs with version comments, local actions, and digest-pinned Docker actions', () => {
  const workflow = [
    '      - uses: actions/checkout@3d3c42e5aac5ba805825da76410c181273ba90b1 # v7.0.1',
    '        uses: ./.github/actions/local-check',
    '      - uses: docker://ghcr.io/example/action@sha256:0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef',
    '      - uses: "owner/action@3d3c42e5aac5ba805825da76410c181273ba90b1" # v1.2.3',
  ].join('\n');

  assert.deepEqual(findFloatingActionReferences(workflow), []);
});

test('rejects floating, malformed, unmaintainable, and mutable Docker refs with line numbers', () => {
  const workflow = [
    '      - uses: actions/checkout@v7',
    '        uses: owner/action@1234abcd',
    '        uses: owner/action@3d3c42e5aac5ba805825da76410c181273ba90b1-extra',
    '        uses: owner/action@3d3c42e5aac5ba805825da76410c181273ba90b1',
    '        uses: docker://ghcr.io/example/action:latest',
  ].join('\n');

  assert.deepEqual(findFloatingActionReferences(workflow, 'quality.yml'), [
    'quality.yml:1: action reference must use a full 40-character commit SHA',
    'quality.yml:2: action reference must use a full 40-character commit SHA',
    'quality.yml:3: action reference must use a full 40-character commit SHA',
    'quality.yml:4: SHA-pinned actions must include a same-line release tag comment for Dependabot',
    'quality.yml:5: Docker actions must use an immutable sha256 image digest',
  ]);
});
