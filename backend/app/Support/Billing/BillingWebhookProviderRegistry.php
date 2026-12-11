<?php

namespace App\Support\Billing;

use App\Contracts\BillingWebhookProvider;
use InvalidArgumentException;

final class BillingWebhookProviderRegistry
{
    /** @var array<string, BillingWebhookProvider> */
    private array $providers = [];

    /** @param array<int, BillingWebhookProvider> $providers */
    public function __construct(array $providers = [])
    {
        foreach ($providers as $provider) {
            $providerId = $provider->providerId();
            if (preg_match('/^[a-z0-9][a-z0-9_-]{0,39}$/', $providerId) !== 1
                || isset($this->providers[$providerId])) {
                throw new InvalidArgumentException('Billing webhook provider registration is invalid.');
            }
            $this->providers[$providerId] = $provider;
        }
    }

    public function find(string $providerId): ?BillingWebhookProvider
    {
        return $this->providers[$providerId] ?? null;
    }
}
