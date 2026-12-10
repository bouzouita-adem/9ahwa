import assert from 'node:assert/strict';
import { readFile, readdir } from 'node:fs/promises';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const repositoryRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const migrationsDirectory = path.join(repositoryRoot, 'backend/database/migrations');
const pack05Start = '2026_11_24_010000';

function downMethodBody(source) {
  const signature = /public\s+function\s+down\s*\(\s*\)\s*:\s*void\s*\{/;
  const match = signature.exec(source);
  if (!match) return null;

  const openBrace = source.indexOf('{', match.index + match[0].length - 1);
  let depth = 1;
  let quote = null;
  let lineComment = false;
  let blockComment = false;

  for (let index = openBrace + 1; index < source.length; index++) {
    const current = source[index];
    const next = source[index + 1];

    if (lineComment) {
      if (current === '\n') lineComment = false;
      continue;
    }
    if (blockComment) {
      if (current === '*' && next === '/') {
        blockComment = false;
        index++;
      }
      continue;
    }
    if (quote) {
      if (current === '\\') {
        index++;
      } else if (current === quote) {
        quote = null;
      }
      continue;
    }
    if (current === '/' && next === '/') {
      lineComment = true;
      index++;
      continue;
    }
    if (current === '/' && next === '*') {
      blockComment = true;
      index++;
      continue;
    }
    if (current === '#' && (index === 0 || source[index - 1] !== '[')) {
      lineComment = true;
      continue;
    }
    if (current === "'" || current === '"') {
      quote = current;
      continue;
    }
    if (current === '{') depth++;
    if (current === '}' && --depth === 0) return source.slice(openBrace + 1, index);
  }

  return null;
}

function isForwardOnlyMigration(source) {
  const body = downMethodBody(source);
  if (body === null) return false;
  const withoutComments = body
    .replace(/\/\*[\s\S]*?\*\//g, '')
    .replace(/^\s*(?:\/\/|#).*$/gm, '')
    .trim();

  return /^throw\s+new\s+\\?(?:LogicException|RuntimeException)\s*\([\s\S]*\)\s*;\s*$/.test(withoutComments);
}

test('Pack 05 and later migrations refuse destructive rollback', async () => {
  const files = (await readdir(migrationsDirectory))
    .filter(name => name.endsWith('.php') && name >= pack05Start)
    .sort();
  assert.ok(files.length > 0, 'Expected Pack 05+ migration files to be present.');

  const failures = [];
  for (const file of files) {
    const source = await readFile(path.join(migrationsDirectory, file), 'utf8');
    if (!isForwardOnlyMigration(source)) failures.push(file);
  }

  assert.deepEqual(failures, [], 'Data-bearing Pack 05+ migrations must keep throw-only down() methods.');
});

test('forward-only detector accepts an exception-only down method', () => {
  assert.equal(isForwardOnlyMigration(`public function down(): void { throw new \\LogicException('Forward only.'); }`), true);
});

test('forward-only detector rejects schema changes before the exception', () => {
  assert.equal(isForwardOnlyMigration(`public function down(): void { Schema::dropIfExists('payments'); throw new \\LogicException('Forward only.'); }`), false);
});

test('forward-only detector rejects missing or ordinary rollback methods', () => {
  assert.equal(isForwardOnlyMigration(`public function down(): void { Schema::dropIfExists('orders'); }`), false);
  assert.equal(isForwardOnlyMigration(`public function up(): void {}`), false);
});
