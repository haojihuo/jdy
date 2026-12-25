<?php

namespace App\Market\Support;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * 企业套餐的额度与功能（只读 billing 的权益快照）。
 *  - scheduleMinutes()：装数据流时的最短定时间隔。以前一律按固定的 10 分钟收紧，基础版要求 30 分钟，
 *    开定时被 402 拒绝，整条流被记成「没装上」；
 *  - snapshot() / limit() / fit()：给用量自检（UsageCheck）用。
 * billing 没配置、平台企业、总开关关着：当作不限；连不上：预检当作不限，真要装时由 unavailable() 拦下。
 */
class PlanLimits
{
    /** @var array<int, array<string, mixed>|null> */
    private array $memo = [];

    /** @var array<int, bool> */
    private array $down = [];

    public function scheduleMinutes(int $companyId): int
    {
        $floor = (int) config('installer_market.limits.df_min_schedule_minutes');

        return max($floor, $this->limit($this->entitlements($companyId), 'df_min_schedule_minutes') ?? 0);
    }

    /** 权益快照；null = 不受限（或查不到，用 unavailable() 区分） */
    public function snapshot(int $companyId): ?array
    {
        return $this->entitlements($companyId);
    }

    /** 接了计费却问不到（真要装的时候不能当成不限） */
    public function unavailable(int $companyId): bool
    {
        $this->entitlements($companyId);

        return $this->down[$companyId] ?? false;
    }

    /**
     * 这些量全都放得下的最低一档在售套餐。
     *
     * @param  array<string, int>  $needs  计量项 / 功能键 => 装完以后的总量
     * @return array{edition: ?array{code: string, name: string}}|null  null = 问不到
     */
    public function fit(int $companyId, array $needs): ?array
    {
        $c = (array) config('installer_market.billing');
        if (empty($c['url']) || empty($c['token']) || $needs === []) {
            return null;
        }
        try {
            $r = Http::connectTimeout(2)->timeout(5)->acceptJson()->withHeaders(['X-Billing-Internal-Token' => (string) $c['token'], 'X-Service-Name' => 'installer-service', 'X-Company-Id' => (string) $companyId, 'X-User-Id' => '0'])
                ->post($c['url'].'/api/v1/internal/billing/fit', ['needs' => $needs]);
            $d = $r->successful() ? $r->json('data') : null;

            return is_array($d) && array_key_exists('edition', $d) ? ['edition' => is_array($d['edition']) ? $d['edition'] : null] : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<string, mixed>|null 拿不到 / 不受限时为 null */
    private function entitlements(int $companyId): ?array
    {
        if (array_key_exists($companyId, $this->memo)) {
            return $this->memo[$companyId];
        }
        $c = (array) config('installer_market.billing');
        $ent = null;
        if ($companyId > 0 && ! empty($c['url']) && ! empty($c['token'])) {
            try {
                $r = Http::connectTimeout(2)->timeout(5)->acceptJson()->withHeaders(['X-Billing-Internal-Token' => (string) $c['token'], 'X-Service-Name' => 'installer-service'])
                    ->get($c['url'].'/api/v1/internal/billing/entitlements/'.$companyId);
                $d = $r->successful() ? $r->json('data') : null;
                $this->down[$companyId] = ! is_array($d);
                $ent = is_array($d) && empty($d['exempt']) && ($d['enforce'] ?? true) !== false ? $d : null;
            } catch (\Throwable $e) {
                $this->down[$companyId] = true;
                Log::warning('installer.plan_limits_unavailable', ['company_id' => $companyId, 'error' => mb_substr($e->getMessage(), 0, 200)]);
            }
        }

        return $this->memo[$companyId] = $ent;
    }

    /** null = 没有这一项 / 这一项没开拦截 */
    public function limit(?array $ent, string $meter): ?int
    {
        $row = $ent['meters'][$meter] ?? null;
        if (! is_array($row) || ! is_numeric($row['limit'] ?? null) || ($row['enforce'] ?? true) === false) {
            return null;
        }

        return (int) $row['limit'];
    }
}
