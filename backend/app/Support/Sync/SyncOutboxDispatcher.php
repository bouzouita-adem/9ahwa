<?php

namespace App\Support\Sync;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

class SyncOutboxDispatcher
{
    /**
     * Dispatch due encrypted events for one explicitly selected branch.
     * The device secret is supplied by process environment/OS credential store;
     * this class never persists or logs it.
     *
     * @return array{sent:int,acknowledged:int,retried:int}
     */
    public function dispatchBranch(string $branchUuid, string $deviceToken, string $cloudUrl, int $limit = 50): array
    {
        $branch = DB::table('restaurant_branches')->where('sync_uuid', $branchUuid)->first();
        abort_unless($branch, 404);
        $device = DB::table('sync_devices')->where('branch_id', $branch->id)
            ->where('restaurant_id', $branch->restaurant_id)->where('status', 'active')
            ->where('token_hash', hash('sha256', $deviceToken))->first();
        abort_unless($device, 403);
        $this->assertSecureCloudUrl($cloudUrl);

        $counters = ['sent' => 0, 'acknowledged' => 0, 'retried' => 0];
        $events = DB::table('sync_outbox_events')->where('branch_id', $branch->id)
            ->where('authority_scope', 'branch')
            ->where(function ($query): void {
                $query->where('status', 'pending')->orWhere(function ($processing): void {
                    $processing->where('status', 'processing')->where('next_attempt_at', '<=', now());
                });
            })->where(function ($query): void {
                $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now());
            })->orderBy('id')->limit(max(1, min(100, $limit)))->get();

        foreach ($events as $event) {
            $claimed = DB::transaction(function () use ($event): bool {
                $locked = DB::table('sync_outbox_events')->where('id', $event->id)->lockForUpdate()->first();
                if (! $locked || $locked->status === 'acknowledged'
                    || ($locked->next_attempt_at !== null && now()->lt($locked->next_attempt_at))) {
                    return false;
                }
                DB::table('sync_outbox_events')->where('id', $event->id)->update([
                    'status' => 'processing', 'attempts' => DB::raw('attempts + 1'),
                    'next_attempt_at' => now()->addMinute(), 'updated_at' => now(),
                ]);

                return true;
            });
            if (! $claimed) {
                continue;
            }

            $counters['sent']++;
            $envelope = [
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
                'authority_scope' => $event->authority_scope ?? 'branch',
            ];

            $blockEvent = false;
            try {
                $response = Http::timeout(10)->withOptions(['allow_redirects' => false])->acceptJson()->withToken($deviceToken)
                    ->post(rtrim($cloudUrl, '/').'/api/sync/v1/events', $envelope);
                $body = $response->json();
                $validAck = $response->successful()
                    && is_array($body)
                    && ($body['event_uuid'] ?? null) === $event->event_uuid
                    && ($body['payload_hash'] ?? null) === $event->payload_hash
                    && in_array($body['receipt'] ?? null, ['durably_received', 'duplicate', 'conflict_pending'], true);
                if ($validAck) {
                    if (($body['receipt'] ?? null) === 'conflict_pending') {
                        DB::table('sync_outbox_events')->where('id', $event->id)->update([
                            'status' => 'blocked', 'next_attempt_at' => null,
                            'last_error_code' => 'remote_conflict', 'updated_at' => now(),
                        ]);
                        $counters['retried']++;

                        continue;
                    }
                    DB::table('sync_outbox_events')->where('id', $event->id)->update([
                        'status' => 'acknowledged', 'acknowledged_at' => now(),
                        'next_attempt_at' => null, 'last_error_code' => null, 'updated_at' => now(),
                    ]);
                    $counters['acknowledged']++;

                    continue;
                }
                $errorCode = $response->status() === 409 ? 'remote_conflict' : 'remote_rejected';
                $status = $response->status();
                $blockEvent = ($status >= 300 && $status < 400)
                    || ($response->clientError() && ! in_array($status, [408, 425, 429], true));
            } catch (ConnectionException) {
                $errorCode = 'connection_failed';
            } catch (Throwable) {
                $errorCode = 'dispatch_failed';
            }

            $attempts = (int) $event->attempts + 1;
            $backoffSeconds = min(3600, 15 * (2 ** min(8, max(0, $attempts - 1))));
            DB::table('sync_outbox_events')->where('id', $event->id)->where('status', 'processing')->update([
                'status' => $blockEvent ? 'blocked' : 'pending',
                'next_attempt_at' => $blockEvent ? null : now()->addSeconds($backoffSeconds),
                'last_error_code' => $errorCode, 'updated_at' => now(),
            ]);
            $counters['retried']++;
        }

        return $counters;
    }

    private function assertSecureCloudUrl(string $cloudUrl): void
    {
        $parts = parse_url($cloudUrl);
        if (! is_array($parts) || ! isset($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            abort(422, 'Cloud sync URL is invalid.');
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        $isLoopback = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        if (($parts['scheme'] ?? null) !== 'https' && ! $isLoopback) {
            abort(422, 'Cloud sync requires HTTPS outside loopback development.');
        }
    }
}
