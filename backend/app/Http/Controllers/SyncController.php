<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\SaasEntitlements;
use App\Support\Sync\BranchSyncCipher;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class SyncController extends Controller
{
    public function status(Request $request): array
    {
        $user = $this->authorizedBusinessUser($request);

        $branches = DB::table('restaurant_branches')->where('restaurant_id', $user->restaurant_id)
            ->orderBy('id')->get(['id', 'sync_uuid', 'name', 'active']);

        return [
            'branches' => $branches->map(static function (object $branch): array {
                $outbox = DB::table('sync_outbox_events')->where('branch_id', $branch->id);

                return [
                    'branch_id' => (int) $branch->id,
                    'branch_uuid' => $branch->sync_uuid,
                    'branch_name' => $branch->name,
                    'active' => (bool) $branch->active,
                    'active_device_uuid' => DB::table('sync_devices')->where('branch_id', $branch->id)
                        ->where('status', 'active')->value('device_uuid'),
                    'pending_outbox' => (clone $outbox)->whereIn('status', ['pending', 'processing'])->count(),
                    'acknowledged_events' => (clone $outbox)->where('status', 'acknowledged')->count(),
                    'events_needing_attention' => (clone $outbox)->whereNotNull('last_error_code')->count(),
                    'last_acknowledged_at' => (clone $outbox)->whereNotNull('acknowledged_at')->max('acknowledged_at'),
                ];
            })->values(),
        ];
    }

    public function provisionDevice(Request $request, int $branchId): JsonResponse
    {
        $user = $this->authorizedBusinessUser($request);
        abort_unless($user->role === 'owner', 403, 'Only a restaurant owner can provision a sync device.');
        $credentials = $request->validate(['current_password' => ['required', 'string', 'max:255']]);
        [$branchUuid, $deviceUuid, $deviceToken] = DB::transaction(function () use ($request, $branchId, $credentials): array {
            $owner = $this->lockCurrentOwner($request, $credentials['current_password']);
            SaasEntitlements::requireFeature((int) $owner->restaurant_id, 'offline_sync');
            $restaurant = DB::table('restaurants')->where('id', $owner->restaurant_id)->lockForUpdate()->first();
            abort_unless($restaurant && $restaurant->active, 403);
            if ($restaurant->sync_uuid === null) {
                $restaurant->sync_uuid = (string) Str::uuid();
                DB::table('restaurants')->where('id', $restaurant->id)->update(['sync_uuid' => $restaurant->sync_uuid]);
            }
            $branch = DB::table('restaurant_branches')->where('restaurant_id', $owner->restaurant_id)
                ->where('id', $branchId)->where('active', true)->lockForUpdate()->first();
            abort_unless($branch, 404);
            abort_if(DB::table('sync_devices')->where('branch_id', $branchId)->where('status', 'active')->exists(),
                409, 'Revoke the existing branch authority before authorizing another device.');
            $branchUuid = $branch->sync_uuid ?: (string) Str::uuid();
            if ($branch->sync_uuid === null) {
                DB::table('restaurant_branches')->where('id', $branchId)->update(['sync_uuid' => $branchUuid]);
            }

            $deviceUuid = (string) Str::uuid();
            $deviceToken = bin2hex(random_bytes(32));
            DB::table('sync_devices')->insert([
                'device_uuid' => $deviceUuid,
                'restaurant_id' => $owner->restaurant_id,
                'branch_id' => $branchId,
                'authority_branch_id' => $branchId,
                'created_by' => $owner->id,
                'token_hash' => hash('sha256', $deviceToken),
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('sync_security_events')->insert([
                'event_uuid' => (string) Str::uuid(), 'restaurant_id' => $owner->restaurant_id,
                'branch_id' => $branchId, 'actor_id' => $owner->id, 'device_uuid' => $deviceUuid,
                'event_type' => 'device_provisioned', 'occurred_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);

            return [$branchUuid, $deviceUuid, $deviceToken];
        });

        return response()->json([
            'device_uuid' => $deviceUuid,
            'branch_uuid' => $branchUuid,
            'device_token' => $deviceToken,
            'shown_once' => true,
        ], 201);
    }

    public function revokeDevice(Request $request, string $deviceUuid): Response
    {
        $user = $this->authorizedBusinessUser($request);
        abort_unless($user->role === 'owner', 403, 'Only a restaurant owner can revoke a sync device.');
        $credentials = $request->validate(['current_password' => ['required', 'string', 'max:255']]);
        DB::transaction(function () use ($request, $deviceUuid, $credentials): void {
            $owner = $this->lockCurrentOwner($request, $credentials['current_password']);
            $device = DB::table('sync_devices')->where('restaurant_id', $owner->restaurant_id)
                ->where('device_uuid', $deviceUuid)->lockForUpdate()->first();
            abort_unless($device, 404);
            if ($device->status === 'revoked') {
                return;
            }
            DB::table('sync_devices')->where('id', $device->id)->update([
                'status' => 'revoked', 'authority_branch_id' => null, 'updated_at' => now(),
            ]);
            DB::table('sync_security_events')->insert([
                'event_uuid' => (string) Str::uuid(), 'restaurant_id' => $owner->restaurant_id,
                'branch_id' => $device->branch_id, 'actor_id' => $owner->id, 'device_uuid' => $device->device_uuid,
                'event_type' => 'device_revoked', 'occurred_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        return response()->noContent();
    }

    public function rotateBranchKey(Request $request, int $branchId, BranchSyncCipher $cipher): array
    {
        $user = $this->authorizedBusinessUser($request);
        abort_unless($user->role === 'owner', 403, 'Only a restaurant owner can rotate a branch sync key.');
        $credentials = $request->validate(['current_password' => ['required', 'string', 'max:255']]);
        $version = DB::transaction(function () use ($request, $credentials, $branchId, $cipher): int {
            $owner = $this->lockCurrentOwner($request, $credentials['current_password']);

            return $cipher->rotate((int) $owner->restaurant_id, $branchId, (int) $owner->id);
        });

        return ['key_version' => $version, 'preserved_previous_versions' => true];
    }

    public function ingest(Request $request): JsonResponse
    {
        $token = $request->bearerToken();
        abort_unless(is_string($token) && strlen($token) === 64, 401, 'Invalid sync credentials.');
        $device = DB::table('sync_devices')->where('token_hash', hash('sha256', $token))
            ->where('status', 'active')->first();
        abort_unless($device, 401, 'Invalid sync credentials.');

        $data = $request->validate([
            'event_uuid' => ['required', 'uuid'],
            'idempotency_key' => ['required', 'uuid'],
            'event_type' => ['required', 'in:branch_product_override.changed'],
            'schema_version' => ['required', 'integer', 'in:1'],
            'restaurant_uuid' => ['required', 'uuid'],
            'branch_uuid' => ['required', 'uuid'],
            'aggregate_type' => ['required', 'in:menu_product'],
            'aggregate_uuid' => ['required', 'uuid'],
            'base_version' => ['required', 'integer', 'min:0'],
            'aggregate_version' => ['required', 'integer', 'min:1'],
            'key_version' => ['required', 'integer', 'min:1'],
            'nonce' => ['required', 'string', 'max:32'],
            'payload_ciphertext' => ['required', 'string', 'max:1400000'],
            'payload_hash' => ['required', 'regex:/^[a-f0-9]{64}$/'],
        ]);
        abort_unless((int) $data['aggregate_version'] === (int) $data['base_version'] + 1, 422,
            'Sync event version is invalid.');
        $nonce = base64_decode($data['nonce'], true);
        $ciphertext = base64_decode($data['payload_ciphertext'], true);
        abort_unless($nonce !== false && strlen($nonce) === 12 && $ciphertext !== false && strlen($ciphertext) >= 16,
            422, 'Sync envelope is invalid.');
        $calculatedHash = hash('sha256', $data['nonce']."\0".$data['payload_ciphertext']);
        abort_unless(hash_equals($calculatedHash, $data['payload_hash']), 422, 'Sync envelope integrity check failed.');

        $event = [
            'event_uuid' => $data['event_uuid'],
            'idempotency_key' => $data['idempotency_key'],
            'event_type' => $data['event_type'],
            'schema_version' => (int) $data['schema_version'],
            'restaurant_id' => (int) $device->restaurant_id,
            'restaurant_uuid' => $data['restaurant_uuid'],
            'branch_id' => (int) $device->branch_id,
            'branch_uuid' => $data['branch_uuid'],
            'aggregate_type' => $data['aggregate_type'],
            'aggregate_uuid' => $data['aggregate_uuid'],
            'base_version' => (int) $data['base_version'],
            'aggregate_version' => (int) $data['aggregate_version'],
            'key_version' => (int) $data['key_version'],
            'nonce' => $data['nonce'],
            'payload_ciphertext' => $data['payload_ciphertext'],
            'payload_hash' => $data['payload_hash'],
            'status' => 'received',
            'received_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ];

        try {
            $result = DB::transaction(function () use ($event, $device, $data): array {
                $lockedDevice = DB::table('sync_devices')->where('id', $device->id)->lockForUpdate()->first();
                abort_unless($lockedDevice && $lockedDevice->status === 'active', 401, 'Invalid sync credentials.');

                $restaurant = DB::table('restaurants')->where('id', $lockedDevice->restaurant_id)
                    ->where('sync_uuid', $data['restaurant_uuid'])->first();
                $branch = DB::table('restaurant_branches')->where('id', $lockedDevice->branch_id)
                    ->where('restaurant_id', $lockedDevice->restaurant_id)->where('sync_uuid', $data['branch_uuid'])->first();
                abort_unless($restaurant && $branch, 403, 'Sync scope is not authorized.');
                $product = DB::table('menu_products')->where('restaurant_id', $lockedDevice->restaurant_id)
                    ->where('sync_uuid', $data['aggregate_uuid'])->lockForUpdate()->first();
                abort_unless($product, 403, 'Sync aggregate is not authorized.');

                $existing = DB::table('sync_inbox_events')->where(function ($query) use ($event): void {
                    $query->where('event_uuid', $event['event_uuid'])
                        ->orWhere('idempotency_key', $event['idempotency_key']);
                })->lockForUpdate()->first();
                if ($existing) {
                    abort_unless($this->matchesStoredEvent($existing, $event, $lockedDevice), 409,
                        'Sync event conflicts with a previously received event.');
                    DB::table('sync_devices')->where('id', $lockedDevice->id)->update([
                        'last_seen_at' => now(), 'updated_at' => now(),
                    ]);

                    return [
                        'receipt' => 'duplicate',
                        'sequence_status' => $existing->status === 'received' ? 'contiguous' : 'deferred',
                    ];
                }

                $head = DB::table('sync_inbox_heads')->where('branch_id', $lockedDevice->branch_id)
                    ->where('aggregate_type', $event['aggregate_type'])->where('aggregate_uuid', $event['aggregate_uuid'])
                    ->lockForUpdate()->first();
                if (! $head) {
                    DB::table('sync_inbox_heads')->insert([
                        'restaurant_id' => $lockedDevice->restaurant_id,
                        'branch_id' => $lockedDevice->branch_id,
                        'aggregate_type' => $event['aggregate_type'],
                        'aggregate_uuid' => $event['aggregate_uuid'],
                        'contiguous_version' => 0,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $head = DB::table('sync_inbox_heads')->where('branch_id', $lockedDevice->branch_id)
                        ->where('aggregate_type', $event['aggregate_type'])
                        ->where('aggregate_uuid', $event['aggregate_uuid'])->lockForUpdate()->firstOrFail();
                }
                abort_unless((int) $head->restaurant_id === (int) $lockedDevice->restaurant_id, 403,
                    'Sync aggregate is not authorized.');

                $contiguousVersion = (int) $head->contiguous_version;
                abort_if((int) $event['base_version'] < $contiguousVersion, 409,
                    'Sync event is based on a stale aggregate version and requires conflict review.');
                $event['status'] = (int) $event['base_version'] === $contiguousVersion ? 'received' : 'deferred';

                DB::table('sync_inbox_events')->insert($event);
                if ($event['status'] === 'received') {
                    $contiguousVersion = (int) $event['aggregate_version'];
                    while (true) {
                        $next = DB::table('sync_inbox_events')->where('branch_id', $lockedDevice->branch_id)
                            ->where('aggregate_type', $event['aggregate_type'])->where('aggregate_uuid', $event['aggregate_uuid'])
                            ->where('base_version', $contiguousVersion)->where('status', 'deferred')
                            ->orderBy('id')->lockForUpdate()->first();
                        if (! $next) {
                            break;
                        }
                        DB::table('sync_inbox_events')->where('id', $next->id)->update([
                            'status' => 'received', 'updated_at' => now(),
                        ]);
                        $contiguousVersion = (int) $next->aggregate_version;
                    }
                    DB::table('sync_inbox_heads')->where('id', $head->id)->update([
                        'contiguous_version' => $contiguousVersion, 'updated_at' => now(),
                    ]);
                }
                DB::table('sync_devices')->where('id', $lockedDevice->id)->update([
                    'last_seen_at' => now(), 'updated_at' => now(),
                ]);

                return [
                    'receipt' => 'durably_received',
                    'sequence_status' => $event['status'] === 'received' ? 'contiguous' : 'deferred',
                ];
            });
        } catch (QueryException) {
            $existing = DB::table('sync_inbox_events')->where('event_uuid', $data['event_uuid'])
                ->orWhere('idempotency_key', $data['idempotency_key'])
                ->orWhere(function ($query) use ($event): void {
                    $query->where('branch_id', $event['branch_id'])->where('aggregate_type', $event['aggregate_type'])
                        ->where('aggregate_uuid', $event['aggregate_uuid'])->where('aggregate_version', $event['aggregate_version']);
                })->first();
            abort_unless($existing && $this->matchesStoredEvent($existing, $event, $device), 409,
                'Sync event conflicts with a previously received event.');

            return response()->json([
                'event_uuid' => $event['event_uuid'],
                'payload_hash' => $event['payload_hash'],
                'receipt' => 'duplicate',
                'sequence_status' => $existing->status === 'received' ? 'contiguous' : 'deferred',
                'applied' => false,
            ]);
        }

        return response()->json([
            'event_uuid' => $event['event_uuid'],
            'payload_hash' => $event['payload_hash'],
            'receipt' => $result['receipt'],
            'sequence_status' => $result['sequence_status'],
            'applied' => false,
        ], $result['receipt'] === 'duplicate' ? 200 : 202);
    }

    private function matchesStoredEvent(object $existing, array $event, object $device): bool
    {
        foreach ([
            'event_uuid', 'idempotency_key', 'event_type', 'restaurant_uuid', 'branch_uuid',
            'aggregate_type', 'aggregate_uuid', 'nonce', 'payload_hash',
        ] as $field) {
            if ($existing->{$field} !== $event[$field]) {
                return false;
            }
        }

        foreach (['schema_version', 'base_version', 'aggregate_version', 'key_version'] as $field) {
            if ((int) $existing->{$field} !== (int) $event[$field]) {
                return false;
            }
        }

        return (int) $existing->restaurant_id === (int) $device->restaurant_id
            && (int) $existing->branch_id === (int) $device->branch_id;
    }

    private function authorizedBusinessUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user && $user->is_active && $user->tokenCan('business')
            && in_array($user->role, ['owner', 'manager'], true) && $user->restaurant_id, 403);
        abort_unless(DB::table('restaurants')->where('id', $user->restaurant_id)->where('active', true)->exists(), 403);

        return $user;
    }

    private function lockCurrentOwner(Request $request, string $currentPassword): User
    {
        $authenticated = $request->user();
        $owner = User::query()->whereKey($authenticated->id)->lockForUpdate()->first();
        abort_unless($owner && $owner->is_active && $owner->role === 'owner'
            && (int) $owner->restaurant_id === (int) $authenticated->restaurant_id
            && Hash::check($currentPassword, $owner->password), 403, 'Owner re-authentication failed.');

        return $owner;
    }
}
