param(
    [Parameter(Mandatory = $true)]
    [string] $PhpPath,
    [switch] $RunIntegrationTests
)

$ErrorActionPreference = 'Stop'

$expectedHost = '127.0.0.1'
$expectedPort = 3306
$expectedDatabase = 'restoflow_v3_integration_test'
$repositoryRoot = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '..'))
$backendRoot = Join-Path $repositoryRoot 'backend'

if (-not (Test-Path -LiteralPath $PhpPath -PathType Leaf)) {
    throw 'The supplied PHP CLI executable was not found.'
}
if (-not (Test-Path -LiteralPath (Join-Path $backendRoot 'artisan') -PathType Leaf) -or
    -not (Test-Path -LiteralPath (Join-Path $backendRoot 'vendor\autoload.php') -PathType Leaf)) {
    throw 'Laravel source or installed dependencies are unavailable.'
}

try {
    $runtimeJson = & $PhpPath -r 'echo json_encode(["version" => PHP_VERSION, "pdo_mysql" => extension_loaded("pdo_mysql"), "mysql_driver" => in_array("mysql", PDO::getAvailableDrivers(), true)]);' 2>$null
    if ($LASTEXITCODE -ne 0) {
        throw 'PHP CLI could not start under the current Windows policy.'
    }
    $runtime = $runtimeJson | ConvertFrom-Json
} catch {
    throw 'PHP CLI is blocked or unavailable. Use an administrator-approved PHP executable; do not disable Windows security controls.'
}
if (-not $runtime.pdo_mysql -or -not $runtime.mysql_driver) {
    throw 'The supplied PHP CLI lacks PDO MySQL support.'
}
if ([version] $runtime.version -lt [version] '8.3.0') {
    throw 'Laravel 13 integration tests require PHP 8.3 or later.'
}

$credential = Get-Credential -Message 'Enter the existing runtime account scoped only to restoflow_v3_integration_test. Do not use root.'
$databaseUser = [string] $credential.UserName
if ([string]::IsNullOrWhiteSpace($databaseUser) -or $databaseUser -notmatch '^[A-Za-z0-9_.-]{1,64}$' -or
    $databaseUser -match '(?i)^root$') {
    throw 'Use a non-root account name without a host suffix.'
}

