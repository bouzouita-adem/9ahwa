<?php

namespace App\Support\Sync;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class SyncOutboxService
{
    public function __construct(private readonly BranchSyncCipher $cipher) {}

    /**
     * Persist one encrypted, versioned branch price event in the same
     * transaction as its source mutation. The payload is an explicit allowlist.
     *
     * @param  array{name_override: ?string, description_override: ?string, price_override_millimes: ?int, available_override: ?bool}  $state
     */
    public function recordBranchPriceChange(
        int $restaurantId,
        int $branchId,
        int $productId,
        int $actorId,
        int $baseVersion,
        int $newVersion,
        array $state,
        ?string $idempotencyKey = null,
        string $authorityScope = 'branch',
    ): object {
        abort_unless(in_array($authorityScope, ['branch', 'group_owner'], true), 422,
            'Sync event authority is invalid.');
        $restaurantUuid = $this->ensureUuid('restaurants', $restaurantId);
        $branchUuid = $this->ensureUuid('restaurant_branches', $branchId);
        $productUuid = $this->ensureUuid('menu_products', $productId);
        $idempotencyKey ??= (string) Str::uuid();

        $payload = [
            'operation' => 'branch_product_price_override.changed',
            'product_uuid' => $productUuid,
            'name_override' => $state['name_override'],
            'description_override' => $state['description_override'],
            'price_override_millimes' => $state['price_override_millimes'],
            'available_override' => $state['available_override'],
        ];
        $requestPayloadHash = hash('sha256', json_encode($payload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $existing = DB::table('sync_outbox_events')->where('idempotency_key', $idempotencyKey)->first();
        if ($existing) {
            if ((int) $existing->restaurant_id !== $restaurantId
                || (int) $existing->branch_id !== $branchId
                || $existing->aggregate_uuid !== $productUuid
                || (int) $existing->aggregate_version !== $newVersion
                || $existing->authority_scope !== $authorityScope
                || ! is_string($existing->request_payload_hash)
                || ! hash_equals($existing->request_payload_hash, $requestPayloadHash)) {
                throw new ConflictHttpException('This idempotency key was already used for another sync event.');
            }

            return $existing;
        }

        $encrypted = $this->cipher->encrypt($restaurantId, $branchId, $actorId, $payload);
        $eventUuid = (string) Str::uuid();
        $now = now();
        $id = DB::table('sync_outbox_events')->insertGetId([
            'event_uuid' => $eventUuid,
            'idempotency_key' => $idempotencyKey,
            'event_type' => 'branch_product_override.changed',
            'schema_version' => 1,
            'restaurant_id' => $restaurantId,
            'restaurant_uuid' => $restaurantUuid,
            'branch_id' => $branchId,
            'branch_uuid' => $branchUuid,
            'actor_id' => $actorId,
            'aggregate_type' => 'menu_product',
            'aggregate_uuid' => $productUuid,
            'base_version' => $baseVersion,
            'aggregate_version' => $newVersion,
            'key_version' => $encrypted['key_version'],
            'nonce' => $encrypted['nonce'],
            'payload_ciphertext' => $encrypted['ciphertext'],
            'payload_hash' => $encrypted['payload_hash'],
            'authority_scope' => $authorityScope,
            'request_payload_hash' => $requestPayloadHash,
            'status' => 'pending',
            'attempts' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return DB::table('sync_outbox_events')->where('id', $id)->first();
    }

    private function ensureUuid(string $table, int $id): string
    {
        $row = DB::table($table)->where('id', $id)->first();
        abort_unless($row, 404);
        if (Str::isUuid((string) $row->sync_uuid)) {
            return (string) $row->sync_uuid;
        }

        $uuid = (string) Str::uuid();
        DB::table($table)->where('id', $id)->whereNull('sync_uuid')->update(['sync_uuid' => $uuid]);

        return (string) DB::table($table)->where('id', $id)->value('sync_uuid');
    }
}
