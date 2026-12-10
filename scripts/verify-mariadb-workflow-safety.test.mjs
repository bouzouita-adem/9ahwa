import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const repositoryRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const expectedSchema = 'restoflow_v3_integration_test';

function workflowJob(source, name) {
  const start = source.indexOf(`\n  ${name}:`);
  if (start < 0) return '';
  const contentStart = start + 1;
  const rest = source.slice(contentStart + name.length + 3);
  const nextJob = /^  [a-z0-9_-]+:\s*$/m.exec(rest);
  return source.slice(contentStart, nextJob ? contentStart + name.length + 3 + nextJob.index : undefined);
}

function safetyErrors({ workflow, startScript, provisioner, connectionCheck }) {
  const errors = [];
  const job = workflowJob(workflow, 'mariadb-integration');
  if (!job) return ['MariaDB integration job is missing.'];

  const requiredJobLines = [
    'runs-on: ubuntu-24.04',
    'DB_CONNECTION: mysql',
    'DB_HOST: 127.0.0.1',
    'DB_PORT: "3306"',
    `DB_DATABASE: ${expectedSchema}`,
    'DB_URL: ""',
    'DATABASE_URL: ""',
    'DB_SOCKET: ""',
    'RESTOFLOW_MYSQL_INTEGRATION: "0"',
  ];
  for (const line of requiredJobLines) {
    if (!job.split(/\r?\n/).some((candidate) => candidate.trim() === line)) {
      errors.push(`MariaDB job must set ${line}.`);
    }
  }

  const provisionStep = job.indexOf('php ../scripts/ci/provision-mariadb-integration.php');
  const migrationStep = job.indexOf('php artisan migrate --force --no-interaction');
  const migrationIdentity = job.indexOf('php ../scripts/ci/verify-laravel-mariadb-connection.php');
  const testStep = job.indexOf("RESTOFLOW_MYSQL_INTEGRATION=1");
  const runtimeIdentity = job.lastIndexOf('php ../scripts/ci/verify-laravel-mariadb-connection.php');
  if (provisionStep < 0 || migrationStep < 0 || migrationIdentity < provisionStep || migrationIdentity > migrationStep) {
    errors.push('Provisioning and Laravel identity verification must precede migrations.');
  }
  if (testStep < 0 || runtimeIdentity < 0 || runtimeIdentity > testStep) {
    errors.push('Runtime connection identity must be verified before opt-in MariaDB tests.');
  }
  if (!/export DB_USERNAME=rf_ci_migrator[\s\S]*?RF_CI_EXPECTED_DB_USER=rf_ci_migrator[\s\S]*?php artisan migrate --force/m.test(job)) {
    errors.push('Only the approved scoped migrator may run migrations.');
  }
  if (!/export DB_USERNAME=rf_ci_runtime[\s\S]*?RF_CI_EXPECTED_DB_USER=rf_ci_runtime[\s\S]*?RESTOFLOW_MYSQL_INTEGRATION=1/.test(job)) {
    errors.push('MariaDB integration tests must use the approved scoped runtime account.');
  }
  if (!/if:\s*always\(\)[\s\S]*?docker rm -f "\$RF_CI_DB_CONTAINER_ID"/.test(job)
      || /docker system prune|docker rm -f\s+\$\(docker ps/i.test(job)) {
    errors.push('Cleanup must remove only this job\'s recorded container ID.');
  }

  for (const [label, pattern] of [
    ['GitHub Actions-only guard', /GITHUB_ACTIONS:-\}/],
    ['free port check', /ss -H -ltn 'sport = :3306'/],
    ['cryptographically random test credentials', /openssl rand -hex 32/],
    ['private temporary credential file', /umask 077[\s\S]*?chmod 600 "\$env_file"/],
    ['credential masking', /::add-mask::\$root_password[\s\S]*?::add-mask::\$runtime_password/],
    ['MariaDB 11.4.10 image', /mariadb:11\.4\.10/],
    ['loopback-only server bind', /--bind-address=127\.0\.0\.1 --port=3306/],
    ['disposable schema', new RegExp(`MARIADB_DATABASE=${expectedSchema}`)],
    ['container identity export', /RF_CI_DB_CONTAINER_ID=%s[\s\S]*?\$container_id/],
  ]) {
    if (!pattern.test(startScript)) errors.push(`MariaDB launcher is missing its ${label}.`);
  }

  for (const [label, pattern] of [
    ['provisioner GitHub-only guard', /getenv\('GITHUB_ACTIONS'\) !== 'true'/],
    ['exact host and schema constants', new RegExp(`TEST_SCHEMA = '${expectedSchema}'[\\s\\S]*?TEST_HOST = '127\\.0\\.0\\.1'[\\s\\S]*?TEST_PORT = 3306`)],
    ['empty-schema preflight', /SHOW TABLES[\s\S]*?!== \[\]/],
    ['direct grant inspection', /SHOW GRANTS FOR/],
    ['GRANT OPTION rejection', /GRANT OPTION/],
    ['scoped migration privileges', /\['CREATE', 'ALTER', 'INDEX', 'REFERENCES', 'SELECT', 'INSERT', 'UPDATE', 'DELETE'\]/],
    ['scoped runtime privileges', /\['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRIGGER'\]/],
  ]) {
    if (!pattern.test(provisioner)) errors.push(`MariaDB provisioner is missing ${label}.`);
  }
  if (!provisioner.includes('ON\\\\s+`?'+expectedSchema+'`?\\\\.\\\\*')) {
    errors.push('MariaDB provisioner is missing exact schema-only grant parser.');
  }
  if (!provisioner.includes(".' ON `'.TEST_SCHEMA.") || !provisioner.includes('`.* TO {$account}')) {
    errors.push('MariaDB account grants must be issued only on TEST_SCHEMA.*.');
  }

  for (const [label, pattern] of [
    ['CI-only connection guard', /getenv\('GITHUB_ACTIONS'\) !== 'true'/],
    ['no cached Laravel configuration', /configurationIsCached\(\)/],
    ['exact Laravel connection configuration', new RegExp(`database\\.connections\\.mysql'[\\s\\S]*?127\\.0\\.0\\.1'[\\s\\S]*?3306'[\\s\\S]*?${expectedSchema}`)],
    ['URL and socket override rejection', /getenv\('DB_URL'\)[\s\S]*?getenv\('DATABASE_URL'\)[\s\S]*?getenv\('DB_SOCKET'\)/],
    ['effective schema/account/server check', /DATABASE\(\)[\s\S]*?CURRENT_USER\(\)[\s\S]*?11\.4\.10-MariaDB/],
  ]) {
    if (!pattern.test(connectionCheck)) errors.push(`Laravel connection preflight is missing ${label}.`);
  }

  return errors;
}

