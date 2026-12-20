<?php

namespace App\Market\Ports;

use App\Market\Support\ServiceHttp;
use App\Support\InstallerException;
use Jdy2\TenantKit\Adapters\Ports\DataFactoryPort;

/**
 * 数据工厂（datafactory 9210）。读 / 删走 MG 的市场口（/api/v1/internal/market/datafactory/*）；
 * 建流、发布、定时、登记数据源走上游现有路由（与 ai-service TenantWriter 同：X-Company-Id / X-User-Id / X-Operator-Id + 服务间口令，信封 {ok,message,data}）。
 * 两种 app_id 约定（系统 id、ai-service 固定的 DATA_FACTORY_APP_ID）一次查全（04 §2.2）。
 */
final class HttpDataFactoryPort implements DataFactoryPort
{
    private const P = '/api/v1/internal/market/datafactory';

    /** @var array<int, array{data_sources: list<array<string, mixed>>, flows: list<array<string, mixed>>}> */
    private array $cache = [];

    public function __construct(private readonly PortContext $c) {}

    public function listDataSources(int $systemId): array
    {
        return array_values(array_filter($this->objects($systemId)['data_sources'], static fn ($d) => (int) ($d['system_id'] ?? 0) === $systemId || (int) ($d['app_id'] ?? 0) === $systemId));
    }

    public function registerDataset(int $systemId, int $columnId, string $datasetName, string $menuName, array $fieldCodes): string
    {
        unset($this->cache[$systemId]);
        $d = $this->upstream('POST', '/api/v1/datasets/cube-menu', ['app_id' => $systemId, 'system_id' => $systemId, 'column_id' => $columnId,
            'dataset_name' => $datasetName, 'menu_name' => $menuName, 'fields' => array_map(static fn ($c) => ['field_code' => (string) $c], array_values($fieldCodes))]);

        return (string) ($d['source_code'] ?? 'cube_'.$systemId.'_'.$columnId);
    }

    public function deleteDataset(int $systemId, string $sourceCode): void
    {
        unset($this->cache[$systemId]);
        ServiceHttp::send('datafactory', 'POST', ServiceHttp::url('datafactory', self::P.'/data-sources/delete'), $this->h(), ['app_id' => $systemId, 'source_codes' => [$sourceCode]]);
    }

    public function listFlows(int $systemId): array
    {
        return array_map(static fn ($f) => $f + ['name' => $f['flow_name'] ?? null], $this->objects($systemId)['flows']);
    }

    public function getFlow(int $systemId, int $flowId): ?array
    {
        $app = $this->appOf($systemId, $flowId);
        try {
            $d = $this->upstream('GET', '/api/v1/flows/'.$flowId, ['app_id' => $app]);
        } catch (InstallerException $e) {
            if ($e->status === 404) {
                return null;
            }
            throw $e;
        }
        $out = ['id' => (int) ($d['flow_id'] ?? $flowId), 'flow_name' => (string) ($d['flow_name'] ?? ''), 'nodes' => (array) ($d['nodes'] ?? []), 'edges' => (array) ($d['edges'] ?? [])];
        try {
            $s = $this->upstream('GET', '/api/v1/flows/'.$flowId.'/schedule', ['app_id' => $app]);
            if ($s !== []) {
                $out['schedule'] = array_intersect_key($s, array_flip(['is_enabled', 'preset_key', 'cron_expression']));
            }
        } catch (InstallerException) {
            // 没有定时
        }

        return $out;
    }

    public function saveFlow(int $systemId, string $name, array $nodes, array $edges): int
    {
        unset($this->cache[$systemId]);
        $d = $this->upstream('POST', '/api/v1/flows/save', ['app_id' => $systemId, 'flow_name' => mb_substr($name, 0, 128), 'nodes' => $nodes, 'edges' => $edges]);

        return (int) ($d['flow_id'] ?? 0) ?: throw new InstallerException('UPSTREAM_ERROR', 'datafactory 没有返回流程号', 502);
    }

