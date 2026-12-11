<?php

namespace App\Support\Sync;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

final class SyncControlOutboxDispatcher
{
    /** @return array{sent:int,acknowledged:int,retried:int} */
    public function dispatchBranch(string $branchUuid, int $limit = 25): array
    {
        $branch = DB::table('restaurant_branches')->where('sync_uuid', $branchUuid)->first();
        abort_unless($branch, 404);
        $secret = DB::table('sync_installation_secrets')->where('branch_id', $branch->id)->first();
        abort_unless($secret, 409, 'This branch has no cloud enrollment credentials.');
        $device = DB::table('sync_devices')->where('restaurant_id', $branch->restaurant_id)
            ->where('branch_id', $branch->id)->where('installation_uuid', $secret->installation_uuid)->first();
        abort_unless($device, 401, 'The enrolled installation is unavailable.');

        try {
            $token = Crypt::decryptString($secret->device_token_ciphertext);
        } catch (Throwable) {
            abort(401, 'Stored synchronization credentials cannot be opened.');
        }
        abort_unless(is_string($token) && preg_match('/^[a-f0-9]{64}$/', $token) === 1
            && hash_equals((string) $device->token_hash, hash('sha256', $token)), 401,
            'Stored synchronization credentials failed verification.');

        $counters = ['sent' => 0, 'acknowledged' => 0, 'retried' => 0];
        try {
            $cloudUrl = $this->validatedCloudUrl((string) $secret->cloud_url);
            $events = DB::table('sync_control_outbox_events')->where('branch_id', $branch->id)
                ->where('installation_uuid', $secret->installation_uuid)
                ->whereIn('status', ['pending', 'processing'])
                ->where(function ($query): void {
                    $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now());
                })->orderBy('id')->limit(max(1, min(100, $limit)))->get();

            foreach ($events as $candidate) {
                $event = DB::transaction(function () use ($branch, $secret, $candidate): ?object {
                    $locked = DB::table('sync_control_outbox_events')->where('id', $candidate->id)
                        ->lockForUpdate()->first();
                    if (! $locked || ! in_array($locked->status, ['pending', 'processing'], true)
                        || ($locked->next_attempt_at !== null && now()->lt($locked->next_attempt_at))) {
                        return null;
                    }
                    DB::table('sync_control_outbox_events')->where('id', $locked->id)->update([
                        'status' => 'processing', 'attempts' => DB::raw('attempts + 1'),
                        'next_attempt_at' => now()->addMinute(), 'last_error_code' => null, 'updated_at' => now(),
                    ]);

                    return DB::table('sync_control_outbox_events')->where('id', $locked->id)->first();
                });
                if (! $event) {
                    continue;
                }
                $counters['sent']++;
                $errorCode = 'remote_rejected';
                $plain = null;
                $payload = null;
                try {
                    $plain = Crypt::decryptString($event->payload_ciphertext);
                    $payload = json_decode($plain, true, 32, JSON_THROW_ON_ERROR);
                    if (! is_array($payload) || ! hash_equals((string) $event->payload_hash,
                        $this->payloadHash((string) $event->event_type, $payload))) {
                        throw new \RuntimeException('Stored control event failed integrity validation.');
                    }
                    [$path, $body] = $this->requestFor($event, $payload);
                    $response = Http::timeout(12)->withOptions(['allow_redirects' => false])->acceptJson()
                        ->withToken($token)->post($cloudUrl.$path, $body);
                    $receipt = $response->json();
                    if (! $response->successful() || ! is_array($receipt)
                        || ($receipt['event_uuid'] ?? null) !== $event->event_uuid
                        || ($receipt['payload_hash'] ?? null) !== $event->payload_hash
                        || ($receipt['acknowledged'] ?? false) !== true) {
                        $temporary = $response->serverError()
                            || in_array($response->status(), [408, 425, 429], true);
                        $errorCode = $temporary ? 'cloud_unavailable' : 'remote_rejected';
                        $this->scheduleRetry($event, $errorCode, ! $temporary);
                        $counters['retried']++;
                        continue;
                    }

                    DB::transaction(function () use ($event, $secret): void {
                        DB::table('sync_control_outbox_events')->where('id', $event->id)->update([
                            'status' => 'acknowledged', 'acknowledged_at' => now(),
                            'next_attempt_at' => null, 'last_error_code' => null, 'updated_at' => now(),
                        ]);
                        if ($event->event_type === 'device.revoked') {
                            DB::table('sync_installation_secrets')->where('id', $secret->id)->update([
                                'device_token_ciphertext' => Crypt::encryptString(''), 'updated_at' => now(),
                            ]);
                        }
                    });
                    $counters['acknowledged']++;
                } catch (Throwable $exception) {
                    $errorCode = $exception instanceof \Illuminate\Http\Client\ConnectionException
                        ? 'cloud_unavailable' : 'control_event_invalid';
                    $this->scheduleRetry($event, $errorCode, $errorCode === 'control_event_invalid');
                    $counters['retried']++;
                } finally {
                    if (function_exists('sodium_memzero')) {
                        if (is_string($plain)) {
                            sodium_memzero($plain);
                        }
                        if (is_array($payload) && isset($payload['key_ring']) && is_array($payload['key_ring'])) {
                            foreach ($payload['key_ring'] as &$entry) {
                                if (isset($entry['key']) && is_string($entry['key'])) {
                                    sodium_memzero($entry['key']);
                                }
                            }
                            unset($entry);
                        }
                    }
                }
            }
        } finally {
            if (function_exists('sodium_memzero') && is_string($token)) {
                sodium_memzero($token);
            }
        }

