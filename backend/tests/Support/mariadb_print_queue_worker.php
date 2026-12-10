<?php

use App\Support\PrintQueueProcessor;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\MariaDbTestPrivilegePolicy;

if (getenv('RESTOFLOW_MYSQL_INTEGRATION') !== '1') {
    fwrite(STDERR, "worker_opt_in_required\n");
    exit(2);
}

$marker = $argv[1] ?? '';
$temporaryRoot = realpath(sys_get_temp_dir());
$markerDirectory = $marker === '' ? false : realpath(dirname($marker));
if (!$temporaryRoot || $markerDirectory !== $temporaryRoot) {
    fwrite(STDERR, "worker_marker_rejected\n");
    exit(3);
}

// Fix the process-local target before bootstrapping Laravel or opening a DB connection.
$workerEnvironment = [
    'APP_CONFIG_CACHE' => sys_get_temp_dir().DIRECTORY_SEPARATOR.'rf-p07-no-config-'.getmypid().'-'.bin2hex(random_bytes(8)).'.php',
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
    $app->make(Kernel::class)->bootstrap();
    $mysql = $app->make('config')->get('database.connections.mysql');
    if ($app->make('config')->get('database.default') !== 'mysql'
        || ($mysql['host'] ?? null) !== '127.0.0.1'
        || (string) ($mysql['port'] ?? '') !== '3306'
        || ($mysql['database'] ?? null) !== 'restoflow_v3_integration_test'
        || !empty($mysql['url']) || !empty($mysql['unix_socket'])) {
        fwrite(STDERR, "worker_database_target_rejected\n");
        exit(4);
    }
    $configuredUser = strtolower((string) ($mysql['username'] ?? ''));
    if ($configuredUser === '' || $configuredUser === 'root'
        || getenv('DB_URL') || getenv('DATABASE_URL') || getenv('DB_SOCKET')) {
        fwrite(STDERR, "worker_database_identity_rejected\n");
        exit(5);
    }
    $identity = DB::connection('mysql')->selectOne(
        'SELECT DATABASE() AS schema_name, @@port AS server_port, USER() AS session_user, CURRENT_USER() AS effective_user'
    );
    $sessionUser = strtolower(explode('@', (string) $identity->session_user, 2)[0]);
    $effectiveUser = strtolower(explode('@', (string) $identity->effective_user, 2)[0]);
    if ($identity->schema_name !== 'restoflow_v3_integration_test' || (int) $identity->server_port !== 3306
        || $sessionUser !== $configuredUser || $effectiveUser !== $configuredUser) {
        fwrite(STDERR, "worker_database_identity_rejected\n");
        exit(6);
    }

    $schemaGrantCount = 0;
    foreach (DB::connection('mysql')->select('SHOW GRANTS') as $grantRow) {
        $grant = (string) (array_values((array) $grantRow)[0] ?? '');
        if (!MariaDbTestPrivilegePolicy::isAllowed($grant)) {
            fwrite(STDERR, "worker_database_grants_rejected\n");
            exit(6);
        }
        if (MariaDbTestPrivilegePolicy::isSchemaGrant($grant)) $schemaGrantCount++;
    }
    if ($schemaGrantCount === 0) {
        fwrite(STDERR, "worker_database_grants_rejected\n");
        exit(6);
    }

    file_put_contents($marker, 'worker-ready');
    $result = app(PrintQueueProcessor::class)->processPending(1);
    fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR)."\n");
} catch (Throwable) {
    fwrite(STDERR, "worker_processing_failed\n");
    exit(7);
}
