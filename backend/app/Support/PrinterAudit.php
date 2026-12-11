<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class PrinterAudit
{
    private const EVENTS = [
        'branch_created', 'branch_updated', 'printer_created', 'printer_updated', 'route_saved', 'route_deleted', 'print_retry_confirmed',
        'print_sent', 'print_delivery_unknown', 'print_blocked',
    ];

    /** @param array<string, bool|int|string|null> $details */
    public static function record(
        int $restaurantId,
        ?int $branchId,
        ?int $actorId,
        ?int $printerId,
        ?int $jobId,
        string $eventType,
        array $details = [],
    ): void {
        if (! in_array($eventType, self::EVENTS, true)) {
            throw new InvalidArgumentException('Printer audit event is not allowlisted.');
        }
        $allowedDetails = match ($eventType) {
            'branch_created' => ['active'],
            'branch_updated' => ['active'],
            'printer_created' => ['adapter', 'station'],
            'printer_updated' => ['active'],
            'route_saved' => ['scope_key', 'match_key', 'printer_id', 'station'],
            'route_deleted' => ['scope_key', 'match_key', 'printer_id', 'station'],
            'print_retry_confirmed' => ['from_status', 'printer_id', 'confirmed_not_printed'],
            'print_sent' => ['adapter', 'ticket_type'],
            'print_delivery_unknown' => ['adapter', 'ticket_type'],
            'print_blocked' => ['adapter', 'error_code'],
        };
        if (array_diff(array_keys($details), $allowedDetails) !== []) {
            throw new InvalidArgumentException('Printer audit details contain a non-allowlisted field.');
        }
        DB::table('printer_audit_events')->insert([
            'event_uuid' => (string) Str::uuid(), 'restaurant_id' => $restaurantId,
            'branch_id' => $branchId, 'actor_id' => $actorId, 'printer_id' => $printerId,
            'print_job_id' => $jobId, 'event_type' => $eventType,
            'details' => json_encode($details, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }
}
