<?php

namespace App\Support\Sync;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

final class SyncFinancialOutboxDispatcher
{
    /** @return array{sent:int,acknowledged:int,retried:int,blocked:int} */
    public function dispatchBranch(string $branchUuid, string $deviceToken, string $cloudUrl, int $limit = 50): array
    {
        abort_unless(config('pack08.installation_role') === 'branch', 404);
        $branch = DB::table('restaurant_branches')->where('sync_uuid', $branchUuid)->first();
        abort_unless($branch, 404);
        $device = DB::table('sync_devices')->where('branch_id', $branch->id)
            ->where('restaurant_id', $branch->restaurant_id)->where('status', 'active')
            ->where('token_hash', hash('sha256', $deviceToken))->first();
        abort_unless($device, 403);
        $this->assertSecureCloudUrl($cloudUrl);

        $result = ['sent' => 0, 'acknowledged' => 0, 'retried' => 0, 'blocked' => 0];
        $limit = max(1, min(100, $limit));
        for ($index = 0; $index < $limit; $index++) {
            $next = DB::table('sync_financial_outbox_events')->where('branch_id', $branch->id)
                ->where('status', '!=', 'acknowledged')->orderBy('branch_sequence')->first();
            if (! $next) {
                break;
            }
            if ($next->status === 'blocked') {
                $result['blocked']++;

                break;
            }
            if ($next->next_attempt_at !== null && now()->lt($next->next_attempt_at)) {
                break;
            }

            $claimed = DB::transaction(function () use ($next): bool {
                $locked = DB::table('sync_financial_outbox_events')->where('id', $next->id)
                    ->lockForUpdate()->first();
                if (! $locked || $locked->status === 'acknowledged' || $locked->status === 'blocked'
                    || ($locked->next_attempt_at !== null && now()->lt($locked->next_attempt_at))) {
                    return false;
                }
                DB::table('sync_financial_outbox_events')->where('id', $locked->id)->update([
                    'status' => 'processing', 'attempts' => DB::raw('attempts + 1'),
                    'next_attempt_at' => now()->addMinute(), 'updated_at' => now(),
                ]);

                return true;
            });
            if (! $claimed) {
                break;
            }

            $result['sent']++;
            $envelope = [
                'event_uuid' => $next->event_uuid,
                'idempotency_key' => $next->idempotency_key,
                'schema_version' => (int) $next->schema_version,
                'restaurant_uuid' => $next->restaurant_uuid,
                'branch_uuid' => $next->branch_uuid,
                'branch_sequence' => (int) $next->branch_sequence,
                'source_audit_event_id' => (int) $next->source_audit_event_id,
                'key_version' => (int) $next->key_version,
                'nonce' => $next->nonce,
                'payload_ciphertext' => $next->payload_ciphertext,
                'payload_hash' => $next->payload_hash,
            ];

            $blocked = false;
            try {
                $response = Http::timeout(10)->withOptions(['allow_redirects' => false])->acceptJson()
                    ->withToken($deviceToken)
                    ->post(rtrim($cloudUrl, '/').'/api/sync/v1/financial-events', $envelope);
                $body = $response->json();
                $validAck = $response->successful() && is_array($body)
                    && ($body['event_uuid'] ?? null) === $next->event_uuid
                    && ($body['payload_hash'] ?? null) === $next->payload_hash
                    && in_array($body['receipt'] ?? null, ['durably_received', 'duplicate'], true);
                if ($validAck) {
                    DB::table('sync_financial_outbox_events')->where('id', $next->id)->update([
                        'status' => 'acknowledged', 'acknowledged_at' => now(),
                        'next_attempt_at' => null, 'last_error_code' => null, 'updated_at' => now(),
                    ]);
                    $result['acknowledged']++;

                    continue;
                }
                $blocked = $response->clientError()
                    && ! in_array($response->status(), [408, 425, 429], true);
                $errorCode = $response->status() === 409 ? 'receipt_conflict'
                    : ($blocked ? 'remote_rejected' : 'remote_unavailable');
            } catch (ConnectionException) {
                $errorCode = 'connection_failed';
            } catch (Throwable) {
                $errorCode = 'dispatch_failed';
            }

            $attempts = (int) $next->attempts + 1;
            $retryAt = $blocked ? null : now()->addSeconds(min(3600, 15 * (2 ** min(8, max(0, $attempts - 1)))));
            DB::table('sync_financial_outbox_events')->where('id', $next->id)->where('status', 'processing')->update([
                'status' => $blocked ? 'blocked' : 'pending', 'next_attempt_at' => $retryAt,
                'last_error_code' => $errorCode, 'updated_at' => now(),
            ]);
            $result[$blocked ? 'blocked' : 'retried']++;
            if ($blocked || $retryAt !== null) {
                break;
            }
        }

        $this->reportWatermark($branch, $device, $deviceToken, $cloudUrl);

        return $result;
    }

