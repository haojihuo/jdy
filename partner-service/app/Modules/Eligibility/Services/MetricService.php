<?php

namespace App\Modules\Eligibility\Services;

use App\Modules\Eligibility\Metrics\MetricCatalog;
use App\Modules\Eligibility\Metrics\MetricEnv;
use App\Modules\Eligibility\Metrics\MetricValue;
use App\Modules\Eligibility\Sources\ActivityStats;
use App\Modules\Eligibility\Sources\TenantStats;
use App\Modules\Flow\Ports\BillingClient;
use App\Modules\Flow\Ports\CorePort;
use App\Modules\Flow\Ports\ScorePort;
use App\Modules\Flow\Support\J;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 指标取值（P2 §2.2 计算方式）：
 *   R 实时：现查，缓存 5 分钟；force（申请时）跳过缓存。
 *   D 每日：读 pe_metric_snapshots；没有快照现算并写入；force 时快照超过 24 小时就补算。
 */
class MetricService
{
    public const R_TTL = 300;
    public const D_STALE_HOURS = 24;

    /** @var array<int, MetricEnv> */
    private array $envs = [];

    public function __construct(
        private readonly TenantStats $tenant,
        private readonly ActivityStats $activity,
        private readonly BillingClient $billing,
        private readonly CorePort $core,
        private readonly ScorePort $score,
    ) {}

    public function env(int $companyId): MetricEnv
    {
        return $this->envs[$companyId] ??= new MetricEnv($companyId, $this->tenant, $this->activity, $this->billing, $this->core, $this->score);
    }

    /** 新的一次求值（申请时重算用）：丢掉进程内缓存 */
    public function fresh(): void
    {
        $this->envs = [];
    }

    public static function paramsHash(array $params): string
    {
        ksort($params);

        return sha1(json_encode($params, JSON_UNESCAPED_UNICODE) ?: '');
    }

    /**
     * @return array{value:mixed, available:bool, note:?string, source_time:string, mode:string}
     */
    public function value(int $companyId, string $key, array $params = [], bool $force = false): array
    {
        $def = MetricCatalog::get($key);
        if ($def === null) {
            return ['value' => null, 'available' => false, 'note' => '未知指标', 'source_time' => now()->toDateTimeString(), 'mode' => 'R'];
        }
        $params = $this->withDefaults($def, $params);
        if ($def['mode'] === 'D') {
            return $this->daily($companyId, $def, $params, $force);
        }
        $ck = 'pe:r:'.$companyId.':'.$key.':'.self::paramsHash($params);
        if (! $force && ($hit = Cache::get($ck)) !== null) {
            return $hit;
        }
        $v = $this->compute($companyId, $def, $params);
        $row = $v->toArray() + ['source_time' => now()->toDateTimeString(), 'mode' => 'R'];
        Cache::put($ck, $row, self::R_TTL);

        return $row;
    }

    /** 计算并写 D 类快照（每日预计算 / 补算用） */
    public function computeDaily(int $companyId, string $key, array $params): array
    {
        $def = MetricCatalog::get($key);
        if ($def === null) {
            return ['value' => null, 'available' => false, 'note' => '未知指标', 'source_time' => now()->toDateTimeString(), 'mode' => 'D'];
        }
        $params = $this->withDefaults($def, $params);
        $v = $this->compute($companyId, $def, $params);
        $now = now();
        DB::table('pe_metric_snapshots')->updateOrInsert(
            ['company_id' => $companyId, 'metric_key' => $key, 'params_hash' => self::paramsHash($params)],
            ['value_json' => J::enc(['v' => $v->value]), 'available' => $v->available, 'note' => $v->note, 'computed_at' => $now],
        );

        return $v->toArray() + ['source_time' => $now->toDateTimeString(), 'mode' => 'D'];
    }

    private function daily(int $companyId, array $def, array $params, bool $force): array
    {
        $snap = DB::table('pe_metric_snapshots')->where('company_id', $companyId)->where('metric_key', $def['key'])
            ->where('params_hash', self::paramsHash($params))->first();
        if ($snap === null || ($force && strtotime((string) $snap->computed_at) < now()->subHours(self::D_STALE_HOURS)->getTimestamp())) {
            return $this->computeDaily($companyId, $def['key'], $params);
        }

        return [
            'value' => J::dec($snap->value_json)['v'] ?? null,
            'available' => (bool) $snap->available,
            'note' => $snap->note,
            'source_time' => (string) $snap->computed_at,
            'mode' => 'D',
        ];
    }

    private function compute(int $companyId, array $def, array $params): MetricValue
    {
        try {
            return ($def['compute'])($this->env($companyId), $params);
        } catch (\Throwable $e) {
            // 单个指标出错不影响整体求值（R2：单企业超时跳过并记录）
            Log::warning('partner.metric.failed', ['company_id' => $companyId, 'metric' => $def['key'], 'error' => $e->getMessage()]);

            return MetricValue::na('计算失败，稍后重试');
        }
    }

    private function withDefaults(array $def, array $params): array
    {
        $out = [];
        foreach ($def['params'] as $p) {
            $v = $params[$p['name']] ?? $p['default'];
            if ($v !== null && $v !== '' && $v !== []) {
                $out[$p['name']] = $v;
            }
        }

        return $out;
    }
}
