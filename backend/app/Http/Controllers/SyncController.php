<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\SaasEntitlements;
use App\Support\Sync\BranchSyncCipher;
use App\Support\Sync\SyncOutboxService;
use App\Support\Sync\SyncProductOverrideApplier;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class SyncController extends Controller
{
    public function status(Request $request): array
    {
        $user = $this->authorizedBusinessUser($request);

        $branchQuery = DB::table('restaurant_branches')->where('restaurant_id', $user->restaurant_id);
        if ($user->role === 'manager') {
            $branchQuery->whereIn('id', DB::table('sync_branch_approvers')->select('branch_id')
                ->where('restaurant_id', $user->restaurant_id)->where('user_id', $user->id));
        }
        $branches = $branchQuery
            ->orderBy('id')->get(['id', 'sync_uuid', 'name', 'active']);

        return [
            'branches' => $branches->map(static function (object $branch) use ($user): array {
                $outbox = DB::table('sync_outbox_events')->where('branch_id', $branch->id);
                $controlOutbox = DB::table('sync_control_outbox_events')->where('branch_id', $branch->id);
                $financialOutbox = DB::table('sync_financial_outbox_events')->where('branch_id', $branch->id);
                $financialSequence = DB::table('sync_financial_sequences')->where('branch_id', $branch->id)->first();

                return [
                    'branch_id' => (int) $branch->id,
                    'branch_uuid' => $branch->sync_uuid,
                    'branch_name' => $branch->name,
                    'active' => (bool) $branch->active,
                    'active_device_uuid' => DB::table('sync_devices')->where('branch_id', $branch->id)
                        ->where('status', 'active')->value('device_uuid'),
                    'pending_outbox' => (clone $outbox)->whereIn('status', ['pending', 'processing'])->count(),
                    'pending_control_events' => (clone $controlOutbox)->whereIn('status', ['pending', 'processing'])->count(),
                    'pending_financial_events' => (clone $financialOutbox)->whereIn('status', ['pending', 'processing'])->count(),
                    'acknowledged_events' => (clone $outbox)->where('status', 'acknowledged')->count(),
                    'events_needing_attention' => (clone $outbox)->whereNotNull('last_error_code')->count(),
                    'control_events_needing_attention' => (clone $controlOutbox)->whereNotNull('last_error_code')->count(),
                    'financial_events_needing_attention' => (clone $financialOutbox)
                        ->where(function ($query): void {
                            $query->whereNotNull('last_error_code')->orWhere('status', 'blocked');
                        })->count(),
                    'last_financial_acknowledged_at' => (clone $financialOutbox)
                        ->whereNotNull('acknowledged_at')->max('acknowledged_at'),
                    'financial_reported_sequence' => $financialSequence ? (int) $financialSequence->last_sequence : 0,
                    'financial_watermark_acknowledged_sequence' => $financialSequence
                        ? (int) $financialSequence->watermark_acknowledged_sequence : 0,
                    'financial_watermark_acknowledged_at' => $financialSequence?->watermark_acknowledged_at,
                    'financial_watermark_error_code' => $financialSequence?->watermark_last_error_code,
                    'pending_conflicts' => DB::table('sync_inbox_conflicts')->where('restaurant_id', $user->restaurant_id)
                        ->where('branch_id', $branch->id)->where('status', 'pending')->count(),
                    'assigned_approvers' => DB::table('sync_branch_approvers as a')
                        ->join('users as u', 'u.id', '=', 'a.user_id')->where('a.restaurant_id', $user->restaurant_id)
                        ->where('a.branch_id', $branch->id)->where('u.role', 'manager')->where('u.is_active', true)
                        ->orderBy('u.name')->get(['u.id', 'u.name']),
                    'last_acknowledged_at' => (clone $outbox)->whereNotNull('acknowledged_at')->max('acknowledged_at'),
                ];
            })->values(),
        ];
    }

    public function assignBranchApprover(Request $request, int $branchId): Response
    {
        $user = $this->authorizedBusinessUser($request);
        abort_unless($user->role === 'owner', 403);
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:255'],
            'manager_user_id' => ['required', 'integer', 'min:1'],
        ]);

        DB::transaction(function () use ($request, $branchId, $data): void {
            $owner = $this->lockCurrentOwner($request, $data['current_password']);
            $manager = User::query()->whereKey($data['manager_user_id'])
                ->where('restaurant_id', $owner->restaurant_id)->where('role', 'manager')
                ->where('is_active', true)->lockForUpdate()->first();
            abort_unless($manager, 404);
            $branch = DB::table('restaurant_branches')->where('restaurant_id', $owner->restaurant_id)
                ->where('id', $branchId)->where('active', true)->lockForUpdate()->first();
            abort_unless($branch, 404);

            $existing = DB::table('sync_branch_approvers')->where('branch_id', $branchId)
                ->where('user_id', $manager->id)->exists();
            if ($existing) {
                return;
            }

            DB::table('sync_branch_approvers')->insert([
                'restaurant_id' => $owner->restaurant_id, 'branch_id' => $branchId,
                'user_id' => $manager->id, 'assigned_by' => $owner->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->recordSecurityEvent((int) $owner->restaurant_id, $branchId, (int) $owner->id,
                'branch_conflict_approver_assigned', (int) $manager->id);
        });

        return response()->noContent();
    }

    public function revokeBranchApprover(Request $request, int $branchId, int $managerId): Response
    {
        $user = $this->authorizedBusinessUser($request);
        abort_unless($user->role === 'owner', 403);
        $data = $request->validate(['current_password' => ['required', 'string', 'max:255']]);

        DB::transaction(function () use ($request, $branchId, $managerId, $data): void {
            $owner = $this->lockCurrentOwner($request, $data['current_password']);
            $manager = User::query()->whereKey($managerId)->where('restaurant_id', $owner->restaurant_id)
                ->where('role', 'manager')->lockForUpdate()->first();
            abort_unless($manager, 404);
            $branch = DB::table('restaurant_branches')->where('restaurant_id', $owner->restaurant_id)
                ->where('id', $branchId)->lockForUpdate()->first();
            abort_unless($branch, 404);

            $deleted = DB::table('sync_branch_approvers')->where('restaurant_id', $owner->restaurant_id)
                ->where('branch_id', $branchId)->where('user_id', $managerId)->delete();
            if ($deleted > 0) {
                $this->recordSecurityEvent((int) $owner->restaurant_id, $branchId, (int) $owner->id,
                    'branch_conflict_approver_revoked', (int) $manager->id);
            }
        });

        return response()->noContent();
    }

    public function conflicts(
        Request $request,
        BranchSyncCipher $cipher,
        SyncProductOverrideApplier $applier,
    ): array {
        $user = $this->authorizedBusinessUser($request);
        $query = DB::table('sync_inbox_conflicts as c')
            ->join('sync_inbox_events as e', 'e.id', '=', 'c.inbox_event_id')
            ->join('restaurant_branches as b', 'b.id', '=', 'c.branch_id')
            ->join('menu_products as p', function ($join): void {
                $join->on('p.restaurant_id', '=', 'c.restaurant_id')->on('p.sync_uuid', '=', 'e.aggregate_uuid');
            })
            ->where('c.restaurant_id', $user->restaurant_id)->where('c.status', 'pending')
            ->orderBy('c.created_at')->limit(100);
        if ($user->role === 'manager') {
            $query->whereIn('c.branch_id', DB::table('sync_branch_approvers')->select('branch_id')
                ->where('restaurant_id', $user->restaurant_id)->where('user_id', $user->id));
        }

        $records = $query->get([
            'c.id as conflict_id', 'c.branch_id', 'c.observed_version', 'c.created_at as conflict_created_at',
            'e.event_uuid', 'e.base_version', 'e.aggregate_version', 'e.key_version', 'e.nonce',
            'e.payload_ciphertext', 'e.payload_hash', 'e.restaurant_id', 'b.name as branch_name',
            'p.id as product_id', 'p.name as product_name', 'e.aggregate_uuid',
        ]);

        return ['conflicts' => $records->map(function (object $record) use ($cipher, $applier): array {
            $event = [
                'aggregate_uuid' => $record->aggregate_uuid, 'key_version' => $record->key_version,
                'nonce' => $record->nonce, 'payload_ciphertext' => $record->payload_ciphertext,
                'payload_hash' => $record->payload_hash,
            ];
            $reviewable = true;
            try {
                $incoming = $applier->decodePayload($event, (int) $record->restaurant_id,
                    (int) $record->branch_id, $cipher);
            } catch (RuntimeException|HttpExceptionInterface) {
                $incoming = null;
                $reviewable = false;
            }

            return [
                'event_uuid' => $record->event_uuid,
                'branch_id' => (int) $record->branch_id,
                'branch_name' => $record->branch_name,
                'product_uuid' => $record->aggregate_uuid,
                'product_name' => $record->product_name,
                'base_version' => (int) $record->base_version,
                'incoming_version' => (int) $record->aggregate_version,
                'observed_version' => (int) $record->observed_version,
                'current' => $applier->stateForProduct((int) $record->branch_id, (int) $record->product_id),
                'incoming' => $incoming,
                'reviewable' => $reviewable,
                'created_at' => $record->conflict_created_at,
            ];
        })->values()->all()];
    }

    public function decideConflict(
        Request $request,
        string $eventUuid,
        BranchSyncCipher $cipher,
        SyncProductOverrideApplier $applier,
        SyncOutboxService $outbox,
    ): JsonResponse {
        $user = $this->authorizedBusinessUser($request);
        $data = $request->validate([
            'decision' => ['required', 'in:approve,reject'],
            'reviewed_version' => ['required', 'integer', 'min:0'],
        ]);

        $result = DB::transaction(function () use ($request, $eventUuid, $data, $cipher, $applier, $outbox): array {
            $authenticated = $request->user();
            $actor = User::query()->whereKey($authenticated->id)->lockForUpdate()->first();
            abort_unless($authenticated && $authenticated->tokenCan('business')
                && $actor && $actor->is_active
                && (int) $actor->restaurant_id === (int) $authenticated->restaurant_id
                && in_array($actor->role, ['owner', 'manager'], true), 403);

            $candidate = DB::table('sync_inbox_conflicts as c')
                ->join('sync_inbox_events as e', 'e.id', '=', 'c.inbox_event_id')
                ->where('c.restaurant_id', $actor->restaurant_id)->where('e.event_uuid', $eventUuid)
                ->first(['c.id as conflict_id', 'c.branch_id', 'c.restaurant_id', 'c.status', 'c.inbox_event_id',
                    'e.id as event_id', 'e.aggregate_uuid', 'e.base_version', 'e.aggregate_version',
                    'e.key_version', 'e.nonce', 'e.payload_ciphertext', 'e.payload_hash']);
            abort_unless($candidate, 404);

            $branch = DB::table('restaurant_branches')->where('id', $candidate->branch_id)
                ->where('restaurant_id', $actor->restaurant_id)->lockForUpdate()->first();
            abort_unless($branch, 404);
            if ($actor->role === 'manager') {
                abort_unless(DB::table('sync_branch_approvers')->where('restaurant_id', $actor->restaurant_id)
                    ->where('branch_id', $branch->id)->where('user_id', $actor->id)->exists(), 404);
            }
            $product = DB::table('menu_products')->where('restaurant_id', $actor->restaurant_id)
                ->where('sync_uuid', $candidate->aggregate_uuid)->lockForUpdate()->first();
            abort_unless($product, 404);
            $head = DB::table('sync_inbox_heads')->where('restaurant_id', $actor->restaurant_id)
                ->where('branch_id', $branch->id)->where('aggregate_type', 'menu_product')
                ->where('aggregate_uuid', $candidate->aggregate_uuid)->lockForUpdate()->first();
            abort_unless($head, 409);
            $conflict = DB::table('sync_inbox_conflicts')->where('id', $candidate->conflict_id)
                ->lockForUpdate()->first();
            abort_unless($conflict && $conflict->status === 'pending', 409,
                'This synchronization conflict has already been resolved.');
            $event = DB::table('sync_inbox_events')->where('id', $candidate->event_id)
                ->lockForUpdate()->firstOrFail();

            $incoming = null;
            if ($data['decision'] === 'approve') {
                $incoming = $applier->decodePayload((array) $event, (int) $actor->restaurant_id,
                    (int) $branch->id, $cipher);
            }
            $current = $applier->stateForProduct((int) $branch->id, (int) $product->id);
            abort_unless((int) $current['version'] === (int) $data['reviewed_version'], 409,
                'The menu changed after this conflict was reviewed. Refresh and review it again.');

            $resolvedVersion = null;
            if ($data['decision'] === 'approve') {
                $nextVersion = (int) $data['reviewed_version'] + 1;
                abort_if(DB::table('sync_outbox_events')->where('branch_id', $branch->id)
                    ->where('aggregate_type', 'menu_product')->where('aggregate_uuid', $event->aggregate_uuid)
                    ->where('aggregate_version', $nextVersion)->exists(), 409,
                    'A different local event already uses the next version; keep this conflict pending for review.');
                abort_unless(is_array($incoming), 422, 'Sync event payload cannot be approved.');
                $resolvedVersion = $applier->applyApprovedState((int) $branch->id, (int) $product->id,
                    (int) $data['reviewed_version'], $incoming);
                $outbox->recordBranchPriceChange((int) $actor->restaurant_id, (int) $branch->id,
                    (int) $product->id, (int) $actor->id, (int) $data['reviewed_version'],
                    $resolvedVersion, $incoming);
            }

            $now = now();
            $resolvingCurrentSequence = (int) $head->contiguous_version === (int) $event->base_version;
            if ($resolvingCurrentSequence) {
                $head->requires_review = $data['decision'] === 'reject';
                DB::table('sync_inbox_heads')->where('id', $head->id)->update([
                    'requires_review' => $head->requires_review, 'updated_at' => $now,
                ]);
            }
            DB::table('sync_inbox_conflicts')->where('id', $conflict->id)->update([
                'status' => $data['decision'] === 'approve' ? 'approved' : 'rejected',
                'resolved_version' => $resolvedVersion, 'decided_by' => $actor->id,
                'decided_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('sync_inbox_events')->where('id', $event->id)->update([
                'status' => $data['decision'] === 'approve' ? 'applied' : 'rejected', 'updated_at' => $now,
            ]);
            DB::table('sync_conflict_decisions')->insert([
                'conflict_id' => $conflict->id, 'restaurant_id' => $actor->restaurant_id,
                'branch_id' => $branch->id, 'actor_id' => $actor->id, 'event_uuid' => $event->event_uuid,
                'decision' => $data['decision'], 'reviewed_version' => (int) $data['reviewed_version'],
                'resolved_version' => $resolvedVersion, 'decided_at' => $now,
            ]);
            $this->recordSecurityEvent((int) $actor->restaurant_id, (int) $branch->id, (int) $actor->id,
                $data['decision'] === 'approve' ? 'branch_sync_conflict_approved' : 'branch_sync_conflict_rejected');
            if ($resolvingCurrentSequence) {
                $this->promoteDeferredEvents((int) $actor->restaurant_id, (int) $branch->id,
                    (string) $event->aggregate_type, (string) $event->aggregate_uuid, $head,
                    (int) $event->aggregate_version, $cipher, $applier);
            }

            return ['decision' => $data['decision'], 'resolved_version' => $resolvedVersion];
        });

        return response()->json($result);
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
            $secret = DB::table('sync_installation_secrets')->where('branch_id', $device->branch_id)
                ->where('installation_uuid', $device->installation_uuid)->first();
            if ($secret) {
                $eventUuid = (string) Str::uuid();
                $payload = ['installation_uuid' => $device->installation_uuid];
                $payloadJson = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
                $payloadHash = hash('sha256', 'device.revoked|'.$device->installation_uuid);
                $alreadyQueued = DB::table('sync_control_outbox_events')->where('branch_id', $device->branch_id)
                    ->where('installation_uuid', $device->installation_uuid)->where('event_type', 'device.revoked')
                    ->where('payload_hash', $payloadHash)->exists();
                if (! $alreadyQueued) {
                    DB::table('sync_control_outbox_events')->insert([
                        'event_uuid' => $eventUuid, 'restaurant_id' => $owner->restaurant_id,
                        'branch_id' => $device->branch_id, 'installation_uuid' => $device->installation_uuid,
                        'event_type' => 'device.revoked', 'payload_ciphertext' => Crypt::encryptString($payloadJson),
                        'payload_hash' => $payloadHash, 'status' => 'pending', 'attempts' => 0,
                        'next_attempt_at' => null, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
                if (function_exists('sodium_memzero')) {
                    sodium_memzero($payloadJson);
                }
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
        $result = DB::transaction(function () use ($request, $credentials, $branchId, $cipher): array {
            $owner = $this->lockCurrentOwner($request, $credentials['current_password']);
            $version = $cipher->rotate((int) $owner->restaurant_id, $branchId, (int) $owner->id);
            $branch = DB::table('restaurant_branches')->where('id', $branchId)
                ->where('restaurant_id', $owner->restaurant_id)->firstOrFail();
            $secret = DB::table('sync_installation_secrets')->where('branch_id', $branchId)->first();
            $device = $secret ? DB::table('sync_devices')->where('restaurant_id', $owner->restaurant_id)
                ->where('branch_id', $branchId)->where('installation_uuid', $secret->installation_uuid)
                ->where('status', 'active')->first() : null;
            $distributionPending = false;

            if ($secret && $device) {
                $keyRing = $cipher->enrollmentKeyRing((int) $owner->restaurant_id, $branchId, (int) $owner->id);
                $payload = [
                    'installation_uuid' => $secret->installation_uuid,
                    'active_key_version' => $keyRing['active_key_version'],
                    'key_ring' => $keyRing['key_ring'],
                ];
                $payloadJson = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
                $payloadHash = hash('sha256', $payloadJson);
                DB::table('sync_control_outbox_events')->insert([
                    'event_uuid' => (string) Str::uuid(), 'restaurant_id' => $owner->restaurant_id,
                    'branch_id' => $branchId, 'installation_uuid' => $secret->installation_uuid,
                    'event_type' => 'key_ring.updated', 'payload_ciphertext' => Crypt::encryptString($payloadJson),
                    'payload_hash' => $payloadHash, 'status' => 'pending', 'attempts' => 0,
                    'next_attempt_at' => null, 'created_at' => now(), 'updated_at' => now(),
                ]);
                if (function_exists('sodium_memzero')) {
                    sodium_memzero($payloadJson);
                    foreach ($keyRing['key_ring'] as &$entry) {
                        sodium_memzero($entry['key']);
                    }
                    unset($entry);
                }
                $distributionPending = true;
            }

            return ['key_version' => $version, 'cloud_distribution_pending' => $distributionPending,
                'branch_uuid' => $branch->sync_uuid];
        });

        return ['key_version' => $result['key_version'], 'preserved_previous_versions' => true,
            'cloud_distribution_pending' => $result['cloud_distribution_pending']];
    }

    public function ingest(
        Request $request,
        BranchSyncCipher $cipher,
        SyncProductOverrideApplier $applier,
    ): JsonResponse {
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
            'authority_scope' => ['sometimes', 'in:branch,group_owner'],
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
        $authorityScope = $data['authority_scope'] ?? 'branch';
        $installationRole = (string) config('pack08.installation_role', 'branch');
        abort_unless(in_array($installationRole, ['branch', 'cloud'], true), 503,
            'Sync installation authority is not configured.');
        abort_unless(($installationRole === 'cloud' && $authorityScope === 'branch')
            || ($installationRole === 'branch' && $authorityScope === 'group_owner'), 403,
            'Sync event authority is not valid for this installation.');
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
            'authority_scope' => $authorityScope,
            'status' => 'received',
            'received_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ];

        try {
            $result = DB::transaction(function () use ($event, $device, $data, $cipher, $applier): array {
                $lockedDevice = DB::table('sync_devices')->where('id', $device->id)->lockForUpdate()->first();
                abort_unless($lockedDevice && $lockedDevice->status === 'active', 401, 'Invalid sync credentials.');

                $restaurant = DB::table('restaurants')->where('id', $lockedDevice->restaurant_id)
                    ->where('sync_uuid', $data['restaurant_uuid'])->first();
                $branch = DB::table('restaurant_branches')->where('id', $lockedDevice->branch_id)
                    ->where('restaurant_id', $lockedDevice->restaurant_id)->where('sync_uuid', $data['branch_uuid'])
                    ->lockForUpdate()->first();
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
                        'sequence_status' => $this->sequenceStatus($existing->status),
                        'applied' => $existing->status === 'applied',
                    ];
                }

                try {
                    $payload = $applier->decodePayload($event, (int) $lockedDevice->restaurant_id,
                        (int) $lockedDevice->branch_id, $cipher);
                } catch (RuntimeException) {
                    abort(422, 'Sync event payload or key is invalid.');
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
                $event['status'] = 'deferred';
                $observedVersion = $applier->stateForProduct((int) $lockedDevice->branch_id, (int) $product->id)['version'];
                $comparisonVersion = $event['authority_scope'] === 'group_owner'
                    ? (int) $observedVersion : $contiguousVersion;
                if ((int) $event['base_version'] < $comparisonVersion) {
                    $event['status'] = 'conflict';
                } elseif ((int) $event['base_version'] === $comparisonVersion) {
                    if ((bool) $head->requires_review) {
                        $event['status'] = 'conflict';
                    } else {
                        $event['status'] = $applier->applyIfVersionMatches((int) $lockedDevice->branch_id,
                            (int) $product->id, $event, $payload) ? 'applied' : 'conflict';
                    }
                }

                DB::table('sync_inbox_events')->insert($event);
                $storedEventId = DB::table('sync_inbox_events')->where('event_uuid', $event['event_uuid'])->value('id');
                if ($event['status'] === 'conflict') {
                    DB::table('sync_inbox_heads')->where('id', $head->id)->update([
                        'requires_review' => true, 'updated_at' => now(),
                    ]);
                    $this->storeConflict($event, (int) $storedEventId, (int) $observedVersion);
                }

                if ($event['status'] === 'applied') {
                    $this->promoteDeferredEvents((int) $lockedDevice->restaurant_id,
                        (int) $lockedDevice->branch_id, (string) $event['aggregate_type'],
                        (string) $event['aggregate_uuid'], $head,
                        (int) $event['aggregate_version'], $cipher, $applier);
                }
                DB::table('sync_devices')->where('id', $lockedDevice->id)->update([
                    'last_seen_at' => now(), 'updated_at' => now(),
                ]);

                return [
                    'receipt' => $event['status'] === 'conflict' ? 'conflict_pending' : 'durably_received',
                    'sequence_status' => match ($event['status']) {
                        'applied' => 'contiguous',
                        'conflict' => 'conflict',
                        default => 'deferred',
                    },
                    'applied' => $event['status'] === 'applied',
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
                'sequence_status' => $this->sequenceStatus($existing->status),
                'applied' => $existing->status === 'applied',
            ]);
        }

        return response()->json([
            'event_uuid' => $event['event_uuid'],
            'payload_hash' => $event['payload_hash'],
            'receipt' => $result['receipt'],
            'sequence_status' => $result['sequence_status'],
            'applied' => $result['applied'],
        ], $result['receipt'] === 'duplicate' ? 200 : 202);
    }

    private function sequenceStatus(string $status): string
    {
        return match ($status) {
            'applied' => 'contiguous',
            'conflict' => 'conflict',
            default => 'deferred',
        };
    }

    /** @param array<string, mixed> $event */
    private function storeConflict(array $event, int $inboxEventId, int $observedVersion): void
    {
        DB::table('sync_inbox_conflicts')->insert([
            'restaurant_id' => $event['restaurant_id'], 'branch_id' => $event['branch_id'],
            'inbox_event_id' => $inboxEventId, 'observed_version' => $observedVersion,
            'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function promoteDeferredEvents(
        int $restaurantId,
        int $branchId,
        string $aggregateType,
        string $aggregateUuid,
        object $head,
        int $startingVersion,
        BranchSyncCipher $cipher,
        SyncProductOverrideApplier $applier,
    ): void {
        $contiguousVersion = max((int) $head->contiguous_version, $startingVersion);
        while (true) {
            $next = DB::table('sync_inbox_events')->where('branch_id', $branchId)
                ->where('aggregate_type', $aggregateType)->where('aggregate_uuid', $aggregateUuid)
                ->where('status', 'deferred')->where('base_version', '<=', $contiguousVersion)
                ->orderBy('base_version')->orderBy('id')->lockForUpdate()->first();
            if (! $next) {
                break;
            }

            $product = DB::table('menu_products')->where('restaurant_id', $restaurantId)
                ->where('sync_uuid', $next->aggregate_uuid)->lockForUpdate()->first();
            abort_unless($product, 403, 'Sync aggregate is not authorized.');
            if ((int) $next->base_version < $contiguousVersion) {
                $observedVersion = $applier->stateForProduct($branchId, (int) $product->id)['version'];
                DB::table('sync_inbox_events')->where('id', $next->id)->update([
                    'status' => 'conflict', 'updated_at' => now(),
                ]);
                $this->storeConflict((array) $next, (int) $next->id, (int) $observedVersion);

                continue;
            }

            if ((bool) $head->requires_review) {
                $observedVersion = $applier->stateForProduct($branchId, (int) $product->id)['version'];
                DB::table('sync_inbox_events')->where('id', $next->id)->update([
                    'status' => 'conflict', 'updated_at' => now(),
                ]);
                $this->storeConflict((array) $next, (int) $next->id, (int) $observedVersion);
                break;
            }

            $payload = $applier->decodePayload((array) $next, $restaurantId, $branchId, $cipher);
            if (! $applier->applyIfVersionMatches($branchId, (int) $product->id, (array) $next, $payload)) {
                $observedVersion = $applier->stateForProduct($branchId, (int) $product->id)['version'];
                DB::table('sync_inbox_events')->where('id', $next->id)->update([
                    'status' => 'conflict', 'updated_at' => now(),
                ]);
                $this->storeConflict((array) $next, (int) $next->id, (int) $observedVersion);
                break;
            }

            DB::table('sync_inbox_events')->where('id', $next->id)->update([
                'status' => 'applied', 'updated_at' => now(),
            ]);
            $contiguousVersion = (int) $next->aggregate_version;
        }

        DB::table('sync_inbox_heads')->where('id', $head->id)->update([
            'contiguous_version' => $contiguousVersion, 'updated_at' => now(),
        ]);
    }

    private function recordSecurityEvent(
        int $restaurantId,
        int $branchId,
        int $actorId,
        string $eventType,
        ?int $targetUserId = null,
    ): void {
        DB::table('sync_security_events')->insert([
            'event_uuid' => (string) Str::uuid(), 'restaurant_id' => $restaurantId,
            'branch_id' => $branchId, 'actor_id' => $actorId,
            'target_user_id' => $targetUserId, 'event_type' => $eventType,
            'occurred_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function matchesStoredEvent(object $existing, array $event, object $device): bool
    {
        foreach ([
            'event_uuid', 'idempotency_key', 'event_type', 'restaurant_uuid', 'branch_uuid',
            'aggregate_type', 'aggregate_uuid', 'nonce', 'payload_hash', 'authority_scope',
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
