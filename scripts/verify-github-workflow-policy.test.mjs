import test from 'node:test';
import assert from 'node:assert/strict';
import { findWorkflowPolicyViolations } from './verify-github-workflow-policy.mjs';

test('accepts read-only, secret-free workflows using ordinary pull requests', () => {
  const workflow = [
    'name: Quality',
    'on:',
    '  pull_request: {}',
    'permissions:',
    '  contents: read',
    'jobs:',
    '  check:',
    '    runs-on: ubuntu-latest',
  ].join('\n');

  assert.deepEqual(findWorkflowPolicyViolations(workflow), []);
});

test('rejects missing and writable token permissions', () => {
  assert.equal(findWorkflowPolicyViolations('name: No permissions\njobs:').length, 1);

  const writable = 'permissions:\n  contents: read\n  pull-requests: write\njobs:';
  assert.deepEqual(findWorkflowPolicyViolations(writable), [
    'workflow.yml:3: workflow permissions must contain only contents: read',
  ]);

  const jobOverride = 'permissions:\n  contents: read\njobs:\n  build:\n    permissions:\n      contents: write';
  assert.deepEqual(findWorkflowPolicyViolations(jobOverride), [
    'workflow.yml:5: job-level token permissions are not allowed',
  ]);
});

test('rejects repository secrets and privileged pull-request triggers', () => {
  const unsafe = [
    'on:',
    '  pull_request_target:',
    'permissions:',
    '  contents: read',
    'jobs:',
    '  check:',
    '    env:',
    '      TOKEN: ${{',
    '        secrets.DEPLOY_TOKEN',
    '      }}',
  ].join('\n');

  assert.deepEqual(findWorkflowPolicyViolations(unsafe), [
    'workflow.yml:8: quality workflows must not consume repository secrets',
    'workflow.yml:2: privileged pull-request triggers are not allowed',
  ]);
});
