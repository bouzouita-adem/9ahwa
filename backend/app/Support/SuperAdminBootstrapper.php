<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class SuperAdminBootstrapper
{
    public const LOCK_KEY = 'restoflow:bootstrap-super-admin';

    public function create(string $name, string $email, string $password): int
    {
        $name = trim($name);
        $email = Str::lower(trim($email));

        if ($name === '' || strlen($name) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || strlen($email) > 255 || strlen($password) < 12 || strlen($password) > 128) {
            throw new RuntimeException('Bootstrap input is invalid.');
        }

        if (! Schema::hasTable('users') || ! Schema::hasTable('saas_admin_events')) {
            throw new RuntimeException('Bootstrap schema is incomplete.');
        }

        foreach (['name', 'email', 'password', 'restaurant_id', 'role', 'is_active'] as $column) {
            if (! Schema::hasColumn('users', $column)) {
                throw new RuntimeException('Bootstrap schema is incomplete.');
            }
        }

        if (! app()->environment('testing') && ! in_array(config('cache.default'), ['database', 'redis'], true)) {
            throw new RuntimeException('A shared lock-capable cache store is required.');
        }

        try {
            $lock = Cache::lock(self::LOCK_KEY, 120);
            if (! $lock->get()) {
                throw new RuntimeException('Another bootstrap operation is in progress.');
            }
        } catch (Throwable $exception) {
            if ($exception instanceof RuntimeException) {
                throw $exception;
            }
            throw new RuntimeException('A bootstrap lock could not be acquired.', previous: $exception);
        }

        try {
            return DB::transaction(function () use ($name, $email, $password): int {
                if (DB::table('users')->where('role', 'super_admin')->exists()) {
                    throw new RuntimeException('A Super Admin already exists.');
                }

                $now = now();
                $userId = (int) DB::table('users')->insertGetId([
                    'name' => $name,
                    'email' => $email,
                    'email_verified_at' => null,
                    'password' => Hash::make($password),
                    'remember_token' => null,
                    'restaurant_id' => null,
                    'role' => 'super_admin',
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                DB::table('saas_admin_events')->insert([
                    'actor_id' => $userId,
                    'restaurant_id' => null,
                    'target_type' => 'user',
                    'target_id' => $userId,
                    'event_type' => 'super_admin_bootstrapped',
                    'request_id' => (string) Str::uuid(),
                    'payload_hash' => null,
                    'before_state' => null,
                    'after_state' => json_encode([
                        'user_id' => $userId,
                        'role' => 'super_admin',
                        'is_active' => true,
                    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'created_at' => $now,
                ]);

                return $userId;
            });
        } finally {
            // The lock has a bounded lease, so a backend failure during release
            // cannot leave the one-time bootstrap permanently locked.
            try {
                $lock->release();
            } catch (Throwable) {
                // Expiry is the fallback release mechanism.
            }
        }
    }
}
