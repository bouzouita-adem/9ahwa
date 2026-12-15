<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnforceEdition
{
    public const LITE_ROLES = ['owner', 'waiter', 'cashier'];

    public function handle(Request $request, Closure $next, string $required): Response
    {
        $lite = config('edition.mode') === 'lite';
        if ($required === 'staff') {
            $user = $request->user();
            abort_if($lite && (! $user?->is_active || ! $user->tokenCan('business')
                || ! in_array($user->role, self::LITE_ROLES, true)), 403);
        } else {
            abort_unless(config('edition.mode') === $required, 404);
        }

        return $next($request);
    }
}
