<?php

namespace App\Billing;

use App\Models\AiGenSession;
use App\Models\AiUsageLedger;
use App\Support\Billing\BillingClient;
use App\Support\Billing\BillingDenied;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * ai-service 和 billing-service 之间的那层（契约 §3 / §7 B 包）。
 *
 *  - 算力点（ai_points）：账本照旧在本服务（ai_usage_ledger，给明细、分场景、hardsys / page-service 回报都用它），
 *    每落一行账就按「ai-service:ledger:{行号}」这个幂等键交给 billing（AiUsageLedger::created 钩子），
 *    所以本服务自己的调用和 page-service 经 POST /internal/usage 回报的调用都只在这里交一次（写死系统的不交，D3）——
 *    page-service 不再直接向 billing 交 ai_points，避免记两遍。
 *  - 判额：额度、已用、能不能超额续用都以 billing 的权益快照为准（QuotaService 读这里），预留交给 billing /reserve。
 *  - 单次上限（ai_run_max_points，CAP）：一次请求 / 一个队列任务里累计的点数到了上限，下一次模型调用前拒。
 *  - 同时运行的生成任务（ai_concurrent_runs，RATE）：流水线开工时占槽位，任务结束还。
 *  - 功能开关：f_ai_studio / f_ai_insight / f_ai_tools 管写操作和花钱的操作（PlanGate 里查）。
 */
final class AiBilling
{
    public const METER_POINTS = 'ai_points';

    public const METER_RUN_CAP = 'ai_run_max_points';

    public const METER_CONCURRENT = 'ai_concurrent_runs';

    /** 大任务（D11：billing 不可用时拒绝）；其余场景（问数、对话、小工具）算小操作，放行并记待补账 */
    public const BIG_SCENES = [
        UsageContext::SCENE_GENERATE,
        UsageContext::SCENE_MODIFY,
        UsageContext::SCENE_DEMO,
        UsageContext::SCENE_EXPERT,
        UsageContext::SCENE_REPORT,
    ];

    /** 路由模板前缀 → 功能开关（契约 §3 功能开关表） */
    public const FEATURES = [
        'sessions' => 'f_ai_studio',
        'systems' => 'f_ai_studio',
        'experts' => 'f_ai_studio',
        'acl' => 'f_ai_studio',
        'insight' => 'f_ai_insight',
        'tools' => 'f_ai_tools',
    ];

    public function __construct(private readonly BillingClient $billing) {}

    public function client(): BillingClient
    {
        return $this->billing;
    }

    public function enabled(): bool
    {
        return $this->billing->enabled();
    }

    public static function isBig(string $scene): bool
    {
        return in_array($scene, self::BIG_SCENES, true);
    }

    /** 这条路由（模板，如 tools/{*}/run）归哪个功能开关；不归任何开关回 null */
    public static function featureOf(string $rel): ?string
    {
        $head = explode('/', $rel, 2)[0];

        return self::FEATURES[$head] ?? null;
    }

    /**
     * 权益快照里的算力点视图。问不到 / 没开回 null（调用方回到接入前的老逻辑）。
     *
     * @return array{exempt: bool, unlimited: bool, overage: bool, limit: float, used: float, edition: ?string, meter: array<string, mixed>}|null
     */
    public function points(int $companyId, bool $fresh = false): ?array
    {
        $snap = $this->billing->entitlements($companyId, $fresh);
        if ($snap === null) {
            return null;
        }
        $meter = BillingClient::meter($snap, self::METER_POINTS) ?? [];
        $limit = is_numeric($meter['limit'] ?? null) ? (float) $meter['limit'] : -1.0;
        $exempt = BillingClient::unrestricted($snap);

        return [
            'exempt' => $exempt,
            'unlimited' => $exempt || $limit < 0,
            'overage' => ! empty($snap['overage_enabled']),
            'limit' => $limit,
            'used' => is_numeric($meter['used'] ?? null) ? (float) $meter['used'] : 0.0,
            'edition' => isset($snap['edition']) ? (string) $snap['edition'] : null,
            'meter' => $meter + ['name' => $meter['name'] ?? '算力点', 'unit' => $meter['unit'] ?? '点'],
        ];
    }

    /**
     * 门禁处向 billing 预留算力点。幂等键按「这一次运行」取（$runKey：同一次运行的重试带同一个值），
     * 不再按时间桶取——同一个人 15 分钟内第二次跑同一个工具，旧键对应的预留早已提交 / 释放，billing 会跳过余额检查（复核 P1-5）。
     * 没给 $runKey 就每次随机一个。billing 对用过的键回 409 时，BillingClient 会换新键重试一次。
     *
     * @throws QuotaException billing 拒绝（原样）或大任务碰上 billing 不可用（503）
     */
    public function reserve(int $companyId, float $points, ?string $runKey, int $ttl, int $userId, string $scene): ?string
    {
        $key = 'ai-gate:'.$companyId.':'.($runKey !== null && $runKey !== '' ? $runKey : (string) Str::ulid());
        try {
            return $this->billing->reserve($companyId, self::METER_POINTS, $points, $key, $ttl, $userId, self::isBig($scene));
        } catch (BillingDenied $e) {
            throw QuotaException::fromBilling($e);
        }
    }

