<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Symfony\Component\Process\Process;

$backend = dirname(__DIR__, 2);
require $backend.DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR.'autoload.php';

if (($argv[1] ?? null) === 'fixture') {
    initializeFixture($backend, (string) ($argv[2] ?? ''));
    exit(0);
}

$tempTag = null;
$cloudServer = null;
$branchServer = null;
$failure = 0;
$successMessage = null;
$cloudPort = null;
$branchPort = null;
$cloudServerLog = null;
$branchServerLog = null;

try {
    $tempRoot = sys_get_temp_dir();
    $tempTag = 'restoflow-pack08-'.bin2hex(random_bytes(8));
    $cloudDb = $tempRoot.DIRECTORY_SEPARATOR.$tempTag.'-cloud.sqlite';
    $branchDb = $tempRoot.DIRECTORY_SEPARATOR.$tempTag.'-branch.sqlite';
    touch($cloudDb);
    touch($branchDb);
    $cloudPort = freeLoopbackPort();
    $branchPort = freeLoopbackPort();
    while ($branchPort === $cloudPort) {
        $branchPort = freeLoopbackPort();
    }
    $ownerPassword = bin2hex(random_bytes(24));
    $groupOwnerPassword = bin2hex(random_bytes(24));
    $cloudAppKey = 'base64:'.base64_encode(random_bytes(32));
    $branchAppKey = 'base64:'.base64_encode(random_bytes(32));
    if (hash_equals($cloudAppKey, $branchAppKey)) {
        throw new RuntimeException('Synthetic installation keys unexpectedly matched.');
    }
    $restaurantUuid = uuid();
    $branchUuid = uuid();
    $productOneUuid = uuid();
    $productTwoUuid = uuid();

    $cloudEnv = installationEnvironment($tempRoot, 'cloud', $cloudDb, $cloudAppKey,
        $ownerPassword, $groupOwnerPassword, $restaurantUuid, $branchUuid, $productOneUuid,
        $productTwoUuid, $cloudPort);
    $branchEnv = installationEnvironment($tempRoot, 'branch', $branchDb, $branchAppKey,
        $ownerPassword, $groupOwnerPassword, $restaurantUuid, $branchUuid, $productOneUuid,
        $productTwoUuid, $branchPort);

    runFixture($backend, $cloudEnv, 'cloud');
    runFixture($backend, $branchEnv, 'branch');
    $cloudSeed = readFixture($cloudDb, $cloudEnv);
    $branchSeed = readFixture($branchDb, $branchEnv);

    $cloudServerLog = $cloudDb.'.server.log';
    $branchServerLog = $branchDb.'.server.log';
    $cloudServer = startServer($backend, $cloudPort, $cloudEnv, $cloudServerLog);
    $branchServer = startServer($backend, $branchPort, $branchEnv, $branchServerLog);
    $cloudHttp = new Client(['http_errors' => false, 'timeout' => 12, 'connect_timeout' => 2, 'proxy' => '']);
    $branchHttp = new Client(['http_errors' => false, 'timeout' => 12, 'connect_timeout' => 2, 'proxy' => '']);
    awaitHealth($cloudHttp, $cloudPort, $cloudServer);
    awaitHealth($branchHttp, $branchPort, $branchServer);

    $cloudLogin = jsonRequest($cloudHttp, 'POST', localUrl($cloudPort).'/api/login/admin', [
        'email' => 'owner@pack08-cloud.test', 'password' => $groupOwnerPassword,
    ], 200);
    $branchLogin = jsonRequest($branchHttp, 'POST', localUrl($branchPort).'/api/login/business', [
        'email' => 'owner@pack08-branch.test', 'password' => $ownerPassword,
    ], 200);
    $cloudAuth = ['Authorization' => 'Bearer '.$cloudLogin['token']];
    $branchAuth = ['Authorization' => 'Bearer '.$branchLogin['token']];

    $foreignAttempt = rawJsonRequest($cloudHttp, 'POST', localUrl($cloudPort)
        .'/api/group-owner/groups/'.$cloudSeed['group_id'].'/sync/enrollments', [
            'branch_id' => $cloudSeed['foreign_branch_id'], 'current_password' => $groupOwnerPassword,
        ], $cloudAuth);
    requireStatus($foreignAttempt['status'], 404, 'Cross-group enrollment must be denied.');

    $enrollment = jsonRequest($cloudHttp, 'POST', localUrl($cloudPort)
        .'/api/group-owner/groups/'.$cloudSeed['group_id'].'/sync/enrollments', [
            'branch_id' => $cloudSeed['branch_id'], 'current_password' => $groupOwnerPassword,
        ], 201, $cloudAuth);
    $enrollmentCode = $enrollment['code'];

    $branchProductTwoPath = '/api/business/branches/'.$branchSeed['branch_id'].'/products/'
        .$branchSeed['product_two_id'].'/override';
    $branchLocalChange = [
        'name_override' => null, 'description_override' => null,
        'price_override_millimes' => 5200, 'available_override' => true,
    ];
    jsonRequest($branchHttp, 'PUT', localUrl($branchPort).$branchProductTwoPath, $branchLocalChange,
        204, $branchAuth, ['Idempotency-Key' => uuid()]);

    jsonRequest($branchHttp, 'POST', localUrl($branchPort).'/api/business/sync/branches/'
        .$branchSeed['branch_id'].'/enroll', [
            'current_password' => $ownerPassword,
            'cloud_url' => localUrl($cloudPort), 'code' => $enrollmentCode,
        ], 201, $branchAuth);

    $financialDrawer = jsonRequest($branchHttp, 'POST', localUrl($branchPort).'/api/business/cash/drawers', [
        'name' => 'Synthetic branch cash', 'branch_id' => $branchSeed['branch_id'],
        'current_password' => $ownerPassword,
    ], 201, $branchAuth);
    jsonRequest($branchHttp, 'POST', localUrl($branchPort).'/api/business/operations/tables/'
        .$branchSeed['financial_table_id'].'/payments', [
            'request_id' => uuid(), 'amount_millimes' => 2300,
            'method' => 'cash', 'cash_drawer_id' => $financialDrawer['id'],
        ], 200, $branchAuth);

    $firstDispatch = runArtisan($backend, $branchEnv, [
        'pack08:sync-dispatch', $branchUuid,
    ]);
    if (! str_contains($firstDispatch, '1 sent, 1 acknowledged')) {
        throw new RuntimeException('Branch outbox delivery was not acknowledged by the cloud installation.');
    }
    if (! str_contains($firstDispatch, 'Financial sync: 1 sent, 1 acknowledged, 0 scheduled for retry, 0 blocked')) {
        throw new RuntimeException('The cross-installation financial event was not durably acknowledged.');
    }
    assertSqliteValue($cloudDb,
        'SELECT count(*) FROM sync_financial_event_ledger WHERE branch_id = ? AND financial_type = ?',
        [$cloudSeed['branch_id'], 'payment_recorded'], 1,
        'Cloud did not durably receive the branch payment event.');
    assertSqliteValue($cloudDb,
        'SELECT count(*) FROM table_payments WHERE restaurant_id = ?',
        [$cloudSeed['restaurant_id']], 0,
        'Cloud financial replication created a second operational payment.');
    assertSqliteValue($branchDb,
        "SELECT status FROM sync_financial_outbox_events WHERE branch_sequence = 1",
        [], 'acknowledged', 'Branch did not persist the financial receipt acknowledgement.');
    assertSqliteValue($cloudDb,
        'SELECT reported_sequence FROM sync_financial_branch_watermarks WHERE branch_id = ?',
        [$cloudSeed['branch_id']], 1, 'Cloud did not record the branch financial sequence watermark.');
    assertSqliteValue($branchDb,
        'SELECT watermark_acknowledged_sequence FROM sync_financial_sequences WHERE branch_id = ?',
        [$branchSeed['branch_id']], 1, 'Branch did not persist the cloud watermark acknowledgement.');
    $financialReconciliation = getJsonRequest($cloudHttp, localUrl($cloudPort)
        .'/api/group-owner/groups/'.$cloudSeed['group_id'].'/branches/'.$cloudSeed['branch_id']
        .'/financial-reconciliation', 200, $cloudAuth);
    if (($financialReconciliation['payments']['total_millimes'] ?? null) !== 2300
        || ($financialReconciliation['reported_sequence_high_watermark'] ?? null) !== 1
        || ($financialReconciliation['missing_event_count'] ?? null) !== 0
        || ($financialReconciliation['reconciliation_status'] ?? null) !== 'in_sync') {
        throw new RuntimeException('Cloud financial reconciliation did not decrypt and reconcile the acknowledged event.');
    }
    assertSqliteValue($cloudDb,
        'SELECT price_override_millimes FROM branch_product_overrides WHERE branch_id = ? AND product_id = ?',
        [$cloudSeed['branch_id'], $cloudSeed['product_two_id']], 5200,
        'Cloud did not apply the branch-authored price event.');

    $branchSecondChange = $branchLocalChange;
    $branchSecondChange['price_override_millimes'] = 5400;
    jsonRequest($branchHttp, 'PUT', localUrl($branchPort).$branchProductTwoPath, $branchSecondChange,
        204, $branchAuth, ['Idempotency-Key' => uuid()]);

    $priceOnePath = '/api/group-owner/groups/'.$cloudSeed['group_id'].'/branches/'
        .$cloudSeed['branch_id'].'/products/'.$productOneUuid.'/price';
    $priceTwoPath = '/api/group-owner/groups/'.$cloudSeed['group_id'].'/branches/'
        .$cloudSeed['branch_id'].'/products/'.$productTwoUuid.'/price';
    jsonRequest($cloudHttp, 'PUT', localUrl($cloudPort).$priceOnePath, [
        'current_password' => $groupOwnerPassword, 'expected_version' => 0,
        'price_override_millimes' => 7400, 'idempotency_key' => uuid(),
    ], 201, $cloudAuth);
    jsonRequest($cloudHttp, 'PUT', localUrl($cloudPort).$priceTwoPath, [
        'current_password' => $groupOwnerPassword, 'expected_version' => 1,
        'price_override_millimes' => 5600, 'idempotency_key' => uuid(),
    ], 201, $cloudAuth);

    $pullOutput = runArtisan($backend, $branchEnv, [
        'pack08:sync-pull', $branchUuid, '--local-url='.localUrl($branchPort),
    ]);
    if (! str_contains($pullOutput, '2 fetched, 1 applied, 2 acknowledged, 0 scheduled for retry')) {
        throw new RuntimeException('Cloud-to-branch event application or durable acknowledgement did not match expected results.');
    }
    assertSqliteValue($branchDb,
        'SELECT price_override_millimes FROM branch_product_overrides WHERE branch_id = ? AND product_id = ?',
        [$branchSeed['branch_id'], $branchSeed['product_one_id']], 7400,
        'Non-conflicting cloud price was not applied at the branch.');
    assertSqliteValue($branchDb,
        'SELECT price_override_millimes FROM branch_product_overrides WHERE branch_id = ? AND product_id = ?',
        [$branchSeed['branch_id'], $branchSeed['product_two_id']], 5400,
        'A conflicting cloud price overwrote the current branch price.');
    assertSqliteValue($branchDb,
        "SELECT status FROM sync_inbox_events WHERE authority_scope = 'group_owner' AND aggregate_uuid = ?",
        [$productTwoUuid], 'conflict', 'The concurrent price conflict was not durably recorded.');
    assertSqliteValue($branchDb,
        "SELECT requires_review FROM sync_inbox_heads WHERE aggregate_uuid = ?",
        [$productTwoUuid], 1, 'The conflict did not hold the aggregate for authorized review.');
    assertSqliteValue($cloudDb,
        "SELECT count(*) FROM sync_outbox_events WHERE authority_scope = 'group_owner' AND status = 'acknowledged'",
        [], 2, 'Cloud did not persist both pull acknowledgements.');
    assertSqliteValue($branchDb,
        "SELECT status FROM sync_outbox_events WHERE authority_scope = 'branch' ORDER BY id LIMIT 1",
        [], 'acknowledged', 'The branch-origin event was not durably acknowledged.');

    jsonRequest($branchHttp, 'POST', localUrl($branchPort).'/api/business/sync/branches/'
        .$branchSeed['branch_id'].'/rotate-key', ['current_password' => $ownerPassword],
        200, $branchAuth);
    assertSqliteValue($branchDb,
        "SELECT count(*) FROM sync_control_outbox_events WHERE event_type = 'key_ring.updated' AND status = 'pending'",
        [], 1, 'Branch key rotation did not create a durable encrypted distribution event.');
    $keyRingDispatch = runArtisan($backend, $branchEnv, ['pack08:sync-dispatch', $branchUuid]);
    assertSqliteValue($cloudDb,
        'SELECT key_version FROM sync_branch_keys WHERE branch_id = ? AND active = 1',
        [$cloudSeed['branch_id']], 2, 'Cloud did not activate the new branch key version.');
    assertSqliteValue($branchDb,
        "SELECT status FROM sync_control_outbox_events WHERE event_type = 'key_ring.updated' ORDER BY id DESC LIMIT 1",
        [], 'acknowledged', 'Branch did not persist the key rotation acknowledgement.');

    $branchProductOnePath = '/api/business/branches/'.$branchSeed['branch_id'].'/products/'
        .$branchSeed['product_one_id'].'/override';
    jsonRequest($branchHttp, 'PUT', localUrl($branchPort).$branchProductOnePath, [
        'name_override' => null, 'description_override' => null,
        'price_override_millimes' => 7600, 'available_override' => true,
    ], 204, $branchAuth, ['Idempotency-Key' => uuid()]);
    $newKeyEventDispatch = runArtisan($backend, $branchEnv, ['pack08:sync-dispatch', $branchUuid]);
    if (! str_contains($newKeyEventDispatch, '1 sent, 1 acknowledged, 0 scheduled for retry')) {
        throw new RuntimeException('A branch event encrypted with the rotated key was not accepted.');
    }
    assertSqliteValue($cloudDb,
        'SELECT price_override_millimes FROM branch_product_overrides WHERE branch_id = ? AND product_id = ?',
        [$cloudSeed['branch_id'], $cloudSeed['product_one_id']], 7600,
        'Cloud could not decrypt and apply a branch event encrypted with the rotated key.');

    $installationUuid = (string) readOnlySqlite($branchDb, [])->query(
        'SELECT installation_uuid FROM sync_devices WHERE branch_id = '.(int) $branchSeed['branch_id']
        .' AND status = "active" LIMIT 1')->fetchColumn();
    if (! Illuminate\Support\Str::isUuid($installationUuid)) {
        throw new RuntimeException('The synthetic branch installation identity is missing.');
    }
    $revoke = rawJsonRequest($branchHttp, 'POST', localUrl($branchPort)
        .'/api/business/sync/devices/'.$installationUuid.'/revoke', [
            'current_password' => $ownerPassword,
        ], $branchAuth);
    requireStatus($revoke['status'], 204, 'Owner could not revoke the enrolled installation.');
    $revokeDispatch = runArtisan($backend, $branchEnv, ['pack08:sync-dispatch', $branchUuid]);
    if (! str_contains($revokeDispatch, 'Installation revocation is complete')) {
        throw new RuntimeException('Remote installation revocation was not durably acknowledged.');
    }
    assertSqliteValue($cloudDb,
        "SELECT status FROM sync_devices WHERE branch_id = ? AND installation_uuid = ?",
        [$cloudSeed['branch_id'], $installationUuid], 'revoked',
        'Cloud did not revoke the old branch installation credential.');

    $successMessage = "PASS: two independent SQLite installations synchronized and reconciled an encrypted cash payment and branch/cloud price events; "
        ."the cloud stored only an append-only financial receipt, the conflicting price stayed local for approval, "
        .'rotated keys were acknowledged, and the old installation was revoked.' . "\n";
} catch (Throwable $exception) {
    fwrite(STDERR, "FAIL: isolated cross-install synchronization verification did not complete. "
        ."No protected database was targeted.\n");
    $sensitiveValues = [$ownerPassword ?? '', $groupOwnerPassword ?? '', $cloudAppKey ?? '',
        $branchAppKey ?? '', $enrollmentCode ?? '', $cloudLogin['token'] ?? '', $branchLogin['token'] ?? ''];
    $diagnostic = str_replace(array_filter($sensitiveValues), '[redacted]', $exception->getMessage());
    fwrite(STDERR, get_class($exception).': '.$diagnostic."\n");
    foreach ([$cloudServerLog, $branchServerLog] as $serverLog) {
        if (is_string($serverLog) && is_file($serverLog)) {
            $log = file_get_contents($serverLog);
            if (is_string($log) && preg_match_all('/^.*(?:PHP (?:Warning|Fatal error|Parse error)|Failed to listen|Unable to connect).*$/mi', $log, $matches) > 0) {
                foreach (array_slice($matches[0], 0, 3) as $line) {
                    fwrite(STDERR, 'Server diagnostic: '.substr(str_replace(array_filter($sensitiveValues), '[redacted]', trim($line)), 0, 500)."\n");
                }
            }
        }
    }
    $failure = 1;
} finally {
    $serversStopped = true;
    foreach ([[$branchServer, $branchPort], [$cloudServer, $cloudPort]] as [$server, $port]) {
        if (is_resource($server) && is_int($port)) {
            stopExactLocalServer($server, $port);
        }
    }
    foreach ([$cloudPort, $branchPort] as $port) {
        if (! is_int($port)) {
            continue;
        }
        for ($attempt = 0; $attempt < 20; $attempt++) {
            if (! loopbackPortListening($port)) {
                break;
            }
            usleep(100000);
        }
        if (loopbackPortListening($port)) {
            $serversStopped = false;
        }
    }
    if (! $serversStopped) {
        fwrite(STDERR, "FAIL: a test-owned local server did not stop cleanly; temporary SQLite files were preserved.\n");
        $failure = 1;
    } elseif (is_string($tempTag) && preg_match('/^restoflow-pack08-[a-f0-9]{16}$/', $tempTag) === 1) {
        foreach (['cloud.sqlite', 'branch.sqlite', 'cloud.sqlite-wal', 'cloud.sqlite-shm', 'cloud.sqlite-journal',
            'branch.sqlite-wal', 'branch.sqlite-shm', 'branch.sqlite-journal', 'cloud-config.php', 'branch-config.php',
            'cloud.sqlite.server.log', 'branch.sqlite.server.log'] as $suffix) {
            $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.$tempTag.'-'.$suffix;
            if (is_file($path) && realpath(dirname($path)) === realpath(sys_get_temp_dir())
                && str_starts_with(basename($path), $tempTag.'-')) {
                unlink($path);
            }
        }
    }
}
if ($failure === 0 && is_string($successMessage)) {
    fwrite(STDOUT, $successMessage);
}
exit($failure);

