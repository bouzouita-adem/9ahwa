param(
    [string] $PhpPath,
    [string] $Filter
)

$ErrorActionPreference = 'Stop'

if ([string]::IsNullOrWhiteSpace($PhpPath)) {
    $phpCommand = Get-Command php -ErrorAction Stop
    $PhpPath = $phpCommand.Source
}

if (-not (Test-Path -LiteralPath $PhpPath -PathType Leaf)) {
    throw 'PHP executable was not found. Pass -PhpPath with a local CLI path.'
}

$repositoryRoot = Split-Path -Parent $PSScriptRoot
$backendRoot = Join-Path $repositoryRoot 'backend'
if (-not (Test-Path -LiteralPath (Join-Path $backendRoot 'vendor\autoload.php') -PathType Leaf)) {
    throw 'Backend dependencies are unavailable; install the existing Composer dependencies first.'
}

$temporaryRoot = [IO.Path]::GetFullPath([IO.Path]::GetTempPath())
if (-not $temporaryRoot.EndsWith([IO.Path]::DirectorySeparatorChar)) {
    $temporaryRoot += [IO.Path]::DirectorySeparatorChar
}
$temporaryDirectory = Join-Path $temporaryRoot ('RestoFlow-Isolated-Tests-' + [guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $temporaryDirectory | Out-Null
$resolvedTemporaryDirectory = [IO.Path]::GetFullPath((Resolve-Path -LiteralPath $temporaryDirectory).Path)
if (-not $resolvedTemporaryDirectory.StartsWith($temporaryRoot, [StringComparison]::OrdinalIgnoreCase)) {
    throw 'Temporary test directory resolved outside the system temporary directory.'
}
if ($resolvedTemporaryDirectory.Length -lt 4 -or $resolvedTemporaryDirectory[1] -ne ':') {
    throw 'This runner requires a drive-letter Windows temporary path.'
}

$originalLocation = Get-Location
$environmentNames = @(
    'APP_ENV', 'APP_KEY', 'APP_CONFIG_CACHE', 'APP_PACKAGES_CACHE', 'APP_SERVICES_CACHE', 'APP_ROUTES_CACHE', 'APP_EVENTS_CACHE',
    'DB_CONNECTION', 'DB_DATABASE', 'DB_URL', 'DATABASE_URL', 'DB_SOCKET', 'DB_HOST', 'DB_PORT', 'DB_USERNAME', 'DB_PASSWORD',
    'RESTOFLOW_MYSQL_INTEGRATION', 'CACHE_STORE', 'SESSION_DRIVER', 'QUEUE_CONNECTION', 'MAIL_MAILER'
)
$originalEnvironment = @{}
foreach ($name in $environmentNames) {
    $originalEnvironment[$name] = [Environment]::GetEnvironmentVariable($name, 'Process')
}

$testExitCode = 1
try {
    # Rooted paths work with Laravel's Windows cache-path normalization while
    # keeping generated bootstrap caches outside the repository.
    $rootedTemporaryDirectory = $resolvedTemporaryDirectory.Substring(2)
    $env:APP_ENV = 'testing'
    $keyBytes = New-Object byte[] 32
    $random = [Security.Cryptography.RandomNumberGenerator]::Create()
    try {
        $random.GetBytes($keyBytes)
        $env:APP_KEY = 'base64:' + [Convert]::ToBase64String($keyBytes)
    } finally {
        $random.Dispose()
        [Array]::Clear($keyBytes, 0, $keyBytes.Length)
    }

    # Override URL/socket variables explicitly so Laravel cannot inherit a
    # database target from the shell or a local .env file.
    $env:DB_CONNECTION = 'sqlite'
    $env:DB_DATABASE = ':memory:'
    $env:DB_URL = ''
    $env:DATABASE_URL = ''
    $env:DB_SOCKET = ''
    $env:DB_HOST = '127.0.0.1'
    $env:DB_PORT = '3306'
    $env:DB_USERNAME = 'isolated_test_only'
    $env:DB_PASSWORD = ''
    $env:RESTOFLOW_MYSQL_INTEGRATION = '0'
    $env:CACHE_STORE = 'array'
    $env:SESSION_DRIVER = 'array'
    $env:QUEUE_CONNECTION = 'sync'
    $env:MAIL_MAILER = 'array'
    $env:APP_CONFIG_CACHE = "$rootedTemporaryDirectory\config.php"
    $env:APP_PACKAGES_CACHE = "$rootedTemporaryDirectory\packages.php"
    $env:APP_SERVICES_CACHE = "$rootedTemporaryDirectory\services.php"
    $env:APP_ROUTES_CACHE = "$rootedTemporaryDirectory\routes.php"
    $env:APP_EVENTS_CACHE = "$rootedTemporaryDirectory\events.php"

    $preflightPath = Join-Path $resolvedTemporaryDirectory 'preflight.php'
    $bootstrapPath = Join-Path $resolvedTemporaryDirectory 'phpunit-bootstrap.php'
    $preflight = @'
<?php
if (!extension_loaded('pdo_sqlite') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    fwrite(STDERR, "SQLite PDO is unavailable in this PHP runtime.\n");
    exit(20);
}
require getcwd() . '/vendor/autoload.php';
$app = require getcwd() . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$config = $app->make('config');
if ($config->get('database.default') !== 'sqlite'
    || $config->get('database.connections.sqlite.database') !== ':memory:'
    || $config->get('database.connections.sqlite.url')
    || getenv('DB_URL')
    || getenv('DATABASE_URL')) {
    fwrite(STDERR, "Configured test connection is not isolated SQLite memory; aborting.\n");
    exit(21);
}
$connection = $app->make('db')->connection();
if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
    fwrite(STDERR, "Effective Laravel connection is not SQLite memory; aborting.\n");
    exit(22);
}
foreach ($app->make('db')->getConnections() as $activeConnection) {
    if ($activeConnection->getDatabaseName() === 'restoflow_v3') {
        fwrite(STDERR, "Protected database target detected; aborting.\n");
        exit(23);
    }
}
echo "Verified Laravel test target: SQLite :memory:; MariaDB integration disabled.\n";
'@
    $bootstrap = @'
<?php
require getcwd() . '/vendor/autoload.php';
'@
    Set-Content -LiteralPath $preflightPath -Encoding Ascii -Value $preflight
    Set-Content -LiteralPath $bootstrapPath -Encoding Ascii -Value $bootstrap

    Set-Location -LiteralPath $backendRoot
    & $PhpPath $preflightPath
    if ($LASTEXITCODE -ne 0) {
        throw "Database isolation preflight failed with exit code $LASTEXITCODE; PHPUnit was not started."
    }

    $phpunitArguments = @(
        'vendor/bin/phpunit',
        "--bootstrap=$bootstrapPath",
        '--configuration=phpunit.xml',
        '--do-not-cache-result'
    )
    if (-not [string]::IsNullOrWhiteSpace($Filter)) {
        $phpunitArguments += @('--filter', $Filter)
    }
    & $PhpPath @phpunitArguments
    $testExitCode = $LASTEXITCODE
} finally {
    Set-Location -LiteralPath $originalLocation
    foreach ($name in $environmentNames) {
        [Environment]::SetEnvironmentVariable($name, $originalEnvironment[$name], 'Process')
    }
    if (Test-Path -LiteralPath $resolvedTemporaryDirectory) {
        $cleanupPath = [IO.Path]::GetFullPath((Resolve-Path -LiteralPath $resolvedTemporaryDirectory).Path)
        if ($cleanupPath.StartsWith($temporaryRoot, [StringComparison]::OrdinalIgnoreCase) -and
            $cleanupPath -eq $resolvedTemporaryDirectory) {
            Remove-Item -LiteralPath $cleanupPath -Recurse -Force
        } else {
            Write-Warning 'Temporary test artifacts were left in place because their path no longer matches the generated TEMP directory.'
        }
    }
}

if ($testExitCode -ne 0) {
    exit $testExitCode
}
