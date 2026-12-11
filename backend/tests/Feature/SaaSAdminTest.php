<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\SaasEntitlements;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class SaaSAdminTest extends TestCase
{
    private const DEMO_PASSWORD_FIXTURE = 'Synthetic-demo-seed-password-42!';

    private string $demoSeederOutput;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null, 'cache.default' => 'array']);
        DB::purge('sqlite');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->artisan('migrate', ['--database' => 'sqlite'])->assertSuccessful();
        $name = 'RESTOFLOW_DEMO_PASSWORD';
        $previousPassword = getenv($name);
        $hadEnvironmentValue = array_key_exists($name, $_ENV);
        $previousEnvironmentValue = $_ENV[$name] ?? null;
        $hadServerValue = array_key_exists($name, $_SERVER);
        $previousServerValue = $_SERVER[$name] ?? null;
        putenv($name.'='.self::DEMO_PASSWORD_FIXTURE);
        $_ENV[$name] = self::DEMO_PASSWORD_FIXTURE;
        $_SERVER[$name] = self::DEMO_PASSWORD_FIXTURE;

        try {
            Artisan::call('db:seed', ['--class' => 'Database\\Seeders\\RestoFlowDemoSeeder', '--force' => true]);
            $this->demoSeederOutput = Artisan::output();
        } finally {
            if ($previousPassword === false) {
                putenv($name);
            } else {
                putenv($name.'='.$previousPassword);
            }

            if ($hadEnvironmentValue) {
                $_ENV[$name] = $previousEnvironmentValue;
            } else {
                unset($_ENV[$name]);
            }

            if ($hadServerValue) {
                $_SERVER[$name] = $previousServerValue;
            } else {
                unset($_SERVER[$name]);
            }
        }
    }

    public function test_demo_seeder_hashes_passwords_without_printing_them(): void
    {
        $this->assertStringNotContainsString(self::DEMO_PASSWORD_FIXTURE, $this->demoSeederOutput);
        $this->assertStringNotContainsString('Password:', $this->demoSeederOutput);

        $ownerPasswordHash = DB::table('users')->where('email', 'moka@restoflow.test')->value('password');
        $this->assertIsString($ownerPasswordHash);
        $this->assertTrue(Hash::check(self::DEMO_PASSWORD_FIXTURE, $ownerPasswordHash));
    }

    private function user(string $email): User
    {
        return User::query()->where('email', $email)->firstOrFail();
    }

    private function as(User $user, string $ability): self
    {
        Auth::forgetGuards();

        return $this->withToken($user->createToken('saas-test', [$ability])->plainTextToken);
    }

    public function test_only_active_super_admin_can_manage_plan_catalog(): void
    {
        $owner = $this->user('moka@restoflow.test');
        $this->as($owner, 'business')->getJson('/api/admin/saas/plans')->assertForbidden();
        $admin = $this->user('admin@restoflow.test');
        $this->as($admin, 'admin')->getJson('/api/admin/saas/plans')->assertOk()
            ->assertJsonCount(3)->assertJsonFragment(['slug' => 'basic', 'base_price_millimes' => null]);

        $admin->forceFill(['is_active' => false])->save();
        $this->as($admin, 'admin')->getJson('/api/admin/saas/dashboard')->assertForbidden();
    }

    public function test_restaurant_onboarding_applies_safe_zero_day_default_and_audits_without_credentials(): void
    {
        config(['saas.onboarding.default_trial_days' => 0, 'saas.onboarding.default_plan_slug' => 'basic']);
        $admin = $this->user('admin@restoflow.test');
        $password = 'Synthetic-onboard-password-83!';
        $response = $this->as($admin, 'admin')->postJson('/api/admin/restaurants', [
            'name' => 'Onboarding fixture', 'slug' => 'saas-onboarding-fixture',
            'email' => 'onboarding-fixture@example.test', 'password' => $password,
        ])->assertCreated()->assertJsonPath('subscription_status', 'expired');

        $restaurantId = (int) $response->json('id');
        $owner = User::query()->where('email', 'onboarding-fixture@example.test')->firstOrFail();
        $subscription = DB::table('restaurant_subscriptions')->where('restaurant_id', $restaurantId)->firstOrFail();
        $audit = DB::table('saas_admin_events')->where('restaurant_id', $restaurantId)
            ->where('event_type', 'restaurant_onboarded')->firstOrFail();

        $this->assertTrue(Hash::check($password, $owner->password));
        $this->assertSame('expired', $subscription->status);
        $this->assertSame('basic', DB::table('subscription_plans')->where('id', $subscription->plan_id)->value('slug'));
        $this->assertSame((int) $admin->id, (int) $audit->actor_id);
        $this->assertStringNotContainsString($password, (string) $audit->after_state);
        $this->assertStringNotContainsString('onboarding-fixture@example.test', (string) $audit->after_state);
        $this->assertStringNotContainsString($password, $response->getContent());
        $this->assertDatabaseHas('cash_drawers', ['restaurant_id' => $restaurantId, 'is_default' => true]);
        $this->withToken($owner->createToken('saas-default-deny-test', ['business'])->plainTextToken)
            ->getJson('/api/business/printing')->assertForbidden();
    }

    public function test_restaurant_onboarding_uses_only_explicitly_configured_trial_duration(): void
    {
        config(['saas.onboarding.default_trial_days' => 7, 'saas.onboarding.default_plan_slug' => 'basic']);
        $admin = $this->user('admin@restoflow.test');
        $fixedNow = \Illuminate\Support\Carbon::parse('2026-12-01 12:00:00');
        \Illuminate\Support\Carbon::setTestNow($fixedNow);

        try {
            $this->as($admin, 'admin')->postJson('/api/admin/restaurants', [
                'name' => 'Trial fixture', 'slug' => 'saas-trial-fixture',
                'email' => 'trial-fixture@example.test', 'password' => 'Synthetic-trial-password-83!',
            ])->assertCreated()->assertJsonPath('subscription_status', 'trial');

            $subscription = DB::table('restaurant_subscriptions')
                ->where('restaurant_id', DB::table('restaurants')->where('slug', 'saas-trial-fixture')->value('id'))
                ->firstOrFail();
            $this->assertSame('2026-12-08 12:00:00', $subscription->trial_ends_at);
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }

    public function test_restaurant_onboarding_rolls_back_all_records_when_audit_insert_fails(): void
    {
        $admin = $this->user('admin@restoflow.test');
        DB::unprepared("CREATE TRIGGER fail_onboarding_audit BEFORE INSERT ON saas_admin_events BEGIN SELECT RAISE(ABORT, 'synthetic audit failure'); END");

        $this->as($admin, 'admin')->postJson('/api/admin/restaurants', [
            'name' => 'Rollback fixture', 'slug' => 'saas-onboarding-rollback',
            'email' => 'onboarding-rollback@example.test', 'password' => 'Synthetic-rollback-password-83!',
        ])->assertInternalServerError();

        $this->assertDatabaseMissing('restaurants', ['slug' => 'saas-onboarding-rollback']);
        $this->assertDatabaseMissing('users', ['email' => 'onboarding-rollback@example.test']);
        $this->assertDatabaseMissing('restaurant_subscriptions', [
            'restaurant_id' => DB::table('restaurants')->where('slug', 'saas-onboarding-rollback')->value('id'),
        ]);
    }

    public function test_accountant_role_is_denied_by_default_until_a_read_only_policy_exists(): void
    {
        $owner = $this->user('moka@restoflow.test');
        $accountant = User::create([
            'name' => 'Synthetic accountant', 'email' => 'accountant@example.test',
            'password' => Hash::make('Synthetic-accountant-password-83!'),
            'role' => 'accountant', 'restaurant_id' => $owner->restaurant_id, 'is_active' => true,
        ]);

        $this->postJson('/api/login/business', [
            'email' => $accountant->email, 'password' => 'Synthetic-accountant-password-83!',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertSame(0, $accountant->tokens()->count());
    }

    public function test_subscription_update_is_idempotent_audited_and_enforces_feature_flags(): void
    {
        $admin = $this->user('admin@restoflow.test');
        $owner = $this->user('moka@restoflow.test');
        $restaurantId = (int) DB::table('restaurants')->where('slug', 'moka')->value('id');
        $plan = DB::table('subscription_plans')->where('slug', 'basic')->firstOrFail();
        $this->as($admin, 'admin')->patchJson('/api/admin/saas/plans/'.$plan->id, [
            'name' => 'Basic', 'slug' => 'basic', 'description' => null, 'base_price_millimes' => 50000,
            'feature_flags' => ['thermal_printing' => true, 'multi_branch' => false], 'active' => true,
        ])->assertOk();

        $payload = [
            'request_id' => (string) Str::uuid(), 'plan_id' => (int) $plan->id,
            'custom_price_millimes' => 42000, 'feature_overrides' => [], 'status' => 'active',
            'trial_ends_at' => null, 'period_starts_at' => now()->subDay()->toDateTimeString(),
            'period_ends_at' => now()->addMonth()->toDateTimeString(),
        ];
        $this->as($admin, 'admin')->putJson('/api/admin/saas/restaurants/'.$restaurantId.'/subscription', $payload)
            ->assertOk()->assertJsonPath('duplicate', false)->assertJsonPath('subscription.status', 'active')
            ->assertJsonPath('subscription.custom_price_millimes', 42000);
        $this->as($admin, 'admin')->putJson('/api/admin/saas/restaurants/'.$restaurantId.'/subscription', $payload)
            ->assertOk()->assertJsonPath('duplicate', true);
        $this->assertSame(1, DB::table('saas_admin_events')->where('restaurant_id', $restaurantId)
            ->where('target_type', 'subscription')->count());

        $conflict = $payload;
        $conflict['custom_price_millimes'] = 43000;
        $this->as($admin, 'admin')->putJson('/api/admin/saas/restaurants/'.$restaurantId.'/subscription', $conflict)
            ->assertStatus(409);

        $this->as($owner, 'business')->getJson('/api/business/printing')->assertOk();
        $this->as($owner, 'business')->postJson('/api/business/printing/branches', ['name' => 'Denied by plan'])
            ->assertForbidden();
        $branchId = (int) DB::table('restaurant_branches')->insertGetId([
            'restaurant_id' => $restaurantId, 'name' => 'Existing synthetic branch', 'active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $table = DB::table('dining_tables')->where('restaurant_id', $restaurantId)->firstOrFail();
        DB::table('dining_tables')->where('id', $table->id)->update(['branch_id' => $branchId]);
        $this->getJson('/api/menu/'.$table->qr_token)->assertForbidden();
        $this->as($owner, 'business')->postJson('/api/business/tables', ['name' => 'Legacy global table'])
            ->assertCreated();

        $cancelled = $payload;
        $cancelled['request_id'] = (string) Str::uuid();
        $cancelled['status'] = 'cancelled';
        $this->as($admin, 'admin')->putJson('/api/admin/saas/restaurants/'.$restaurantId.'/subscription', $cancelled)
            ->assertOk();
        $this->as($owner, 'business')->getJson('/api/business/printing')->assertOk();
        DB::table('restaurant_subscriptions')->where('restaurant_id', $restaurantId)
            ->update(['period_ends_at' => now()->subMinute()]);
        $this->as($owner, 'business')->getJson('/api/business/printing')->assertForbidden();
    }

    public function test_unassigned_legacy_restaurants_keep_optional_feature_access(): void
    {
        $owner = $this->user('moka@restoflow.test');
        $this->as($owner, 'business')->postJson('/api/business/printing/branches', ['name' => 'Legacy branch'])
            ->assertCreated();
        $this->as($owner, 'business')->getJson('/api/business/printing')->assertOk();
        $this->assertDatabaseMissing('restaurant_subscriptions', [
            'restaurant_id' => DB::table('restaurants')->where('slug', 'moka')->value('id'),
        ]);
    }

    public function test_active_feature_access_waits_until_the_period_start(): void
    {
        $admin = $this->user('admin@restoflow.test');
        $owner = $this->user('moka@restoflow.test');
        $restaurantId = (int) DB::table('restaurants')->where('slug', 'moka')->value('id');
        $planId = (int) DB::table('subscription_plans')->where('slug', 'basic')->value('id');
        DB::table('subscription_plans')->where('id', $planId)->update([
            'feature_flags' => json_encode(['thermal_printing' => true], JSON_THROW_ON_ERROR),
        ]);

        $this->as($admin, 'admin')->putJson('/api/admin/saas/restaurants/'.$restaurantId.'/subscription', [
            'request_id' => (string) Str::uuid(), 'plan_id' => $planId, 'custom_price_millimes' => null,
            'feature_overrides' => [], 'status' => 'active', 'trial_ends_at' => null,
            'period_starts_at' => now()->addDay()->toDateTimeString(),
            'period_ends_at' => now()->addMonth()->toDateTimeString(),
        ])->assertOk();

        $this->as($owner, 'business')->getJson('/api/business/printing')->assertForbidden();
    }

    public function test_optional_features_keep_legacy_behavior_before_saas_migration(): void
    {
        Schema::dropIfExists('restaurant_subscriptions');
        $restaurantId = (int) DB::table('restaurants')->where('slug', 'moka')->value('id');

        SaasEntitlements::requireFeature($restaurantId, 'thermal_printing');

        $this->assertFalse(Schema::hasTable('restaurant_subscriptions'));
    }

    public function test_expiry_command_changes_status_once_and_records_system_event(): void
    {
        $restaurantId = (int) DB::table('restaurants')->where('slug', 'moka')->value('id');
        $planId = (int) DB::table('subscription_plans')->where('slug', 'basic')->value('id');
        DB::table('restaurant_subscriptions')->insert([
            'restaurant_id' => $restaurantId, 'plan_id' => $planId, 'status' => 'trial',
            'trial_ends_at' => now()->subMinute(), 'feature_overrides' => '{}',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        Artisan::call('subscriptions:expire');
        Artisan::call('subscriptions:expire');

        $this->assertSame('expired', DB::table('restaurant_subscriptions')->where('restaurant_id', $restaurantId)->value('status'));
        $this->assertSame(1, DB::table('saas_admin_events')->where('restaurant_id', $restaurantId)
            ->where('event_type', 'subscription_expired')->count());
        $this->assertNull(DB::table('saas_admin_events')->where('restaurant_id', $restaurantId)
            ->where('event_type', 'subscription_expired')->value('actor_id'));
    }

    public function test_subscription_change_rolls_back_when_audit_event_insert_fails(): void
    {
        $admin = $this->user('admin@restoflow.test');
        $restaurantId = (int) DB::table('restaurants')->where('slug', 'moka')->value('id');
        $planId = (int) DB::table('subscription_plans')->where('slug', 'basic')->value('id');
        DB::unprepared("CREATE TRIGGER fail_saas_audit BEFORE INSERT ON saas_admin_events BEGIN SELECT RAISE(ABORT, 'synthetic audit failure'); END");

        $this->as($admin, 'admin')->putJson('/api/admin/saas/restaurants/'.$restaurantId.'/subscription', [
            'request_id' => (string) Str::uuid(), 'plan_id' => $planId, 'custom_price_millimes' => null,
            'feature_overrides' => [], 'status' => 'trial', 'trial_ends_at' => now()->addDays(7)->toDateTimeString(),
            'period_starts_at' => null, 'period_ends_at' => null,
        ])->assertStatus(500);

        $this->assertDatabaseMissing('restaurant_subscriptions', ['restaurant_id' => $restaurantId]);
        $this->assertDatabaseMissing('saas_admin_events', ['restaurant_id' => $restaurantId]);
    }

    public function test_group_reports_are_super_admin_only_and_aggregate_only_member_payments(): void
    {
        $admin = $this->user('admin@restoflow.test');
        $owner = $this->user('moka@restoflow.test');
        $mokaId = (int) DB::table('restaurants')->where('slug', 'moka')->value('id');
        $romaId = (int) DB::table('restaurants')->where('slug', 'roma')->value('id');
        $groupId = $this->as($admin, 'admin')->postJson('/api/admin/saas/groups', [
            'name' => 'Synthetic group', 'slug' => 'synthetic-group',
        ])->assertCreated()->json('group.id');

        $this->as($owner, 'business')->getJson('/api/admin/saas/groups')->assertForbidden();
        $this->as($admin, 'admin')->putJson('/api/admin/saas/groups/'.$groupId.'/members', [
            'restaurant_ids' => [$mokaId],
        ])->assertOk();

        $now = now();
        $mokaTable = DB::table('dining_tables')->where('restaurant_id', $mokaId)->value('id');
        $romaTable = DB::table('dining_tables')->where('restaurant_id', $romaId)->value('id');
        foreach ([
            [$mokaId, $mokaTable, (int) $owner->id, 1200, 'cash', $now],
            [$mokaId, $mokaTable, (int) $owner->id, 2500, 'card_terminal', $now],
            [$romaId, $romaTable, (int) $this->user('roma@restoflow.test')->id, 9900, 'cash', $now],
            [$mokaId, $mokaTable, (int) $owner->id, 500, 'cash', $now->copy()->subDays(10)],
        ] as [$restaurantId, $tableId, $actorId, $amount, $method, $createdAt]) {
            DB::table('table_payments')->insert([
                'restaurant_id' => $restaurantId, 'table_id' => $tableId, 'visit_id' => (string) Str::uuid(),
                'request_id' => (string) Str::uuid(), 'amount_millimes' => $amount, 'method' => $method,
                'recorded_by' => $actorId, 'created_at' => $createdAt, 'updated_at' => $createdAt,
            ]);
        }

        $this->as($admin, 'admin')->getJson('/api/admin/saas/groups/'.$groupId.'/report?from='.$now->toDateString().'&to='.$now->toDateString())
            ->assertOk()->assertJsonPath('basis', 'recorded_payments')
            ->assertJsonPath('payment_count', 2)->assertJsonPath('amount_millimes', 3700)
            ->assertJsonPath('restaurants.0.id', $mokaId)
            ->assertJsonPath('restaurants.0.methods.cash.amount_millimes', 1200)
            ->assertJsonPath('restaurants.0.methods.card_terminal.amount_millimes', 2500)
            ->assertJsonMissingPath('restaurants.0.payments');
    }

    public function test_group_membership_moves_are_audited_and_empty_membership_is_allowed(): void
    {
        $admin = $this->user('admin@restoflow.test');
        $mokaId = (int) DB::table('restaurants')->where('slug', 'moka')->value('id');
        $romaId = (int) DB::table('restaurants')->where('slug', 'roma')->value('id');
        $first = $this->as($admin, 'admin')->postJson('/api/admin/saas/groups', [
            'name' => 'Group One', 'slug' => 'group-one',
        ])->assertCreated()->json('group.id');
        $second = $this->as($admin, 'admin')->postJson('/api/admin/saas/groups', [
            'name' => 'Group Two', 'slug' => 'group-two',
        ])->assertCreated()->json('group.id');

        $this->as($admin, 'admin')->putJson('/api/admin/saas/groups/'.$first.'/members', [
            'restaurant_ids' => [$mokaId, $romaId],
        ])->assertOk();
        $this->as($admin, 'admin')->putJson('/api/admin/saas/groups/'.$second.'/members', [
            'restaurant_ids' => [$mokaId],
        ])->assertOk();

        $this->assertSame((int) $second, (int) DB::table('restaurants')->where('id', $mokaId)->value('group_id'));
        $this->assertSame((int) $first, (int) DB::table('restaurants')->where('id', $romaId)->value('group_id'));
        $this->as($admin, 'admin')->putJson('/api/admin/saas/groups/'.$first.'/members', [
            'restaurant_ids' => [],
        ])->assertOk();
        $this->assertNull(DB::table('restaurants')->where('id', $romaId)->value('group_id'));
        $this->assertSame(4, DB::table('saas_admin_events')->where('target_type', 'group_membership')->count());
    }

    public function test_central_catalog_import_is_owner_scoped_and_requires_local_price(): void
    {
        $admin = $this->user('admin@restoflow.test');
        $owner = $this->user('moka@restoflow.test');
        $romaOwner = $this->user('roma@restoflow.test');
        $catalogId = $this->as($admin, 'admin')->postJson('/api/admin/saas/catalog', [
            'slug' => 'synthetic-coffee', 'name' => 'Synthetic coffee', 'description' => 'Catalog template',
            'station' => 'bar', 'active' => true,
        ])->assertCreated()->json('item.id');

        $this->as($owner, 'business')->getJson('/api/admin/saas/catalog')->assertForbidden();
        $categoryId = (int) DB::table('menu_categories')->where('restaurant_id', $owner->restaurant_id)->value('id');
        $payload = ['central_catalog_item_id' => $catalogId, 'category_id' => $categoryId,
            'name' => 'Synthetic coffee', 'description' => 'Local copy', 'price_millimes' => 6700, 'available' => true];
        $this->as($owner, 'business')->getJson('/api/business/catalog')->assertOk()
            ->assertJsonFragment(['id' => $catalogId, 'name' => 'Synthetic coffee']);
        $productId = $this->as($owner, 'business')->postJson('/api/business/catalog/import', $payload)
            ->assertCreated()->json('id');
        $this->assertDatabaseHas('menu_products', ['id' => $productId, 'restaurant_id' => $owner->restaurant_id,
            'central_catalog_item_id' => $catalogId, 'price_millimes' => 6700, 'station' => 'bar']);
        $this->as($owner, 'business')->postJson('/api/business/catalog/import', $payload)->assertStatus(409);

        $this->as($romaOwner, 'business')->postJson('/api/business/catalog/import', $payload)->assertUnprocessable();
        $this->assertDatabaseMissing('menu_products', ['restaurant_id' => $romaOwner->restaurant_id,
            'central_catalog_item_id' => $catalogId]);
    }

    public function test_central_catalog_requires_the_subscription_entitlement(): void
    {
        $admin = $this->user('admin@restoflow.test');
        $owner = $this->user('moka@restoflow.test');
        $restaurantId = (int) $owner->restaurant_id;
        $planId = (int) DB::table('subscription_plans')->where('slug', 'basic')->value('id');
        $this->as($admin, 'admin')->putJson('/api/admin/saas/restaurants/'.$restaurantId.'/subscription', [
            'request_id' => (string) Str::uuid(), 'plan_id' => $planId, 'custom_price_millimes' => null,
            'feature_overrides' => [], 'status' => 'active', 'trial_ends_at' => null,
            'period_starts_at' => now()->subMinute()->toDateTimeString(),
            'period_ends_at' => now()->addMonth()->toDateTimeString(),
        ])->assertOk();

        $this->as($owner, 'business')->getJson('/api/business/catalog')->assertForbidden();
    }

    public function test_branch_overrides_apply_to_takeaway_prices_and_preserve_order_snapshots(): void
    {
        $owner = $this->user('moka@restoflow.test');
        $romaOwner = $this->user('roma@restoflow.test');
        $restaurantId = (int) $owner->restaurant_id;
        $product = DB::table('menu_products')->where('restaurant_id', $restaurantId)->firstOrFail();
        $branchId = $this->as($owner, 'business')->postJson('/api/business/printing/branches', [
            'name' => 'Synthetic branch',
        ])->assertCreated()->json('id');
        $this->as($owner, 'business')->putJson('/api/business/branches/'.$branchId.'/products/'.$product->id.'/override', [
            'name_override' => 'Branch-specific product', 'description_override' => 'Branch description',
            'price_override_millimes' => 4500, 'available_override' => true,
        ])->assertNoContent();

        $this->as($romaOwner, 'business')->getJson('/api/business/branches/'.$branchId.'/products')->assertNotFound();
        $requestId = (string) Str::uuid();
        $orderPayload = ['request_id' => $requestId, 'branch_id' => $branchId,
            'items' => [['product_id' => (int) $product->id, 'quantity' => 2, 'option_ids' => []]]];
        $created = $this->as($owner, 'business')->postJson('/api/business/takeaway/orders', $orderPayload)
            ->assertCreated()->assertJsonPath('total_millimes', 9000);
        $orderId = (int) $created->json('id');
        $this->assertDatabaseHas('takeaway_order_items', ['takeaway_order_id' => $orderId,
            'name' => 'Branch-specific product', 'unit_millimes' => 4500]);

        $this->as($owner, 'business')->putJson('/api/business/branches/'.$branchId.'/products/'.$product->id.'/override', [
            'name_override' => 'Branch-specific product', 'description_override' => 'Changed later',
            'price_override_millimes' => 8000, 'available_override' => true,
        ])->assertNoContent();
        $this->as($owner, 'business')->postJson('/api/business/takeaway/orders', $orderPayload)
            ->assertOk()->assertJsonPath('duplicate', true)->assertJsonPath('total_millimes', 9000);

        $this->as($owner, 'business')->putJson('/api/business/branches/'.$branchId.'/products/'.$product->id.'/override', [
            'name_override' => 'Branch-specific product', 'description_override' => null,
            'price_override_millimes' => 8000, 'available_override' => false,
        ])->assertNoContent();
        $newRequest = $orderPayload;
        $newRequest['request_id'] = (string) Str::uuid();
        $this->as($owner, 'business')->postJson('/api/business/takeaway/orders', $newRequest)->assertUnprocessable();
        $this->assertDatabaseCount('takeaway_orders', 1);
    }

    public function test_branch_menu_and_dine_in_order_use_effective_override_values(): void
    {
        $owner = $this->user('moka@restoflow.test');
        $restaurantId = (int) $owner->restaurant_id;
        $product = DB::table('menu_products')->where('restaurant_id', $restaurantId)->firstOrFail();
        $table = DB::table('dining_tables')->where('restaurant_id', $restaurantId)->firstOrFail();
        $branchId = $this->as($owner, 'business')->postJson('/api/business/printing/branches', [
            'name' => 'QR synthetic branch',
        ])->assertCreated()->json('id');
        $this->as($owner, 'business')->patchJson('/api/business/tables/'.$table->id.'/branch', [
            'branch_id' => $branchId,
        ])->assertNoContent();
        $this->as($owner, 'business')->putJson('/api/business/branches/'.$branchId.'/products/'.$product->id.'/override', [
            'name_override' => 'QR branch product', 'description_override' => null,
            'price_override_millimes' => 5700, 'available_override' => true,
        ])->assertNoContent();

        $this->getJson('/api/menu/'.$table->qr_token)->assertOk()->assertJsonFragment([
            'id' => (int) $product->id, 'name' => 'QR branch product', 'price_millimes' => 5700,
        ]);
        $opened = $this->as($owner, 'business')->postJson('/api/business/tables/'.$table->id.'/open')->assertOk();
        $this->postJson('/api/menu/'.$table->qr_token.'/orders', [
            'pin' => $opened->json('pin'), 'request_id' => (string) Str::uuid(),
            'tracking_token' => str_repeat('a', 64),
            'items' => [['product_id' => (int) $product->id, 'quantity' => 1, 'option_ids' => []]],
        ])->assertCreated()->assertJsonPath('total_millimes', 5700);
        $this->assertDatabaseHas('restaurant_order_items', ['name' => 'QR branch product', 'unit_millimes' => 5700]);
    }
}
