import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const repositoryRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');

function section(markdown, heading) {
  const start = markdown.indexOf(heading);
  if (start < 0) return '';
  const nextHeading = markdown.indexOf('\n## ', start + heading.length);
  return markdown.slice(start, nextHeading < 0 ? undefined : nextHeading);
}

function powerShellBlocks(markdownSection) {
  return [...markdownSection.matchAll(/```powershell\r?\n([\s\S]*?)\r?\n```/g)]
    .map(match => match[1]);
}

function installationSafetyErrors(guide, runbook) {
  const errors = [];
  const setup = powerShellBlocks(section(guide, '## Local SQLite setup')).join('\n');
  const api = powerShellBlocks(section(guide, '## Start the local applications'))[0] ?? '';

  if (!setup) errors.push('Local SQLite setup block is missing.');
  const composerIndex = setup.indexOf('composer install');
  for (const variable of [
    "$env:DB_CONNECTION = 'sqlite'",
    "$env:DB_DATABASE = (Resolve-Path .\\database\\database.sqlite).Path",
    "$env:DB_URL = ''",
    "$env:DATABASE_URL = ''",
    "$env:DB_SOCKET = ''",
    "$env:RESTOFLOW_MYSQL_INTEGRATION = '0'",
  ]) {
    if (!setup.includes(variable)) errors.push(`Local setup must set ${variable}.`);
    else if (composerIndex < 0 || setup.indexOf(variable) > composerIndex) {
      errors.push(`Local setup must set ${variable} before Composer hooks run.`);
    }
  }

  if (!/\$env:APP_CONFIG_CACHE\s*=\s*Join-Path\s+\$env:TEMP\s+.*\[guid\]::NewGuid\(\)/i.test(setup)) {
    errors.push('Local setup must use a unique config cache path outside the repository.');
  }
  const isolationIndex = setup.indexOf("$env:RESTOFLOW_MYSQL_INTEGRATION = '0'");
  const configCacheIndex = setup.indexOf('$env:APP_CONFIG_CACHE');
  if (composerIndex < 0 || isolationIndex < 0 || isolationIndex > composerIndex
      || configCacheIndex < 0 || configCacheIndex > composerIndex) {
    errors.push('Process-scoped SQLite isolation must be established before Composer hooks run.');
  }

  const effectiveConnectionCheck = setup.indexOf("DB::connection('sqlite')");
  const statusIndex = setup.indexOf('php artisan migrate:status --database=sqlite');
  const migrationLine = setup.split(/\r?\n/).find(line => /^\s*php artisan migrate(?:\s|$)/.test(line)
    && !line.includes('migrate:status'));
  if (effectiveConnectionCheck < 0 || !setup.includes("getDriverName() !== 'sqlite'")
      || !setup.includes("config('database.connections.sqlite.database') !== `$expected")
      || !setup.includes("realpath(`$connection->getDatabaseName()) !== `$expected")
      || effectiveConnectionCheck > statusIndex) {
    errors.push('Local setup must assert the effective SQLite PDO target before migration status.');
  }
  if (!migrationLine?.includes('--database=sqlite') || statusIndex > setup.indexOf(migrationLine)) {
    errors.push('Local migration commands must explicitly select SQLite after the connection check.');
  }

  const serveIndex = api.indexOf('php artisan serve');
  for (const variable of [
    "$env:DB_DATABASE = (Resolve-Path .\\database\\database.sqlite).Path",
    "$env:DB_CONNECTION = 'sqlite'",
    "$env:DB_URL = ''",
    "$env:DATABASE_URL = ''",
    "$env:DB_SOCKET = ''",
    "$env:RESTOFLOW_MYSQL_INTEGRATION = '0'",
  ]) {
    if (!api.includes(variable)) errors.push(`Separate API startup must set ${variable}.`);
    else if (serveIndex < 0 || api.indexOf(variable) > serveIndex) {
      errors.push(`Separate API startup must set ${variable} before serving.`);
    }
  }
  const apiConfigCacheIndex = api.indexOf('$env:APP_CONFIG_CACHE');
  if (!/\$env:APP_CONFIG_CACHE\s*=\s*Join-Path\s+\$env:TEMP\s+.*\[guid\]::NewGuid\(\)/i.test(api)
      || apiConfigCacheIndex < 0 || apiConfigCacheIndex > serveIndex) {
    errors.push('Separate API startup must bypass cached configuration and pin SQLite before serving.');
  }

  if (!runbook.includes('migrate --database=<verified-connection> --path=database/migrations/<exact-approved-migration>.php')) {
    errors.push('Deployment runbook must scope migration execution to an exact approved file and connection.');
  }
  if (/^\s*php artisan migrate\s*$/m.test(guide) || /^\s*php artisan migrate\s*$/m.test(runbook)) {
    errors.push('Installation/deployment guides must not show an unrestricted migrate command.');
  }

  return errors;
}

async function readGuides() {
  const [guide, runbook] = await Promise.all([
    readFile(path.join(repositoryRoot, 'docs/INSTALLATION_GUIDE.md'), 'utf8'),
    readFile(path.join(repositoryRoot, 'docs/DEPLOYMENT_RUNBOOK.md'), 'utf8'),
  ]);
  return { guide, runbook };
}

test('installation and deployment guides isolate and verify database targets', async () => {
  const { guide, runbook } = await readGuides();
  assert.deepEqual(installationSafetyErrors(guide, runbook), []);
});

test('installation safety guard rejects inherited database and config settings', async () => {
  const { guide, runbook } = await readGuides();
  const unsafe = guide.replace("$env:DB_URL = ''", '# DB URL override removed')
    .replace(/\$env:APP_CONFIG_CACHE\s*=.*\r?\n/, '');
  const errors = installationSafetyErrors(unsafe, runbook);
  assert.ok(errors.some(error => error.includes('$env:DB_URL')));
  assert.ok(errors.some(error => error.includes('config cache path')));
});

test('installation safety guard rejects an unrestricted migration command', async () => {
  const { guide, runbook } = await readGuides();
  const unsafe = guide.replace('php artisan migrate --database=sqlite', 'php artisan migrate');
  assert.ok(installationSafetyErrors(unsafe, runbook)
    .some(error => error.includes('unrestricted migrate command')));
});

test('deployment safety guard rejects a migration without an exact file path', async () => {
  const { guide, runbook } = await readGuides();
  const unsafe = runbook.replace('--path=database/migrations/<exact-approved-migration>.php', '');
  assert.ok(installationSafetyErrors(guide, unsafe)
    .some(error => error.includes('exact approved file')));
});
