import { readdir, readFile } from 'node:fs/promises';
import path from 'node:path';
import process from 'node:process';
import { fileURLToPath } from 'node:url';

const repositoryRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const appRoots = ['business-app', 'client-app', 'admin-app'];
const sourceExtensions = new Set(['.html', '.js', '.jsx', '.mjs', '.ts', '.tsx']);
const forbiddenStores = /\b(?:sessionStorage|indexedDB|CacheStorage|caches|cookieStore|navigator\s*\.\s*serviceWorker)\b|\bdocument\s*\.\s*cookie\b/;
const localStorageReference = /\blocalStorage\b/g;
const localStorageCall = /\blocalStorage\s*\.\s*(getItem|setItem)\s*\(([^)]*)\)/g;

const expectedCalls = new Map([
  ['client-app/src/App.tsx', ['setItem|restoflow-client-locale|locale']],
  ['client-app/src/i18n.ts', ['getItem|restoflow-client-locale|']],
  ['admin-app/src/i18n.tsx', [
    'getItem|restoflow-admin-locale|',
    'setItem|restoflow-admin-locale|value',
  ]],
  ['business-app/src/ConnectionStatus.tsx', ['getItem|restoflow-business-locale|']],
  ['business-app/src/qrPageLocale.ts', ['getItem|restoflow-business-locale|']],
  ['business-app/src/i18n.tsx', [
    'setItem|restoflow-business-locale|value',
  ]],
]);

const files = [];

async function collect(directory) {
  let entries;
  try {
    entries = await readdir(directory, { withFileTypes: true });
  } catch (error) {
    if (error?.code === 'ENOENT') return;
    throw error;
  }

  for (const entry of entries) {
    const fullPath = path.join(directory, entry.name);
    if (entry.isDirectory()) {
      if (!['node_modules', 'dist', '.git'].includes(entry.name)) await collect(fullPath);
      continue;
    }
    if (entry.isFile() && sourceExtensions.has(path.extname(entry.name).toLowerCase())) {
      files.push(fullPath);
    }
  }
}

for (const app of appRoots) {
  for (const entryPoint of ['index.html', 'qr.html']) {
    const fullPath = path.join(repositoryRoot, app, entryPoint);
    try {
      await readFile(fullPath, 'utf8');
      files.push(fullPath);
    } catch (error) {
      if (error?.code !== 'ENOENT') throw error;
    }
  }
  await collect(path.join(repositoryRoot, app, 'src'));
  await collect(path.join(repositoryRoot, app, 'public'));
}

const violations = [];
const observedCalls = new Map();

for (const file of files) {
  const source = await readFile(file, 'utf8');
  const relativePath = path.relative(repositoryRoot, file).split(path.sep).join('/');

  if (forbiddenStores.test(source)) {
    violations.push(`${relativePath}: unsupported browser persistence API`);
  }

  const references = [...source.matchAll(localStorageReference)].length;
  const matches = [...source.matchAll(localStorageCall)];
  if (references !== matches.length) {
    violations.push(`${relativePath}: localStorage use must be a direct, reviewed getItem/setItem call`);
  }

  for (const match of matches) {
    const args = match[2].split(',').map((argument) => argument.trim());
    const method = match[1];
    if ((method === 'getItem' && args.length !== 1) || (method === 'setItem' && args.length !== 2)) {
      violations.push(`${relativePath}: unexpected localStorage call shape`);
      continue;
    }

    const keyMatch = args[0].match(/^(['"])([^'"]+)\1$/);
    if (!keyMatch) {
      violations.push(`${relativePath}: localStorage keys must be literal allowlisted values`);
      continue;
    }

    const value = method === 'setItem' ? args[1] : '';
    const call = `${method}|${keyMatch[2]}|${value}`;
    observedCalls.set(relativePath, [...(observedCalls.get(relativePath) ?? []), call]);
  }
}

for (const file of new Set([...expectedCalls.keys(), ...observedCalls.keys()])) {
  const expected = [...(expectedCalls.get(file) ?? [])].sort();
  const observed = [...(observedCalls.get(file) ?? [])].sort();
  if (JSON.stringify(observed) !== JSON.stringify(expected)) {
    violations.push(`${file}: persistence differs from the locale-only allowlist`);
  }
}

if (violations.length > 0) {
  process.stderr.write(`Browser storage policy failed (${violations.length} issue(s)):\n`);
  for (const violation of violations) process.stderr.write(`- ${violation}\n`);
  process.exitCode = 1;
} else {
  process.stdout.write('Browser storage policy passed: only the three locale preferences are persisted.\n');
}
