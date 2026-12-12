<?php

namespace App\Console\Commands;

use App\Support\SaasLicenseRefresh;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('saas:licenses:refresh {--limit=50}')]
#[Description('Refresh signed, time-limited offline license grants for enrolled branches.')]
final class RefreshSaasLicensesCommand extends Command
{
    public function handle(SaasLicenseRefresh $refresh): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        $results = $refresh->run(is_int($limit) ? max(1, min(100, $limit)) : 50);
        $this->info('Offline license refresh: '.json_encode($results, JSON_THROW_ON_ERROR));

        return $results['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
