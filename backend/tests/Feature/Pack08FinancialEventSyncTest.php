<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Sync\BranchSyncCipher;
use App\Support\Sync\SyncFinancialOutboxDispatcher;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class Pack08FinancialEventSyncTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null, 'cache.default' => 'array', 'queue.default' => 'sync',
            'pack08.installation_role' => 'branch']);
        DB::purge('sqlite');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->artisan('migrate', ['--database' => 'sqlite'])->assertSuccessful();
        Artisan::call('db:seed', ['--class' => 'Database\\Seeders\\RestoFlowDemoSeeder', '--force' => true]);
        DB::table('users')->where('role', 'owner')->update(['password' => Hash::make('Pack08-owner-pass')]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function restaurant(string $slug = 'moka'): int
    {
        return (int) DB::table('restaurants')->where('slug', $slug)->value('id');
    }

    private function owner(string $slug = 'moka'): User
    {
        return User::query()->where('restaurant_id', $this->restaurant($slug))
            ->where('role', 'owner')->firstOrFail();
    }

    private function asBusiness(User $user): self
    {
        Auth::forgetGuards();

        return $this->withToken($user->createToken('pack08-financial-test', ['business'])->plainTextToken);
    }

    /** @return array{branch_id:int,device_token:string,installation_uuid:string,restaurant_id:int} */
    private function enrolledBranch(?User $owner = null): array
    {
        $owner ??= $this->owner();
        $restaurantId = (int) $owner->restaurant_id;
        $installationUuid = (string) Str::uuid();
        $branchId = (int) DB::table('restaurant_branches')->insertGetId([
            'restaurant_id' => $restaurantId, 'name' => 'Synthetic sync branch '.Str::random(6),
            'active' => true, 'sync_uuid' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $device = $this->asBusiness($owner)->postJson('/api/business/sync/branches/'.$branchId.'/devices', [
            'current_password' => 'Pack08-owner-pass',
        ])->assertCreated()->json();
        DB::table('sync_devices')->where('device_uuid', $device['device_uuid'])->update([
            'device_uuid' => $installationUuid, 'installation_uuid' => $installationUuid,
        ]);
        DB::table('sync_installation_secrets')->insert([
            'branch_id' => $branchId, 'installation_uuid' => $installationUuid,
            'cloud_url' => 'http://127.0.0.1:8765',
            'device_token_ciphertext' => Crypt::encryptString($device['device_token']),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['branch_id' => $branchId, 'device_token' => $device['device_token'],
            'installation_uuid' => $installationUuid, 'restaurant_id' => $restaurantId];
    }

    /** @return array{table_id:int,order_id:int} */
    private function servedTable(array $scope, ?int $branchId = null, int $totalMillimes = 2500): array
    {
        $visitId = (string) Str::uuid();
        $tableId = (int) DB::table('dining_tables')->insertGetId([
            'restaurant_id' => $scope['restaurant_id'], 'branch_id' => $branchId,
            'name' => 'Sync test '.Str::random(6), 'qr_token' => Str::random(48), 'visit_id' => $visitId,
            'pin_hash' => Hash::make('123456'), 'visit_expires_at' => now()->addHours(4),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $orderId = (int) DB::table('restaurant_orders')->insertGetId([
            'restaurant_id' => $scope['restaurant_id'], 'branch_id' => $branchId,
            'table_id' => $tableId, 'visit_id' => $visitId, 'request_id' => (string) Str::uuid(),
            'status' => 'served', 'total_millimes' => $totalMillimes,
            'tracking_hash' => hash('sha256', (string) Str::uuid()),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['table_id' => $tableId, 'order_id' => $orderId];
    }

    /** @return array<string,mixed> */
    private function pay(User $owner, array $table, int $drawerId, string $requestId, int $amount = 2500): array
    {
        return $this->asBusiness($owner)->postJson('/api/business/operations/tables/'.$table['table_id'].'/payments', [
            'request_id' => $requestId, 'amount_millimes' => $amount,
            'method' => 'cash', 'cash_drawer_id' => $drawerId,
        ])->assertOk()->json();
    }

    private function branchDrawer(User $owner, int $branchId): int
    {
        return (int) $this->asBusiness($owner)->postJson('/api/business/cash/drawers', [
            'name' => 'Assigned '.Str::random(6), 'branch_id' => $branchId,
            'current_password' => 'Pack08-owner-pass',
        ])->assertCreated()->json('id');
    }

    /** @return array<string,mixed> */
    private function financialEnvelope(int $outboxId): array
    {
        $event = DB::table('sync_financial_outbox_events')->where('id', $outboxId)->firstOrFail();

        return [
            'event_uuid' => $event->event_uuid,
            'idempotency_key' => $event->idempotency_key,
            'schema_version' => (int) $event->schema_version,
            'restaurant_uuid' => $event->restaurant_uuid,
            'branch_uuid' => $event->branch_uuid,
            'branch_sequence' => (int) $event->branch_sequence,
            'source_audit_event_id' => (int) $event->source_audit_event_id,
            'key_version' => (int) $event->key_version,
            'nonce' => $event->nonce,
            'payload_ciphertext' => $event->payload_ciphertext,
            'payload_hash' => $event->payload_hash,
        ];
    }

    public function test_payment_sync_is_ordered_idempotent_and_never_creates_a_second_payment(): void
    {
        $owner = $this->owner();
        $scope = $this->enrolledBranch($owner);
        $drawerId = $this->branchDrawer($owner, $scope['branch_id']);
        $firstTable = $this->servedTable($scope, $scope['branch_id']);
        $secondTable = $this->servedTable($scope, $scope['branch_id']);
        $firstRequestId = (string) Str::uuid();
        $firstPayment = $this->pay($owner, $firstTable, $drawerId, $firstRequestId);
        $this->asBusiness($owner)->postJson('/api/business/operations/tables/'.$firstTable['table_id'].'/payments', [
            'request_id' => $firstRequestId, 'amount_millimes' => 2500,
            'method' => 'cash', 'cash_drawer_id' => $drawerId,
        ])->assertOk()->assertJsonPath('duplicate', true);
        $secondPayment = $this->asBusiness($owner)->postJson(
            '/api/business/operations/tables/'.$secondTable['table_id'].'/payments', [
                'request_id' => (string) Str::uuid(), 'amount_millimes' => 2500,
                'method' => 'cash', 'cash_drawer_id' => $drawerId,
            ])->assertOk()->json();
        $this->assertSame(2, DB::table('sync_financial_outbox_events')->count());
        $this->assertDatabaseCount('table_payments', 2);

        $firstEvent = DB::table('sync_financial_outbox_events')->where('branch_sequence', 1)->firstOrFail();
        $secondEvent = DB::table('sync_financial_outbox_events')->where('branch_sequence', 2)->firstOrFail();
        $cipher = app(BranchSyncCipher::class);
        $payload = $cipher->decryptPayload($scope['restaurant_id'], $scope['branch_id'],
            (int) $firstEvent->key_version, $firstEvent->nonce, $firstEvent->payload_ciphertext,
            $firstEvent->payload_hash);
        $this->assertSame('payment_recorded', $payload['financial_type']);
        $this->assertSame(2500, $payload['amount_millimes']);
        $this->assertArrayNotHasKey('reason', $payload);
        $this->assertStringNotContainsString('Pack08-owner-pass', $firstEvent->payload_ciphertext);

        config(['pack08.installation_role' => 'cloud']);
        $this->withToken($scope['device_token'])->postJson('/api/sync/v1/financial-events',
            $this->financialEnvelope((int) $secondEvent->id))->assertStatus(409);
        $firstEnvelope = $this->financialEnvelope((int) $firstEvent->id);
        $this->withToken($scope['device_token'])->postJson('/api/sync/v1/financial-events', $firstEnvelope)
            ->assertStatus(202)->assertJsonPath('receipt', 'durably_received');
        $this->withToken($scope['device_token'])->postJson('/api/sync/v1/financial-events', $firstEnvelope)
            ->assertOk()->assertJsonPath('receipt', 'duplicate');
        $this->withToken($scope['device_token'])->postJson('/api/sync/v1/financial-events',
            $this->financialEnvelope((int) $secondEvent->id))->assertStatus(202);

        $this->assertDatabaseCount('table_payments', 2);
        $this->assertDatabaseCount('sync_financial_event_ledger', 2);
        $cloudPayloads = DB::table('sync_financial_event_ledger')->get()->map(
            fn (object $event): array => $cipher->decryptPayload($scope['restaurant_id'], $scope['branch_id'],
                (int) $event->key_version, $event->nonce, $event->payload_ciphertext, $event->payload_hash)
        );
        $this->assertSame(5000, array_sum(array_column($cloudPayloads->all(), 'amount_millimes')));
        $this->assertDatabaseHas('table_payments', ['id' => $firstPayment['id']]);
        $this->assertDatabaseHas('table_payments', ['id' => $secondPayment['id']]);
    }

    public function test_unassigned_legacy_table_payment_rolls_back_after_branch_enrollment(): void
    {
        $owner = $this->owner();
        $scope = $this->enrolledBranch($owner);
        $drawerId = $this->branchDrawer($owner, $scope['branch_id']);
        $table = $this->servedTable($scope, null);
        $auditCount = DB::table('financial_audit_events')->count();
        $response = $this->asBusiness($owner)->postJson(
            '/api/business/operations/tables/'.$table['table_id'].'/payments', [
                'request_id' => (string) Str::uuid(), 'amount_millimes' => 2500,
                'method' => 'cash', 'cash_drawer_id' => $drawerId,
            ]);

        $response->assertStatus(409);
        $this->assertDatabaseCount('table_payments', 0);
        $this->assertSame($auditCount, DB::table('financial_audit_events')->count());
        $this->assertDatabaseCount('sync_financial_outbox_events', 0);
    }

    public function test_branch_order_payment_can_use_an_existing_restaurant_wide_drawer_without_remapping_it(): void
    {
        $owner = $this->owner();
        $scope = $this->enrolledBranch($owner);
        $drawer = $this->asBusiness($owner)->postJson('/api/business/cash/drawers', [
            'name' => 'Synthetic restaurant-wide drawer',
        ])->assertCreated()->json();
        $table = $this->servedTable($scope, $scope['branch_id']);

        $this->pay($owner, $table, (int) $drawer['id'], (string) Str::uuid());

        $this->assertDatabaseHas('cash_drawers', ['id' => $drawer['id'], 'branch_id' => null]);
        $event = DB::table('sync_financial_outbox_events')->firstOrFail();
        $payload = app(BranchSyncCipher::class)->decryptPayload($scope['restaurant_id'], $scope['branch_id'],
            (int) $event->key_version, $event->nonce, $event->payload_ciphertext, $event->payload_hash);
        $this->assertSame($scope['branch_id'], (int) $event->branch_id);
        $this->assertSame((int) $drawer['id'], $payload['source_drawer_id']);
    }

    public function test_cash_drawer_branch_assignment_is_owner_authenticated_tenant_scoped_and_nonretroactive(): void
    {
        $owner = $this->owner();
        $restaurantId = (int) $owner->restaurant_id;
        $branchId = (int) DB::table('restaurant_branches')->insertGetId([
            'restaurant_id' => $restaurantId, 'name' => 'Assignment target', 'active' => true,
            'sync_uuid' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $drawer = $this->asBusiness($owner)->postJson('/api/business/cash/drawers', [
            'name' => 'Legacy unassigned drawer '.Str::random(6),
        ])->assertCreated()->json();
        DB::table('cash_movements')->insert([
            'restaurant_id' => $restaurantId, 'request_id' => (string) Str::uuid(),
            'kind' => 'deposit', 'source_drawer_id' => null, 'target_drawer_id' => $drawer['id'],
            'amount_millimes' => 50, 'category' => null, 'reason' => 'Synthetic history guard',
            'recorded_by' => $owner->id, 'approved_by' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->asBusiness($owner)->patchJson('/api/business/cash/drawers/'.$drawer['id'].'/branch', [
            'branch_id' => $branchId, 'current_password' => 'Pack08-owner-pass',
        ])->assertStatus(409);
        $this->assertDatabaseHas('cash_drawers', ['id' => $drawer['id'], 'branch_id' => null]);

        $foreignBranch = (int) DB::table('restaurant_branches')->insertGetId([
            'restaurant_id' => $this->restaurant('roma'), 'name' => 'Foreign assignment target', 'active' => true,
            'sync_uuid' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $emptyDrawer = $this->asBusiness($owner)->postJson('/api/business/cash/drawers', [
            'name' => 'Empty drawer '.Str::random(6),
        ])->assertCreated()->json();
        $this->asBusiness($owner)->patchJson('/api/business/cash/drawers/'.$emptyDrawer['id'].'/branch', [
            'branch_id' => $foreignBranch, 'current_password' => 'Pack08-owner-pass',
        ])->assertNotFound();
        $this->assertDatabaseHas('cash_drawers', ['id' => $emptyDrawer['id'], 'branch_id' => null]);
    }

    public function test_creating_a_branch_drawer_requires_fresh_owner_reauthentication(): void
    {
        $owner = $this->owner();
        $scope = $this->enrolledBranch($owner);
        $before = DB::table('cash_drawers')->where('restaurant_id', $scope['restaurant_id'])->count();
        $this->asBusiness($owner)->postJson('/api/business/cash/drawers', [
            'name' => 'Rejected branch drawer', 'branch_id' => $scope['branch_id'],
            'current_password' => 'incorrect-password',
        ])->assertForbidden();
        $this->assertSame($before, DB::table('cash_drawers')->where('restaurant_id', $scope['restaurant_id'])->count());
    }

    public function test_cash_movement_outbox_excludes_free_text_and_ledger_rejects_mutation(): void
    {
        $owner = $this->owner();
        $scope = $this->enrolledBranch($owner);
        $drawerId = $this->branchDrawer($owner, $scope['branch_id']);
        $marker = 'CONFIDENTIAL-CASH-REASON-PACK08';
        $movement = $this->asBusiness($owner)->postJson('/api/business/cash/movements', [
            'request_id' => (string) Str::uuid(), 'kind' => 'deposit',
            'target_drawer_id' => $drawerId, 'amount_millimes' => 1200,
            'reason' => $marker,
        ])->assertCreated()->json();
        $event = DB::table('sync_financial_outbox_events')->firstOrFail();
        $payload = app(BranchSyncCipher::class)->decryptPayload($scope['restaurant_id'], $scope['branch_id'],
            (int) $event->key_version, $event->nonce, $event->payload_ciphertext, $event->payload_hash);
        $this->assertSame('cash_movement', $payload['financial_type']);
        $this->assertArrayNotHasKey('reason', $payload);
        $this->assertStringNotContainsString($marker, $event->payload_ciphertext);
        $this->assertSame($marker, DB::table('cash_movements')->where('id', $movement['id'])->value('reason'));

        config(['pack08.installation_role' => 'cloud']);
        $this->withToken($scope['device_token'])->postJson('/api/sync/v1/financial-events',
            $this->financialEnvelope((int) $event->id))->assertStatus(202);
        $ledgerColumns = DB::getSchemaBuilder()->getColumnListing('sync_financial_event_ledger');
        foreach (['source_subject_id', 'source_actor_id', 'source_approver_id', 'amount_millimes',
            'payment_method', 'movement_kind', 'category', 'source_drawer_id', 'target_drawer_id', 'occurred_at'] as $sensitiveColumn) {
            $this->assertNotContains($sensitiveColumn, $ledgerColumns);
        }
        $this->assertContains('payload_ciphertext', $ledgerColumns);
        $ledgerId = DB::table('sync_financial_event_ledger')->value('id');
        $ciphertext = DB::table('sync_financial_event_ledger')->where('id', $ledgerId)->value('payload_ciphertext');
        try {
            DB::table('sync_financial_event_ledger')->where('id', $ledgerId)
                ->update(['payload_ciphertext' => 'tampered']);
            $this->fail('Financial ledger updates must be rejected by the database.');
        } catch (\Illuminate\Database\QueryException) {
            $this->assertSame($ciphertext, DB::table('sync_financial_event_ledger')
                ->where('id', $ledgerId)->value('payload_ciphertext'));
        }
        try {
            DB::table('sync_financial_event_ledger')->where('id', $ledgerId)->delete();
            $this->fail('Financial ledger deletions must be rejected by the database.');
        } catch (\Illuminate\Database\QueryException) {
            $this->assertDatabaseHas('sync_financial_event_ledger', ['id' => $ledgerId]);
        }
    }

    public function test_failed_outbox_write_rolls_back_the_payment_and_audit_event(): void
    {
        $owner = $this->owner();
        $scope = $this->enrolledBranch($owner);
        $drawerId = $this->branchDrawer($owner, $scope['branch_id']);
        $table = $this->servedTable($scope, $scope['branch_id']);
        $auditCount = DB::table('financial_audit_events')->count();
        DB::unprepared("CREATE TRIGGER fail_pack08_financial_outbox BEFORE INSERT ON sync_financial_outbox_events
            BEGIN SELECT RAISE(ABORT, 'Synthetic outbox write failure'); END");
        $this->asBusiness($owner)->postJson('/api/business/operations/tables/'.$table['table_id'].'/payments', [
            'request_id' => (string) Str::uuid(), 'amount_millimes' => 2500,
            'method' => 'cash', 'cash_drawer_id' => $drawerId,
        ])->assertServerError();

        $this->assertDatabaseCount('table_payments', 0);
        $this->assertSame($auditCount, DB::table('financial_audit_events')->count());
        $this->assertDatabaseCount('sync_financial_outbox_events', 0);
    }

    public function test_cloud_ingestion_rejects_a_branch_uuid_outside_the_authenticated_device_scope(): void
    {
        $owner = $this->owner();
        $scope = $this->enrolledBranch($owner);
        $drawerId = $this->branchDrawer($owner, $scope['branch_id']);
        $table = $this->servedTable($scope, $scope['branch_id']);
        $this->pay($owner, $table, $drawerId, (string) Str::uuid());
        $event = DB::table('sync_financial_outbox_events')->firstOrFail();
        $envelope = $this->financialEnvelope((int) $event->id);
        $envelope['branch_uuid'] = (string) Str::uuid();

        config(['pack08.installation_role' => 'cloud']);
        $this->withToken($scope['device_token'])->postJson('/api/sync/v1/financial-events', $envelope)
            ->assertForbidden();
        $this->assertDatabaseCount('sync_financial_event_ledger', 0);
    }

    public function test_financial_dispatch_requires_matching_durable_ack_and_retries_transport_failures(): void
    {
        $owner = $this->owner();
        $scope = $this->enrolledBranch($owner);
        $drawerId = $this->branchDrawer($owner, $scope['branch_id']);
        $table = $this->servedTable($scope, $scope['branch_id']);
        $this->pay($owner, $table, $drawerId, (string) Str::uuid());
        $event = DB::table('sync_financial_outbox_events')->firstOrFail();
        $branchUuid = (string) DB::table('restaurant_branches')->where('id', $scope['branch_id'])->value('sync_uuid');
        $sequence = DB::table('sync_financial_sequences')->where('branch_id', $scope['branch_id'])->firstOrFail();
        Http::fake([
            'http://127.0.0.1:8765/api/sync/v1/financial-events' => Http::response([
                'event_uuid' => $event->event_uuid, 'payload_hash' => $event->payload_hash,
                'receipt' => 'durably_received',
            ], 202),
            'http://127.0.0.1:8765/api/sync/v1/financial-watermarks' => Http::response([
                'report_uuid' => $sequence->watermark_report_uuid,
                'branch_uuid' => DB::table('restaurant_branches')->where('id', $scope['branch_id'])->value('sync_uuid'),
                'last_sequence' => 1, 'receipt' => 'durably_recorded',
            ], 202),
        ]);

        $result = app(SyncFinancialOutboxDispatcher::class)->dispatchBranch(
            $branchUuid, $scope['device_token'], 'http://127.0.0.1:8765');
        $this->assertSame(['sent' => 1, 'acknowledged' => 1, 'retried' => 0, 'blocked' => 0], $result);
        $this->assertDatabaseHas('sync_financial_outbox_events', [
            'id' => $event->id, 'status' => 'acknowledged', 'last_error_code' => null,
        ]);
        $this->assertDatabaseHas('sync_financial_sequences', [
            'branch_id' => $scope['branch_id'], 'last_sequence' => 1,
            'watermark_acknowledged_sequence' => 1, 'watermark_last_error_code' => null,
        ]);
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/api/sync/v1/financial-events')
            && $request->hasHeader('Authorization'));

        $secondTable = $this->servedTable($scope, $scope['branch_id']);
        $this->pay($owner, $secondTable, $drawerId, (string) Str::uuid());
        $second = DB::table('sync_financial_outbox_events')->where('branch_sequence', 2)->firstOrFail();
        Http::fake(['http://127.0.0.1:8765/*' => Http::response([], 503)]);
        $retry = app(SyncFinancialOutboxDispatcher::class)->dispatchBranch(
            $branchUuid, $scope['device_token'], 'http://127.0.0.1:8765');
        $this->assertSame(['sent' => 1, 'acknowledged' => 0, 'retried' => 1, 'blocked' => 0], $retry);
        $this->assertDatabaseHas('sync_financial_outbox_events', [
            'id' => $second->id, 'status' => 'pending', 'last_error_code' => 'remote_unavailable',
        ]);
        $this->assertNotNull(DB::table('sync_financial_outbox_events')->where('id', $second->id)->value('next_attempt_at'));
    }

    public function test_financial_dispatch_recovers_when_remote_receipt_commits_but_acknowledgement_is_interrupted(): void
    {
        $owner = $this->owner();
        $scope = $this->enrolledBranch($owner);
        $drawerId = $this->branchDrawer($owner, $scope['branch_id']);
        $table = $this->servedTable($scope, $scope['branch_id']);
        $this->pay($owner, $table, $drawerId, (string) Str::uuid());
        $event = DB::table('sync_financial_outbox_events')->firstOrFail();
        $branchUuid = (string) DB::table('restaurant_branches')->where('id', $scope['branch_id'])->value('sync_uuid');
        $cloudReceipts = [];
        $requestIdentities = [];
        $dropFirstAcknowledgement = true;

        Http::fake(function ($request) use ($event, $branchUuid, &$cloudReceipts, &$requestIdentities, &$dropFirstAcknowledgement) {
            if (str_ends_with($request->url(), '/api/sync/v1/financial-events')) {
                $requestIdentities[] = [$request['event_uuid'], $request['idempotency_key'], $request['payload_hash']];
                $cloudReceipts[$request['event_uuid']] = $request['payload_hash'];
                if ($dropFirstAcknowledgement) {
                    $dropFirstAcknowledgement = false;
                    throw new ConnectionException('Synthetic acknowledgement interruption after durable receipt.');
                }

                return Http::response([
                    'event_uuid' => $event->event_uuid, 'payload_hash' => $event->payload_hash,
                    'receipt' => 'duplicate',
                ], 200);
            }
            if (str_ends_with($request->url(), '/api/sync/v1/financial-watermarks')) {
                return Http::response([
                    'report_uuid' => $request['report_uuid'], 'branch_uuid' => $branchUuid,
                    'last_sequence' => $request['last_sequence'], 'receipt' => 'durably_recorded',
                ], 202);
            }

            return Http::response([], 404);
        });

        $dispatcher = app(SyncFinancialOutboxDispatcher::class);
        $first = $dispatcher->dispatchBranch($branchUuid, $scope['device_token'], 'http://127.0.0.1:8765');
        $this->assertSame(['sent' => 1, 'acknowledged' => 0, 'retried' => 1, 'blocked' => 0], $first);
        $this->assertDatabaseHas('sync_financial_outbox_events', [
            'id' => $event->id, 'status' => 'pending', 'last_error_code' => 'connection_failed',
        ]);
        $this->assertDatabaseCount('table_payments', 1);
        $this->assertCount(1, $cloudReceipts);

        Carbon::setTestNow(now()->addSeconds(16));
        $second = $dispatcher->dispatchBranch($branchUuid, $scope['device_token'], 'http://127.0.0.1:8765');
        $this->assertSame(['sent' => 1, 'acknowledged' => 1, 'retried' => 0, 'blocked' => 0], $second);
        $this->assertDatabaseHas('sync_financial_outbox_events', [
            'id' => $event->id, 'status' => 'acknowledged', 'last_error_code' => null,
        ]);
        $this->assertCount(1, $cloudReceipts);
        $this->assertSame($requestIdentities[0], $requestIdentities[1]);
        $this->assertDatabaseCount('table_payments', 1);
    }

    public function test_cloud_financial_watermarks_are_monotonic_scoped_and_idempotent(): void
    {
        $owner = $this->owner();
        $scope = $this->enrolledBranch($owner);
        $restaurantUuid = (string) DB::table('restaurants')->where('id', $scope['restaurant_id'])->value('sync_uuid');
        $branchUuid = (string) DB::table('restaurant_branches')->where('id', $scope['branch_id'])->value('sync_uuid');
        config(['pack08.installation_role' => 'cloud']);
        $reportUuid = (string) Str::uuid();
        $payload = ['report_uuid' => $reportUuid, 'restaurant_uuid' => $restaurantUuid,
            'branch_uuid' => $branchUuid, 'last_sequence' => 3];

        $this->withToken($scope['device_token'])->postJson('/api/sync/v1/financial-watermarks', $payload)
            ->assertStatus(202)->assertJsonPath('received_through', 0);
        $this->withToken($scope['device_token'])->postJson('/api/sync/v1/financial-watermarks', $payload)
            ->assertOk()->assertJsonPath('receipt', 'duplicate');
        $this->withToken($scope['device_token'])->postJson('/api/sync/v1/financial-watermarks', [
            ...$payload, 'report_uuid' => (string) Str::uuid(), 'last_sequence' => 2,
        ])->assertStatus(409);
        $this->withToken($scope['device_token'])->postJson('/api/sync/v1/financial-watermarks', [
            ...$payload, 'report_uuid' => (string) Str::uuid(), 'branch_uuid' => (string) Str::uuid(),
        ])->assertForbidden();

        $this->assertDatabaseCount('sync_financial_branch_watermarks', 1);
        $this->assertDatabaseHas('sync_financial_branch_watermarks', [
            'branch_id' => $scope['branch_id'], 'installation_uuid' => $scope['installation_uuid'],
            'report_uuid' => $reportUuid, 'reported_sequence' => 3,
        ]);
    }

    public function test_group_owner_reconciliation_reports_internal_sequence_gaps_and_is_group_scoped(): void
    {
        config(['pack08.installation_role' => 'cloud']);
        $owner = $this->owner();
        $restaurantId = (int) $owner->restaurant_id;
        DB::table('restaurants')->where('id', $restaurantId)->update(['sync_uuid' => (string) Str::uuid()]);
        $branchId = (int) DB::table('restaurant_branches')->insertGetId([
            'restaurant_id' => $restaurantId, 'name' => 'Reconciliation branch', 'active' => true,
            'sync_uuid' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $groupId = (int) DB::table('restaurant_groups')->insertGetId([
            'slug' => 'pack08-financial-group', 'name' => 'Synthetic sync group',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('restaurants')->where('id', $restaurantId)->update(['group_id' => $groupId]);
        $groupOwner = User::create(['name' => 'Synthetic group owner',
            'email' => 'pack08-group-owner@demo.test', 'password' => 'synthetic-group-password']);
        $groupOwner->forceFill(['role' => 'group_owner', 'restaurant_id' => null, 'is_active' => true])->save();
        DB::table('restaurant_group_owners')->insert([
            'group_id' => $groupId, 'user_id' => $groupOwner->id, 'assigned_by' => $groupOwner->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->insertLedgerEvent($restaurantId, $branchId, 1, 'payment_recorded', 900, 'cash');
        $this->insertLedgerEvent($restaurantId, $branchId, 3, 'cash_movement', 200, 'deposit');
        DB::table('sync_financial_branch_watermarks')->insert([
            'restaurant_id' => $restaurantId, 'branch_id' => $branchId,
            'installation_uuid' => (string) Str::uuid(), 'report_uuid' => (string) Str::uuid(),
            'reported_sequence' => 4, 'reported_at' => now(), 'received_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $token = $groupOwner->createToken('pack08-reconciliation', ['admin'])->plainTextToken;

        $response = $this->withToken($token)->getJson(
            '/api/group-owner/groups/'.$groupId.'/branches/'.$branchId.'/financial-reconciliation')->assertOk();
        $response->assertJsonPath('event_count', 2)
            ->assertJsonPath('sequence_high_watermark', 3)
            ->assertJsonPath('contiguous_through', 1)
            ->assertJsonPath('missing_sequence_count', 1)
            ->assertJsonPath('reported_sequence_high_watermark', 4)
            ->assertJsonPath('reported_sequence_not_yet_received', 1)
            ->assertJsonPath('missing_event_count', 2)
            ->assertJsonPath('reconciliation_status', 'events_not_yet_received')
            ->assertJsonPath('gaps.0.from', 2)
            ->assertJsonPath('gaps.0.to', 2)
            ->assertJsonPath('payments.total_millimes', 900)
            ->assertJsonPath('cash_movements.gross_total_millimes', 200);

        $foreignOwner = User::create(['name' => 'Unassigned group owner',
            'email' => 'pack08-other-owner@demo.test', 'password' => 'synthetic-other-password']);
        $foreignOwner->forceFill(['role' => 'group_owner', 'restaurant_id' => null, 'is_active' => true])->save();
        $foreignToken = $foreignOwner->createToken('pack08-other-reconciliation', ['admin'])->plainTextToken;
        Auth::forgetGuards();
        $this->withToken($foreignToken)->getJson(
            '/api/group-owner/groups/'.$groupId.'/branches/'.$branchId.'/financial-reconciliation')->assertNotFound();
    }

    public function test_group_owner_branch_status_reports_stale_installations_without_exposing_secrets(): void
    {
        config(['pack08.installation_role' => 'cloud', 'pack08.sync_stale_after_minutes' => 30]);
        $owner = $this->owner();
        $restaurantId = (int) $owner->restaurant_id;
        $groupId = (int) DB::table('restaurant_groups')->insertGetId([
            'slug' => 'pack08-stale-status-group', 'name' => 'Synthetic stale status group',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('restaurants')->where('id', $restaurantId)->update(['group_id' => $groupId]);
        $branchUuid = (string) Str::uuid();
        $branchId = (int) DB::table('restaurant_branches')->insertGetId([
            'restaurant_id' => $restaurantId, 'name' => 'Stale status branch', 'active' => true,
            'sync_uuid' => $branchUuid, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $groupOwner = User::create(['name' => 'Synthetic status owner',
            'email' => 'pack08-status-owner@demo.test', 'password' => 'synthetic-status-password']);
        $groupOwner->forceFill(['role' => 'group_owner', 'restaurant_id' => null, 'is_active' => true])->save();
        DB::table('restaurant_group_owners')->insert([
            'group_id' => $groupId, 'user_id' => $groupOwner->id, 'assigned_by' => $groupOwner->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $installationUuid = (string) Str::uuid();
        DB::table('sync_devices')->insert([
            'device_uuid' => $installationUuid, 'installation_uuid' => $installationUuid,
            'restaurant_id' => $restaurantId, 'branch_id' => $branchId,
            'authority_branch_id' => $branchId, 'created_by' => $owner->id,
            'token_hash' => hash('sha256', Str::random(64)), 'status' => 'active',
            'last_seen_at' => now()->subHour(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $token = $groupOwner->createToken('pack08-status-test', ['admin'])->plainTextToken;

        $this->withToken($token)->getJson('/api/group-owner/groups/'.$groupId.'/branches')
            ->assertOk()->assertJsonPath('branches.0.branch_id', $branchId)
            ->assertJsonPath('branches.0.installation_uuid', $installationUuid)
            ->assertJsonPath('branches.0.sync_stale', true)
            ->assertJsonPath('branches.0.pending_cloud_events', 0)
            ->assertJsonMissingPath('branches.0.token_hash');
    }

    public function test_sync_retry_scheduler_is_registered_and_dispatch_command_fails_closed_on_cloud(): void
    {
        $scheduled = collect($this->app->make(Schedule::class)->events())
            ->first(fn ($event): bool => str_contains($event->command, 'pack08:sync-dispatch-all'));
        $this->assertNotNull($scheduled);
        $this->assertSame('* * * * *', $scheduled->getExpression());

        config(['pack08.installation_role' => 'cloud']);
        $this->artisan('pack08:sync-dispatch-all')->assertFailed();
    }

    public function test_sync_retry_command_is_safe_when_no_branch_installations_are_enrolled(): void
    {
        config(['pack08.installation_role' => 'branch']);

        $this->artisan('pack08:sync-dispatch-all')
            ->expectsOutput('Synchronization retry completed for 0 branch installations; 0 reported an error.')
            ->assertSuccessful();
    }

    public function test_sync_retry_command_dispatches_an_enrolled_active_branch(): void
    {
        config(['pack08.installation_role' => 'branch']);
        $owner = $this->owner();
        $scope = $this->enrolledBranch($owner);
        $drawerId = $this->branchDrawer($owner, $scope['branch_id']);
        $table = $this->servedTable($scope, $scope['branch_id']);
        $this->pay($owner, $table, $drawerId, (string) Str::uuid());
        $event = DB::table('sync_financial_outbox_events')->firstOrFail();
        $branchUuid = (string) DB::table('restaurant_branches')->where('id', $scope['branch_id'])->value('sync_uuid');

        Http::fake(function ($request) use ($event, $branchUuid) {
            if (str_ends_with($request->url(), '/api/sync/v1/financial-events')) {
                return Http::response([
                    'event_uuid' => $event->event_uuid,
                    'payload_hash' => $event->payload_hash,
                    'receipt' => 'durably_received',
                ], 202);
            }
            if (str_ends_with($request->url(), '/api/sync/v1/financial-watermarks')) {
                return Http::response([
                    'report_uuid' => $request['report_uuid'],
                    'branch_uuid' => $branchUuid,
                    'last_sequence' => $request['last_sequence'],
                    'receipt' => 'durably_recorded',
                ], 202);
            }

            return Http::response([], 404);
        });

        $this->artisan('pack08:sync-dispatch-all')->assertSuccessful();
        $this->assertDatabaseHas('sync_financial_outbox_events', [
            'id' => $event->id, 'status' => 'acknowledged',
        ]);
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/api/sync/v1/financial-events'));
    }

    private function insertLedgerEvent(
        int $restaurantId,
        int $branchId,
        int $sequence,
        string $type,
        int $amount,
        string $methodOrKind,
    ): void {
        $branch = DB::table('restaurant_branches')->where('id', $branchId)->firstOrFail();
        $restaurant = DB::table('restaurants')->where('id', $restaurantId)->firstOrFail();
        $actorId = (int) DB::table('users')->where('restaurant_id', $restaurantId)->value('id');
        $isPayment = $type === 'payment_recorded';
        $eventUuid = (string) Str::uuid();
        $idempotencyKey = (string) Str::uuid();
        $occurredAt = now()->format('Y-m-d H:i:s');
        $payload = [
            'event_uuid' => $eventUuid, 'idempotency_key' => $idempotencyKey,
            'financial_type' => $type, 'source_audit_event_id' => $sequence,
            'branch_sequence' => $sequence, 'source_subject_id' => $sequence,
            'source_actor_id' => $actorId, 'source_approver_id' => null,
            'amount_millimes' => $amount, 'currency' => 'TND',
            'payment_method' => $isPayment ? $methodOrKind : null,
            'movement_kind' => $isPayment ? null : $methodOrKind,
            'category' => $isPayment || $methodOrKind !== 'expense' ? null : 'other',
            'source_drawer_id' => null, 'target_drawer_id' => null, 'occurred_at' => $occurredAt,
        ];
        $encrypted = app(BranchSyncCipher::class)->encrypt($restaurantId, $branchId, $actorId, $payload);
        DB::table('sync_financial_event_ledger')->insert([
            'event_uuid' => $eventUuid, 'idempotency_key' => $idempotencyKey,
            'restaurant_id' => $restaurantId, 'branch_id' => $branchId,
            'restaurant_uuid' => $restaurant->sync_uuid, 'branch_uuid' => $branch->sync_uuid,
            'branch_sequence' => $sequence, 'source_audit_event_id' => $sequence,
            'financial_type' => $type, 'schema_version' => 1,
            'key_version' => $encrypted['key_version'], 'nonce' => $encrypted['nonce'],
            'payload_ciphertext' => $encrypted['ciphertext'], 'payload_hash' => $encrypted['payload_hash'],
            'received_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
