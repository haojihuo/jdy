<?php

namespace App\Services\DataFactory;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * datafactory-service 调用 oss-service 的最小 HTTP 封装。
 */
final class OssFileClient
{
    public function detail(int $id): array
    {
        $response = Http::timeout(15)
            ->acceptJson()
            ->get($this->baseUrl().'/api/v1/oss/files/'.$id);

        if ($response->status() === 404) {
            throw new RuntimeException('OSS file not found');
        }

        if (! $response->successful()) {
            throw new RuntimeException('OSS detail failed: '.$response->body());
        }

        $payload = $response->json();
        if (! is_array($payload)) {
            throw new RuntimeException('OSS detail returned invalid payload');
        }

        return $payload;
    }

    public function purge(int $id): void
    {
        $response = Http::timeout(15)
            ->acceptJson()
            ->post($this->baseUrl().'/api/v1/oss/files/'.$id.'/purge');

        if ($response->successful() || $response->status() === 404) {
            return;
        }

        Log::warning('oss file purge failed', [
            'oss_file_id' => $id,
            'status' => $response->status(),
            'body' => $response->body(),
        ]);
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('datafactory.oss_url'), '/');
    }
}
