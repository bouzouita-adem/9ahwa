<?php

namespace App\Support\Sync;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class SyncProductOverrideApplier
{
    private const PAYLOAD_KEYS = [
        'operation', 'product_uuid', 'name_override', 'description_override',
        'price_override_millimes', 'available_override',
    ];

    /**
     * @param  array<string, mixed>  $event
     * @return array{name_override: ?string, description_override: ?string, price_override_millimes: ?int, available_override: ?bool}
     */
    public function decodePayload(
        array $event,
        int $restaurantId,
        int $branchId,
        BranchSyncCipher $cipher,
    ): array {
        $payload = $cipher->decryptPayload(
            $restaurantId,
            $branchId,
            (int) $event['key_version'],
            (string) $event['nonce'],
            (string) $event['payload_ciphertext'],
            (string) $event['payload_hash'],
        );
        $keys = array_keys($payload);
        sort($keys);
        $expectedKeys = self::PAYLOAD_KEYS;
        sort($expectedKeys);

        if ($keys !== $expectedKeys
            || ! in_array($payload['operation'] ?? null, [
                'branch_product_override.changed', 'branch_product_price_override.changed',
            ], true)
            || ($payload['product_uuid'] ?? null) !== $event['aggregate_uuid']) {
            throw new RuntimeException('Sync event payload is unsupported.');
        }

        $name = $payload['name_override'];
        $description = $payload['description_override'];
        $price = $payload['price_override_millimes'];
        $available = $payload['available_override'];

        if ((! is_null($name) && (! is_string($name) || mb_strlen($name) > 100))
            || (! is_null($description) && (! is_string($description) || mb_strlen($description) > 1000))
            || (! is_null($price) && (! is_int($price) || $price < 0 || $price > 10000000))
            || (! is_null($available) && ! is_bool($available))) {
            throw new RuntimeException('Sync event payload is invalid.');
        }

        return [
            'name_override' => $name,
            'description_override' => $description,
            'price_override_millimes' => $price,
            'available_override' => $available,
        ];
    }

    /**
     * Apply a non-conflicting event. An existing version is accepted only when
     * its complete allowlisted state is identical.
     *
     * @param  array<string, mixed>  $event
     * @param  array{name_override: ?string, description_override: ?string, price_override_millimes: ?int, available_override: ?bool}  $state
     */
    public function applyIfVersionMatches(
        int $branchId,
        int $productId,
        array $event,
        array $state,
    ): bool {
        $override = DB::table('branch_product_overrides')->where('branch_id', $branchId)
            ->where('product_id', $productId)->lockForUpdate()->first();
        $currentVersion = $override ? (int) $override->sync_version : 0;
        $baseVersion = (int) $event['base_version'];
        $aggregateVersion = (int) $event['aggregate_version'];

        if ($currentVersion === $aggregateVersion && $override && $this->sameState($override, $state)) {
            return true;
        }

        if ($currentVersion !== $baseVersion) {
            return false;
        }

        $this->storeState($branchId, $productId, $override, $state, $aggregateVersion);

        return true;
    }

    /**
     * Apply a state explicitly approved against a just-reviewed version.
     * The caller holds the branch, product, and inbox-head locks.
     *
     * @param  array{name_override: ?string, description_override: ?string, price_override_millimes: ?int, available_override: ?bool}  $state
     */
    public function applyApprovedState(
        int $branchId,
        int $productId,
        int $reviewedVersion,
        array $state,
    ): int {
        $override = DB::table('branch_product_overrides')->where('branch_id', $branchId)
            ->where('product_id', $productId)->lockForUpdate()->first();
        $currentVersion = $override ? (int) $override->sync_version : 0;
        abort_unless($currentVersion === $reviewedVersion, 409,
            'The menu changed after this conflict was reviewed. Refresh and review it again.');

        $resolvedVersion = $currentVersion + 1;
        $this->storeState($branchId, $productId, $override, $state, $resolvedVersion);

        return $resolvedVersion;
    }

    /**
     * @return array{version:int,name_override:?string,description_override:?string,price_override_millimes:?int,available_override:?bool}
     */
    public function stateForProduct(int $branchId, int $productId): array
    {
        $override = DB::table('branch_product_overrides')->where('branch_id', $branchId)
            ->where('product_id', $productId)->first();

        return $override ? [
            'version' => (int) $override->sync_version,
            'name_override' => $override->name_override,
            'description_override' => $override->description_override,
            'price_override_millimes' => $override->price_override_millimes === null
                ? null : (int) $override->price_override_millimes,
            'available_override' => $override->available_override === null
                ? null : (bool) $override->available_override,
        ] : [
            'version' => 0,
            'name_override' => null,
            'description_override' => null,
            'price_override_millimes' => null,
            'available_override' => null,
        ];
    }

    /**
     * @param  array{name_override: ?string, description_override: ?string, price_override_millimes: ?int, available_override: ?bool}  $state
     */
    private function storeState(int $branchId, int $productId, ?object $override, array $state, int $version): void
    {
        $values = $state + ['sync_version' => $version, 'updated_at' => now()];
        if ($override) {
            DB::table('branch_product_overrides')->where('id', $override->id)->update($values);

            return;
        }

        DB::table('branch_product_overrides')->insert($values + [
            'branch_id' => $branchId,
            'product_id' => $productId,
            'sync_uuid' => (string) Str::uuid(),
            'created_at' => now(),
        ]);
    }

    /**
     * @param  array{name_override: ?string, description_override: ?string, price_override_millimes: ?int, available_override: ?bool}  $state
     */
    private function sameState(object $override, array $state): bool
    {
        return $override->name_override === $state['name_override']
            && $override->description_override === $state['description_override']
            && ($override->price_override_millimes === null ? null : (int) $override->price_override_millimes)
                === $state['price_override_millimes']
            && ($override->available_override === null ? null : (bool) $override->available_override)
                === $state['available_override'];
    }
}