    /** 用量 / 预占变了：丢掉缓存的权益快照，下一次读额度去 billing 拿新数（RT4-6） */
    public function forget(int $companyId): void
    {
        if ($companyId > 0) {
            $this->billing->forget($companyId);
        }
    }

    public function release(int $companyId, ?string $reservationId): void
    {
        try {
            $this->billing->release($companyId, $reservationId);
        } catch (Throwable $e) {
            Log::warning('ai.billing.release_failed', ['company_id' => $companyId, 'error' => $e->getMessage()]);
        }
    }

    /** 落了一行账：交给 billing（不可用时进待补账）。绝不能把记账 / 生成打断：任何异常只记日志。 */
    public function ledgerCreated(AiUsageLedger $row): void
    {
        if (! $this->billing->enabled() || (int) $row->company_id <= 0 || (float) $row->points <= 0) {
            return;
        }
        // 写死系统一期不进套餐、不计量（契约 D3）：它经 /internal/usage 回报的用量只留在本地账本
        if (str_starts_with((string) $row->scene, 'hardsys_')) {
            return;
        }
        $extra = [
            'ref_type' => $row->ref_type ?? $row->scene,
            'ref_id' => $row->ref_id,
            'detail' => ['scene' => $row->scene, 'model' => $row->model, 'tokens' => (int) $row->total_tokens, 'period' => $row->period],
        ];
        // 这次用量冲了哪几笔预占（UsageRecorder 放的）：分开记，每份带上预留号、从预留里扣（keep_reservation：预留还剩的继续占着）。
        // 不带预留号时 billing 会把这次用量记进已用、预留却原样占着，同一份点数算两遍，后面补占就会被误拒（RT4-2 复测）
        $context = UsageContext::current();
        $parts = $context->companyId() === (int) $row->company_id ? ($context->takeCommitParts() ?? []) : [];
        $pieces = [];
        $covered = 0.0;
        foreach ($parts as $part) {
            if (! empty($part['b']) && (float) $part['p'] > 0) {
                $pieces[] = [(float) $part['p'], (string) $part['b']];
                $covered += (float) $part['p'];
            }
        }
        $rest = round((float) $row->points - $covered, 4);
        if ($rest > 0 || $pieces === []) {
            $pieces[] = [max($rest, 0.0), null];
        }
        foreach ($pieces as $n => [$qty, $reservationId]) {
            if ($qty <= 0) {
                continue;
            }
            try {
                // 第一份沿用老的幂等键（ledger:编号），重试时不会重复记
                $this->billing->commit((int) $row->company_id, self::METER_POINTS, $qty, 'ledger:'.$row->id.($n === 0 ? '' : ':'.$n), $extra + ($reservationId !== null ? ['keep_reservation' => true] : []), $reservationId, (int) ($row->user_id ?? 0));
            } catch (Throwable $e) {
                Log::error('ai.billing.commit_failed', ['ledger_id' => $row->id, 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * 单次 AI 任务上限（CAP）。$spent = 本次请求 / 任务到目前已经花的点；$need = 这次动作起步要的点。
     *
     * @throws QuotaException
     */
    public function assertRunCap(int $companyId, float $spent, float $need = 0.0): void
    {
        $cap = $this->billing->limit($companyId, self::METER_RUN_CAP);
        if ($cap === null || $cap < 0) {
            return;
        }
        // 已经花到上限，或者这次动作起步就要超过上限
        if (! (($spent > 0 && $spent >= $cap) || $need > $cap)) {
            return;
        }
        $meter = BillingClient::meter($this->billing->entitlements($companyId), self::METER_RUN_CAP) ?? [];
        throw QuotaException::fromBilling(BillingDenied::quotaExceeded(self::METER_RUN_CAP, $meter + [
            'name' => $meter['name'] ?? '单次 AI 任务最多消耗', 'unit' => $meter['unit'] ?? '点', 'limit' => $cap, 'used' => round($spent, 2),
        ], round(max($need, 1.0), 2)));
    }

    /** 流水线这类生成任务的并发槽位键（同一个会话只占一个） */
    public static function runSlot(int $sessionId): string
    {
        return 'gen-session:'.$sessionId;
    }

    /**
     * 生成任务开工：占一个 ai_concurrent_runs 槽位（满了 409 原样透传，billing 不可用时按大任务拒）。
     *
     * @throws BillingDenied
     */
    public function acquireRun(int $companyId, int $sessionId, int $userId): bool
    {
        return $this->billing->acquire($companyId, self::METER_CONCURRENT, self::runSlot($sessionId), (int) config('billing.run_slot_ttl', 1800), $userId, true);
    }

    /** 生成任务结束（成功、失败、超时都走）：还槽位 */
    public function releaseRun(int $sessionId): void
    {
        if (! $this->billing->enabled()) {
            return;
        }
        try {
            $companyId = (int) AiGenSession::query()->whereKey($sessionId)->value('company_id');
            $this->billing->releaseSlot($companyId, self::METER_CONCURRENT, self::runSlot($sessionId));
        } catch (Throwable $e) {
            Log::warning('ai.billing.release_slot_failed', ['session_id' => $sessionId, 'error' => $e->getMessage()]);
        }
    }
}
