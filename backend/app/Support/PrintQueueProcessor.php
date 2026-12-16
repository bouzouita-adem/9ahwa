<?php

namespace App\Support;

use App\Contracts\PrinterAdapter;
use App\Support\Printing\PrintDeliveryUnknown;
use App\Support\Printing\PrinterConfigurationFailure;
use App\Support\Printing\PrinterOutputDisabled;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class PrintQueueProcessor
{
    /** @return array{printed:int,sent:int,failed:int,blocked:int,retried:int,delivery_unknown:int} */
    public function processPending(int $limit = 50): array
    {
        $result = ['printed' => 0, 'sent' => 0, 'failed' => 0, 'blocked' => 0, 'retried' => 0, 'delivery_unknown' => 0];
        $limit = max(1, min(500, $limit));
        $stalePhysicalIds = DB::table('print_jobs as job')
            ->join('restaurant_printers as printer', 'printer.id', '=', 'job.printer_id')
            ->where('job.status', 'printing')->where('job.processing_at', '<', now()->subMinutes(2))
            ->where('printer.adapter', '!=', 'simulated')->orderBy('job.id')->limit(500)->pluck('job.id');
        foreach ($stalePhysicalIds as $jobId) {
            $markedUnknown = DB::transaction(function () use ($jobId): bool {
                $job = DB::table('print_jobs')->where('id', $jobId)->where('status', 'printing')
                    ->where('processing_at', '<', now()->subMinutes(2))->lockForUpdate()->first();
                if (! $job) {
                    return false;
                }
                DB::table('print_jobs')->where('id', $jobId)->update([
                    'status' => 'delivery_unknown', 'processing_at' => null,
                    'last_error' => 'PRINT_DELIVERY_UNKNOWN', 'updated_at' => now(),
                ]);
                PrinterAudit::record((int) $job->restaurant_id,
                    $job->branch_id === null ? null : (int) $job->branch_id,
                    $job->actor_id === null ? null : (int) $job->actor_id,
                    $job->printer_id === null ? null : (int) $job->printer_id,
                    (int) $job->id, 'print_delivery_unknown', [
                        'adapter' => 'network', 'ticket_type' => $job->ticket_type,
                    ]);
                return true;
            });
            if ($markedUnknown) {
                $result['delivery_unknown']++;
            }
        }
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

                if (PrintQueue::isWaitingForTakeawayPayment($job)) {
                    DB::table('print_jobs')->where('id', $job->id)->update([
                        'status' => 'blocked', 'last_error' => PrintQueue::TAKEAWAY_PAYMENT_REQUIRED,
                        'next_attempt_at' => null, 'processing_at' => null, 'updated_at' => now(),
                    ]);
                    return ['blocked' => true];
                }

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
                    'actor_id' => $job->actor_id === null ? null : (int) $job->actor_id,
                    'operation_key' => $job->operation_key, 'attempt' => $attempt,
                    'max_attempts' => (int) $job->max_attempts];
            });

            if ($claimed === null) break;
            if (($claimed['blocked'] ?? false) === true) {
                $result['blocked']++;
                continue;
            }

            $physicalSubmissionAccepted = false;
            try {
                app(PrinterAdapter::class)->print($claimed['printer'], $claimed['payload'], $claimed['operation_key']);
                $wasSimulated = $claimed['printer']->adapter === 'simulated';
                $physicalSubmissionAccepted = ! $wasSimulated;
                DB::transaction(function () use ($claimed, $wasSimulated): void {
                    DB::table('print_jobs')->where('id', $claimed['id'])->where('status', 'printing')->update([
                        'status' => $wasSimulated ? 'printed' : 'sent',
                        'printed_at' => $wasSimulated ? now() : null,
                        'sent_at' => $wasSimulated ? null : now(), 'processing_at' => null,
                        'last_error' => null, 'updated_at' => now(),
                    ]);
                    PrinterAudit::record((int) $claimed['printer']->restaurant_id,
                        $claimed['printer']->branch_id === null ? null : (int) $claimed['printer']->branch_id,
                        $claimed['actor_id'], (int) $claimed['printer']->id, (int) $claimed['id'], 'print_sent', [
                            'adapter' => $claimed['printer']->adapter, 'ticket_type' => $claimed['payload']['ticket_type'],
                        ]);
                });
                $result[$wasSimulated ? 'printed' : 'sent']++;
            } catch (PrintDeliveryUnknown) {
                DB::transaction(function () use ($claimed): void {
                    DB::table('print_jobs')->where('id', $claimed['id'])->where('status', 'printing')->update([
                        'status' => 'delivery_unknown', 'processing_at' => null,
                        'next_attempt_at' => null, 'last_error' => 'PRINT_DELIVERY_UNKNOWN', 'updated_at' => now(),
                    ]);
                    PrinterAudit::record((int) $claimed['printer']->restaurant_id,
                        $claimed['printer']->branch_id === null ? null : (int) $claimed['printer']->branch_id,
                        $claimed['actor_id'], (int) $claimed['printer']->id, (int) $claimed['id'], 'print_delivery_unknown', [
                            'adapter' => $claimed['printer']->adapter, 'ticket_type' => $claimed['payload']['ticket_type'],
                        ]);
                });
                $result['delivery_unknown']++;
            } catch (PrinterOutputDisabled) {
                $this->markBlocked($claimed, 'PRINT_PHYSICAL_OUTPUT_DISABLED');
                $result['blocked']++;
            } catch (PrinterConfigurationFailure $exception) {
                $errorCode = in_array($exception->getMessage(), [
                    'PRINT_ADDRESS_NOT_ALLOWED', 'PRINT_ENCODING_UNSUPPORTED', 'PRINT_TICKET_INVALID',
                ], true) ? $exception->getMessage() : 'PRINT_CONFIGURATION_INVALID';
                $this->markBlocked($claimed, $errorCode);
                $result['blocked']++;
            } catch (Throwable) {
                if ($physicalSubmissionAccepted) {
                    try {
                        DB::transaction(function () use ($claimed): void {
                            DB::table('print_jobs')->where('id', $claimed['id'])->where('status', 'printing')->update([
                                'status' => 'delivery_unknown', 'processing_at' => null,
                                'next_attempt_at' => null, 'last_error' => 'PRINT_DELIVERY_UNKNOWN', 'updated_at' => now(),
                            ]);
                            PrinterAudit::record((int) $claimed['printer']->restaurant_id,
                                $claimed['printer']->branch_id === null ? null : (int) $claimed['printer']->branch_id,
                                $claimed['actor_id'], (int) $claimed['printer']->id, (int) $claimed['id'],
                                'print_delivery_unknown', [
                                    'adapter' => $claimed['printer']->adapter,
                                    'ticket_type' => $claimed['payload']['ticket_type'],
                                ]);
                        });
                    } catch (Throwable $stateFailure) {
                        Log::error('Printer handoff state could not be persisted after network submission.', [
                            'print_job_id' => (int) $claimed['id'], 'failure_class' => $stateFailure::class,
                        ]);
                    }
                    $result['delivery_unknown']++;
                    continue;
                }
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

    /** @param array<string, mixed> $job */
    private function markBlocked(array $job, string $errorCode): void
    {
        DB::transaction(function () use ($job, $errorCode): void {
            DB::table('print_jobs')->where('id', $job['id'])->where('status', 'printing')->update([
                'status' => 'blocked', 'processing_at' => null,
                'next_attempt_at' => null, 'last_error' => $errorCode, 'updated_at' => now(),
            ]);
            PrinterAudit::record((int) $job['printer']->restaurant_id,
                $job['printer']->branch_id === null ? null : (int) $job['printer']->branch_id,
                $job['actor_id'], (int) $job['printer']->id, (int) $job['id'], 'print_blocked', [
                    'adapter' => $job['printer']->adapter, 'error_code' => $errorCode,
                ]);
        });
    }
}
