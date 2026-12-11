<?php

namespace App\Support\Billing;

use InvalidArgumentException;

final readonly class VerifiedBillingWebhook
{
    private const EVENT_TYPES = [
        'subscription.created',
        'subscription.updated',
        'subscription.cancelled',
        'invoice.paid',
        'invoice.payment_failed',
    ];

    private function __construct(
        public string $providerId,
        public string $eventId,
        public string $eventType,
        public string $payloadHash,
    ) {
    }

    /**
     * Call only after the provider adapter has verified the signature.
     */
    public static function fromVerifiedProvider(
        string $providerId,
        string $eventId,
        string $eventType,
        string $rawBody,
    ): self {
        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,39}$/', $providerId) !== 1
            || $eventId === '' || strlen($eventId) > 255
            || ! in_array($eventType, self::EVENT_TYPES, true)
            || strlen($rawBody) > 65536) {
            throw new InvalidArgumentException('Verified billing webhook fields are invalid.');
        }

        return new self($providerId, $eventId, $eventType, hash('sha256', $rawBody));
    }
}
