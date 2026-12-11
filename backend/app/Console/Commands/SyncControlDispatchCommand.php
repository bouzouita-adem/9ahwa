<?php

namespace App\Console\Commands;

use App\Support\Sync\SyncControlOutboxDispatcher;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

#[Signature('pack08:sync-control-dispatch {branch_uuid} {--limit=25}')]
#[Description('Retry encrypted Pack 08 key and device control events for an enrolled branch.')]
final class SyncControlDispatchCommand extends Command
{
    public function handle(SyncControlOutboxDispatcher $dispatcher): int
    {
        $branchUuid = (string) $this->argument('branch_uuid');
        if (! Str::isUuid($branchUuid)) {
            $this->error('A valid enrolled branch UUID is required.');

            return self::FAILURE;
        }

        try {
            $result = $dispatcher->dispatchBranch($branchUuid, (int) $this->option('limit'));
        } catch (Throwable) {
            $this->error('Sync control events could not be dispatched. Protected state remains available for retry.');

            return self::FAILURE;
        }

        $this->info("Sync controls: {$result['sent']} sent, {$result['acknowledged']} acknowledged, "
            ."{$result['retried']} scheduled for retry.");

        return self::SUCCESS;
    }
}
