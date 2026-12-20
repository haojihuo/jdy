<?php

namespace App\Billing;

use App\Models\AiUsageLedger;
use App\Support\Billing\BillingDenied;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * 套餐 AI 额度判定与用量汇总。
 *
 *  - 额度 = 套餐 plan_quotas.ai_traffic_quota（点 / 月），来自 PlanLimitClient
 *  - 已用 = 账本按 (company_id, 自然月) 求和（30 秒缓存，记账时失效）
 *  - 平台企业 / unlimited → 不限；额度 0 → 不含 AI；用完 → 超额
 *  - 套餐查不到 → 放行（enforced=false, reason=plan_unavailable），不能因为查不到就把 AI 全停
 *  - 门禁放行时记一笔预占（QuotaReservations），并发的动作互相看得见，不会一起穿过「还有余额」的判断
 *
 * 接 billing-service 以后（BILLING_ENABLED 且权益快照问得到）：
 *  - 额度、已用、能不能「余额续用」以 billing 快照为准（快照缓存 60 秒，执行层 QuotaGuard 是软上限）；
 *  - 门禁预留交给 billing /reserve，拒绝原样透传（402 QUOTA_EXCEEDED / INSUFFICIENT_BALANCE）；开了余额续用的企业本地不再拦，
 *    由 billing 按钱包余额决定；
 *  - billing 问不到时（D11）：大任务（生成系统、修改、演示数据、知识编译、报告）拒 503 BILLING_UNAVAILABLE，
 *    小操作（问数、对话、小工具）回到接入前的老逻辑（company-service 套餐额度 + 本地账本），用量照记、事后补交。
 * 对外形状（summary 的键、QuotaException）不变，只多了 source / overage_enabled / edition 几个键。
 */
final class QuotaService
{
    private const USED_TTL = 30;

    public function __construct(
        private readonly PlanLimitClient $plans,
        private readonly Points $points,
        private readonly QuotaReservations $reservations,
        private readonly AiBilling $billing,
    ) {}

    public function enforced(): bool
    {
        return (bool) config('deepseek.quota.enforce', true);
    }

    /**
     * 当前企业本月额度概览（给前端徽章 / 套餐中心 / 判额共用）。
     *
     * @return array{
     *   company_id:int, period:string, limit:int, used:float, remaining:float, percent:int,
     *   unlimited:bool, in_plan:bool, enforced:bool, warn:bool, exhausted:bool,
     *   resets_at:string, resets_at_label:string, tokens_per_point:int, plan_id:?int, scenes:array<string, float>
     * }
     */
    public function summary(int $companyId, bool $withScenes = false): array
    {
        $fromBilling = $this->billing->points($companyId);
        if ($fromBilling !== null) {
            return $this->billingSummary($companyId, $fromBilling, $withScenes);
        }

        $now = Carbon::now();
        $period = self::period($now);
        $plan = $this->plans->limit($companyId);
        $used = $this->used($companyId, $period);

        $unlimited = $plan !== null && $plan['unlimited'];
        $limit = $plan === null ? 0 : $plan['limit'];
        $inPlan = $plan === null || $unlimited || $limit > 0;
        $enforced = $this->enforced() && $plan !== null && ! $unlimited;
        $remaining = $unlimited || $plan === null ? INF : max(0.0, $limit - $used);
        $percent = $unlimited || $plan === null || $limit <= 0 ? 0 : (int) min(100, floor($used / $limit * 100));
        $warn = (int) config('deepseek.quota.warn_percent', 80);
        $resets = $now->copy()->startOfMonth()->addMonth();

        $summary = [
            'company_id' => $companyId,
            'period' => $period,
            'limit' => $limit,
            'used' => round($used, 2),
            'remaining' => is_infinite($remaining) ? -1.0 : round($remaining, 2),
            'percent' => $percent,
            'unlimited' => $unlimited || $plan === null,
            'in_plan' => $inPlan,
            'enforced' => $enforced,
            'warn' => $enforced && $limit > 0 && $percent >= $warn,
            'exhausted' => $enforced && $limit > 0 && $used >= $limit,
            'resets_at' => $resets->toDateString(),
            'resets_at_label' => $resets->format('n 月 j 日'),
            'tokens_per_point' => $this->points->tokensPerPoint(),
            'plan_id' => $plan['plan_id'] ?? null,
            'plan_available' => $plan !== null,
            'scenes' => [],
            'source' => 'plan',
            'overage_enabled' => false,
            'edition' => null,
        ];
        if ($withScenes) {
            $summary['scenes'] = $this->byScene($companyId, $period);
        }

        return $summary;
    }

