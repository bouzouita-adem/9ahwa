<?php

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

$marker = $argv[1] ?? '';
$temporaryRoot = realpath(sys_get_temp_dir());
$markerDirectory = $marker === '' ? false : realpath(dirname($marker));
$token = getenv('RF_P06B_TOKEN') ?: '';
$productId = filter_var(getenv('RF_P06B_PRODUCT_ID'), FILTER_VALIDATE_INT);
$restaurantId = filter_var(getenv('RF_P06B_RESTAURANT_ID'), FILTER_VALIDATE_INT);
$requestId = getenv('RF_P06B_REQUEST_ID') ?: '';
if (!$temporaryRoot || $markerDirectory !== $temporaryRoot || $token === '' || !$productId || !$restaurantId
    || !preg_match('/^[0-9a-f-]{36}$/i', $requestId)) {
    fwrite(STDERR, "worker_input_invalid\n");
    exit(2);
}

// Pin the child process to the approved disposable schema before Laravel boots.
$workerEnvironment = [
    'APP_CONFIG_CACHE' => sys_get_temp_dir().DIRECTORY_SEPARATOR.'rf-p06b-no-config-'.getmypid().'-'.bin2hex(random_bytes(8)).'.php',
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
    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();
    $mysql = $app->make('config')->get('database.connections.mysql');
    if ($app->make('config')->get('database.default') !== 'mysql'
        || ($mysql['host'] ?? null) !== '127.0.0.1'
        || (string) ($mysql['port'] ?? '') !== '3306'
        || ($mysql['database'] ?? null) !== 'restoflow_v3_integration_test'
        || !empty($mysql['url']) || !empty($mysql['unix_socket'])
        || getenv('DB_URL') || getenv('DATABASE_URL') || getenv('DB_SOCKET')) {
        fwrite(STDERR, "worker_database_target_rejected\n");
        exit(3);
    }
    $identity = DB::connection('mysql')->selectOne(
        'SELECT DATABASE() AS schema_name, @@port AS server_port, CURRENT_USER() AS effective_user'
    );
    $configuredUser = strtolower((string) ($mysql['username'] ?? ''));
    $effectiveUser = strtolower(explode('@', (string) $identity->effective_user, 2)[0]);
    if ($identity->schema_name !== 'restoflow_v3_integration_test' || (int) $identity->server_port !== 3306
        || $configuredUser === '' || $configuredUser === 'root' || $effectiveUser !== $configuredUser) {
        fwrite(STDERR, "worker_database_identity_rejected\n");
        exit(4);
    }

    file_put_contents($marker, 'request-ready');
    $payload = json_encode([
        'request_id' => $requestId,
        'items' => [['product_id' => $productId, 'quantity' => 2, 'option_ids' => []]],
    ], JSON_THROW_ON_ERROR);
    $request = Request::create('/api/business/takeaway/orders', 'POST', [], [], [], [
        'HTTP_ACCEPT' => 'application/json',
        'CONTENT_TYPE' => 'application/json',
        'HTTP_AUTHORIZATION' => 'Bearer '.$token,
    ], $payload);
    $response = $kernel->handle($request);
    $body = json_decode($response->getContent(), true);
    fwrite(STDOUT, json_encode(['status' => $response->getStatusCode(), 'body' => $body], JSON_THROW_ON_ERROR)."\n");
    $kernel->terminate($request, $response);
} catch (Throwable) {
    fwrite(STDERR, "worker_request_failed\n");
    exit(5);
}
