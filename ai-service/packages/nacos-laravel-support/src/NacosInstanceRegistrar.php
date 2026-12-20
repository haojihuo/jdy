<?php

declare(strict_types=1);

namespace Newcube\Nacos;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Support\Facades\Log;

class NacosInstanceRegistrar
{
    private Client $http;

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $serviceName,
        private readonly string $ip,
        private readonly int $port,
        private readonly string $groupName = 'DEFAULT_GROUP',
        private readonly string $namespaceId = '',
        private readonly bool $ephemeral = true,
    ) {
        $this->http = new Client([
            'base_uri' => rtrim($this->baseUrl, '/').'/',
            'timeout' => 5,
        ]);
    }

    public static function fromConfig(array $config): self
    {
        return new self(
            rtrim((string) ($config['server_addr'] ?? 'http://127.0.0.1:8848'), '/'),
            (string) ($config['service_name'] ?? 'unknown-service'),
            (string) ($config['ip'] ?? '127.0.0.1'),
            (int) ($config['port'] ?? 8080),
            (string) ($config['group'] ?? 'DEFAULT_GROUP'),
            (string) ($config['namespace_id'] ?? ''),
            (bool) ($config['ephemeral'] ?? true),
        );
    }

    public function register(): bool
    {
        try {
            $query = [
                'serviceName' => $this->serviceName,
                'ip' => $this->ip,
                'port' => (string) $this->port,
                'groupName' => $this->groupName,
                'weight' => '1',
                'healthy' => 'true',
                'enabled' => 'true',
                'ephemeral' => $this->ephemeral ? 'true' : 'false',
            ];

            if ($this->namespaceId !== '') {
                $query['namespaceId'] = $this->namespaceId;
            }

            $response = $this->http->post('nacos/v1/ns/instance', [
                'query' => $query,
            ]);

            return $response->getStatusCode() === 200 && $response->getBody()->getContents() === 'ok';
        } catch (GuzzleException $e) {
            Log::warning('nacos.register_failed', ['error' => $e->getMessage()]);

            return false;
        }
    }

    public function deregister(): bool
    {
        try {
            $query = [
                'serviceName' => $this->serviceName,
                'ip' => $this->ip,
                'port' => (string) $this->port,
                'groupName' => $this->groupName,
            ];

            if ($this->namespaceId !== '') {
                $query['namespaceId'] = $this->namespaceId;
            }

            $response = $this->http->delete('nacos/v1/ns/instance', [
                'query' => $query,
            ]);

            return $response->getStatusCode() === 200 && $response->getBody()->getContents() === 'ok';
        } catch (GuzzleException $e) {
            Log::warning('nacos.deregister_failed', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Ephemeral instance heartbeat (call every ~5s). Uses Nacos v1 GET beat API.
     */
    public function heartbeat(): bool
    {
        try {
            $query = [
                'serviceName' => $this->serviceName,
                'ip' => $this->ip,
                'port' => (string) $this->port,
                'groupName' => $this->groupName,
            ];

            if ($this->namespaceId !== '') {
                $query['namespaceId'] = $this->namespaceId;
            }

            $response = $this->http->get('nacos/v1/ns/instance/beat', [
                'query' => $query,
            ]);

            return $response->getStatusCode() === 200;
        } catch (GuzzleException $e) {
            Log::debug('nacos.heartbeat_failed', ['error' => $e->getMessage()]);

            return false;
        }
    }
}
