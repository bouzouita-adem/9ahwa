<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

final class Pack08GroupOwnerIdentityTest extends TestCase
{
    private const PASSWORD = 'Synthetic-demo-seed-password-42!';

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null, 'cache.default' => 'array',
            'pack08.installation_role' => 'cloud']);
        DB::purge('sqlite');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->artisan('migrate', ['--database' => 'sqlite'])->assertSuccessful();

        $name = 'RESTOFLOW_DEMO_PASSWORD';
        $previous = getenv($name);
        $hadEnv = array_key_exists($name, $_ENV);
        $oldEnv = $_ENV[$name] ?? null;
        $hadServer = array_key_exists($name, $_SERVER);
        $oldServer = $_SERVER[$name] ?? null;
        putenv($name.'='.self::PASSWORD);
        $_ENV[$name] = self::PASSWORD;
        $_SERVER[$name] = self::PASSWORD;
        try {
            Artisan::call('db:seed', ['--class' => 'Database\\Seeders\\RestoFlowDemoSeeder', '--force' => true]);
        } finally {
            $previous === false ? putenv($name) : putenv($name.'='.$previous);
            if ($hadEnv) {
                $_ENV[$name] = $oldEnv;
            } else {
                unset($_ENV[$name]);
            }
            if ($hadServer) {
                $_SERVER[$name] = $oldServer;
            } else {
                unset($_SERVER[$name]);
            }
        }
    }

    private function admin(): User
    {
        return User::query()->where('email', 'admin@restoflow.test')->firstOrFail();
    }

    private function owner(): User
    {
        return User::query()->where('email', 'moka@restoflow.test')->firstOrFail();
    }

    private function withAdmin(User $user): self
    {
        Auth::forgetGuards();

        return $this->withToken($user->createToken('pack08-group-owner-test', ['admin'])->plainTextToken);
    }

    private function createGroup(string $slug): int
    {
        $response = $this->withAdmin($this->admin())->postJson('/api/admin/saas/groups', [
            'name' => 'Synthetic '.$slug, 'slug' => $slug,
        ])->assertCreated();

        return (int) $response->json('group.id');
    }

    private function invite(int $groupId, string $email = 'group-owner@example.invalid'): array
    {
        return $this->withAdmin($this->admin())->postJson('/api/admin/saas/groups/'.$groupId.'/owner-invitations', [
            'current_password' => self::PASSWORD, 'email' => $email,
        ])->assertCreated()->json();
    }

    private function accept(string $token): void
    {
        $this->postJson('/api/group-owner/invitations/accept', [
            'token' => $token, 'name' => 'Synthetic Group Owner',
            'password' => 'Synthetic-new-group-owner-password-88!',
            'password_confirmation' => 'Synthetic-new-group-owner-password-88!',
        ])->assertStatus(201);
    }

    public function test_group_owner_invitation_requires_super_admin_and_fresh_reauthentication(): void
    {
        $groupId = $this->createGroup('group-owner-scope-one');
        $owner = $this->owner();
        $this->withAdmin($owner)->postJson('/api/admin/saas/groups/'.$groupId.'/owner-invitations', [
            'current_password' => self::PASSWORD, 'email' => 'unauthorized@example.invalid',
        ])->assertForbidden();

        $this->withAdmin($this->admin())->postJson('/api/admin/saas/groups/'.$groupId.'/owner-invitations', [
            'current_password' => 'incorrect password', 'email' => 'wrong-password@example.invalid',
        ])->assertForbidden();
        $this->assertDatabaseCount('restaurant_group_owner_invitations', 0);
    }

    public function test_invitation_is_hashed_single_use_and_creates_scoped_group_owner_account(): void
    {
        $groupId = $this->createGroup('group-owner-scope-two');
        $invite = $this->invite($groupId);
        $rawToken = $invite['token'];
        $this->assertSame(64, strlen($rawToken));
        $this->assertDatabaseHas('restaurant_group_owner_invitations', [
            'id' => $invite['invitation']['id'], 'token_hash' => hash('sha256', $rawToken),
            'accepted_at' => null, 'revoked_at' => null,
        ]);
        $this->assertDatabaseMissing('restaurant_group_owner_invitations', ['token_hash' => $rawToken]);

        $this->accept($rawToken);
        $owner = User::query()->where('email', 'group-owner@example.invalid')->firstOrFail();
        $this->assertSame('group_owner', $owner->role);
        $this->assertNull($owner->restaurant_id);
        $this->assertTrue(Hash::check('Synthetic-new-group-owner-password-88!', $owner->password));
        $this->assertDatabaseHas('restaurant_group_owners', ['group_id' => $groupId, 'user_id' => $owner->id]);
        $this->assertDatabaseHas('saas_admin_events', [
            'target_type' => 'group_owner_invite', 'target_id' => $invite['invitation']['id'],
            'event_type' => 'group_owner_accepted',
        ]);

        $this->postJson('/api/login/admin', [
            'email' => $owner->email, 'password' => 'Synthetic-new-group-owner-password-88!',
        ])->assertOk()->assertJsonPath('user.role', 'group_owner');
        $this->withAdmin($owner)->getJson('/api/admin/saas/dashboard')->assertForbidden();

        $this->postJson('/api/group-owner/invitations/accept', [
            'token' => $rawToken, 'name' => 'Replay',
            'password' => 'Synthetic-new-group-owner-password-99!',
            'password_confirmation' => 'Synthetic-new-group-owner-password-99!',
        ])->assertNotFound();
        $this->assertSame(1, User::query()->where('email', $owner->email)->count());
    }

    public function test_group_owner_cannot_view_unassigned_groups_and_expired_invitation_cannot_be_accepted(): void
    {
        $assignedGroup = $this->createGroup('group-owner-assigned');
        $unassignedGroup = $this->createGroup('group-owner-unassigned');
        $invite = $this->invite($assignedGroup);
        $ownerInvitationId = (int) $invite['invitation']['id'];
        DB::table('restaurant_group_owner_invitations')->where('id', $ownerInvitationId)
            ->update(['expires_at' => now()->subSecond()]);

        $this->postJson('/api/group-owner/invitations/accept', [
            'token' => $invite['token'], 'name' => 'Expired',
            'password' => 'Synthetic-expired-password-77!',
            'password_confirmation' => 'Synthetic-expired-password-77!',
        ])->assertNotFound();
        $this->assertDatabaseCount('restaurant_group_owners', 0);

        $validInvite = $this->invite($assignedGroup, 'second-owner@example.invalid');
        $this->accept($validInvite['token']);
        $owner = User::query()->where('email', 'second-owner@example.invalid')->firstOrFail();
        $response = $this->withAdmin($owner)->getJson('/api/group-owner/groups')->assertOk();
        $this->assertSame([$assignedGroup], array_column($response->json('groups'), 'id'));
        $this->assertNotContains($unassignedGroup, array_column($response->json('groups'), 'id'));
    }

    public function test_group_owner_acceptance_is_rate_limited(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/group-owner/invitations/accept', [
                'token' => Str::random(64), 'name' => 'Invalid',
                'password' => 'Synthetic-invalid-password-66!',
                'password_confirmation' => 'Synthetic-invalid-password-66!',
            ])->assertNotFound();
        }

        $this->postJson('/api/group-owner/invitations/accept', [
            'token' => Str::random(64), 'name' => 'Invalid',
            'password' => 'Synthetic-invalid-password-66!',
            'password_confirmation' => 'Synthetic-invalid-password-66!',
        ])->assertTooManyRequests();
    }

    public function test_group_owner_can_create_a_short_lived_tenant_scoped_cloud_enrollment(): void
    {
        $groupId = $this->createGroup('group-owner-sync-enrollment');
        $invite = $this->invite($groupId, 'sync-owner@example.invalid');
        $this->accept($invite['token']);
        $groupOwner = User::query()->where('email', 'sync-owner@example.invalid')->firstOrFail();

        $restaurantId = (int) DB::table('restaurants')->where('slug', 'moka')->value('id');
        $branchUuid = (string) Str::uuid();
        DB::table('restaurants')->where('id', $restaurantId)->update([
            'group_id' => $groupId,
            'sync_uuid' => (string) DB::table('restaurants')->where('id', $restaurantId)->value('sync_uuid'),
        ]);
        $branchId = (int) DB::table('restaurant_branches')->insertGetId([
            'restaurant_id' => $restaurantId, 'name' => 'Synthetic sync branch', 'active' => true,
            'sync_uuid' => $branchUuid, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $plan = DB::table('subscription_plans')->where('slug', 'basic')->firstOrFail();
        DB::table('subscription_plans')->where('id', $plan->id)->update([
            'feature_flags' => json_encode(['offline_sync' => true], JSON_THROW_ON_ERROR),
        ]);
        DB::table('restaurant_subscriptions')->insert([
            'restaurant_id' => $restaurantId, 'plan_id' => $plan->id, 'status' => 'active',
            'period_starts_at' => now()->subDay(), 'period_ends_at' => now()->addYear(),
            'feature_overrides' => json_encode([], JSON_THROW_ON_ERROR), 'created_by' => $this->admin()->id,
            'updated_by' => $this->admin()->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $enrollment = $this->withAdmin($groupOwner)->postJson('/api/group-owner/groups/'.$groupId.'/sync/enrollments', [
            'branch_id' => $branchId, 'current_password' => 'Synthetic-new-group-owner-password-88!',
        ])->assertCreated()->json();
        $this->assertDatabaseMissing('restaurants', ['id' => $restaurantId, 'sync_uuid' => null]);
        $this->assertSame($branchUuid, $enrollment['enrollment']['branch_uuid']);
        $this->assertSame(64, strlen($enrollment['code']));
        $this->assertDatabaseHas('sync_cloud_enrollments', [
            'id' => $enrollment['enrollment']['id'], 'code_hash' => hash('sha256', $enrollment['code']),
        ]);
        $this->assertDatabaseMissing('sync_cloud_enrollments', ['code_hash' => $enrollment['code']]);
        $this->assertDatabaseHas('saas_admin_events', [
            'target_type' => 'sync_enrollment', 'target_id' => $enrollment['enrollment']['id'],
            'event_type' => 'sync_enrollment_created',
        ]);

        $key = base64_encode(random_bytes(32));
        $restaurantUuid = (string) DB::table('restaurants')->where('id', $restaurantId)->value('sync_uuid');
        $this->assertTrue(Str::isUuid($restaurantUuid), 'Enrollment must initialize a stable restaurant sync identity. Observed: '.var_export($restaurantUuid, true));
        $registration = [
            'code' => $enrollment['code'],
            'restaurant_uuid' => $restaurantUuid,
            'branch_uuid' => $branchUuid, 'active_key_version' => 1,
            'key_ring' => [['version' => 1, 'key' => $key]],
        ];
        $first = $this->postJson('/api/sync/v1/enroll', $registration)->assertOk()->json();
        $this->assertDatabaseHas('sync_devices', [
            'installation_uuid' => $first['installation_uuid'], 'status' => 'active',
            'token_hash' => hash('sha256', $first['device_token']),
        ]);
        $wrappedKey = DB::table('sync_branch_keys')->where('branch_id', $branchId)->value('wrapped_key');
        $this->assertNotSame($key, $wrappedKey);
        $this->assertSame($first, $this->postJson('/api/sync/v1/enroll', $registration)->assertOk()->json());

        $replay = $registration;
        $replay['key_ring'][0]['key'] = base64_encode(random_bytes(32));
        $this->postJson('/api/sync/v1/enroll', $replay)->assertStatus(409);
        $crossBranch = $registration;
        $crossBranch['branch_uuid'] = (string) Str::uuid();
        $this->postJson('/api/sync/v1/enroll', $crossBranch)->assertStatus(409);

        $productUuid = (string) Str::uuid();
        DB::table('menu_products')->where('restaurant_id', $restaurantId)->whereNull('sync_uuid')
            ->orderBy('id')->limit(1)->update(['sync_uuid' => $productUuid]);
        $productId = (int) DB::table('menu_products')->where('sync_uuid', $productUuid)->value('id');
        $idempotencyKey = (string) Str::uuid();
        $pricePath = '/api/group-owner/groups/'.$groupId.'/branches/'.$branchId
            .'/products/'.$productUuid.'/price';
        $ownerToken = $groupOwner->createToken('pack08-group-owner-price-test', ['admin'])->plainTextToken;
        $priceRequest = [
            'current_password' => 'Synthetic-new-group-owner-password-88!',
            'expected_version' => 0, 'price_override_millimes' => 6200,
            'idempotency_key' => $idempotencyKey,
        ];
        $this->withToken($ownerToken)->putJson($pricePath, $priceRequest)->assertCreated()
            ->assertJsonPath('version', 1)->assertJsonPath('duplicate', false);
        $centralEvent = DB::table('sync_outbox_events')->where('idempotency_key', $idempotencyKey)->firstOrFail();
        $this->assertSame('group_owner', $centralEvent->authority_scope);
        $this->assertDatabaseHas('sync_inbox_heads', [
            'branch_id' => $branchId, 'aggregate_type' => 'menu_product',
            'aggregate_uuid' => $productUuid, 'contiguous_version' => 1,
        ]);
        $this->assertSame(6200, (int) DB::table('branch_product_overrides')->where('branch_id', $branchId)
            ->where('product_id', $productId)->value('price_override_millimes'));
        $this->assertDatabaseHas('saas_admin_events', [
            'target_type' => 'branch_product_price', 'target_id' => $productId,
            'event_type' => 'group_owner_price_published', 'request_id' => $idempotencyKey,
        ]);
        $this->withToken($ownerToken)->putJson($pricePath, $priceRequest)->assertOk()
            ->assertJsonPath('duplicate', true);
        $priceRequest['price_override_millimes'] = 6300;
        $this->withToken($ownerToken)->putJson($pricePath, $priceRequest)->assertStatus(409);

        $branchCipher = app(\App\Support\Sync\BranchSyncCipher::class);
        $encrypted = $branchCipher->encrypt($restaurantId, $branchId, (int) $groupOwner->id, [
            'operation' => 'branch_product_override.changed', 'product_uuid' => $productUuid,
            'name_override' => null, 'description_override' => null,
            'price_override_millimes' => 6100, 'available_override' => true,
        ]);
        $incoming = [
            'event_uuid' => (string) Str::uuid(), 'idempotency_key' => (string) Str::uuid(),
            'event_type' => 'branch_product_override.changed', 'schema_version' => 1,
            'restaurant_uuid' => $restaurantUuid, 'branch_uuid' => $branchUuid,
            'aggregate_type' => 'menu_product', 'aggregate_uuid' => $productUuid,
            'base_version' => 0, 'aggregate_version' => 1, 'authority_scope' => 'branch',
            'key_version' => $encrypted['key_version'], 'nonce' => $encrypted['nonce'],
            'payload_ciphertext' => $encrypted['ciphertext'], 'payload_hash' => $encrypted['payload_hash'],
        ];
        $this->withToken($first['device_token'])->postJson('/api/sync/v1/events', $incoming)
            ->assertAccepted()->assertJsonPath('receipt', 'conflict_pending');
        $conflicts = $this->withToken($ownerToken)->getJson('/api/group-owner/groups/'.$groupId.'/sync/conflicts')
            ->assertOk();
        $this->assertSame($incoming['event_uuid'], $conflicts->json('conflicts.0.event_uuid'));
        $this->assertTrue($conflicts->json('conflicts.0.reviewable'));
        $decisionPath = '/api/group-owner/groups/'.$groupId.'/sync/conflicts/'.$incoming['event_uuid'].'/decision';
        $decision = ['current_password' => 'Synthetic-new-group-owner-password-88!',
            'decision' => 'approve', 'reviewed_version' => 1];
        $this->withToken($ownerToken)->postJson($decisionPath, $decision)->assertOk()
            ->assertJsonPath('resolved_version', 2)->assertJsonPath('duplicate', false);
        $this->assertSame(6100, (int) DB::table('branch_product_overrides')->where('branch_id', $branchId)
            ->where('product_id', $productId)->value('price_override_millimes'));
        $this->assertDatabaseHas('sync_outbox_events', [
            'branch_id' => $branchId, 'aggregate_uuid' => $productUuid,
            'aggregate_version' => 2, 'authority_scope' => 'group_owner',
        ]);
        $this->withToken($ownerToken)->postJson($decisionPath, $decision)->assertOk()
            ->assertJsonPath('duplicate', true);

        $revokePath = '/api/group-owner/groups/'.$groupId.'/branches/'.$branchId
            .'/installations/'.$first['installation_uuid'].'/revoke';
        $revokePayload = ['current_password' => 'Synthetic-new-group-owner-password-88!'];
        $this->withToken($ownerToken)->postJson($revokePath, $revokePayload)->assertAccepted()
            ->assertJsonPath('revoked', true)->assertJsonPath('duplicate', false);
        $this->assertDatabaseHas('sync_devices', [
            'installation_uuid' => $first['installation_uuid'], 'status' => 'revoked',
        ]);
        $this->withToken($ownerToken)->postJson($revokePath, $revokePayload)->assertOk()
            ->assertJsonPath('duplicate', true);
        $this->assertDatabaseHas('sync_security_events', [
            'device_uuid' => $first['installation_uuid'], 'event_type' => 'group_owner_sync_device_revoked',
        ]);
    }
}
