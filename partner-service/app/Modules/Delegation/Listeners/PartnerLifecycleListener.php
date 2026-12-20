<?php

namespace App\Modules\Delegation\Listeners;

use App\Modules\Core\Events\PartnerEvent;
use App\Modules\Core\Services\PartnerLifecycle;
use App\Modules\Delegation\Services\DelegationService;
use App\Modules\Delegation\Support\Status;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 伙伴生命周期 / 合作关系变化对委托的影响（契约裁定 3.12、P5 §8）。全部幂等（A 会重派失败事件）。
 *  - 平台冻结（PLATFORM_FROZEN 上）→ 在途委托暂停（paused_by=FREEZE），授权立即收回；解冻 → 只恢复因冻结而暂停的；
 *  - 开除（EXPELLED 上）/ 身份 EXITED / TERMINATED → 在途委托终止；
 *  - 申请退出（exit_requested）→ 每张在途委托登记一条退出义务（结清前不能 EXITED），委托结束时 finalize() 结清；
 *  - 合作结束（coop.ended）→ 该企业 × 该伙伴的在途委托终止；合作冻结（coop.frozen）→ 暂停（paused_by=COOP），解冻恢复。
 */
class PartnerLifecycleListener
{
    public function handle(PartnerEvent $e): void
    {
        $p = $e->payload;
        $svc = app(DelegationService::class);
        switch ($e->type) {
            case 'membership.hold_changed':
                $flag = (string) ($p['flag'] ?? '');
                $on = (bool) ($p['on'] ?? false);
                $mid = (int) ($p['membership_id'] ?? 0);
                if ($flag === 'PLATFORM_FROZEN') {
                    $on ? $this->pauseAll($this->open('membership_id', $mid), 'FREEZE', '服务商被平台冻结，委托暂停')
                        : $this->resumeAll($this->open('membership_id', $mid), 'FREEZE');
                } elseif ($flag === 'EXPELLED' && $on) {
                    $this->terminateAll($this->open('membership_id', $mid), '服务商被平台清退');
                }
                break;
            case 'membership.status_changed':
                if (in_array((string) ($p['to'] ?? ''), ['EXITED', 'TERMINATED', 'EXPELLED'], true)) {
                    $this->terminateAll($this->open('membership_id', (int) ($p['membership_id'] ?? 0)), '服务商身份已终止');
                }
                break;
            case 'membership.exited':
                $this->terminateAll($this->open('membership_id', (int) ($p['membership_id'] ?? 0)), '服务商已退出');
                break;
            case 'membership.exit_requested':
                $mid = (int) ($p['membership_id'] ?? 0);
                $type = strtoupper((string) ($p['reason_type'] ?? ''));
                $rows = $this->open('membership_id', $mid);
                if (in_array($type, ['EXPEL', 'FORCED'], true)) {
                    // 强制退出：不等交付，直接终止（终止后 finalize 会结清义务）
                    $this->terminateAll($rows, '服务商被强制退出');
                    break;
                }
                foreach ($rows as $d) {
                    try {
                        app(PartnerLifecycle::class)->registerObligation($mid, 'DELEGATION', 'dlg:'.$d->id, 'P5', '在途委托 '.$d->no.'（'.($d->customer_name ?? '').'）', $d->deliver_by);
                    } catch (Throwable $ex) {
                        Log::warning('delegation.obligation_register_failed', ['delegation_id' => $d->id, 'error' => $ex->getMessage()]);
                        throw $ex; // 让 A 标 FAILED 重派
                    }
                }
                break;
            case 'coop.ended':
                $this->terminateAll($this->openPair((int) ($p['client_company_id'] ?? 0), (int) ($p['subject_id'] ?? $p['partner_id'] ?? 0)), '合作已结束');
                break;
            case 'coop.frozen':
                $this->pauseAll($this->openPair((int) ($p['client_company_id'] ?? 0), (int) ($p['subject_id'] ?? $p['partner_id'] ?? 0)), 'COOP', '合作被冻结，委托暂停');
                break;
            case 'coop.unfrozen':
                $this->resumeAll($this->openPair((int) ($p['client_company_id'] ?? 0), (int) ($p['subject_id'] ?? $p['partner_id'] ?? 0)), 'COOP');
                break;
        }
        unset($svc);
    }

