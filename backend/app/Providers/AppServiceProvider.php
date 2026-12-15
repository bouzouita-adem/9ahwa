<?php

namespace App\Providers;

use App\Support\ExactOriginCorsService;
use App\Support\Backup\BackupKeyProvider;
use App\Support\Backup\ProcessBackupKeyRing;
use App\Contracts\PrinterAdapter;
use Fruitcake\Cors\CorsService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use App\Support\ConfiguredPrinterAdapter;
use App\Support\Printing\PrinterTransport;
use App\Support\Printing\TcpPrinterTransport;
use App\Contracts\BillingWebhookProvider;
use App\Support\Billing\BillingWebhookProviderRegistry;
use InvalidArgumentException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(CorsService::class, ExactOriginCorsService::class);
        $this->app->singleton(BackupKeyProvider::class, ProcessBackupKeyRing::class);
        $this->app->bind(PrinterAdapter::class, ConfiguredPrinterAdapter::class);
        $this->app->bind(PrinterTransport::class, TcpPrinterTransport::class);
        $this->app->singleton(BillingWebhookProviderRegistry::class, function ($app): BillingWebhookProviderRegistry {
            $providers = [];
            foreach (config('billing.webhook_provider_classes', []) as $providerClass) {
                if (! is_string($providerClass) || ! class_exists($providerClass)) {
                    throw new InvalidArgumentException('Billing webhook provider registration is invalid.');
                }
                $provider = $app->make($providerClass);
                if (! $provider instanceof BillingWebhookProvider) {
                    throw new InvalidArgumentException('Billing webhook provider registration is invalid.');
                }
                $providers[] = $provider;
            }

            return new BillingWebhookProviderRegistry($providers);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureRateLimiters();

        Event::listen(CommandStarting::class, function (CommandStarting $event): void {
            if (config('edition.mode') === 'lite'
                && preg_match('/^(pack08:|saas:|subscriptions:)/', $event->command ?? '') === 1) {
                throw new RuntimeException('This command is unavailable in RestoFlow Lite.');
            }
        });
    }

    /**
     * Define named rate limiters for sensitive endpoints.
     *
     * Throttle keys include the authenticated user's ID so limits are
     * per-owner, not per-IP. This prevents a shared IP (e.g., NAT gateway)
     * from blocking unrelated staff, and prevents an attacker who rotates
     * IPs from bypassing the limit.
     */
    private function configureRateLimiters(): void
    {
        // Re-authentication uses the same owner's password for every target.
        RateLimiter::for('employee-password-reset', function (Request $request) {
            $key = $request->user()
                ? 'owner:' . $request->user()->id
                : 'ip:' . $request->ip();

            return Limit::perHour(5)->by($key);
        });

        RateLimiter::for('financial-approvals', function (Request $request) {
            $user = $request->user();
            $restaurantId = $user?->restaurant_id ?? 'unknown';
            $initiatorId = $user?->id ?? 'guest:'.$request->ip();
            $rawApproverId = $request->is('api/business/cash/approval-pin')
                ? $user?->id
                : filter_var($request->input('approver_id'), FILTER_VALIDATE_INT);
            $approverId = is_int($rawApproverId) && $rawApproverId > 0
                ? $rawApproverId
                : 'invalid';

            $limits = [];
            $verifiesPin = $request->is('api/business/cash/approval-pin')
                || $request->exists('approval_pin');
            if ($verifiesPin) {
                // Target-based cap means multiple staff accounts cannot multiply
                // guesses against one manager. Invalid IDs share a generic bucket.
                $limits[] = Limit::perMinute(5)
                    ->by("financial-approver:{$restaurantId}:{$approverId}");
            }
            $limits[] = Limit::perMinute(20)
                ->by("financial-initiator:{$restaurantId}:{$initiatorId}");
            $limits[] = Limit::perMinute(100)->by("financial-restaurant:{$restaurantId}");
            return $limits;
        });

        RateLimiter::for('manager-invites', function (Request $request) {
            $user = $request->user();
            return [
                Limit::perHour(5)->by('manager-invite:restaurant:'.($user?->restaurant_id ?? 'unknown')),
                Limit::perHour(5)->by('manager-invite:owner:'.($user?->id ?? $request->ip())),
            ];
        });

        RateLimiter::for('manager-invitation-accept', fn (Request $request) =>
            Limit::perMinute(5)->by('manager-invitation-accept:'.$request->ip()));

        RateLimiter::for('pack05-activation', function (Request $request) {
            $user = $request->user();
            return [
                Limit::perHour(5)->by('pack05-activation:restaurant:'.($user?->restaurant_id ?? 'unknown')),
                Limit::perHour(5)->by('pack05-activation:owner:'.($user?->id ?? $request->ip())),
            ];
        });

        RateLimiter::for('sync-ingest', function (Request $request) {
            $token = $request->bearerToken();
            $identity = is_string($token) && $token !== ''
                ? hash('sha256', $token)
                : 'unauthenticated:'.$request->ip();

            return [
                Limit::perMinute(120)->by('sync-device:'.$identity),
                Limit::perMinute(600)->by('sync-ingest-ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('sync-provision', function (Request $request) {
            $user = $request->user();
            return [
                Limit::perHour(10)->by('sync-provision:restaurant:'.($user?->restaurant_id ?? 'unknown')),
                Limit::perHour(5)->by('sync-provision:actor:'.($user?->id ?? $request->ip())),
            ];
        });

        RateLimiter::for('group-owner-invitation-accept', fn (Request $request) =>
            Limit::perMinute(5)->by('group-owner-invitation-accept:'.$request->ip()));

        RateLimiter::for('group-owner-invites', function (Request $request) {
            $user = $request->user();
            return [
                Limit::perHour(5)->by('group-owner-invite:admin:'.($user?->id ?? $request->ip())),
                Limit::perHour(10)->by('group-owner-invite:ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('group-owner-sync', function (Request $request) {
            $user = $request->user();
            $groupId = $request->route('groupId') ?? 'unknown';
            $actorId = $user?->id ?? $request->ip();

            return [
                Limit::perMinute(10)->by("group-owner-sync:group:{$groupId}:actor:{$actorId}"),
                Limit::perHour(60)->by("group-owner-sync:group:{$groupId}:ip:".$request->ip()),
            ];
        });

        RateLimiter::for('billing-webhooks', function (Request $request) {
            $provider = (string) ($request->route('provider') ?? 'unknown');

            return [
                Limit::perMinute(120)->by('billing-webhook:provider:'.$provider.':ip:'.$request->ip()),
                Limit::perMinute(600)->by('billing-webhook:ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('sync-enrollment', function (Request $request) {
            return [
                Limit::perMinute(5)->by('sync-enrollment:ip:'.$request->ip()),
                Limit::perHour(10)->by('sync-enrollment:code:'.hash('sha256', (string) $request->input('code'))),
            ];
        });
    }
}
