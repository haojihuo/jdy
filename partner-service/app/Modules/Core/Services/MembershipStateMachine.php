<?php

namespace App\Modules\Core\Services;

use App\Modules\Core\Events\PartnerEvents;
use App\Support\PartnerException;
use Illuminate\Support\Facades\DB;

/**
 * 身份状态机（Z14 / P1 §6.1）。只有 Core 改状态（契约 §4「只有 A 改状态」），其他模块调 PartnerLifecycle。
 * 每次跳转：锁行校验 → 改状态（终态清 live_key）→ 写时间线 → 发事件 membership.status_changed 与 P4 要的 partner.role.status_changed。
 */
class MembershipStateMachine
{
    /** @return list<string> */
    public function allowed(string $from): array
    {
        return Rules::TRANSITIONS[$from] ?? [];
    }

    public function canTransition(string $from, string $to): bool
    {
        return in_array($to, $this->allowed($from), true);
    }

    /**
     * @param array<string, mixed> $updates 同时要改的其他列
     * @return object 跳转后的行
     */
    public function transition(int $membershipId, string $to, string $action, string $operatorType = 'SYSTEM', ?int $operatorId = null, ?string $reason = null, array $updates = [], array $payload = []): object
    {
        return DB::transaction(function () use ($membershipId, $to, $action, $operatorType, $operatorId, $reason, $updates, $payload) {
            $m = DB::table('pt_memberships')->where('id', $membershipId)->lockForUpdate()->first();
            if ($m === null) {
                throw PartnerException::notFound('身份不存在');
            }
            $from = (string) $m->status;
            if (! $this->canTransition($from, $to)) {
                throw PartnerException::stateConflict($from, $this->allowed($from), '身份当前是「'.$from.'」，不能变成「'.$to.'」');
            }
            $row = array_merge($updates, [
                'status' => $to,
                'status_reason' => $reason !== null ? mb_substr($reason, 0, 255) : null,
                'revision' => (int) $m->revision + 1,
                'updated_at' => now(),
            ]);
            if (Rules::isTerminal($to)) {
                $row['live_key'] = null;
            }
            DB::table('pt_memberships')->where('id', $membershipId)->update($row);
            $this->record($membershipId, $action, $from, $to, null, null, $operatorType, $operatorId, $reason, $payload);
            $common = ['membership_id' => $membershipId, 'subject_id' => (int) $m->subject_id, 'company_id' => $m->company_id !== null ? (int) $m->company_id : null, 'role_type_code' => (string) $m->role_type_code, 'plan_code' => (string) $m->plan_code];
            PartnerEvents::emit('membership.status_changed', $common + ['from' => $from, 'to' => $to, 'action' => $action, 'reason' => $reason], 'membership.status_changed:'.$membershipId.':'.((int) $m->revision + 1));
            // P4 §9 的事件名（评分订阅）：partner_id = 主体 id，role_code = 角色类型编码
            PartnerEvents::emit('partner.role.status_changed', ['event_name' => 'partner.role.status_changed', 'partner_id' => (int) $m->subject_id, 'role_code' => (string) $m->role_type_code, 'ref_type' => 'membership', 'ref_id' => (string) $membershipId, 'occurred_at' => now()->toIso8601String(), 'from' => $from, 'to' => $to, 'reason' => $reason], 'partner.role.status_changed:'.$membershipId.':'.((int) $m->revision + 1));

            return DB::table('pt_memberships')->where('id', $membershipId)->first();
        });
    }

    /** 写时间线（不改状态的动作也记：续费、升级、标记、指派） */
    public function record(int $membershipId, string $action, ?string $from, ?string $to, ?string $fromPlan, ?string $toPlan, string $operatorType, ?int $operatorId, ?string $reason, array $payload = []): void
    {
        DB::table('pt_membership_events')->insert([
            'membership_id' => $membershipId,
            'action' => mb_substr($action, 0, 32),
            'from_status' => $from,
            'to_status' => $to,
            'from_plan' => $fromPlan,
            'to_plan' => $toPlan,
            'operator_type' => $operatorType,
            'operator_id' => $operatorId,
            'reason' => $reason !== null ? mb_substr($reason, 0, 500) : null,
            'payload' => $payload === [] ? null : json_encode($payload, JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
        ]);
    }
}
