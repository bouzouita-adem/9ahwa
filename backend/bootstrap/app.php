<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Console\Scheduling\Schedule;
use App\Http\Middleware\PreventApiResponseCaching;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withCommands()
    ->withSchedule(function (Schedule $schedule): void {
        if (config('pack08.installation_role') === 'branch') {
            if (config('saas.license.mode') === 'signed_grant') {
                $schedule->command('saas:licenses:refresh --limit=50')->everySixHours()->withoutOverlapping();
            }
            $alertEmail = config('pack08.alert_email');
            $syncRetry = $schedule->command('pack08:sync-dispatch-all --limit=50')
                ->everyMinute()
                ->withoutOverlapping();
            if (is_string($alertEmail) && $alertEmail !== '') {
                $syncRetry->emailOutputOnFailure($alertEmail);
            }
            if (config('pack08.backups.enabled')) {
                $backup = $schedule->command('pack08:backup-create')
                    ->dailyAt((string) config('pack08.backups.schedule_time', '02:15'))
                    ->withoutOverlapping();
                $backupAudit = $schedule->command('pack08:backup-audit')
                    ->dailyAt((string) config('pack08.backups.audit_time', '03:00'))
                    ->withoutOverlapping();
                if (is_string($alertEmail) && $alertEmail !== '') {
                    $backup->emailOutputOnFailure($alertEmail);
                    $backupAudit->emailOutputOnFailure($alertEmail);
                }
            }
        }
    })
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->api(append: [PreventApiResponseCaching::class]);

        // API clients may omit Accept. Do not send unauthenticated API requests
        // to Laravel's default login route, which is not registered in this API.
        $middleware->redirectGuestsTo(fn (Request $request) =>
            $request->is('api/*') ? null : route('login')
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        $exceptions->respond(function (\Symfony\Component\HttpFoundation\Response $response, \Throwable $exception, Request $request) {
            return $request->is('api/*')
                ? PreventApiResponseCaching::apply($response)
                : $response;
        });
    })->create();
