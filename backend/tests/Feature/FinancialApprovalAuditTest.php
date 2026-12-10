<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\FinancialAudit;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class FinancialApprovalAuditTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null, 'cache.default' => 'array']);
        DB::purge('sqlite');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->artisan('migrate', ['--database' => 'sqlite'])->assertSuccessful();
        Artisan::call('db:seed', ['--class' => 'Database\\Seeders\\RestoFlowDemoSeeder', '--force' => true]);
        // This suite covers the active Phase 1B approval policy. Pack05C-specific
        // tests separately verify the inactive Pack 04 default.
        DB::table('restaurants')->update(['pack05_financial_active' => true]);
    }

    private function userFor(string $slug, string $role, string $email): User
    {
        $restaurantId = (int) DB::table('restaurants')->where('slug', $slug)->value('id');
        $user = User::create(['name' => ucfirst($role), 'email' => $email,
            'password' => Hash::make('Initial-password-123')]);
        $user->restaurant_id = $restaurantId;
        $user->role = $role;
        $user->is_active = true;
        $user->save();
        return $user->fresh();
    }

    private function actingAsBusiness(User $user): void
    {
        $this->withToken($user->createToken('phase-1b-tests', ['business'])->plainTextToken);
        $this->app['auth']->forgetGuards();
    }

    private function movement(int $drawerId, string $kind = 'expense'): array
    {
        return [
            'request_id' => (string) Str::uuid(), 'kind' => $kind,
            'source_drawer_id' => $kind === 'deposit' ? null : $drawerId,
            'target_drawer_id' => $kind === 'deposit' ? $drawerId : null,
            'amount_millimes' => 2500, 'category' => $kind === 'expense' ? 'supplies' : null,
            'reason' => 'Approved business expense',
        ];
    }

    private function drawer(string $slug = 'moka'): int
    {
        return (int) DB::table('cash_drawers')->where('restaurant_id',
            DB::table('restaurants')->where('slug', $slug)->value('id'))->value('id');
    }

    public function test_expense_requires_a_distinct_same_tenant_manager_and_records_approval_identity(): void
    {
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        $manager = $this->userFor('moka', 'manager', 'manager@moka.test');
        $manager->approval_pin_hash = Hash::make('482913');
        $manager->save();
        $this->actingAsBusiness($owner);
        $payload = $this->movement($this->drawer());

        $this->postJson('/api/business/cash/movements', $payload)->assertUnprocessable();
        $this->postJson('/api/business/cash/movements', $payload + [
            'approver_id' => $manager->id, 'approval_pin' => '111111',
        ])->assertForbidden();
        $this->assertDatabaseCount('cash_movements', 0);

        $payload['approver_id'] = $manager->id;
        $payload['approval_pin'] = '482913';
        $funding = $this->movement($this->drawer(), 'deposit');
        $this->postJson('/api/business/cash/movements', $funding)->assertCreated();
        $this->postJson('/api/business/cash/movements', $payload)->assertCreated();
        $movement = DB::table('cash_movements')->where('kind', 'expense')->first();
        $this->assertSame($owner->id, (int) $movement->recorded_by);
        $this->assertSame($manager->id, (int) $movement->approved_by);
        $audit = DB::table('financial_audit_events')->where('event_type', 'cash_movement')
            ->where('subject_id', $movement->id)->first();
        $this->assertSame($owner->id, (int) $audit->actor_id);
        $this->assertSame($manager->id, (int) $audit->approver_id);
        $this->assertSame(2500, (int) $audit->amount_millimes);
        $this->assertStringNotContainsString('482913', $audit->details);
    }

    public function test_cashier_cannot_bypass_approval_or_use_foreign_restaurant_manager(): void
    {
        $cashier = $this->userFor('moka', 'cashier', 'cashier@moka.test');
        $manager = $this->userFor('roma', 'manager', 'manager@roma.test');
        $manager->approval_pin_hash = Hash::make('482913');
        $manager->save();
        $this->actingAsBusiness($cashier);
        $payload = $this->movement($this->drawer());
        $this->postJson('/api/business/cash/movements', $payload)->assertUnprocessable();
        $payload['approver_id'] = $manager->id;
        $payload['approval_pin'] = '482913';
        $foreignResponse = $this->postJson('/api/business/cash/movements', $payload)->assertForbidden();
        $unknown = $this->movement($this->drawer());
        $unknown['approver_id'] = 999999;
        $unknown['approval_pin'] = '482913';
        $unknownResponse = $this->postJson('/api/business/cash/movements', $unknown)->assertForbidden();
        $this->assertSame($foreignResponse->json('message'), $unknownResponse->json('message'));
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public function test_approval_threshold_is_inclusive_and_lower_amounts_follow_policy(): void
    {
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        $manager = $this->userFor('moka', 'manager', 'manager-threshold@moka.test');
        $manager->approval_pin_hash = Hash::make('482913');
        $manager->save();
        DB::table('restaurants')->where('id', $owner->restaurant_id)
            ->update(['financial_approval_threshold_millimes' => 5000]);
        $this->actingAsBusiness($owner);
        $deposit = $this->movement($this->drawer(), 'deposit');
        $deposit['amount_millimes'] = 15000;
        $this->postJson('/api/business/cash/movements', $deposit)->assertCreated();

        $below = $this->movement($this->drawer());
        $below['amount_millimes'] = 4999;
        $this->postJson('/api/business/cash/movements', $below)->assertCreated();

        $atLimit = $this->movement($this->drawer());
        $atLimit['amount_millimes'] = 5000;
        $atLimit['approver_id'] = $manager->id;
        $atLimit['approval_pin'] = '482913';
        $this->postJson('/api/business/cash/movements', $atLimit)->assertCreated();
        $this->assertDatabaseCount('cash_movements', 3);
    }

    public function test_approval_attempts_are_rate_limited(): void
    {
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        $manager = $this->userFor('moka', 'manager', 'manager-rate@moka.test');
        $manager->approval_pin_hash = Hash::make('482913');
        $manager->save();
        $this->actingAsBusiness($owner);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $payload = $this->movement($this->drawer());
            $payload['approver_id'] = $manager->id;
            $payload['approval_pin'] = '111111';
            $this->postJson('/api/business/cash/movements', $payload)->assertForbidden();
        }
        $payload = $this->movement($this->drawer());
        $payload['approver_id'] = $manager->id;
        $payload['approval_pin'] = '482913';
        $this->postJson('/api/business/cash/movements', $payload)->assertStatus(429);
    }

    public function test_several_initiators_share_the_same_target_pin_limit(): void
    {
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        $cashier = $this->userFor('moka', 'cashier', 'cashier-shared-limit@moka.test');
        $manager = $this->userFor('moka', 'manager', 'manager-shared-limit@moka.test');
        $manager->approval_pin_hash = Hash::make('482913');
        $manager->save();
        $this->actingAsBusiness($owner);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $payload = $this->movement($this->drawer());
            $payload['approver_id'] = $manager->id;
            $payload['approval_pin'] = '111111';
            $this->postJson('/api/business/cash/movements', $payload)->assertForbidden();
        }

        $this->actingAsBusiness($cashier);
        $payload = $this->movement($this->drawer());
        $payload['approver_id'] = $manager->id;
        $payload['approval_pin'] = '482913';
        $this->postJson('/api/business/cash/movements', $payload)->assertStatus(429);
    }

    public function test_setting_approval_pin_requires_current_password_and_stores_only_a_hash(): void
    {
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        $owner->password = Hash::make('Owner-current-123');
        $owner->save();
        $this->actingAsBusiness($owner);
        $this->postJson('/api/business/cash/approval-pin', [
            'current_password' => 'wrong-password', 'approval_pin' => '482913',
        ])->assertForbidden();
        $this->postJson('/api/business/cash/approval-pin', [
            'current_password' => 'Owner-current-123', 'approval_pin' => '482913',
        ])->assertNoContent();
        $hash = DB::table('users')->where('id', $owner->id)->value('approval_pin_hash');
        $this->assertNotSame('482913', $hash);
        $this->assertTrue(Hash::check('482913', $hash));
        $this->assertDatabaseHas('financial_audit_events', ['event_type' => 'approval_pin_set']);
        $this->assertStringNotContainsString('482913', DB::table('financial_audit_events')->value('details'));
    }

    public function test_manager_role_change_clears_pin_revokes_tokens_and_audits_change(): void
    {
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        $manager = $this->userFor('moka', 'manager', 'manager-role@moka.test');
        $manager->approval_pin_hash = Hash::make('482913');
        $manager->save();
        $manager->createToken('manager-session', ['business']);
        $this->actingAsBusiness($owner);

        $this->patchJson('/api/business/employees/'.$manager->id, ['role' => 'cashier'])->assertNoContent();
        $manager->refresh();
        $this->assertSame('cashier', $manager->role);
        $this->assertNull($manager->approval_pin_hash);
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $manager->id]);
        $event = DB::table('financial_audit_events')->where('event_type', 'employee_role_changed')->first();
        $this->assertSame('manager', json_decode($event->details, true)['from_role']);
        $this->assertSame('cashier', json_decode($event->details, true)['to_role']);
    }

    public function test_approval_after_manager_deactivation_or_role_change_is_rejected(): void
    {
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        $manager = $this->userFor('moka', 'manager', 'manager-stale-pin@moka.test');
        $manager->approval_pin_hash = Hash::make('482913');
        $manager->save();
        $this->actingAsBusiness($owner);
        $this->patchJson('/api/business/employees/'.$manager->id, ['is_active' => false])->assertNoContent();

        $payload = $this->movement($this->drawer());
        $payload['approver_id'] = $manager->id;
        $payload['approval_pin'] = '482913';
        $this->postJson('/api/business/cash/movements', $payload)->assertForbidden();
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public function test_stale_loaded_actor_and_approver_records_cannot_authorize_a_movement(): void
    {
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        $manager = $this->userFor('moka', 'manager', 'manager-current-row@moka.test');
        $manager->approval_pin_hash = Hash::make('482913');
        $manager->save();
        // Keep the authenticated Eloquent actor in memory while changing the DB
        // row first, approximating a request that was authenticated before a
        // concurrent deactivation committed.
        $this->actingAs($owner, 'sanctum');
        DB::table('users')->where('id', $manager->id)->update(['is_active' => false]);
        $payload = $this->movement($this->drawer());
        $payload['approver_id'] = $manager->id;
        $payload['approval_pin'] = '482913';
        $this->postJson('/api/business/cash/movements', $payload)->assertForbidden();

        DB::table('users')->where('id', $owner->id)->update(['is_active' => false]);
        $deposit = $this->movement($this->drawer(), 'deposit');
        $this->postJson('/api/business/cash/movements', $deposit)->assertForbidden();
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public function test_owner_can_reset_manager_password_with_reauthentication_and_revoke_tokens(): void
    {
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        $owner->password = Hash::make('Owner-current-123');
        $owner->save();
        $manager = $this->userFor('moka', 'manager', 'manager-reset@moka.test');
        $manager->createToken('manager-reset-session', ['business']);
        $this->actingAsBusiness($owner);
        $this->postJson('/api/business/employees/'.$manager->id.'/reset-password', [
            'current_password' => 'wrong-password', 'password' => 'Replacement-password-123',
        ])->assertForbidden();
        $this->postJson('/api/business/employees/'.$manager->id.'/reset-password', [
            'current_password' => 'Owner-current-123', 'password' => 'Replacement-password-123',
        ])->assertNoContent();
        $this->assertTrue(Hash::check('Replacement-password-123', $manager->fresh()->password));
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $manager->id]);
    }

    public function test_financial_write_rolls_back_when_audit_insert_fails(): void
    {
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        $this->actingAsBusiness($owner);
        DB::statement("CREATE TRIGGER reject_financial_audit BEFORE INSERT ON financial_audit_events BEGIN SELECT RAISE(ABORT, 'audit unavailable'); END");
        $this->postJson('/api/business/cash/movements', $this->movement($this->drawer(), 'deposit'))
            ->assertServerError();
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertDatabaseCount('financial_audit_events', 0);
    }

    public function test_audit_unique_key_conflict_fails_and_rolls_back_new_movement(): void
    {
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        $requestId = (string) Str::uuid();
        FinancialAudit::record((int) $owner->restaurant_id, $owner, 'cash_movement',
            'cash_movement', 999, requestId: $requestId, amountMillimes: 2500);
        $this->actingAsBusiness($owner);
        $payload = $this->movement($this->drawer(), 'deposit');
        $payload['request_id'] = $requestId;

        $this->postJson('/api/business/cash/movements', $payload)->assertServerError();
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertDatabaseCount('financial_audit_events', 1);
    }

    public function test_idempotent_financial_retry_creates_only_one_audit_record(): void
    {
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        $this->actingAsBusiness($owner);
        $payload = $this->movement($this->drawer(), 'deposit');
        $this->postJson('/api/business/cash/movements', $payload)->assertCreated();
        $this->postJson('/api/business/cash/movements', $payload)->assertOk()->assertJsonPath('duplicate', true);
        $this->assertDatabaseCount('cash_movements', 1);
        $this->assertDatabaseCount('financial_audit_events', 1);
    }

    public function test_audit_service_only_persists_allowlisted_detail_fields(): void
    {
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        FinancialAudit::record((int) $owner->restaurant_id, $owner, 'approval_pin_set',
            subjectType: 'user', subjectId: (int) $owner->id, details: [
                'user_id' => (int) $owner->id, 'approval_pin' => '482913',
                'password' => 'never-store-this', 'access_token' => 'secret-token',
            ]);
        $details = DB::table('financial_audit_events')->value('details');
        $this->assertSame(['user_id' => $owner->id], json_decode($details, true));
        $this->assertStringNotContainsString('482913', $details);
        $this->assertStringNotContainsString('never-store-this', $details);
        $this->assertStringNotContainsString('secret-token', $details);
    }

    public function test_sensitive_strings_in_operational_reason_are_not_copied_to_audit(): void
    {
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        $this->actingAsBusiness($owner);
        $secretText = 'password=DoNotLog-991122 token=DoNotLog-abcdef PIN=991122';
        $payload = $this->movement($this->drawer(), 'deposit');
        $payload['reason'] = $secretText;
        $this->postJson('/api/business/cash/movements', $payload)->assertCreated();

        $this->assertDatabaseHas('cash_movements', ['reason' => $secretText]);
        $auditDetails = DB::table('financial_audit_events')->value('details');
        $this->assertStringNotContainsString('DoNotLog', $auditDetails);
        $this->assertStringNotContainsString('991122', $auditDetails);
        $this->assertArrayNotHasKey('reason', json_decode($auditDetails, true));
    }

    public function test_audit_view_is_tenant_scoped_and_limited_to_owner_and_manager(): void
    {
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        FinancialAudit::record((int) $owner->restaurant_id, $owner, 'approval_pin_set', details: ['user_id' => $owner->id]);
        $romaOwner = User::where('email', 'roma@restoflow.test')->firstOrFail();
        FinancialAudit::record((int) $romaOwner->restaurant_id, $romaOwner, 'approval_pin_set', details: ['user_id' => $romaOwner->id]);
        $this->actingAsBusiness($owner);
        $this->getJson('/api/business/audit')->assertOk()->assertJsonCount(1, 'data');

        $cashier = $this->userFor('moka', 'cashier', 'cashier-audit@moka.test');
        $this->actingAsBusiness($cashier);
        $this->getJson('/api/business/audit')->assertForbidden();
    }

    public function test_closure_hash_command_reports_corrupt_snapshots_without_modifying_them(): void
    {
        $restaurantId = DB::table('restaurants')->where('slug', 'moka')->value('id');
        $ownerId = User::where('email', 'moka@restoflow.test')->value('id');
        DB::table('business_day_closures')->insert([
            'restaurant_id' => $restaurantId,
            'business_date' => '2026-01-02', 'request_id' => (string) Str::uuid(),
            'starts_at_utc' => now(), 'ends_at_utc' => now(), 'cutoff_time' => '04:00',
            'timezone' => 'Africa/Tunis', 'snapshot' => '{"ok":true}', 'counts' => '{}',
            'discrepancy_reason' => null,
            'snapshot_sha256' => hash('sha256', '{"ok":true}|{}'),
            'closed_by' => $ownerId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $closureId = DB::table('business_day_closures')->insertGetId([
            'restaurant_id' => $restaurantId,
            'business_date' => '2026-01-01', 'request_id' => (string) Str::uuid(),
            'starts_at_utc' => now(), 'ends_at_utc' => now(), 'cutoff_time' => '04:00',
            'timezone' => 'Africa/Tunis', 'snapshot' => '{"ok":true}', 'counts' => '{}',
            'discrepancy_reason' => null, 'snapshot_sha256' => str_repeat('0', 64),
            'closed_by' => $ownerId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $before = DB::table('business_day_closures')->where('id', $closureId)->value('snapshot_sha256');
        $this->artisan('closures:verify-hashes')->assertFailed()
            ->expectsOutputToContain('Valid: 1')->expectsOutputToContain('Invalid: 1');
        $this->assertSame($before, DB::table('business_day_closures')->where('id', $closureId)->value('snapshot_sha256'));
    }

    public function test_closure_hash_command_reports_valid_snapshots_without_modifying_them(): void
    {
        $restaurantId = DB::table('restaurants')->where('slug', 'moka')->value('id');
        $ownerId = User::where('email', 'moka@restoflow.test')->value('id');
        DB::table('business_day_closures')->insert([
            'restaurant_id' => $restaurantId,
            'business_date' => '2026-01-03', 'request_id' => (string) Str::uuid(),
            'starts_at_utc' => now(), 'ends_at_utc' => now(), 'cutoff_time' => '04:00',
            'timezone' => 'Africa/Tunis', 'snapshot' => '{"valid":true}', 'counts' => '{"drawer":1}',
            'discrepancy_reason' => null,
            'snapshot_sha256' => hash('sha256', '{"valid":true}|{"drawer":1}'),
            'closed_by' => $ownerId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $closure = DB::table('business_day_closures')->firstOrFail();
        $before = [$closure->snapshot, $closure->counts, $closure->snapshot_sha256, $closure->updated_at];

        $this->artisan('closures:verify-hashes')->assertSuccessful()
            ->expectsOutputToContain('Closures checked: 1')
            ->expectsOutputToContain('Valid: 1')
            ->expectsOutputToContain('Invalid: 0')
            ->expectsOutputToContain('All closure snapshot hashes are valid.');

        $after = DB::table('business_day_closures')->firstOrFail();
        $this->assertSame($before, [$after->snapshot, $after->counts, $after->snapshot_sha256, $after->updated_at]);
    }

    public function test_financial_migration_refuses_destructive_rollback(): void
    {
        $migration = require database_path('migrations/2026_11_24_010000_add_financial_approvals_and_audit.php');
        try {
            $migration->down();
            $this->fail('The Phase 1B migration must refuse rollback.');
        } catch (\LogicException $exception) {
            $this->assertStringContainsString('forward-only', $exception->getMessage());
        }
        $this->assertTrue(DB::getSchemaBuilder()->hasTable('financial_audit_events'));
    }
}