function initializeFixture(string $backend, string $mode): void
{
    $expectedPath = getenv('RESTOFLOW_PACK08_TEST_DB') ?: '';
    $actualConnection = getenv('DB_CONNECTION') ?: '';
    $actualDatabase = getenv('DB_DATABASE') ?: '';
    $modeFromEnv = getenv('RESTOFLOW_PACK08_FIXTURE_MODE') ?: '';
    $tempRoot = realpath(sys_get_temp_dir());
    $normalized = static fn (string $path): string => strtolower(str_replace('\\', '/', $path));
    $actualPath = realpath($actualDatabase);
    if (! in_array($mode, ['cloud', 'branch'], true) || $mode !== $modeFromEnv
        || $actualConnection !== 'sqlite' || $expectedPath === '' || $actualPath === false
        || $normalized($actualPath) !== $normalized($expectedPath)
        || realpath(dirname($actualPath)) !== $tempRoot
        || preg_match('/^restoflow-pack08-[a-f0-9]{16}-(cloud|branch)\.sqlite$/i', basename($actualPath)) !== 1
        || str_contains(strtolower($actualPath), 'restoflow_v3')) {
        throw new RuntimeException('The exact disposable SQLite target could not be verified.');
    }

    $app = require $backend.DIRECTORY_SEPARATOR.'bootstrap'.DIRECTORY_SEPARATOR.'app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    if (config('database.default') !== 'sqlite'
        || strtolower(str_replace('\\', '/', (string) config('database.connections.sqlite.database')))
            !== strtolower(str_replace('\\', '/', $expectedPath))
        || (string) config('database.connections.sqlite.url') !== '') {
        throw new RuntimeException('Laravel database configuration did not match the isolated SQLite target.');
    }
    if (DB::connection()->getDriverName() !== 'sqlite'
        || strtolower(str_replace('\\', '/', (string) DB::connection()->getDatabaseName()))
            !== strtolower(str_replace('\\', '/', $expectedPath))) {
        throw new RuntimeException('Laravel database identity failed the isolated target check.');
    }

    $output = new Symfony\Component\Console\Output\BufferedOutput;
    if (Illuminate\Support\Facades\Artisan::call('migrate', [
        '--database' => 'sqlite', '--force' => true,
    ], $output) !== 0) {
        throw new RuntimeException('Isolated SQLite migrations failed.');
    }

    $restaurantUuid = requiredEnv('RESTOFLOW_PACK08_RESTAURANT_UUID');
    $branchUuid = requiredEnv('RESTOFLOW_PACK08_BRANCH_UUID');
    $productOneUuid = requiredEnv('RESTOFLOW_PACK08_PRODUCT_ONE_UUID');
    $productTwoUuid = requiredEnv('RESTOFLOW_PACK08_PRODUCT_TWO_UUID');
    $now = now();
    $groupId = null;
    $superAdminId = null;
    if ($mode === 'cloud') {
        $groupId = DB::table('restaurant_groups')->insertGetId([
            'slug' => 'pack08-sync-group', 'name' => 'Synthetic Sync Group',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $superAdminId = DB::table('users')->insertGetId([
            'name' => 'Synthetic Platform Admin', 'email' => 'admin@pack08-cloud.test',
            'password' => Hash::make(bin2hex(random_bytes(24))), 'role' => 'super_admin',
            'restaurant_id' => null, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
    $restaurantId = DB::table('restaurants')->insertGetId([
        'name' => 'Synthetic Sync Café', 'slug' => 'pack08-sync-cafe', 'color' => '#176b58',
        'active' => true, 'auto_accept' => false, 'group_id' => $groupId,
        'sync_uuid' => $restaurantUuid, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $categoryId = DB::table('menu_categories')->insertGetId([
        'restaurant_id' => $restaurantId, 'name' => 'Synthetic Menu',
    ]);
    $productIds = [];
    foreach ([
        [$productOneUuid, 'Synthetic Item One', 3000],
        [$productTwoUuid, 'Synthetic Item Two', 4000],
    ] as [$productUuid, $name, $price]) {
        $productIds[] = DB::table('menu_products')->insertGetId([
            'restaurant_id' => $restaurantId, 'category_id' => $categoryId, 'name' => $name,
            'description' => null, 'price_millimes' => $price, 'available' => true,
            'station' => 'kitchen', 'sync_uuid' => $productUuid, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
    $ownerPassword = requiredEnv('RESTOFLOW_PACK08_OWNER_PASSWORD');
    $ownerId = DB::table('users')->insertGetId([
        'name' => 'Synthetic Branch Owner', 'email' => 'owner@pack08-branch.test',
        'password' => Hash::make($ownerPassword), 'role' => 'owner', 'restaurant_id' => $restaurantId,
        'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $branchId = DB::table('restaurant_branches')->insertGetId([
        'restaurant_id' => $restaurantId, 'name' => 'Synthetic Main Branch', 'active' => true,
        'sync_uuid' => $branchUuid, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $financialTableId = null;
    if ($mode === 'branch') {
        $visitId = uuid();
        $financialTableId = DB::table('dining_tables')->insertGetId([
            'restaurant_id' => $restaurantId, 'branch_id' => $branchId, 'name' => 'Financial sync table',
            'qr_token' => bin2hex(random_bytes(24)), 'visit_id' => $visitId,
            'pin_hash' => Hash::make('Synthetic-visit-pin-82'), 'visit_expires_at' => now()->addHours(4),
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('restaurant_orders')->insert([
            'restaurant_id' => $restaurantId, 'branch_id' => $branchId, 'table_id' => $financialTableId,
            'visit_id' => $visitId, 'request_id' => uuid(), 'status' => 'served',
            'total_millimes' => 2300, 'tracking_hash' => hash('sha256', random_bytes(32)),
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }
    $foreignBranchId = null;
    if ($mode === 'cloud') {
        $groupOwnerPassword = requiredEnv('RESTOFLOW_PACK08_GROUP_OWNER_PASSWORD');
        $groupOwnerId = DB::table('users')->insertGetId([
            'name' => 'Synthetic Group Owner', 'email' => 'owner@pack08-cloud.test',
            'password' => Hash::make($groupOwnerPassword), 'role' => 'group_owner',
            'restaurant_id' => null, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('restaurant_group_owners')->insert([
            'group_id' => $groupId, 'user_id' => $groupOwnerId, 'assigned_by' => $superAdminId,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $foreignRestaurantId = DB::table('restaurants')->insertGetId([
            'name' => 'Synthetic Unassigned Café', 'slug' => 'pack08-sync-foreign',
            'color' => '#176b58', 'active' => true, 'auto_accept' => false,
            'group_id' => null, 'sync_uuid' => uuid(), 'created_at' => $now, 'updated_at' => $now,
        ]);
        $foreignBranchId = DB::table('restaurant_branches')->insertGetId([
            'restaurant_id' => $foreignRestaurantId, 'name' => 'Synthetic Foreign Branch',
            'active' => true, 'sync_uuid' => uuid(), 'created_at' => $now, 'updated_at' => $now,
        ]);
        $planId = DB::table('subscription_plans')->where('slug', 'basic')->value('id');
        DB::table('subscription_plans')->where('id', $planId)->update([
            'feature_flags' => json_encode(['offline_sync' => true], JSON_THROW_ON_ERROR),
        ]);
        DB::table('restaurant_subscriptions')->insert([
            'restaurant_id' => $restaurantId, 'plan_id' => $planId, 'status' => 'active',
            'period_starts_at' => now()->subDay(), 'period_ends_at' => now()->addYear(),
            'feature_overrides' => json_encode([], JSON_THROW_ON_ERROR),
            'created_by' => $superAdminId, 'updated_by' => $superAdminId,
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    $result = [
        'restaurant_id' => $restaurantId, 'owner_id' => $ownerId,
        'branch_id' => $branchId, 'product_one_id' => $productIds[0],
        'product_two_id' => $productIds[1], 'group_id' => $groupId,
        'foreign_branch_id' => $foreignBranchId, 'financial_table_id' => $financialTableId,
    ];
    fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR)."\n");
}

function installationEnvironment(
    string $tempDir,
    string $role,
    string $dbPath,
    string $appKey,
    string $ownerPassword,
    string $groupOwnerPassword,
    string $restaurantUuid,
    string $branchUuid,
    string $productOneUuid,
    string $productTwoUuid,
    int $port,
): array {
    return [
        'APP_ENV' => 'testing', 'APP_KEY' => $appKey, 'APP_DEBUG' => 'false',
        'APP_URL' => localUrl($port), 'APP_CONFIG_CACHE' => $tempDir.DIRECTORY_SEPARATOR
            .basename($dbPath, '.sqlite').'-config.php',
        'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $dbPath, 'DB_URL' => '',
        'DATABASE_URL' => '', 'DB_SOCKET' => '', 'DB_HOST' => '', 'DB_PORT' => '',
        'DB_USERNAME' => '', 'DB_PASSWORD' => '', 'RESTOFLOW_SYNC_INSTALLATION_ROLE' => $role,
        'RESTOFLOW_PACK08_FIXTURE_MODE' => $role, 'RESTOFLOW_PACK08_TEST_DB' => $dbPath,
        'RESTOFLOW_PACK08_OWNER_PASSWORD' => $ownerPassword,
        'RESTOFLOW_PACK08_GROUP_OWNER_PASSWORD' => $groupOwnerPassword,
        'RESTOFLOW_PACK08_RESTAURANT_UUID' => $restaurantUuid,
        'RESTOFLOW_PACK08_BRANCH_UUID' => $branchUuid,
        'RESTOFLOW_PACK08_PRODUCT_ONE_UUID' => $productOneUuid,
        'RESTOFLOW_PACK08_PRODUCT_TWO_UUID' => $productTwoUuid,
        'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync',
        'MAIL_MAILER' => 'array', 'LOG_CHANNEL' => 'stderr', 'LOG_LEVEL' => 'error',
        'HTTP_PROXY' => '', 'HTTPS_PROXY' => '', 'ALL_PROXY' => '', 'NO_PROXY' => '*',
        'http_proxy' => '', 'https_proxy' => '', 'all_proxy' => '', 'no_proxy' => '*',
        'PHP_CLI_SERVER_WORKERS' => '', 'FORCE_COLOR' => '0', 'NO_COLOR' => '1',
    ];
}

function runFixture(string $backend, array $environment, string $role): void
{
    $process = new Process([PHP_BINARY, __FILE__, 'fixture', $role], $backend, $environment, null, 180);
    $process->run();
    if (! $process->isSuccessful()) {
        throw new RuntimeException('An isolated synthetic fixture failed its target guard or initialization.');
    }
}

function readFixture(string $path, array $environment): array
{
    $pdo = readOnlySqlite($path, $environment);
    $restaurant = $pdo->query("SELECT id FROM restaurants WHERE slug = 'pack08-sync-cafe'")->fetchColumn();
    $branch = $pdo->query("SELECT id FROM restaurant_branches WHERE restaurant_id = ".(int) $restaurant
        ." AND name = 'Synthetic Main Branch'")->fetchColumn();
    $financialTable = $pdo->query("SELECT id FROM dining_tables WHERE restaurant_id = ".(int) $restaurant
        ." AND name = 'Financial sync table'")->fetchColumn();
    $products = $pdo->query('SELECT id FROM menu_products WHERE restaurant_id = '.(int) $restaurant
        .' ORDER BY id ASC LIMIT 2')->fetchAll(PDO::FETCH_COLUMN);
    $group = $pdo->query("SELECT id FROM restaurant_groups WHERE slug = 'pack08-sync-group'")->fetchColumn();
    $foreignBranch = $pdo->query("SELECT branch.id FROM restaurant_branches branch JOIN restaurants restaurant "
        ."ON restaurant.id = branch.restaurant_id WHERE restaurant.slug = 'pack08-sync-foreign'")->fetchColumn();
    $requiresCloudFixture = ($environment['RESTOFLOW_PACK08_FIXTURE_MODE'] ?? '') === 'cloud';
    if (! $restaurant || ! $branch || count($products) !== 2
        || ($requiresCloudFixture && (! $group || ! $foreignBranch))) {
        throw new RuntimeException('Synthetic installation fixture verification failed.');
    }

    return ['restaurant_id' => (int) $restaurant, 'branch_id' => (int) $branch,
        'product_one_id' => (int) $products[0], 'product_two_id' => (int) $products[1],
        'group_id' => (int) $group, 'foreign_branch_id' => (int) $foreignBranch,
        'financial_table_id' => (int) $financialTable];
}

function startServer(string $backend, int $port, array $environment, string $logPath)
{
    if (PHP_OS_FAMILY !== 'Windows') {
        throw new RuntimeException('The isolated HTTP runner currently requires the verified Windows PHP host.');
    }
    $public = $backend.DIRECTORY_SEPARATOR.'public';
    $command = [PHP_BINARY, '-S', '127.0.0.1:'.$port, '-t', $public, $public.DIRECTORY_SEPARATOR.'index.php'];
    $descriptors = [
        0 => ['file', 'NUL', 'r'],
        1 => ['file', $logPath, 'a'],
        2 => ['file', $logPath, 'a'],
    ];
    // Windows networking initialization requires a few OS runtime variables. Keep the
    // child environment narrow: inherit only PHP/Windows runtime paths, then override
    // every application and database setting with the isolated synthetic config.
    $runtimeEnvironment = [];
    foreach (['SystemRoot', 'WINDIR', 'TEMP', 'TMP', 'PATH', 'PATHEXT'] as $name) {
        $value = getenv($name);
        if (is_string($value) && $value !== '') {
            $runtimeEnvironment[$name] = $value;
        }
    }
    $processEnvironment = array_merge($runtimeEnvironment, $environment);
    $process = proc_open($command, $descriptors, $pipes, $backend, $processEnvironment, ['bypass_shell' => true]);
    if (! is_resource($process)) {
        throw new RuntimeException('An isolated local server process could not be created.');
    }

    return $process;
}

function awaitHealth(Client $client, int $port, $process): void
{
    $url = localUrl($port).'/api/health';
    for ($attempt = 0; $attempt < 60; $attempt++) {
        if (! is_resource($process) || ! proc_get_status($process)['running']) {
            throw new RuntimeException('An isolated local server exited before health verification.');
        }
        try {
            $response = $client->get($url);
            if ($response->getStatusCode() === 200) {
                return;
            }
        } catch (Throwable) {
            usleep(150000);
        }
        usleep(150000);
    }
    throw new RuntimeException('An isolated local API server did not become healthy.');
}

function runArtisan(string $backend, array $environment, array $arguments): string
{
    $process = new Process(array_merge([PHP_BINARY, 'artisan'], $arguments), $backend, $environment, null, 180);
    $process->run();
    if (! $process->isSuccessful()) {
        throw new RuntimeException('An isolated synchronization command failed.');
    }

    return $process->getOutput();
}

function jsonRequest(
    Client $client,
    string $method,
    string $url,
    array $payload,
    int $expectedStatus,
    array $headers = [],
    array $extraHeaders = [],
): array {
    $result = rawJsonRequest($client, $method, $url, $payload, $headers, $extraHeaders);
    requireStatus($result['status'], $expectedStatus, 'Unexpected local API response.');

    return $result['json'];
}

/** @param array<string, string> $headers @return array<string, mixed> */
function getJsonRequest(Client $client, string $url, int $expectedStatus, array $headers = []): array
{
    $response = $client->get($url, [
        'headers' => array_merge(['Accept' => 'application/json'], $headers),
    ]);
    $decoded = json_decode((string) $response->getBody(), true);
    requireStatus($response->getStatusCode(), $expectedStatus, 'Unexpected local API response.');

    return is_array($decoded) ? $decoded : [];
}

function rawJsonRequest(
    Client $client,
    string $method,
    string $url,
    array $payload,
    array $headers = [],
    array $extraHeaders = [],
): array {
    $response = $client->request($method, $url, [
        'json' => $payload, 'headers' => array_merge(['Accept' => 'application/json'], $headers, $extraHeaders),
    ]);
    $decoded = json_decode((string) $response->getBody(), true);

    return ['status' => $response->getStatusCode(), 'json' => is_array($decoded) ? $decoded : []];
}

function assertSqliteValue(string $path, string $sql, array $params, mixed $expected, string $message): void
{
    $pdo = readOnlySqlite($path, []);
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    $actual = $statement->fetchColumn();
    if ((string) $actual !== (string) $expected) {
        throw new RuntimeException($message.' Observed value: '.var_export($actual, true).'.');
    }
}

function readOnlySqlite(string $path, array $environment): PDO
{
    $expected = $environment['RESTOFLOW_PACK08_TEST_DB'] ?? $path;
    $normalized = static fn (string $value): string => strtolower(str_replace('\\', '/', $value));
    $actual = realpath($path);
    if ($actual === false || $normalized($actual) !== $normalized($expected)
        || realpath(dirname($actual)) !== realpath(sys_get_temp_dir())
        || preg_match('/^restoflow-pack08-[a-f0-9]{16}-(cloud|branch)\.sqlite$/i', basename($actual)) !== 1
        || str_contains(strtolower($actual), 'restoflow_v3')) {
        throw new RuntimeException('Read-only verification refused an unexpected SQLite path.');
    }
    $pdo = new PDO('sqlite:'.$actual, null, null, [
        PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $pdo->exec('PRAGMA query_only = ON');
    $databaseFile = (string) $pdo->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file'];
    if ($normalized(realpath($databaseFile) ?: $databaseFile) !== $normalized($actual)) {
        throw new RuntimeException('Read-only SQLite connection identity did not match its isolated file.');
    }

    return $pdo;
}

function freeLoopbackPort(): int
{
    $socket = @stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
    if (! is_resource($socket)) {
        throw new RuntimeException('Could not reserve a loopback port for isolated testing.');
    }
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    if (! is_string($address) || ! preg_match('/:(\d+)$/', $address, $matches)) {
        throw new RuntimeException('Could not determine an isolated loopback port.');
    }

    return (int) $matches[1];
}

function loopbackPortListening(int $port): bool
{
    $socket = @stream_socket_client('tcp://127.0.0.1:'.$port, $errorCode, $errorMessage, 0.15);
    if (! is_resource($socket)) {
        return false;
    }
    fclose($socket);

    return true;
}

function stopExactLocalServer($server, int $port): bool
{
    if (! is_resource($server)) {
        return ! loopbackPortListening($port);
    }
    $status = proc_get_status($server);
    if ($status['running']) {
        // This process handle is the exact PHP server created by startServer().
        // Terminate only that owned child; never inspect or kill a port owner by name.
        proc_terminate($server);
    }
    for ($attempt = 0; $attempt < 30; $attempt++) {
        $status = proc_get_status($server);
        if (! $status['running']) {
            break;
        }
        usleep(100000);
    }
    $status = proc_get_status($server);
    if ($status['running']) {
        return false;
    }
    proc_close($server);
    for ($attempt = 0; $attempt < 30; $attempt++) {
        if (! loopbackPortListening($port)) {
            return true;
        }
        usleep(100000);
    }

    return false;
}

function localUrl(int $port): string
{
    return 'http://127.0.0.1:'.$port;
}

function requireStatus(int $actual, int $expected, string $message): void
{
    if ($actual !== $expected) {
        throw new RuntimeException($message.' Expected '.$expected.', got '.$actual.'.');
    }
}

function requiredEnv(string $name): string
{
    $value = getenv($name);
    if (! is_string($value) || $value === '') {
        throw new RuntimeException('A synthetic fixture setting is missing.');
    }

    return $value;
}

function uuid(): string
{
    return Illuminate\Support\Str::uuid()->toString();
}

function exitCode(int $code): never
{
    exit($code);
}
