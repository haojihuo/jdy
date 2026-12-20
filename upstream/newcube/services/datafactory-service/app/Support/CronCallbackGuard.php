<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Authorize GET scheduled-run: X-Cron-Secret header only (never query), optional IP allowlist.
 */
final class CronCallbackGuard
{
    public function authorize(Request $request): ?JsonResponse
    {
        $secret = (string) config('datafactory.cron.callback_secret', '');
        if ($secret === '') {
            Log::warning('cron.callback.rejected', ['reason' => 'secret_unconfigured']);

            return $this->unauthorized();
        }

        $provided = trim((string) $request->header('X-Cron-Secret', ''));
        if ($provided === '' || ! hash_equals($secret, $provided)) {
            Log::warning('cron.callback.rejected', [
                'reason' => $provided === '' ? 'missing_secret' : 'bad_secret',
            ]);

            return $this->unauthorized();
        }

        $allow = trim((string) config('datafactory.cron.callback_allow_ips', ''));
        if ($allow !== '') {
            $allowed = array_values(array_filter(array_map('trim', explode(',', $allow)), fn (string $ip): bool => $ip !== ''));
            $clientIp = (string) $request->ip();
            if ($allowed !== [] && ! in_array($clientIp, $allowed, true)) {
                Log::warning('cron.callback.rejected', ['reason' => 'ip_denied']);

                return $this->unauthorized();
            }
        }

        return null;
    }

    private function unauthorized(): JsonResponse
    {
        return response()->json([
            'ok' => false,
            'message' => 'Unauthorized',
        ], 401);
    }
}
