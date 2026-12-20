<?php

namespace App\Modules\Delegation\Services;

use App\Modules\Delegation\Support\Status;
use App\Support\Clock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 委托的定时规则（P5 §4.3），由 delegation:tick 每分钟跑。每条规则单独 try，一条失败不影响别的。
 * 所有动作都幂等：状态跳转带乐观锁；标记 flag 前先看有没有；事件 uid 固定。
 */
class Timers
{
    public function __construct(
        private readonly DelegationService $svc,
        private readonly AccessSync $access,
        private readonly SandboxBridge $sandbox,
        private readonly AuditLogs $audit,
    ) {}

    /** @return array<string, int> */
    public function tick(): array
    {
        $n = [];
        foreach (['acceptExpire', 'firstEnterOverdue', 'deliverOverdue', 'acceptanceTimeout', 'autoClose', 'accessExpire', 'pollSandbox', 'retrySync', 'expireCodes', 'renewGateway'] as $rule) {
            try {
                $n[$rule] = $this->{$rule}();
            } catch (Throwable $e) {
                $n[$rule] = -1;
                Log::error('delegation.tick_failed', ['rule' => $rule, 'error' => $e->getMessage()]);
            }
        }

        return $n;
    }

    /** 每天：沙箱回收、审计日志清理 */
    public function daily(): array
    {
        $n = ['sandbox_destroyed' => 0, 'audit_pruned' => 0];
        try {
            $n['sandbox_destroyed'] = $this->destroySandboxes();
        } catch (Throwable $e) {
            Log::error('delegation.daily_failed', ['rule' => 'sandbox', 'error' => $e->getMessage()]);
        }
        $n['audit_pruned'] = $this->audit->prune((int) config('delegation.audit_keep_years', 3));

        return $n;
    }

    /** W4：在途委托每分钟向网关续期「企业有生效委托」标记（幂等；某次状态推送丢了也能补上） */
    private function renewGateway(): int
    {
        return app(GatewaySignal::class)->renewAll();
    }

    private function now(): string
    {
        return Clock::now()->format('Y-m-d H:i:s');
    }

    private function acceptExpire(): int
    {
        $c = 0;
        foreach (DB::table('dlg_delegations')->where('status', Status::PENDING_ACCEPT)->where('accept_by', '<', $this->now())->limit(200)->get() as $d) {
            try {
                $d = $this->svc->transition($d, Status::EXPIRED, 'system', null, [], 'accept_expired');
                $this->svc->emit($d, 'delegation.accept_expired', []);
                $this->svc->notifyCustomer($d, 'delegation.accept_expired', '委托 '.$d->no.' 服务商超时未接受', '可以改派其他服务商');
                $this->svc->finalize($d);
                $c++;
            } catch (Throwable) {
            }
        }

        return $c;
    }

    private function firstEnterOverdue(): int
    {
        $c = 0;
        foreach (DB::table('dlg_delegations')->where('status', Status::READY)->whereNull('first_entered_at')->where('first_enter_by', '<', $this->now())->limit(200)->get() as $d) {
            if ($this->addFlag($d, 'late_start')) {
                $this->svc->emit($d, 'delegation.first_enter_overdue', []);
                $this->svc->notifyCustomer($d, 'delegation.first_enter_overdue', '委托 '.$d->no.' 服务商超时未开工', '可以提醒服务商或终止委托');
                $c++;
            }
        }

        return $c;
    }

    private function deliverOverdue(): int
    {
        $c = 0;
        $rows = DB::table('dlg_delegations')->whereIn('status', [Status::READY, Status::IN_PROGRESS, Status::REJECTED, Status::ROLLED_BACK, Status::PREPARING])
            ->where('deliver_by', '<', $this->now())->limit(200)->get();
        foreach ($rows as $d) {
            if ($this->addFlag($d, 'overdue')) {
                $this->svc->emit($d, 'delegation.overdue', ['deadline_at' => DelegationService::iso($d->deliver_by)], (string) $d->deliver_by);
                $this->svc->notifyCustomer($d, 'delegation.overdue', '委托 '.$d->no.' 已超过交付期限', '可以延期或终止');
                $this->svc->notifyPartner($d, 'delegation.overdue', '委托 '.$d->no.' 已超过交付期限', '请尽快提交或与客户协商延期');
                $c++;
            }
        }

        return $c;
    }

