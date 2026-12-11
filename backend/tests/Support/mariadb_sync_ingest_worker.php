<?php

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Tests\Support\MariaDbTestPrivilegePolicy;

if (getenv('RESTOFLOW_MYSQL_INTEGRATION') !== '1') {
    fwrite(STDERR, "worker_opt_in_required\n");
    exit(2);
}

$marker = $argv[1] ?? '';
$release = $argv[2] ?? '';
$temporaryRoot = realpath(sys_get_temp_dir());
foreach ([$marker, $release] as $path) {
    if ($temporaryRoot === false || $path === '' || realpath(dirname($path)) !== $temporaryRoot) {
        fwrite(STDERR, "worker_marker_rejected\n");
        exit(3);
    }
}

$workerEnvironment = [
    'APP_ENV' => 'testing',
    'APP_CONFIG_CACHE' => sys_get_temp_dir().DIRECTORY_SEPARATOR.'rf-p08-no-config-'.getmypid().'-'.bin2hex(random_bytes(8)).'.php',
    'DB_CONNECTION' => 'mysql',
    'DB_HOST' => '127.0.0.1',
    'DB_PORT' => '3306',
    'DB_DATABASE' => 'restoflow_v3_integration_test',
    'DB_URL' => '',
    'DATABASE_URL' => '',
    'DB_SOCKET' => '',
];
foreach ($workerEnvironment as $name => $value) {
    putenv($name.'='.$value);
    $_ENV[$name] = $value;
    $_SERVER[$name] = $value;
}

try {
    require dirname(__DIR__, 2).'/vendor/autoload.php';
    $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
    $app->make(ConsoleKernel::class)->bootstrap();
    $mysql = $app->make('config')->get('database.connections.mysql');
    if ($app->make('config')->get('database.default') !== 'mysql'
        || ($mysql['host'] ?? null) !== '127.0.0.1'
        || (string) ($mysql['port'] ?? '') !== '3306'
        || ($mysql['database'] ?? null) !== MariaDbTestPrivilegePolicy::SCHEMA
        || ! empty($mysql['url']) || ! empty($mysql['unix_socket'])
        || empty($mysql['username']) || strtolower((string) $mysql['username']) === 'root'
        || empty(getenv('RF_PACK08_DEVICE_TOKEN'))) {
        fwrite(STDERR, "worker_database_target_rejected\n");
        exit(4);
    }

    $connection = $app->make('db')->connection('mysql');
    $identity = $connection->selectOne(
        'SELECT DATABASE() AS schema_name, @@port AS server_port, USER() AS session_user, CURRENT_USER() AS effective_user'
    );
    $configuredUser = strtolower((string) $mysql['username']);
    $sessionUser = strtolower(explode('@', (string) $identity->session_user, 2)[0]);
    [$effectiveUser, $effectiveHost] = array_pad(explode('@', strtolower((string) $identity->effective_user), 2), 2, '');
    if ($identity->schema_name !== MariaDbTestPrivilegePolicy::SCHEMA || (int) $identity->server_port !== 3306
        || $sessionUser !== $configuredUser || $effectiveUser !== $configuredUser || $effectiveHost !== '127.0.0.1') {
        fwrite(STDERR, "worker_database_identity_rejected\n");
        exit(5);
    }

    $schemaGrantCount = 0;
    foreach ($connection->select('SHOW GRANTS') as $grantRow) {
        $grant = (string) (array_values((array) $grantRow)[0] ?? '');
        if (! MariaDbTestPrivilegePolicy::isAllowed($grant)) {
            fwrite(STDERR, "worker_database_grants_rejected\n");
            exit(6);
        }
        if (MariaDbTestPrivilegePolicy::isSchemaGrant($grant)) {
            $schemaGrantCount++;
        }
    }
    if ($schemaGrantCount === 0) {
        fwrite(STDERR, "worker_database_grants_rejected\n");
        exit(6);
    }

    $event = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    if (! is_array($event)) {
        fwrite(STDERR, "worker_event_rejected\n");
        exit(7);
    }
    file_put_contents($marker, 'ready');
    $deadline = microtime(true) + 15;
    while (! file_exists($release) && microtime(true) < $deadline) {
        usleep(10000);
    }
    if (! file_exists($release)) {
        fwrite(STDERR, "worker_barrier_timeout\n");
        exit(8);
    }

    $request = Request::create('/api/sync/v1/events', 'POST', [], [], [], [
        'HTTP_ACCEPT' => 'application/json',
        'CONTENT_TYPE' => 'application/json',
        'HTTP_AUTHORIZATION' => 'Bearer '.getenv('RF_PACK08_DEVICE_TOKEN'),
    ], json_encode($event, JSON_THROW_ON_ERROR));
    $kernel = $app->make(HttpKernel::class);
    $response = $kernel->handle($request);
    fwrite(STDOUT, json_encode(['status' => $response->getStatusCode()], JSON_THROW_ON_ERROR)."\n");
    $kernel->terminate($request, $response);
} catch (Throwable) {
    fwrite(STDERR, "worker_request_failed\n");
    exit(9);
}
