<?php

namespace App\Support\Sync;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class SyncFinancialOutboxService
{
    public function __construct(private readonly BranchSyncCipher $cipher) {}

    /**
     * Append a safe, encrypted financial event to the branch outbox. This is called
     * inside the source payment/movement transaction, so any failure rolls it back.
     *
     * @param array<string, mixed> $details Event-specific allowlisted audit details.
     */
    public function record(
        int $restaurantId,
        User $actor,
        string $eventType,
        int $auditEventId,
        ?int $subjectId,
        ?int $approverId,
        ?int $amountMillimes,
        array $details,
        string $occurredAt,
    ): void {
        if (! in_array($eventType, ['payment_recorded', 'cash_movement'], true)
            || config('pack08.installation_role') !== 'branch') {
            return;
        }

        $hasEnrollment = DB::table('sync_installation_secrets as secret')
            ->join('restaurant_branches as branch', 'branch.id', '=', 'secret.branch_id')
            ->where('branch.restaurant_id', $restaurantId)->exists();
        if (! $hasEnrollment) {
            return;
        }
        if (DB::transactionLevel() < 1) {
            throw new RuntimeException('Financial synchronization requires the source transaction.');
        }

        abort_unless(is_int($amountMillimes) && $amountMillimes > 0, 409,
            'Financial event amount cannot be verified for synchronization.');
        [$branchId, $payload] = $eventType === 'payment_recorded'
            ? $this->paymentPayload($restaurantId, $actor, $subjectId, $approverId, $amountMillimes, $details, $occurredAt)
            : $this->movementPayload($restaurantId, $actor, $subjectId, $approverId, $amountMillimes, $details, $occurredAt);

        $branch = DB::table('restaurant_branches')->where('id', $branchId)
            ->where('restaurant_id', $restaurantId)->where('active', true)->lockForUpdate()->first();
        abort_unless($branch && Str::isUuid((string) $branch->sync_uuid), 409,
            'Financial event branch identity is unavailable.');
        $restaurant = DB::table('restaurants')->where('id', $restaurantId)->where('active', true)->first();
        abort_unless($restaurant && Str::isUuid((string) $restaurant->sync_uuid), 409,
            'Financial event restaurant identity is unavailable.');

        $secret = DB::table('sync_installation_secrets')->where('branch_id', $branchId)->first();
        $device = $secret ? DB::table('sync_devices')->where('restaurant_id', $restaurantId)
            ->where('branch_id', $branchId)->where('installation_uuid', $secret->installation_uuid)
            ->where('status', 'active')->first() : null;
        abort_unless($secret && $device, 409, 'Financial sync installation is not active.');

        DB::table('sync_financial_sequences')->insertOrIgnore([
            'restaurant_id' => $restaurantId, 'branch_id' => $branchId, 'last_sequence' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $sequence = DB::table('sync_financial_sequences')->where('restaurant_id', $restaurantId)
            ->where('branch_id', $branchId)->lockForUpdate()->first();
        if (! $sequence) {
            throw new RuntimeException('Financial sync sequence could not be allocated.');
        }
        $branchSequence = (int) $sequence->last_sequence + 1;
        $eventUuid = (string) Str::uuid();
        $idempotencyKey = (string) Str::uuid();
        $watermarkReportUuid = (string) Str::uuid();
        $payload = [
            'event_uuid' => $eventUuid,
            'idempotency_key' => $idempotencyKey,
            'financial_type' => $eventType,
            'source_audit_event_id' => $auditEventId,
            'branch_sequence' => $branchSequence,
        ] + $payload;
        $encrypted = $this->cipher->encrypt($restaurantId, $branchId, (int) $actor->id, $payload);

        DB::table('sync_financial_sequences')->where('id', $sequence->id)->update([
            'last_sequence' => $branchSequence, 'watermark_report_uuid' => $watermarkReportUuid,
            'watermark_next_attempt_at' => null, 'watermark_last_error_code' => null,
            'updated_at' => now(),
        ]);
        DB::table('sync_financial_outbox_events')->insert([
            'event_uuid' => $eventUuid, 'idempotency_key' => $idempotencyKey,
            'restaurant_id' => $restaurantId, 'branch_id' => $branchId,
            'restaurant_uuid' => $restaurant->sync_uuid, 'branch_uuid' => $branch->sync_uuid,
            'source_audit_event_id' => $auditEventId, 'branch_sequence' => $branchSequence,
            'actor_id' => $actor->id, 'schema_version' => 1,
            'key_version' => $encrypted['key_version'], 'nonce' => $encrypted['nonce'],
            'payload_ciphertext' => $encrypted['ciphertext'], 'payload_hash' => $encrypted['payload_hash'],
            'status' => 'pending', 'attempts' => 0, 'next_attempt_at' => null,
            'acknowledged_at' => null, 'last_error_code' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private function paymentPayload(
        int $restaurantId,
        User $actor,
        ?int $paymentId,
        ?int $approverId,
        int $amountMillimes,
        array $details,
        string $occurredAt,
    ): array {
        $payment = $paymentId ? DB::table('table_payments')->where('restaurant_id', $restaurantId)
            ->where('id', $paymentId)->first() : null;
        abort_unless($payment, 409, 'Financial payment record cannot be verified for synchronization.');

        $tableBranchId = null;
        if ($payment->table_id !== null) {
            $table = DB::table('dining_tables')->where('restaurant_id', $restaurantId)
                ->where('id', $payment->table_id)->first();
            abort_unless($table && $table->branch_id !== null, 409,
                'Financial payment has no explicit branch assignment.');
            $tableBranchId = (int) $table->branch_id;
        }
        $takeawayBranchId = null;
        if ($payment->takeaway_order_id !== null) {
            $order = DB::table('takeaway_orders')->where('restaurant_id', $restaurantId)
                ->where('id', $payment->takeaway_order_id)->first();
            abort_unless($order && $order->branch_id !== null, 409,
                'Financial payment has no explicit branch assignment.');
            $takeawayBranchId = (int) $order->branch_id;
        }
        abort_unless(($tableBranchId === null) !== ($takeawayBranchId === null), 409,
            'Financial payment branch attribution is ambiguous.');
        $branchId = $tableBranchId ?? $takeawayBranchId;

        $drawerId = $payment->cash_drawer_id === null ? null : (int) $payment->cash_drawer_id;
        if ($payment->method === 'cash') {
            $drawer = $drawerId ? DB::table('cash_drawers')->where('restaurant_id', $restaurantId)
                ->where('id', $drawerId)->first() : null;
            abort_unless($drawer && ($drawer->branch_id === null || (int) $drawer->branch_id === $branchId), 409,
                'Cash payment drawer is assigned to a different source branch.');
        } else {
            abort_unless($drawerId === null, 409, 'Non-cash payment has an invalid drawer reference.');
        }
        abort_unless((int) $payment->amount_millimes === $amountMillimes
            && $payment->method === ($details['method'] ?? null)
            && (int) $payment->recorded_by === (int) $actor->id, 409,
            'Financial payment audit does not match its source record.');

        return [$branchId, [
            'source_subject_id' => (int) $payment->id,
            'source_actor_id' => (int) $payment->recorded_by,
            'source_approver_id' => $approverId,
            'amount_millimes' => $amountMillimes,
            'currency' => 'TND',
            'payment_method' => (string) $payment->method,
            'movement_kind' => null, 'category' => null,
            'source_drawer_id' => $drawerId, 'target_drawer_id' => null,
            'occurred_at' => $occurredAt,
        ]];
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private function movementPayload(
        int $restaurantId,
        User $actor,
        ?int $movementId,
        ?int $approverId,
        int $amountMillimes,
        array $details,
        string $occurredAt,
    ): array {
        $movement = $movementId ? DB::table('cash_movements')->where('restaurant_id', $restaurantId)
            ->where('id', $movementId)->first() : null;
        abort_unless($movement, 409, 'Cash movement cannot be verified for synchronization.');
        $requiredDrawers = match ($movement->kind) {
            'deposit' => [(int) ($movement->target_drawer_id ?? 0)],
            'expense', 'withdrawal' => [(int) ($movement->source_drawer_id ?? 0)],
            'transfer' => [(int) ($movement->source_drawer_id ?? 0), (int) ($movement->target_drawer_id ?? 0)],
            default => [],
        };
        abort_unless($requiredDrawers !== [] && ! in_array(0, $requiredDrawers, true), 409,
            'Cash movement drawer attribution is invalid.');
        $drawers = DB::table('cash_drawers')->where('restaurant_id', $restaurantId)
            ->whereIn('id', $requiredDrawers)->get(['id', 'branch_id']);
        $branchIds = $drawers->pluck('branch_id')->filter()->map(static fn ($id): int => (int) $id)->unique();
        abort_unless($drawers->count() === count($requiredDrawers)
            && $drawers->every(static fn (object $drawer): bool => $drawer->branch_id !== null)
            && $branchIds->count() === 1, 409,
            'Cash movement drawers do not have one explicit branch assignment.');
        abort_unless((int) $movement->amount_millimes === $amountMillimes
            && $movement->kind === ($details['kind'] ?? null)
            && (int) $movement->recorded_by === (int) $actor->id, 409,
            'Cash movement audit does not match its source record.');

        return [$branchIds->first(), [
            'source_subject_id' => (int) $movement->id,
            'source_actor_id' => (int) $movement->recorded_by,
            'source_approver_id' => $movement->approved_by === null ? $approverId : (int) $movement->approved_by,
            'amount_millimes' => $amountMillimes,
            'currency' => 'TND',
            'payment_method' => null,
            'movement_kind' => (string) $movement->kind,
            'category' => $movement->category,
            'source_drawer_id' => $movement->source_drawer_id === null ? null : (int) $movement->source_drawer_id,
            'target_drawer_id' => $movement->target_drawer_id === null ? null : (int) $movement->target_drawer_id,
            'occurred_at' => $occurredAt,
        ]];
    }
}
