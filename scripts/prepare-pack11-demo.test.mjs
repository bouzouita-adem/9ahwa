import assert from 'node:assert/strict';
import {readFile, readdir} from 'node:fs/promises';
import path from 'node:path';
import test from 'node:test';
import {fileURLToPath} from 'node:url';

const repositoryRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const scriptPath = path.join(repositoryRoot, 'scripts/prepare-pack11-demo.ps1');

test('demo cache paths avoid Laravel drive-letter normalization on Windows', async () => {
  const [setup, framework] = await Promise.all([
    readFile(scriptPath, 'utf8'),
    readFile(path.join(repositoryRoot, 'backend/vendor/laravel/framework/src/Illuminate/Foundation/Application.php'), 'utf8'),
  ]);

  assert.match(framework, /absoluteCachePathPrefixes\s*=\s*\[\s*'\/'\s*,\s*'\\\\'\s*\]/);
  assert.match(setup, /function Get-LaravelRootedCachePath/);
  assert.match(setup, /Get-LaravelRootedCachePath -Path \(Join-Path \$runDirectory 'packages\.php'\)/);
  assert.match(setup, /Get-LaravelRootedCachePath -Path \(Join-Path \$runDirectory 'config\.php'\)/);
  assert.match(setup, /same Windows drive/);
  assert.match(setup, /getCachedPackagesPath\(\)/);
  assert.match(setup, /realpath\(dirname\(\$effectivePath\)\)/);
  assert.match(setup, /VIEW_COMPILED_PATH/);
  assert.match(setup, /Compiled views are not isolated in the writable demo directory/);
  assert.doesNotMatch(setup, /\$env:APP_PACKAGES_CACHE\s*=\s*Join-Path \$runDirectory/);

  const backend = 'C:\\Users\\demo\\repo\\backend';
  const target = 'C:\\Users\\demo\\AppData\\Local\\Temp\\RestoFlow-demo\\packages.php';
  const driveRootedTarget = target.slice(path.win32.parse(target).root.length - 1);
  const normalizeLikeLaravel = (value) => value.startsWith('/') || value.startsWith('\\')
    ? value
    : `${backend}\\${value}`;

  const brokenAbsolute = normalizeLikeLaravel(target);
  assert.notEqual(path.win32.resolve(brokenAbsolute), path.win32.resolve(target));
  assert.equal(path.win32.resolve(backend, normalizeLikeLaravel(driveRootedTarget)), path.win32.resolve(target));
});

test('demo migration verification requires the complete migration set and Pack 10 migrations', async () => {
  const [setup, entries] = await Promise.all([
    readFile(scriptPath, 'utf8'),
    readdir(path.join(repositoryRoot, 'backend/database/migrations')),
  ]);
  const migrationNames = entries.filter((name) => name.endsWith('.php')).map((name) => name.slice(0, -4));
  const requiredPack10 = [
    '2026_12_10_020000_add_restaurant_floor_zones',
    '2026_12_10_030000_add_manual_table_reservations',
    '2026_12_10_040000_add_dine_in_order_feedback',
    '2026_12_10_050000_add_table_session_mutations',
    '2026_12_10_060000_add_zone_product_prices',
    '2026_12_12_010000_add_pack10_food_declarations',
  ];

  assert.ok(migrationNames.length > 21, 'Regression requires a migration chain longer than the obsolete fixed count.');
  assert.match(setup, /glob\(getcwd\(\).*database.*migrations.*\*\.php/);
  assert.match(setup, /array_diff\(\$expectedMigrations, \$appliedMigrations\)/);
  assert.match(setup, /array_diff\(\$appliedMigrations, \$expectedMigrations\)/);
  assert.doesNotMatch(setup, /\$migrationCount\s*!==\s*21/);
  for (const migration of requiredPack10) {
    assert.ok(migrationNames.includes(migration), `Expected migration missing from repository: ${migration}`);
    assert.ok(setup.includes(migration), `Demo preflight must require ${migration}`);
  }
});

test('Vite child processes do not inherit backend or demo credentials', async () => {
  const setup = await readFile(scriptPath, 'utf8');
  const clearStart = setup.indexOf('$viteEnvironmentNames = @(');
  const restoreStart = setup.indexOf('foreach ($name in $viteEnvironmentNames)', clearStart);
  const startVite = setup.indexOf('Start-Process -FilePath $nodeCommand.Source', restoreStart);
  const restoreEnvironment = setup.indexOf('foreach ($name in $viteEnvironmentNames)', startVite);
  const clearBlock = setup.slice(clearStart, restoreStart);

  assert.ok(clearStart >= 0 && restoreStart > clearStart && startVite > restoreStart && restoreEnvironment > startVite);
  for (const secretOrDatabaseVariable of ['APP_KEY', 'DB_DATABASE', 'DB_PASSWORD', 'RESTOFLOW_PACK11_DEMO_PASSWORD']) {
    assert.ok(clearBlock.includes(`'${secretOrDatabaseVariable}'`));
  }
  assert.doesNotMatch(clearBlock, /'RESTOFLOW_DEV_HOST'|'RESTOFLOW_API_HOST'/);
});

test('demo seeder compares canonical Windows paths without case-sensitive false rejection', async () => {
  const seeder = await readFile(path.join(repositoryRoot, 'backend/database/seeders/Pack11ReleaseDemoSeeder.php'), 'utf8');
  assert.match(seeder, /private function sameFilesystemPath\(string \$left, string \$right\): bool/);
  assert.match(seeder, /PHP_OS_FAMILY === 'Windows'\s*\? strcasecmp\(\$left, \$right\) === 0/);
  assert.match(seeder, /realpath\(\$database\)/);
  assert.match(seeder, /sameFilesystemPath\(\$resolvedTemporaryRoot, dirname\(\$resolvedDatabase\)\)/);

  const canonical = 'C:\\Users\\bouzo\\AppData\\Local\\Temp\\RestoFlow-Pack11-E2E-a.sqlite';
  const windowsRealpath = 'c:\\users\\bouzo\\appdata\\local\\temp\\restoflow-pack11-e2e-a.sqlite';
  assert.equal(canonical.toLowerCase(), windowsRealpath.toLowerCase());
});

test('demo setup exits with failure when preparation is not ready', async () => {
  const setup = await readFile(scriptPath, 'utf8');
  assert.match(setup, /if \(\$status -ne 'ready'\) \{\s*exit 1\s*\}\s*$/);
});
