<?php

namespace App\Support\Sync;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class BranchSyncCipher
{
    /**
     * Encrypt an explicitly prepared payload with the branch's active data key.
     * The data key is separately wrapped by Laravel's application key at rest.
     *
     * @return array{key_version:int,nonce:string,ciphertext:string,payload_hash:string}
     */
    public function encrypt(int $restaurantId, int $branchId, int $actorId, array $payload): array
    {
        $branch = DB::table('restaurant_branches')->where('restaurant_id', $restaurantId)
            ->where('id', $branchId)->lockForUpdate()->first();
        abort_unless($branch, 404);

        $key = $this->activeKey($restaurantId, $branchId, $actorId);
        $keyBytes = base64_decode(Crypt::decryptString($key->wrapped_key), true);
        if ($keyBytes === false || strlen($keyBytes) !== 32) {
            throw new RuntimeException('Branch sync encryption key is invalid.');
        }

        $nonce = random_bytes(12);
        $plaintext = null;
        try {
            $plaintext = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $keyBytes, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        } finally {
            if (function_exists('sodium_memzero')) {
                sodium_memzero($keyBytes);
                if (is_string($plaintext)) {
                    sodium_memzero($plaintext);
                }
            }
        }
        if ($ciphertext === false) {
            throw new RuntimeException('Branch sync encryption failed.');
        }

        $combinedCiphertext = $ciphertext.$tag;
        $encodedNonce = base64_encode($nonce);
        $encodedCiphertext = base64_encode($combinedCiphertext);

        return [
            'key_version' => (int) $key->key_version,
            'nonce' => $encodedNonce,
            'ciphertext' => $encodedCiphertext,
            'payload_hash' => hash('sha256', $encodedNonce."\0".$encodedCiphertext),
        ];
    }

    /**
     * Decrypt an authenticated event envelope using only the retained key for
     * its exact restaurant, branch, and key version.
     *
     * @return array<string, mixed>
     */
    public function decryptPayload(
        int $restaurantId,
        int $branchId,
        int $keyVersion,
        string $encodedNonce,
        string $encodedCiphertext,
        string $payloadHash,
    ): array {
        abort_unless(hash_equals(hash('sha256', $encodedNonce."\0".$encodedCiphertext), $payloadHash), 422,
            'Sync envelope integrity check failed.');

        $nonce = base64_decode($encodedNonce, true);
        $combinedCiphertext = base64_decode($encodedCiphertext, true);
        abort_unless($nonce !== false && strlen($nonce) === 12
            && $combinedCiphertext !== false && strlen($combinedCiphertext) >= 16, 422,
            'Sync envelope is invalid.');

        $key = DB::table('sync_branch_keys')->where('restaurant_id', $restaurantId)
            ->where('branch_id', $branchId)->where('key_version', $keyVersion)->first();
        if (! $key) {
            throw new RuntimeException('Sync event key version is unavailable.');
        }

        try {
            $keyBytes = base64_decode(Crypt::decryptString($key->wrapped_key), true);
        } catch (\Throwable $exception) {
            throw new RuntimeException('Sync event key cannot be opened.', previous: $exception);
        }

        if ($keyBytes === false || strlen($keyBytes) !== 32) {
            throw new RuntimeException('Sync event key is invalid.');
        }

        $plaintext = null;
        try {
            $tag = substr($combinedCiphertext, -16);
            $ciphertext = substr($combinedCiphertext, 0, -16);
            $plaintext = openssl_decrypt($ciphertext, 'aes-256-gcm', $keyBytes, OPENSSL_RAW_DATA, $nonce, $tag);
            if ($plaintext === false) {
                throw new RuntimeException('Sync event authentication failed.');
            }

            $payload = json_decode($plaintext, true, 32, JSON_THROW_ON_ERROR);
            if (! is_array($payload)) {
                throw new RuntimeException('Sync event payload is invalid.');
            }

            return $payload;
        } catch (\JsonException $exception) {
            throw new RuntimeException('Sync event payload is invalid.', previous: $exception);
        } finally {
            if (function_exists('sodium_memzero')) {
                sodium_memzero($keyBytes);
                if (is_string($plaintext)) {
                    sodium_memzero($plaintext);
                }
            }
        }
    }

