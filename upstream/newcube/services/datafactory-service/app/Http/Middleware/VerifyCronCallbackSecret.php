<?php

namespace App\Http\Middleware;

use App\Support\CronCallbackGuard;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Require X-Cron-Secret (and optional IP allowlist) for GET scheduled-run.
 */
class VerifyCronCallbackSecret
{
    public function handle(Request $request, Closure $next): Response
    {
        $denied = app(CronCallbackGuard::class)->authorize($request);
        if ($denied !== null) {
            return $denied;
        }

        return $next($request);
    }
}
