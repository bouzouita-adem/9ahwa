<?php

namespace App\Support;

use App\Contracts\PrinterAdapter;
use Illuminate\Support\Facades\DB;
use Throwable;

final class PrintQueueProcessor
{
    /** @return array{printed:int,failed:int,blocked:int,retried:int} */
    public function processPending(int $limit = 50): array
    {
        $result = ['printed' => 0, 'failed' => 0, 'blocked' => 0, 'retried' => 0];
        $limit = max(1, min(500, $limit));
        $result['failed'] += DB::table('print_jobs')->where('status', 'printing')->where('processing_at', '<', now()->subMinutes(2))
            ->whereColumn('attempt_count', '>=', 'max_attempts')
            ->update(['status' => 'failed', 'processing_at' => null, 'last_error' => 'PRINT_WORKER_TIMEOUT', 'updated_at' => now()]);
        DB::table('print_jobs')->where('status', 'printing')->where('processing_at', '<', now()->subMinutes(2))
            ->whereColumn('attempt_count', '<', 'max_attempts')
            ->update(['status' => 'queued', 'processing_at' => null, 'next_attempt_at' => now(),
                'last_error' => 'PRINT_WORKER_RECOVERED', 'updated_at' => now()]);

        for ($index = 0; $index < $limit; $index++) {
            $claimed = DB::transaction(function (): ?array {
                $job = DB::table('print_jobs')->where('status', 'queued')
                    ->where(function ($query): void {
                        $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now());
                    })->orderBy('id')->lockForUpdate()->first();
                if (!$job) return null;

                $printer = $job->printer_id === null ? null : DB::table('restaurant_printers')
                    ->where('restaurant_id', $job->restaurant_id)->where('id', $job->printer_id)->first();
                if (!$printer || !$printer->active) {
                    DB::table('print_jobs')->where('id', $job->id)->update([
                        'status' => 'blocked', 'last_error' => 'PRINTER_INACTIVE', 'processing_at' => null,
                        'updated_at' => now(),
                    ]);
                    return ['blocked' => true];
                }
                $branchInactive = $job->branch_id !== null && !DB::table('restaurant_branches')
                    ->where('restaurant_id', $job->restaurant_id)->where('id', $job->branch_id)->where('active', true)->exists();
                $scopeMismatch = $printer->station !== $job->station
                    || ($job->branch_id === null && $printer->branch_id !== null)
                    || ($job->branch_id !== null && $printer->branch_id !== null
                        && (int) $printer->branch_id !== (int) $job->branch_id);
                if ($branchInactive || $scopeMismatch) {
                    DB::table('print_jobs')->where('id', $job->id)->update([
                        'status' => 'blocked', 'last_error' => $branchInactive ? 'BRANCH_INACTIVE' : 'PRINTER_CONFIGURATION_MISMATCH',
                        'processing_at' => null, 'updated_at' => now(),
                    ]);
                    return ['blocked' => true];
                }

                $attempt = (int) $job->attempt_count + 1;
                DB::table('print_jobs')->where('id', $job->id)->update([
                    'status' => 'printing', 'attempt_count' => $attempt,
                    'processing_at' => now(), 'next_attempt_at' => null, 'updated_at' => now(),
                ]);
                return ['id' => (int) $job->id, 'printer' => $printer,
                    'payload' => json_decode($job->payload, true, 512, JSON_THROW_ON_ERROR),
                    'operation_key' => $job->operation_key, 'attempt' => $attempt,
                    'max_attempts' => (int) $job->max_attempts];
            });

            if ($claimed === null) break;
            if (($claimed['blocked'] ?? false) === true) {
                $result['blocked']++;
                continue;
            }

            try {
                app(PrinterAdapter::class)->print($claimed['printer'], $claimed['payload'], $claimed['operation_key']);
                DB::table('print_jobs')->where('id', $claimed['id'])->where('status', 'printing')->update([
                    'status' => 'printed', 'printed_at' => now(), 'processing_at' => null,
                    'last_error' => null, 'updated_at' => now(),
                ]);
                $result['printed']++;
            } catch (Throwable) {
                $failedPermanently = $claimed['attempt'] >= $claimed['max_attempts'];
                $backoff = min(300, 5 * (2 ** min(6, $claimed['attempt'] - 1)));
                DB::table('print_jobs')->where('id', $claimed['id'])->where('status', 'printing')->update([
                    'status' => $failedPermanently ? 'failed' : 'queued', 'processing_at' => null,
                    'next_attempt_at' => $failedPermanently ? null : now()->addSeconds($backoff),
                    'last_error' => 'PRINT_ADAPTER_FAILED', 'updated_at' => now(),
                ]);
                $result[$failedPermanently ? 'failed' : 'retried']++;
            }
        }

        return $result;
    }
}
