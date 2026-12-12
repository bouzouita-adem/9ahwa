[CmdletBinding()]
param(
    [string] $PhpPath = 'C:\php84\php.exe'
)

$ErrorActionPreference = 'Stop'
$repositoryRoot = Split-Path -Parent $PSScriptRoot
$backendRoot = Join-Path $repositoryRoot 'backend'
$temporaryRoot = [IO.Path]::GetFullPath([IO.Path]::GetTempPath()).TrimEnd('\', '/')
$runId = [guid]::NewGuid().ToString('N')
$databasePath = Join-Path $temporaryRoot "RestoFlow-Pack11-E2E-$runId.sqlite"
$runDirectory = Join-Path $temporaryRoot "RestoFlow-Pack11-E2E-run-$runId"
$manifestPath = Join-Path $runDirectory 'demo-manifest.json'
$statusPath = Join-Path $runDirectory 'status.txt'
$backendDrive = [IO.Path]::GetPathRoot([IO.Path]::GetFullPath($backendRoot))
$temporaryDrive = [IO.Path]::GetPathRoot($temporaryRoot)

function Get-LaravelRootedCachePath {
    param(
        [Parameter(Mandatory = $true)][string] $Path,
        [Parameter(Mandatory = $true)][string] $ExpectedDrive
    )

    $fullPath = [IO.Path]::GetFullPath($Path)
    $pathDrive = [IO.Path]::GetPathRoot($fullPath)
    if (-not [StringComparer]::OrdinalIgnoreCase.Equals($pathDrive, $ExpectedDrive)) {
        throw 'Laravel demo caches and backend must be on the same Windows drive.'
    }

    # Laravel recognizes a drive-rooted Windows path only after removing the
    # drive letter, leaving a root-relative path such as \Users\... .
    $rootedPath = $fullPath.Substring($pathDrive.Length - 1)
    if (-not $rootedPath.StartsWith('\', [StringComparison]::Ordinal)) {
        throw 'Could not normalize the Laravel cache path for Windows.'
    }

    return $rootedPath
}

if (-not (Test-Path -LiteralPath $PhpPath -PathType Leaf)) {
    throw 'Approved PHP CLI was not found.'
}
if (-not (Test-Path -LiteralPath (Join-Path $backendRoot 'vendor\autoload.php') -PathType Leaf)) {
    throw 'Backend Composer dependencies are unavailable.'
}
foreach ($app in @('business-app', 'client-app', 'admin-app')) {
    if (-not (Test-Path -LiteralPath (Join-Path $repositoryRoot "$app\node_modules\vite\bin\vite.js") -PathType Leaf)) {
        throw "Vite dependencies are unavailable for $app."
    }
}

$requiredPorts = @(8000, 5173, 5174, 5175)
$occupiedPorts = @(Get-NetTCPConnection -State Listen -ErrorAction SilentlyContinue |
    Where-Object { $requiredPorts -contains $_.LocalPort } |
    Select-Object -ExpandProperty LocalPort -Unique)
if ($occupiedPorts.Count -gt 0) {
    throw "Required demo ports are already occupied: $($occupiedPorts -join ', '). Nothing was changed."
}

New-Item -ItemType Directory -Path $runDirectory | Out-Null
Set-Content -LiteralPath $statusPath -Value 'running' -Encoding Ascii
Write-Output "Demo setup status file: $statusPath"
$fileHandle = [IO.File]::Open($databasePath, [IO.FileMode]::CreateNew, [IO.FileAccess]::ReadWrite, [IO.FileShare]::None)
$fileHandle.Dispose()
$resolvedDatabasePath = [IO.Path]::GetFullPath((Resolve-Path -LiteralPath $databasePath).Path)
if (-not $resolvedDatabasePath.StartsWith($temporaryRoot + [IO.Path]::DirectorySeparatorChar, [StringComparison]::OrdinalIgnoreCase)) {
    throw 'The generated SQLite path escaped the system temporary directory.'
}
if ((Split-Path -Parent $resolvedDatabasePath) -ne $temporaryRoot -or
    [IO.Path]::GetFileName($resolvedDatabasePath) -notmatch '^RestoFlow-Pack11-E2E-[a-f0-9]{32}\.sqlite$') {
    throw 'The generated SQLite path does not match the dedicated release-demo pattern.'
}

$environmentNames = @(
    'APP_ENV', 'APP_KEY', 'APP_CONFIG_CACHE', 'APP_PACKAGES_CACHE', 'APP_SERVICES_CACHE', 'APP_ROUTES_CACHE', 'APP_EVENTS_CACHE',
    'DB_CONNECTION', 'DB_DATABASE', 'DB_URL', 'DATABASE_URL', 'DB_SOCKET', 'DB_HOST', 'DB_PORT', 'DB_USERNAME', 'DB_PASSWORD',
    'RESTOFLOW_MYSQL_INTEGRATION', 'RESTOFLOW_PACK11_DEMO_PASSWORD', 'CACHE_STORE', 'SESSION_DRIVER', 'QUEUE_CONNECTION',
    'MAIL_MAILER', 'LOG_CHANNEL', 'VIEW_COMPILED_PATH', 'RESTOFLOW_DEV_HOST', 'RESTOFLOW_API_HOST', 'RESTOFLOW_PACK11_CACHE_ROOT',
    'APP_URL', 'CLIENT_APP_URL', 'VITE_CLIENT_APP_URL'
)
$originalEnvironment = @{}
foreach ($name in $environmentNames) {
    $originalEnvironment[$name] = [Environment]::GetEnvironmentVariable($name, 'Process')
}

$startedProcesses = @()
$password = $null
$passwordPointer = [IntPtr]::Zero
$securePassword = $null
$status = 'failed'
try {
    $keyBytes = New-Object byte[] 32
    $random = [Security.Cryptography.RandomNumberGenerator]::Create()
    try {
        $random.GetBytes($keyBytes)
        $processAppKey = 'base64:' + [Convert]::ToBase64String($keyBytes)
    } finally {
        $random.Dispose()
        [Array]::Clear($keyBytes, 0, $keyBytes.Length)
    }

    $env:APP_ENV = 'local'
    $env:APP_KEY = $processAppKey
    if (-not [StringComparer]::OrdinalIgnoreCase.Equals($backendDrive, $temporaryDrive)) {
        throw 'The temporary directory and backend must be on the same Windows drive for isolated Laravel caches.'
    }
    $env:RESTOFLOW_PACK11_CACHE_ROOT = [IO.Path]::GetFullPath($runDirectory)
    $env:APP_CONFIG_CACHE = Get-LaravelRootedCachePath -Path (Join-Path $runDirectory 'config.php') -ExpectedDrive $backendDrive
    $env:APP_PACKAGES_CACHE = Get-LaravelRootedCachePath -Path (Join-Path $runDirectory 'packages.php') -ExpectedDrive $backendDrive
    $env:APP_SERVICES_CACHE = Get-LaravelRootedCachePath -Path (Join-Path $runDirectory 'services.php') -ExpectedDrive $backendDrive
    $env:APP_ROUTES_CACHE = Get-LaravelRootedCachePath -Path (Join-Path $runDirectory 'routes.php') -ExpectedDrive $backendDrive
    $env:APP_EVENTS_CACHE = Get-LaravelRootedCachePath -Path (Join-Path $runDirectory 'events.php') -ExpectedDrive $backendDrive
    $env:DB_CONNECTION = 'sqlite'
    $env:DB_DATABASE = $resolvedDatabasePath
    $env:DB_URL = ''
    $env:DATABASE_URL = ''
    $env:DB_SOCKET = ''
    $env:DB_HOST = '127.0.0.1'
    $env:DB_PORT = '3306'
    $env:DB_USERNAME = 'isolated_sqlite_demo'
    $env:DB_PASSWORD = ''
    $env:RESTOFLOW_MYSQL_INTEGRATION = '0'
    $env:CACHE_STORE = 'array'
    $env:SESSION_DRIVER = 'array'
    $env:QUEUE_CONNECTION = 'sync'
    $env:MAIL_MAILER = 'array'
    $env:LOG_CHANNEL = 'stderr'
    $env:VIEW_COMPILED_PATH = Join-Path $runDirectory 'views'
    $env:RESTOFLOW_DEV_HOST = '127.0.0.1'
    $env:RESTOFLOW_API_HOST = '127.0.0.1'
    $env:APP_URL = 'http://127.0.0.1:8000'
    $env:CLIENT_APP_URL = 'http://127.0.0.1:5173'
    $env:VITE_CLIENT_APP_URL = 'http://127.0.0.1:5173'
    New-Item -ItemType Directory -Path $env:VIEW_COMPILED_PATH | Out-Null

    $securePassword = Read-Host 'Choose a private synthetic demo password (16–128 characters)' -AsSecureString
    $passwordPointer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($securePassword)
    $password = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($passwordPointer)
    if ($password.Length -lt 16 -or $password.Length -gt 128) {
        throw 'The synthetic demo password must be between 16 and 128 characters; no fixture records were written.'
    }
    $env:RESTOFLOW_PACK11_DEMO_PASSWORD = $password

    $preflightPath = Join-Path $runDirectory 'preflight.php'
    @'
<?php
require getcwd() . '/vendor/autoload.php';
$app = require getcwd() . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$config = $app->make('config');
$connection = $app->make('db')->connection();
$database = (string) $connection->getDatabaseName();
$resolved = realpath($database);
$temporaryRoot = realpath(sys_get_temp_dir());
$expected = realpath((string) getenv('DB_DATABASE'));
$isolationFailures = [];
if ($config->get('database.default') !== 'sqlite' || $connection->getDriverName() !== 'sqlite') {
    $isolationFailures[] = 'driver';
}
if (!$resolved) {
    $isolationFailures[] = 'effective_database_path';
}
if (!$expected) {
    $isolationFailures[] = 'configured_database_path';
}
if (!$temporaryRoot || !$resolved || !hash_equals($temporaryRoot, dirname($resolved))) {
    $isolationFailures[] = 'temporary_database_scope';
}
if ($resolved && $expected && !hash_equals($expected, $resolved)) {
    $isolationFailures[] = 'configured_database_mismatch';
}
if (!$resolved || preg_match('/^RestoFlow-Pack11-E2E-[a-f0-9]{32}\.sqlite$/i', basename($resolved)) !== 1) {
    $isolationFailures[] = 'synthetic_database_name';
}
if ($config->get('database.connections.sqlite.url') || getenv('DB_URL') || getenv('DATABASE_URL') || getenv('DB_SOCKET')) {
    $isolationFailures[] = 'connection_override';
}
if (getenv('RESTOFLOW_MYSQL_INTEGRATION') !== '0') {
    $isolationFailures[] = 'integration_flag';
}
if ($isolationFailures) {
    fwrite(STDERR, 'Demo isolation preflight failed: ' . implode(', ', $isolationFailures) . "; no migration or seed should run.\n");
    exit(31);
}
$cacheRoot = realpath((string) getenv('RESTOFLOW_PACK11_CACHE_ROOT'));
$cachePaths = [
    'APP_CONFIG_CACHE' => $app->getCachedConfigPath(),
    'APP_PACKAGES_CACHE' => $app->getCachedPackagesPath(),
    'APP_SERVICES_CACHE' => $app->getCachedServicesPath(),
    'APP_ROUTES_CACHE' => $app->getCachedRoutesPath(),
    'APP_EVENTS_CACHE' => $app->getCachedEventsPath(),
];
if (!$cacheRoot || !is_writable($cacheRoot)) {
    fwrite(STDERR, "Demo Laravel cache directory is not writable.\n");
    exit(35);
}
$viewPath = realpath((string) getenv('VIEW_COMPILED_PATH'));
$expectedViewPath = realpath($cacheRoot . DIRECTORY_SEPARATOR . 'views');
if (!$viewPath || !$expectedViewPath || !hash_equals($expectedViewPath, $viewPath) || !is_writable($viewPath)) {
    fwrite(STDERR, "Compiled views are not isolated in the writable demo directory.\n");
    exit(37);
}
foreach ($cachePaths as $variable => $effectivePath) {
    $configuredPath = getenv($variable);
    $effectiveDirectory = realpath(dirname($effectivePath));
    if (!is_string($configuredPath) || $configuredPath === '' || $configuredPath[0] !== '\\'
        || preg_match('/^[A-Za-z]:[\\\\\/]/', $configuredPath) === 1
        || !$effectiveDirectory || !hash_equals($cacheRoot, $effectiveDirectory)
        || basename($effectivePath) !== basename($configuredPath) || !is_writable($effectiveDirectory)) {
        fwrite(STDERR, "A Laravel cache path did not resolve to the isolated writable demo directory.\n");
        exit(36);
    }
}
$phase = $argv[1] ?? '';
$tableCount = (int) $connection->selectOne("SELECT COUNT(*) AS total FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->total;
if ($phase === 'before' && $tableCount !== 0) {
    fwrite(STDERR, "Fresh demo database unexpectedly contains tables.\n");
    exit(32);
}
if ($phase === 'after-migrate') {
    if ($tableCount < 20 || !$app->make('db')->table('migrations')->exists()) {
        fwrite(STDERR, "Expected migration chain is missing from the demo database.\n");
        exit(33);
    }
    $migrationFiles = glob(getcwd() . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . '*.php') ?: [];
    $expectedMigrations = array_map(static fn (string $file): string => basename($file, '.php'), $migrationFiles);
    sort($expectedMigrations, SORT_STRING);
    $migrationTable = $app->make('db')->table('migrations');
    $appliedMigrations = $migrationTable->orderBy('migration')->pluck('migration')->all();
    sort($appliedMigrations, SORT_STRING);
    $requiredPack10Migrations = [
        '2026_12_10_020000_add_restaurant_floor_zones',
        '2026_12_10_030000_add_manual_table_reservations',
        '2026_12_10_040000_add_dine_in_order_feedback',
        '2026_12_10_050000_add_table_session_mutations',
        '2026_12_10_060000_add_zone_product_prices',
        '2026_12_12_010000_add_pack10_food_declarations',
    ];
    $missingMigrations = array_values(array_diff($expectedMigrations, $appliedMigrations));
    $unexpectedMigrations = array_values(array_diff($appliedMigrations, $expectedMigrations));
    if ($missingMigrations || $unexpectedMigrations
        || array_diff($requiredPack10Migrations, $appliedMigrations)
        || $app->make('db')->table('restaurants')->exists() || $app->make('db')->table('users')->exists()) {
        fwrite(STDERR, "Migrated demo database is not the expected empty synthetic schema.\n");
        exit(34);
    }
    $migrationCount = count($appliedMigrations);
}
echo "Verified SQLite demo target: {$resolved}; phase={$phase}; tables={$tableCount}; migrations=" . ($migrationCount ?? 0) . ".\n";
'@ | Set-Content -LiteralPath $preflightPath -Encoding Ascii

Set-Location -LiteralPath $backendRoot
& $PhpPath $preflightPath before
if ($LASTEXITCODE -ne 0) { throw 'SQLite target verification failed; migration was not started.' }

& $PhpPath artisan migrate --database=sqlite --force --no-interaction
if ($LASTEXITCODE -ne 0) { throw 'Forward migration chain failed on the fresh synthetic SQLite database.' }

& $PhpPath $preflightPath after-migrate
if ($LASTEXITCODE -ne 0) { throw 'Post-migration target verification failed; seeding was not started.' }

& $PhpPath artisan db:seed --class='Database\Seeders\Pack11ReleaseDemoSeeder' --force --no-interaction
if ($LASTEXITCODE -ne 0) { throw 'Synthetic demo seeding failed.' }

$verifyScript = Join-Path $runDirectory 'verify-demo.php'
@'
<?php
$path = realpath((string) getenv('DB_DATABASE'));
$temporaryRoot = realpath(sys_get_temp_dir());
if (!$path || !$temporaryRoot || !hash_equals($temporaryRoot, dirname($path))
    || preg_match('/^RestoFlow-Pack11-E2E-[a-f0-9]{32}\.sqlite$/i', basename($path)) !== 1) {
    fwrite(STDERR, "Synthetic data verification target failed.\n");
    exit(41);
}
$pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$restaurants = $pdo->query('SELECT slug, pack05_financial_active FROM restaurants ORDER BY slug')->fetchAll(PDO::FETCH_ASSOC);
$users = $pdo->query('SELECT email, role, password FROM users ORDER BY email')->fetchAll(PDO::FETCH_ASSOC);
$expectedRoles = ['admin@pack11.test'=>'super_admin','bar@pack11.test'=>'bar','cashier@pack11.test'=>'cashier',
    'isolation-owner@pack11.test'=>'owner','kitchen@pack11.test'=>'kitchen','owner@pack11.test'=>'owner','waiter@pack11.test'=>'waiter'];
$password = getenv('RESTOFLOW_PACK11_DEMO_PASSWORD');
if (count($restaurants) !== 2 || count($users) !== count($expectedRoles) || !is_string($password)) {
    fwrite(STDERR, "Synthetic fixture count verification failed.\n");
    exit(42);
}
foreach ($restaurants as $restaurant) {
    if ((int) $restaurant['pack05_financial_active'] !== 0) {
        fwrite(STDERR, "A synthetic restaurant was not inactive by default.\n");
        exit(43);
    }
}
foreach ($users as $user) {
    if (($expectedRoles[$user['email']] ?? null) !== $user['role'] || !password_verify($password, $user['password'])) {
        fwrite(STDERR, "Synthetic account role or password-hash verification failed.\n");
        exit(44);
    }
}
$counts = [];
foreach (['menu_products','menu_product_option_groups','menu_product_options','dining_tables','cash_drawers','restaurant_orders','takeaway_orders','table_payments','cash_movements'] as $table) {
    $counts[$table] = (int) $pdo->query("SELECT COUNT(*) FROM \"{$table}\"")->fetchColumn();
}
if ($counts['menu_products'] !== 4 || $counts['menu_product_option_groups'] !== 4 || $counts['menu_product_options'] !== 4
    || $counts['dining_tables'] !== 6 || $counts['cash_drawers'] !== 2
    || $counts['restaurant_orders'] !== 0 || $counts['takeaway_orders'] !== 0
    || $counts['table_payments'] !== 0 || $counts['cash_movements'] !== 0) {
    fwrite(STDERR, "Synthetic fixture or zero-financial baseline verification failed.\n");
    exit(45);
}
echo json_encode(['database'=>$path,'migrations'=>(int)$pdo->query('SELECT COUNT(*) FROM migrations')->fetchColumn(),
    'restaurants'=>array_map(fn($restaurant)=>['slug'=>$restaurant['slug'],'pack05_active'=>(bool)$restaurant['pack05_financial_active']], $restaurants),
    'users'=>count($users),'products'=>$counts['menu_products'],'tables'=>$counts['dining_tables'],
    'drawers'=>$counts['cash_drawers'],'orders'=>0,'payments'=>0,'cash_movements'=>0], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), PHP_EOL;
'@ | Set-Content -LiteralPath $verifyScript -Encoding Ascii

& $PhpPath $verifyScript
if ($LASTEXITCODE -ne 0) { throw 'Synthetic fixture verification failed; services were not started.' }

$env:RESTOFLOW_PACK11_DEMO_PASSWORD = ''
$password = $null
if ($passwordPointer -ne [IntPtr]::Zero) {
    [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($passwordPointer)
    $passwordPointer = [IntPtr]::Zero
}
if ($securePassword) {
    $securePassword.Dispose()
    $securePassword = $null
}

$apiOutput = Join-Path $runDirectory 'api.stdout.log'
$apiError = Join-Path $runDirectory 'api.stderr.log'
$api = Start-Process -FilePath $PhpPath -ArgumentList @('artisan', 'serve', '--host=127.0.0.1', '--port=8000', '--no-reload') `
    -WorkingDirectory $backendRoot -WindowStyle Hidden -RedirectStandardOutput $apiOutput -RedirectStandardError $apiError -PassThru
$startedProcesses += $api

$nodeCommand = Get-Command node.exe -ErrorAction Stop
$apps = @(
    @{ Name = 'business'; Path = (Join-Path $repositoryRoot 'business-app'); Port = 5174 },
    @{ Name = 'client'; Path = (Join-Path $repositoryRoot 'client-app'); Port = 5173 },
    @{ Name = 'admin'; Path = (Join-Path $repositoryRoot 'admin-app'); Port = 5175 }
)
$viteEnvironmentNames = @(
    'APP_ENV', 'APP_KEY', 'APP_CONFIG_CACHE', 'APP_PACKAGES_CACHE', 'APP_SERVICES_CACHE', 'APP_ROUTES_CACHE', 'APP_EVENTS_CACHE',
    'DB_CONNECTION', 'DB_DATABASE', 'DB_URL', 'DATABASE_URL', 'DB_SOCKET', 'DB_HOST', 'DB_PORT', 'DB_USERNAME', 'DB_PASSWORD',
    'RESTOFLOW_MYSQL_INTEGRATION', 'RESTOFLOW_PACK11_DEMO_PASSWORD', 'RESTOFLOW_PACK11_CACHE_ROOT', 'CACHE_STORE',
    'SESSION_DRIVER', 'QUEUE_CONNECTION', 'MAIL_MAILER', 'LOG_CHANNEL', 'VIEW_COMPILED_PATH', 'APP_URL', 'CLIENT_APP_URL'
)
$savedApiEnvironment = @{}
foreach ($name in $viteEnvironmentNames) {
    $savedApiEnvironment[$name] = [Environment]::GetEnvironmentVariable($name, 'Process')
    [Environment]::SetEnvironmentVariable($name, $null, 'Process')
}
try {
    foreach ($app in $apps) {
        $viteScript = Join-Path $app.Path 'node_modules\vite\bin\vite.js'
        $stdout = Join-Path $runDirectory "$($app.Name).stdout.log"
        $stderr = Join-Path $runDirectory "$($app.Name).stderr.log"
        $vite = Start-Process -FilePath $nodeCommand.Source -ArgumentList @("`"$viteScript`"", '--host=127.0.0.1', '--strictPort') `
            -WorkingDirectory $app.Path -WindowStyle Hidden -RedirectStandardOutput $stdout -RedirectStandardError $stderr -PassThru
        $startedProcesses += $vite
    }
} finally {
    foreach ($name in $viteEnvironmentNames) {
        [Environment]::SetEnvironmentVariable($name, $savedApiEnvironment[$name], 'Process')
    }
}

$urls = [ordered]@{
    api_health = 'http://127.0.0.1:8000/api/health'
    business_app = 'http://127.0.0.1:5174/'
    business_api_proxy = 'http://127.0.0.1:5174/api/health'
    client_app = 'http://127.0.0.1:5173/'
    admin_app = 'http://127.0.0.1:5175/'
}
$httpResults = [ordered]@{}
foreach ($entry in $urls.GetEnumerator()) {
    $success = $false
    for ($attempt = 0; $attempt -lt 8 -and -not $success; $attempt++) {
        try {
            $response = Invoke-WebRequest -Uri $entry.Value -UseBasicParsing -TimeoutSec 2
            $success = $response.StatusCode -eq 200
        } catch {
            Start-Sleep -Milliseconds 500
        }
    }
    $httpResults[$entry.Key] = if ($success) { 200 } else { 'unreachable' }
}

$manifest = [ordered]@{
    database = $resolvedDatabasePath
    restaurants = @('pack11-demo-bistro', 'pack11-isolation-cafe')
    accounts = @('owner@pack11.test', 'waiter@pack11.test', 'cashier@pack11.test', 'kitchen@pack11.test', 'bar@pack11.test', 'isolation-owner@pack11.test', 'admin@pack11.test')
    pack05_active = $false
    urls = $urls
    http = $httpResults
    process_ids = @($startedProcesses | ForEach-Object { $_.Id })
    log_directory = $runDirectory
}
$manifest | ConvertTo-Json -Depth 5 | Set-Content -LiteralPath $manifestPath -Encoding UTF8
if (@($httpResults.Values | Where-Object { $_ -ne 200 }).Count -gt 0) {
    throw 'At least one local application or API health endpoint did not return HTTP 200. The manifest records the results and started process IDs.'
}
$status = 'ready'
Set-Content -LiteralPath $statusPath -Value 'ready' -Encoding Ascii
Write-Output "Synthetic demo manifest: $manifestPath"
Write-Output "Synthetic database: $resolvedDatabasePath"
Write-Output "Demo emails: owner@pack11.test, waiter@pack11.test, cashier@pack11.test, kitchen@pack11.test, bar@pack11.test, isolation-owner@pack11.test, admin@pack11.test"
Write-Output "Server check results: $($httpResults | ConvertTo-Json -Compress)"
Write-Output 'The private password was not printed or saved to the manifest.'
} catch {
    $status = 'failed'
    if (Test-Path -LiteralPath $statusPath) {
        Set-Content -LiteralPath $statusPath -Value 'failed' -Encoding Ascii
    }
    Write-Output 'Pack 11 demo setup stopped. No protected database was targeted; inspect this window for a safe diagnostic.'
    Write-Output $_.Exception.Message
} finally {
    if ($passwordPointer -ne [IntPtr]::Zero) {
        [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($passwordPointer)
    }
    if ($securePassword) {
        $securePassword.Dispose()
    }
    $password = $null
    $env:RESTOFLOW_PACK11_DEMO_PASSWORD = ''
    foreach ($name in $environmentNames) {
        [Environment]::SetEnvironmentVariable($name, $originalEnvironment[$name], 'Process')
    }
    if ($status -ne 'ready') {
        Write-Output "Demo setup status: $status; generated SQLite file, if any, was preserved for inspection. Status file: $statusPath"
    }
}

if ($status -ne 'ready') {
    exit 1
}
