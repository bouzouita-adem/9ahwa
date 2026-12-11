<?php

namespace App\Contracts;

use App\Support\Billing\VerifiedBillingWebhook;

interface BillingWebhookProvider
{
    public function providerId(): string;

    /**
     * Verify the provider signature and normalize the event.
     * Implementations must not log or persist the raw body or signature.
     */
    public function verifyAndNormalize(string $rawBody, ?string $signature): VerifiedBillingWebhook;
}
