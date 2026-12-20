<?php

namespace App\Services\DataFactory\Cron;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * POST a JSON object to the dedicated cron server /Api.addfactorymessage.
 * Auth uses the caller's Authorization header (current login Bearer).
 */
final class CronServerClient
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function upsertFactoryTasks(array $payload, string $authorization): void
    {
        $base = rtrim((string) config('datafactory.cron.server_base_url', ''), '/');
        $timeout = (int) config('datafactory.cron.server_timeout', 10);
        $authorization = trim($authorization);
        if ($base === '') {
            Log::error('cron.sync.config_missing', [
                'has_base' => false,
                'has_authorization' => $authorization !== '',
            ]);
            throw new CronServerSyncException("\u{5b9a}\u{65f6}\u{4efb}\u{52a1}\u{540c}\u{6b65}\u{5931}\u{8d25}");
        }
        if ($authorization === '' || ! str_starts_with($authorization, 'Bearer ')) {
            Log::error('cron.sync.config_missing', [
                'has_base' => true,
                'has_authorization' => false,
            ]);
            throw new CronServerSyncException("\u{5b9a}\u{65f6}\u{4efb}\u{52a1}\u{540c}\u{6b65}\u{5931}\u{8d25}");
        }

        // Remote API expects a single JSON object (not a list).
        if ($payload === [] || array_is_list($payload)) {
            Log::error('cron.sync.invalid_payload', [
                'payload' => $payload,
            ]);
            throw new CronServerSyncException("\u{5b9a}\u{65f6}\u{4efb}\u{52a1}\u{540c}\u{6b65}\u{5931}\u{8d25}");
        }

        $url = $base.'/Api.addfactorymessage';

        try {
            $response = Http::timeout($timeout)
                ->acceptJson()
                ->asJson()
                ->withHeaders(['Authorization' => $authorization])
                ->post($url, $payload);
        } catch (Throwable $e) {
            Log::warning('cron.sync.exception', [
                'url' => $url,
                'payload' => $payload,
                'error' => $e->getMessage(),
            ]);
            throw new CronServerSyncException("\u{5b9a}\u{65f6}\u{4efb}\u{52a1}\u{540c}\u{6b65}\u{5931}\u{8d25}", 0, $e);
        }

        if (! $this->isOk($response)) {
            Log::warning('cron.sync.failed', [
                'url' => $url,
                'status' => $response->status(),
                'code' => $response->json('code'),
                'error' => $response->json('error'),
                'payload' => $payload,
                'body' => mb_substr($response->body(), 0, 500),
            ]);
            throw new CronServerSyncException("\u{5b9a}\u{65f6}\u{4efb}\u{52a1}\u{540c}\u{6b65}\u{5931}\u{8d25}");
        }
    }

    private function isOk(Response $response): bool
    {
        if (! $response->successful()) {
            return false;
        }

        $json = $response->json();
        if (! is_array($json)) {
            return true;
        }

        $code = $json['code'] ?? null;
        if (in_array($code, ['authorization_required', 'add_failed'], true)) {
            return false;
        }

        $error = $json['error'] ?? null;
        if (is_string($error) && $error !== '') {
            return false;
        }

        if (array_key_exists('ok', $json)) {
            return $json['ok'] === true || $json['ok'] === 1 || $json['ok'] === '1';
        }

        return true;
    }
}
