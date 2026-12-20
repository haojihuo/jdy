<?php

namespace App\Modules\Flow\Ports;

use App\Modules\Core\Services\NotifyRef;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * CorePort 默认实现：转调 A 的 PartnerDirectory / PartnerLifecycle / PartnerEvents / Notifier（契约 §4）。
 * A 的类在本包开发时可能还没就绪：查询类方法降级为「查不到」，改状态类方法抛错（引擎把结束节点标 failed，人工重试）。
 */
class CoreAdapter implements CorePort
{
    private const DIR = 'App\\Modules\\Core\\Services\\PartnerDirectory';
    private const LIFE = 'App\\Modules\\Core\\Services\\PartnerLifecycle';
    private const NOTIFIER = 'App\\Modules\\Core\\Services\\Notifier';
    private const EVENTS = 'App\\Modules\\Core\\Events\\PartnerEvents';

    private function svc(string $class): ?object
    {
        return class_exists($class) ? app($class) : null;
    }

    private function life(): object
    {
        $l = $this->svc(self::LIFE);
        if ($l === null) {
            throw new \RuntimeException('PartnerLifecycle 未就绪');
        }

        return $l;
    }

    public function subjectByCompany(int $companyId): ?array
    {
        return $this->svc(self::DIR)?->subjectByCompany($companyId);
    }

    public function memberships(int $subjectId): array
    {
        return $this->svc(self::DIR)?->memberships($subjectId) ?? [];
    }

    public function staffRoles(int $companyId, int $userId): array
    {
        return $this->svc(self::DIR)?->staffRoles($companyId, $userId) ?? [];
    }

    public function activate(int $membershipId, array $context): void
    {
        $this->life()->activate($membershipId, $context);
    }

    public function applyPlanChange(int $membershipId, string $toPlanCode, string $when): void
    {
        $this->life()->applyPlanChange($membershipId, $toPlanCode, $when);
    }

    public function startExitSettlement(int $membershipId, string $reason): void
    {
        $this->life()->startExitSettlement($membershipId, $reason);
    }

    /** A 的续期在续费单付款回调里已完成（applyRenewal），流程结束时无需再改状态；A 若以后提供 renew() 再转调 */
    public function renew(int $membershipId, array $context): void
    {
        $l = $this->life();
        if (method_exists($l, 'renew')) {
            $l->renew($membershipId, $context);
        }
    }

    /** A 没有「恢复」的伙伴自助入口（只有平台 restore 需要到期日）：发事件，由 A / 平台据此处理 */
    public function reactivate(int $membershipId, array $context): void
    {
        $l = $this->life();
        if (method_exists($l, 'reactivate')) {
            $l->reactivate($membershipId, $context);

            return;
        }
        $this->emit('flow.reactivate_approved', ['membership_id' => $membershipId] + $context, 'flow.reactivate_approved:'.($context['instance_no'] ?? $membershipId));
    }

    public function startOnboarding(int $membershipId, string $instanceNo): void
    {
        $this->life()->startOnboarding($membershipId, $instanceNo);
    }

    public function endApplication(int $membershipId, string $outcome, string $reason, ?int $operatorId): void
    {
        $l = $this->life();
        $outcome === 'WITHDRAWN' ? $l->withdraw($membershipId, $reason, $operatorId) : $l->reject($membershipId, $reason, $operatorId ? 'PLATFORM' : 'FLOW', $operatorId);
    }

    public function cancelChange(int $membershipId, ?int $operatorId): void
    {
        $this->life()->cancelChange($membershipId, $operatorId);
    }

    public function membershipOrder(string $kind, int $membershipId, ?int $changeId, ?string $toPlanCode, int $userId): array
    {
        $l = $this->life();
        $r = match ($kind) {
            'NEW' => $l->feeOrder($membershipId, $userId),
            'RENEW' => $l->renewalOrder($membershipId, $toPlanCode, $userId),
            'UPGRADE' => $l->changeOrder((int) $changeId, $userId),
            default => throw new \InvalidArgumentException('未知的订单类型 '.$kind),
        };

        return ['order_no' => $r['order_no'] ?? null, 'amount_cents' => (int) ($r['amount_cents'] ?? 0),
            'paid' => (bool) ($r['paid'] ?? $r['renewed'] ?? false), 'lines' => (array) ($r['lines'] ?? [])];
    }

