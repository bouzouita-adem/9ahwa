<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Issues cloud-signed grants, stores them encrypted on branches, and resolves offline entitlements. */
final class SaasLicenseGrants
{
    private const FEATURES = [
        'multi_branch', 'thermal_printing', 'advanced_reporting', 'offline_sync',
        'reservations', 'loyalty', 'central_catalog', 'group_reporting',
    ];

    /** @return array{grant: string, grant_uuid: string, expires_at: string, duplicate: bool} */
    public function issueForDevice(object $device, string $requestId): array
    {
        abort_unless(config('pack08.installation_role') === 'cloud', 404,
            'Offline license issuance is only available on cloud installations.');

        return DB::transaction(function () use ($device, $requestId): array {
            $lockedDevice = DB::table('sync_devices')->where('id', $device->id)->lockForUpdate()->first();
            abort_unless($lockedDevice && $lockedDevice->status === 'active'
                && $lockedDevice->installation_uuid === $device->installation_uuid, 401,
                'Sync device authorization changed.');
            $restaurant = DB::table('restaurants')->where('id', $lockedDevice->restaurant_id)
                ->where('active', true)->first();
            $branch = DB::table('restaurant_branches')->where('id', $lockedDevice->branch_id)
                ->where('restaurant_id', $lockedDevice->restaurant_id)->where('active', true)->first();
            abort_unless($restaurant && $branch && Str::isUuid((string) $restaurant->sync_uuid)
                && Str::isUuid((string) $branch->sync_uuid)
                && Str::isUuid((string) $lockedDevice->installation_uuid)
                && Str::isUuid((string) $lockedDevice->device_uuid), 403,
                'Sync license scope is not ready.');

            $requestHash = $this->requestHash($lockedDevice, $requestId);
            $previous = DB::table('saas_offline_license_grants')->where('restaurant_id', $restaurant->id)
                ->where('request_id', $requestId)->where('record_type', 'issued')->lockForUpdate()->first();
            if ($previous) {
                abort_unless(hash_equals((string) $previous->request_payload_hash, $requestHash), 409,
                    'License request identifier was reused with a different scope.');
                return ['grant' => Crypt::decryptString($previous->token_ciphertext),
                    'grant_uuid' => $previous->grant_uuid, 'expires_at' => $previous->expires_at, 'duplicate' => true];
            }

            $subscription = DB::table('restaurant_subscriptions as subscription')
                ->join('subscription_plans as plan', 'plan.id', '=', 'subscription.plan_id')
                ->where('subscription.restaurant_id', $restaurant->id)
                ->select('subscription.*', 'plan.slug as plan_slug', 'plan.feature_flags')
                ->lockForUpdate()->first();
            $expiresAt = $this->subscriptionExpiry($subscription);
            $features = $this->subscriptionFeatures($subscription);
            $grantUuid = (string) Str::uuid();
            $issuedAt = now();
            $claims = [
                'iss' => (string) config('saas.license.issuer_id', ''),
                'aud' => 'restoflow-branch',
                'jti' => $grantUuid,
                'restaurant_uuid' => (string) $restaurant->sync_uuid,
                'branch_uuid' => (string) $branch->sync_uuid,
                'installation_uuid' => (string) $lockedDevice->installation_uuid,
                'device_uuid' => (string) $lockedDevice->device_uuid,
                'plan_slug' => (string) $subscription->plan_slug,
                'features' => $features,
                'iat' => $issuedAt->timestamp,
                'nbf' => $issuedAt->timestamp,
                'exp' => $expiresAt->timestamp,
            ];
            $signedGrant = app(OfflineLicenseGrant::class)->issueWithMetadata($claims);
            $token = $signedGrant['token'];
            $this->recordSigningKeyObservation($signedGrant['key_id'], $signedGrant['fingerprint']);
            $id = DB::table('saas_offline_license_grants')->insertGetId([
                'restaurant_id' => $restaurant->id, 'branch_id' => $branch->id,
                'installation_uuid' => $lockedDevice->installation_uuid, 'device_uuid' => $lockedDevice->device_uuid,
                'grant_uuid' => $grantUuid, 'record_type' => 'issued', 'request_id' => $requestId,
                'request_payload_hash' => $requestHash, 'token_hash' => hash('sha256', $token),
                'token_ciphertext' => Crypt::encryptString($token), 'issued_at' => $issuedAt,
                'expires_at' => $expiresAt, 'created_at' => $issuedAt, 'updated_at' => $issuedAt,
            ]);
            $this->recordAudit((int) $restaurant->id, (int) $branch->id, $id, $grantUuid,
                $lockedDevice->installation_uuid, $features, $requestId, $requestHash, $expiresAt);

            return ['grant' => $token, 'grant_uuid' => $grantUuid,
                'expires_at' => $expiresAt->toIso8601String(), 'duplicate' => false];
        });
    }

