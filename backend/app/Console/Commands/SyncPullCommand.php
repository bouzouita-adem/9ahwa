<?php

namespace App\Console\Commands;

use App\Support\Sync\SyncPullDispatcher;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

#[Signature('pack08:sync-pull {branch_uuid} {--local-url=http://127.0.0.1:8000} {--limit=50}')]
#[Description('Fetch and durably apply authorized cloud events for one enrolled branch.')]
final class SyncPullCommand extends Command
{
    public function handle(SyncPullDispatcher $dispatcher): int
    {
        $branchUuid = (string) $this->argument('branch_uuid');
        if (! Str::isUuid($branchUuid)) {
            $this->error('Sync pull requires a valid enrolled branch UUID.');

            return self::FAILURE;
        }

        try {
            $result = $dispatcher->pullBranch($branchUuid, (string) $this->option('local-url'),
                (int) $this->option('limit'));
        } catch (Throwable) {
            $this->error('Cloud event pull could not complete. Protected events remain available for retry.');

            return self::FAILURE;
        }

        $this->info("Sync pull: {$result['fetched']} fetched, {$result['applied']} applied, "
            ."{$result['acknowledged']} acknowledged, {$result['retried']} scheduled for retry.");

        return self::SUCCESS;
    }
}
