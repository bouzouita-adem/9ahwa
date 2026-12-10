<?php

declare(strict_types=1);

const TEST_SCHEMA = 'restoflow_v3_integration_test';
const TEST_HOST = '127.0.0.1';
const TEST_PORT = 3306;

function stopSafely(string $message): never
{
    fwrite(STDERR, $message.PHP_EOL);
    exit(1);
}

function verifyScopedAccount(PDO $pdo, string $username, array $expectedPrivileges): void
{
    $account = "'{$username}'@'127.0.0.1'";
    $grants = $pdo->query("SHOW GRANTS FOR {$account}")->fetchAll(PDO::FETCH_COLUMN);
    $schemaGrants = 0;

    foreach ($grants as $grant) {
        $normalized = preg_replace('/\\s+/', ' ', trim((string) $grant)) ?? '';
        if (stripos($normalized, 'GRANT OPTION') !== false) {
            stopSafely('CI account grant verification failed; no grant details were emitted.');
        }
        if (preg_match('/^GRANT USAGE ON \\*\\.\\*/i', $normalized) === 1) {
            continue;
        }
        if (!preg_match(
            '/^GRANT\\s+(.+?)\\s+ON\\s+`?restoflow_v3_integration_test`?\\.\\*/i',
            $normalized,
            $matches
        )) {
            stopSafely('CI account grant verification failed; no grant details were emitted.');
        }

        $actualPrivileges = array_map('trim', explode(',', strtoupper($matches[1])));
        sort($actualPrivileges);
        $expected = array_map('strtoupper', $expectedPrivileges);
        sort($expected);
        if ($actualPrivileges !== $expected) {
            stopSafely('CI account did not receive the exact approved schema-level privileges.');
        }
        $schemaGrants++;
    }

    if ($schemaGrants !== 1) {
        stopSafely('CI account schema scope could not be verified; no grant details were emitted.');
    }
}

if (getenv('GITHUB_ACTIONS') !== 'true') {
    stopSafely('MariaDB account provisioning is limited to the isolated GitHub Actions job.');
}

$rootPassword = getenv('RF_CI_ROOT_PASSWORD') ?: '';
$migrationPassword = getenv('RF_CI_MIGRATOR_PASSWORD') ?: '';
$runtimePassword = getenv('RF_CI_RUNTIME_PASSWORD') ?: '';
foreach ([$rootPassword, $migrationPassword, $runtimePassword] as $password) {
    if (preg_match('/^[a-f0-9]{64}$/', $password) !== 1) {
        stopSafely('Ephemeral CI credentials are missing or malformed; no account was created.');
    }
}

try {
    $pdo = new PDO(
        'mysql:host='.TEST_HOST.';port='.TEST_PORT.';dbname='.TEST_SCHEMA.';charset=utf8mb4',
        'root',
        $rootPassword,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]
    );
    $identity = $pdo->query(
        'SELECT DATABASE() AS schema_name, @@port AS server_port, CURRENT_USER() AS effective_user, VERSION() AS server_version'
    )->fetch(PDO::FETCH_ASSOC);
    if (($identity['schema_name'] ?? null) !== TEST_SCHEMA
        || (int) ($identity['server_port'] ?? 0) !== TEST_PORT
        || strtolower((string) ($identity['effective_user'] ?? '')) !== 'root@127.0.0.1'
        || !str_contains(strtolower((string) ($identity['server_version'] ?? '')), 'mariadb')
        || !str_starts_with((string) ($identity['server_version'] ?? ''), '11.4.10')) {
        stopSafely('MariaDB CI target identity did not match the disposable 11.4.10 test instance.');
    }

    if ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) !== []) {
        stopSafely('Disposable CI schema was not empty before provisioning; migrations were not run.');
    }

    $accounts = [
        'rf_ci_migrator' => [
            $migrationPassword,
            ['CREATE', 'ALTER', 'INDEX', 'REFERENCES', 'SELECT', 'INSERT', 'UPDATE', 'DELETE'],
        ],
        'rf_ci_runtime' => [
            $runtimePassword,
            ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRIGGER'],
        ],
    ];

    foreach ($accounts as $username => [$password, $privileges]) {
        $account = "'{$username}'@'127.0.0.1'";
        $pdo->exec("CREATE USER {$account} IDENTIFIED BY ".$pdo->quote($password));
        $pdo->exec('GRANT '.implode(', ', $privileges).' ON `'.TEST_SCHEMA."`.* TO {$account}");
        verifyScopedAccount($pdo, $username, $privileges);
    }

    $githubEnv = getenv('GITHUB_ENV');
    if (is_string($githubEnv) && $githubEnv !== '') {
        file_put_contents($githubEnv, "RF_CI_ROOT_PASSWORD=\n", FILE_APPEND | LOCK_EX);
    }
    echo "MariaDB 11.4.10 target, empty isolated schema, and scoped test accounts verified.".PHP_EOL;
} catch (Throwable) {
    stopSafely('MariaDB CI preflight/provisioning failed; database details and credentials were suppressed.');
}