    /** @return array{grant_uuid: string, expires_at: string, duplicate: bool} */
    public function applyForDevice(object $device, string $requestId, string $token): array
    {
        abort_unless(config('pack08.installation_role') === 'branch', 404,
            'Offline license application is only available on branch installations.');

        return DB::transaction(function () use ($device, $requestId, $token): array {
            $lockedDevice = DB::table('sync_devices')->where('id', $device->id)->lockForUpdate()->first();
            abort_unless($lockedDevice && $lockedDevice->status === 'active'
                && (int) $lockedDevice->restaurant_id === (int) $device->restaurant_id
                && (int) $lockedDevice->branch_id === (int) $device->branch_id
                && $lockedDevice->installation_uuid === $device->installation_uuid
                && $lockedDevice->device_uuid === $device->device_uuid, 401,
                'Sync device authorization changed.');
            $restaurant = DB::table('restaurants')->where('id', $lockedDevice->restaurant_id)
                ->where('active', true)->first();
            $branch = DB::table('restaurant_branches')->where('id', $lockedDevice->branch_id)
                ->where('restaurant_id', $lockedDevice->restaurant_id)->where('active', true)->first();
            $secret = DB::table('sync_installation_secrets')->where('branch_id', $lockedDevice->branch_id)
                ->where('installation_uuid', $lockedDevice->installation_uuid)->lockForUpdate()->first();
            abort_unless($restaurant && $branch && $secret
                && $secret->installation_uuid === $lockedDevice->installation_uuid, 403,
                'Sync license scope is not ready.');
            $claims = app(OfflineLicenseGrant::class)->verify($token, [
                'restaurant_uuid' => (string) $restaurant->sync_uuid,
                'branch_uuid' => (string) $branch->sync_uuid,
                'installation_uuid' => (string) $lockedDevice->installation_uuid,
                'device_uuid' => (string) $lockedDevice->device_uuid,
            ]);
            abort_unless($claims !== null, 403, 'Offline license grant is invalid.');
            $requestHash = $this->requestHash($lockedDevice, $requestId);
            $tokenHash = hash('sha256', $token);
            $previous = DB::table('saas_offline_license_grants')->where('restaurant_id', $restaurant->id)
                ->where('request_id', $requestId)->where('record_type', 'installed')->lockForUpdate()->first();
            if ($previous) {
                abort_unless(hash_equals((string) $previous->request_payload_hash, $requestHash)
                    && hash_equals((string) $previous->token_hash, $tokenHash), 409,
                    'License request identifier was reused with a different grant.');
                return ['grant_uuid' => $previous->grant_uuid, 'expires_at' => $previous->expires_at, 'duplicate' => true];
            }

            DB::table('saas_offline_license_grants')->where('installation_uuid', $device->installation_uuid)
                ->where('record_type', 'installed')->whereNull('revoked_at')
                ->update(['revoked_at' => now(), 'updated_at' => now()]);
            $issuedAt = Carbon::createFromTimestamp((int) $claims['iat']);
            $expiresAt = Carbon::createFromTimestamp((int) $claims['exp']);
            $id = DB::table('saas_offline_license_grants')->insertGetId([
                'restaurant_id' => $restaurant->id, 'branch_id' => $branch->id,
                'installation_uuid' => $device->installation_uuid, 'device_uuid' => $device->device_uuid,
                'grant_uuid' => $claims['jti'], 'record_type' => 'installed', 'request_id' => $requestId,
                'request_payload_hash' => $requestHash, 'token_hash' => $tokenHash,
                'token_ciphertext' => Crypt::encryptString($token), 'issued_at' => $issuedAt,
                'expires_at' => $expiresAt, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->recordAudit((int) $restaurant->id, (int) $branch->id, $id, $claims['jti'],
                $lockedDevice->installation_uuid, $claims['features'], (string) Str::uuid(), $requestHash, $expiresAt,
                'offline_license_installed');

            return ['grant_uuid' => $claims['jti'], 'expires_at' => $expiresAt->toIso8601String(), 'duplicate' => false];
        });
    }

    public function allowsFeature(int $restaurantId, string $feature): bool
    {
        if (! in_array($feature, self::FEATURES, true) || ! Schema::hasTable('saas_offline_license_grants')
            || ! Schema::hasTable('sync_installation_secrets')) {
            return false;
        }
        $installations = DB::table('sync_installation_secrets as secret')
            ->join('restaurant_branches as branch', 'branch.id', '=', 'secret.branch_id')
            ->join('restaurants', 'restaurants.id', '=', 'branch.restaurant_id')
            ->where('branch.restaurant_id', $restaurantId)->where('branch.active', true)
            ->where('restaurants.active', true)
            ->get(['secret.installation_uuid', 'branch.id as branch_id', 'branch.sync_uuid as branch_uuid',
                'restaurants.sync_uuid as restaurant_uuid']);
        if ($installations->count() !== 1) {
            return false;
        }
        $installation = $installations->first();
        $grant = DB::table('saas_offline_license_grants')->where('restaurant_id', $restaurantId)
            ->where('branch_id', $installation->branch_id)->where('installation_uuid', $installation->installation_uuid)
            ->where('record_type', 'installed')->whereNull('revoked_at')
            ->orderByDesc('issued_at')->orderByDesc('id')->first();
        if (! $grant) {
            return false;
        }
        try {
            $token = Crypt::decryptString($grant->token_ciphertext);
        } catch (\Throwable) {
            return false;
        }
        if (! hash_equals((string) $grant->token_hash, hash('sha256', $token))) {
            return false;
        }
        $claims = app(OfflineLicenseGrant::class)->verify($token, [
            'restaurant_uuid' => (string) $installation->restaurant_uuid,
            'branch_uuid' => (string) $installation->branch_uuid,
            'installation_uuid' => (string) $installation->installation_uuid,
            'device_uuid' => (string) $grant->device_uuid,
        ]);

        return $claims !== null && ($claims['features'][$feature] ?? false) === true;
    }

    private function subscriptionExpiry(?object $subscription): Carbon
    {
        abort_unless($subscription, 403, 'A subscription is required to issue an offline license.');
        $now = now();
        $status = (string) $subscription->status;
        if ($status === 'trial') {
            abort_unless($subscription->trial_ends_at && $now->lte($subscription->trial_ends_at), 403,
                'The trial is not eligible for an offline license.');
            $naturalEnd = Carbon::parse($subscription->trial_ends_at);
        } else {
            abort_unless(in_array($status, ['active', 'cancelled', 'past_due'], true), 403,
                'The subscription is not eligible for an offline license.');
            abort_unless(! $subscription->period_starts_at || $now->gte($subscription->period_starts_at), 403,
                'The subscription period has not started.');
            abort_unless($subscription->period_ends_at, 403, 'The subscription has no end date.');
            $naturalEnd = Carbon::parse($subscription->period_ends_at);
            if ($status === 'past_due') {
                $naturalEnd->addDays(max(0, min(90, (int) config('saas.lifecycle.grace_days', 0))));
            }
        }
        abort_unless($naturalEnd->gt($now), 403, 'The subscription has expired.');
        $maxDays = max(1, min(30, (int) config('saas.license.max_grant_days', 7)));
        $grantEnd = $now->copy()->addDays($maxDays);

        return $naturalEnd->lt($grantEnd) ? $naturalEnd : $grantEnd;
    }

    /** @return array<string, bool> */
    private function subscriptionFeatures(object $subscription): array
    {
        $plan = json_decode((string) $subscription->feature_flags, true);
        $overrides = $subscription->feature_overrides === null ? []
            : json_decode((string) $subscription->feature_overrides, true);
        abort_unless(is_array($plan) && is_array($overrides)
            && array_diff(array_keys($plan), self::FEATURES) === []
            && array_diff(array_keys($overrides), self::FEATURES) === [], 403,
            'Subscription feature configuration is invalid.');
        $features = [];
        foreach (self::FEATURES as $feature) {
            $value = array_key_exists($feature, $overrides) ? $overrides[$feature] : ($plan[$feature] ?? false);
            abort_unless(is_bool($value), 403, 'Subscription feature configuration is invalid.');
            $features[$feature] = $value;
        }

        return $features;
    }

    private function requestHash(object $device, string $requestId): string
    {
        return hash('sha256', implode('|', [
            (string) $device->restaurant_id, (string) $device->branch_id,
            (string) $device->installation_uuid, (string) $device->device_uuid, $requestId,
        ]));
    }

    /** @param array<string, bool> $features */
    private function recordAudit(int $restaurantId, int $branchId, int $grantId, string $grantUuid,
        string $installationUuid, array $features, string $requestId, string $requestHash, Carbon $expiresAt,
        string $eventType = 'offline_license_issued'): void
    {
        DB::table('saas_admin_events')->insert([
            'actor_id' => null, 'restaurant_id' => $restaurantId, 'target_type' => 'license_grant',
            'target_id' => $grantId, 'event_type' => $eventType, 'request_id' => $requestId,
            'payload_hash' => $requestHash, 'before_state' => null,
            'after_state' => json_encode([
                'grant_uuid' => $grantUuid, 'branch_id' => $branchId,
                'installation_uuid' => $installationUuid, 'features' => $features,
                'expires_at' => $expiresAt->toIso8601String(),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
        ]);
    }

    private function recordSigningKeyObservation(string $keyId, string $fingerprint): void
    {
        $key = DB::table('saas_license_signing_keys')->where('key_id', $keyId)->lockForUpdate()->first();
        if ($key) {
            abort_unless(hash_equals((string) $key->public_key_fingerprint, $fingerprint), 409,
                'A signing key identifier cannot be reused for different key material.');
            DB::table('saas_license_signing_keys')->where('id', $key->id)->update([
                'last_observed_at' => now(), 'updated_at' => now(),
            ]);

            return;
        }

        $previousKeyExists = DB::table('saas_license_signing_keys')->exists();
        $now = now();
        $id = DB::table('saas_license_signing_keys')->insertGetId([
            'key_id' => $keyId, 'public_key_fingerprint' => $fingerprint,
            'first_observed_at' => $now, 'last_observed_at' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('saas_admin_events')->insert([
            'actor_id' => null, 'restaurant_id' => null, 'target_type' => 'license_key',
            'target_id' => $id,
            'event_type' => $previousKeyExists ? 'offline_license_key_rotated' : 'offline_license_key_activated',
            'request_id' => null, 'payload_hash' => hash('sha256', $keyId.'|'.$fingerprint),
            'before_state' => null,
            'after_state' => json_encode(['key_id' => $keyId, 'public_key_fingerprint' => $fingerprint,
                'observed_at' => $now->toIso8601String()], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'created_at' => $now,
        ]);
    }
}
