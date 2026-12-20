<?php

namespace App\Billing;

use App\Billing\Support\BillingException;
use App\Billing\Support\ProvisionPendingException;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 订阅：每家企业一行当前订阅（subscriptions），变化写 subscription_logs，并把 upstream_sync_status 置为 PENDING，
 * 由 UpstreamSync 写回上游（§6）。
 *
 * 生命周期（§4）：到期后 7 天宽限照常可用 → 宽限期满回落免费版；降级在本期到期时生效；试用到期直接回免费版（不给宽限）。
 * 读的时候顺手推进（lazy），billing:lifecycle 每天再兜一遍，两边走同一个 advance()，条件在锁里重查，所以重复执行无害。
 */
class SubscriptionService
{
    /** 这些来源的订阅是「订单买来的」，升级时才有抵扣；其余（平台指派、试用、存量迁移、回落免费、自动开通）抵扣为 0 */
    public const PAID_SOURCES = ['ORDER', 'DOWNGRADE'];

    public function __construct(
        private readonly Catalog $catalog,
        private readonly CompanyRegistry $companies,
    ) {}

    /**
     * 当前订阅（必要时推进生命周期；没有订阅时自动开免费版，D4）。平台 / 身份桥企业不要调这里。
     */
    public function current(int $companyId): object
    {
        $sub = DB::table('subscriptions')->where('company_id', $companyId)->first();
        if ($sub === null) {
            $sub = $this->createFree($companyId);
        }
        if ($this->needsAdvance($sub)) {
            $sub = DB::transaction(fn () => $this->advance($companyId));
        }

        return $sub;
    }

    public function find(int $companyId): ?object
    {
        return DB::table('subscriptions')->where('company_id', $companyId)->first();
    }

    /**
     * 首次被问到、本地没有订阅：D4 说开免费版。但复核 P1-3：上游还在 UNLIMITED(100) 上的企业（迁移没跑 / 之后用
     * 06-account.sh 新建的）开了 FREE 就会被 UpstreamSync 写回上游降级。所以先问 company-service：
     *   - 上游是 UNLIMITED → 开 INTERNAL（和 billing:migrate-existing 一样，source=MIGRATION，上游已同步）；
     *   - 问不到 → 不落库，抛 ProvisionPendingException（本次按豁免，下次再问）；
     *   - 其他 → 开 FREE。
     */
    private function createFree(int $companyId): object
    {
        if (config('billing.auto_provision_check_upstream')) {
            $snap = $this->companies->upstreamSnapshot($companyId);
            if ($snap === null) {
                throw new ProvisionPendingException;
            }
            if (CompanyRegistry::isUnlimitedUpstreamPlan($snap)) {
                $planId = (int) ($snap['plan_id'] ?? 0) ?: null;

                return $this->insertRow($companyId, 'INTERNAL', 'MIGRATION', 'OK', $planId, '首次查询：上游是无限套餐，开内部无限版');
            }
        }

        return $this->insertRow($companyId, 'FREE', 'AUTO_FREE', 'PENDING', null, '首次查询自动开通免费版');
    }

