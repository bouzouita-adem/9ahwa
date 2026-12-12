<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class SaasSubscriptionNotices
{
    private const EVENTS = [
        'subscription_created',
        'subscription_status_changed',
        'subscription_plan_changed',
        'subscription_terms_changed',
        'subscription_expired',
    ];

    private const STATUSES = [
        'trial', 'active', 'past_due', 'suspended', 'expired', 'cancelled',
    ];

    public function record(
        int $restaurantId,
        int $subscriptionId,
        string $requestId,
        string $eventType,
        ?string $fromStatus,
        string $toStatus,
    ): void {
        if (! in_array($eventType, self::EVENTS, true)
            || ! in_array($toStatus, self::STATUSES, true)
            || ($fromStatus !== null && ! in_array($fromStatus, self::STATUSES, true))
            || ! Str::isUuid($requestId)
            || ! DB::table('restaurant_subscriptions')->where('id', $subscriptionId)
                ->where('restaurant_id', $restaurantId)->exists()) {
            throw new InvalidArgumentException('Unsupported subscription notice data.');
        }

        DB::table('saas_subscription_notices')->insert([
            'restaurant_id' => $restaurantId,
            'subscription_id' => $subscriptionId,
            'request_id' => $requestId,
            'event_type' => $eventType,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'created_at' => now(),
        ]);
    }
}
