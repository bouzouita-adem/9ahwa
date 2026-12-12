<?php

namespace App\Console\Commands;

use App\Support\SaasSubscriptionNotices;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

#[Signature('subscriptions:expire')]
#[Description('Expire ended trials and subscription periods after configured grace with an audit event.')]
final class ExpireSubscriptionsCommand extends Command
{
    public function handle(): int
    {
        $now = now();
        $ids = DB::table('restaurant_subscriptions')
            ->where(function ($query) use ($now): void {
                $query->where('status', 'trial')->whereNotNull('trial_ends_at')->where('trial_ends_at', '<', $now);
            })->orWhere(function ($query) use ($now): void {
                $query->whereIn('status', ['active', 'cancelled'])
                    ->whereNotNull('period_ends_at')->where('period_ends_at', '<', $now);
            })->orWhere(function ($query) use ($now): void {
                $query->where('status', 'past_due')->whereNotNull('period_ends_at')->where('period_ends_at', '<', $now);
            })->orderBy('id')->pluck('id');

        $expired = 0;
        foreach ($ids as $id) {
            DB::transaction(function () use ($id, &$expired): void {
                $subscription = DB::table('restaurant_subscriptions')->where('id', $id)->lockForUpdate()->first();
                if (! $subscription) {
                    return;
                }

                $endAt = $subscription->status === 'trial' ? $subscription->trial_ends_at
                    : (in_array($subscription->status, ['active', 'cancelled'], true) ? $subscription->period_ends_at
                        : ($subscription->status === 'past_due' && $subscription->period_ends_at
                            ? Carbon::parse($subscription->period_ends_at)
                                ->addDays(max(0, min(90, (int) config('saas.lifecycle.grace_days', 0))))
                            : null));
                if (! $endAt || Carbon::parse($endAt)->greaterThanOrEqualTo(now())) {
                    return;
                }

                $before = [
                    'id' => (int) $subscription->id,
                    'restaurant_id' => (int) $subscription->restaurant_id,
                    'plan_id' => $subscription->plan_id === null ? null : (int) $subscription->plan_id,
                    'status' => $subscription->status,
                    'trial_ends_at' => $subscription->trial_ends_at,
                    'period_ends_at' => $subscription->period_ends_at,
                ];
                DB::table('restaurant_subscriptions')->where('id', $id)->update([
                    'status' => 'expired', 'updated_at' => now(),
                ]);
                $after = $before;
                $after['status'] = 'expired';
                $requestId = (string) Str::uuid();
                DB::table('saas_admin_events')->insert([
                    'actor_id' => null,
                    'restaurant_id' => (int) $subscription->restaurant_id,
                    'target_type' => 'subscription',
                    'target_id' => (int) $subscription->id,
                    'event_type' => 'subscription_expired',
                    'request_id' => $requestId,
                    'payload_hash' => hash('sha256', 'subscription-expired|'.$subscription->id.'|'.$endAt),
                    'before_state' => json_encode($before, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'after_state' => json_encode($after, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'created_at' => now(),
                ]);
                app(SaasSubscriptionNotices::class)->record(
                    (int) $subscription->restaurant_id,
                    (int) $subscription->id,
                    $requestId,
                    'subscription_expired',
                    (string) $subscription->status,
                    'expired',
                );
                $expired++;
            });
        }

        $this->info("Subscriptions expired: {$expired}");

        return self::SUCCESS;
    }
}