    /**
     * 同一份概览，额度来自 billing 权益快照。
     *
     * @param  array{exempt: bool, unlimited: bool, overage: bool, limit: float, used: float, edition: ?string, meter: array<string, mixed>}  $b
     * @return array<string, mixed>
     */
    private function billingSummary(int $companyId, array $b, bool $withScenes): array
    {
        $now = Carbon::now();
        $period = self::period($now);
        // 已用以 billing 为准（本地账本里还有写死系统的用量，D3 一期不计入套餐）
        $used = $b['used'];
        $unlimited = $b['unlimited'];
        $limit = $unlimited ? 0 : (int) round($b['limit']);
        // 开了余额续用：额度用完也能接着用（billing 按钱包余额拦），本地不判
        $open = $unlimited || $b['overage'];
        $enforced = $this->enforced() && ! $open;
        $percent = $unlimited || $limit <= 0 ? 0 : (int) min(100, floor($used / $limit * 100));
        $warn = (int) config('deepseek.quota.warn_percent', 80);
        $resets = $now->copy()->startOfMonth()->addMonth();

        return [
            'company_id' => $companyId,
            'period' => $period,
            'limit' => $limit,
            'used' => round($used, 2),
            'remaining' => $open ? -1.0 : round(max(0.0, $limit - $used), 2),
            'percent' => $percent,
            'unlimited' => $unlimited,
            'in_plan' => $unlimited || $b['overage'] || $limit > 0,
            'enforced' => $enforced,
            'warn' => ! $unlimited && $limit > 0 && $percent >= $warn,
            'exhausted' => ! $unlimited && $limit > 0 && $used >= $limit,
            'resets_at' => $resets->toDateString(),
            'resets_at_label' => $resets->format('n 月 j 日'),
            'tokens_per_point' => $this->points->tokensPerPoint(),
            'plan_id' => null,
            'plan_available' => true,
            'scenes' => $withScenes ? $this->byScene($companyId, $period) : [],
            'source' => 'billing',
            'overage_enabled' => $b['overage'],
            'edition' => $b['edition'],
            'meter' => $b['meter'],
        ];
    }

    /**
     * billing 口径的「额度不够」：402 QUOTA_EXCEEDED，形状同 billing（前端统一弹「额度不足」）。
     *
     * @param  array<string, mixed>  $summary
     */
    private function billingExceeded(array $summary, float $need): QuotaException
    {
        $meter = (array) ($summary['meter'] ?? []);
        $meter['limit'] = $summary['limit'];
        $meter['used'] = $summary['used'];

        return QuotaException::fromBilling(BillingDenied::quotaExceeded(AiBilling::METER_POINTS, $meter, max(1.0, $need)), $summary);
    }

    /**
     * 动作开始前判额。$need = 这个动作要求的最低余额（点），0 表示只要还有余额就行。
     *
     * @throws QuotaException
     */
    public function assertAvailable(int $companyId, float $need = 0.0): array
    {
        $summary = $this->summary($companyId);
        if (! $summary['enforced']) {
            return $summary;
        }
        $billing = ($summary['source'] ?? 'plan') === 'billing';
        if ($summary['limit'] <= 0) {
            throw $billing ? $this->billingExceeded($summary, $need) : QuotaException::notInPlan($summary);
        }
        $remaining = (float) $summary['remaining'];
        if ($remaining <= 0 || ($need > 0 && $remaining < $need)) {
            throw $billing ? $this->billingExceeded($summary, $need) : QuotaException::exceeded($summary, $need);
        }

        return $summary;
    }

