<?php

namespace App\Modules\Delegation\Services;

use App\Modules\Delegation\Support\GatewayNotifier;
use App\Modules\Delegation\Support\Status;
use App\Support\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 第二批 W4（契约 16「跨包」）：委托状态 / 授权 / 范围 / 设计锁变化时通知网关。真正发请求的是 W2 的 GatewayNotifier
 * （app/Modules/Delegation/Support/GatewayNotifier.php，归 W2，本包只调用）。
 *
 * 为什么要推：网关第一批只靠本地缓存判断「企业有生效委托」（F §5 第 14 条）和 30 秒上下文缓存（第 15 条）。
 *
 * 规则（company_id 一律是客户企业；全部在事务提交后推；推送失败只记 warning，绝不影响状态机——网关有 30 秒复核和 24 小时 observed 兜底）：
 *  - 委托在途（Status::OPEN，含暂停 / 审核 / 发布中：这些状态下设计锁仍可能在）→ batch[inactive(人员), active(到访问到期)]：
 *    先作废这张单的上下文和相关人员的鉴权缓存（谁能进、能进哪边随状态 / 换人变了），再续上「企业有生效委托」标记。
 *    网关按顺序处理同一批（W2 接收口逐条处理）。
 *  - 终态或访问已到期 → inactive(人员)：删标记、作废缓存。
 *  - 草稿 / 待接受 → 不推（还没有任何授权和锁）。
 *  - 改范围 / 付款方（scope_version 变）→ scopeChanged。
 *  - 设计锁加 / 解 / 强制解 → locksChanged。
 *  - delegation:tick 每分钟对所有在途委托 batch 续期 active（某次推送丢了也能补上）。
 */
class GatewaySignal
{
    public function notifier(): ?GatewayNotifier
    {
        try {
            return class_exists(GatewayNotifier::class) ? app(GatewayNotifier::class) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** 状态 / 授权变了 */
    public function changed(int $delegationId, string $reason): void
    {
        $this->afterCommit(function () use ($delegationId, $reason) {
            $items = self::itemsFor($delegationId);
            if ($items !== []) {
                $this->send(fn (GatewayNotifier $n) => $n->batch($items), $delegationId, $reason);
            }
        });
    }

    /** 范围 / 付款方 / 敏感字段（scope_version）变了 */
    public function scopeChanged(int $delegationId): void
    {
        $this->afterCommit(function () use ($delegationId) {
            $company = (int) DB::table('dlg_delegations')->where('id', $delegationId)->value('customer_company_id');
            $this->send(fn (GatewayNotifier $n) => $n->scopeChanged($company, $delegationId), $delegationId, 'scope');
        });
    }

    /** 设计锁加 / 解 / 强制解之后 */
    public function locksChanged(int $customerCompanyId, int $delegationId): void
    {
        $this->afterCommit(function () use ($customerCompanyId, $delegationId) {
            $this->send(fn (GatewayNotifier $n) => $n->locksChanged($customerCompanyId, $delegationId), $delegationId, 'locks');
        });
    }

    /** delegation:tick：所有在途委托续期 active（幂等）。返回推了几条 */
    public function renewAll(): int
    {
        $items = [];
        foreach (DB::table('dlg_delegations')->whereIn('status', Status::OPEN)->orderBy('id')->limit(5000)->get(['id', 'customer_company_id', 'access_expires_at']) as $d) {
            if ($this->expired($d->access_expires_at)) {
                continue; // 访问到期的由 accessExpire 规则收回（AccessSync::touch → inactive）
            }
            $items[] = self::active($d);
        }
        if ($items !== []) {
            $this->send(fn (GatewayNotifier $n) => $n->batch($items), 0, 'renew');
        }

        return count($items);
    }

    /** @return list<array<string, mixed>> 这张单此刻该推的事件 */
    public static function itemsFor(int $delegationId): array
    {
        $d = DB::table('dlg_delegations')->where('id', $delegationId)->first();
        if ($d === null || (int) $d->customer_company_id <= 0) {
            return [];
        }
        $status = (string) $d->status;
        $final = Status::isFinal($status) || (new self())->expired($d->access_expires_at);
        $open = in_array($status, Status::OPEN, true);
        if (! $final && ! $open) {
            return []; // 草稿 / 待接受
        }
        $users = DB::table('dlg_staff')->where('delegation_id', $delegationId)->pluck('user_id')->map(fn ($v) => (int) $v)->values()->all();
        $items = [['event' => 'inactive', 'company_id' => (int) $d->customer_company_id, 'delegation_id' => (int) $d->id, 'user_ids' => $users]];
        if (! $final) {
            $items[] = self::active($d);
        }

        return $items;
    }

    /** @return array<string, mixed> */
    private static function active(object $d): array
    {
        $item = ['event' => 'active', 'company_id' => (int) $d->customer_company_id, 'delegation_id' => (int) $d->id];
        if ($d->access_expires_at !== null) {
            $item['until'] = CarbonImmutable::parse((string) $d->access_expires_at, Clock::TZ)->getTimestamp();
        }

        return $item;
    }

    private function expired(mixed $at): bool
    {
        return $at !== null && CarbonImmutable::parse((string) $at, Clock::TZ)->lessThanOrEqualTo(Clock::now());
    }

    private function afterCommit(callable $fn): void
    {
        try {
            DB::afterCommit($fn);
        } catch (\RuntimeException) {
            $fn(); // 没有事务管理器（极少见的裸连接）：直接推
        }
    }

    /** @param callable(GatewayNotifier): bool $call */
    private function send(callable $call, int $delegationId, string $reason): void
    {
        $n = $this->notifier();
        if ($n === null) {
            return;
        }
        try {
            if (! $call($n)) {
                Log::info('delegation.gateway_notify_not_accepted', ['delegation_id' => $delegationId, 'reason' => $reason]);
            }
        } catch (Throwable $e) {
            Log::warning('delegation.gateway_notify_failed', ['delegation_id' => $delegationId, 'reason' => $reason, 'error' => $e->getMessage()]);
        }
    }
}
