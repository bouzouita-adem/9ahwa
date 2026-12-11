import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';

const runner = await readFile(new URL('./run-mariadb-integration.ps1', import.meta.url), 'utf8');

test('local MariaDB runner is pinned to the disposable loopback schema', () => {
  assert.match(runner, /\$expectedHost\s*=\s*'127\.0\.0\.1'/);
  assert.match(runner, /\$expectedPort\s*=\s*3306/);
  assert.match(runner, /\$expectedDatabase\s*=\s*'restoflow_v3_integration_test'/);
  assert.match(runner, /CURRENT_USER\(\)/);
  assert.match(runner, /DATABASE\(\)/);
  assert.match(runner, /SHOW GRANTS/);
  assert.match(runner, /\['DELETE', 'INSERT', 'SELECT', 'TRIGGER', 'UPDATE'\]/);
  assert.doesNotMatch(runner, /restoflow_v3(?!_integration_test)/i);
});

test('local MariaDB runner verifies direct and Laravel identities before enabling fixtures', () => {
  const directPreflight = runner.indexOf('& $PhpPath $pdoCheckPath');
  const laravelPreflight = runner.indexOf('& $PhpPath $laravelCheckPath');
  const enableOptIn = runner.indexOf("$env:RESTOFLOW_MYSQL_INTEGRATION = '1'");
  const testCommand = runner.indexOf('& $PhpPath artisan test');
  assert.ok(directPreflight >= 0 && directPreflight < laravelPreflight);
  assert.ok(laravelPreflight < enableOptIn && enableOptIn < testCommand);
  assert.match(runner, /\[switch\] \$RunIntegrationTests/);
  assert.doesNotMatch(runner, /GITHUB_ACTIONS\s*=/i);
});

test('local MariaDB runner cannot migrate, provision accounts, or target a protected schema', () => {
  assert.doesNotMatch(runner, /artisan\s+migrate(?::fresh|:refresh|:reset)?\b/i);
  assert.doesNotMatch(runner, /\bCREATE\s+USER\b|\bGRANT\s+(?:SELECT|INSERT|UPDATE|DELETE|ALL)\b|\bDROP\s+DATABASE\b|\bTRUNCATE\s+TABLE\b/i);
  assert.doesNotMatch(runner, /restoflow_v3(?!_integration_test)/i);
});

test('local MariaDB runner uses a private prompt and suppresses credentials', () => {
  assert.match(runner, /Get-Credential/);
  assert.match(runner, /SecureStringToBSTR/);
  assert.match(runner, /ZeroFreeBSTR/);
  assert.match(runner, /'DB_PASSWORD'/);
  assert.doesNotMatch(runner, /Write-(?:Output|Host).*DB_PASSWORD|Write-(?:Output|Host).*password/i);
  assert.match(runner, /foreach \(\$name in \$environmentNames\)[\s\S]*?SetEnvironmentVariable\(\$name, \$originalEnvironment\[\$name\], 'Process'\)/);
});
