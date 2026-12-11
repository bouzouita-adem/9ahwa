<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Sync\BranchSyncCipher;
use App\Support\Sync\SyncOutboxDispatcher;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use LogicException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class Pack08SyncTransportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null, 'cache.default' => 'array', 'queue.default' => 'sync',
            'pack08.installation_role' => 'cloud']);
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

    private function restaurant(string $slug): int
    {
        return (int) DB::table('restaurants')->where('slug', $slug)->value('id');
    }

    private function owner(string $slug): User
    {
        return User::query()->where('restaurant_id', $this->restaurant($slug))->where('role', 'owner')->firstOrFail();
    }

    private function manager(User $owner): User
    {
        $manager = User::create([
            'name' => 'Pack08 branch manager', 'email' => 'pack08-manager-'.$owner->restaurant_id.'@demo.test',
            'password' => 'synthetic-manager-password',
        ]);
        $manager->restaurant_id = $owner->restaurant_id;
        $manager->role = 'manager';
        $manager->is_active = true;
        $manager->save();

        return $manager;
    }

    private function asBusiness(User $user): self
    {
        Auth::forgetGuards();

        return $this->withToken($user->createToken('pack08-tests', ['business'])->plainTextToken);
    }

    /** @return array{branch_id:int,product_id:int,restaurant_id:int} */
    private function createBranchProduct(User $owner): array
    {
        $restaurantId = (int) $owner->restaurant_id;
        $product = DB::table('menu_products')->where('restaurant_id', $restaurantId)->firstOrFail();
        $branchId = $this->asBusiness($owner)->postJson('/api/business/printing/branches', [
            'name' => 'Pack08 '.Str::random(8),
        ])->assertCreated()->json('id');

        return ['branch_id' => (int) $branchId, 'product_id' => (int) $product->id, 'restaurant_id' => $restaurantId];
    }

    private function saveOverride(User $owner, array $scope, array $changes, ?string $idempotencyKey = null): void
    {
        $request = $this->asBusiness($owner)->withHeaders($idempotencyKey
            ? ['Idempotency-Key' => $idempotencyKey] : []);
        $request->putJson('/api/business/branches/'.$scope['branch_id'].'/products/'.$scope['product_id'].'/override', $changes)
            ->assertNoContent();
    }

    private function provisionDevice(User $owner, int $branchId): array
    {
        return $this->asBusiness($owner)->postJson('/api/business/sync/branches/'.$branchId.'/devices', [
            'current_password' => 'Pack08-owner-pass',
        ])
            ->assertCreated()->json();
    }

    private function attachSyntheticCloudEnrollment(User $owner, array $scope): array
    {
        $device = $this->provisionDevice($owner, $scope['branch_id']);
        $installationUuid = (string) Str::uuid();
        DB::table('sync_devices')->where('device_uuid', $device['device_uuid'])->update([
            'device_uuid' => $installationUuid, 'installation_uuid' => $installationUuid,
        ]);
        DB::table('sync_installation_secrets')->insert([
            'branch_id' => $scope['branch_id'], 'installation_uuid' => $installationUuid,
            'cloud_url' => 'http://127.0.0.1:8765',
            'device_token_ciphertext' => Crypt::encryptString($device['device_token']),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['installation_uuid' => $installationUuid, 'device_token' => $device['device_token']];
    }

    private function outboxEnvelope(int $outboxId): array
    {
        $row = DB::table('sync_outbox_events')->where('id', $outboxId)->firstOrFail();

        return [
            'event_uuid' => $row->event_uuid, 'idempotency_key' => $row->idempotency_key,
            'event_type' => $row->event_type, 'schema_version' => (int) $row->schema_version,
            'restaurant_uuid' => $row->restaurant_uuid, 'branch_uuid' => $row->branch_uuid,
            'aggregate_type' => $row->aggregate_type, 'aggregate_uuid' => $row->aggregate_uuid,
            'base_version' => (int) $row->base_version, 'aggregate_version' => (int) $row->aggregate_version,
            'key_version' => (int) $row->key_version, 'nonce' => $row->nonce,
            'payload_ciphertext' => $row->payload_ciphertext, 'payload_hash' => $row->payload_hash,
            'authority_scope' => $row->authority_scope ?? 'branch',
        ];
    }

    public function test_branch_override_creates_encrypted_versioned_outbox_atomically(): void
    {
        $owner = $this->owner('moka');
        $scope = $this->createBranchProduct($owner);
        $this->saveOverride($owner, $scope, [
            'name_override' => 'Private menu label', 'description_override' => 'Private description',
            'price_override_millimes' => 4700, 'available_override' => true,
        ]);

        $event = DB::table('sync_outbox_events')->where('branch_id', $scope['branch_id'])->firstOrFail();
        $override = DB::table('branch_product_overrides')->where('branch_id', $scope['branch_id'])->firstOrFail();
        $this->assertSame(1, (int) $override->sync_version);
        $this->assertSame(0, (int) $event->base_version);
        $this->assertSame(1, (int) $event->aggregate_version);
        $this->assertSame('pending', $event->status);
        $this->assertSame(hash('sha256', $event->nonce."\0".$event->payload_ciphertext), $event->payload_hash);
        $this->assertStringNotContainsString('Private menu label', $event->payload_ciphertext);
        $this->assertStringNotContainsString('Private description', $event->payload_ciphertext);
        $this->assertNotSame('Private menu label', $event->payload_ciphertext);
        $this->assertDatabaseCount('sync_branch_keys', 1);
        $this->assertDatabaseHas('sync_branch_keys', [
            'restaurant_id' => $scope['restaurant_id'], 'branch_id' => $scope['branch_id'],
            'key_version' => 1, 'active' => true,
        ]);
        $this->assertDatabaseHas('sync_security_events', [
            'branch_id' => $scope['branch_id'], 'actor_id' => $owner->id, 'event_type' => 'branch_key_created',
        ]);
        $this->saveOverride($owner, $scope, [
            'name_override' => 'Private menu label', 'description_override' => 'Private description',
            'price_override_millimes' => 4700, 'available_override' => true,
        ]);
        $this->assertSame(1, DB::table('sync_outbox_events')->where('branch_id', $scope['branch_id'])->count());
    }

    public function test_owner_manager_sync_access_is_tenant_scoped_and_cashier_is_denied(): void
    {
        $owner = $this->owner('moka');
        $this->asBusiness($owner)->getJson('/api/business/sync/status')->assertOk()
            ->assertJsonStructure(['branches']);
        $foreignOwner = $this->owner('roma');
        $branch = $this->createBranchProduct($foreignOwner);
        $this->asBusiness($owner)->postJson('/api/business/sync/branches/'.$branch['branch_id'].'/devices', [
            'current_password' => 'Pack08-owner-pass',
        ])
            ->assertNotFound();

        $cashier = User::create(['name' => 'Synthetic cashier', 'email' => 'pack08-cashier@demo.test',
            'password' => 'synthetic-password']);
        $cashier->restaurant_id = $owner->restaurant_id;
        $cashier->role = 'cashier';
        $cashier->is_active = true;
        $cashier->save();
        $this->asBusiness($cashier)->getJson('/api/business/sync/status')->assertForbidden();
        $this->asBusiness($cashier)->postJson('/api/business/sync/branches/'.$branch['branch_id'].'/devices', [])
            ->assertForbidden();
    }

    public function test_device_provisioning_requires_fresh_owner_password(): void
    {
        $owner = $this->owner('moka');
        $scope = $this->createBranchProduct($owner);

        $this->asBusiness($owner)->postJson('/api/business/sync/branches/'.$scope['branch_id'].'/devices', [
            'current_password' => 'incorrect-synthetic-password',
        ])->assertForbidden();
        $this->assertDatabaseCount('sync_devices', 0);
        $this->assertDatabaseCount('sync_security_events', 0);
    }

    public function test_device_revocation_and_key_rotation_require_fresh_owner_password(): void
    {
        $owner = $this->owner('moka');
        $scope = $this->createBranchProduct($owner);
        $this->saveOverride($owner, $scope, [
            'name_override' => null, 'description_override' => null,
            'price_override_millimes' => 4400, 'available_override' => true,
        ]);
        $device = $this->provisionDevice($owner, $scope['branch_id']);
        $eventCount = DB::table('sync_security_events')->count();

        $this->asBusiness($owner)->postJson('/api/business/sync/devices/'.$device['device_uuid'].'/revoke', [
            'current_password' => 'incorrect-synthetic-password',
        ])->assertForbidden();
        $this->asBusiness($owner)->postJson('/api/business/sync/branches/'.$scope['branch_id'].'/rotate-key', [
            'current_password' => 'incorrect-synthetic-password',
        ])->assertForbidden();

        $this->assertDatabaseHas('sync_devices', ['device_uuid' => $device['device_uuid'], 'status' => 'active']);
        $this->assertDatabaseCount('sync_branch_keys', 1);
        $this->assertSame($eventCount, DB::table('sync_security_events')->count());
    }

    public function test_only_one_active_branch_authority_exists_and_owner_can_reauthorize_device(): void
    {
        $owner = $this->owner('moka');
        $scope = $this->createBranchProduct($owner);
        $first = $this->provisionDevice($owner, $scope['branch_id']);
        $this->asBusiness($owner)->postJson('/api/business/sync/branches/'.$scope['branch_id'].'/devices', [
            'current_password' => 'Pack08-owner-pass',
        ])
            ->assertStatus(409);

        $status = $this->asBusiness($owner)->getJson('/api/business/sync/status')->assertOk();
        $branchStatus = collect($status->json('branches'))->firstWhere('branch_uuid', $first['branch_uuid']);
        $this->assertSame($first['device_uuid'], $branchStatus['active_device_uuid']);
        $this->assertArrayNotHasKey('token_hash', $branchStatus);
        $this->assertArrayNotHasKey('device_token', $branchStatus);

        $this->asBusiness($owner)->postJson('/api/business/sync/devices/'.$first['device_uuid'].'/revoke', [
            'current_password' => 'Pack08-owner-pass',
        ])
            ->assertNoContent();
        $this->withToken($first['device_token'])->postJson('/api/sync/v1/events', [])->assertUnauthorized();
        $second = $this->provisionDevice($owner, $scope['branch_id']);
        $this->assertNotSame($first['device_uuid'], $second['device_uuid']);
        $this->assertDatabaseHas('sync_devices', [
            'device_uuid' => $first['device_uuid'], 'status' => 'revoked', 'authority_branch_id' => null,
        ]);
        $this->assertSame(3, DB::table('sync_security_events')->where('branch_id', $scope['branch_id'])->count());
    }

    public function test_each_branch_uses_separate_encryption_key_material(): void
    {
        $owner = $this->owner('moka');
        $first = $this->createBranchProduct($owner);
        $second = $this->createBranchProduct($owner);
        foreach ([$first, $second] as $scope) {
            $this->saveOverride($owner, $scope, [
                'name_override' => null, 'description_override' => null,
                'price_override_millimes' => 4000, 'available_override' => true,
            ]);
        }

        $keys = DB::table('sync_branch_keys')->orderBy('branch_id')->get();
        $this->assertSame(2, $keys->count());
        $this->assertNotSame($keys[0]->wrapped_key, $keys[1]->wrapped_key);
        $this->assertNotSame($keys[0]->branch_id, $keys[1]->branch_id);
    }

    public function test_outbox_write_and_price_change_roll_back_together_when_idempotency_key_conflicts(): void
    {
        $owner = $this->owner('moka');
        $scope = $this->createBranchProduct($owner);
        $key = (string) Str::uuid();
        $this->saveOverride($owner, $scope, [
            'name_override' => null, 'description_override' => null,
            'price_override_millimes' => 4100, 'available_override' => true,
        ], $key);

        $this->asBusiness($owner)->withHeaders(['Idempotency-Key' => $key])
            ->putJson('/api/business/branches/'.$scope['branch_id'].'/products/'.$scope['product_id'].'/override', [
                'name_override' => null, 'description_override' => null,
                'price_override_millimes' => 5100, 'available_override' => true,
            ])->assertStatus(409);

        $override = DB::table('branch_product_overrides')->where('branch_id', $scope['branch_id'])->firstOrFail();
        $this->assertSame(4100, (int) $override->price_override_millimes);
        $this->assertSame(1, (int) $override->sync_version);
        $this->assertSame(1, DB::table('sync_outbox_events')->where('branch_id', $scope['branch_id'])->count());
    }

    public function test_sequential_shared_price_changes_keep_a_monotonic_version_chain(): void
    {
        $owner = $this->owner('moka');
        $scope = $this->createBranchProduct($owner);
        foreach ([4200, 4600] as $price) {
            $this->saveOverride($owner, $scope, [
                'name_override' => null, 'description_override' => null,
                'price_override_millimes' => $price, 'available_override' => true,
            ]);
        }

        $events = DB::table('sync_outbox_events')->where('branch_id', $scope['branch_id'])
            ->orderBy('aggregate_version')->get();
        $this->assertSame([1, 2], $events->pluck('aggregate_version')->map(fn ($version): int => (int) $version)->all());
        $this->assertSame([0, 1], $events->pluck('base_version')->map(fn ($version): int => (int) $version)->all());
        $this->assertSame(2, (int) DB::table('branch_product_overrides')->where('branch_id', $scope['branch_id'])
            ->value('sync_version'));
    }

    public function test_scoped_device_ingests_encrypted_events_idempotently_and_rejects_cross_tenant_replay(): void
    {
        $owner = $this->owner('moka');
        $scope = $this->createBranchProduct($owner);
        $this->saveOverride($owner, $scope, [
            'name_override' => 'Branch product', 'description_override' => null,
            'price_override_millimes' => 4200, 'available_override' => true,
        ]);
        $outboxId = (int) DB::table('sync_outbox_events')->where('branch_id', $scope['branch_id'])->value('id');
        $device = $this->provisionDevice($owner, $scope['branch_id']);
        $envelope = $this->outboxEnvelope($outboxId);

        $this->withToken($device['device_token'])->postJson('/api/sync/v1/events', $envelope)
            ->assertAccepted()->assertJsonPath('receipt', 'durably_received')->assertJsonPath('applied', true);
        $this->withToken($device['device_token'])->postJson('/api/sync/v1/events', $envelope)
            ->assertOk()->assertJsonPath('receipt', 'duplicate')->assertJsonPath('applied', true);
        $this->assertDatabaseCount('sync_inbox_events', 1);
        $this->assertDatabaseHas('sync_inbox_events', ['event_uuid' => $envelope['event_uuid'], 'status' => 'applied']);
        $this->assertSame(1, (int) DB::table('sync_inbox_heads')->value('contiguous_version'));

        $roma = $this->owner('roma');
        $foreign = $this->createBranchProduct($roma);
        $this->provisionDevice($roma, $foreign['branch_id']);
        $badScope = $envelope;
        $badScope['restaurant_uuid'] = DB::table('restaurants')->where('id', $foreign['restaurant_id'])->value('sync_uuid');
        $badScope['branch_uuid'] = DB::table('restaurant_branches')->where('id', $foreign['branch_id'])->value('sync_uuid');
        $this->withToken($device['device_token'])->postJson('/api/sync/v1/events', $badScope)->assertForbidden();
        $this->assertDatabaseCount('sync_inbox_events', 1);

        $this->withToken(str_repeat('x', 64))->postJson('/api/sync/v1/events', $envelope)->assertUnauthorized();
    }

    public function test_conflicting_replay_and_unsupported_financial_event_are_rejected(): void
    {
        $owner = $this->owner('moka');
        $scope = $this->createBranchProduct($owner);
        $this->saveOverride($owner, $scope, [
            'name_override' => 'Branch product', 'description_override' => null,
            'price_override_millimes' => 4200, 'available_override' => true,
        ]);
        $eventId = (int) DB::table('sync_outbox_events')->where('branch_id', $scope['branch_id'])->value('id');
        $device = $this->provisionDevice($owner, $scope['branch_id']);
        $envelope = $this->outboxEnvelope($eventId);
        $this->withToken($device['device_token'])->postJson('/api/sync/v1/events', $envelope)->assertAccepted();

        $conflict = $envelope;
        $conflict['payload_ciphertext'] = base64_encode(random_bytes(48));
        $conflict['payload_hash'] = hash('sha256', $conflict['nonce']."\0".$conflict['payload_ciphertext']);
        $this->withToken($device['device_token'])->postJson('/api/sync/v1/events', $conflict)->assertStatus(409);

        $unsupported = $envelope;
        $unsupported['event_uuid'] = (string) Str::uuid();
        $unsupported['idempotency_key'] = (string) Str::uuid();
        $unsupported['event_type'] = 'payment.created';
        $this->withToken($device['device_token'])->postJson('/api/sync/v1/events', $unsupported)->assertUnprocessable();
        $this->assertDatabaseCount('sync_inbox_events', 1);
    }

    public function test_out_of_order_events_are_durably_stored_but_never_applied(): void
    {
        $owner = $this->owner('moka');
        $scope = $this->createBranchProduct($owner);
        $this->saveOverride($owner, $scope, [
            'name_override' => null, 'description_override' => null,
            'price_override_millimes' => 4300, 'available_override' => true,
        ]);
        $outboxId = (int) DB::table('sync_outbox_events')->where('branch_id', $scope['branch_id'])->value('id');
        $device = $this->provisionDevice($owner, $scope['branch_id']);
        $envelope = $this->outboxEnvelope($outboxId);
        $envelope['event_uuid'] = (string) Str::uuid();
        $envelope['idempotency_key'] = (string) Str::uuid();
        $envelope['base_version'] = 5;
        $envelope['aggregate_version'] = 6;

        $this->withToken($device['device_token'])->postJson('/api/sync/v1/events', $envelope)
            ->assertAccepted()->assertJsonPath('applied', false)->assertJsonPath('sequence_status', 'deferred');
        $this->assertSame(4300, (int) DB::table('branch_product_overrides')->where('branch_id', $scope['branch_id'])
            ->value('price_override_millimes'));
        $this->assertSame('deferred', DB::table('sync_inbox_events')->value('status'));
    }

    public function test_out_of_order_events_are_promoted_when_the_missing_predecessor_arrives(): void
    {
        $owner = $this->owner('moka');
        $scope = $this->createBranchProduct($owner);
        foreach ([4500, 4700] as $price) {
            $this->saveOverride($owner, $scope, [
                'name_override' => null, 'description_override' => null,
                'price_override_millimes' => $price, 'available_override' => true,
            ]);
        }
        $events = DB::table('sync_outbox_events')->where('branch_id', $scope['branch_id'])
            ->orderBy('aggregate_version')->get();
        DB::table('branch_product_overrides')->where('branch_id', $scope['branch_id'])
            ->where('product_id', $scope['product_id'])->update([
                'name_override' => null, 'description_override' => null,
                'price_override_millimes' => null, 'available_override' => null, 'sync_version' => 0,
            ]);
        $device = $this->provisionDevice($owner, $scope['branch_id']);
        $second = $this->outboxEnvelope((int) $events[1]->id);

        $this->withToken($device['device_token'])->postJson('/api/sync/v1/events', $second)
            ->assertAccepted()->assertJsonPath('sequence_status', 'deferred')->assertJsonPath('applied', false);
        $this->assertSame(0, (int) DB::table('sync_inbox_heads')->value('contiguous_version'));

        $first = $this->outboxEnvelope((int) $events[0]->id);
        $this->withToken($device['device_token'])->postJson('/api/sync/v1/events', $first)
            ->assertAccepted()->assertJsonPath('sequence_status', 'contiguous')->assertJsonPath('applied', true);
        $this->assertSame(2, (int) DB::table('sync_inbox_heads')->value('contiguous_version'));
        $this->assertSame(['applied', 'applied'], DB::table('sync_inbox_events')->orderBy('aggregate_version')
            ->pluck('status')->all());
        $this->assertSame(4700, (int) DB::table('branch_product_overrides')->where('branch_id', $scope['branch_id'])
            ->value('price_override_millimes'));

        $this->withToken($device['device_token'])->postJson('/api/sync/v1/events', $second)
            ->assertOk()->assertJsonPath('receipt', 'duplicate')->assertJsonPath('sequence_status', 'contiguous');

        $stale = $first;
        $stale['event_uuid'] = (string) Str::uuid();
        $stale['idempotency_key'] = (string) Str::uuid();
        $this->withToken($device['device_token'])->postJson('/api/sync/v1/events', $stale)
            ->assertAccepted()->assertJsonPath('receipt', 'conflict_pending')
            ->assertJsonPath('sequence_status', 'conflict')->assertJsonPath('applied', false);
        $this->assertDatabaseCount('sync_inbox_events', 3);
        $this->assertDatabaseHas('sync_inbox_conflicts', ['branch_id' => $scope['branch_id'], 'status' => 'pending']);
        $this->withToken($device['device_token'])->postJson('/api/sync/v1/events', $stale)
            ->assertOk()->assertJsonPath('receipt', 'duplicate')->assertJsonPath('sequence_status', 'conflict');
        $this->assertDatabaseCount('sync_inbox_events', 3);
        $this->assertSame(4700, (int) DB::table('branch_product_overrides')->where('branch_id', $scope['branch_id'])
            ->value('price_override_millimes'));
    }

    public function test_contiguous_remote_price_change_applies_only_when_base_version_matches(): void
    {
        $owner = $this->owner('moka');
        $scope = $this->createBranchProduct($owner);
        $this->saveOverride($owner, $scope, [
            'name_override' => null, 'description_override' => null,
            'price_override_millimes' => 4400, 'available_override' => true,
        ]);
        $initialOutboxId = (int) DB::table('sync_outbox_events')->where('branch_id', $scope['branch_id'])->value('id');
        $device = $this->provisionDevice($owner, $scope['branch_id']);
        $this->withToken($device['device_token'])->postJson('/api/sync/v1/events',
            $this->outboxEnvelope($initialOutboxId))->assertAccepted()->assertJsonPath('applied', true);
        $restaurantUuid = (string) DB::table('restaurants')->where('id', $scope['restaurant_id'])->value('sync_uuid');
        $branchUuid = (string) DB::table('restaurant_branches')->where('id', $scope['branch_id'])->value('sync_uuid');
        $productUuid = (string) DB::table('menu_products')->where('id', $scope['product_id'])->value('sync_uuid');
        $encrypted = app(BranchSyncCipher::class)->encrypt($scope['restaurant_id'], $scope['branch_id'],
            (int) $owner->id, [
                'operation' => 'branch_product_override.changed', 'product_uuid' => $productUuid,
                'name_override' => null, 'description_override' => null,
                'price_override_millimes' => 1200, 'available_override' => true,
            ]);
        $envelope = [
            'event_uuid' => (string) Str::uuid(), 'idempotency_key' => (string) Str::uuid(),
            'event_type' => 'branch_product_override.changed', 'schema_version' => 1,
            'restaurant_uuid' => $restaurantUuid, 'branch_uuid' => $branchUuid,
            'aggregate_type' => 'menu_product', 'aggregate_uuid' => $productUuid,
            'base_version' => 1, 'aggregate_version' => 2, 'key_version' => $encrypted['key_version'],
            'nonce' => $encrypted['nonce'], 'payload_ciphertext' => $encrypted['ciphertext'],
            'payload_hash' => $encrypted['payload_hash'],
        ];

        $this->withToken($device['device_token'])->postJson('/api/sync/v1/events', $envelope)
            ->assertAccepted()->assertJsonPath('applied', true);
        $this->assertSame(1200, (int) DB::table('branch_product_overrides')->where('branch_id', $scope['branch_id'])
            ->value('price_override_millimes'));
        $this->assertSame(2, (int) DB::table('branch_product_overrides')->where('branch_id', $scope['branch_id'])
            ->value('sync_version'));
    }

    public function test_conflicts_require_an_assigned_same_restaurant_manager_and_rebase_approved_state(): void
    {
        $owner = $this->owner('moka');
        $scope = $this->createBranchProduct($owner);
        $this->saveOverride($owner, $scope, [
            'name_override' => null, 'description_override' => null,
            'price_override_millimes' => 4400, 'available_override' => true,
        ]);
        $device = $this->provisionDevice($owner, $scope['branch_id']);
        $restaurantUuid = (string) DB::table('restaurants')->where('id', $scope['restaurant_id'])->value('sync_uuid');
        $branchUuid = (string) DB::table('restaurant_branches')->where('id', $scope['branch_id'])->value('sync_uuid');
        $productUuid = (string) DB::table('menu_products')->where('id', $scope['product_id'])->value('sync_uuid');
        $encrypted = app(BranchSyncCipher::class)->encrypt($scope['restaurant_id'], $scope['branch_id'],
            (int) $owner->id, [
                'operation' => 'branch_product_override.changed', 'product_uuid' => $productUuid,
                'name_override' => null, 'description_override' => null,
                'price_override_millimes' => 1200, 'available_override' => true,
            ]);
        $envelope = [
            'event_uuid' => (string) Str::uuid(), 'idempotency_key' => (string) Str::uuid(),
            'event_type' => 'branch_product_override.changed', 'schema_version' => 1,
            'restaurant_uuid' => $restaurantUuid, 'branch_uuid' => $branchUuid,
            'aggregate_type' => 'menu_product', 'aggregate_uuid' => $productUuid,
            'base_version' => 0, 'aggregate_version' => 1, 'key_version' => $encrypted['key_version'],
            'nonce' => $encrypted['nonce'], 'payload_ciphertext' => $encrypted['ciphertext'],
            'payload_hash' => $encrypted['payload_hash'],
        ];

        $this->withToken($device['device_token'])->postJson('/api/sync/v1/events', $envelope)
            ->assertAccepted()->assertJsonPath('receipt', 'conflict_pending');
        $this->assertSame(4400, (int) DB::table('branch_product_overrides')->where('branch_id', $scope['branch_id'])
            ->value('price_override_millimes'));

        $manager = $this->manager($owner);
        $this->asBusiness($manager)->getJson('/api/business/sync/conflicts')->assertOk()
            ->assertJsonPath('conflicts', []);
        $this->asBusiness($owner)->postJson('/api/business/sync/branches/'.$scope['branch_id'].'/approvers', [
            'current_password' => 'not-the-owner-password', 'manager_user_id' => $manager->id,
        ])->assertForbidden();
        $this->assertDatabaseCount('sync_branch_approvers', 0);
        $this->asBusiness($owner)->postJson('/api/business/sync/branches/'.$scope['branch_id'].'/approvers', [
            'current_password' => 'Pack08-owner-pass', 'manager_user_id' => $manager->id,
        ])->assertNoContent();
        $this->assertDatabaseHas('sync_security_events', [
            'restaurant_id' => $scope['restaurant_id'], 'actor_id' => $owner->id,
            'target_user_id' => $manager->id, 'event_type' => 'branch_conflict_approver_assigned',
        ]);

        $conflicts = $this->asBusiness($manager)->getJson('/api/business/sync/conflicts')->assertOk()
            ->assertJsonPath('conflicts.0.event_uuid', $envelope['event_uuid'])
            ->assertJsonPath('conflicts.0.current.version', 1)
            ->assertJsonPath('conflicts.0.current.price_override_millimes', 4400)
            ->assertJsonPath('conflicts.0.incoming.price_override_millimes', 1200);
        $this->assertArrayNotHasKey('payload_ciphertext', $conflicts->json('conflicts.0'));
        $this->assertArrayNotHasKey('wrapped_key', $conflicts->json('conflicts.0'));

        $foreignManager = $this->manager($this->owner('roma'));
        $this->asBusiness($foreignManager)->postJson('/api/business/sync/conflicts/'.$envelope['event_uuid'].'/decision', [
            'decision' => 'approve', 'reviewed_version' => 1,
        ])->assertNotFound();
        $this->saveOverride($owner, $scope, [
            'name_override' => null, 'description_override' => null,
            'price_override_millimes' => 4500, 'available_override' => true,
        ]);
        $this->asBusiness($manager)->postJson('/api/business/sync/conflicts/'.$envelope['event_uuid'].'/decision', [
            'decision' => 'approve', 'reviewed_version' => 1,
        ])->assertStatus(409);
        $this->assertSame('pending', DB::table('sync_inbox_conflicts')->value('status'));
        $this->assertSame(4500, (int) DB::table('branch_product_overrides')->where('branch_id', $scope['branch_id'])
            ->value('price_override_millimes'));

        $this->asBusiness($manager)->postJson('/api/business/sync/conflicts/'.$envelope['event_uuid'].'/decision', [
            'decision' => 'approve', 'reviewed_version' => 2,
        ])->assertOk()->assertJsonPath('resolved_version', 3);
        $this->assertSame(1200, (int) DB::table('branch_product_overrides')->where('branch_id', $scope['branch_id'])
            ->value('price_override_millimes'));
        $this->assertSame(3, (int) DB::table('branch_product_overrides')->where('branch_id', $scope['branch_id'])
            ->value('sync_version'));
        $this->assertDatabaseHas('sync_conflict_decisions', [
            'event_uuid' => $envelope['event_uuid'], 'actor_id' => $manager->id,
            'decision' => 'approve', 'reviewed_version' => 2, 'resolved_version' => 3,
        ]);
        $this->assertDatabaseHas('sync_security_events', [
            'restaurant_id' => $scope['restaurant_id'], 'actor_id' => $manager->id,
            'event_type' => 'branch_sync_conflict_approved',
        ]);
        $this->assertDatabaseHas('sync_outbox_events', [
            'branch_id' => $scope['branch_id'], 'aggregate_uuid' => $productUuid,
            'base_version' => 2, 'aggregate_version' => 3,
        ]);
        $this->asBusiness($manager)->postJson('/api/business/sync/conflicts/'.$envelope['event_uuid'].'/decision', [
            'decision' => 'approve', 'reviewed_version' => 2,
        ])->assertStatus(409);
        $this->assertSame(1, DB::table('sync_conflict_decisions')->where('event_uuid', $envelope['event_uuid'])->count());

        $this->asBusiness($owner)->deleteJson('/api/business/sync/branches/'.$scope['branch_id'].'/approvers/'.$manager->id, [
            'current_password' => 'Pack08-owner-pass',
        ])->assertNoContent();
        $this->assertDatabaseHas('sync_security_events', [
            'restaurant_id' => $scope['restaurant_id'], 'actor_id' => $owner->id,
            'target_user_id' => $manager->id, 'event_type' => 'branch_conflict_approver_revoked',
        ]);
        $this->assertDatabaseMissing('sync_branch_approvers', [
            'branch_id' => $scope['branch_id'], 'user_id' => $manager->id,
        ]);
    }

    public function test_unassigned_manager_cannot_decide_a_conflict_and_rejection_preserves_local_price(): void
    {
        $owner = $this->owner('moka');
        $scope = $this->createBranchProduct($owner);
        $this->saveOverride($owner, $scope, [
            'name_override' => null, 'description_override' => null,
            'price_override_millimes' => 4400, 'available_override' => true,
        ]);
        $device = $this->provisionDevice($owner, $scope['branch_id']);
        $productUuid = (string) DB::table('menu_products')->where('id', $scope['product_id'])->value('sync_uuid');
        $encrypted = app(BranchSyncCipher::class)->encrypt($scope['restaurant_id'], $scope['branch_id'],
            (int) $owner->id, [
                'operation' => 'branch_product_override.changed', 'product_uuid' => $productUuid,
                'name_override' => null, 'description_override' => null,
                'price_override_millimes' => 1300, 'available_override' => true,
            ]);
        $envelope = [
            'event_uuid' => (string) Str::uuid(), 'idempotency_key' => (string) Str::uuid(),
            'event_type' => 'branch_product_override.changed', 'schema_version' => 1,
            'restaurant_uuid' => DB::table('restaurants')->where('id', $scope['restaurant_id'])->value('sync_uuid'),
            'branch_uuid' => DB::table('restaurant_branches')->where('id', $scope['branch_id'])->value('sync_uuid'),
            'aggregate_type' => 'menu_product', 'aggregate_uuid' => $productUuid,
            'base_version' => 0, 'aggregate_version' => 1, 'key_version' => $encrypted['key_version'],
            'nonce' => $encrypted['nonce'], 'payload_ciphertext' => $encrypted['ciphertext'],
            'payload_hash' => $encrypted['payload_hash'],
        ];
        $this->withToken($device['device_token'])->postJson('/api/sync/v1/events', $envelope)->assertAccepted();

        $manager = $this->manager($owner);
        $this->asBusiness($manager)->postJson('/api/business/sync/conflicts/'.$envelope['event_uuid'].'/decision', [
            'decision' => 'reject', 'reviewed_version' => 1,
        ])->assertNotFound();
        $this->asBusiness($owner)->postJson('/api/business/sync/conflicts/'.$envelope['event_uuid'].'/decision', [
            'decision' => 'reject', 'reviewed_version' => 1,
        ])->assertOk()->assertJsonPath('decision', 'reject');
        $this->assertSame(4400, (int) DB::table('branch_product_overrides')->where('branch_id', $scope['branch_id'])
            ->value('price_override_millimes'));
        $this->assertDatabaseHas('sync_conflict_decisions', [
            'event_uuid' => $envelope['event_uuid'], 'actor_id' => $owner->id, 'decision' => 'reject',
        ]);
        $this->assertDatabaseHas('sync_security_events', [
            'restaurant_id' => $scope['restaurant_id'], 'actor_id' => $owner->id,
            'event_type' => 'branch_sync_conflict_rejected',
        ]);
    }

    public function test_sync_ingestion_rejects_unallowlisted_sensitive_payload_fields(): void
    {
        $owner = $this->owner('moka');
        $scope = $this->createBranchProduct($owner);
        $device = $this->provisionDevice($owner, $scope['branch_id']);
        $restaurantUuid = (string) DB::table('restaurants')->where('id', $scope['restaurant_id'])->value('sync_uuid');
        $branchUuid = (string) DB::table('restaurant_branches')->where('id', $scope['branch_id'])->value('sync_uuid');
        $productUuid = (string) DB::table('menu_products')->where('id', $scope['product_id'])->value('sync_uuid');
        $encrypted = app(BranchSyncCipher::class)->encrypt($scope['restaurant_id'], $scope['branch_id'],
            (int) $owner->id, [
                'operation' => 'branch_product_override.changed', 'product_uuid' => $productUuid,
                'name_override' => null, 'description_override' => null,
                'price_override_millimes' => 1200, 'available_override' => true,
                'password' => 'synthetic-sensitive-value',
            ]);
        $envelope = [
            'event_uuid' => (string) Str::uuid(), 'idempotency_key' => (string) Str::uuid(),
            'event_type' => 'branch_product_override.changed', 'schema_version' => 1,
            'restaurant_uuid' => $restaurantUuid, 'branch_uuid' => $branchUuid,
            'aggregate_type' => 'menu_product', 'aggregate_uuid' => $productUuid,
            'base_version' => 0, 'aggregate_version' => 1, 'key_version' => $encrypted['key_version'],
            'nonce' => $encrypted['nonce'], 'payload_ciphertext' => $encrypted['ciphertext'],
            'payload_hash' => $encrypted['payload_hash'],
        ];

        $response = $this->withToken($device['device_token'])->postJson('/api/sync/v1/events', $envelope)
            ->assertUnprocessable();
        $response->assertDontSee('synthetic-sensitive-value');
        $this->assertDatabaseCount('sync_inbox_events', 0);
        $this->assertDatabaseCount('sync_inbox_conflicts', 0);
    }

    public function test_unreadable_conflict_stays_visible_and_can_be_rejected_without_decryption(): void
    {
        $owner = $this->owner('moka');
        $scope = $this->createBranchProduct($owner);
        $this->saveOverride($owner, $scope, [
            'name_override' => null, 'description_override' => null,
            'price_override_millimes' => 4400, 'available_override' => true,
        ]);
        $device = $this->provisionDevice($owner, $scope['branch_id']);
        $restaurantUuid = (string) DB::table('restaurants')->where('id', $scope['restaurant_id'])->value('sync_uuid');
        $branchUuid = (string) DB::table('restaurant_branches')->where('id', $scope['branch_id'])->value('sync_uuid');
        $productUuid = (string) DB::table('menu_products')->where('id', $scope['product_id'])->value('sync_uuid');
        $encrypted = app(BranchSyncCipher::class)->encrypt($scope['restaurant_id'], $scope['branch_id'],
            (int) $owner->id, [
                'operation' => 'branch_product_override.changed', 'product_uuid' => $productUuid,
                'name_override' => null, 'description_override' => null,
                'price_override_millimes' => 1200, 'available_override' => true,
            ]);
        $eventUuid = (string) Str::uuid();
        $envelope = [
            'event_uuid' => $eventUuid, 'idempotency_key' => (string) Str::uuid(),
            'event_type' => 'branch_product_override.changed', 'schema_version' => 1,
            'restaurant_uuid' => $restaurantUuid, 'branch_uuid' => $branchUuid,
            'aggregate_type' => 'menu_product', 'aggregate_uuid' => $productUuid,
            'base_version' => 0, 'aggregate_version' => 1, 'key_version' => $encrypted['key_version'],
            'nonce' => $encrypted['nonce'], 'payload_ciphertext' => $encrypted['ciphertext'],
            'payload_hash' => $encrypted['payload_hash'],
        ];
        $this->withToken($device['device_token'])->postJson('/api/sync/v1/events', $envelope)
            ->assertAccepted()->assertJsonPath('receipt', 'conflict_pending');

        DB::table('sync_inbox_events')->where('event_uuid', $eventUuid)->update([
            'payload_hash' => str_repeat('0', 64),
        ]);

        $this->asBusiness($owner)->getJson('/api/business/sync/conflicts')->assertOk()
            ->assertJsonPath('conflicts.0.reviewable', false);
        $this->asBusiness($owner)->postJson('/api/business/sync/conflicts/'.$eventUuid.'/decision', [
            'decision' => 'approve', 'reviewed_version' => 1,
        ])->assertUnprocessable();
        $this->asBusiness($owner)->postJson('/api/business/sync/conflicts/'.$eventUuid.'/decision', [
            'decision' => 'reject', 'reviewed_version' => 1,
        ])->assertOk()->assertJsonPath('decision', 'reject');

        $this->assertSame(4400, (int) DB::table('branch_product_overrides')->where('branch_id', $scope['branch_id'])
            ->value('price_override_millimes'));
        $this->assertDatabaseHas('sync_inbox_conflicts', ['status' => 'rejected']);
        $this->assertDatabaseHas('sync_conflict_decisions', ['event_uuid' => $eventUuid, 'decision' => 'reject']);
    }

    public function test_rejecting_a_conflict_keeps_dependent_successors_blocked_until_approval(): void
    {
        $owner = $this->owner('moka');
        $scope = $this->createBranchProduct($owner);
        $this->saveOverride($owner, $scope, [
            'name_override' => null, 'description_override' => null,
            'price_override_millimes' => 4400, 'available_override' => true,
        ]);
        $device = $this->provisionDevice($owner, $scope['branch_id']);
        $restaurantUuid = (string) DB::table('restaurants')->where('id', $scope['restaurant_id'])->value('sync_uuid');
        $branchUuid = (string) DB::table('restaurant_branches')->where('id', $scope['branch_id'])->value('sync_uuid');
        $productUuid = (string) DB::table('menu_products')->where('id', $scope['product_id'])->value('sync_uuid');
        $makeEvent = function (int $base, int $price) use ($owner, $scope, $productUuid, $restaurantUuid, $branchUuid): array {
            $encrypted = app(BranchSyncCipher::class)->encrypt($scope['restaurant_id'], $scope['branch_id'],
                (int) $owner->id, [
                    'operation' => 'branch_product_override.changed', 'product_uuid' => $productUuid,
                    'name_override' => null, 'description_override' => null,
                    'price_override_millimes' => $price, 'available_override' => true,
                ]);

            return [
                'event_uuid' => (string) Str::uuid(), 'idempotency_key' => (string) Str::uuid(),
                'event_type' => 'branch_product_override.changed', 'schema_version' => 1,
                'restaurant_uuid' => $restaurantUuid, 'branch_uuid' => $branchUuid,
                'aggregate_type' => 'menu_product', 'aggregate_uuid' => $productUuid,
                'base_version' => $base, 'aggregate_version' => $base + 1,
                'key_version' => $encrypted['key_version'], 'nonce' => $encrypted['nonce'],
                'payload_ciphertext' => $encrypted['ciphertext'], 'payload_hash' => $encrypted['payload_hash'],
            ];
        };
        $conflictingEvent = $makeEvent(0, 1300);
        $this->withToken($device['device_token'])->postJson('/api/sync/v1/events', $conflictingEvent)->assertAccepted()
            ->assertJsonPath('receipt', 'conflict_pending');
        $successor = $makeEvent(1, 1500);
        $this->withToken($device['device_token'])->postJson('/api/sync/v1/events', $successor)
            ->assertAccepted()->assertJsonPath('sequence_status', 'deferred');

        $this->asBusiness($owner)->postJson('/api/business/sync/conflicts/'.$conflictingEvent['event_uuid'].'/decision', [
            'decision' => 'reject', 'reviewed_version' => 1,
        ])->assertOk();

        $this->assertSame(1, (int) DB::table('sync_inbox_heads')->value('contiguous_version'));
        $this->assertTrue((bool) DB::table('sync_inbox_heads')->value('requires_review'));
        $this->assertDatabaseHas('sync_inbox_events', ['event_uuid' => $successor['event_uuid'], 'status' => 'conflict']);
        $this->assertSame(4400, (int) DB::table('branch_product_overrides')->where('branch_id', $scope['branch_id'])
            ->value('price_override_millimes'));

        $this->asBusiness($owner)->postJson('/api/business/sync/conflicts/'.$successor['event_uuid'].'/decision', [
            'decision' => 'approve', 'reviewed_version' => 1,
        ])->assertOk()->assertJsonPath('resolved_version', 2);
        $this->assertSame(2, (int) DB::table('sync_inbox_heads')->value('contiguous_version'));
        $this->assertFalse((bool) DB::table('sync_inbox_heads')->value('requires_review'));
        $this->assertSame(1500, (int) DB::table('branch_product_overrides')->where('branch_id', $scope['branch_id'])
            ->value('price_override_millimes'));
    }

    public function test_sync_ingestion_rate_limit_is_scoped_to_device(): void
    {
        $owner = $this->owner('moka');
        $scope = $this->createBranchProduct($owner);
        $this->saveOverride($owner, $scope, [
            'name_override' => null, 'description_override' => null,
            'price_override_millimes' => 3900, 'available_override' => true,
        ]);
        $outboxId = (int) DB::table('sync_outbox_events')->where('branch_id', $scope['branch_id'])->value('id');
        $device = $this->provisionDevice($owner, $scope['branch_id']);
        $envelope = $this->outboxEnvelope($outboxId);
        for ($attempt = 0; $attempt < 120; $attempt++) {
            $response = $this->withToken($device['device_token'])->postJson('/api/sync/v1/events', $envelope);
            $this->assertContains($response->getStatusCode(), [202, 200]);
        }
        $this->withToken($device['device_token'])->postJson('/api/sync/v1/events', $envelope)->assertTooManyRequests();
    }

    public function test_dispatch_retries_after_interrupted_ack_with_same_stable_event(): void
    {
        $owner = $this->owner('moka');
        $scope = $this->createBranchProduct($owner);
        $this->saveOverride($owner, $scope, [
            'name_override' => null, 'description_override' => null,
            'price_override_millimes' => 3800, 'available_override' => true,
        ]);
        $branchUuid = (string) DB::table('restaurant_branches')->where('id', $scope['branch_id'])->value('sync_uuid');
        $event = DB::table('sync_outbox_events')->where('branch_id', $scope['branch_id'])->firstOrFail();
        $device = $this->provisionDevice($owner, $scope['branch_id']);
        Http::preventStrayRequests();
        Http::fakeSequence()
            ->push(['error' => 'temporary'], 503)
            ->push(['event_uuid' => $event->event_uuid, 'payload_hash' => $event->payload_hash,
                'receipt' => 'durably_received', 'applied' => false], 202);

        $dispatcher = app(SyncOutboxDispatcher::class);
        $first = $dispatcher->dispatchBranch($branchUuid, $device['device_token'], 'https://sync.example.test');
        $this->assertSame(['sent' => 1, 'acknowledged' => 0, 'retried' => 1], $first);
        $this->assertSame('pending', DB::table('sync_outbox_events')->where('id', $event->id)->value('status'));
        $this->assertSame('remote_rejected', DB::table('sync_outbox_events')->where('id', $event->id)->value('last_error_code'));

        Carbon::setTestNow(now()->addSeconds(16));
        $second = $dispatcher->dispatchBranch($branchUuid, $device['device_token'], 'https://sync.example.test');
        $this->assertSame(['sent' => 1, 'acknowledged' => 1, 'retried' => 0], $second);
        $this->assertSame('acknowledged', DB::table('sync_outbox_events')->where('id', $event->id)->value('status'));
        $this->assertSame(2, Http::recorded(fn () => true)->count());
        Http::assertSent(fn ($request) => $request->url() === 'https://sync.example.test/api/sync/v1/events'
            && $request['event_uuid'] === $event->event_uuid);
    }

    public function test_cloud_pull_queue_is_installation_scoped_and_acknowledgements_are_durable_and_idempotent(): void
    {
        $owner = $this->owner('moka');
        $scope = $this->createBranchProduct($owner);
        $branch = DB::table('restaurant_branches')->where('id', $scope['branch_id'])->firstOrFail();
        $this->assertTrue(Str::isUuid((string) $branch->sync_uuid));
        app(BranchSyncCipher::class)->rotate($scope['restaurant_id'], $scope['branch_id'], (int) $owner->id);
        $event = app(\App\Support\Sync\SyncOutboxService::class)->recordBranchPriceChange(
            $scope['restaurant_id'], $scope['branch_id'], $scope['product_id'], (int) $owner->id,
            0, 1, ['name_override' => null, 'description_override' => null,
                'price_override_millimes' => 5100, 'available_override' => true],
            (string) Str::uuid(), 'group_owner');
        $token = bin2hex(random_bytes(32));
        $installationUuid = (string) Str::uuid();
        DB::table('sync_devices')->insert([
            'device_uuid' => $installationUuid, 'installation_uuid' => $installationUuid,
            'restaurant_id' => $scope['restaurant_id'], 'branch_id' => $scope['branch_id'],
            'authority_branch_id' => $scope['branch_id'], 'created_by' => $owner->id,
            'token_hash' => hash('sha256', $token), 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $first = $this->withToken($token)->getJson('/api/sync/v1/events/pending')->assertOk();
        $this->assertSame($event->event_uuid, $first->json('events.0.event_uuid'));
        $this->assertSame('group_owner', $first->json('events.0.authority_scope'));
        $this->assertSame('processing', DB::table('sync_outbox_events')->where('id', $event->id)->value('status'));
        $wrongInstallationToken = bin2hex(random_bytes(32));
        $this->withToken($wrongInstallationToken)->getJson('/api/sync/v1/events/pending')->assertUnauthorized();

        $ack = $this->withToken($token)->postJson('/api/sync/v1/events/'.$event->event_uuid.'/ack', [
            'payload_hash' => $event->payload_hash,
        ])->assertOk();
        $this->assertTrue($ack->json('acknowledged'));
        $this->assertSame('acknowledged', DB::table('sync_outbox_events')->where('id', $event->id)->value('status'));
        $this->withToken($token)->postJson('/api/sync/v1/events/'.$event->event_uuid.'/ack', [
            'payload_hash' => $event->payload_hash,
        ])->assertOk()->assertJsonPath('duplicate', true);
        $this->withToken($token)->postJson('/api/sync/v1/events/'.$event->event_uuid.'/ack', [
            'payload_hash' => str_repeat('0', 64),
        ])->assertStatus(409);

        $this->withToken($token)->getJson('/api/sync/v1/events/pending')->assertOk()->assertJsonCount(0, 'events');
    }

    public function test_installation_authority_rejects_the_wrong_direction(): void
    {
        $owner = $this->owner('moka');
        $scope = $this->createBranchProduct($owner);
        $this->saveOverride($owner, $scope, [
            'name_override' => null, 'description_override' => null,
            'price_override_millimes' => 4200, 'available_override' => true,
        ]);
        $outboxId = (int) DB::table('sync_outbox_events')->where('branch_id', $scope['branch_id'])->value('id');
        $device = $this->provisionDevice($owner, $scope['branch_id']);
        $envelope = $this->outboxEnvelope($outboxId);
        config(['pack08.installation_role' => 'branch']);
        $this->withToken($device['device_token'])->postJson('/api/sync/v1/events', $envelope)->assertForbidden();
        config(['pack08.installation_role' => 'cloud']);
        $this->withToken($device['device_token'])->postJson('/api/sync/v1/events', $envelope)->assertAccepted();
    }

    public function test_cloud_price_event_compares_with_current_local_version_and_preserves_concurrent_local_changes(): void
    {
        $owner = $this->owner('moka');
        $scope = $this->createBranchProduct($owner);
        $this->saveOverride($owner, $scope, [
            'name_override' => null, 'description_override' => null,
            'price_override_millimes' => 2400, 'available_override' => true,
        ]);
        $current = app(\App\Support\Sync\SyncProductOverrideApplier::class)
            ->stateForProduct($scope['branch_id'], $scope['product_id']);
        $cloudEvent = app(\App\Support\Sync\SyncOutboxService::class)->recordBranchPriceChange(
            $scope['restaurant_id'], $scope['branch_id'], $scope['product_id'], (int) $owner->id,
            1, 2, ['name_override' => null, 'description_override' => null,
                'price_override_millimes' => 2800, 'available_override' => true],
            (string) Str::uuid(), 'group_owner');
        $device = $this->provisionDevice($owner, $scope['branch_id']);
        $envelope = $this->outboxEnvelope((int) $cloudEvent->id);
        config(['pack08.installation_role' => 'branch']);
        $this->withToken($device['device_token'])->postJson('/api/sync/v1/events', $envelope)
            ->assertAccepted()->assertJsonPath('applied', true);
        $this->assertSame($current['version'] + 1, (int) DB::table('branch_product_overrides')
            ->where('branch_id', $scope['branch_id'])->where('product_id', $scope['product_id'])
            ->value('sync_version'));
        $this->assertSame(2800, (int) DB::table('branch_product_overrides')
            ->where('branch_id', $scope['branch_id'])->where('product_id', $scope['product_id'])
            ->value('price_override_millimes'));
        $this->assertSame(2, (int) DB::table('sync_inbox_heads')->where('branch_id', $scope['branch_id'])
            ->value('contiguous_version'));
    }

    public function test_branch_pull_applies_only_cloud_events_and_retries_interrupted_acknowledgements(): void
    {
        $owner = $this->owner('moka');
        $scope = $this->createBranchProduct($owner);
        $branchUuid = (string) DB::table('restaurant_branches')->where('id', $scope['branch_id'])->value('sync_uuid');
        app(BranchSyncCipher::class)->rotate($scope['restaurant_id'], $scope['branch_id'], (int) $owner->id);
        $event = app(\App\Support\Sync\SyncOutboxService::class)->recordBranchPriceChange(
            $scope['restaurant_id'], $scope['branch_id'], $scope['product_id'], (int) $owner->id,
            0, 1, ['name_override' => null, 'description_override' => null,
                'price_override_millimes' => 7300, 'available_override' => true],
            (string) Str::uuid(), 'group_owner');
        $device = $this->provisionDevice($owner, $scope['branch_id']);
        $installationUuid = (string) Str::uuid();
        DB::table('sync_devices')->where('id', DB::table('sync_devices')->where('device_uuid', $device['device_uuid'])->value('id'))
            ->update(['installation_uuid' => $installationUuid]);
        DB::table('sync_installation_secrets')->insert([
            'branch_id' => $scope['branch_id'], 'installation_uuid' => $installationUuid,
            'cloud_url' => 'https://cloud.example.test',
            'device_token_ciphertext' => Crypt::encryptString($device['device_token']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $envelope = $this->outboxEnvelope((int) $event->id);
        $attempt = 0;
        Http::fake(function ($request) use (&$attempt, $event, $envelope) {
            if ($request->url() === 'https://cloud.example.test/api/sync/v1/events/pending?limit=50') {
                return Http::response(['events' => [$envelope]], 200);
            }
            if ($request->url() === 'http://127.0.0.1:8000/api/sync/v1/events') {
                return Http::response([
                    'event_uuid' => $event->event_uuid, 'payload_hash' => $event->payload_hash,
                    'receipt' => 'durably_received', 'applied' => true,
                ], 202);
            }
            if ($request->url() === 'https://cloud.example.test/api/sync/v1/events/'.$event->event_uuid.'/ack') {
                $attempt++;
                if ($attempt === 1) {
                    return Http::response(['error' => 'temporary'], 503);
                }

                return Http::response([
                    'event_uuid' => $event->event_uuid, 'payload_hash' => $event->payload_hash,
                    'acknowledged' => true,
                ], 200);
            }

            throw new \RuntimeException('Unexpected sync URL.');
        });

        $dispatcher = app(\App\Support\Sync\SyncPullDispatcher::class);
        $first = $dispatcher->pullBranch($branchUuid, 'http://127.0.0.1:8000');
        $this->assertSame(['fetched' => 1, 'applied' => 1, 'acknowledged' => 0, 'retried' => 1], $first);
        $second = $dispatcher->pullBranch($branchUuid, 'http://127.0.0.1:8000');
        $this->assertSame(['fetched' => 1, 'applied' => 1, 'acknowledged' => 1, 'retried' => 0], $second);
        $this->assertSame(6, Http::recorded(fn () => true)->count());
        Http::assertSent(fn ($request) => $request->url() === 'http://127.0.0.1:8000/api/sync/v1/events'
            && $request->hasHeader('Authorization', 'Bearer '.$device['device_token'])
            && $request['authority_scope'] === 'group_owner');
    }

    public function test_dispatch_blocks_until_review_after_durable_conflict_receipt(): void
    {
        $owner = $this->owner('moka');
        $scope = $this->createBranchProduct($owner);
        $this->saveOverride($owner, $scope, [
            'name_override' => null, 'description_override' => null,
            'price_override_millimes' => 3800, 'available_override' => true,
        ]);
        $branchUuid = (string) DB::table('restaurant_branches')->where('id', $scope['branch_id'])->value('sync_uuid');
        $event = DB::table('sync_outbox_events')->where('branch_id', $scope['branch_id'])->firstOrFail();
        $device = $this->provisionDevice($owner, $scope['branch_id']);
        Http::fake(['https://sync.example.test/*' => Http::response([
            'event_uuid' => $event->event_uuid, 'payload_hash' => $event->payload_hash,
            'receipt' => 'conflict_pending', 'sequence_status' => 'conflict', 'applied' => false,
        ], 202)]);

        $result = app(SyncOutboxDispatcher::class)->dispatchBranch(
            $branchUuid, $device['device_token'], 'https://sync.example.test');
        $this->assertSame(['sent' => 1, 'acknowledged' => 0, 'retried' => 1], $result);
        $this->assertDatabaseHas('sync_outbox_events', [
            'id' => $event->id, 'status' => 'blocked', 'last_error_code' => 'remote_conflict',
            'next_attempt_at' => null,
        ]);

        Carbon::setTestNow(now()->addHours(2));
        $this->assertSame(['sent' => 0, 'acknowledged' => 0, 'retried' => 0],
            app(SyncOutboxDispatcher::class)->dispatchBranch(
                $branchUuid, $device['device_token'], 'https://sync.example.test'));
        $this->assertSame(1, Http::recorded(fn () => true)->count());
    }

    public function test_conflicting_remote_event_is_blocked_for_review_instead_of_retried_or_overwritten(): void
    {
        $owner = $this->owner('moka');
        $scope = $this->createBranchProduct($owner);
        $this->saveOverride($owner, $scope, [
            'name_override' => null, 'description_override' => null,
            'price_override_millimes' => 3900, 'available_override' => true,
        ]);
        $branchUuid = (string) DB::table('restaurant_branches')->where('id', $scope['branch_id'])->value('sync_uuid');
        $event = DB::table('sync_outbox_events')->where('branch_id', $scope['branch_id'])->firstOrFail();
        $device = $this->provisionDevice($owner, $scope['branch_id']);
        Http::fake(['https://sync.example.test/*' => Http::response(['error' => 'conflict'], 409)]);

        $dispatcher = app(SyncOutboxDispatcher::class);
        $result = $dispatcher->dispatchBranch($branchUuid, $device['device_token'], 'https://sync.example.test');
        $this->assertSame(['sent' => 1, 'acknowledged' => 0, 'retried' => 1], $result);
        $stored = DB::table('sync_outbox_events')->where('id', $event->id)->firstOrFail();
        $this->assertSame('blocked', $stored->status);
        $this->assertSame('remote_conflict', $stored->last_error_code);
        $this->assertNull($stored->next_attempt_at);

        Carbon::setTestNow(now()->addHours(3));
        $this->assertSame(['sent' => 0, 'acknowledged' => 0, 'retried' => 0],
            $dispatcher->dispatchBranch($branchUuid, $device['device_token'], 'https://sync.example.test'));
        $this->assertSame(3900, (int) DB::table('branch_product_overrides')->where('branch_id', $scope['branch_id'])
            ->value('price_override_millimes'));
    }

    public function test_dispatch_does_not_follow_redirects_with_device_authorization(): void
    {
        $owner = $this->owner('moka');
        $scope = $this->createBranchProduct($owner);
        $this->saveOverride($owner, $scope, [
            'name_override' => null, 'description_override' => null,
            'price_override_millimes' => 3900, 'available_override' => true,
        ]);
        $branchUuid = (string) DB::table('restaurant_branches')->where('id', $scope['branch_id'])->value('sync_uuid');
        $event = DB::table('sync_outbox_events')->where('branch_id', $scope['branch_id'])->firstOrFail();
        $device = $this->provisionDevice($owner, $scope['branch_id']);
        $allowRedirects = null;
        Http::fake(function ($request, array $options) use (&$allowRedirects) {
            $allowRedirects = $options['allow_redirects'] ?? null;

            return Http::response('', 302, ['Location' => 'https://attacker.example.test/capture']);
        });

        $result = app(SyncOutboxDispatcher::class)->dispatchBranch(
            $branchUuid, $device['device_token'], 'https://sync.example.test');

        $this->assertSame(['sent' => 1, 'acknowledged' => 0, 'retried' => 1], $result);
        $this->assertSame('blocked', DB::table('sync_outbox_events')->where('id', $event->id)->value('status'));
        $this->assertFalse($allowRedirects);
        $this->assertSame(1, Http::recorded(fn () => true)->count());
    }

    public function test_dispatch_rejects_cloud_urls_with_embedded_credentials_or_query_values(): void
    {
        $owner = $this->owner('moka');
        $scope = $this->createBranchProduct($owner);
        $this->saveOverride($owner, $scope, [
            'name_override' => null, 'description_override' => null,
            'price_override_millimes' => 3900, 'available_override' => true,
        ]);
        $branchUuid = (string) DB::table('restaurant_branches')->where('id', $scope['branch_id'])->value('sync_uuid');
        $device = $this->provisionDevice($owner, $scope['branch_id']);
        Http::preventStrayRequests();
        $this->expectException(HttpException::class);

        app(SyncOutboxDispatcher::class)->dispatchBranch(
            $branchUuid, $device['device_token'], 'https://sync.example.test/?credential=synthetic');
    }

    public function test_dispatch_recovers_after_network_disconnection(): void
    {
        $owner = $this->owner('moka');
        $scope = $this->createBranchProduct($owner);
        $this->saveOverride($owner, $scope, [
            'name_override' => null, 'description_override' => null,
            'price_override_millimes' => 3900, 'available_override' => true,
        ]);
        $branchUuid = (string) DB::table('restaurant_branches')->where('id', $scope['branch_id'])->value('sync_uuid');
        $event = DB::table('sync_outbox_events')->where('branch_id', $scope['branch_id'])->firstOrFail();
        $device = $this->provisionDevice($owner, $scope['branch_id']);
        $connected = false;
        Http::fake(function () use (&$connected, $event) {
            if (! $connected) {
                throw new ConnectionException('simulated offline network');
            }

            return Http::response([
                'event_uuid' => $event->event_uuid, 'payload_hash' => $event->payload_hash,
                'receipt' => 'durably_received', 'applied' => false,
            ], 202);
        });

        $first = app(SyncOutboxDispatcher::class)->dispatchBranch(
            $branchUuid, $device['device_token'], 'https://sync.example.test');
        $this->assertSame(['sent' => 1, 'acknowledged' => 0, 'retried' => 1], $first);
        $this->assertSame('connection_failed', DB::table('sync_outbox_events')->where('id', $event->id)->value('last_error_code'));

        Carbon::setTestNow(now()->addSeconds(16));
        $connected = true;
        $second = app(SyncOutboxDispatcher::class)->dispatchBranch(
            $branchUuid, $device['device_token'], 'https://sync.example.test');
        $this->assertSame(['sent' => 1, 'acknowledged' => 1, 'retried' => 0], $second);
        $this->assertSame('acknowledged', DB::table('sync_outbox_events')->where('id', $event->id)->value('status'));
    }

    public function test_key_rotation_keeps_keys_required_by_pending_events(): void
    {
        $owner = $this->owner('moka');
        $scope = $this->createBranchProduct($owner);
        $this->saveOverride($owner, $scope, [
            'name_override' => null, 'description_override' => null,
            'price_override_millimes' => 3800, 'available_override' => true,
        ]);
        $cipher = app(BranchSyncCipher::class);
        $version = $cipher->rotate($scope['restaurant_id'], $scope['branch_id'], (int) $owner->id);
        $this->assertSame(2, $version);
        $this->assertDatabaseHas('sync_security_events', [
            'restaurant_id' => $scope['restaurant_id'], 'branch_id' => $scope['branch_id'],
            'actor_id' => $owner->id, 'event_type' => 'branch_key_rotated',
        ]);
        $this->assertDatabaseCount('sync_branch_keys', 2);
        $this->assertDatabaseHas('sync_branch_keys', ['branch_id' => $scope['branch_id'],
            'key_version' => 1, 'active' => false, 'active_branch_id' => null]);
        $this->assertDatabaseHas('sync_branch_keys', ['branch_id' => $scope['branch_id'],
            'key_version' => 2, 'active' => true, 'active_branch_id' => $scope['branch_id']]);
        $keyRing = $cipher->enrollmentKeyRing($scope['restaurant_id'], $scope['branch_id'], (int) $owner->id);
        $this->assertSame([1, 2], array_column($keyRing['key_ring'], 'version'));
        $this->assertSame(2, $keyRing['active_key_version']);
    }

    public function test_enrolled_key_rotation_uses_encrypted_retry_outbox_and_remote_revocation(): void
    {
        $owner = $this->owner('moka');
        $scope = $this->createBranchProduct($owner);
        $installation = $this->attachSyntheticCloudEnrollment($owner, $scope);
        $branchUuid = (string) DB::table('restaurant_branches')->where('id', $scope['branch_id'])->value('sync_uuid');

        $this->asBusiness($owner)->postJson('/api/business/sync/branches/'.$scope['branch_id'].'/rotate-key', [
            'current_password' => 'Pack08-owner-pass',
        ])->assertOk()->assertJsonPath('cloud_distribution_pending', true)->assertJsonPath('key_version', 1);
        $keyEvent = DB::table('sync_control_outbox_events')->where('branch_id', $scope['branch_id'])
            ->where('event_type', 'key_ring.updated')->firstOrFail();
        $plainPayload = Crypt::decryptString($keyEvent->payload_ciphertext);
        $keyPayload = json_decode($plainPayload, true, 32, JSON_THROW_ON_ERROR);
        $plainKey = $keyPayload['key_ring'][0]['key'];
        $this->assertStringNotContainsString($plainKey, $keyEvent->payload_ciphertext);
        $this->assertSame(hash('sha256', $plainPayload), $keyEvent->payload_hash);

        Http::preventStrayRequests();
        Http::fake(function ($request) {
            return Http::response([
                'event_uuid' => $request['event_uuid'], 'payload_hash' => $request['payload_hash'],
                'acknowledged' => true, 'duplicate' => false,
            ], 202);
        });
        $dispatcher = app(\App\Support\Sync\SyncControlOutboxDispatcher::class);
        $rotationResult = $dispatcher->dispatchBranch($branchUuid);
        $this->assertSame(['sent' => 1, 'acknowledged' => 1, 'retried' => 0], $rotationResult);
        Http::assertSent(fn ($request) => $request->url() === 'http://127.0.0.1:8765/api/sync/v1/keys'
            && $request->hasHeader('Authorization', 'Bearer '.$installation['device_token']));
        $this->assertSame('acknowledged', DB::table('sync_control_outbox_events')->where('id', $keyEvent->id)->value('status'));

        $this->asBusiness($owner)->postJson('/api/business/sync/devices/'.$installation['installation_uuid'].'/revoke', [
            'current_password' => 'Pack08-owner-pass',
        ])->assertNoContent();
        $revokeEvent = DB::table('sync_control_outbox_events')->where('branch_id', $scope['branch_id'])
            ->where('event_type', 'device.revoked')->firstOrFail();
        $revokeResult = $dispatcher->dispatchBranch($branchUuid);
        $this->assertSame(['sent' => 1, 'acknowledged' => 1, 'retried' => 0], $revokeResult);
        $this->assertSame('revoked', DB::table('sync_devices')->where('installation_uuid', $installation['installation_uuid'])
            ->value('status'));
        $this->assertSame('', Crypt::decryptString(DB::table('sync_installation_secrets')
            ->where('branch_id', $scope['branch_id'])->value('device_token_ciphertext')));
        $this->assertDatabaseHas('sync_control_outbox_events', ['id' => $revokeEvent->id, 'status' => 'acknowledged']);
        $this->assertDatabaseHas('sync_security_events', [
            'device_uuid' => $installation['installation_uuid'], 'event_type' => 'device_revoked',
        ]);
        if (function_exists('sodium_memzero')) {
            sodium_memzero($plainPayload);
        }
    }

    public function test_cloud_key_ring_install_is_versioned_idempotent_and_installation_scoped(): void
    {
        $owner = $this->owner('moka');
        $scope = $this->createBranchProduct($owner);
        $installation = $this->attachSyntheticCloudEnrollment($owner, $scope);
        $keyOne = random_bytes(32);
        $keyTwo = random_bytes(32);
        DB::table('sync_branch_keys')->insert([
            'restaurant_id' => $scope['restaurant_id'], 'branch_id' => $scope['branch_id'],
            'active_branch_id' => $scope['branch_id'], 'key_version' => 1,
            'wrapped_key' => Crypt::encryptString(base64_encode($keyOne)), 'active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $ring = [
            ['version' => 1, 'key' => base64_encode($keyOne)],
            ['version' => 2, 'key' => base64_encode($keyTwo)],
        ];
        $payload = [
            'event_uuid' => (string) Str::uuid(), 'installation_uuid' => $installation['installation_uuid'],
            'active_key_version' => 2, 'key_ring' => $ring,
        ];
        $payload['payload_hash'] = hash('sha256', json_encode([
            'installation_uuid' => $payload['installation_uuid'], 'active_key_version' => 2,
            'key_ring' => $ring,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        $this->withToken($installation['device_token'])->postJson('/api/sync/v1/keys', $payload)
            ->assertAccepted()->assertJsonPath('acknowledged', true);
        $this->assertSame(2, (int) DB::table('sync_branch_keys')->where('branch_id', $scope['branch_id'])
            ->where('active', true)->value('key_version'));
        $this->withToken($installation['device_token'])->postJson('/api/sync/v1/keys', $payload)
            ->assertOk()->assertJsonPath('duplicate', true);
        $this->assertDatabaseCount('sync_control_inbox_events', 1);
        $this->assertDatabaseHas('sync_control_inbox_events', [
            'event_uuid' => $payload['event_uuid'], 'event_type' => 'key_ring.updated',
            'payload_hash' => $payload['payload_hash'],
        ]);

        $foreign = $this->createBranchProduct($this->owner('roma'));
        $foreignInstallation = $this->attachSyntheticCloudEnrollment($this->owner('roma'), $foreign);
        $this->withToken($foreignInstallation['device_token'])->postJson('/api/sync/v1/keys', $payload)->assertForbidden();
        $this->assertDatabaseCount('sync_control_inbox_events', 1);

        $conflicting = $payload;
        $conflicting['event_uuid'] = (string) Str::uuid();
        $conflicting['key_ring'][1]['key'] = base64_encode(random_bytes(32));
        $conflicting['payload_hash'] = hash('sha256', json_encode([
            'installation_uuid' => $conflicting['installation_uuid'], 'active_key_version' => 2,
            'key_ring' => $conflicting['key_ring'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $this->withToken($installation['device_token'])->postJson('/api/sync/v1/keys', $conflicting)->assertStatus(409);
        $this->assertSame(2, (int) DB::table('sync_branch_keys')->where('branch_id', $scope['branch_id'])
            ->where('active', true)->value('key_version'));
    }

    public function test_sync_transport_migration_refuses_destructive_rollback(): void
    {
        $migration = require database_path('migrations/2026_12_11_033601_create_pack08_sync_transport.php');
        try {
            $migration->down();
            $this->fail('Pack 08 sync history must not be removed through rollback.');
        } catch (LogicException) {
            $this->assertTrue(DB::getSchemaBuilder()->hasTable('sync_outbox_events'));
            $this->assertTrue(DB::getSchemaBuilder()->hasTable('sync_inbox_events'));
        }
    }
}