    public function orderStatus(string $orderNo): ?string
    {
        if (! Schema::hasTable('pt_billing_orders')) {
            return null;
        }
        $s = DB::table('pt_billing_orders')->where('order_no', $orderNo)->value('status');

        return $s === null ? null : (string) $s;
    }

    public function closeOrder(string $orderNo, string $reason): void
    {
        $c = 'App\\Modules\\Core\\Services\\PartnerOrders';
        if (class_exists($c)) {
            app($c)->close($orderNo, $reason);
        }
    }

    public function setFlag(int $membershipId, string $flag, bool $on, string $reason, ?int $operatorId = null): void
    {
        $this->life()->setFlag($membershipId, $flag, $on, $reason, $operatorId);
    }

    public function emit(string $type, array $payload, ?string $uid = null): void
    {
        if (class_exists(self::EVENTS)) {
            (self::EVENTS)::emit($type, $payload, $uid);

            return;
        }
        Log::info('partner.flow.event(no-core)', ['type' => $type, 'uid' => $uid]);
    }

    public function notify(string $event, array $to, array $vars, array $channels = ['inbox']): void
    {
        $this->svc(self::NOTIFIER)?->notify($event, $to, NotifyRef::fill($vars), $channels);
    }

    public function todo(string $kind, int $companyId, ?int $userId, string $title, string $link, ?string $dueAt = null, ?string $refKey = null): void
    {
        $this->svc(self::NOTIFIER)?->todo($kind, $companyId, $userId, $title, $link, $dueAt, $refKey);
    }

    public function resolveTodo(string $refKey): void
    {
        $this->svc(self::NOTIFIER)?->resolveTodo($refKey);
    }

    // ---- 角色 / 套餐展示：A 的契约没有查询方法，直接只读 A 的表（列不存在时降级）----

    public function roleType(string $code): ?array
    {
        if (! Schema::hasTable('pt_role_types')) {
            return null;
        }
        $r = DB::table('pt_role_types')->where('code', $code)->first();

        return $r === null ? null : ['code' => $code, 'name' => (string) ($r->name ?? $code), 'description' => $r->description ?? null, 'status' => $r->status ?? null];
    }

    public function plan(string $code): ?array
    {
        if (! Schema::hasTable('pt_plans')) {
            return null;
        }
        $q = DB::table('pt_plans')->where('code', $code);
        if (Schema::hasColumn('pt_plans', 'version')) {
            $q->orderByDesc('version');
        }
        $p = $q->first();

        return $p === null ? null : $this->planRow($p);
    }

    public function plansOfRole(string $roleTypeCode): array
    {
        if (! Schema::hasTable('pt_plans')) {
            return [];
        }
        $q = DB::table('pt_plans');
        if (Schema::hasColumn('pt_plans', 'role_type_code')) {
            $q->where('role_type_code', $roleTypeCode);
        } elseif (Schema::hasColumn('pt_plans', 'role_type_id') && Schema::hasTable('pt_role_types')) {
            $rid = DB::table('pt_role_types')->where('code', $roleTypeCode)->value('id');
            $q->where('role_type_id', $rid);
        } else {
            return [];
        }
        $out = [];
        foreach ($q->get() as $p) {
            $row = $this->planRow($p);
            $out[$row['code']] = $row; // 多版本时保留最后一行
        }

        return array_values($out);
    }

    /** @return array<string, mixed> */
    private function planRow(object $p): array
    {
        $pick = static function (object $o, array $cols): ?int {
            foreach ($cols as $c) {
                if (isset($o->{$c}) && $o->{$c} !== null) {
                    return (int) $o->{$c};
                }
            }

            return null;
        };

        return [
            'code' => (string) $p->code,
            'name' => (string) ($p->name ?? $p->code),
            'role_type_code' => (string) ($p->role_type_code ?? ''),
            'tier_rank' => (int) ($p->tier_rank ?? 0),
            'annual_fee_cents' => $pick($p, ['annual_fee_cents', 'price_cents', 'fee_cents']),
            'deposit_cents' => $pick($p, ['deposit_required_cents', 'deposit_cents']),
            'prepay_cents' => $pick($p, ['prepay_required_cents', 'prepay_cents']),
        ];
    }
}