    private function reportWatermark(object $branch, object $device, string $deviceToken, string $cloudUrl): void
    {
        $claim = DB::transaction(function () use ($branch): ?object {
            $sequence = DB::table('sync_financial_sequences')->where('branch_id', $branch->id)
                ->lockForUpdate()->first();
            if (! $sequence || ($sequence->watermark_next_attempt_at !== null
                && now()->lt($sequence->watermark_next_attempt_at))) {
                return null;
            }
            if ((int) $sequence->watermark_acknowledged_sequence === (int) $sequence->last_sequence
                && $sequence->watermark_acknowledged_at !== null
                && now()->diffInMinutes($sequence->watermark_acknowledged_at) < 10) {
                return null;
            }
            $reportUuid = $sequence->watermark_report_uuid ?: (string) \Illuminate\Support\Str::uuid();
            DB::table('sync_financial_sequences')->where('id', $sequence->id)->update([
                'watermark_report_uuid' => $reportUuid,
                'watermark_attempts' => DB::raw('watermark_attempts + 1'),
                'watermark_next_attempt_at' => now()->addMinute(), 'updated_at' => now(),
            ]);

            return (object) ['id' => $sequence->id, 'report_uuid' => $reportUuid,
                'last_sequence' => (int) $sequence->last_sequence];
        });
        if (! $claim) {
            return;
        }

        try {
            $response = Http::timeout(10)->withOptions(['allow_redirects' => false])->acceptJson()
                ->withToken($deviceToken)->post(rtrim($cloudUrl, '/').'/api/sync/v1/financial-watermarks', [
                    'report_uuid' => $claim->report_uuid, 'restaurant_uuid' => $branch->restaurant_sync_uuid
                        ?? DB::table('restaurants')->where('id', $branch->restaurant_id)->value('sync_uuid'),
                    'branch_uuid' => $branch->sync_uuid, 'last_sequence' => $claim->last_sequence,
                ]);
            $body = $response->json();
            $validAck = $response->successful() && is_array($body)
                && ($body['report_uuid'] ?? null) === $claim->report_uuid
                && ($body['branch_uuid'] ?? null) === $branch->sync_uuid
                && (int) ($body['last_sequence'] ?? -1) === $claim->last_sequence
                && in_array($body['receipt'] ?? null, ['durably_recorded', 'duplicate'], true);
            if ($validAck) {
                DB::table('sync_financial_sequences')->where('id', $claim->id)
                    ->where('watermark_report_uuid', $claim->report_uuid)->update([
                        'watermark_acknowledged_sequence' => $claim->last_sequence,
                        'watermark_attempts' => 0, 'watermark_next_attempt_at' => null,
                        'watermark_acknowledged_at' => now(), 'watermark_last_error_code' => null,
                        'updated_at' => now(),
                    ]);

                return;
            }
            $errorCode = $response->status() === 409 ? 'watermark_conflict' : 'watermark_rejected';
        } catch (ConnectionException) {
            $errorCode = 'watermark_unavailable';
        } catch (Throwable) {
            $errorCode = 'watermark_dispatch_failed';
        }

        $currentAttempts = (int) DB::table('sync_financial_sequences')->where('id', $claim->id)
            ->value('watermark_attempts');
        $retrySeconds = min(3600, 15 * (2 ** min(8, max(0, $currentAttempts - 1))));
        DB::table('sync_financial_sequences')->where('id', $claim->id)
            ->where('watermark_report_uuid', $claim->report_uuid)->update([
                'watermark_next_attempt_at' => now()->addSeconds($retrySeconds),
                'watermark_last_error_code' => $errorCode, 'updated_at' => now(),
            ]);
    }

    private function assertSecureCloudUrl(string $cloudUrl): void
    {
        $parts = parse_url($cloudUrl);
        if (! is_array($parts) || ! isset($parts['host']) || isset($parts['user'])
            || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            abort(422, 'Cloud sync URL is invalid.');
        }
        $host = strtolower((string) $parts['host']);
        $isLoopback = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        abort_unless(($parts['scheme'] ?? null) === 'https' || $isLoopback, 422,
            'Financial sync requires HTTPS outside loopback development.');
    }
}