    /**
     * 门禁处的判额 + 预占（审计 Z-118）：在企业级锁里用「上限 − 已用 − 别的动作的预占」判断，
     * 放行就把这次动作的预估点数记成预占，随后的真实用量会把它冲掉。
     *
     * @param  float  $need  起步余额（点），0 = 只要还有余额就行
     * @param  float  $reserve  预占点数；不传 = 取 $need，$need 也为 0 时按配置的默认预估
     * @param  string|null  $actionKey  同一动作的标识：重复提交只占一笔
     * @param  int  $userId  发起人：限制单个用户的在途预占笔数；传 $reserve = 0.0 则只判额不预占
     * @param  string  $scene  场景：billing 问不到时据此分大任务（拒）和小操作（放行）
     * @param  string|null  $runKey  这一次运行的标识（billing 预留的幂等键）：同一次运行的重试传同一个值；不传每次随机
     *
     * @throws QuotaException
     */
    public function admit(int $companyId, float $need = 0.0, ?float $reserve = null, ?string $actionKey = null, int $userId = 0, string $scene = UsageContext::SCENE_OTHER, ?string $runKey = null, bool $softReserve = false): array
    {
        if ($this->billing->enabled() && $this->enforced()) {
            $fromBilling = $this->billing->points($companyId);
            if ($fromBilling !== null) {
                return $this->admitViaBilling($companyId, $fromBilling, $need, $reserve, $actionKey, $userId, $scene, $runKey, $softReserve);
            }
            // billing 问不到（D11）：大任务拒，小操作走下面的老逻辑
            if (AiBilling::isBig($scene)) {
                throw QuotaException::fromBilling(BillingDenied::unavailable());
            }
        }

        $summary = $this->summary($companyId);
        if (! $summary['enforced']) {
            return $summary;
        }
        if ($summary['limit'] <= 0) {
            throw QuotaException::notInPlan($summary);
        }

        $reserve ??= $need > 0 ? $need : max(0.0, (float) config('deepseek.quota.reserve.default_points', 1));
        $ttl = (int) config('deepseek.quota.reserve.ttl_seconds', 900);
        $period = $summary['period'];

        $reservationId = $this->reservations->guarded($companyId, $ttl, function (float $reserved) use ($companyId, $period, $summary, $need, $reserve): float {
            // 锁里重新读账本（绕开 30 秒缓存），别的进程刚记的账要算进来
            Cache::forget(self::usedCacheKey($companyId, $period));
            $used = $this->used($companyId, $period);
            $remaining = max(0.0, (float) $summary['limit'] - $used);
            $free = $remaining - $reserved;

            if ($remaining <= 0 || $free <= 0 || ($need > 0 && $free < $need)) {
                $view = $summary;
                $view['used'] = round($used, 2);
                $view['remaining'] = round(max(0.0, $free), 2);
                $view['reserved'] = round($reserved, 2);
                throw QuotaException::exceeded($view, $need);
            }

            // 预占不超过真正空着的额度：余额只剩一点时仍然放行（need=0 的语义），只是把剩下的占满
            return min($reserve, $free);
        }, $actionKey, $userId);

        // 这次新放的预占的 id（没放则为 null）：调用方在动作没成时凭它精确撤销
        return $summary + ['reservation_id' => $reservationId];
    }

