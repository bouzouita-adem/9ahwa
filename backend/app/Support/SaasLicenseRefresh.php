<?php

namespace App\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/** Refreshes branch grants through a durable, leased request record with bounded retry delays. */
final class SaasLicenseRefresh
{
    /** @return array{sent: int, refreshed: int, retried: int, failed: int} */
    public function run(int $limit = 50): array
    {
        abort_unless(config('pack08.installation_role') === 'branch'
            && config('saas.license.mode') === 'signed_grant', 409,
            'Signed license refresh is disabled for this installation.');
        foreach (['sync_installation_secrets', 'sync_devices', 'saas_license_refresh_states',
            'saas_offline_license_grants'] as $table) {
            abort_unless(\Illuminate\Support\Facades\Schema::hasTable($table), 503,
                'Signed license storage is unavailable.');
        }

        $results = ['sent' => 0, 'refreshed' => 0, 'retried' => 0, 'failed' => 0];
        $installations = DB::table('sync_installation_secrets as secret')
            ->join('restaurant_branches as branch', 'branch.id', '=', 'secret.branch_id')
            ->join('restaurants', 'restaurants.id', '=', 'branch.restaurant_id')
            ->where('branch.active', true)->where('restaurants.active', true)
            ->orderBy('secret.id')->limit(max(1, min(100, $limit)))
            ->get(['secret.branch_id', 'secret.installation_uuid', 'secret.cloud_url',
                'secret.device_token_ciphertext', 'branch.restaurant_id']);

        foreach ($installations as $installation) {
            $state = $this->claimRequest($installation);
            if ($state === null) {
                continue;
            }
            $results['sent']++;
            try {
                $token = Crypt::decryptString($installation->device_token_ciphertext);
                abort_unless(preg_match('/^[a-f0-9]{64}$/', $token) === 1, 409,
                    'Stored synchronization credential is invalid.');
                $device = DB::table('sync_devices')->where('restaurant_id', $installation->restaurant_id)
                    ->where('branch_id', $installation->branch_id)
                    ->where('installation_uuid', $installation->installation_uuid)
                    ->where('token_hash', hash('sha256', $token))->where('status', 'active')->first();
                abort_unless($device, 401, 'No active synchronization device matches this installation.');
                $cloudUrl = $this->validatedCloudUrl((string) $installation->cloud_url);
                $response = Http::timeout(12)->withOptions(['allow_redirects' => false])->acceptJson()
                    ->withToken($token)->post($cloudUrl.'/api/sync/v1/license/grant', [
                        'request_id' => $state->request_id,
                    ]);
                if ($response->serverError() || in_array($response->status(), [408, 425, 429], true)) {
                    throw new ConnectionException('Cloud license service is temporarily unavailable.');
                }
                $receipt = $response->json();
                abort_unless($response->successful() && is_array($receipt)
                    && is_string($receipt['grant'] ?? null) && is_string($receipt['grant_uuid'] ?? null)
                    && is_string($receipt['expires_at'] ?? null), 502,
                    'Cloud returned an invalid signed-license response.');
                app(SaasLicenseGrants::class)->applyForDevice($device, $state->request_id, $receipt['grant']);
                $this->completeRequest((int) $state->id);
                $results['refreshed']++;
            } catch (Throwable $exception) {
                $errorCode = $exception instanceof ConnectionException ? 'remote_unavailable' : 'refresh_failed';
                $this->failRequest((int) $state->id, $errorCode);
                $results['retried']++;
                $results['failed']++;
            }
        }

        return $results;
    }

    private function claimRequest(object $installation): ?object
    {
        return DB::transaction(function () use ($installation): ?object {
            $state = DB::table('saas_license_refresh_states')->where('branch_id', $installation->branch_id)
                ->lockForUpdate()->first();
            if (! $state) {
                $now = now();
                $id = DB::table('saas_license_refresh_states')->insertGetId([
                    'restaurant_id' => $installation->restaurant_id, 'branch_id' => $installation->branch_id,
                    'installation_uuid' => $installation->installation_uuid, 'request_id' => (string) Str::uuid(),
                    'attempts' => 0, 'next_attempt_at' => null, 'locked_until' => null,
                    'last_succeeded_at' => null, 'last_error_code' => null,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                $state = DB::table('saas_license_refresh_states')->where('id', $id)->lockForUpdate()->first();
            }
            abort_unless((int) $state->restaurant_id === (int) $installation->restaurant_id
                && (int) $state->branch_id === (int) $installation->branch_id
                && $state->installation_uuid === $installation->installation_uuid, 409,
                'License retry state does not match the enrolled installation.');
            if (($state->next_attempt_at && now()->lt($state->next_attempt_at))
                || ($state->locked_until && now()->lt($state->locked_until))) {
                return null;
            }
            DB::table('saas_license_refresh_states')->where('id', $state->id)->update([
                'locked_until' => now()->addMinutes(2), 'updated_at' => now(),
            ]);
            $state->locked_until = now()->addMinutes(2);

            return $state;
        });
    }

    private function completeRequest(int $id): void
    {
        DB::table('saas_license_refresh_states')->where('id', $id)->update([
            'request_id' => (string) Str::uuid(), 'attempts' => 0,
            'next_attempt_at' => null, 'locked_until' => null, 'last_succeeded_at' => now(),
            'last_error_code' => null, 'updated_at' => now(),
        ]);
    }

    private function failRequest(int $id, string $errorCode): void
    {
        DB::transaction(function () use ($id, $errorCode): void {
            $state = DB::table('saas_license_refresh_states')->where('id', $id)->lockForUpdate()->first();
            if (! $state) {
                return;
            }
            $attempts = (int) $state->attempts + 1;
            DB::table('saas_license_refresh_states')->where('id', $id)->update([
                'attempts' => $attempts,
                'next_attempt_at' => now()->addSeconds(min(21600, 2 ** min(14, $attempts))),
                'locked_until' => null, 'last_error_code' => $errorCode, 'updated_at' => now(),
            ]);
        });
    }

    private function validatedCloudUrl(string $url): string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
            || ! in_array($parts['path'] ?? '', ['', '/'], true)) {
            throw new \RuntimeException('Stored cloud endpoint is not valid.');
        }
        $host = strtolower((string) $parts['host']);
        $loopback = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        $scheme = (string) ($parts['scheme'] ?? '');
        if ($scheme === 'http' && $loopback && app()->environment(['local', 'testing'])) {
            return rtrim($url, '/');
        }
        $trusted = parse_url((string) config('pack08.sync_cloud_url', ''));
        abort_unless($scheme === 'https' && is_array($trusted)
            && ($trusted['scheme'] ?? null) === 'https'
            && strtolower((string) ($trusted['host'] ?? '')) === $host
            && (int) ($trusted['port'] ?? 443) === (int) ($parts['port'] ?? 443)
            && ! isset($trusted['user']) && ! isset($trusted['pass'])
            && ! isset($trusted['query']) && ! isset($trusted['fragment'])
            && in_array($trusted['path'] ?? '', ['', '/'], true), 409,
            'Stored cloud endpoint does not match the configured trusted endpoint.');

        return rtrim($url, '/');
    }
}
