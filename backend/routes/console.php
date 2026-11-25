<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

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
