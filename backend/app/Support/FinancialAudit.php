<?php

namespace App\Support;

use App\Models\User;
use App\Support\Sync\SyncFinancialOutboxService;
use Illuminate\Support\Facades\DB;

final class FinancialAudit
{
    private const ALLOWED_DETAILS = [
        'cash_movement' => ['kind', 'category', 'source_drawer_id', 'target_drawer_id'],
        'cash_drawer_branch_assigned' => ['drawer_id', 'branch_id'],
        'staff_order_created' => ['table_id'],
        'payment_recorded' => ['method', 'table_id', 'visit_id', 'takeaway_order_id',
            'takeaway_pickup_number', 'cash_drawer_id'],
        'business_day_closed' => ['business_date', 'has_discrepancy'],
        'approval_pin_set' => ['user_id'],
        'employee_role_changed' => ['employee_id', 'from_role', 'to_role'],
        'employee_status_changed' => ['employee_id', 'is_active'],
        'approval_policy_changed' => ['from_threshold_millimes', 'to_threshold_millimes'],
        'closing_cutoff_changed' => ['from', 'to'],
        'manager_invitation_created' => ['invitation_id', 'manager_user_id', 'expires_at'],
        'manager_invitation_accepted' => ['manager_user_id'],
        'manager_activated' => ['manager_user_id'],
        'pack05_financial_activated' => ['restaurant_id'],
        'table_session_transferred' => ['source_table_id', 'destination_table_id', 'affected_orders',
            'affected_payments', 'affected_service_requests', 'outstanding_millimes'],
        'table_sessions_merged' => ['source_table_id', 'destination_table_id', 'affected_orders',
            'affected_payments', 'affected_service_requests', 'outstanding_millimes'],
    ];

    public static function record(
        int $restaurantId,
        User $actor,
        string $eventType,
        ?string $subjectType = null,
        ?int $subjectId = null,
        ?int $approverId = null,
        ?string $requestId = null,
        ?int $amountMillimes = null,
        array $details = [],
    ): void {
        $allowed = self::ALLOWED_DETAILS[$eventType] ?? [];
        $safeDetails = array_intersect_key($details, array_flip($allowed));
        $operationKey = $requestId === null
            ? null
            : hash('sha256', implode('|', [$restaurantId, $eventType, $subjectType ?? '', $requestId]));

        $occurredAt = now();
        $auditEventId = (int) DB::table('financial_audit_events')->insertGetId([
            'restaurant_id' => $restaurantId,
            'actor_id' => $actor->id,
            'approver_id' => $approverId,
            'event_type' => $eventType,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'request_id' => $requestId,
            'operation_key' => $operationKey,
            'amount_millimes' => $amountMillimes,
            'details' => json_encode($safeDetails, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'created_at' => $occurredAt,
        ]);

        if (in_array($eventType, ['payment_recorded', 'cash_movement'], true)) {
            app(SyncFinancialOutboxService::class)->record(
                $restaurantId,
                $actor,
                $eventType,
                $auditEventId,
                $subjectId,
                $approverId,
                $amountMillimes,
                $safeDetails,
                $occurredAt->toDateTimeString(),
            );
        }
    }
}
