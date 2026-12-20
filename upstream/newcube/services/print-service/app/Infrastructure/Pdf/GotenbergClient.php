<?php

namespace App\Infrastructure\Pdf;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * 调用 Gotenberg Chromium 服务，将完整 HTML 转换为 PDF。
 */
class GotenbergClient
{
    public function convertHtml(string $html, int $timeoutSeconds = 30): ?string
    {
        if (trim($html) === '') {
            return null;
        }

        $timeout = max(1, $timeoutSeconds);
        $endpoint = rtrim((string) config('services.gotenberg.url', 'http://localhost:3000'), '/')
            .'/forms/chromium/convert/html';

        try {
            $response = Http::accept('application/pdf')
                ->timeout($timeout)
                ->attach('files', $html, 'index.html')
                ->post($endpoint);
        } catch (\Throwable $exception) {
            Log::warning('print-service Gotenberg request failed', [
                'endpoint' => $endpoint,
                'timeout_seconds' => $timeout,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }

        if (! $response->successful() || $response->body() === '') {
            Log::warning('print-service Gotenberg conversion failed', [
                'endpoint' => $endpoint,
                'timeout_seconds' => $timeout,
                'status' => $response->status(),
            ]);

            return null;
        }

        return $response->body();
    }
}
