<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Schema;
use App\Support\PrintQueueProcessor;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('closures:verify-hashes', function () {
    $checked = 0;
    $invalidIds = [];

    \Illuminate\Support\Facades\DB::table('business_day_closures')
        ->orderBy('id')->chunkById(200, function ($closures) use (&$checked, &$invalidIds) {
            foreach ($closures as $closure) {
                $checked++;
                $expected = hash('sha256', $closure->snapshot.'|'.$closure->counts);
                if (!hash_equals($closure->snapshot_sha256, $expected)) {
                    $invalidIds[] = (int) $closure->id;
                }
            }
        });

    $this->line("Closures checked: {$checked}");
    $this->line('Valid: '.($checked - count($invalidIds)));
    $this->line('Invalid: '.count($invalidIds));
    if ($invalidIds !== []) {
        $this->error('Invalid closure IDs: '.implode(', ', $invalidIds));
        return self::FAILURE;
    }

    $this->info('All closure snapshot hashes are valid.');
    return self::SUCCESS;
})->purpose('Verify business-day closure snapshot hashes without modifying records');

Artisan::command('printing:process-queue', function () {
    if (!Schema::hasTable('print_jobs')) {
        $this->info('Printer queue is not installed.');
        return self::SUCCESS;
    }

    $counts = app(PrintQueueProcessor::class)->processPending(100);
    $this->info('Printer queue run: '.json_encode($counts, JSON_THROW_ON_ERROR));
    return self::SUCCESS;
})->purpose('Process due simulated printer jobs and recover delayed retries');

if (config('edition.mode') === 'v3') {
    app(Schedule::class)->command('subscriptions:expire')->dailyAt('00:10');
}
app(Schedule::class)->command('printing:process-queue')->everyMinute();
