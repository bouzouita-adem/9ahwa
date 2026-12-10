<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Phase 1A — Security hardening regression tests.
 *
 * Covers:
 *   - CORS origin allowlist (never wildcard).
 *   - Employee password reset: authorization, isolation, re-auth, token revocation.
 *   - Backward-compatibility of the existing updateEmployee endpoint.
 */
class RestoFlowSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // All tests run against in-memory SQLite only. The MySQL database is never touched.
        config([
            'database.default'                       => 'sqlite',
            'database.connections.sqlite.database'   => ':memory:',
            'database.connections.sqlite.url'        => null,
            'cache.default'                          => 'array',
        ]);
        DB::purge('sqlite');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->artisan('migrate', ['--database' => 'sqlite'])->assertSuccessful();
        Artisan::call('db:seed', ['--class' => 'Database\\Seeders\\RestoFlowDemoSeeder', '--force' => true]);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /** Authenticate as the owner of the given restaurant slug and return restaurant ID. */
    private function asOwner(string $slug = 'moka', string $plainPassword = 'OwnerSecret-99999'): int
    {
        $restaurant = (int) DB::table('restaurants')->where('slug', $slug)->value('id');
        $owner = User::where('email', $slug . '@restoflow.test')->firstOrFail();

        // Set a known password so tests can supply it as current_password.
        DB::table('users')->where('id', $owner->id)
            ->update(['password' => Hash::make($plainPassword), 'updated_at' => now()]);

        $token = $owner->fresh()->createToken('security-test', ['business'])->plainTextToken;
        $this->withToken($token);
        $this->app['auth']->forgetGuards();

        return $restaurant;
    }

    /** Create a staff employee in the given restaurant and return the model. */
    private function makeEmployee(int $restaurant, string $role = 'waiter', string $password = 'StaffPass-11111'): User
    {
        $emp = User::create([
            'name'     => ucfirst($role) . ' Test',
            'email'    => $role . '.' . Str::random(6) . '@example.test',
            'password' => Hash::make($password),
        ]);
        $emp->role          = $role;
        $emp->restaurant_id = $restaurant;
        $emp->is_active     = true;
        $emp->save();

        return $emp->fresh();
    }

    // -------------------------------------------------------------------------
    // CORS Tests
    // -------------------------------------------------------------------------

    public function test_unauthenticated_api_request_without_accept_header_returns_json_401(): void
    {
        $response = $this->call('GET', '/api/business/pack05/readiness')
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Unauthenticated.']);

        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame('no-cache', $response->headers->get('Pragma'));
        $this->assertSame('0', $response->headers->get('Expires'));
    }

    public function test_api_health_response_is_not_cacheable(): void
    {
        $response = $this->getJson('/api/health')
            ->assertOk()
            ->assertHeader('Pragma', 'no-cache')
            ->assertHeader('Expires', '0');

        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    /**
     * An allowed origin receives the Access-Control-Allow-Origin response header.
     */
    public function test_cors_allows_configured_origin(): void
    {
        config(['cors.allowed_origins' => ['http://spa-test.example']]);

        $this->withHeaders(['Origin' => 'http://spa-test.example'])
            ->getJson('/api/health')
            ->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', 'http://spa-test.example');
    }

    /**
     * An origin that is not in the allowlist does not receive a CORS header.
     * Note: the request itself succeeds (CORS is a browser mechanism, not an
     * API authorization guard — the API authorization layer enforces isolation).
     */
    public function test_cors_blocks_unconfigured_origin(): void
    {
        config(['cors.allowed_origins' => ['http://spa-test.example']]);

        $response = $this->withHeaders(['Origin' => 'http://evil.example.com'])
            ->getJson('/api/health')
            ->assertOk();

        $this->assertFalse(
            $response->headers->has('Access-Control-Allow-Origin'),
            'Non-allowlisted origin must not receive Access-Control-Allow-Origin header.'
        );
        $this->assertContains('Origin', $response->baseResponse->getVary());
    }

    public static function corsPreflightOrigins(): array
    {
        return [
            'approved' => ['http://spa-test.example', true],
            'unapproved' => ['http://spa-test.example.evil.test', false],
        ];
    }

    #[DataProvider('corsPreflightOrigins')]
    public function test_cors_preflight_uses_exact_origin_matching(string $origin, bool $allowed): void
    {
        config(['cors.allowed_origins' => ['http://spa-test.example']]);

        $response = $this->optionsJson('/api/business/employees/1/reset-password', [], [
            'Origin' => $origin,
            'Access-Control-Request-Method' => 'POST',
            'Access-Control-Request-Headers' => 'authorization, content-type',
        ])->assertNoContent();

        $this->assertContains('Origin', $response->baseResponse->getVary());
        $response->assertHeaderMissing('Access-Control-Allow-Credentials');
        if ($allowed) {
            $response->assertHeader('Access-Control-Allow-Origin', $origin)
                ->assertHeader('Access-Control-Allow-Methods', 'GET, POST, PATCH, DELETE, OPTIONS')
                ->assertHeader('Access-Control-Allow-Headers', 'content-type, authorization, accept, x-requested-with');
        } else {
            $response->assertHeaderMissing('Access-Control-Allow-Origin')
                ->assertHeaderMissing('Access-Control-Allow-Headers');
        }
    }

    public function test_cors_config_never_contains_wildcard(): void
    {
        $this->assertSame(
            ['http://192.168.1.50:5173', 'https://app.example.test'],
            $this->configuredCorsOrigins(' http://192.168.1.50:5173 ,*,https://*.example.test,https://app.example.test,https://app.example.test,https://bad.example.test/path')
        );
    }

    public function test_cors_default_config_contains_only_loopback_origins(): void
    {
        $this->assertSame(
            ['http://127.0.0.1:5173', 'http://127.0.0.1:5174', 'http://127.0.0.1:5175'],
            $this->configuredCorsOrigins(null)
        );
    }

    public function test_cors_without_origin_omits_allow_origin_header(): void
    {
        config(['cors.allowed_origins' => ['http://spa-test.example']]);
        $this->getJson('/api/health')->assertOk()->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    private function configuredCorsOrigins(?string $value): array
    {
        $name = 'CORS_ALLOWED_ORIGINS';
        $environment = $_ENV[$name] ?? null;
        $server = $_SERVER[$name] ?? null;
        $process = getenv($name);
        unset($_ENV[$name], $_SERVER[$name]);
        putenv($name);
        if ($value !== null) {
            $_ENV[$name] = $value;
        }

        try {
            $config = require base_path('config/cors.php');

            return $config['allowed_origins'];
        } finally {
            unset($_ENV[$name]);
            if ($environment !== null) {
                $_ENV[$name] = $environment;
            }
            if ($server !== null) {
                $_SERVER[$name] = $server;
            }
            putenv($process === false ? $name : $name.'='.$process);
        }
    }

    // -------------------------------------------------------------------------
    // Employee Password Reset — Happy Path
    // -------------------------------------------------------------------------

    /**
     * An owner can reset a staff member's password by providing their own
     * current password. The employee's existing tokens are revoked.
     */
    public function test_owner_can_reset_employee_password(): void
    {
        $ownerPassword = 'OwnerSecret-99999';
        $restaurant    = $this->asOwner('moka', $ownerPassword);
        $employee      = $this->makeEmployee($restaurant, 'waiter', 'OldPass-11111');

        // Give the employee an existing live token so we can verify it is revoked.
        $employee->createToken('kitchen-tablet', ['business']);
        $employee->createToken('service-phone', ['business']);
        $this->assertDatabaseHas('personal_access_tokens', ['tokenable_id' => $employee->id]);

        $response = $this->postJson('/api/business/employees/' . $employee->id . '/reset-password', [
            'current_password' => $ownerPassword,
            'password'         => 'NewStrongPass-22222',
        ]);

        $response->assertNoContent()->assertHeaderMissing('Authorization');

        // Password was actually changed.
        $newHash = DB::table('users')->where('id', $employee->id)->value('password');
        $this->assertFalse(Hash::check('OldPass-11111', $newHash),  'Old password must no longer work.');
        $this->assertTrue(Hash::check('NewStrongPass-22222', $newHash), 'New password must be accepted.');

        // All employee tokens are revoked; the owner's own token is untouched.
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $employee->id]);
        $this->getJson('/api/user')->assertOk()->assertJsonPath('role', 'owner');
    }

    /**
     * After a password reset, the employee's former token is rejected by the API.
     */
    public function test_revoked_employee_token_is_rejected_after_reset(): void
    {
        $ownerPassword = 'OwnerSecret-99999';
        $restaurant    = $this->asOwner('moka', $ownerPassword);
        $employee      = $this->makeEmployee($restaurant, 'cashier');

        $staleToken = $employee->createToken('pos-terminal', ['business'])->plainTextToken;

        $this->postJson('/api/business/employees/' . $employee->id . '/reset-password', [
            'current_password' => $ownerPassword,
            'password'         => 'BrandNewPass-33333',
        ])->assertNoContent();

        // The employee's former token must now be rejected.
        $this->withToken($staleToken);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/business/operations')->assertUnauthorized();

        $this->flushHeaders();
        $this->postJson('/api/login/business', [
            'email' => $employee->email,
            'password' => 'StaffPass-11111',
        ])->assertUnprocessable();
        $this->postJson('/api/login/business', [
            'email' => $employee->email,
            'password' => 'BrandNewPass-33333',
        ])->assertOk()->assertJsonStructure(['token', 'user']);
    }

    public function test_password_reset_rate_limit_applies_across_targets(): void
    {
        $restaurant = $this->asOwner();
        $payload = ['current_password' => 'WrongPassword-00000', 'password' => 'NewStrongPass-22222'];

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $employee = $this->makeEmployee($restaurant);
            $this->postJson("/api/business/employees/{$employee->id}/reset-password", $payload)
                ->assertForbidden();
        }

        $employee = $this->makeEmployee($restaurant);
        $this->postJson("/api/business/employees/{$employee->id}/reset-password", $payload)
            ->assertTooManyRequests()
            ->assertHeader('Retry-After');
    }

    // -------------------------------------------------------------------------
    // Employee Password Reset — Authorization
    // -------------------------------------------------------------------------

    /**
     * Owner re-authentication (current_password) is mandatory.
     * A wrong password is rejected with 403 regardless of token validity.
     */
    public function test_wrong_owner_password_is_rejected(): void
    {
        $restaurant = $this->asOwner('moka', 'OwnerSecret-99999');
        $employee   = $this->makeEmployee($restaurant, 'kitchen');

        $this->postJson('/api/business/employees/' . $employee->id . '/reset-password', [
            'current_password' => 'WrongPassword-00000',
            'password'         => 'NewStrongPass-22222',
        ])->assertForbidden();

        // Password must be unchanged.
        $this->assertTrue(Hash::check('StaffPass-11111', DB::table('users')->where('id', $employee->id)->value('password')));
    }

    /**
     * Missing current_password fails validation, not authentication.
     */
    public function test_missing_owner_password_is_unprocessable(): void
    {
        $restaurant = $this->asOwner();
        $employee   = $this->makeEmployee($restaurant, 'bar');

        $this->postJson('/api/business/employees/' . $employee->id . '/reset-password', [
            'password' => 'NewStrongPass-22222',
        ])->assertUnprocessable();
    }

    /**
     * A new password shorter than 12 characters is rejected.
     */
    public function test_short_new_password_is_rejected(): void
    {
        $restaurant = $this->asOwner('moka', 'OwnerSecret-99999');
        $employee   = $this->makeEmployee($restaurant, 'waiter');

        $this->postJson('/api/business/employees/' . $employee->id . '/reset-password', [
            'current_password' => 'OwnerSecret-99999',
            'password'         => 'short',
        ])->assertUnprocessable();
    }

    public function test_reset_rejects_passwords_bcrypt_cannot_safely_hash(): void
    {
        config(['hashing.driver' => 'bcrypt']);
        $restaurant = $this->asOwner();
        $employee = $this->makeEmployee($restaurant);

        foreach ([str_repeat('é', 37), "NewStrongPass\0-22222"] as $password) {
            $this->postJson('/api/business/employees/'.$employee->id.'/reset-password', [
                'current_password' => 'OwnerSecret-99999',
                'password' => $password,
            ])->assertUnprocessable()->assertJsonValidationErrors('password');
        }
        $this->assertTrue(Hash::check('StaffPass-11111', $employee->fresh()->password));
    }

    /**
     * A non-owner role (e.g., waiter) cannot access the password reset endpoint.
     */
    public function test_non_owner_cannot_reset_passwords(): void
    {
        $restaurant = (int) DB::table('restaurants')->where('slug', 'moka')->value('id');
        $waiter     = $this->makeEmployee($restaurant, 'waiter');
        $target     = $this->makeEmployee($restaurant, 'kitchen');

        $this->withToken($waiter->createToken('t', ['business'])->plainTextToken);
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/business/employees/' . $target->id . '/reset-password', [
            'current_password' => 'StaffPass-11111',
            'password'         => 'NewStrongPass-22222',
        ])->assertForbidden();
    }

    // -------------------------------------------------------------------------
    // Employee Password Reset — Tenant Isolation
    // -------------------------------------------------------------------------

    /**
     * An owner from restaurant A cannot reset the password of an employee in restaurant B.
     */
    public function test_cross_restaurant_reset_is_not_found(): void
    {
        $mokaId   = $this->asOwner('moka', 'OwnerSecret-99999');
        $romaId   = (int) DB::table('restaurants')->where('slug', 'roma')->value('id');
        $romaStaff = $this->makeEmployee($romaId, 'waiter');

        $this->postJson('/api/business/employees/' . $romaStaff->id . '/reset-password', [
            'current_password' => 'OwnerSecret-99999',
            'password'         => 'NewStrongPass-22222',
        ])->assertNotFound();
    }

    /**
     * An owner cannot reset their own password through this endpoint.
     * (Owners are excluded by the whereIn role guard.)
     */
    public function test_owner_cannot_reset_own_password_via_this_endpoint(): void
    {
        $restaurant = $this->asOwner('moka', 'OwnerSecret-99999');
        $ownerId    = (int) DB::table('users')->where('email', 'moka@restoflow.test')->value('id');

        $this->postJson('/api/business/employees/' . $ownerId . '/reset-password', [
            'current_password' => 'OwnerSecret-99999',
            'password'         => 'NewStrongPass-22222',
        ])->assertNotFound();
    }

    /**
     * A super_admin account cannot be targeted (no restaurant_id match).
     */
    public function test_super_admin_cannot_be_reset_via_employee_endpoint(): void
    {
        $this->asOwner('moka', 'OwnerSecret-99999');
        $superAdminId = (int) DB::table('users')->where('email', 'admin@restoflow.test')->value('id');

        $this->postJson('/api/business/employees/' . $superAdminId . '/reset-password', [
            'current_password' => 'OwnerSecret-99999',
            'password'         => 'NewStrongPass-22222',
        ])->assertNotFound();
    }

    // -------------------------------------------------------------------------
    // Employee Password Reset — API Response Safety
    // -------------------------------------------------------------------------

    /**
     * The password reset response body must not contain any password-related fields.
     */
    public function test_response_does_not_leak_password(): void
    {
        $ownerPassword = 'OwnerSecret-99999';
        $restaurant    = $this->asOwner('moka', $ownerPassword);
        $employee      = $this->makeEmployee($restaurant);

        $response = $this->postJson('/api/business/employees/' . $employee->id . '/reset-password', [
            'current_password' => $ownerPassword,
            'password'         => 'NewStrongPass-22222',
        ]);

        // 204 No Content — there must be no body at all.
        $response->assertNoContent();
        $this->assertEmpty($response->getContent());
    }

    // -------------------------------------------------------------------------
    // Backward Compatibility
    // -------------------------------------------------------------------------

    /**
     * The original PATCH /business/employees/{id} endpoint still works exactly
     * as before with only is_active in the body.
     */
    public function test_existing_update_employee_is_backward_compatible(): void
    {
        $restaurant = $this->asOwner();
        $employee   = $this->makeEmployee($restaurant, 'cashier');

        // Deactivate.
        $this->patchJson('/api/business/employees/' . $employee->id, ['is_active' => false])
            ->assertNoContent();
        $this->assertSame(0, (int) DB::table('users')->where('id', $employee->id)->value('is_active'));

        // Reactivate.
        $this->patchJson('/api/business/employees/' . $employee->id, ['is_active' => true])
            ->assertNoContent();
        $this->assertSame(1, (int) DB::table('users')->where('id', $employee->id)->value('is_active'));
    }

    /**
     * The PATCH endpoint still rejects an employee from another restaurant.
     */
    public function test_existing_update_employee_cross_restaurant_still_rejected(): void
    {
        $this->asOwner('moka');
        $romaId    = (int) DB::table('restaurants')->where('slug', 'roma')->value('id');
        $romaStaff = $this->makeEmployee($romaId, 'waiter');

        $this->patchJson('/api/business/employees/' . $romaStaff->id, ['is_active' => false])
            ->assertNotFound();
    }
}
