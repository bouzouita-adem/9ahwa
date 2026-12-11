<?php

namespace App\Support\Sync;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

final class SyncPullDispatcher
{
    /** @return array{fetched:int,applied:int,acknowledged:int,retried:int} */
    public function pullBranch(string $branchUuid, string $localUrl, int $limit = 50): array
    {
        $branch = DB::table('restaurant_branches')->where('sync_uuid', $branchUuid)->first();
        abort_unless($branch, 404);
        $secret = DB::table('sync_installation_secrets')->where('branch_id', $branch->id)->first();
        abort_unless($secret, 409, 'This branch has no cloud enrollment credentials.');
        $device = DB::table('sync_devices')->where('branch_id', $branch->id)
            ->where('restaurant_id', $branch->restaurant_id)->where('installation_uuid', $secret->installation_uuid)
            ->where('status', 'active')->first();
        abort_unless($device, 401, 'The branch installation has been revoked.');
        $this->assertLoopbackUrl($localUrl);

        try {
            $token = Crypt::decryptString($secret->device_token_ciphertext);
        } catch (Throwable $exception) {
            throw new RuntimeException('Stored sync installation credentials cannot be opened.', previous: $exception);
        }
        if (! hash_equals((string) $device->token_hash, hash('sha256', $token))) {
            if (function_exists('sodium_memzero')) {
                sodium_memzero($token);
            }
            abort(401, 'Stored sync installation credentials failed verification.');
        }

        $counters = ['fetched' => 0, 'applied' => 0, 'acknowledged' => 0, 'retried' => 0];
        try {
            $cloudUrl = rtrim((string) $secret->cloud_url, '/');
            $response = Http::timeout(12)->withOptions(['allow_redirects' => false])
                ->acceptJson()->withToken($token)
                ->get($cloudUrl.'/api/sync/v1/events/pending', ['limit' => max(1, min(100, $limit))]);
            if (! $response->successful() || ! is_array($response->json('events'))) {
                throw new RuntimeException('Cloud synchronization queue could not be read.');
            }
            $events = $response->json('events');
            if (count($events) > max(1, min(100, $limit))) {
                throw new RuntimeException('Cloud synchronization queue exceeded the requested batch limit.');
            }

            foreach ($events as $event) {
                $counters['fetched']++;
                if (! $this->validEvent($event)) {
                    $counters['retried']++;
                    break;
                }

                try {
                    $applied = Http::timeout(12)->withOptions(['allow_redirects' => false])
                        ->acceptJson()->withToken($token)
                        ->post(rtrim($localUrl, '/').'/api/sync/v1/events', $event);
                    $receipt = $applied->json();
                    if (! $applied->successful() || ! is_array($receipt)
                        || ($receipt['event_uuid'] ?? null) !== $event['event_uuid']
                        || ($receipt['payload_hash'] ?? null) !== $event['payload_hash']
                        || ! in_array($receipt['receipt'] ?? null,
                            ['durably_received', 'duplicate', 'conflict_pending'], true)) {
                        $counters['retried']++;
                        break;
                    }
                    if (($receipt['applied'] ?? false) === true) {
                        $counters['applied']++;
                    }

                    // A conflict/deferred event is acknowledged only after its immutable inbox row is durable.
                    $ack = Http::timeout(12)->withOptions(['allow_redirects' => false])
                        ->acceptJson()->withToken($token)
                        ->post($cloudUrl.'/api/sync/v1/events/'.$event['event_uuid'].'/ack', [
                            'payload_hash' => $event['payload_hash'],
                        ]);
                    $ackBody = $ack->json();
                    if (! $ack->successful() || ! is_array($ackBody)
                        || ($ackBody['event_uuid'] ?? null) !== $event['event_uuid']
                        || ($ackBody['payload_hash'] ?? null) !== $event['payload_hash']
                        || ($ackBody['acknowledged'] ?? false) !== true) {
                        $counters['retried']++;
                        break;
                    }
                    $counters['acknowledged']++;
                } catch (ConnectionException) {
                    $counters['retried']++;
                    break;
                }
            }
        } finally {
            if (function_exists('sodium_memzero') && is_string($token)) {
                sodium_memzero($token);
            }
        }

        return $counters;
    }

    private function validEvent(mixed $event): bool
    {
        return is_array($event)
            && is_string($event['event_uuid'] ?? null)
            && is_string($event['payload_hash'] ?? null)
            && preg_match('/^[a-f0-9]{64}$/', $event['payload_hash']) === 1
            && ($event['authority_scope'] ?? null) === 'group_owner';
    }

    private function assertLoopbackUrl(string $url): void
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        abort_unless(is_array($parts) && in_array($host, ['localhost', '127.0.0.1', '::1'], true)
            && in_array($parts['scheme'] ?? null, ['http', 'https'], true)
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['query']) && ! isset($parts['fragment']),
            422, 'The local synchronization URL must be a loopback address without credentials or query parameters.');
    }
}
