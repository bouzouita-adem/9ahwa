<?php

namespace App\Support\Billing;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class BillingWebhookInbox
{
    /** @return array{receipt_id:int,duplicate:bool,status:string} */
    public function record(VerifiedBillingWebhook $event): array
    {
        $eventIdHash = hash('sha256', $event->providerId.'|'.$event->eventId);

        try {
            return DB::transaction(function () use ($event, $eventIdHash): array {
                $existing = DB::table('billing_webhook_receipts')
                    ->where('provider_id', $event->providerId)->where('provider_event_hash', $eventIdHash)
                    ->lockForUpdate()->first();
                if ($existing) {
                    return $this->duplicateResult($existing, $event);
                }

                $now = now();
                $id = (int) DB::table('billing_webhook_receipts')->insertGetId([
                    'provider_id' => $event->providerId, 'provider_event_hash' => $eventIdHash,
                    'event_type' => $event->eventType, 'payload_hash' => $event->payloadHash,
                    'status' => 'review_required', 'received_at' => $now,
                ]);

                return ['receipt_id' => $id, 'duplicate' => false, 'status' => 'review_required'];
            });
        } catch (QueryException $exception) {
            // The unique key is the final guard when two webhook deliveries race.
            $existing = DB::table('billing_webhook_receipts')
                ->where('provider_id', $event->providerId)->where('provider_event_hash', $eventIdHash)->first();
            if (! $existing) {
                throw $exception;
            }

            return $this->duplicateResult($existing, $event);
        }
    }

    /** @return array{receipt_id:int,duplicate:bool,status:string} */
    private function duplicateResult(object $existing, VerifiedBillingWebhook $event): array
    {
        if (! hash_equals((string) $existing->payload_hash, $event->payloadHash)
            || $existing->event_type !== $event->eventType) {
            throw new ConflictHttpException('A provider event identity was reused with different content.');
        }

        return ['receipt_id' => (int) $existing->id, 'duplicate' => true, 'status' => $existing->status];
    }
}
