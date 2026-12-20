<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Block write requests when the current company's subscription is expired/frozen.
 *
 * Fail-open when company-service is unreachable (avoid locking the whole site).
 */
class EnforceCompanySubscriptionWriteGuard
{
    public const ERROR_CODE = 'SUBSCRIPTION_EXPIRED';

    private const CACHE_TTL_SECONDS = 60;

    public static function cacheKey(int $companyId): string
    {
        return 'company_subscription_snapshot:'.$companyId;
    }

    public static function forgetCache(int $companyId): void
    {
        if ($companyId > 0) {
            Cache::forget(self::cacheKey($companyId));
        }
    }

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->shouldSkip($request)) {
            return $next($request);
        }

        $companyId = (int) $request->attributes->get('company_id', 0);
        if ($companyId <= 0) {
            return $next($request);
        }

        $snapshot = $this->resolveSnapshot($companyId, $request);
        if ($snapshot === null) {
            // Fail-open.
            return $next($request);
        }

        if (! empty($snapshot['is_platform']) || empty($snapshot['readonly'])) {
            return $next($request);
        }

        $status = isset($snapshot['status']) ? (string) $snapshot['status'] : 'expired';
        $message = $status === 'frozen'
            ? "\u{4F01}\u{4E1A}\u{5957}\u{9910}\u{5DF2}\u{51BB}\u{7ED3}\u{FF0C}\u{5F53}\u{524D}\u{4E3A}\u{53EA}\u{8BFB}\u{6A21}\u{5F0F}"
            : "\u{4F01}\u{4E1A}\u{5957}\u{9910}\u{5DF2}\u{5230}\u{671F}\u{FF0C}\u{5F53}\u{524D}\u{4E3A}\u{53EA}\u{8BFB}\u{6A21}\u{5F0F}";

        return response()->json([
            'code' => self::ERROR_CODE,
            'message' => $message,
            'data' => [
                'status' => $snapshot['status'] ?? null,
                'expires_at' => $snapshot['expires_at'] ?? null,
                'grace_ends_at' => $snapshot['grace_ends_at'] ?? null,
                'remaining_days' => $snapshot['remaining_days'] ?? null,
                'readonly' => true,
            ],
        ], 403);
    }

    private function shouldSkip(Request $request): bool
    {
        $method = strtoupper($request->method());
        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return true;
        }

        // e.g. api/v1/forms/...
        $path = ltrim($request->path(), '/');

        if (str_starts_with($path, 'api/v1/auth')) {
            return true;
        }
        if (str_starts_with($path, 'api/v1/platform/')) {
            return true;
        }
        if ($path === 'api/v1/companies/me/subscription') {
            return true;
        }

        return false;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolveSnapshot(int $companyId, Request $request): ?array
    {
        if (config('atomic.mode') !== 'remote') {
            return null;
        }

        $cacheKey = self::cacheKey($companyId);
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $base = rtrim((string) config('atomic.company_url'), '/');
        if ($base === '') {
            return null;
        }

        try {
            $headers = ['Accept' => 'application/json', 'X-Company-Id' => (string) $companyId];
            $userId = (int) $request->attributes->get('user_id', 0);
            if ($userId > 0) {
                $headers['X-User-Id'] = (string) $userId;
            }

            $r = Http::timeout(5)
                ->withHeaders($headers)
                ->get($base.'/api/v1/companies/me/subscription');

            if (! $r->successful()) {
                Log::warning('subscription write guard: upstream non-success', [
                    'company_id' => $companyId,
                    'status' => $r->status(),
                ]);

                return null;
            }

            $body = $r->json();
            if (! is_array($body)) {
                return null;
            }

            Cache::put($cacheKey, $body, self::CACHE_TTL_SECONDS);

            return $body;
        } catch (\Throwable $e) {
            Log::warning('subscription write guard: upstream error', [
                'company_id' => $companyId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }
}
