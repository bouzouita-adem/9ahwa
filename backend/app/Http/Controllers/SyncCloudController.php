<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SyncCloudController extends Controller
{
    public function installKeyRing(Request $request): JsonResponse
    {
        abort_unless(config('pack08.installation_role') === 'cloud', 404);
        $data = $request->validate([
            'event_uuid' => ['required', 'uuid'],
            'payload_hash' => ['required', 'regex:/^[a-f0-9]{64}$/'],
            'installation_uuid' => ['required', 'uuid'],
            'active_key_version' => ['required', 'integer', 'min:1'],
            'key_ring' => ['required', 'array', 'min:1', 'max:32'],
            'key_ring.*.version' => ['required', 'integer', 'min:1'],
            'key_ring.*.key' => ['required', 'string', 'size:44'],
        ]);
        $device = $this->activeDevice($request);
        abort_unless($device->installation_uuid === $data['installation_uuid'], 403,
            'Key ring is not scoped to this installation.');

        $ring = [];
        $lastVersion = 0;
        foreach ($data['key_ring'] as $entry) {
            $version = (int) $entry['version'];
            $bytes = base64_decode($entry['key'], true);
            abort_unless($version > $lastVersion && $bytes !== false && strlen($bytes) === 32
                && base64_encode($bytes) === $entry['key'], 422, 'Sync key exchange payload is invalid.');
            $ring[$version] = $bytes;
            $lastVersion = $version;
        }
        $activeVersion = (int) $data['active_key_version'];
        abort_unless(array_key_exists($activeVersion, $ring) && $activeVersion === $lastVersion, 422,
            'The active sync key version is invalid.');
        $canonicalRing = array_map(static fn (int $version, string $bytes): array => [
            'version' => $version, 'key' => base64_encode($bytes),
        ], array_keys($ring), array_values($ring));
        $expectedHash = hash('sha256', json_encode([
            'installation_uuid' => $data['installation_uuid'],
            'active_key_version' => $activeVersion, 'key_ring' => $canonicalRing,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        abort_unless(hash_equals($expectedHash, $data['payload_hash']), 409,
            'Sync key exchange integrity check failed.');

        try {
            $result = DB::transaction(function () use ($device, $data, $ring, $activeVersion): array {
            $lockedDevice = DB::table('sync_devices')->where('id', $device->id)->lockForUpdate()->first();
            abort_unless($lockedDevice && $lockedDevice->status === 'active'
                && $lockedDevice->installation_uuid === $data['installation_uuid'], 401);
            $branch = DB::table('restaurant_branches')->where('id', $lockedDevice->branch_id)
                ->where('restaurant_id', $lockedDevice->restaurant_id)->where('active', true)->lockForUpdate()->first();
            abort_unless($branch, 403, 'Sync scope is not authorized.');

            $prior = DB::table('sync_control_inbox_events')->where('event_uuid', $data['event_uuid'])
                ->lockForUpdate()->first();
            if ($prior) {
                abort_unless($prior->event_type === 'key_ring.updated'
                    && $prior->installation_uuid === $data['installation_uuid']
                    && hash_equals((string) $prior->payload_hash, $data['payload_hash']), 409,
                    'Control event identity was already used for different content.');

                return ['event_uuid' => $data['event_uuid'], 'payload_hash' => $data['payload_hash'],
                    'acknowledged' => true, 'duplicate' => true];
            }

            $existingRows = DB::table('sync_branch_keys')->where('restaurant_id', $lockedDevice->restaurant_id)
                ->where('branch_id', $lockedDevice->branch_id)->orderBy('key_version')->lockForUpdate()->get();
            $maxVersion = (int) $existingRows->max('key_version');
            $activeRow = $existingRows->firstWhere('active', true);
            $sameCurrentVersion = $activeRow && (int) $activeRow->key_version === $activeVersion;
            if ($activeVersion <= $maxVersion) {
                abort_unless($sameCurrentVersion, 409,
                    'Sync key version would roll back or replace installed key material.');
            } else {
                abort_unless($activeVersion === $maxVersion + 1, 409,
                    'Sync key versions must advance by exactly one.');
            }

            foreach ($ring as $version => $bytes) {
                $stored = $existingRows->firstWhere('key_version', $version);
                if ($stored) {
                    try {
                        $storedBytes = base64_decode(Crypt::decryptString($stored->wrapped_key), true);
                    } catch (\Throwable) {
                        abort(409, 'An installed sync key cannot be verified.');
                    }
                    $matches = $storedBytes !== false && hash_equals($storedBytes, $bytes);
                    if (function_exists('sodium_memzero') && is_string($storedBytes)) {
                        sodium_memzero($storedBytes);
                    }
                    abort_unless($matches, 409, 'An installed sync key version has different key material.');
                } else {
                    DB::table('sync_branch_keys')->insert([
                        'restaurant_id' => $lockedDevice->restaurant_id,
                        'branch_id' => $lockedDevice->branch_id, 'active_branch_id' => null,
                        'key_version' => $version, 'wrapped_key' => Crypt::encryptString(base64_encode($bytes)),
                        'active' => false, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }

            DB::table('sync_branch_keys')->where('branch_id', $lockedDevice->branch_id)
                ->where('active', true)->update(['active' => false, 'active_branch_id' => null, 'updated_at' => now()]);
            DB::table('sync_branch_keys')->where('branch_id', $lockedDevice->branch_id)
                ->where('key_version', $activeVersion)->update([
                    'active' => true, 'active_branch_id' => $lockedDevice->branch_id, 'updated_at' => now(),
                ]);
            DB::table('sync_control_inbox_events')->insert([
                'event_uuid' => $data['event_uuid'], 'restaurant_id' => $lockedDevice->restaurant_id,
                'branch_id' => $lockedDevice->branch_id, 'installation_uuid' => $data['installation_uuid'],
                'event_type' => 'key_ring.updated', 'payload_hash' => $data['payload_hash'],
                'processed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('sync_security_events')->insert([
                'event_uuid' => (string) Str::uuid(), 'restaurant_id' => $lockedDevice->restaurant_id,
                'branch_id' => $lockedDevice->branch_id, 'actor_id' => null,
                'device_uuid' => $lockedDevice->device_uuid, 'event_type' => 'cloud_key_ring_updated',
                'occurred_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);

            return ['event_uuid' => $data['event_uuid'], 'payload_hash' => $data['payload_hash'],
                'acknowledged' => true, 'duplicate' => false];
            });
        } finally {
            foreach ($ring as &$bytes) {
                if (function_exists('sodium_memzero')) {
                    sodium_memzero($bytes);
                }
            }
            unset($bytes);
        }

        return response()->json($result, $result['duplicate'] ? 200 : 202);
    }

    public function revokeInstallation(Request $request, string $installationUuid): JsonResponse
    {
        abort_unless(config('pack08.installation_role') === 'cloud', 404);
        $data = $request->validate([
            'event_uuid' => ['required', 'uuid'], 'payload_hash' => ['required', 'regex:/^[a-f0-9]{64}$/'],
        ]);
        $token = $request->bearerToken();
        abort_unless(is_string($token) && preg_match('/^[a-f0-9]{64}$/', $token) === 1, 401,
            'Invalid sync credentials.');
        abort_unless(hash_equals(hash('sha256', 'device.revoked|'.$installationUuid), $data['payload_hash']),
            409, 'Device revocation integrity check failed.');
        $device = DB::table('sync_devices')->where('installation_uuid', $installationUuid)
            ->where('token_hash', hash('sha256', $token))->first();
        abort_unless($device, 401, 'Invalid sync credentials.');

        $result = DB::transaction(function () use ($device, $data, $installationUuid): array {
            $lockedDevice = DB::table('sync_devices')->where('id', $device->id)->lockForUpdate()->first();
            abort_unless($lockedDevice && $lockedDevice->installation_uuid === $installationUuid, 401);
            $prior = DB::table('sync_control_inbox_events')->where('event_uuid', $data['event_uuid'])
                ->lockForUpdate()->first();
            if ($prior) {
                abort_unless($prior->event_type === 'device.revoked'
                    && $prior->installation_uuid === $installationUuid
                    && hash_equals((string) $prior->payload_hash, $data['payload_hash']), 409,
                    'Control event identity was already used for different content.');

                return ['event_uuid' => $data['event_uuid'], 'payload_hash' => $data['payload_hash'],
                    'acknowledged' => true, 'duplicate' => true];
            }
            $branch = DB::table('restaurant_branches')->where('id', $lockedDevice->branch_id)
                ->where('restaurant_id', $lockedDevice->restaurant_id)->first();
            abort_unless($branch, 403, 'Sync scope is not authorized.');
            $changed = $lockedDevice->status !== 'revoked';
            DB::table('sync_devices')->where('id', $lockedDevice->id)->update([
                'status' => 'revoked', 'authority_branch_id' => null, 'updated_at' => now(),
            ]);
            DB::table('sync_control_inbox_events')->insert([
                'event_uuid' => $data['event_uuid'], 'restaurant_id' => $lockedDevice->restaurant_id,
                'branch_id' => $lockedDevice->branch_id, 'installation_uuid' => $installationUuid,
                'event_type' => 'device.revoked', 'payload_hash' => $data['payload_hash'],
                'processed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($changed) {
                DB::table('sync_security_events')->insert([
                    'event_uuid' => (string) Str::uuid(), 'restaurant_id' => $lockedDevice->restaurant_id,
                    'branch_id' => $lockedDevice->branch_id, 'actor_id' => null,
                    'device_uuid' => $lockedDevice->device_uuid, 'event_type' => 'cloud_device_revoked',
                    'occurred_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            return ['event_uuid' => $data['event_uuid'], 'payload_hash' => $data['payload_hash'],
                'acknowledged' => true, 'duplicate' => ! $changed];
        });

        return response()->json($result, $result['duplicate'] ? 200 : 202);
    }

    public function pending(Request $request): JsonResponse
    {
        abort_unless(config('pack08.installation_role') === 'cloud', 404);
        $device = $this->activeDevice($request);
        $limit = min(100, max(1, (int) $request->query('limit', 50)));

        $events = DB::transaction(function () use ($device, $limit): array {
            $lockedDevice = DB::table('sync_devices')->where('id', $device->id)->lockForUpdate()->first();
            abort_unless($lockedDevice && $lockedDevice->status === 'active'
                && $lockedDevice->installation_uuid === $device->installation_uuid, 401);

            $allPending = DB::table('sync_outbox_events')->where('restaurant_id', $device->restaurant_id)
                ->where('branch_id', $device->branch_id)->where('authority_scope', 'group_owner')
                ->where('status', '!=', 'acknowledged')->orderBy('id')->limit(1000)->lockForUpdate()->get();

            $result = [];
            $aggregateHeads = [];
            foreach ($allPending as $event) {
                $aggregateKey = $event->aggregate_type.'|'.$event->aggregate_uuid;
                if (isset($aggregateHeads[$aggregateKey])) {
                    continue;
                }
                $aggregateHeads[$aggregateKey] = true;
                $due = $event->status === 'pending'
                    || ($event->status === 'processing' && $event->next_attempt_at !== null
                        && now()->gte($event->next_attempt_at));
                if (! $due) {
                    continue;
                }
                if (count($result) >= $limit) {
                    break;
                }
                DB::table('sync_outbox_events')->where('id', $event->id)->update([
                    'status' => 'processing', 'attempts' => DB::raw('attempts + 1'),
                    'next_attempt_at' => now()->addMinute(), 'last_error_code' => null, 'updated_at' => now(),
                ]);
                $result[] = $this->envelope($event);
            }

            DB::table('sync_devices')->where('id', $lockedDevice->id)->update([
                'last_seen_at' => now(), 'updated_at' => now(),
            ]);

            return $result;
        });

        return response()->json(['events' => $events]);
    }

    public function acknowledge(Request $request, string $eventUuid): JsonResponse
    {
        abort_unless(config('pack08.installation_role') === 'cloud', 404);
        $data = $request->validate(['payload_hash' => ['required', 'regex:/^[a-f0-9]{64}$/']]);
        $device = $this->activeDevice($request);

        $result = DB::transaction(function () use ($device, $eventUuid, $data): array {
            $lockedDevice = DB::table('sync_devices')->where('id', $device->id)->lockForUpdate()->first();
            abort_unless($lockedDevice && $lockedDevice->status === 'active'
                && $lockedDevice->installation_uuid === $device->installation_uuid, 401);
            $event = DB::table('sync_outbox_events')->where('event_uuid', $eventUuid)
                ->where('restaurant_id', $device->restaurant_id)->where('branch_id', $device->branch_id)
                ->where('authority_scope', 'group_owner')->lockForUpdate()->first();
            abort_unless($event, 404);
            abort_unless(hash_equals((string) $event->payload_hash, $data['payload_hash']), 409,
                'Sync acknowledgement does not match the stored event.');

            if ($event->status !== 'acknowledged') {
                DB::table('sync_outbox_events')->where('id', $event->id)->update([
                    'status' => 'acknowledged', 'acknowledged_at' => now(), 'next_attempt_at' => null,
                    'last_error_code' => null, 'updated_at' => now(),
                ]);
            }

            return ['event_uuid' => $event->event_uuid, 'payload_hash' => $event->payload_hash,
                'acknowledged' => true, 'duplicate' => $event->status === 'acknowledged'];
        });

        return response()->json($result);
    }

    private function activeDevice(Request $request): object
    {
        $token = $request->bearerToken();
        abort_unless(is_string($token) && preg_match('/^[a-f0-9]{64}$/', $token) === 1, 401,
            'Invalid sync credentials.');
        $device = DB::table('sync_devices')->where('token_hash', hash('sha256', $token))
            ->where('status', 'active')->whereNotNull('installation_uuid')->first();
        abort_unless($device, 401, 'Invalid sync credentials.');
        $branch = DB::table('restaurant_branches')->where('id', $device->branch_id)
            ->where('restaurant_id', $device->restaurant_id)->where('active', true)->first();
        abort_unless($branch, 403, 'Sync scope is not authorized.');

        return $device;
    }

    private function envelope(object $event): array
    {
        return [
            'event_uuid' => $event->event_uuid,
            'idempotency_key' => $event->idempotency_key,
            'event_type' => $event->event_type,
            'schema_version' => (int) $event->schema_version,
            'restaurant_uuid' => $event->restaurant_uuid,
            'branch_uuid' => $event->branch_uuid,
            'aggregate_type' => $event->aggregate_type,
            'aggregate_uuid' => $event->aggregate_uuid,
            'base_version' => (int) $event->base_version,
            'aggregate_version' => (int) $event->aggregate_version,
            'key_version' => (int) $event->key_version,
            'nonce' => $event->nonce,
            'payload_ciphertext' => $event->payload_ciphertext,
            'payload_hash' => $event->payload_hash,
            'authority_scope' => $event->authority_scope,
        ];
    }
}
