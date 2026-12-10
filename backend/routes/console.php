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

Artisan::command('subscriptions:expire', function () {
    $now = now();
    $ids = DB::table('restaurant_subscriptions')
        ->where(function ($query) use ($now): void {
            $query->where('status', 'trial')->whereNotNull('trial_ends_at')->where('trial_ends_at', '<', $now);
        })->orWhere(function ($query) use ($now): void {
            $query->whereIn('status', ['active', 'cancelled'])->whereNotNull('period_ends_at')->where('period_ends_at', '<', $now);
        })->orderBy('id')->pluck('id');

    $expired = 0;
    foreach ($ids as $id) {
        DB::transaction(function () use ($id, &$expired): void {
            $subscription = DB::table('restaurant_subscriptions')->where('id', $id)->lockForUpdate()->first();
            if (!$subscription) return;
            $endAt = $subscription->status === 'trial' ? $subscription->trial_ends_at
                : (in_array($subscription->status, ['active', 'cancelled'], true) ? $subscription->period_ends_at : null);
            if (!$endAt || \Illuminate\Support\Carbon::parse($endAt)->greaterThanOrEqualTo(now())) return;

            $before = [
                'id' => (int) $subscription->id, 'restaurant_id' => (int) $subscription->restaurant_id,
                'plan_id' => $subscription->plan_id === null ? null : (int) $subscription->plan_id,
                'status' => $subscription->status, 'trial_ends_at' => $subscription->trial_ends_at,
                'period_ends_at' => $subscription->period_ends_at,
            ];
            DB::table('restaurant_subscriptions')->where('id', $id)->update([
                'status' => 'expired', 'updated_at' => now(),
            ]);
            $after = $before;
            $after['status'] = 'expired';
            DB::table('saas_admin_events')->insert([
                'actor_id' => null, 'restaurant_id' => (int) $subscription->restaurant_id,
                'target_type' => 'subscription', 'target_id' => (int) $subscription->id,
                'event_type' => 'subscription_expired', 'request_id' => (string) Str::uuid(),
                'payload_hash' => hash('sha256', 'subscription-expired|'.$subscription->id.'|'.$endAt),
                'before_state' => json_encode($before, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'after_state' => json_encode($after, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
            ]);
            $expired++;
        });
    }
    $this->info("Subscriptions expired: {$expired}");
    return self::SUCCESS;
})->purpose('Expire ended trial and active subscription periods with an audit event');

Artisan::command('printing:process-queue', function () {
    if (!Schema::hasTable('print_jobs')) {
        $this->info('Printer queue is not installed.');
        return self::SUCCESS;
    }

    $counts = app(PrintQueueProcessor::class)->processPending(100);
    $this->info('Printer queue run: '.json_encode($counts, JSON_THROW_ON_ERROR));
    return self::SUCCESS;
})->purpose('Process due simulated printer jobs and recover delayed retries');

app(Schedule::class)->command('subscriptions:expire')->dailyAt('00:10');
app(Schedule::class)->command('printing:process-queue')->everyMinute();