    /** 建一行订阅（永不过期）。并发时靠 company_id 唯一索引兜底，返回已有的那一行。 */
    private function insertRow(int $companyId, string $editionCode, string $source, string $syncStatus, ?int $upstreamPlanId, string $remark): object
    {
        $edition = $this->catalog->editionOrFail($editionCode);
        $now = now();
        try {
            DB::transaction(function () use ($companyId, $edition, $now, $source, $syncStatus, $upstreamPlanId, $remark): void {
                DB::table('subscriptions')->insert([
                    'company_id' => $companyId,
                    'edition_code' => $edition->code,
                    'edition_version' => (int) $edition->version,
                    'status' => 'ACTIVE',
                    'started_at' => $now,
                    'source' => $source,
                    'revision' => 1,
                    'upstream_plan_id' => $upstreamPlanId,
                    'upstream_sync_status' => $syncStatus,
                    'upstream_synced_at' => $syncStatus === 'OK' ? $now : null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $this->log($companyId, $source, null, $edition->code, null, null, null, 0, $remark);
            });
        } catch (QueryException $e) {
            // 并发的另一个请求已经建好了（company_id 唯一），直接读
        }

        return DB::table('subscriptions')->where('company_id', $companyId)->first();
    }

    public function needsAdvance(object $sub): bool
    {
        if ($sub->expires_at === null) {
            return false;
        }
        $now = now();
        $expires = Carbon::parse($sub->expires_at);
        if ($now->lt($expires)) {
            return false;
        }
        if ($sub->pending_edition_code || $sub->is_trial) {
            return true;
        }
        if ($sub->grace_ends_at !== null && $now->gte(Carbon::parse($sub->grace_ends_at))) {
            return true;
        }

        return $sub->status !== 'GRACE';
    }

    /**
     * 推进生命周期。调用方要开事务。返回推进后的行。
     */
    public function advance(int $companyId): object
    {
        $sub = DB::table('subscriptions')->where('company_id', $companyId)->lockForUpdate()->first();
        if ($sub === null || ! $this->needsAdvance($sub)) {
            return $sub;
        }
        $now = now();
        $expires = Carbon::parse($sub->expires_at);

        if ($sub->pending_edition_code) {
            // 降级：本期到期后生效，新一期从原到期日接着算
            $target = $this->catalog->editionOrFail((string) $sub->pending_edition_code);
            $months = (int) $sub->pending_months;
            $newExpires = ($target->code === 'FREE' || $months <= 0) ? null : $expires->copy()->addMonthsNoOverflow($months);
            $this->apply($sub, [
                'edition_code' => $target->code,
                'edition_version' => (int) $target->version,
                'cycle' => $newExpires === null ? null : $sub->pending_cycle,
                'status' => 'ACTIVE',
                'is_trial' => false,
                'started_at' => $expires,
                'expires_at' => $newExpires,
                'grace_ends_at' => $newExpires?->copy()->addDays((int) config('billing.grace_days')),
                'source' => 'DOWNGRADE',
                'last_order_no' => $sub->pending_order_no,
            ], 'DOWNGRADE_APPLIED', $sub->pending_order_no, 0, '降级在到期日生效');

            $sub = DB::table('subscriptions')->where('company_id', $companyId)->first();

            return $this->needsAdvance($sub) ? $this->advance($companyId) : $sub;
        }

        $graceOver = $sub->grace_ends_at === null || $now->gte(Carbon::parse($sub->grace_ends_at));
        if ($sub->is_trial || $graceOver) {
            $this->fallToFree($sub, $sub->is_trial ? '试用到期，回落免费版' : '宽限期满，回落免费版');
        } elseif ($sub->status !== 'GRACE') {
            DB::table('subscriptions')->where('id', $sub->id)->update(['status' => 'GRACE', 'updated_at' => $now]);
            $this->log($companyId, 'GRACE', $sub->edition_code, $sub->edition_code, $sub->expires_at, $sub->expires_at, null, 0, '已到期，进入宽限期');
        }

        return DB::table('subscriptions')->where('company_id', $companyId)->first();
    }

    /** 订单退款收回套餐：立即回免费版（S13-5，调用方在事务里并锁了这一行） */
    public function refundToFree(object $sub, string $orderNo, int $operator): void
    {
        $this->fallToFree($sub, '订单 '.$orderNo.' 退款，回到免费版', 'ORDER_REFUND', $orderNo, $operator);
    }

    private function fallToFree(object $sub, string $remark, string $action = 'FALLBACK_FREE', ?string $orderNo = null, int $operator = 0): void
    {
        $free = $this->catalog->editionOrFail('FREE');
        $this->apply($sub, [
            'edition_code' => 'FREE',
            'edition_version' => (int) $free->version,
            'cycle' => null,
            'status' => 'ACTIVE',
            'is_trial' => false,
            'started_at' => now(),
            'expires_at' => null,
            'grace_ends_at' => null,
            'source' => 'FALLBACK_FREE',
        ], $action, $orderNo, $operator, $remark);
    }

    /**
     * 改订阅（调用方在事务里，最好已经锁了这一行）。revision +1、清掉待生效降级（除非 $changes 里显式给了）、
     * 标记待同步上游、写日志。
     *
     * @param  array<string, mixed>  $changes
     */
    public function apply(object $sub, array $changes, string $action, ?string $orderNo, int $operator, ?string $remark): void
    {
        $defaults = [
            'pending_edition_code' => null,
            'pending_cycle' => null,
            'pending_months' => 0,
            'pending_order_no' => null,
        ];
        $row = array_merge($defaults, $changes, [
            'revision' => (int) $sub->revision + 1,
            'upstream_sync_status' => 'PENDING',
            'upstream_sync_error' => null,
            'updated_at' => now(),
        ]);
        DB::table('subscriptions')->where('id', $sub->id)->update($row);
        // 不是订单买来的（平台指派 / 试用 / 回落免费 / 迁移）：之前订单覆盖的时间作废，升级不再抵扣（复核 P1-1）
        if (isset($changes['source']) && ! in_array($changes['source'], self::PAID_SOURCES, true)) {
            $this->voidPeriods((int) $sub->company_id, $changes['source']);
        }
        $this->log(
            (int) $sub->company_id,
            $action,
            $sub->edition_code,
            (string) ($changes['edition_code'] ?? $sub->edition_code),
            $sub->expires_at,
            array_key_exists('expires_at', $changes) ? $changes['expires_at'] : $sub->expires_at,
            $orderNo,
            $operator,
            $remark,
        );
    }

    // ---------------- 已付时间段（升级抵扣只按实付算，复核 P1-1） ----------------

    public function addPeriod(int $companyId, ?string $orderNo, string $editionCode, mixed $startsAt, mixed $endsAt, int $paidCents): void
    {
        $start = Carbon::parse($startsAt);
        $end = Carbon::parse($endsAt);
        if ($paidCents <= 0 || ! $end->gt($start)) {
            return;
        }
        DB::table('subscription_periods')->insert([
            'company_id' => $companyId, 'order_no' => $orderNo, 'edition_code' => $editionCode,
            'starts_at' => $start, 'ends_at' => $end, 'paid_cents' => $paidCents,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function voidPeriods(int $companyId, string $reason): void
    {
        DB::table('subscription_periods')->where('company_id', $companyId)->whereNull('voided_at')
            ->update(['voided_at' => now(), 'void_reason' => mb_substr($reason, 0, 64), 'updated_at' => now()]);
    }

    /**
     * 当前版本还没用掉的实付：每一段 实付 × 剩余时长 / 段长（向下取整到分，按秒算）。
     * 只算和当前版本相同、没作废的段；当前订阅不是订单买来的直接 0。
     *
     * @return array{credit_cents:int, periods:list<array<string, mixed>>}
     */
    public function unusedPaid(object $sub): array
    {
        if (! in_array((string) $sub->source, self::PAID_SOURCES, true) || $sub->is_trial || $sub->expires_at === null) {
            return ['credit_cents' => 0, 'periods' => []];
        }
        $now = now();
        $subEnd = Carbon::parse($sub->expires_at);
        $credit = 0;
        $detail = [];
        $rows = DB::table('subscription_periods')->where('company_id', $sub->company_id)->whereNull('voided_at')
            ->where('edition_code', $sub->edition_code)->where('ends_at', '>', $now)->orderBy('starts_at')->get();
        foreach ($rows as $p) {
            $start = Carbon::parse($p->starts_at);
            $end = Carbon::parse($p->ends_at)->min($subEnd);
            $total = max(1, (int) $start->diffInSeconds(Carbon::parse($p->ends_at), false));
            $from = $start->max($now);
            $remain = max(0, (int) $from->diffInSeconds($end, false));
            $value = intdiv((int) $p->paid_cents * min($remain, $total), $total);
            $credit += $value;
            $detail[] = [
                'order_no' => $p->order_no, 'paid_cents' => (int) $p->paid_cents,
                'starts_at' => $start->toIso8601String(), 'ends_at' => Carbon::parse($p->ends_at)->toIso8601String(),
                'remaining_value_cents' => $value,
            ];
        }

        return ['credit_cents' => $credit, 'periods' => $detail];
    }

    /**
     * 平台直接指派（含 INTERNAL）。expires_at 为 null = 永不过期。
     */
    public function assign(int $companyId, string $editionCode, ?CarbonInterface $expiresAt, ?string $cycle, int $operator, ?string $remark, string $source = 'ADMIN_ASSIGN'): object
    {
        $edition = $this->catalog->editionOrFail($editionCode);
        if ($expiresAt !== null && $expiresAt->lte(now())) {
            throw BillingException::invalid('INVALID_EXPIRES_AT', '到期时间必须晚于现在');
        }
        Support\Limits::date($expiresAt, '到期时间');
        if ($editionCode === 'FREE' || $editionCode === 'INTERNAL') {
            $expiresAt = $editionCode === 'FREE' ? null : $expiresAt;
        }

        return DB::transaction(function () use ($companyId, $edition, $expiresAt, $cycle, $operator, $remark, $source) {
            // 平台指派不需要先问上游（指派本身就是明确的决定）：没有订阅行就先建一行免费版再改
            if ($this->find($companyId) === null) {
                $this->insertRow($companyId, 'FREE', 'AUTO_FREE', 'PENDING', null, '平台指派前补建');
            }
            $this->advanceIfNeeded($companyId);
            $sub = DB::table('subscriptions')->where('company_id', $companyId)->lockForUpdate()->first();
            $changes = [
                'edition_code' => $edition->code,
                'edition_version' => (int) $edition->version,
                'cycle' => $expiresAt === null ? null : $cycle,
                'status' => 'ACTIVE',
                'is_trial' => false,
                'started_at' => now(),
                'expires_at' => $expiresAt,
                'grace_ends_at' => $expiresAt?->copy()->addDays((int) config('billing.grace_days')),
                'source' => $source,
            ];
            // 已付款的到期降级不能被指派静默清掉（复核 P2-3）：保留下来，到新的到期日照常生效，并在返回里提示
            $warnings = [];
            if ($sub->pending_edition_code && $sub->pending_order_no) {
                $changes += [
                    'pending_edition_code' => $sub->pending_edition_code, 'pending_cycle' => $sub->pending_cycle,
                    'pending_months' => (int) $sub->pending_months, 'pending_order_no' => $sub->pending_order_no,
                ];
                $warnings[] = [
                    'code' => 'PENDING_PAID_DOWNGRADE_KEPT',
                    'message' => '这家企业有一笔已付款的到期降级（订单 '.$sub->pending_order_no.' → '.$sub->pending_edition_code.'），已保留，'
                        .($expiresAt === null ? '新指派永不过期，降级不会自动生效，请人工处理（退款或改指派）' : '会在新的到期日生效'),
                    'order_no' => $sub->pending_order_no,
                    'pending_edition_code' => $sub->pending_edition_code,
                ];
            }
            $this->apply($sub, $changes, $source, null, $operator, $remark);
            $row = DB::table('subscriptions')->where('company_id', $companyId)->first();
            $row->warnings = $warnings;

            return $row;
        });
    }

    /** 在调用方的事务里推进生命周期（如果需要） */
    private function advanceIfNeeded(int $companyId): void
    {
        $sub = $this->find($companyId);
        if ($sub !== null && $this->needsAdvance($sub)) {
            $this->advance($companyId);
        }
    }

    public function log(int $companyId, string $action, ?string $from, ?string $to, mixed $fromExpires, mixed $toExpires, ?string $orderNo, int $operator, ?string $remark): void
    {
        DB::table('subscription_logs')->insert([
            'company_id' => $companyId,
            'action' => $action,
            'from_edition' => $from,
            'to_edition' => $to,
            'from_expires_at' => $fromExpires,
            'to_expires_at' => $toExpires,
            'order_no' => $orderNo,
            'operator_user_id' => $operator,
            'remark' => $remark !== null ? mb_substr($remark, 0, 255) : null,
            'created_at' => now(),
        ]);
    }
}
