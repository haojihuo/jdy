<?php

namespace App\Services\Nacos;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class NacosConfigClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $namespace = '',
        private readonly string $group = 'DEFAULT_GROUP',
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            rtrim(config('services.nacos.url', 'http://127.0.0.1:8848'), '/'),
            (string) config('services.nacos.namespace', ''),
            (string) config('services.nacos.group', 'DEFAULT_GROUP'),
        );
    }

    public function getConfig(string $dataId): ?string
    {
        $query = [
            'dataId' => $dataId,
            'group' => $this->group,
        ];

        if ($this->namespace !== '') {
            $query['tenant'] = $this->namespace;
        }

        $url = $this->baseUrl.'/nacos/v1/cs/configs';

        try {
            $response = Http::timeout(5)->get($url, $query);

            if ($response->successful()) {
                return $response->body();
            }
        } catch (\Throwable $e) {
            Log::warning('nacos.config.fetch_failed', ['dataId' => $dataId, 'error' => $e->getMessage()]);
        }

        return null;
    }

    public function publishConfig(string $dataId, string $content): bool
    {
        $body = [
            'dataId' => $dataId,
            'group' => $this->group,
            'content' => $content,
        ];

        if ($this->namespace !== '') {
            $body['tenant'] = $this->namespace;
        }

        $url = $this->baseUrl.'/nacos/v1/cs/configs';

        try {
            $response = Http::timeout(5)->asForm()->post($url, $body);

            return $response->successful() && $response->body() === 'true';
        } catch (\Throwable $e) {
            Log::warning('nacos.config.publish_failed', ['dataId' => $dataId, 'error' => $e->getMessage()]);

            return false;
        }
    }
}
