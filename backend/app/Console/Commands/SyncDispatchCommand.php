<?php

namespace App\Console\Commands;

use App\Support\Sync\SyncOutboxDispatcher;
use App\Support\Sync\SyncControlOutboxDispatcher;
use App\Support\Sync\SyncFinancialOutboxDispatcher;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

#[Signature('pack08:sync-dispatch {branch_uuid} {--limit=50}')]
#[Description('Dispatch encrypted Pack 08 branch sync events.')]
class SyncDispatchCommand extends Command
{
    public function handle(
        SyncOutboxDispatcher $dispatcher,
        SyncControlOutboxDispatcher $controlDispatcher,
        SyncFinancialOutboxDispatcher $financialDispatcher,
    ): int
    {
        $branchUuid = (string) $this->argument('branch_uuid');
        if (! Str::isUuid($branchUuid)) {
            $this->error('Sync dispatcher configuration is incomplete; provide a branch UUID and secure process-scoped settings.');

            return self::FAILURE;
        }

        $branch = DB::table('restaurant_branches')->where('sync_uuid', $branchUuid)->first();
        if (! $branch) {
            $this->error('Sync dispatcher configuration is incomplete; provide a branch UUID and secure process-scoped settings.');

            return self::FAILURE;
        }

        $secret = DB::table('sync_installation_secrets')->where('branch_id', $branch->id)->first();
        if ($secret) {
            $unresolvedControls = DB::table('sync_control_outbox_events')->where('branch_id', $branch->id)
                ->where('installation_uuid', $secret->installation_uuid)
                ->where('status', '!=', 'acknowledged')->exists();
            if ($unresolvedControls) {
                try {
                    $controls = $controlDispatcher->dispatchBranch($branchUuid);
                } catch (Throwable) {
                    $this->error('Sync control events could not complete; protected data events were not dispatched.');

                    return self::FAILURE;
                }
                $unresolvedControls = DB::table('sync_control_outbox_events')->where('branch_id', $branch->id)
                    ->where('installation_uuid', $secret->installation_uuid)
                    ->where('status', '!=', 'acknowledged')->exists();
                if ($controls['retried'] > 0 || $unresolvedControls) {
                    $this->error("Sync controls: {$controls['sent']} sent, {$controls['acknowledged']} acknowledged, "
                        ."{$controls['retried']} scheduled for retry; data events were held.");

                    return self::FAILURE;
                }
                $deviceAfterControls = DB::table('sync_devices')->where('branch_id', $branch->id)
                    ->where('installation_uuid', $secret->installation_uuid)->first();
                if (! $deviceAfterControls || $deviceAfterControls->status !== 'active') {
                    $this->info("Sync controls: {$controls['sent']} sent, {$controls['acknowledged']} acknowledged, "
                        .'0 scheduled for retry. Installation revocation is complete.');

                    return self::SUCCESS;
                }
            }
            $device = DB::table('sync_devices')->where('branch_id', $branch->id)
                ->where('restaurant_id', $branch->restaurant_id)
                ->where('installation_uuid', $secret->installation_uuid)->where('status', 'active')->first();
            try {
                $token = Crypt::decryptString($secret->device_token_ciphertext);
            } catch (Throwable) {
                $token = '';
            }
            $cloudUrl = (string) $secret->cloud_url;
            if (! $device || $token === '' || ! hash_equals((string) $device->token_hash, hash('sha256', $token))) {
                $token = '';
                $this->error('Stored sync installation credentials could not be verified; dispatch was stopped.');

                return self::FAILURE;
            }
        } else {
            // Compatibility for installations provisioned before durable enrollment credentials existed.
            $token = (string) config('pack08.sync_device_token', '');
            $cloudUrl = (string) config('pack08.sync_cloud_url', '');
        }
        if ($token === '' || $cloudUrl === '') {
            $this->error('Sync dispatcher configuration is incomplete; provide a branch UUID and secure process-scoped settings.');

            return self::FAILURE;
        }

        try {
            $financial = $financialDispatcher->dispatchBranch(
                $branchUuid, $token, $cloudUrl, (int) $this->option('limit'));
            $result = $dispatcher->dispatchBranch($branchUuid, $token, $cloudUrl, (int) $this->option('limit'));
        } catch (Throwable) {
            $this->error('Sync dispatch could not complete. Check the branch configuration and retry later.');

            return self::FAILURE;
        } finally {
            if (function_exists('sodium_memzero') && is_string($token)) {
                sodium_memzero($token);
            }
        }

        $this->info("Financial sync: {$financial['sent']} sent, {$financial['acknowledged']} acknowledged, "
            ."{$financial['retried']} scheduled for retry, {$financial['blocked']} blocked.");
        $financialSequence = DB::table('sync_financial_sequences')->where('branch_id', $branch->id)->first();
        if ($financialSequence) {
            $this->info('Financial watermark: '.$financialSequence->watermark_acknowledged_sequence
                .'/'.$financialSequence->last_sequence.' acknowledged.'
                .($financialSequence->watermark_last_error_code ? ' Attention required.' : ''));
        }
        $this->info("Sync dispatch: {$result['sent']} sent, {$result['acknowledged']} acknowledged, {$result['retried']} scheduled for retry.");

        if ($financial['blocked'] > 0) {
            $this->error('A financial sync event is blocked; resolve its conflict before later financial events can be sent.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
