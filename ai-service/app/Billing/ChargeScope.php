<?php

namespace App\Billing;

use App\Models\AiUsageLedger;
use App\Support\Billing\BillingClient;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 没做成的一点都不扣（扩展中心第一期，契约 product/76 第 4.3 节）。
 *
 * billing-service 没有「冲回」接口，交上去的用量退不回来。所以一件事做完之前，这期间的账先留在手里：
 *   做成了   → 照常交给 billing（算力点按账本行交，按次的提交预留）；
 *   没做成   → 预留释放、不交 billing；本地账本给每一行补一笔等额负数，原记录不删。
 * 可以嵌套：里层没做成只退里层的，里层做成了等外层一起定。
 * 总开关（extensions.enabled）关着时等于直接执行，记账和以前一样。
 */
final class ChargeScope
{
    /** @var list<self> */
    private static array $stack = [];

    /** @var list<AiUsageLedger> */
    private array $rows = [];

    /** @var list<array{0: Closure, 1: Closure}> 做成了怎么办、没做成怎么办 */
    private array $pending = [];

    private function __construct() {}

    /**
     * @template T
     *
     * @param  Closure(): T  $work  调模型、校验、存库都放进来；没做成就抛异常
     * @param  bool  $always  不看总开关（AI 问数带编号的那种要用：没做成退掉，同一个编号重做时不收两次）
     * @return T
     */
    public static function guard(Closure $work, bool $always = false): mixed
    {
        if (! $always && ! (bool) config('extensions.enabled', false)) {
            return $work();
        }
        $scope = new self;
        self::$stack[] = $scope;
        try {
            $out = $work();
        } catch (Throwable $e) {
            array_pop(self::$stack);
            $scope->revert();

            throw $e;
        }
        array_pop(self::$stack);
        $outer = self::current();
        if ($outer !== null) {
            $outer->rows = [...$outer->rows, ...$scope->rows];
            $outer->pending = [...$outer->pending, ...$scope->pending];
        } else {
            $scope->settle();
        }

        return $out;
    }

    private static function current(): ?self
    {
        return self::$stack === [] ? null : self::$stack[array_key_last(self::$stack)];
    }

    /** 账本落了一行（AiBilling::ledgerCreated 调）：在一件没做完的事里就先留着，返回 true = 现在别交 billing */
    public static function capture(AiUsageLedger $row): bool
    {
        $scope = self::current();
        if ($scope === null || (float) $row->points <= 0) {
            return false;
        }
        $scope->rows[] = $row;

        return true;
    }

    /** 自己先冻结、再结算或退回的（隐患识别）：没在做一件事时立刻结算 */
    public static function later(Closure $settle, Closure $revert): void
    {
        $scope = self::current();
        if ($scope === null) {
            $settle();

            return;
        }
        $scope->pending[] = [$settle, $revert];
    }

    /**
     * 和 BillingClient::metered 一样先预留再干活，区别是提交要等整件事做成。
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @param  array{ref_type?: string, ref_id?: int|string, detail?: array<string, mixed>}  $extra
     * @return T
     */
    public static function metered(BillingClient $billing, int $companyId, string $meter, float $qty, string $key, Closure $work, bool $big = false, int $userId = 0, array $extra = []): mixed
    {
        if (self::current() === null) {
            return $billing->metered($companyId, $meter, $qty, $key, $work, $big, $userId, $extra);
        }
        $reservation = $billing->reserve($companyId, $meter, $qty, $key, (int) config('billing.reserve_ttl', 1800), $userId, $big);
        try {
            $out = $work();
        } catch (Throwable $e) {
            $billing->release($companyId, $reservation, $userId);

            throw $e;
        }
        self::later(
            static fn () => $billing->commit($companyId, $meter, $qty, $key, $extra, $reservation, $userId),
            static fn () => $billing->release($companyId, $reservation, $userId),
        );

        return $out;
    }

    private function settle(): void
    {
        foreach ($this->rows as $row) {
            app(AiBilling::class)->ledgerCreated($row);
        }
        foreach ($this->pending as [$settle]) {
            self::quietly($settle, 'settle');
        }
    }

    private function revert(): void
    {
        foreach ($this->pending as [, $revert]) {
            self::quietly($revert, 'revert');
        }
        self::quietly(fn () => self::refund($this->rows), 'refund');
        // 点数模式按「这次花了多少」决定要不要扣，退掉的不能再算进去
        app(UsageContext::class)->giveBack(array_sum(array_map(static fn (AiUsageLedger $r): float => (float) $r->points, $this->rows)));
    }

    /** 某件事在本地账本上记过的全部冲回（任务超时、进程断掉以后收尾用）。重复执行不会多退 */
    public static function refundRef(string $refType, int $refId): void
    {
        if (! (bool) config('extensions.enabled', false) || $refId <= 0) {
            return;
        }
        self::quietly(static fn () => self::refund(
            AiUsageLedger::query()->where('ref_type', $refType)->where('ref_id', $refId)->where('points', '>', 0)->get()->all(),
        ), 'refund');
    }

    /** @param  iterable<AiUsageLedger>  $rows */
    private static function refund(iterable $rows): void
    {
        foreach ($rows as $row) {
            DB::transaction(static function () use ($row): void {
                // 锁住原来那一行再看有没有退过：两边同时来也只退一次
                if (AiUsageLedger::query()->whereKey($row->id)->lockForUpdate()->first() === null) {
                    return;
                }
                $mark = mb_substr((string) $row->model, 0, 40).' 冲回#'.$row->id;
                if (AiUsageLedger::query()->where('company_id', $row->company_id)->where('period', $row->period)->where('model', $mark)->exists()) {
                    return;
                }
                AiUsageLedger::query()->create([
                    'company_id' => $row->company_id, 'user_id' => $row->user_id, 'period' => $row->period, 'scene' => $row->scene,
                    'ref_type' => $row->ref_type, 'ref_id' => $row->ref_id, 'model' => $mark,
                    'prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0, 'cache_hit_tokens' => 0,
                    'multiplier' => $row->multiplier, 'points' => -1 * (float) $row->points, 'created_at' => now(),
                ]);
            });
            Cache::forget(QuotaService::usedCacheKey((int) $row->company_id, (string) $row->period));
        }
    }

    private static function quietly(Closure $do, string $step): void
    {
        try {
            $do();
        } catch (Throwable $e) {
            Log::error('ai.charge_scope.'.$step.'_failed', ['error' => \App\Tools\Runtime\ErrorText::log($e, 200)]);
        }
    }
}
