<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class Pack05ManagerOnboardingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null, 'cache.default' => 'array']);
        DB::purge('sqlite');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->artisan('migrate', ['--database' => 'sqlite'])->assertSuccessful();
        Artisan::call('db:seed', ['--class' => 'Database\\Seeders\\RestoFlowDemoSeeder', '--force' => true]);
        DB::table('users')->whereIn('email', ['moka@restoflow.test', 'roma@restoflow.test'])
            ->update(['password' => Hash::make('Owner-current-123')]);
    }

    private function userFor(string $slug, string $role, string $email): User
    {
        $id = DB::table('restaurants')->where('slug', $slug)->value('id');
        $user = User::create(['name' => ucfirst($role), 'email' => $email,
            'password' => Hash::make('Owner-current-123')]);
        $user->restaurant_id = $id;
        $user->role = $role;
        $user->is_active = true;
        $user->save();
        return $user->fresh();
    }

    private function asBusiness(User $user): void
    {
        $this->withToken($user->createToken('pack05c-tests', ['business'])->plainTextToken);
        $this->app['auth']->forgetGuards();
    }

    private function invite(User $owner, string $email = 'new-manager@moka.test'): array
    {
        $this->asBusiness($owner);
        return $this->postJson('/api/business/manager-invitations', [
            'name' => 'New Manager', 'email' => $email, 'current_password' => 'Owner-current-123',
        ])->assertCreated()->json();
    }

    private function accept(string $rawToken, ?int $restaurantId = null)
    {
        return $this->postJson('/api/business/manager-invitations/accept', array_filter([
            'token' => $rawToken, 'password' => 'Manager-password-123', 'approval_pin' => '384921',
            'restaurant_id' => $restaurantId,
        ], fn ($value) => $value !== null));
    }

    public function test_invitation_is_owner_only_reauthenticated_and_token_is_stored_as_hash(): void
    {
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        $cashier = $this->userFor('moka', 'cashier', 'pack05c-cashier@moka.test');
        $this->asBusiness($cashier);
        $this->postJson('/api/business/manager-invitations', [
            'name' => 'Manager', 'email' => 'denied@moka.test', 'current_password' => 'Owner-current-123',
        ])->assertForbidden();

        $this->asBusiness($owner);
        $this->postJson('/api/business/manager-invitations', [
            'name' => 'Manager', 'email' => 'denied@moka.test', 'current_password' => 'incorrect',
        ])->assertForbidden();
        $this->assertDatabaseMissing('users', ['email' => 'denied@moka.test']);

        $response = $this->postJson('/api/business/manager-invitations', [
            'name' => 'Manager', 'email' => 'invited@moka.test', 'current_password' => 'Owner-current-123',
        ])->assertCreated();
        $raw = $response->json('invitation_token');
        $this->assertIsString($raw);
        $this->assertSame(64, strlen($raw));
        $this->assertArrayNotHasKey('password', $response->json());
        $user = DB::table('users')->where('email', 'invited@moka.test')->first();
        $invite = DB::table('manager_invitations')->where('user_id', $user->id)->first();
        $this->assertSame('manager', $user->role);
        $this->assertFalse((bool) $user->is_active);
        $this->assertNotSame($raw, $invite->token_hash);
        $this->assertSame(hash('sha256', $raw), $invite->token_hash);
        $this->assertFalse(Hash::check('Manager-password-123', $user->password));
        $this->assertDatabaseHas('financial_audit_events', ['event_type' => 'manager_invitation_created']);
        $this->assertStringNotContainsString($raw, DB::table('financial_audit_events')->where('event_type', 'manager_invitation_created')->value('details'));
    }

    public function test_invitation_acceptance_hashes_private_credentials_and_blocks_replay(): void
    {
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        $result = $this->invite($owner);
        // A caller-supplied tenant value is ignored; tenant comes from the hashed invitation record.
        $this->accept($result['invitation_token'], 2)->assertOk()->assertExactJson(['accepted' => true]);
        $manager = User::where('email', 'new-manager@moka.test')->firstOrFail();
        $this->assertTrue((bool) $manager->is_active);
        $this->assertTrue(Hash::check('Manager-password-123', $manager->password));
        $this->assertTrue(Hash::check('384921', $manager->approval_pin_hash));
        $this->assertSame(1, DB::table('manager_invitations')->where('user_id', $manager->id)->whereNotNull('accepted_at')->count());
        $this->assertDatabaseHas('financial_audit_events', ['event_type' => 'manager_invitation_accepted', 'actor_id' => $manager->id]);
        $this->assertDatabaseHas('financial_audit_events', ['event_type' => 'manager_activated', 'actor_id' => $manager->id]);
        $this->assertDatabaseHas('financial_audit_events', ['event_type' => 'approval_pin_set', 'actor_id' => $manager->id]);
        $serialized = DB::table('financial_audit_events')->whereIn('event_type', [
            'manager_invitation_created', 'manager_invitation_accepted', 'manager_activated', 'approval_pin_set',
        ])->get()->toJson();
        foreach (['384921', 'Manager-password-123', $result['invitation_token']] as $secret) {
            $this->assertStringNotContainsString($secret, $serialized);
        }
        $this->accept($result['invitation_token'])->assertNotFound();
    }

    public function test_invitation_expiry_and_tenant_scoping_are_enforced(): void
    {
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        $result = $this->invite($owner, 'expired-manager@moka.test');
        DB::table('manager_invitations')->where('id', $result['id'])->update(['expires_at' => now()->subMinute()]);
        $this->accept($result['invitation_token'])->assertNotFound();
        $roma = User::where('email', 'roma@restoflow.test')->firstOrFail();
        $this->asBusiness($roma);
        $this->getJson('/api/business/manager-invitations')->assertOk()->assertExactJson([]);
        $this->postJson('/api/business/pack05/activate', ['current_password' => 'Owner-current-123'])->assertUnprocessable();
    }

    public function test_activation_requires_accepted_distinct_manager_and_is_audited_once(): void
    {
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        $this->asBusiness($owner);
        $this->postJson('/api/business/pack05/activate', ['current_password' => 'Owner-current-123'])->assertUnprocessable();
        $this->postJson('/api/business/pack05/activate', ['current_password' => 'wrong-password'])->assertForbidden();

        $result = $this->invite($owner);
        $this->accept($result['invitation_token'])->assertOk();
        $this->asBusiness($owner);
        $this->getJson('/api/business/pack05/readiness')->assertOk()->assertJson(['active' => false, 'eligible_manager_count' => 1]);
        DB::unprepared("CREATE TRIGGER fail_pack05_activation BEFORE INSERT ON financial_audit_events WHEN NEW.event_type = 'pack05_financial_activated' BEGIN SELECT RAISE(ABORT, 'simulated audit failure'); END");
        $this->postJson('/api/business/pack05/activate', ['current_password' => 'Owner-current-123'])->assertServerError();
        DB::unprepared('DROP TRIGGER fail_pack05_activation');
        $this->assertFalse((bool) DB::table('restaurants')->where('id', $owner->restaurant_id)->value('pack05_financial_active'));
        $this->postJson('/api/business/pack05/activate', ['current_password' => 'Owner-current-123'])
            ->assertOk()->assertJson(['active' => true, 'already_active' => false]);
        $this->postJson('/api/business/pack05/activate', ['current_password' => 'Owner-current-123'])
            ->assertOk()->assertJson(['active' => true, 'already_active' => true]);
        $this->assertSame(1, DB::table('financial_audit_events')->where('event_type', 'pack05_financial_activated')->count());
    }

    public function test_inactive_restaurant_keeps_pack04_cash_flow_and_active_pack05_requires_approval(): void
    {
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        $drawer = (int) DB::table('cash_drawers')->where('restaurant_id', $owner->restaurant_id)->value('id');
        $this->assertFalse((bool) DB::table('restaurants')->where('id', $owner->restaurant_id)->value('pack05_financial_active'));
        $this->asBusiness($owner);
        $fund = ['request_id' => (string) Str::uuid(), 'kind' => 'deposit', 'target_drawer_id' => $drawer,
            'amount_millimes' => 10000, 'reason' => 'Starting float'];
        $this->postJson('/api/business/cash/movements', $fund)->assertCreated();
        $expense = ['request_id' => (string) Str::uuid(), 'kind' => 'expense', 'source_drawer_id' => $drawer,
            'amount_millimes' => 1000, 'category' => 'supplies', 'reason' => 'Pack four expense'];
        $this->postJson('/api/business/cash/movements', $expense)->assertCreated();
        $manager = $this->userFor('moka', 'manager', 'legacy-manager@moka.test');
        $manager->approval_pin_hash = Hash::make('384921');$manager->save();
        DB::table('restaurants')->where('id', $owner->restaurant_id)->update(['pack05_financial_active' => true]);
        $expense['request_id'] = (string) Str::uuid();
        $this->postJson('/api/business/cash/movements', $expense)->assertUnprocessable();
        $expense['approver_id'] = $manager->id;$expense['approval_pin'] = '384921';
        $this->postJson('/api/business/cash/movements', $expense)->assertCreated();
    }

    public function test_invitation_and_activation_endpoints_are_rate_limited(): void
    {
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        $this->asBusiness($owner);
        $payload = ['name' => 'Rate Manager', 'email' => 'rate-manager@moka.test', 'current_password' => 'Owner-current-123'];
        for ($i = 0; $i < 5; $i++) {
            $response = $this->postJson('/api/business/manager-invitations', $payload);
            $this->assertNotSame(429, $response->status());
        }
        $this->postJson('/api/business/manager-invitations', $payload)->assertStatus(429);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/business/pack05/activate', ['current_password' => 'wrong-password'])->assertForbidden();
        }
        $this->postJson('/api/business/pack05/activate', ['current_password' => 'wrong-password'])->assertStatus(429);
    }

    public function test_pending_manager_cannot_be_activated_or_approve_by_calling_apis(): void
    {
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        $result = $this->invite($owner);
        $pending = User::where('email', 'new-manager@moka.test')->firstOrFail();
        $this->asBusiness($owner);
        $this->patchJson('/api/business/employees/'.$pending->id, ['is_active' => true])->assertUnprocessable();
        $this->postJson('/api/business/employees', ['name' => 'Bypass', 'email' => 'bypass@moka.test',
            'password' => 'Manager-password-123', 'role' => 'manager'])->assertUnprocessable();
        $cashier = $this->userFor('moka', 'cashier', 'promote@moka.test');
        $this->patchJson('/api/business/employees/'.$cashier->id, ['role' => 'manager'])->assertUnprocessable();
        $this->asBusiness($pending);
        $drawer = (int) DB::table('cash_drawers')->where('restaurant_id', $owner->restaurant_id)->value('id');
        $this->postJson('/api/business/cash/movements', [
            'request_id' => (string) Str::uuid(), 'kind' => 'expense', 'source_drawer_id' => $drawer,
            'amount_millimes' => 1000, 'category' => 'supplies', 'reason' => 'Pending approval attempt',
            'approver_id' => $pending->id, 'approval_pin' => '384921',
        ])->assertForbidden();
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertNull(DB::table('manager_invitations')->where('id', $result['id'])->value('accepted_at'));
    }

    public function test_acceptance_and_activation_roll_back_when_audit_insert_fails(): void
    {
        $owner = User::where('email', 'moka@restoflow.test')->firstOrFail();
        $result = $this->invite($owner);
        DB::unprepared("CREATE TRIGGER fail_manager_activation BEFORE INSERT ON financial_audit_events WHEN NEW.event_type = 'manager_activated' BEGIN SELECT RAISE(ABORT, 'simulated audit failure'); END");
        $this->accept($result['invitation_token'])->assertServerError();
        DB::unprepared('DROP TRIGGER fail_manager_activation');
        $manager = User::where('email', 'new-manager@moka.test')->firstOrFail();
        $this->assertFalse((bool) $manager->is_active);
        $this->assertNull($manager->approval_pin_hash);
        $this->assertNull(DB::table('manager_invitations')->where('id', $result['id'])->value('accepted_at'));
        $this->assertDatabaseMissing('financial_audit_events', ['event_type' => 'manager_invitation_accepted', 'subject_id' => $manager->id]);
    }

    public function test_acceptance_attempts_are_rate_limited_without_revealing_token_status(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/business/manager-invitations/accept', [
                'token' => str_repeat((string) $attempt, 64), 'password' => 'Manager-password-123',
                'approval_pin' => '384921',
            ])->assertNotFound();
        }
        $this->postJson('/api/business/manager-invitations/accept', [
            'token' => str_repeat('9', 64), 'password' => 'Manager-password-123',
            'approval_pin' => '384921',
        ])->assertStatus(429);
    }
}
