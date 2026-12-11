<?php

namespace App\Console\Commands;

use App\Support\Sync\SyncOutboxDispatcher;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

#[Signature('pack08:sync-dispatch {branch_uuid} {--limit=50}')]
#[Description('Dispatch encrypted Pack 08 branch sync events.')]
class SyncDispatchCommand extends Command
{
    public function handle(SyncOutboxDispatcher $dispatcher): int
    {
        $token = (string) config('pack08.sync_device_token', '');
        $cloudUrl = (string) config('pack08.sync_cloud_url', '');
        $branchUuid = (string) $this->argument('branch_uuid');
        if ($token === '' || $cloudUrl === '' || ! Str::isUuid($branchUuid)) {
            $this->error('Sync dispatcher configuration is incomplete; provide a branch UUID and secure process-scoped settings.');

            return self::FAILURE;
        }

        try {
            $result = $dispatcher->dispatchBranch($branchUuid, $token, $cloudUrl, (int) $this->option('limit'));
        } catch (Throwable) {
            $this->error('Sync dispatch could not complete. Check the branch configuration and retry later.');

            return self::FAILURE;
        }

        $this->info("Sync dispatch: {$result['sent']} sent, {$result['acknowledged']} acknowledged, {$result['retried']} scheduled for retry.");

        return self::SUCCESS;
    }
}
