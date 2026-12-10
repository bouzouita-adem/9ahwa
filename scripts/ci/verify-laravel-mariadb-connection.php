<?php

declare(strict_types=1);

function abortConnectionCheck(string $message): never
{
    fwrite(STDERR, $message.PHP_EOL);
    exit(1);
}

if (getenv('GITHUB_ACTIONS') !== 'true') {
    abortConnectionCheck('Laravel MariaDB preflight is limited to the isolated GitHub Actions job.');
}

$expectedUser = getenv('RF_CI_EXPECTED_DB_USER') ?: '';
if (!in_array($expectedUser, ['rf_ci_migrator', 'rf_ci_runtime'], true)) {
    abortConnectionCheck('Expected CI database account was not set to an approved scoped account.');
}

$repositoryRoot = dirname(__DIR__, 2);
require $repositoryRoot.'/backend/vendor/autoload.php';
$app = require $repositoryRoot.'/backend/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$config = $app->make('config');
$mysql = $config->get('database.connections.mysql', []);
if ($app->configurationIsCached()
    || $config->get('database.default') !== 'mysql'
    || ($mysql['host'] ?? null) !== '127.0.0.1'
    || (string) ($mysql['port'] ?? '') !== '3306'
    || ($mysql['database'] ?? null) !== 'restoflow_v3_integration_test'
    || ($mysql['username'] ?? null) !== $expectedUser
    || (string) ($mysql['url'] ?? '') !== ''
    || (string) ($mysql['unix_socket'] ?? '') !== ''
    || (string) getenv('DB_URL') !== ''
    || (string) getenv('DATABASE_URL') !== ''
    || (string) getenv('DB_SOCKET') !== '') {
    abortConnectionCheck('Laravel configuration is cached or differs from the approved CI database target.');
}

try {
    $connection = Illuminate\Support\Facades\DB::connection('mysql');
    $identity = $connection->selectOne(
        'SELECT DATABASE() AS schema_name, @@port AS server_port, CURRENT_USER() AS effective_user, VERSION() AS server_version'
    );
    [$account, $accountHost] = array_pad(explode('@', (string) $identity->effective_user, 2), 2, '');
    if ($connection->getDriverName() !== 'mysql'
        || $connection->getDatabaseName() !== 'restoflow_v3_integration_test'
        || $identity->schema_name !== 'restoflow_v3_integration_test'
        || (int) $identity->server_port !== 3306
        || $account !== $expectedUser
        || $accountHost !== '127.0.0.1'
        || !str_starts_with((string) $identity->server_version, '11.4.10-MariaDB')) {
        abortConnectionCheck('Laravel effective MySQL account or server identity did not match the isolated CI target.');
    }

    echo "Laravel MySQL connection verified for the scoped {$expectedUser} account on the disposable schema.".PHP_EOL;
} catch (Throwable) {
    abortConnectionCheck('Laravel could not verify the isolated MariaDB identity; no database write should run.');
}