$temporaryRoot = [IO.Path]::GetFullPath([IO.Path]::GetTempPath())
if (-not $temporaryRoot.EndsWith([IO.Path]::DirectorySeparatorChar)) {
    $temporaryRoot += [IO.Path]::DirectorySeparatorChar
}
$temporaryDirectory = Join-Path $temporaryRoot ('RestoFlow-MariaDB-Local-' + [guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $temporaryDirectory | Out-Null
$resolvedTemporaryDirectory = [IO.Path]::GetFullPath((Resolve-Path -LiteralPath $temporaryDirectory).Path)
if (-not $resolvedTemporaryDirectory.StartsWith($temporaryRoot, [StringComparison]::OrdinalIgnoreCase)) {
    throw 'Temporary runner files resolved outside the system temporary directory.'
}

$environmentNames = @(
    'APP_ENV', 'APP_KEY', 'APP_DEBUG', 'APP_CONFIG_CACHE', 'APP_PACKAGES_CACHE', 'APP_SERVICES_CACHE', 'APP_ROUTES_CACHE', 'APP_EVENTS_CACHE',
    'DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD', 'DB_URL', 'DATABASE_URL', 'DB_SOCKET',
    'RESTOFLOW_MYSQL_INTEGRATION', 'CACHE_STORE', 'SESSION_DRIVER', 'QUEUE_CONNECTION', 'MAIL_MAILER', 'RESTOFLOW_REPO_ROOT'
)
$originalEnvironment = @{}
foreach ($name in $environmentNames) {
    $originalEnvironment[$name] = [Environment]::GetEnvironmentVariable($name, 'Process')
}
$passwordBstr = [IntPtr]::Zero
$databasePassword = $null
$testExitCode = 0

try {
    $passwordBstr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($credential.Password)
    $databasePassword = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($passwordBstr)

    $keyBytes = New-Object byte[] 32
    $random = [Security.Cryptography.RandomNumberGenerator]::Create()
    try {
        $random.GetBytes($keyBytes)
        $processKey = 'base64:' + [Convert]::ToBase64String($keyBytes)
    } finally {
        $random.Dispose()
        [Array]::Clear($keyBytes, 0, $keyBytes.Length)
    }

    $env:APP_ENV = 'testing'
    $env:APP_KEY = $processKey
    $env:APP_DEBUG = 'false'
    $env:APP_CONFIG_CACHE = Join-Path $resolvedTemporaryDirectory 'config.php'
    $env:APP_PACKAGES_CACHE = Join-Path $resolvedTemporaryDirectory 'packages.php'
    $env:APP_SERVICES_CACHE = Join-Path $resolvedTemporaryDirectory 'services.php'
    $env:APP_ROUTES_CACHE = Join-Path $resolvedTemporaryDirectory 'routes.php'
    $env:APP_EVENTS_CACHE = Join-Path $resolvedTemporaryDirectory 'events.php'
    $env:DB_CONNECTION = 'mysql'
    $env:DB_HOST = $expectedHost
    $env:DB_PORT = [string] $expectedPort
    $env:DB_DATABASE = $expectedDatabase
    $env:DB_USERNAME = $databaseUser
    $env:DB_PASSWORD = $databasePassword
    $env:DB_URL = ''
    $env:DATABASE_URL = ''
    $env:DB_SOCKET = ''
    $env:RESTOFLOW_MYSQL_INTEGRATION = '0'
    $env:CACHE_STORE = 'array'
    $env:SESSION_DRIVER = 'array'
    $env:QUEUE_CONNECTION = 'sync'
    $env:MAIL_MAILER = 'array'
    $env:RESTOFLOW_REPO_ROOT = $repositoryRoot

    $pdoCheckPath = Join-Path $resolvedTemporaryDirectory 'pdo-preflight.php'
    $laravelCheckPath = Join-Path $resolvedTemporaryDirectory 'laravel-connection-preflight.php'
    $pdoCheck = @'
<?php
declare(strict_types=1);
function abortCheck(string $message): never { fwrite(STDERR, $message.PHP_EOL); exit(1); }
if (!extension_loaded('pdo_mysql') || !in_array('mysql', PDO::getAvailableDrivers(), true)) abortCheck('PDO MySQL is unavailable.');
if (getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_PORT') !== '3306' || getenv('DB_DATABASE') !== 'restoflow_v3_integration_test'
    || getenv('DB_URL') !== '' || getenv('DATABASE_URL') !== '' || getenv('DB_SOCKET') !== '') abortCheck('Explicit target configuration failed.');
$username = (string) getenv('DB_USERNAME');
if ($username === '' || strcasecmp($username, 'root') === 0) abortCheck('A non-root scoped account is required.');
try {
    $pdo = new PDO('mysql:host=127.0.0.1;port=3306;dbname=restoflow_v3_integration_test;charset=utf8mb4', $username, (string) getenv('DB_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
    $identity = $pdo->query('SELECT DATABASE() AS schema_name, @@port AS server_port, CURRENT_USER() AS effective_user, VERSION() AS server_version')->fetch(PDO::FETCH_ASSOC);
    if (($identity['schema_name'] ?? null) !== 'restoflow_v3_integration_test' || (int) ($identity['server_port'] ?? 0) !== 3306
        || !str_contains(strtolower((string) ($identity['server_version'] ?? '')), 'mariadb')
        || !preg_match('/^11\.4\./', (string) ($identity['server_version'] ?? ''))) abortCheck('MariaDB server or target identity did not match the approved integration environment.');
    [$account, $host] = array_pad(explode('@', (string) ($identity['effective_user'] ?? ''), 2), 2, '');
    if ($account !== $username || $host !== '127.0.0.1' || strcasecmp($account, 'root') === 0) abortCheck('Effective database account did not match the supplied scoped account.');

    $schemaGrantCount = 0;
    foreach ($pdo->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN) as $grant) {
        $grant = preg_replace('/\s+/', ' ', trim((string) $grant)) ?? '';
        if (stripos($grant, 'GRANT OPTION') !== false) abortCheck('The integration account has an unapproved grant option.');
        if (preg_match('/^GRANT USAGE ON \*\.\*/i', $grant) === 1) continue;
        if (!preg_match('/^GRANT\s+(.+?)\s+ON\s+`?restoflow_v3_integration_test`?\.\*/i', $grant, $matches)) abortCheck('Effective grants include an unapproved global, role, or other-schema privilege.');
        $privileges = array_map('trim', explode(',', strtoupper($matches[1])));
        sort($privileges);
        $expected = ['DELETE', 'INSERT', 'SELECT', 'TRIGGER', 'UPDATE'];
        if ($privileges !== $expected) abortCheck('The test account does not have the exact approved integration privileges.');
        $schemaGrantCount++;
    }
    if ($schemaGrantCount !== 1) abortCheck('The effective schema grant could not be verified exactly.');

    $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('migrations', $tables, true)) abortCheck('The integration schema has no Laravel migration history.');
    $expectedMigrations = [];
    foreach (glob(getenv('RESTOFLOW_REPO_ROOT').DIRECTORY_SEPARATOR.'backend'.DIRECTORY_SEPARATOR.'database'.DIRECTORY_SEPARATOR.'migrations'.DIRECTORY_SEPARATOR.'*.php') as $path) {
        $expectedMigrations[] = basename($path, '.php');
    }
    $applied = $pdo->query('SELECT migration FROM migrations')->fetchAll(PDO::FETCH_COLUMN);
    $missing = array_values(array_diff($expectedMigrations, $applied));
    if ($missing !== []) abortCheck('The disposable schema is missing current forward migrations; no migration was run.');
    $requiredTables = ['restaurants', 'users', 'menu_products', 'dining_tables', 'table_payments', 'financial_audit_events',
        'takeaway_orders', 'takeaway_order_items', 'restaurant_printers', 'print_jobs', 'table_session_mutations', 'table_zone_product_prices'];
    if (array_diff($requiredTables, $tables) !== []) abortCheck('The disposable schema is missing required application tables.');
    echo 'PDO preflight PASS: MariaDB 11.4, exact disposable schema, scoped account, effective grants, and current migration chain verified.'.PHP_EOL;
} catch (Throwable) {
    abortCheck('PDO preflight failed; no schema or data was modified. Connection details and credentials were suppressed.');
}
'@
    $laravelCheck = @'
<?php
declare(strict_types=1);
function abortLaravelCheck(string $message): never { fwrite(STDERR, $message.PHP_EOL); exit(1); }
$root = (string) getenv('RESTOFLOW_REPO_ROOT');
chdir($root.DIRECTORY_SEPARATOR.'backend');
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$config = $app->make('config');
$mysql = $config->get('database.connections.mysql', []);
if ($app->configurationIsCached() || $config->get('database.default') !== 'mysql'
    || ($mysql['host'] ?? null) !== '127.0.0.1' || (string) ($mysql['port'] ?? '') !== '3306'
    || ($mysql['database'] ?? null) !== 'restoflow_v3_integration_test'
    || ($mysql['username'] ?? null) !== getenv('DB_USERNAME') || (string) ($mysql['password'] ?? '') !== (string) getenv('DB_PASSWORD')
    || (string) ($mysql['url'] ?? '') !== '' || (string) ($mysql['unix_socket'] ?? '') !== ''
    || getenv('DB_URL') !== '' || getenv('DATABASE_URL') !== '' || getenv('DB_SOCKET') !== '') abortLaravelCheck('Laravel configuration is cached or differs from the approved test target.');
try {
    $connection = Illuminate\Support\Facades\DB::connection('mysql');
    $identity = $connection->selectOne('SELECT DATABASE() AS schema_name, @@port AS server_port, CURRENT_USER() AS effective_user');
    [$account, $host] = array_pad(explode('@', (string) $identity->effective_user, 2), 2, '');
    if ($connection->getDriverName() !== 'mysql' || $connection->getDatabaseName() !== 'restoflow_v3_integration_test'
        || $identity->schema_name !== 'restoflow_v3_integration_test' || (int) $identity->server_port !== 3306
        || $account !== getenv('DB_USERNAME') || $host !== '127.0.0.1' || strcasecmp($account, 'root') === 0) abortLaravelCheck('Laravel effective connection did not match the approved scoped test identity.');
    echo 'Laravel connection preflight PASS: exact test schema and scoped account verified.'.PHP_EOL;
} catch (Throwable) {
    abortLaravelCheck('Laravel connection preflight failed; integration tests were not started. Credentials and connection strings were suppressed.');
}
'@
    Set-Content -LiteralPath $pdoCheckPath -Encoding Ascii -Value $pdoCheck
    Set-Content -LiteralPath $laravelCheckPath -Encoding Ascii -Value $laravelCheck

    foreach ($path in @($pdoCheckPath, $laravelCheckPath)) {
        & $PhpPath -l $path 2>$null | Out-Null
        if ($LASTEXITCODE -ne 0) {
            throw 'A generated read-only PHP preflight failed syntax validation; no integration test was started.'
        }
    }

    & $PhpPath $pdoCheckPath
    if ($LASTEXITCODE -ne 0) {
        throw 'Disposable MariaDB preflight failed; no integration test was started.'
    }
    Push-Location -LiteralPath $backendRoot
    try {
        & $PhpPath $laravelCheckPath
        if ($LASTEXITCODE -ne 0) {
            throw 'Laravel connection identity failed; no integration test was started.'
        }

        if ($RunIntegrationTests) {
            $env:RESTOFLOW_MYSQL_INTEGRATION = '1'
            Write-Output 'Starting MariaDB integration tests. They create and clean synthetic fixtures only in the verified disposable schema.'
            & $PhpPath artisan test --testsuite=Feature --filter='MariaDb(FinancialSecurity|Pack06AProductOptions|Pack06BTakeawayWorkflow|Pack06COptionGroups|Pack07Printing|Pack10TableSessionMutation)IntegrationTest'
            $testExitCode = $LASTEXITCODE
        } else {
            Write-Output 'Preflight complete. No application tests, migrations, account provisioning, or database writes were run.'
        }
    } finally {
        Pop-Location
    }
} finally {
    [Environment]::SetEnvironmentVariable('RESTOFLOW_MYSQL_INTEGRATION', '0', 'Process')
    foreach ($name in $environmentNames) {
        [Environment]::SetEnvironmentVariable($name, $originalEnvironment[$name], 'Process')
    }
    if ($passwordBstr -ne [IntPtr]::Zero) {
        [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($passwordBstr)
    }
    $databasePassword = $null
    $processKey = $null
    $credential = $null
    if (Test-Path -LiteralPath $resolvedTemporaryDirectory) {
        $cleanupPath = [IO.Path]::GetFullPath((Resolve-Path -LiteralPath $resolvedTemporaryDirectory).Path)
        if ($cleanupPath.StartsWith($temporaryRoot, [StringComparison]::OrdinalIgnoreCase) -and
            $cleanupPath -eq $resolvedTemporaryDirectory -and $cleanupPath -match 'RestoFlow-MariaDB-Local-[0-9a-f]{32}$') {
            Remove-Item -LiteralPath $cleanupPath -Recurse -Force
        } else {
            Write-Warning 'Temporary preflight files were left in place because their path did not match the generated temporary directory.'
        }
    }
}

if ($testExitCode -ne 0) {
    exit $testExitCode
}
