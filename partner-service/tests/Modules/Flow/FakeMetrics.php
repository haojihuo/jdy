<?php

namespace Tests\Modules\Flow;

use App\Modules\Eligibility\Metrics\MetricCatalog;
use App\Modules\Eligibility\Services\MetricService;

/**
 * 测试用指标：值按 [企业][指标] 配置，不读跨租户库 / billing / 评分。
 * $calls 记下每次取值是否强制重算，用来断言「申请时服务端强制重算」。
 */
class FakeMetrics extends MetricService
{
    /** @var array<int, array<string, mixed>> */
    public array $values = [];

    /** @var list<array{company:int, key:string, force:bool}> */
    public array $calls = [];

    public function __construct() {}

    public function set(int $companyId, array $values): void
    {
        $this->values[$companyId] = array_merge($this->values[$companyId] ?? [], $values);
    }

    public function value(int $companyId, string $key, array $params = [], bool $force = false): array
    {
        $this->calls[] = ['company' => $companyId, 'key' => $key, 'force' => $force];
        $has = array_key_exists($key, $this->values[$companyId] ?? []);
        $v = $this->values[$companyId][$key] ?? null;

        return ['value' => $v, 'available' => $has && $v !== '__na__', 'note' => $has && $v !== '__na__' ? null : '暂不可用',
            'source_time' => now()->toDateTimeString(), 'mode' => (string) (MetricCatalog::get($key)['mode'] ?? 'R')];
    }

    public function computeDaily(int $companyId, string $key, array $params): array
    {
        return $this->value($companyId, $key, $params, true);
    }

    public function fresh(): void {}
}
