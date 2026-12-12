<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\SaasEntitlements;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Tests\TestCase;

class SaaSAdminTest extends TestCase
{
    private const DEMO_PASSWORD_FIXTURE = 'Synthetic-demo-seed-password-42!';

    private string $demoSeederOutput;

    /** @var list<string> */
    private array $licenseKeyFiles = [];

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
        $this->assertNotNull(DB::table('restaurants')->where('slug', 'moka')->value('sync_uuid'));
        $this->assertNotNull(DB::table('menu_products')->where('restaurant_id',
            DB::table('restaurants')->where('slug', 'moka')->value('id'))->value('sync_uuid'));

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

    protected function tearDown(): void
    {
        foreach ($this->licenseKeyFiles as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        parent::tearDown();
    }

    /** @return array{private_key_path: string, new_private_key_path: string, old_key_id: string, new_key_id: string} */
    private function configureOfflineLicenseKeys(): array
    {
        $keyFiles = [];
        $createPair = function (string $prefix) use (&$keyFiles): array {
            $keyPair = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
            $this->assertNotFalse($keyPair);
            $privatePem = '';
            $this->assertTrue(openssl_pkey_export($keyPair, $privatePem));
            $details = openssl_pkey_get_details($keyPair);
            $this->assertIsArray($details);
            $privatePath = tempnam(sys_get_temp_dir(), 'rf-license-'.$prefix.'-private-');
            $publicPath = tempnam(sys_get_temp_dir(), 'rf-license-'.$prefix.'-public-');
            $this->assertNotFalse($privatePath);
            $this->assertNotFalse($publicPath);
            file_put_contents($privatePath, $privatePem);
            file_put_contents($publicPath, $details['key']);
            unset($privatePem);
            $keyFiles[] = $privatePath;
            $keyFiles[] = $publicPath;

            return ['private' => $privatePath, 'public' => $publicPath];
        };
        $oldKey = $createPair('old');
        $newKey = $createPair('new');
        $this->licenseKeyFiles = $keyFiles;
        $oldKeyId = 'synthetic-old-key';
        $newKeyId = 'synthetic-new-key';
        config(['saas.license' => [
            'mode' => 'signed_grant', 'issuer_id' => (string) Str::uuid(),
            'active_key_id' => $oldKeyId, 'signing_private_key_path' => $oldKey['private'],
            'verification_keys' => [$oldKeyId => $oldKey['public'], $newKeyId => $newKey['public']],
            'max_grant_days' => 7, 'clock_skew_seconds' => 120,
        ]]);

        return ['private_key_path' => $oldKey['private'], 'new_private_key_path' => $newKey['private'],
            'old_key_id' => $oldKeyId, 'new_key_id' => $newKeyId];
    }

    /** @return array{branch_id: int, installation_uuid: string, device_uuid: string, device_token: string} */
    private function enrolledSyntheticDevice(User $owner, string $cloudUrl = 'https://sync.example.test'): array
    {
        $restaurant = DB::table('restaurants')->where('id', $owner->restaurant_id)->firstOrFail();
        $branchId = (int) DB::table('restaurant_branches')->insertGetId([
            'restaurant_id' => $restaurant->id, 'name' => 'Synthetic license branch', 'active' => true,
            'sync_uuid' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $installationUuid = (string) Str::uuid();
        $deviceUuid = (string) Str::uuid();
        $deviceToken = bin2hex(random_bytes(32));
        DB::table('sync_devices')->insert([
            'device_uuid' => $deviceUuid, 'restaurant_id' => $restaurant->id, 'branch_id' => $branchId,
            'authority_branch_id' => null, 'created_by' => $owner->id, 'token_hash' => hash('sha256', $deviceToken),
            'status' => 'active', 'last_seen_at' => null, 'installation_uuid' => $installationUuid,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('sync_installation_secrets')->insert([
            'branch_id' => $branchId, 'installation_uuid' => $installationUuid, 'cloud_url' => $cloudUrl,
            'device_token_ciphertext' => Crypt::encryptString($deviceToken),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['branch_id' => $branchId, 'installation_uuid' => $installationUuid,
            'device_uuid' => $deviceUuid, 'device_token' => $deviceToken];
    }

    private function setSyntheticSubscription(User $owner, array $features, string $status = 'active'): void
    {
        $planId = (int) DB::table('subscription_plans')->where('slug', 'basic')->value('id');
        DB::table('subscription_plans')->where('id', $planId)->update([
            'feature_flags' => json_encode($features, JSON_THROW_ON_ERROR),
        ]);
        DB::table('restaurant_subscriptions')->insert([
            'restaurant_id' => $owner->restaurant_id, 'plan_id' => $planId, 'status' => $status,
            'trial_ends_at' => null, 'period_starts_at' => now()->subDay(), 'period_ends_at' => now()->addDays(12),
            'feature_overrides' => json_encode([], JSON_THROW_ON_ERROR), 'created_by' => $owner->id,
            'updated_by' => $owner->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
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

    public function test_accountant_has_tenant_scoped_read_only_financial_access(): void
    {
        $owner = $this->user('moka@restoflow.test');
        $romaOwner = $this->user('roma@restoflow.test');
        $accountant = User::query()->forceCreate([
            'name' => 'Synthetic accountant', 'email' => 'accountant@example.test',
            'password' => Hash::make('Synthetic-accountant-password-83!'),
            'role' => 'accountant', 'restaurant_id' => $owner->restaurant_id, 'is_active' => true,
        ]);
        \App\Support\FinancialAudit::record((int) $owner->restaurant_id, $owner, 'employee_role_changed',
            subjectType: 'user', subjectId: (int) $accountant->id, details: ['to_role' => 'accountant']);
        \App\Support\FinancialAudit::record((int) $romaOwner->restaurant_id, $romaOwner, 'employee_role_changed',
            subjectType: 'user', subjectId: (int) $romaOwner->id, details: ['to_role' => 'cashier']);

        $this->postJson('/api/login/business', [
            'email' => $accountant->email, 'password' => 'Synthetic-accountant-password-83!',
        ])->assertOk()->assertJsonPath('user.role', 'accountant');
        $this->as($accountant, 'business')->getJson('/api/business/audit')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.event_type', 'employee_role_changed');
        $this->getJson('/api/business/closing/preview')->assertOk();
        $this->getJson('/api/business/closing/history')->assertOk()->assertExactJson([]);

        $this->getJson('/api/business/operations')->assertForbidden();
        $this->getJson('/api/business/cash/overview')->assertForbidden();
        $this->postJson('/api/business/cash/movements', [])->assertForbidden();
        $this->patchJson('/api/business/closing/settings', ['cutoff_time' => '05:00'])->assertForbidden();
        $this->postJson('/api/business/closing', [])->assertForbidden();
        $this->postJson('/api/business/operations/tables/1/payments', [])->assertForbidden();
        $this->postJson('/api/business/printing/printers', [])->assertForbidden();
    }

    public function test_owner_can_create_and_manage_accountant_without_granting_operational_permissions(): void
    {
        $owner = $this->user('moka@restoflow.test');
        $this->as($owner, 'business')->postJson('/api/business/employees', [
            'name' => 'Synthetic accountant', 'email' => 'created-accountant@example.test',
            'password' => 'Synthetic-accountant-create-83!', 'role' => 'accountant',
        ])->assertCreated();
        $employee = User::where('email', 'created-accountant@example.test')->firstOrFail();
        $this->assertSame('accountant', $employee->role);
        $this->assertTrue(Hash::check('Synthetic-accountant-create-83!', $employee->password));

        $this->patchJson('/api/business/employees/'.$employee->id, ['role' => 'cashier'])->assertNoContent();
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $employee->id]);
        $this->assertSame('cashier', $employee->fresh()->role);
    }

    public function test_past_due_grace_is_configurable_bounded_and_never_applies_to_suspended_subscriptions(): void
    {
        config(['saas.lifecycle.grace_days' => 3]);
        $admin = $this->user('admin@restoflow.test');
        $owner = $this->user('moka@restoflow.test');
        $restaurantId = (int) $owner->restaurant_id;
        $planId = (int) DB::table('subscription_plans')->where('slug', 'basic')->value('id');
        DB::table('subscription_plans')->where('id', $planId)->update([
            'feature_flags' => json_encode(['thermal_printing' => true], JSON_THROW_ON_ERROR),
        ]);
        DB::table('restaurant_subscriptions')->insert([
            'restaurant_id' => $restaurantId, 'plan_id' => $planId, 'status' => 'past_due',
            'period_starts_at' => now()->subMonth(), 'period_ends_at' => now()->subDays(2),
            'feature_overrides' => json_encode([], JSON_THROW_ON_ERROR), 'created_by' => $admin->id,
            'updated_by' => $admin->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->as($owner, 'business')->getJson('/api/business/printing')->assertOk();

        DB::table('restaurant_subscriptions')->where('restaurant_id', $restaurantId)
            ->update(['period_ends_at' => now()->subDays(4)]);
        $this->getJson('/api/business/printing')->assertForbidden();

        DB::table('restaurant_subscriptions')->where('restaurant_id', $restaurantId)
            ->update(['status' => 'suspended', 'period_ends_at' => now()->subDays(1)]);
        $this->getJson('/api/business/printing')->assertForbidden();
    }

    public function test_expiry_command_respects_configured_past_due_grace_and_audits_transition(): void
    {
        config(['saas.lifecycle.grace_days' => 3]);
        $admin = $this->user('admin@restoflow.test');
        $mokaId = (int) DB::table('restaurants')->where('slug', 'moka')->value('id');
        $romaId = (int) DB::table('restaurants')->where('slug', 'roma')->value('id');
        $planId = (int) DB::table('subscription_plans')->where('slug', 'basic')->value('id');
        foreach ([[$mokaId, 5], [$romaId, 2]] as [$restaurantId, $daysPastEnd]) {
            DB::table('restaurant_subscriptions')->insert([
                'restaurant_id' => $restaurantId, 'plan_id' => $planId, 'status' => 'past_due',
                'period_starts_at' => now()->subMonth(), 'period_ends_at' => now()->subDays($daysPastEnd),
                'feature_overrides' => json_encode([], JSON_THROW_ON_ERROR), 'created_by' => $admin->id,
                'updated_by' => $admin->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        Artisan::call('subscriptions:expire');

        $this->assertSame('expired', DB::table('restaurant_subscriptions')->where('restaurant_id', $mokaId)->value('status'));
        $this->assertSame('past_due', DB::table('restaurant_subscriptions')->where('restaurant_id', $romaId)->value('status'));
        $this->assertDatabaseHas('saas_admin_events', [
            'restaurant_id' => $mokaId, 'event_type' => 'subscription_expired',
        ]);
    }

    public function test_signed_offline_grants_are_scoped_encrypted_idempotent_and_survive_key_rotation(): void
    {
        $keys = $this->configureOfflineLicenseKeys();
        $owner = $this->user('moka@restoflow.test');
        $deviceData = $this->enrolledSyntheticDevice($owner);
        $this->setSyntheticSubscription($owner, ['thermal_printing' => true, 'multi_branch' => false]);
        config(['pack08.installation_role' => 'cloud']);
        $device = DB::table('sync_devices')->where('installation_uuid', $deviceData['installation_uuid'])->firstOrFail();
        $requestId = (string) Str::uuid();

        $issued = $this->withToken($deviceData['device_token'])->postJson('/api/sync/v1/license/grant', [
            'request_id' => $requestId,
        ]);
        $this->assertSame(201, $issued->status());
        $this->assertStringContainsString('no-store', $issued->headers->get('Cache-Control'));
        $grantToken = $issued->json('grant');
        $this->assertIsString($grantToken);
        $claims = app(\App\Support\OfflineLicenseGrant::class)->verify($grantToken, [
            'restaurant_uuid' => (string) DB::table('restaurants')->where('id', $owner->restaurant_id)->value('sync_uuid'),
            'branch_uuid' => DB::table('restaurant_branches')->where('id', $deviceData['branch_id'])->value('sync_uuid'),
            'installation_uuid' => $deviceData['installation_uuid'], 'device_uuid' => $deviceData['device_uuid'],
        ]);
        $this->assertNotNull($claims);
        $this->assertTrue($claims['features']['thermal_printing']);
        $this->assertFalse($claims['features']['multi_branch']);
        $this->assertLessThanOrEqual(7, now()->diffInDays(CarbonImmutable::createFromTimestamp($claims['exp']), false));
        $this->assertDatabaseHas('saas_offline_license_grants', [
            'grant_uuid' => $issued->json('grant_uuid'), 'installation_uuid' => $deviceData['installation_uuid'],
        ]);
        $stored = DB::table('saas_offline_license_grants')->where('grant_uuid', $issued->json('grant_uuid'))->firstOrFail();
        $this->assertFalse(hash_equals($grantToken, $stored->token_ciphertext));
        $audit = DB::table('saas_admin_events')->where('event_type', 'offline_license_issued')->firstOrFail();
        $auditState = json_decode($audit->after_state, true, 16, JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('grant', $auditState);
        $this->assertArrayNotHasKey('device_token', $auditState);

        $duplicate = $this->withToken($deviceData['device_token'])->postJson('/api/sync/v1/license/grant', [
            'request_id' => $requestId,
        ])->assertOk()->assertJsonPath('duplicate', true);
        $duplicateGrant = $duplicate->json('grant');
        $this->assertIsString($duplicateGrant);
        $this->assertSame(hash('sha256', $grantToken), hash('sha256', $duplicateGrant));

        config(['pack08.installation_role' => 'branch']);
        $this->withToken($deviceData['device_token'])->postJson('/api/sync/v1/license/apply', [
            'request_id' => $requestId, 'grant' => $grantToken,
        ])->assertCreated()->assertJsonPath('duplicate', false);
        $this->assertDatabaseCount('saas_offline_license_grants', 2);
        $this->assertDatabaseHas('saas_offline_license_grants', [
            'grant_uuid' => $issued->json('grant_uuid'), 'record_type' => 'installed',
        ]);
        $this->assertDatabaseHas('saas_admin_events', ['event_type' => 'offline_license_installed']);
        $this->withToken($deviceData['device_token'])->postJson('/api/sync/v1/license/apply', [
            'request_id' => $requestId, 'grant' => $grantToken,
        ])->assertOk()->assertJsonPath('duplicate', true);
        $this->as($owner, 'business')->getJson('/api/business/printing')->assertOk();

        config(['pack08.installation_role' => 'cloud',
            'saas.license.active_key_id' => $keys['new_key_id'],
            'saas.license.signing_private_key_path' => $keys['new_private_key_path']]);
        $rotatedRequestId = (string) Str::uuid();
        $rotated = $this->withToken($deviceData['device_token'])->postJson('/api/sync/v1/license/grant', [
            'request_id' => $rotatedRequestId,
        ])->assertCreated();
        $rotatedClaims = app(\App\Support\OfflineLicenseGrant::class)->verify($rotated->json('grant'), [
            'installation_uuid' => $deviceData['installation_uuid'],
        ]);
        $this->assertNotNull($rotatedClaims);
        $this->assertSame($rotated->json('grant_uuid'), $rotatedClaims['jti']);
        $this->assertCount(2, config('saas.license.verification_keys'));
        $rotationEvent = DB::table('saas_admin_events')->where('event_type', 'offline_license_key_rotated')->firstOrFail();
        $rotationState = json_decode($rotationEvent->after_state, true, 16, JSON_THROW_ON_ERROR);
        $this->assertSame($keys['new_key_id'], $rotationState['key_id']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $rotationState['public_key_fingerprint']);
    }

    public function test_offline_license_signing_fails_closed_when_active_public_key_does_not_match(): void
    {
        $keys = $this->configureOfflineLicenseKeys();
        $owner = $this->user('moka@restoflow.test');
        $deviceData = $this->enrolledSyntheticDevice($owner);
        $this->setSyntheticSubscription($owner, ['thermal_printing' => true]);
        config(['pack08.installation_role' => 'cloud',
            'saas.license.active_key_id' => $keys['old_key_id'],
            'saas.license.signing_private_key_path' => $keys['new_private_key_path']]);

        $this->withToken($deviceData['device_token'])->postJson('/api/sync/v1/license/grant', [
            'request_id' => (string) Str::uuid(),
        ])->assertStatus(503);

        $this->assertDatabaseCount('saas_offline_license_grants', 0);
        $this->assertDatabaseCount('saas_license_signing_keys', 0);
        $this->assertDatabaseMissing('saas_admin_events', ['event_type' => 'offline_license_issued']);
    }

    public function test_offline_license_issue_and_install_roll_back_when_audit_insertion_fails(): void
    {
        $this->configureOfflineLicenseKeys();
        $owner = $this->user('moka@restoflow.test');
        $deviceData = $this->enrolledSyntheticDevice($owner);
        $this->setSyntheticSubscription($owner, ['thermal_printing' => true]);
        DB::unprepared("CREATE TRIGGER fail_license_audit BEFORE INSERT ON saas_admin_events BEGIN SELECT RAISE(ABORT, 'synthetic audit failure'); END");

        config(['pack08.installation_role' => 'cloud']);
        $requestId = (string) Str::uuid();
        $this->withToken($deviceData['device_token'])->postJson('/api/sync/v1/license/grant', [
            'request_id' => $requestId,
        ])->assertStatus(500);
        $this->assertDatabaseCount('saas_offline_license_grants', 0);
        $this->assertDatabaseCount('saas_license_signing_keys', 0);
        DB::unprepared('DROP TRIGGER fail_license_audit');

        $issued = $this->withToken($deviceData['device_token'])->postJson('/api/sync/v1/license/grant', [
            'request_id' => $requestId,
        ])->assertCreated();
        config(['pack08.installation_role' => 'branch']);
        DB::unprepared("CREATE TRIGGER fail_license_audit BEFORE INSERT ON saas_admin_events BEGIN SELECT RAISE(ABORT, 'synthetic audit failure'); END");
        $this->withToken($deviceData['device_token'])->postJson('/api/sync/v1/license/apply', [
            'request_id' => $requestId, 'grant' => $issued->json('grant'),
        ])->assertStatus(500);
        $this->assertDatabaseCount('saas_offline_license_grants', 1);
        $this->assertDatabaseHas('saas_offline_license_grants', [
            'grant_uuid' => $issued->json('grant_uuid'), 'record_type' => 'issued',
        ]);
        $this->assertDatabaseMissing('saas_offline_license_grants', [
            'grant_uuid' => $issued->json('grant_uuid'), 'record_type' => 'installed',
        ]);
        DB::unprepared('DROP TRIGGER fail_license_audit');
    }

    public function test_offline_license_rejects_tampered_expired_and_cross_installation_grants(): void
    {
        $this->configureOfflineLicenseKeys();
        $owner = $this->user('moka@restoflow.test');
        $mokaDevice = $this->enrolledSyntheticDevice($owner);
        $this->setSyntheticSubscription($owner, ['thermal_printing' => true]);
        config(['pack08.installation_role' => 'cloud']);
        $requestId = (string) Str::uuid();
        $issued = $this->withToken($mokaDevice['device_token'])->postJson('/api/sync/v1/license/grant', [
            'request_id' => $requestId,
        ]);
        $this->assertSame(201, $issued->status());
        $token = $issued->json('grant');
        $tokenParts = explode('.', $token);
        $firstSignatureCharacter = $tokenParts[2][0];
        $tokenParts[2] = ($firstSignatureCharacter === 'A' ? 'B' : 'A').substr($tokenParts[2], 1);
        $tampered = implode('.', $tokenParts);
        $this->assertNull(app(\App\Support\OfflineLicenseGrant::class)->verify($tampered));

        // Change only unused base64url pad bits; equivalent decoded bytes must not create token aliases.
        $parts = explode('.', $token);
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
        $lastIndex = strpos($alphabet, substr($parts[2], -1));
        $this->assertNotFalse($lastIndex);
        $parts[2] = substr($parts[2], 0, -1).$alphabet[$lastIndex + 1];
        $this->assertNull(app(\App\Support\OfflineLicenseGrant::class)->verify(implode('.', $parts)));

        $roma = $this->user('roma@restoflow.test');
        $romaDevice = $this->enrolledSyntheticDevice($roma);
        config(['pack08.installation_role' => 'branch']);
        $this->withToken($romaDevice['device_token'])->postJson('/api/sync/v1/license/apply', [
            'request_id' => (string) Str::uuid(), 'grant' => $token,
        ])->assertForbidden();
        $this->assertDatabaseMissing('saas_offline_license_grants', [
            'installation_uuid' => $romaDevice['installation_uuid'],
        ]);

        config(['pack08.installation_role' => 'cloud']);
        $now = now()->timestamp;
        $expired = app(\App\Support\OfflineLicenseGrant::class)->issue([
            'iss' => config('saas.license.issuer_id'), 'aud' => 'restoflow-branch', 'jti' => (string) Str::uuid(),
            'restaurant_uuid' => (string) DB::table('restaurants')->where('id', $owner->restaurant_id)->value('sync_uuid'),
            'branch_uuid' => DB::table('restaurant_branches')->where('id', $mokaDevice['branch_id'])->value('sync_uuid'),
            'installation_uuid' => $mokaDevice['installation_uuid'], 'device_uuid' => $mokaDevice['device_uuid'],
            'plan_slug' => 'basic', 'features' => ['thermal_printing' => true],
            'iat' => $now - 7200, 'nbf' => $now - 7200, 'exp' => $now - 3600,
        ]);
        $this->assertNull(app(\App\Support\OfflineLicenseGrant::class)->verify($expired));
    }

    public function test_offline_license_refresh_failure_is_redacted_and_retried_after_backoff(): void
    {
        config(['saas.license.mode' => 'signed_grant', 'pack08.installation_role' => 'branch',
            'pack08.sync_cloud_url' => 'https://sync.example.test']);
        $owner = $this->user('moka@restoflow.test');
        $this->enrolledSyntheticDevice($owner);
        \Illuminate\Support\Facades\Http::fake(['https://sync.example.test/*' =>
            \Illuminate\Support\Facades\Http::response('sensitive upstream body', 503)]);

        $result = app(\App\Support\SaasLicenseRefresh::class)->run();

        $this->assertSame(['sent' => 1, 'refreshed' => 0, 'retried' => 1, 'failed' => 1], $result);
        $state = DB::table('saas_license_refresh_states')->firstOrFail();
        $this->assertSame('remote_unavailable', $state->last_error_code);
        $this->assertGreaterThan(0, (int) $state->attempts);
        $this->assertNotNull($state->next_attempt_at);
        $this->assertNull($state->locked_until);
        $this->assertStringNotContainsString('sensitive upstream body', json_encode($state, JSON_THROW_ON_ERROR));
        $this->assertSame(0, DB::table('saas_offline_license_grants')->count());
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
        $this->assertSame(1, DB::table('saas_subscription_notices')->where('restaurant_id', $restaurantId)->count());
        $this->as($admin, 'admin')->putJson('/api/admin/saas/restaurants/'.$restaurantId.'/subscription', $payload)
            ->assertOk()->assertJsonPath('duplicate', true);
        $this->assertSame(1, DB::table('saas_subscription_notices')->where('restaurant_id', $restaurantId)->count());
        $this->assertSame(1, DB::table('saas_admin_events')->where('restaurant_id', $restaurantId)
            ->where('target_type', 'subscription')->count());

        $this->as($owner, 'business')->getJson('/api/business/subscription/notices')
            ->assertOk()->assertJsonPath('data.0.event_type', 'subscription_created')
            ->assertJsonPath('data.0.to_status', 'active')
            ->assertJsonMissingPath('data.0.custom_price_millimes')
            ->assertJsonMissingPath('data.0.request_id');
        $otherOwner = $this->user('roma@restoflow.test');
        $this->as($otherOwner, 'business')->getJson('/api/business/subscription/notices?restaurant_id='.$restaurantId)
            ->assertOk()->assertJsonCount(0, 'data');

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
        $this->assertSame(1, DB::table('saas_subscription_notices')->where('restaurant_id', $restaurantId)
            ->where('event_type', 'subscription_expired')->count());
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
        $this->assertDatabaseMissing('saas_subscription_notices', ['restaurant_id' => $restaurantId]);
    }

    public function test_subscription_notices_reject_staff_and_only_expose_allowlisted_fields(): void
    {
        $owner = $this->user('moka@restoflow.test');
        $restaurantId = (int) $owner->restaurant_id;
        $planId = (int) DB::table('subscription_plans')->where('slug', 'basic')->value('id');
        $subscriptionId = (int) DB::table('restaurant_subscriptions')->insertGetId([
            'restaurant_id' => $restaurantId, 'plan_id' => $planId, 'status' => 'trial',
            'trial_ends_at' => now()->addDay(), 'feature_overrides' => '{}',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        for ($index = 0; $index < 21; $index++) {
            app(\App\Support\SaasSubscriptionNotices::class)->record(
                $restaurantId, $subscriptionId, (string) Str::uuid(), 'subscription_created', null, 'trial'
            );
        }

        $this->as($owner, 'business')->getJson('/api/business/subscription/notices')
            ->assertOk()->assertJsonCount(20, 'data')->assertJsonPath('last_page', 2)
            ->assertJsonStructure(['data' => [[
                'id', 'event_type', 'from_status', 'to_status', 'created_at',
            ]]])
            ->assertJsonMissingPath('data.0.actor_id')
            ->assertJsonMissingPath('data.0.payload_hash')
            ->assertJsonMissingPath('data.0.password')
            ->assertJsonMissingPath('data.0.payment_millimes');

        $this->as($owner, 'business')->getJson('/api/business/subscription/notices?page=2')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('current_page', 2);

        $cashier = new User;
        $cashier->forceFill([
            'name' => 'Synthetic cashier', 'email' => 'notice-cashier@pack09.test',
            'password' => Hash::make(self::DEMO_PASSWORD_FIXTURE), 'restaurant_id' => $restaurantId,
            'role' => 'cashier', 'is_active' => true,
        ])->save();
        $this->as($cashier, 'business')->getJson('/api/business/subscription/notices')->assertForbidden();

        $admin = $this->user('admin@restoflow.test');
        $this->as($admin, 'admin')->getJson('/api/business/subscription/notices')->assertForbidden();
    }

    public function test_subscription_notice_service_rejects_cross_tenant_subscription_ids(): void
    {
        $mokaId = (int) DB::table('restaurants')->where('slug', 'moka')->value('id');
        $romaId = (int) DB::table('restaurants')->where('slug', 'roma')->value('id');
        $planId = (int) DB::table('subscription_plans')->where('slug', 'basic')->value('id');
        $subscriptionId = (int) DB::table('restaurant_subscriptions')->insertGetId([
            'restaurant_id' => $mokaId, 'plan_id' => $planId, 'status' => 'trial',
            'trial_ends_at' => now()->addDay(), 'feature_overrides' => '{}',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        try {
            app(\App\Support\SaasSubscriptionNotices::class)->record(
                $romaId, $subscriptionId, (string) Str::uuid(), 'subscription_created', null, 'trial'
            );
            $this->fail('A notice must not reference another tenant’s subscription.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertSame('Unsupported subscription notice data.', $exception->getMessage());
        }

        $this->assertSame(0, DB::table('saas_subscription_notices')->count());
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