    /**
     * @param  array{exempt: bool, unlimited: bool, overage: bool, limit: float, used: float, edition: ?string, meter: array<string, mixed>}  $b
     * @return array<string, mixed>
     *
     * @throws QuotaException
     */
    private function admitViaBilling(int $companyId, array $b, float $need, ?float $reserve, ?string $actionKey, int $userId, string $scene, ?string $runKey = null, bool $softReserve = false): array
    {
        $summary = $this->billingSummary($companyId, $b, false);
        if ($b['unlimited']) {
            return $summary + ['reservation_id' => null];
        }
        // 单次上限：起步就要超过上限的动作不放（CAP）
        $this->billing->assertRunCap($companyId, 0.0, $need);
        if ($summary['enforced']) {
            $remaining = (float) $summary['remaining'];
            if ($summary['limit'] <= 0 || $remaining <= 0 || ($need > 0 && $remaining < $need)) {
                throw $this->billingExceeded($summary, $need);
            }
        }
        if ($reserve === 0.0) {
            return $summary + ['reservation_id' => null];
        }
        // 软预占（流水线按预估冻结，product/45 S7）：能占多少占多少，不因为预估比余额大就拒；
        // 余额续用 / 钱包这类不判额的，照老办法只占起步余额，不去 billing 那边试一笔大的
        if ($softReserve && $reserve !== null) {
            $reserve = $summary['enforced'] ? max($need, min($reserve, (float) $summary['remaining'])) : null;
        }

        $reserve ??= $need > 0 ? $need : max(0.0, (float) config('deepseek.quota.reserve.default_points', 1));
        $ttl = (int) config('deepseek.quota.reserve.ttl_seconds', 900);
        $reservationId = $this->reservations->guarded($companyId, $ttl, function () use ($companyId, $reserve, $ttl, $userId, $scene, $runKey): array {
            // billing 判额（含余额续用、钱包余额），不够 402 原样透传。幂等键按这一次运行取（$runKey），不按动作 / 时间桶
            $billingId = $this->billing->reserve($companyId, $reserve, $runKey, $ttl, $userId, $scene);

            return ['p' => $reserve, 'b' => $billingId];
        }, $actionKey, $userId);

        return $summary + ['reservation_id' => $reservationId];
    }

    public function used(int $companyId, ?string $period = null): float
    {
        $period ??= self::period(Carbon::now());

        return (float) Cache::remember(self::usedCacheKey($companyId, $period), self::USED_TTL, static function () use ($companyId, $period): float {
            return (float) AiUsageLedger::query()
                ->where('company_id', $companyId)
                ->where('period', $period)
                ->sum('points');
        });
    }

    /** @return array<string, float> 场景 → 点数 */
    public function byScene(int $companyId, ?string $period = null): array
    {
        $period ??= self::period(Carbon::now());
        $rows = AiUsageLedger::query()
            ->select('scene', DB::raw('SUM(points) as points'), DB::raw('COUNT(*) as calls'))
            ->where('company_id', $companyId)
            ->where('period', $period)
            ->groupBy('scene')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row->scene] = round((float) $row->points, 2);
        }
        arsort($out);

        return $out;
    }

    /**
     * 最近 N 个月的月度汇总（企业管理员「AI 用量」用）。
     *
     * @return list<array{period:string, points:float, calls:int}>
     */
    public function months(int $companyId, int $count = 6): array
    {
        $count = max(1, min(24, $count));
        $from = Carbon::now()->startOfMonth()->subMonths($count - 1);
        $rows = AiUsageLedger::query()
            ->select('period', DB::raw('SUM(points) as points'), DB::raw('COUNT(*) as calls'))
            ->where('company_id', $companyId)
            ->where('period', '>=', self::period($from))
            ->groupBy('period')
            ->orderBy('period')
            ->get();

        return $rows->map(static fn ($r): array => [
            'period' => (string) $r->period,
            'points' => round((float) $r->points, 2),
            'calls' => (int) $r->calls,
        ])->values()->all();
    }

    public static function period(CarbonInterface $at): string
    {
        return $at->format('Y-m');
    }

    public static function usedCacheKey(int $companyId, string $period): string
    {
        return "ai_quota:used:{$companyId}:{$period}";
    }
}
