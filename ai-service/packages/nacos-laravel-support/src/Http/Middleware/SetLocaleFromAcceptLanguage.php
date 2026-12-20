<?php

declare(strict_types=1);

namespace Newcube\Nacos\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Early phase: always zh_CN.
 * Later: set APP_I18N_ENGLISH_ENABLED=true to honor Accept-Language en / en-US.
 */
class SetLocaleFromAcceptLanguage
{
    public function handle(Request $request, Closure $next): Response
    {
        $locale = 'zh_CN';

        if ((bool) config('app.i18n_english_enabled', false)) {
            $header = strtolower(trim((string) $request->header('Accept-Language', '')));
            $primary = explode(',', $header)[0];
            $primary = explode(';', $primary)[0];
            $primary = str_replace('_', '-', $primary);

            if ($primary === 'en' || str_starts_with($primary, 'en-')) {
                $locale = 'en';
            }
        }

        app()->setLocale($locale);

        return $next($request);
    }
}
