<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\SaasEntitlements;
use App\Support\Sync\BranchSyncCipher;
use App\Support\Sync\SyncOutboxService;
use App\Support\Sync\SyncProductOverrideApplier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

final class GroupOwnerController extends Controller
{
    public function acceptInvitation(Request $request): \Illuminate\Http\Response
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'size:64', 'regex:/^[A-Za-z0-9]+$/'],
            'name' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'min:12', 'max:128', 'confirmed'],
        ]);

        DB::transaction(function () use ($data): void {
            $invitation = DB::table('restaurant_group_owner_invitations')
                ->where('token_hash', hash('sha256', $data['token']))->lockForUpdate()->first();
            abort_unless($invitation && $invitation->accepted_at === null && $invitation->revoked_at === null
                && now()->lessThan($invitation->expires_at), 404, 'Group Owner invitation is invalid or expired.');

            abort_unless(! User::query()->where('email', $invitation->email)->exists(), 409,
                'This email address is no longer available.');
            $group = DB::table('restaurant_groups')->where('id', $invitation->group_id)->lockForUpdate()->first();
            abort_unless($group, 404, 'Group Owner invitation is invalid or expired.');

            $owner = User::create([
                'name' => trim($data['name']),
                'email' => $invitation->email,
                'password' => $data['password'],
            ]);
            $owner->forceFill(['role' => 'group_owner', 'restaurant_id' => null, 'is_active' => true])->save();

            DB::table('restaurant_group_owners')->insert([
                'group_id' => $group->id, 'user_id' => $owner->id,
                'assigned_by' => $invitation->created_by, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('restaurant_group_owner_invitations')->where('id', $invitation->id)->update([
                'accepted_at' => now(), 'accepted_by' => $owner->id, 'updated_at' => now(),
            ]);
            DB::table('saas_admin_events')->insert([
                'actor_id' => $owner->id, 'restaurant_id' => null,
                'target_type' => 'group_owner_invite', 'target_id' => $invitation->id,
                'event_type' => 'group_owner_accepted', 'request_id' => null,
                'payload_hash' => hash('sha256', $group->id.'|'.$owner->id),
                'before_state' => null,
                'after_state' => json_encode(['group_id' => (int) $group->id, 'owner_user_id' => (int) $owner->id], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
        });

        return response()->noContent(201);
    }

    public function groups(Request $request): array
    {
        $authenticated = $request->user();
        abort_unless($authenticated && $authenticated->tokenCan('admin'), 403);
        $owner = User::query()->whereKey($authenticated->id)->where('role', 'group_owner')
            ->where('is_active', true)->first();
        abort_unless($owner, 403);

        return ['groups' => DB::table('restaurant_group_owners as membership')
            ->join('restaurant_groups as group_record', 'group_record.id', '=', 'membership.group_id')
            ->where('membership.user_id', $owner->id)->orderBy('group_record.name')
            ->get(['group_record.id', 'group_record.name', 'group_record.slug'])
            ->map(static fn (object $group): array => [
                'id' => (int) $group->id, 'name' => $group->name, 'slug' => $group->slug,
            ])->all()];
    }

    public function branches(Request $request, int $groupId): array
    {
        $owner = $this->groupOwner($request);
        abort_unless(DB::table('restaurant_group_owners')->where('group_id', $groupId)
            ->where('user_id', $owner->id)->exists(), 404);
        $branches = DB::table('restaurant_branches as branch')
            ->join('restaurants as restaurant', 'restaurant.id', '=', 'branch.restaurant_id')
            ->where('restaurant.group_id', $groupId)->where('restaurant.active', true)
            ->orderBy('restaurant.name')->orderBy('branch.name')
            ->get(['restaurant.id as restaurant_id', 'restaurant.name as restaurant_name',
                'branch.id as branch_id', 'branch.sync_uuid as branch_uuid', 'branch.name as branch_name',
                'branch.active as branch_active']);

        return ['branches' => $branches->map(static function (object $branch): array {
            $device = DB::table('sync_devices')->where('restaurant_id', $branch->restaurant_id)
                ->where('branch_id', $branch->branch_id)->where('status', 'active')->first();
            $pendingEnrollment = DB::table('sync_cloud_enrollments')->where('branch_id', $branch->branch_id)
                ->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())->exists();

            return [
                'restaurant_id' => (int) $branch->restaurant_id, 'restaurant_name' => $branch->restaurant_name,
                'branch_id' => (int) $branch->branch_id, 'branch_uuid' => $branch->branch_uuid,
                'branch_name' => $branch->branch_name, 'active' => (bool) $branch->branch_active,
                'installation_uuid' => $device?->installation_uuid,
                'installation_status' => $device?->status,
                'last_sync_at' => $device?->last_seen_at,
                'sync_stale' => $device === null || $device->last_seen_at === null
                    || \Illuminate\Support\Carbon::parse($device->last_seen_at)->lessThanOrEqualTo(
                        now()->subMinutes((int) config('pack08.sync_stale_after_minutes', 1440))),
                'enrollment_pending' => $pendingEnrollment,
                'pending_cloud_events' => DB::table('sync_outbox_events')->where('branch_id', $branch->branch_id)
                    ->where('authority_scope', 'group_owner')->where('status', '!=', 'acknowledged')->count(),
                'pending_conflicts' => DB::table('sync_inbox_conflicts')->where('restaurant_id', $branch->restaurant_id)
                    ->where('branch_id', $branch->branch_id)->where('status', 'pending')->count(),
            ];
        })->all()];
    }

    public function branchProducts(Request $request, int $groupId, int $branchId): array
    {
        $owner = $this->groupOwner($request);
        abort_unless(DB::table('restaurant_group_owners')->where('group_id', $groupId)
            ->where('user_id', $owner->id)->exists(), 404);
        $branch = DB::table('restaurant_branches as branch')
            ->join('restaurants as restaurant', 'restaurant.id', '=', 'branch.restaurant_id')
            ->where('branch.id', $branchId)->where('restaurant.group_id', $groupId)
            ->where('branch.active', true)->first(['branch.id', 'branch.restaurant_id']);
        abort_unless($branch, 404);
        $products = DB::table('menu_products as product')
            ->leftJoin('branch_product_overrides as override', function ($join) use ($branchId): void {
                $join->on('override.product_id', '=', 'product.id')->where('override.branch_id', '=', $branchId);
            })->where('product.restaurant_id', $branch->restaurant_id)->where('product.available', true)
            ->orderBy('product.name')->get(['product.id', 'product.sync_uuid', 'product.name',
                'product.price_millimes as base_price_millimes', 'override.sync_version',
                'override.price_override_millimes']);

        return ['products' => $products->map(static fn (object $product): array => [
            'id' => (int) $product->id, 'uuid' => $product->sync_uuid, 'name' => $product->name,
            'base_price_millimes' => (int) $product->base_price_millimes,
            'version' => (int) ($product->sync_version ?? 0),
            'price_override_millimes' => $product->price_override_millimes === null
                ? null : (int) $product->price_override_millimes,
        ])->all()];
    }

    public function financialReconciliation(
        Request $request,
        int $groupId,
        int $branchId,
        BranchSyncCipher $cipher,
    ): array
    {
        abort_unless(config('pack08.installation_role') === 'cloud', 404);
        $owner = $this->groupOwner($request);
        abort_unless(DB::table('restaurant_group_owners')->where('group_id', $groupId)
            ->where('user_id', $owner->id)->exists(), 404);
        $branch = DB::table('restaurant_branches as branch')
            ->join('restaurants as restaurant', 'restaurant.id', '=', 'branch.restaurant_id')
            ->where('branch.id', $branchId)->where('restaurant.group_id', $groupId)
            ->where('restaurant.active', true)->first([
                'branch.id', 'branch.name', 'branch.sync_uuid', 'branch.restaurant_id',
            ]);
        abort_unless($branch, 404);

        $events = DB::table('sync_financial_event_ledger')->where('restaurant_id', $branch->restaurant_id)
            ->where('branch_id', $branchId)->orderBy('branch_sequence')->cursor();
        $expectedSequence = 1;
        $missingSequenceCount = 0;
        $contiguousThrough = 0;
        $gaps = [];
        $eventCount = 0;
        $paymentCount = 0;
        $paymentTotal = 0;
        $paymentsByMethod = [];
        $movementCount = 0;
        $movementGrossTotal = 0;
        $movementsByKind = [];
        foreach ($events as $event) {
            $sequence = (int) $event->branch_sequence;
            if ($sequence > $expectedSequence) {
                $missingSequenceCount += $sequence - $expectedSequence;
                if (count($gaps) < 50) {
                    $gaps[] = ['from' => $expectedSequence, 'to' => $sequence - 1];
                }
            } elseif ($sequence === $expectedSequence) {
                $contiguousThrough = $sequence;
            }
            $expectedSequence = max($expectedSequence, $sequence + 1);

            try {
                $payload = $cipher->decryptPayload((int) $branch->restaurant_id, $branchId,
                    (int) $event->key_version, (string) $event->nonce,
                    (string) $event->payload_ciphertext, (string) $event->payload_hash);
            } catch (\RuntimeException) {
                abort(409, 'A financial event cannot be decrypted for reconciliation.');
            }
            abort_unless(($payload['event_uuid'] ?? null) === $event->event_uuid
                && ($payload['idempotency_key'] ?? null) === $event->idempotency_key
                && (int) ($payload['source_audit_event_id'] ?? 0) === (int) $event->source_audit_event_id
                && (int) ($payload['branch_sequence'] ?? 0) === $sequence
                && ($payload['financial_type'] ?? null) === $event->financial_type
                && is_int($payload['amount_millimes'] ?? null) && $payload['amount_millimes'] > 0
                && ($payload['currency'] ?? null) === 'TND', 409,
                'A financial event failed reconciliation integrity checks.');

            $eventCount++;
            if ($event->financial_type === 'payment_recorded') {
                $method = $payload['payment_method'] ?? null;
                abort_unless(in_array($method, ['cash', 'card_terminal'], true), 409,
                    'A financial payment has an unsupported method.');
                $paymentCount++;
                $paymentTotal += $payload['amount_millimes'];
                $paymentsByMethod[$method] ??= ['method' => $method, 'count' => 0, 'amount_millimes' => 0];
                $paymentsByMethod[$method]['count']++;
                $paymentsByMethod[$method]['amount_millimes'] += $payload['amount_millimes'];
            } elseif ($event->financial_type === 'cash_movement') {
                $kind = $payload['movement_kind'] ?? null;
                abort_unless(in_array($kind, ['deposit', 'expense', 'withdrawal', 'transfer'], true), 409,
                    'A cash movement has an unsupported type.');
                $movementCount++;
                $movementGrossTotal += $payload['amount_millimes'];
                $movementsByKind[$kind] ??= ['kind' => $kind, 'count' => 0, 'amount_millimes' => 0];
                $movementsByKind[$kind]['count']++;
                $movementsByKind[$kind]['amount_millimes'] += $payload['amount_millimes'];
            } else {
                abort(409, 'A financial event type is not supported for reconciliation.');
            }
        }

        $scope = static fn () => DB::table('sync_financial_event_ledger')
            ->where('restaurant_id', $branch->restaurant_id)->where('branch_id', $branchId);
        $watermark = DB::table('sync_financial_branch_watermarks')->where('restaurant_id', $branch->restaurant_id)
            ->where('branch_id', $branchId)->first();
        $receivedHighWatermark = (int) $scope()->max('branch_sequence');
        $reportedHighWatermark = $watermark ? (int) $watermark->reported_sequence : null;
        $notYetReceived = $reportedHighWatermark === null ? null
            : max(0, $reportedHighWatermark - $receivedHighWatermark);
        return [
            'branch' => ['id' => (int) $branch->id, 'name' => $branch->name, 'uuid' => $branch->sync_uuid],
            'event_count' => $eventCount,
            'sequence_high_watermark' => $receivedHighWatermark,
            'contiguous_through' => $contiguousThrough,
            'missing_sequence_count' => $missingSequenceCount,
            'gaps_truncated' => $missingSequenceCount > 0 && count($gaps) >= 50,
            'gaps' => $gaps,
            'reported_sequence_high_watermark' => $reportedHighWatermark,
            'reported_sequence_not_yet_received' => $notYetReceived,
            'watermark_last_received_at' => $watermark?->received_at,
            'missing_event_count' => $missingSequenceCount + (int) ($notYetReceived ?? 0),
            'reconciliation_status' => $watermark === null ? 'not_reported'
                : (($missingSequenceCount + (int) $notYetReceived) > 0 ? 'events_not_yet_received' : 'in_sync'),
            'payments' => [
                'count' => $paymentCount,
                'total_millimes' => $paymentTotal,
                'by_method' => array_values($paymentsByMethod),
            ],
            'cash_movements' => [
                'count' => $movementCount,
                'gross_total_millimes' => $movementGrossTotal,
                'by_kind' => array_values($movementsByKind),
            ],
            'last_received_at' => $scope()->max('received_at'),
        ];
    }

    public function createSyncEnrollment(Request $request, int $groupId): \Illuminate\Http\JsonResponse
    {
        $owner = $this->groupOwner($request);
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:255'],
            'branch_id' => ['required', 'integer', 'min:1'],
        ]);
        $code = Str::random(64);
        $expiresAt = now()->addMinutes(20);

        $enrollment = DB::transaction(function () use ($request, $owner, $groupId, $data, $code, $expiresAt): array {
            $actor = User::query()->whereKey($owner->id)->lockForUpdate()->first();
            abort_unless($actor && $actor->is_active && $actor->role === 'group_owner'
                && $request->user()->tokenCan('admin') && Hash::check($data['current_password'], $actor->password),
                403, 'Group Owner re-authentication failed.');
            $group = DB::table('restaurant_groups')->where('id', $groupId)->lockForUpdate()->first();
            abort_unless($group && DB::table('restaurant_group_owners')->where('group_id', $groupId)
                ->where('user_id', $actor->id)->exists(), 404);
            $branch = DB::table('restaurant_branches')->where('id', $data['branch_id'])
                ->where('active', true)->lockForUpdate()->first();
            abort_unless($branch, 404);
            $restaurant = DB::table('restaurants')->where('id', $branch->restaurant_id)
                ->where('group_id', $groupId)->where('active', true)->lockForUpdate()->first();
            abort_unless($restaurant, 404);
            $restaurantUuid = Str::isUuid((string) $restaurant->sync_uuid)
                ? (string) $restaurant->sync_uuid : (string) Str::uuid();
            $branchUuid = Str::isUuid((string) $branch->sync_uuid)
                ? (string) $branch->sync_uuid : (string) Str::uuid();
            if (! Str::isUuid((string) $restaurant->sync_uuid)) {
                DB::table('restaurants')->where('id', $restaurant->id)->update([
                    'sync_uuid' => $restaurantUuid, 'updated_at' => now(),
                ]);
            }
            if (! Str::isUuid((string) $branch->sync_uuid)) {
                DB::table('restaurant_branches')->where('id', $branch->id)->update([
                    'sync_uuid' => $branchUuid, 'updated_at' => now(),
                ]);
            }
            SaasEntitlements::requireFeature((int) $restaurant->id, 'offline_sync');
            abort_if(DB::table('sync_devices')->where('branch_id', $branch->id)->where('status', 'active')->exists(),
                409, 'Revoke the active branch installation before creating another enrollment.');

            DB::table('sync_cloud_enrollments')->where('branch_id', $branch->id)
                ->whereNull('accepted_at')->whereNull('revoked_at')
                ->update(['revoked_at' => now(), 'updated_at' => now()]);
            $id = (int) DB::table('sync_cloud_enrollments')->insertGetId([
                'group_id' => $groupId, 'restaurant_id' => $restaurant->id, 'branch_id' => $branch->id,
                'created_by' => $actor->id, 'code_hash' => hash('sha256', $code),
                'expires_at' => $expiresAt, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('saas_admin_events')->insert([
                'actor_id' => $actor->id, 'restaurant_id' => $restaurant->id,
                'target_type' => 'sync_enrollment', 'target_id' => $id,
                'event_type' => 'sync_enrollment_created', 'request_id' => null,
                'payload_hash' => hash('sha256', $groupId.'|'.$branch->id),
                'before_state' => null,
                'after_state' => json_encode(['group_id' => $groupId, 'branch_id' => (int) $branch->id,
                    'expires_at' => $expiresAt->toIso8601String()], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);

            return ['id' => $id, 'branch_uuid' => $branchUuid, 'expires_at' => $expiresAt->toIso8601String()];
        });

        return response()->json(['enrollment' => $enrollment, 'code' => $code, 'shown_once' => true], 201);
    }

    public function revokeSyncInstallation(
        Request $request,
        int $groupId,
        int $branchId,
        string $installationUuid,
    ): JsonResponse {
        abort_unless(config('pack08.installation_role') === 'cloud', 404);
        $owner = $this->groupOwner($request);
        $data = $request->validate(['current_password' => ['required', 'string', 'max:255']]);
        $result = DB::transaction(function () use ($request, $owner, $groupId, $branchId, $installationUuid, $data): array {
            $actor = User::query()->whereKey($owner->id)->lockForUpdate()->first();
            abort_unless($actor && $actor->is_active && $actor->role === 'group_owner'
                && $request->user()->tokenCan('admin') && Hash::check($data['current_password'], $actor->password),
                403, 'Group Owner re-authentication failed.');
            $group = DB::table('restaurant_groups')->where('id', $groupId)->lockForUpdate()->first();
            abort_unless($group && DB::table('restaurant_group_owners')->where('group_id', $groupId)
                ->where('user_id', $actor->id)->exists(), 404);
            $branch = DB::table('restaurant_branches')->where('id', $branchId)->where('active', true)
                ->lockForUpdate()->first();
            abort_unless($branch, 404);
            $restaurant = DB::table('restaurants')->where('id', $branch->restaurant_id)
                ->where('group_id', $groupId)->where('active', true)->lockForUpdate()->first();
            abort_unless($restaurant, 404);
            $device = DB::table('sync_devices')->where('restaurant_id', $restaurant->id)
                ->where('branch_id', $branch->id)->where('installation_uuid', $installationUuid)
                ->lockForUpdate()->first();
            abort_unless($device, 404);
            $pendingInvitations = DB::table('sync_cloud_enrollments')->where('branch_id', $branch->id)
                ->whereNull('accepted_at')->whereNull('revoked_at')->get(['id']);
            if ($device->status === 'revoked' && $pendingInvitations->isEmpty()) {
                return ['revoked' => true, 'duplicate' => true];
            }

            DB::table('sync_devices')->where('id', $device->id)->update([
                'status' => 'revoked', 'authority_branch_id' => null, 'updated_at' => now(),
            ]);
            DB::table('sync_cloud_enrollments')->where('branch_id', $branch->id)
                ->whereNull('accepted_at')->whereNull('revoked_at')
                ->update(['revoked_at' => now(), 'updated_at' => now()]);
            DB::table('sync_security_events')->insert([
                'event_uuid' => (string) Str::uuid(), 'restaurant_id' => $restaurant->id,
                'branch_id' => $branch->id, 'actor_id' => $actor->id, 'device_uuid' => $device->device_uuid,
                'event_type' => 'group_owner_sync_device_revoked', 'occurred_at' => now(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('saas_admin_events')->insert([
                'actor_id' => $actor->id, 'restaurant_id' => $restaurant->id,
                'target_type' => 'sync_device', 'target_id' => $device->id,
                'event_type' => 'group_owner_sync_device_revoked', 'request_id' => null,
                'payload_hash' => hash('sha256', $installationUuid.'|revoked'),
                'before_state' => json_encode(['status' => $device->status], JSON_THROW_ON_ERROR),
                'after_state' => json_encode(['status' => 'revoked'], JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);

            return ['revoked' => true, 'duplicate' => false];
        });

        return response()->json($result, $result['duplicate'] ? 200 : 202);
    }

    public function publishBranchPrice(
        Request $request,
        int $groupId,
        int $branchId,
        string $productUuid,
        BranchSyncCipher $cipher,
        SyncProductOverrideApplier $applier,
        SyncOutboxService $outbox,
    ): JsonResponse {
        abort_unless(config('pack08.installation_role') === 'cloud', 404);
        $owner = $this->groupOwner($request);
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:255'],
            'expected_version' => ['required', 'integer', 'min:0'],
            'price_override_millimes' => ['present', 'nullable', 'integer', 'min:0', 'max:10000000'],
            'idempotency_key' => ['required', 'uuid'],
        ]);

        $result = DB::transaction(function () use (
            $request, $owner, $groupId, $branchId, $productUuid, $data, $cipher, $applier, $outbox,
        ): array {
            $actor = User::query()->whereKey($owner->id)->lockForUpdate()->first();
            abort_unless($actor && $actor->is_active && $actor->role === 'group_owner'
                && $request->user()->tokenCan('admin') && Hash::check($data['current_password'], $actor->password),
                403, 'Group Owner re-authentication failed.');
            $membership = DB::table('restaurant_group_owners')->where('group_id', $groupId)
                ->where('user_id', $actor->id)->exists();
            abort_unless($membership, 404);
            $group = DB::table('restaurant_groups')->where('id', $groupId)->lockForUpdate()->first();
            abort_unless($group, 404);
            $branch = DB::table('restaurant_branches')->where('id', $branchId)->where('active', true)
                ->lockForUpdate()->first();
            abort_unless($branch, 404);
            $restaurant = DB::table('restaurants')->where('id', $branch->restaurant_id)
                ->where('group_id', $groupId)->where('active', true)->lockForUpdate()->first();
            abort_unless($restaurant, 404);
            SaasEntitlements::requireFeature((int) $restaurant->id, 'offline_sync');
            $product = DB::table('menu_products')->where('restaurant_id', $restaurant->id)
                ->where('sync_uuid', $productUuid)->lockForUpdate()->first();
            abort_unless($product, 404);

            $existing = DB::table('sync_outbox_events')->where('idempotency_key', $data['idempotency_key'])
                ->lockForUpdate()->first();
            if ($existing) {
                abort_unless((int) $existing->restaurant_id === (int) $restaurant->id
                    && (int) $existing->branch_id === (int) $branch->id
                    && $existing->aggregate_uuid === $productUuid
                    && (int) $existing->base_version === (int) $data['expected_version']
                    && $existing->authority_scope === 'group_owner', 409,
                    'This idempotency key was already used for another sync change.');
                $priorState = $applier->decodePayload((array) $existing, (int) $restaurant->id,
                    (int) $branch->id, $cipher);
                abort_unless($priorState['price_override_millimes'] === $data['price_override_millimes'], 409,
                    'This idempotency key was already used for another sync change.');

                return ['event_uuid' => $existing->event_uuid, 'version' => (int) $existing->aggregate_version,
                    'status' => $existing->status, 'duplicate' => true];
            }

            $current = $applier->stateForProduct((int) $branch->id, (int) $product->id);
            abort_unless($current['version'] === (int) $data['expected_version'], 409,
                'The branch price changed. Refresh and review the current version before publishing.');
            $head = DB::table('sync_inbox_heads')->where('restaurant_id', $restaurant->id)
                ->where('branch_id', $branch->id)->where('aggregate_type', 'menu_product')
                ->where('aggregate_uuid', $productUuid)->lockForUpdate()->first();
            if ($head) {
                abort_unless(! (bool) $head->requires_review
                    && (int) $head->contiguous_version === (int) $data['expected_version'], 409,
                    'Resolve the existing synchronization conflict before publishing another central price.');
            } else {
                DB::table('sync_inbox_heads')->insert([
                    'restaurant_id' => $restaurant->id, 'branch_id' => $branch->id,
                    'aggregate_type' => 'menu_product', 'aggregate_uuid' => $productUuid,
                    'contiguous_version' => (int) $data['expected_version'],
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $head = DB::table('sync_inbox_heads')->where('restaurant_id', $restaurant->id)
                    ->where('branch_id', $branch->id)->where('aggregate_type', 'menu_product')
                    ->where('aggregate_uuid', $productUuid)->lockForUpdate()->firstOrFail();
            }
            $nextState = array_intersect_key($current, array_flip([
                'name_override', 'description_override', 'price_override_millimes', 'available_override',
            ]));
            $nextState['price_override_millimes'] = $data['price_override_millimes'];
            $newVersion = $applier->applyApprovedState((int) $branch->id, (int) $product->id,
                (int) $data['expected_version'], $nextState);
            $event = $outbox->recordBranchPriceChange((int) $restaurant->id, (int) $branch->id,
                (int) $product->id, (int) $actor->id, (int) $data['expected_version'], $newVersion,
                $nextState, $data['idempotency_key'], 'group_owner');
            DB::table('sync_inbox_heads')->where('id', $head->id)->update([
                'contiguous_version' => $newVersion, 'updated_at' => now(),
            ]);
            DB::table('saas_admin_events')->insert([
                'actor_id' => $actor->id, 'restaurant_id' => $restaurant->id,
                'target_type' => 'branch_product_price', 'target_id' => $product->id,
                'event_type' => 'group_owner_price_published', 'request_id' => $data['idempotency_key'],
                'payload_hash' => $event->request_payload_hash,
                'before_state' => json_encode(['version' => $current['version'],
                    'price_override_millimes' => $current['price_override_millimes']], JSON_THROW_ON_ERROR),
                'after_state' => json_encode(['version' => $newVersion,
                    'price_override_millimes' => $nextState['price_override_millimes']], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);

            return ['event_uuid' => $event->event_uuid, 'version' => $newVersion,
                'status' => $event->status, 'duplicate' => false];
        });

        return response()->json($result, $result['duplicate'] ? 200 : 201);
    }

    public function syncConflicts(
        Request $request,
        int $groupId,
        BranchSyncCipher $cipher,
        SyncProductOverrideApplier $applier,
    ): array {
        abort_unless(config('pack08.installation_role') === 'cloud', 404);
        $owner = $this->groupOwner($request);
        abort_unless(DB::table('restaurant_group_owners')->where('group_id', $groupId)
            ->where('user_id', $owner->id)->exists(), 404);

        $rows = DB::table('sync_inbox_conflicts as conflict')
            ->join('sync_inbox_events as event', 'event.id', '=', 'conflict.inbox_event_id')
            ->join('restaurant_branches as branch', 'branch.id', '=', 'conflict.branch_id')
            ->join('restaurants as restaurant', 'restaurant.id', '=', 'conflict.restaurant_id')
            ->join('menu_products as product', function ($join): void {
                $join->on('product.restaurant_id', '=', 'conflict.restaurant_id')
                    ->on('product.sync_uuid', '=', 'event.aggregate_uuid');
            })
            ->where('restaurant.group_id', $groupId)->where('conflict.status', 'pending')
            ->where('event.authority_scope', 'branch')->orderBy('conflict.created_at')->limit(100)
            ->get(['conflict.id as conflict_id', 'conflict.branch_id', 'conflict.observed_version',
                'conflict.created_at as conflict_created_at', 'event.*', 'branch.name as branch_name',
                'product.id as product_id', 'product.name as product_name']);

        return ['conflicts' => $rows->map(function (object $row) use ($cipher, $applier): array {
            try {
                $incoming = $applier->decodePayload((array) $row, (int) $row->restaurant_id,
                    (int) $row->branch_id, $cipher);
                $reviewable = true;
            } catch (\RuntimeException|\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                $incoming = null;
                $reviewable = false;
            }

            $current = DB::table('branch_product_overrides')->where('branch_id', $row->branch_id)
                ->where('product_id', $row->product_id)->first();

            return [
                'event_uuid' => $row->event_uuid, 'branch_id' => (int) $row->branch_id,
                'branch_name' => $row->branch_name, 'product_uuid' => $row->aggregate_uuid,
                'product_name' => $row->product_name, 'base_version' => (int) $row->base_version,
                'incoming_version' => (int) $row->aggregate_version,
                'observed_version' => (int) $row->observed_version,
                'current' => $applier->stateForProduct((int) $row->branch_id, (int) $row->product_id),
                'incoming' => $incoming, 'reviewable' => $reviewable,
                'created_at' => $row->conflict_created_at,
            ];
        })->values()->all()];
    }

    public function decideSyncConflict(
        Request $request,
        int $groupId,
        string $eventUuid,
        BranchSyncCipher $cipher,
        SyncProductOverrideApplier $applier,
        SyncOutboxService $outbox,
        SyncController $sync,
    ): JsonResponse {
        abort_unless(config('pack08.installation_role') === 'cloud', 404);
        $owner = $this->groupOwner($request);
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:255'],
            'decision' => ['required', 'in:approve,reject'],
            'reviewed_version' => ['required', 'integer', 'min:0'],
        ]);

        $result = DB::transaction(function () use (
            $request, $owner, $groupId, $eventUuid, $data, $cipher, $applier, $outbox, $sync,
        ): array {
            $actor = User::query()->whereKey($owner->id)->lockForUpdate()->first();
            abort_unless($actor && $actor->is_active && $actor->role === 'group_owner'
                && $request->user()->tokenCan('admin') && Hash::check($data['current_password'], $actor->password),
                403, 'Group Owner re-authentication failed.');
            abort_unless(DB::table('restaurant_group_owners')->where('group_id', $groupId)
                ->where('user_id', $actor->id)->exists(), 404);
            $group = DB::table('restaurant_groups')->where('id', $groupId)->lockForUpdate()->first();
            abort_unless($group, 404);

            $candidate = DB::table('sync_inbox_conflicts as conflict')
                ->join('sync_inbox_events as event', 'event.id', '=', 'conflict.inbox_event_id')
                ->join('restaurants as restaurant', 'restaurant.id', '=', 'conflict.restaurant_id')
                ->where('restaurant.group_id', $groupId)->where('event.event_uuid', $eventUuid)
                ->where('event.authority_scope', 'branch')
                ->first(['conflict.id as conflict_id', 'conflict.status as conflict_status',
                    'conflict.inbox_event_id', 'event.*', 'restaurant.id as scoped_restaurant_id']);
            abort_unless($candidate, 404);

            $branch = DB::table('restaurant_branches')->where('id', $candidate->branch_id)
                ->where('restaurant_id', $candidate->scoped_restaurant_id)->lockForUpdate()->first();
            abort_unless($branch, 404);
            $restaurant = DB::table('restaurants')->where('id', $candidate->scoped_restaurant_id)
                ->where('group_id', $groupId)->lockForUpdate()->first();
            abort_unless($restaurant, 404);
            $product = DB::table('menu_products')->where('restaurant_id', $restaurant->id)
                ->where('sync_uuid', $candidate->aggregate_uuid)->lockForUpdate()->first();
            abort_unless($product, 404);
            $conflict = DB::table('sync_inbox_conflicts')->where('id', $candidate->conflict_id)
                ->lockForUpdate()->first();
            abort_unless($conflict, 404);
            if ($conflict->status !== 'pending') {
                $prior = DB::table('sync_conflict_decisions')->where('conflict_id', $conflict->id)
                    ->where('actor_id', $actor->id)->where('decision', $data['decision'])->first();
                abort_unless($prior, 409, 'This synchronization conflict has already been resolved.');

                return ['decision' => $prior->decision, 'resolved_version' => $prior->resolved_version,
                    'duplicate' => true];
            }
            $head = DB::table('sync_inbox_heads')->where('restaurant_id', $restaurant->id)
                ->where('branch_id', $branch->id)->where('aggregate_type', $candidate->aggregate_type)
                ->where('aggregate_uuid', $candidate->aggregate_uuid)->lockForUpdate()->first();
            abort_unless($head, 409);
            $event = DB::table('sync_inbox_events')->where('id', $candidate->inbox_event_id)
                ->lockForUpdate()->firstOrFail();
            $current = $applier->stateForProduct((int) $branch->id, (int) $product->id);
            abort_unless($current['version'] === (int) $data['reviewed_version'], 409,
                'The central menu changed after this conflict was reviewed. Refresh and review again.');

            $resolvedVersion = null;
            if ($data['decision'] === 'approve') {
                $incoming = $applier->decodePayload((array) $event, (int) $restaurant->id,
                    (int) $branch->id, $cipher);
                $nextVersion = (int) $data['reviewed_version'] + 1;
                abort_if(DB::table('sync_outbox_events')->where('branch_id', $branch->id)
                    ->where('aggregate_type', $event->aggregate_type)->where('aggregate_uuid', $event->aggregate_uuid)
                    ->where('aggregate_version', $nextVersion)->exists(), 409,
                    'A central event already uses the next version. Keep this conflict pending for review.');
                $resolvedVersion = $applier->applyApprovedState((int) $branch->id, (int) $product->id,
                    (int) $data['reviewed_version'], $incoming);
                $outbox->recordBranchPriceChange((int) $restaurant->id, (int) $branch->id,
                    (int) $product->id, (int) $actor->id, (int) $data['reviewed_version'],
                    $resolvedVersion, $incoming, null, 'group_owner');
            }

            $status = $data['decision'] === 'approve' ? 'approved' : 'rejected';
            $now = now();
            DB::table('sync_inbox_conflicts')->where('id', $conflict->id)->update([
                'status' => $status, 'resolved_version' => $resolvedVersion, 'decided_by' => $actor->id,
                'decided_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('sync_inbox_events')->where('id', $event->id)->update([
                'status' => $status === 'approved' ? 'applied' : 'rejected', 'updated_at' => $now,
            ]);
            DB::table('sync_conflict_decisions')->insert([
                'conflict_id' => $conflict->id, 'restaurant_id' => $restaurant->id,
                'branch_id' => $branch->id, 'actor_id' => $actor->id, 'event_uuid' => $event->event_uuid,
                'decision' => $data['decision'], 'reviewed_version' => $data['reviewed_version'],
                'resolved_version' => $resolvedVersion, 'decided_at' => $now,
            ]);
            $pending = DB::table('sync_inbox_conflicts as remaining')
                ->join('sync_inbox_events as remaining_event', 'remaining_event.id', '=', 'remaining.inbox_event_id')
                ->where('remaining.restaurant_id', $restaurant->id)->where('remaining.branch_id', $branch->id)
                ->where('remaining_event.aggregate_type', $event->aggregate_type)
                ->where('remaining_event.aggregate_uuid', $event->aggregate_uuid)
                ->where('remaining.status', 'pending')->exists();
            $nextCursor = max((int) $head->contiguous_version, (int) $event->aggregate_version);
            DB::table('sync_inbox_heads')->where('id', $head->id)->update([
                'contiguous_version' => $nextCursor, 'requires_review' => $pending, 'updated_at' => $now,
            ]);
            $this->recordSecurityEvent((int) $restaurant->id, (int) $branch->id, (int) $actor->id,
                $data['decision'] === 'approve' ? 'group_owner_sync_conflict_approved' : 'group_owner_sync_conflict_rejected');
            DB::table('saas_admin_events')->insert([
                'actor_id' => $actor->id, 'restaurant_id' => $restaurant->id,
                'target_type' => 'sync_conflict', 'target_id' => $conflict->id,
                'event_type' => 'group_owner_sync_conflict_'.$data['decision'], 'request_id' => null,
                'payload_hash' => hash('sha256', $event->event_uuid.'|'.$data['decision'].'|'.$data['reviewed_version']),
                'before_state' => json_encode(['version' => $current['version']], JSON_THROW_ON_ERROR),
                'after_state' => json_encode(['decision' => $data['decision'],
                    'resolved_version' => $resolvedVersion], JSON_THROW_ON_ERROR), 'created_at' => $now,
            ]);

            $updatedHead = DB::table('sync_inbox_heads')->where('id', $head->id)->firstOrFail();
            $sync->promoteDeferredEvents((int) $restaurant->id, (int) $branch->id,
                (string) $event->aggregate_type, (string) $event->aggregate_uuid, $updatedHead,
                (int) $event->aggregate_version, $cipher, $applier);

            return ['decision' => $data['decision'], 'resolved_version' => $resolvedVersion, 'duplicate' => false];
        });

        return response()->json($result);
    }

    private function recordSecurityEvent(int $restaurantId, int $branchId, int $actorId, string $eventType): void
    {
        DB::table('sync_security_events')->insert([
            'event_uuid' => (string) Str::uuid(), 'restaurant_id' => $restaurantId,
            'branch_id' => $branchId, 'actor_id' => $actorId, 'event_type' => $eventType,
            'occurred_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function groupOwner(Request $request): User
    {
        $authenticated = $request->user();
        abort_unless($authenticated && $authenticated->tokenCan('admin'), 403);
        $owner = User::query()->whereKey($authenticated->id)->where('role', 'group_owner')
            ->where('is_active', true)->first();
        abort_unless($owner, 403);

        return $owner;
    }
}