    public function publishFlow(int $systemId, int $flowId): void
    {
        $this->upstream('POST', '/api/v1/flows/'.$flowId.'/publish', ['app_id' => $systemId]);
    }

    public function scheduleFlow(int $systemId, int $flowId, array $schedule): void
    {
        $this->upstream('POST', '/api/v1/flows/'.$flowId.'/schedule', ['app_id' => $systemId] + $schedule + ['is_enabled' => false]);
    }

    public function deleteFlow(int $systemId, int $flowId): void
    {
        unset($this->cache[$systemId]);
        ServiceHttp::send('datafactory', 'POST', ServiceHttp::url('datafactory', self::P.'/flows/delete'), $this->h(), ['app_id' => $this->appOf($systemId, $flowId), 'flow_ids' => [$flowId]]);
    }

    public function flowFields(int $systemId, int $flowId): array
    {
        return array_map(static fn ($f) => ['fieldId' => (string) $f['fieldId'], 'fieldName' => (string) ($f['fieldName'] ?? '')], (array) ($this->output($flowId)['fields'] ?? []));
    }

    /** 物化表：只认 materialized=true 的表名（还没跑过的流程没有表，看板此时绑不上，PostInstaller 会报「稍后补装」） */
    public function flowTable(int $systemId, int $flowId): ?string
    {
        $o = $this->output($flowId);

        return ! empty($o['materialized']) && ! empty($o['table']) ? (string) $o['table'] : null;
    }

    /** license_enforce：停定时（服务端登记表精确还原） */
    public function suspend(int $systemId, array $flowIds): array
    {
        return ServiceHttp::send('datafactory', 'POST', ServiceHttp::url('datafactory', self::P.'/flows/suspend'), $this->h(), ['app_id' => $systemId, 'flow_ids' => array_values($flowIds)]);
    }

    public function resume(array $items): array
    {
        return ServiceHttp::send('datafactory', 'POST', ServiceHttp::url('datafactory', self::P.'/flows/resume'), $this->h(), ['items' => array_values($items)]);
    }

    private function output(int $flowId): array
    {
        try {
            return ServiceHttp::send('datafactory', 'GET', ServiceHttp::url('datafactory', self::P.'/flows/'.$flowId.'/output'), $this->h());
        } catch (InstallerException $e) {
            if ($e->status === 404) {
                return [];
            }
            throw $e;
        }
    }

    private function objects(int $systemId): array
    {
        if (! isset($this->cache[$systemId])) {
            $apps = array_values(array_unique(array_filter([$systemId, (int) config('installer_market.data_factory_app_id', 1)])));
            $d = ServiceHttp::send('datafactory', 'GET', ServiceHttp::url('datafactory', self::P.'/objects'), $this->h(), ['app_ids' => implode(',', $apps)]);
            // 两种 app_id 下的流程全给 kit：kit 只收「输入全在包内」的流（DataFactory::prepare），这里不预筛
            $this->cache[$systemId] = ['data_sources' => (array) ($d['data_sources'] ?? []), 'flows' => array_values((array) ($d['flows'] ?? []))];
        }

        return $this->cache[$systemId];
    }

    private function appOf(int $systemId, int $flowId): int
    {
        foreach ($this->cache[$systemId]['flows'] ?? [] as $f) {
            if ((int) ($f['id'] ?? 0) === $flowId) {
                return (int) ($f['app_id'] ?? $systemId);
            }
        }

        return $systemId;
    }

    private function upstream(string $method, string $path, array $body): array
    {
        $h = ['X-Company-Id' => (string) $this->c->companyId, 'X-User-Id' => (string) $this->c->userId, 'X-Operator-Id' => (string) $this->c->userId,
            'X-Internal-Service-Token' => (string) config('installer.services.internal_service_token', '')];

        return ServiceHttp::send('datafactory', $method, ServiceHttp::url('datafactory', $path), $h, $body);
    }

    private function h(): array
    {
        return ServiceHttp::marketHeaders('datafactory', $this->c->companyId, $this->c->userId);
    }
}
