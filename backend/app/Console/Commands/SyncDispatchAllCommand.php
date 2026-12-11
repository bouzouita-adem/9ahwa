<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

#[Signature('pack08:sync-dispatch-all {--limit=50}')]
#[Description('Retry pending Pack 08 synchronization for active enrolled branches.')]
final class SyncDispatchAllCommand extends Command
{
    public function handle(): int
    {
        if (config('pack08.installation_role') !== 'branch') {
            $this->error('Automatic branch synchronization is disabled for this installation role.');

            return self::FAILURE;
        }

        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        $limit = is_int($limit) ? max(1, min(100, $limit)) : 50;
        $branches = DB::table('sync_installation_secrets as secret')
            ->join('restaurant_branches as branch', 'branch.id', '=', 'secret.branch_id')
            ->join('sync_devices as device', function ($join): void {
                $join->on('device.branch_id', '=', 'secret.branch_id')
                    ->on('device.installation_uuid', '=', 'secret.installation_uuid')
                    ->on('device.restaurant_id', '=', 'branch.restaurant_id');
            })
            ->where('branch.active', true)->where('device.status', 'active')
            ->orderBy('branch.id')->distinct()
            ->get(['branch.sync_uuid']);

        $dispatched = 0;
        $failed = 0;
        foreach ($branches as $branch) {
            if (! is_string($branch->sync_uuid) || $branch->sync_uuid === '') {
                $failed++;
                continue;
            }

            try {
                $exitCode = Artisan::call('pack08:sync-dispatch', [
                    'branch_uuid' => $branch->sync_uuid,
                    '--limit' => $limit,
                ]);
            } catch (\Throwable) {
                $exitCode = self::FAILURE;
            }

            $exitCode === self::SUCCESS ? $dispatched++ : $failed++;
        }

        $this->info("Synchronization retry completed for {$dispatched} branch installations; {$failed} reported an error.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
