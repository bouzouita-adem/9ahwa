<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Sync\BranchSyncCipher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

final class SyncEnrollmentController extends Controller
{
    public function registerBranch(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'size:64', 'regex:/^[A-Za-z0-9]+$/'],
            'restaurant_uuid' => ['required', 'uuid'],
            'branch_uuid' => ['required', 'uuid'],
            'active_key_version' => ['required', 'integer', 'min:1'],
            'key_ring' => ['required', 'array', 'min:1', 'max:32'],
            'key_ring.*.version' => ['required', 'integer', 'min:1'],
            'key_ring.*.key' => ['required', 'string', 'size:44'],
        ]);
        $keyRing = $this->validateKeyRing($data['key_ring'], (int) $data['active_key_version']);
        $registrationPayloadHash = hash('sha256', json_encode([
            'restaurant_uuid' => $data['restaurant_uuid'], 'branch_uuid' => $data['branch_uuid'],
            'active_key_version' => (int) $data['active_key_version'], 'key_ring' => $data['key_ring'],
        ], JSON_THROW_ON_ERROR));

        $result = DB::transaction(function () use ($data, $keyRing, $registrationPayloadHash): array {
            $enrollment = DB::table('sync_cloud_enrollments')->where('code_hash', hash('sha256', $data['code']))
                ->lockForUpdate()->first();
            abort_unless($enrollment && $enrollment->revoked_at === null, 404,
                'Sync enrollment is invalid or expired.');

            if ($enrollment->accepted_at !== null) {
                abort_unless(hash_equals((string) $enrollment->registration_payload_hash, $registrationPayloadHash)
                    && $enrollment->device_token_ciphertext && $enrollment->installation_uuid, 409,
                    'Sync enrollment was already used by another installation.');
                $device = DB::table('sync_devices')->where('installation_uuid', $enrollment->installation_uuid)
                    ->where('status', 'active')->first();
                abort_unless($device, 409, 'The enrolled installation has been revoked.');

                return ['installation_uuid' => $enrollment->installation_uuid,
                    'device_token' => Crypt::decryptString($enrollment->device_token_ciphertext)];
            }

            abort_unless(now()->lessThan($enrollment->expires_at), 404, 'Sync enrollment is invalid or expired.');
            $restaurant = DB::table('restaurants')->where('id', $enrollment->restaurant_id)
                ->where('group_id', $enrollment->group_id)->where('sync_uuid', $data['restaurant_uuid'])
                ->where('active', true)->lockForUpdate()->first();
            $branch = DB::table('restaurant_branches')->where('id', $enrollment->branch_id)
                ->where('restaurant_id', $enrollment->restaurant_id)->where('sync_uuid', $data['branch_uuid'])
                ->where('active', true)->lockForUpdate()->first();
            abort_unless($restaurant && $branch, 403, 'Sync enrollment scope is not authorized.');
            abort_if(DB::table('sync_devices')->where('branch_id', $branch->id)->where('status', 'active')->exists(),
                409, 'This branch already has an active installation.');

            foreach ($keyRing as $version => $bytes) {
                $existing = DB::table('sync_branch_keys')->where('restaurant_id', $restaurant->id)
                    ->where('branch_id', $branch->id)->where('key_version', $version)->first();
                if ($existing) {
                    $existingBytes = base64_decode(Crypt::decryptString($existing->wrapped_key), true);
                    $same = $existingBytes !== false && hash_equals($existingBytes, $bytes);
                    if (function_exists('sodium_memzero') && is_string($existingBytes)) {
                        sodium_memzero($existingBytes);
                    }
                    abort_unless($same, 409, 'A sync key version already exists with different key material.');
                }
            }

            DB::table('sync_branch_keys')->where('branch_id', $branch->id)->where('active', true)->update([
                'active' => false, 'active_branch_id' => null, 'updated_at' => now(),
            ]);
            foreach ($keyRing as $version => $bytes) {
                if (! DB::table('sync_branch_keys')->where('branch_id', $branch->id)->where('key_version', $version)->exists()) {
                    DB::table('sync_branch_keys')->insert([
                        'restaurant_id' => $restaurant->id, 'branch_id' => $branch->id,
                        'active_branch_id' => $version === (int) $data['active_key_version'] ? $branch->id : null,
                        'key_version' => $version, 'wrapped_key' => Crypt::encryptString(base64_encode($bytes)),
                        'active' => $version === (int) $data['active_key_version'],
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                } elseif ($version === (int) $data['active_key_version']) {
                    DB::table('sync_branch_keys')->where('branch_id', $branch->id)->where('key_version', $version)
                        ->update(['active' => true, 'active_branch_id' => $branch->id, 'updated_at' => now()]);
                }
            }

            $installationUuid = (string) Str::uuid();
            $deviceToken = bin2hex(random_bytes(32));
            DB::table('sync_devices')->insert([
                'device_uuid' => $installationUuid, 'installation_uuid' => $installationUuid,
                'restaurant_id' => $restaurant->id, 'branch_id' => $branch->id,
                'authority_branch_id' => $branch->id, 'created_by' => $enrollment->created_by,
                'token_hash' => hash('sha256', $deviceToken), 'status' => 'active',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('sync_cloud_enrollments')->where('id', $enrollment->id)->update([
                'installation_uuid' => $installationUuid,
                'device_token_hash' => hash('sha256', $deviceToken),
                'device_token_ciphertext' => Crypt::encryptString($deviceToken),
                'registration_payload_hash' => $registrationPayloadHash,
                'accepted_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('sync_security_events')->insert([
                'event_uuid' => (string) Str::uuid(), 'restaurant_id' => $restaurant->id,
                'branch_id' => $branch->id, 'actor_id' => $enrollment->created_by,
                'device_uuid' => $installationUuid, 'event_type' => 'cloud_branch_enrolled',
                'occurred_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);

            return ['installation_uuid' => $installationUuid, 'device_token' => $deviceToken];
        });

        return response()->json($result);
    }

    public function enrollBranch(Request $request, int $branchId, BranchSyncCipher $cipher): JsonResponse
    {
        $authenticated = $request->user();
        abort_unless($authenticated && $authenticated->tokenCan('business'), 403);
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:255'],
            'cloud_url' => ['required', 'url', 'max:2048'],
            'code' => ['required', 'string', 'size:64', 'regex:/^[A-Za-z0-9]+$/'],
        ]);
        $cloudUrl = $this->normalizedCloudUrl($data['cloud_url']);
        $keyRing = DB::transaction(function () use ($request, $authenticated, $branchId, $data, $cloudUrl, $cipher): array {
            $owner = User::query()->whereKey($authenticated->id)->lockForUpdate()->first();
            abort_unless($owner && $owner->is_active && $owner->role === 'owner'
                && (int) $owner->restaurant_id === (int) $authenticated->restaurant_id
                && Hash::check($data['current_password'], $owner->password), 403,
                'Owner re-authentication failed.');
            $branch = DB::table('restaurant_branches')->where('restaurant_id', $owner->restaurant_id)
                ->where('id', $branchId)->where('active', true)->lockForUpdate()->first();
            abort_unless($branch && DB::table('restaurants')->where('id', $owner->restaurant_id)
                ->where('active', true)->exists(), 404);
            abort_if(DB::table('sync_devices')->where('branch_id', $branchId)->where('status', 'active')->exists(),
                409, 'This branch already has an active sync installation.');
            abort_if(DB::table('sync_control_outbox_events')->where('branch_id', $branchId)
                ->where('event_type', 'device.revoked')->where('status', '!=', 'acknowledged')->exists(),
                409, 'The previous installation revocation must be acknowledged before re-enrollment.');

            $attempt = DB::table('sync_enrollment_attempts')->where('branch_id', $branchId)->lockForUpdate()->first();
            $codeHash = hash('sha256', $data['code']);
            if ($attempt) {
                abort_unless($attempt->status === 'pending' && hash_equals($attempt->code_hash, $codeHash)
                    && hash_equals($attempt->cloud_url, $cloudUrl), 409,
                    'A different enrollment attempt is already pending for this branch.');
                return json_decode(Crypt::decryptString($attempt->branch_key_ring_ciphertext), true,
                    32, JSON_THROW_ON_ERROR);
            }

            $bundle = $cipher->enrollmentKeyRing((int) $owner->restaurant_id, $branchId, (int) $owner->id);
            DB::table('sync_enrollment_attempts')->insert([
                'branch_id' => $branchId, 'code_hash' => $codeHash, 'cloud_url' => $cloudUrl,
                'branch_key_ring_ciphertext' => Crypt::encryptString(json_encode($bundle, JSON_THROW_ON_ERROR)),
                'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
            ]);

            return $bundle;
        });

        $restaurantUuid = (string) DB::table('restaurants')->where('id', $authenticated->restaurant_id)->value('sync_uuid');
        $branchUuid = (string) DB::table('restaurant_branches')->where('id', $branchId)->value('sync_uuid');
        abort_unless(Str::isUuid($restaurantUuid) && Str::isUuid($branchUuid), 409,
            'Sync identities are unavailable for this branch.');

        try {
            $response = Http::timeout(12)->withOptions(['allow_redirects' => false])->acceptJson()
                ->post($cloudUrl.'/api/sync/v1/enroll', [
                    'code' => $data['code'], 'restaurant_uuid' => $restaurantUuid,
                    'branch_uuid' => $branchUuid, 'active_key_version' => $keyRing['active_key_version'],
                    'key_ring' => $keyRing['key_ring'],
                ]);
        } catch (\Throwable) {
            abort(503, 'Cloud enrollment could not be reached; the protected retry state was retained.');
        }
        abort_unless($response->successful(), $response->status() === 409 ? 409 : 502,
            'Cloud enrollment was not accepted; the protected retry state was retained.');
        $remote = $response->json();
        abort_unless(is_array($remote) && Str::isUuid($remote['installation_uuid'] ?? null)
            && is_string($remote['device_token'] ?? null)
            && preg_match('/^[a-f0-9]{64}$/', $remote['device_token']) === 1, 502,
            'Cloud enrollment response was invalid.');

        DB::transaction(function () use ($request, $authenticated, $branchId, $data, $cloudUrl, $remote): void {
            $owner = User::query()->whereKey($authenticated->id)->lockForUpdate()->first();
            abort_unless($owner && $owner->is_active && $owner->role === 'owner'
                && (int) $owner->restaurant_id === (int) $authenticated->restaurant_id
                && Hash::check($data['current_password'], $owner->password), 403,
                'Owner re-authentication failed.');
            $branch = DB::table('restaurant_branches')->where('restaurant_id', $owner->restaurant_id)
                ->where('id', $branchId)->where('active', true)->lockForUpdate()->first();
            abort_unless($branch, 404);
            abort_if(DB::table('sync_devices')->where('branch_id', $branchId)->where('status', 'active')->exists(),
                409, 'This branch already has an active sync installation.');

            DB::table('sync_devices')->insert([
                'device_uuid' => $remote['installation_uuid'], 'installation_uuid' => $remote['installation_uuid'],
                'restaurant_id' => $owner->restaurant_id, 'branch_id' => $branchId,
                'authority_branch_id' => $branchId, 'created_by' => $owner->id,
                'token_hash' => hash('sha256', $remote['device_token']), 'status' => 'active',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('sync_installation_secrets')->updateOrInsert(['branch_id' => $branchId], [
                'installation_uuid' => $remote['installation_uuid'], 'cloud_url' => $cloudUrl,
                'device_token_ciphertext' => Crypt::encryptString($remote['device_token']), 'updated_at' => now(),
            ]);
            DB::table('sync_enrollment_attempts')->where('branch_id', $branchId)->update([
                'status' => 'completed', 'installation_uuid' => $remote['installation_uuid'], 'updated_at' => now(),
            ]);
            DB::table('sync_financial_sequences')->insertOrIgnore([
                'restaurant_id' => $owner->restaurant_id, 'branch_id' => $branchId, 'last_sequence' => 0,
                'watermark_report_uuid' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('sync_security_events')->insert([
                'event_uuid' => (string) Str::uuid(), 'restaurant_id' => $owner->restaurant_id,
                'branch_id' => $branchId, 'actor_id' => $owner->id,
                'device_uuid' => $remote['installation_uuid'], 'event_type' => 'branch_installation_enrolled',
                'occurred_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        return response()->json(['installation_uuid' => $remote['installation_uuid'], 'status' => 'active'], 201);
    }

    /** @param array<int,array{version:int,key:string}> $entries @return array<int,string> */
    private function validateKeyRing(array $entries, int $activeVersion): array
    {
        $ring = [];
        foreach ($entries as $entry) {
            $version = (int) ($entry['version'] ?? 0);
            $bytes = base64_decode((string) ($entry['key'] ?? ''), true);
            abort_unless($version > 0 && ! array_key_exists($version, $ring)
                && $bytes !== false && strlen($bytes) === 32, 422, 'Sync key exchange payload is invalid.');
            $ring[$version] = $bytes;
        }
        abort_unless(array_key_exists($activeVersion, $ring), 422, 'Active sync key is missing from the exchange.');
        ksort($ring, SORT_NUMERIC);

        return $ring;
    }

    private function normalizedCloudUrl(string $url): string
    {
        $parts = parse_url($url);
        abort_unless(is_array($parts) && isset($parts['host']) && ! isset($parts['user']) && ! isset($parts['pass'])
            && ! isset($parts['query']) && ! isset($parts['fragment']), 422, 'Cloud URL is invalid.');
        $host = strtolower((string) $parts['host']);
        $loopback = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        abort_unless(($parts['scheme'] ?? null) === 'https' || (($parts['scheme'] ?? null) === 'http' && $loopback),
            422, 'Cloud enrollment requires HTTPS outside loopback development.');

        if ($loopback && app()->environment(['local', 'testing'])) {
            return rtrim($url, '/');
        }

        $configured = (string) config('pack08.sync_cloud_url', '');
        $trusted = parse_url($configured);
        abort_unless($configured !== '' && is_array($trusted) && ($trusted['scheme'] ?? null) === 'https'
            && strtolower((string) ($trusted['host'] ?? '')) === $host
            && (int) ($trusted['port'] ?? 443) === (int) ($parts['port'] ?? 443)
            && ! isset($trusted['user']) && ! isset($trusted['pass'])
            && ! isset($trusted['query']) && ! isset($trusted['fragment']),
            422, 'Cloud enrollment must use the trusted HTTPS endpoint configured for this installation.');

        return rtrim($url, '/');
    }
}
