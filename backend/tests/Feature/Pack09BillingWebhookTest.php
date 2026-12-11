<?php

namespace Tests\Feature;

use App\Contracts\BillingWebhookProvider;
use App\Support\Billing\BillingWebhookProviderRegistry;
use App\Support\Billing\VerifiedBillingWebhook;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class Pack09BillingWebhookTest extends TestCase
{
    private const SIGNING_KEY = 'synthetic-test-only-key-not-for-deployment';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null,
            'cache.default' => 'array',
        ]);
        DB::purge('sqlite');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->artisan('migrate', ['--database' => 'sqlite'])->assertSuccessful();
        $this->app->instance(BillingWebhookProviderRegistry::class,
            new BillingWebhookProviderRegistry([new SyntheticBillingWebhookProvider(self::SIGNING_KEY)]));
    }

    public function test_invalid_signature_is_rejected_without_persisting_a_receipt(): void
    {
        $body = $this->body('event-invalid', 'invoice.paid', 'private-provider-payload-marker');
        $this->send($body, 'invalid-signature')->assertUnauthorized();

        $this->assertDatabaseCount('billing_webhook_receipts', 0);
    }

    public function test_verified_event_is_metadata_only_and_duplicate_delivery_is_idempotent(): void
    {
        $body = $this->body('event-once', 'invoice.paid', 'synthetic-payload-private-marker');
        $signature = hash_hmac('sha256', $body, self::SIGNING_KEY);

        $first = $this->send($body, $signature)->assertAccepted()->assertJsonPath('duplicate', false);
        $second = $this->send($body, $signature)->assertAccepted()->assertJsonPath('duplicate', true);

        $this->assertSame($first->json('receipt_id'), $second->json('receipt_id'));
        $this->assertDatabaseCount('billing_webhook_receipts', 1);
        $receipt = DB::table('billing_webhook_receipts')->firstOrFail();
        $this->assertSame('review_required', $receipt->status);
        $this->assertSame(hash('sha256', $body), $receipt->payload_hash);
        $this->assertFalse(Schema::hasColumn('billing_webhook_receipts', 'payload'));
        $this->assertStringNotContainsString('synthetic-payload-private-marker', json_encode($receipt, JSON_THROW_ON_ERROR));
        $this->assertSame(0, DB::table('restaurant_subscriptions')->count());
    }

    public function test_reusing_provider_event_identity_with_different_content_conflicts(): void
    {
        $firstBody = $this->body('event-reused', 'invoice.paid', 'first');
        $secondBody = $this->body('event-reused', 'invoice.paid', 'different');

        $this->send($firstBody, hash_hmac('sha256', $firstBody, self::SIGNING_KEY))->assertAccepted();
        $this->send($secondBody, hash_hmac('sha256', $secondBody, self::SIGNING_KEY))->assertConflict();

        $this->assertDatabaseCount('billing_webhook_receipts', 1);
    }

    public function test_unregistered_provider_is_not_accepted(): void
    {
        $body = $this->body('event-unknown', 'invoice.paid', 'synthetic');
        $this->call('POST', '/api/billing/webhooks/unconfigured', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], $body)->assertNotFound();

        $this->assertDatabaseCount('billing_webhook_receipts', 0);
    }

    public function test_signed_but_unsupported_event_is_rejected_without_receipt(): void
    {
        $body = $this->body('event-unsupported', 'customer.created', 'synthetic');

        $this->send($body, hash_hmac('sha256', $body, self::SIGNING_KEY))
            ->assertBadRequest()->assertDontSee('synthetic');

        $this->assertDatabaseCount('billing_webhook_receipts', 0);
    }

    public function test_oversized_payload_is_rejected_before_provider_processing(): void
    {
        $this->call('POST', '/api/billing/webhooks/synthetic', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_BILLING_SIGNATURE' => 'unused',
        ], str_repeat('x', 65537))->assertStatus(413);

        $this->assertDatabaseCount('billing_webhook_receipts', 0);
    }

    private function body(string $eventId, string $eventType, string $marker): string
    {
        return json_encode([
            'id' => $eventId,
            'type' => $eventType,
            'metadata' => $marker,
        ], JSON_THROW_ON_ERROR);
    }

    private function send(string $body, string $signature): \Illuminate\Testing\TestResponse
    {
        return $this->call('POST', '/api/billing/webhooks/synthetic', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_BILLING_SIGNATURE' => $signature,
        ], $body);
    }
}

final class SyntheticBillingWebhookProvider implements BillingWebhookProvider
{
    public function __construct(private readonly string $signingKey)
    {
    }

    public function providerId(): string
    {
        return 'synthetic';
    }

    public function verifyAndNormalize(string $rawBody, ?string $signature): VerifiedBillingWebhook
    {
        abort_unless(is_string($signature)
            && hash_equals(hash_hmac('sha256', $rawBody, $this->signingKey), $signature), 401);

        $payload = json_decode($rawBody, true, 32, JSON_THROW_ON_ERROR);
        abort_unless(is_array($payload)
            && is_string($payload['id'] ?? null)
            && is_string($payload['type'] ?? null), 400);

        return VerifiedBillingWebhook::fromVerifiedProvider(
            $this->providerId(), $payload['id'], $payload['type'], $rawBody);
    }
}