    private function acceptanceTimeout(): int
    {
        $c = 0;
        foreach (DB::table('dlg_delegations')->where('status', Status::ACCEPTANCE)->where('acceptance_until', '<', $this->now())->limit(200)->get() as $d) {
            try {
                $this->svc->complete($d, 'system', null);
                $c++;
            } catch (Throwable) {
            }
        }

        return $c;
    }

    private function autoClose(): int
    {
        $c = 0;
        $before = Clock::now()->subDays((int) config('delegation.close_after_days', 7))->format('Y-m-d H:i:s');
        foreach (DB::table('dlg_delegations')->where('status', Status::COMPLETED)->where('completed_at', '<', $before)->limit(200)->get() as $d) {
            try {
                $this->svc->transition($d, Status::CLOSED, 'system', null, ['closed_at' => now()], 'closed');
                $c++;
            } catch (Throwable) {
            }
        }

        return $c;
    }

    /** 访问有效期到了：收回授权（状态不变，客户可延期后恢复） */
    private function accessExpire(): int
    {
        $c = 0;
        $rows = DB::table('dlg_delegations')->whereNull('access_revoked_at')->whereNotNull('access_expires_at')->where('access_expires_at', '<', $this->now())
            ->whereNotIn('status', [Status::DRAFT])->limit(200)->get(['id']);
        foreach ($rows as $d) {
            $this->access->touch((int) $d->id);
            $c++;
        }

        return $c;
    }

    private function pollSandbox(): int
    {
        if (! $this->sandbox->available()) {
            return 0;
        }
        $c = 0;
        foreach (DB::table('dlg_delegations')->whereIn('status', [Status::PREPARING, Status::PUBLISHING])->limit(100)->get() as $d) {
            $this->svc->syncSandboxState($d);
            $c++;
        }

        return $c;
    }

    /** 授权同步失败的重试（吊销尤其重要） */
    private function retrySync(): int
    {
        $c = 0;
        foreach (DB::table('dlg_delegations')->whereColumn('access_version', '!=', 'access_synced_version')->orderBy('updated_at')->limit(100)->pluck('id') as $id) {
            $this->access->syncQuietly((int) $id) && $c++;
        }

        return $c;
    }

    private function expireCodes(): int
    {
        $n = DB::table('dlg_enter_codes')->where('expires_at', '<', Clock::now()->subDay()->format('Y-m-d H:i:s'))->limit(5000)->delete();
        // 回滚票据（X2）：过期一天后清掉；表还没迁移时跳过
        try {
            $n += DB::table('dlg_rollback_tickets')->where('expires_at', '<', Clock::now()->subDay()->format('Y-m-d H:i:s'))->limit(5000)->delete();
        } catch (\Throwable) {
        }

        return $n;
    }

    private function destroySandboxes(): int
    {
        if (! $this->sandbox->available()) {
            return 0;
        }
        $before = Clock::now()->subDays((int) config('delegation.sandbox_keep_days', 30))->format('Y-m-d H:i:s');
        $c = 0;
        $rows = DB::table('dlg_delegations')->whereNotNull('sandbox_company_id')->whereNull('sandbox_destroyed_at')->whereIn('status', Status::FINAL)
            ->where('updated_at', '<', $before)->limit(50)->get();
        foreach ($rows as $d) {
            try {
                $this->sandbox->gateway()->destroy((int) $d->id);
                DB::table('dlg_delegations')->where('id', $d->id)->update(['sandbox_destroyed_at' => now(), 'sandbox_state' => 'DESTROYED']);
                $c++;
            } catch (Throwable $e) {
                Log::warning('delegation.sandbox_destroy_failed', ['delegation_id' => $d->id, 'error' => $e->getMessage()]);
            }
        }

        return $c;
    }

    private function addFlag(object $d, string $flag): bool
    {
        $flags = Clock::decode($d->flags);
        if (in_array($flag, $flags, true)) {
            return false;
        }
        $flags[] = $flag;
        DB::table('dlg_delegations')->where('id', $d->id)->update(['flags' => json_encode(array_values($flags)), 'updated_at' => now()]);

        return true;
    }
}