async function readSources() {
  const [workflow, startScript, provisioner, connectionCheck] = await Promise.all([
    readFile(path.join(repositoryRoot, '.github/workflows/quality.yml'), 'utf8'),
    readFile(path.join(repositoryRoot, 'scripts/ci/start-mariadb-integration.sh'), 'utf8'),
    readFile(path.join(repositoryRoot, 'scripts/ci/provision-mariadb-integration.php'), 'utf8'),
    readFile(path.join(repositoryRoot, 'scripts/ci/verify-laravel-mariadb-connection.php'), 'utf8'),
  ]);
  return { workflow, startScript, provisioner, connectionCheck };
}

test('MariaDB CI is pinned to the disposable schema and scoped accounts', async () => {
  assert.deepEqual(safetyErrors(await readSources()), []);
});

test('MariaDB safety guard rejects an original database target', async () => {
  const sources = await readSources();
  const unsafe = {
    ...sources,
    workflow: sources.workflow.replace(`DB_DATABASE: ${expectedSchema}`, 'DB_DATABASE: restoflow_v3'),
  };
  assert.ok(safetyErrors(unsafe).some((error) => error.includes('DB_DATABASE')));
});

test('MariaDB safety guard rejects a non-loopback listener', async () => {
  const sources = await readSources();
  const unsafe = { ...sources, startScript: sources.startScript.replace('--bind-address=127.0.0.1', '--bind-address=0.0.0.0') };
  assert.ok(safetyErrors(unsafe).some((error) => error.includes('loopback-only')));
});

test('MariaDB safety guard rejects provisioning privileges outside the exact schema', async () => {
  const sources = await readSources();
  const unsafe = {
    ...sources,
    provisioner: sources.provisioner.replace(".' ON `'.TEST_SCHEMA.", ".' ON *.* TO "),
  };
  assert.ok(safetyErrors(unsafe).some((error) => error.includes('only on TEST_SCHEMA')));
});

test('MariaDB safety guard requires identity preflight before migration and tests', async () => {
  const sources = await readSources();
  const unsafe = {
    ...sources,
    workflow: sources.workflow.replace('php ../scripts/ci/verify-laravel-mariadb-connection.php', 'echo skipped-preflight'),
  };
  assert.ok(safetyErrors(unsafe).some((error) => error.includes('connection identity'))
      || safetyErrors(unsafe).some((error) => error.includes('identity verification')));
});