    /** @return list<object> */
    private function open(string $col, int $id): array
    {
        if ($id <= 0) {
            return [];
        }

        return DB::table('dlg_delegations')->where($col, $id)->whereIn('status', array_merge(Status::OPEN, [Status::PENDING_ACCEPT]))->get()->all();
    }

    /** @return list<object> */
    private function openPair(int $companyId, int $subjectId): array
    {
        if ($companyId <= 0 || $subjectId <= 0) {
            return [];
        }

        return DB::table('dlg_delegations')->where('customer_company_id', $companyId)->where('partner_subject_id', $subjectId)
            ->whereIn('status', array_merge(Status::OPEN, [Status::PENDING_ACCEPT]))->get()->all();
    }

    private function pauseAll(array $rows, string $by, string $reason): void
    {
        $svc = app(DelegationService::class);
        foreach ($rows as $d) {
            try {
                if ($by === 'FREEZE' && $d->status === Status::PAUSED && $d->paused_by === 'COOP') {
                    // 合作冻结（D 先收到同一事件）已经停了：升级成平台冻结，只有解冻才恢复
                    DB::table('dlg_delegations')->where('id', $d->id)->where('status', Status::PAUSED)->update(['paused_by' => 'FREEZE', 'updated_at' => now()]);
                    $svc->log($d, 'paused', 'system', null, null, null, ['by' => 'FREEZE', 'reason' => $reason]);
                } elseif (in_array((string) $d->status, Status::PAUSABLE, true)) {
                    $svc->pause($d, 'system', 0, $by, $reason);
                } else {
                    // 不能暂停的状态（审核中、发布中等）伙伴本来就没有写权限；仍补一次授权同步，确保收回
                    app(\App\Modules\Delegation\Services\AccessSync::class)->touch((int) $d->id);
                }
            } catch (Throwable $ex) {
                Log::warning('delegation.auto_pause_failed', ['delegation_id' => $d->id, 'error' => $ex->getMessage()]);
            }
        }
    }

    private function resumeAll(array $rows, string $by): void
    {
        $svc = app(DelegationService::class);
        foreach ($rows as $d) {
            if ($d->status === Status::PAUSED && $d->paused_by === $by) {
                try {
                    $svc->resume($d, 'system', 0, [$by]);
                } catch (Throwable $ex) {
                    Log::warning('delegation.auto_resume_failed', ['delegation_id' => $d->id, 'error' => $ex->getMessage()]);
                }
            }
        }
    }

    private function terminateAll(array $rows, string $reason): void
    {
        $svc = app(DelegationService::class);
        foreach ($rows as $d) {
            if ($d->status === Status::PUBLISHING) {
                // W4（F §5 第 24 条）：发布中终止不了（终止会让生产上发了一半的东西没人管）。先登记「发布结束后终止」，
                // 发布一结束（成功或失败）syncSandboxState 自动补终止；卡住不结束的，平台在委托监管页走双人「终止卡住的发布」。
                $svc->deferTerminate($d, 'system', $reason);
                app(\App\Modules\Delegation\Services\AccessSync::class)->touch((int) $d->id);
                continue;
            }
            try {
                if ($d->status === Status::PENDING_ACCEPT) {
                    $svc->transition($d, Status::TERMINATED, 'system', null, ['terminated_at' => now(), 'terminated_by' => 'SYSTEM', 'terminated_reason' => $reason], 'terminated', ['reason' => $reason], true);
                    $svc->finalize($d);
                } else {
                    $svc->terminate($d, 'system', 0, $reason, true);
                }
            } catch (Throwable $ex) {
                // 其他终止不了的状态（并发下刚变成终态等）：授权已经不在伙伴手里，补一次授权同步
                Log::warning('delegation.auto_terminate_failed', ['delegation_id' => $d->id, 'status' => $d->status, 'error' => $ex->getMessage()]);
                app(\App\Modules\Delegation\Services\AccessSync::class)->touch((int) $d->id);
            }
        }
    }
}
