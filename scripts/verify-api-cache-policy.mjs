import { readFile } from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const repositoryRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const apiClients = ['business-app/src/api.ts', 'client-app/src/api.ts', 'admin-app/src/api.ts'];
const violations = [];

for (const relativePath of apiClients) {
  const source = await readFile(path.join(repositoryRoot, relativePath), 'utf8');
  const apiFetch = source.match(/fetch\(\s*(['"])\/api\1\s*\+\s*path\s*,\s*\{([\s\S]*?)\}\s*\)/);

  if (!apiFetch || !/\bcache\s*:\s*['"]no-store['"]/.test(apiFetch[2])) {
    violations.push(`${relativePath}: shared API fetch must use cache: 'no-store'`);
  }
}

if (violations.length > 0) {
  process.stderr.write(`API cache policy failed (${violations.length} issue(s)):\n`);
  for (const violation of violations) process.stderr.write(`- ${violation}\n`);
  process.exitCode = 1;
} else {
  process.stdout.write('API cache policy passed: all shared app clients bypass the browser HTTP cache.\n');
}