        return $counters;
    }

    /** @return array{0:string,1:array<string,mixed>} */
    private function requestFor(object $event, array $payload): array
    {
        return match ($event->event_type) {
            'key_ring.updated' => ['/api/sync/v1/keys', array_merge($payload, [
                'event_uuid' => $event->event_uuid, 'payload_hash' => $event->payload_hash,
            ])],
            'device.revoked' => ['/api/sync/v1/devices/'.rawurlencode((string) $event->installation_uuid).'/revoke', [
                'event_uuid' => $event->event_uuid, 'payload_hash' => $event->payload_hash,
            ]],
            default => throw new \RuntimeException('Stored control event type is unsupported.'),
        };
    }

    private function payloadHash(string $type, array $payload): string
    {
        if ($type === 'key_ring.updated') {
            return hash('sha256', json_encode([
                'installation_uuid' => $payload['installation_uuid'] ?? null,
                'active_key_version' => $payload['active_key_version'] ?? null,
                'key_ring' => $payload['key_ring'] ?? null,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        }

        if ($type === 'device.revoked') {
            return hash('sha256', 'device.revoked|'.($payload['installation_uuid'] ?? ''));
        }

        throw new \RuntimeException('Stored control event type is unsupported.');
    }

    private function scheduleRetry(object $event, string $errorCode, bool $blocked = false): void
    {
        $attempts = min(11, (int) $event->attempts);
        DB::table('sync_control_outbox_events')->where('id', $event->id)->where('status', 'processing')->update([
            'status' => $blocked ? 'blocked' : 'pending', 'attempts' => $attempts,
            'next_attempt_at' => $blocked ? null : now()->addSeconds(min(3600, 2 ** max(1, $attempts))),
            'last_error_code' => $errorCode, 'updated_at' => now(),
        ]);
    }

    private function validatedCloudUrl(string $url): string
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $loopback = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        abort_unless(is_array($parts) && isset($parts['host'])
            && (($parts['scheme'] ?? null) === 'https'
                || (($parts['scheme'] ?? null) === 'http' && $loopback))
            && ! isset($parts['user']) && ! isset($parts['pass'])
            && ! isset($parts['query']) && ! isset($parts['fragment']), 409,
            'Stored cloud endpoint is not eligible for authenticated synchronization.');
        if ($loopback && app()->environment(['local', 'testing'])) {
            return rtrim($url, '/');
        }
        $trusted = parse_url((string) config('pack08.sync_cloud_url', ''));
        abort_unless(is_array($trusted) && ($trusted['scheme'] ?? null) === 'https'
            && strtolower((string) ($trusted['host'] ?? '')) === $host
            && (int) ($trusted['port'] ?? 443) === (int) ($parts['port'] ?? 443)
            && ! isset($trusted['user']) && ! isset($trusted['pass'])
            && ! isset($trusted['query']) && ! isset($trusted['fragment']), 409,
            'Stored cloud endpoint does not match the trusted installation endpoint.');

        return rtrim($url, '/');
    }
}