    /** Rotate branch key material while retaining every old key for pending history. */
    public function rotate(int $restaurantId, int $branchId, int $actorId): int
    {
        return DB::transaction(function () use ($restaurantId, $branchId, $actorId): int {
            $branch = DB::table('restaurant_branches')->where('restaurant_id', $restaurantId)
                ->where('id', $branchId)->lockForUpdate()->first();
            abort_unless($branch, 404);
            $active = DB::table('sync_branch_keys')->where('branch_id', $branchId)
                ->where('active', true)->lockForUpdate()->first();

            $version = $active ? ((int) $active->key_version + 1) : 1;
            DB::table('sync_branch_keys')->where('branch_id', $branchId)->where('active', true)
                ->update(['active' => false, 'active_branch_id' => null, 'updated_at' => now()]);
            $this->storeKey($restaurantId, $branchId, $version, $actorId, 'branch_key_rotated');

            return $version;
        });
    }

    /**
     * Export only the active key and keys needed by unacknowledged events for
     * an explicitly authenticated enrollment exchange. The caller must send
     * this bundle only over the verified enrollment TLS connection.
     *
     * @return array{active_key_version:int,key_ring:array<int,array{version:int,key:string}>}
     */
    public function enrollmentKeyRing(int $restaurantId, int $branchId, int $actorId): array
    {
        $branch = DB::table('restaurant_branches')->where('restaurant_id', $restaurantId)
            ->where('id', $branchId)->lockForUpdate()->first();
        abort_unless($branch, 404);

        $active = $this->activeKey($restaurantId, $branchId, $actorId);
        $neededVersions = DB::table('sync_outbox_events')->where('branch_id', $branchId)
            ->where('status', '!=', 'acknowledged')->distinct()->pluck('key_version')
            ->map(static fn ($version): int => (int) $version)->all();
        $neededVersions[] = (int) $active->key_version;
        $neededVersions = array_values(array_unique($neededVersions));
        sort($neededVersions, SORT_NUMERIC);

        $keyRing = [];
        foreach ($neededVersions as $version) {
            $row = DB::table('sync_branch_keys')->where('restaurant_id', $restaurantId)
                ->where('branch_id', $branchId)->where('key_version', $version)->first();
            abort_unless($row, 409, 'A key required by pending synchronization events is unavailable.');
            try {
                $bytes = base64_decode(Crypt::decryptString($row->wrapped_key), true);
            } catch (\Throwable $exception) {
                throw new RuntimeException('A branch sync key cannot be opened for enrollment.', previous: $exception);
            }
            if ($bytes === false || strlen($bytes) !== 32) {
                throw new RuntimeException('A branch sync key is invalid for enrollment.');
            }
            $keyRing[] = ['version' => $version, 'key' => base64_encode($bytes)];
            if (function_exists('sodium_memzero')) {
                sodium_memzero($bytes);
            }
        }

        return ['active_key_version' => (int) $active->key_version, 'key_ring' => $keyRing];
    }

    private function activeKey(int $restaurantId, int $branchId, int $actorId): object
    {
        $key = DB::table('sync_branch_keys')->where('restaurant_id', $restaurantId)
            ->where('branch_id', $branchId)->where('active', true)->lockForUpdate()->first();
        if ($key) {
            return $key;
        }

        $version = (int) DB::table('sync_branch_keys')->where('branch_id', $branchId)->max('key_version') + 1;

        return $this->storeKey($restaurantId, $branchId, $version, $actorId, 'branch_key_created');
    }

    private function storeKey(int $restaurantId, int $branchId, int $version, ?int $actorId, string $eventType): object
    {
        $bytes = random_bytes(32);
        try {
            $wrapped = Crypt::encryptString(base64_encode($bytes));
        } finally {
            if (function_exists('sodium_memzero')) {
                sodium_memzero($bytes);
            }
        }
        $id = DB::table('sync_branch_keys')->insertGetId([
            'restaurant_id' => $restaurantId,
            'branch_id' => $branchId,
            'active_branch_id' => $branchId,
            'key_version' => $version,
            'wrapped_key' => $wrapped,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        if ($actorId !== null) {
            DB::table('sync_security_events')->insert([
                'event_uuid' => (string) Str::uuid(), 'restaurant_id' => $restaurantId,
                'branch_id' => $branchId, 'actor_id' => $actorId,
                'event_type' => $eventType, 'occurred_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return DB::table('sync_branch_keys')->where('id', $id)->first();
    }
}
