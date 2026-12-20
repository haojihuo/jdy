<?php

namespace App\Modules\Delegation\Http\Controllers;

use App\Modules\Core\Services\CompanyDirectory;
use App\Modules\Delegation\Services\AuditLogs;
use App\Modules\Delegation\Services\DelegationService;
use App\Modules\Delegation\Services\DesignLocks;
use App\Modules\Delegation\Support\Status;
use App\Support\Api;
use App\Support\Clock;
use App\Support\PartnerException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** 平台端 /api/v1/partner/admin/delegations/**（路由挂 platform.admin） */
class AdminController
{
    use Concerns;

    public function __construct(private readonly DelegationService $svc) {}

    public function index(Request $r): JsonResponse
    {
        [$page, $size] = $this->paging($r);
        $q = DB::table('dlg_delegations')->where('status', '!=', Status::DRAFT);
        foreach (['customer_company_id', 'partner_subject_id'] as $k) {
            if ((int) $r->query($k, 0) > 0) {
                $q->where($k, (int) $r->query($k));
            }
        }
        if ($s = (string) $r->query('status', '')) {
            $q->whereIn('status', explode(',', $s));
        }
        if ($kw = trim((string) $r->query('keyword', ''))) {
            $q->where(fn ($w) => $w->where('no', 'like', '%'.$kw.'%')->orWhere('partner_name', 'like', '%'.$kw.'%')->orWhere('customer_name', 'like', '%'.$kw.'%'));
        }
        if ($att = (string) $r->query('attention', '')) {
            $this->attention($q, $att);
        }
        $total = (clone $q)->count();

        return Api::ok(['items' => $q->orderByDesc('id')->forPage($page, $size)->get()->map(fn ($d) => $this->svc->shape($d, 'platform'))->all(), 'total' => $total]);
    }

    public function show(int $id): JsonResponse
    {
        $d = $this->svc->find($id);
        $extra = ['staff' => $this->staff($d), 'sessions' => $this->sessions($d), 'publishes' => $this->publishes($d)];
        if ($d->status === Status::PUBLISHING) {
            $extra['force_terminate_check'] = $this->svc->forceTerminateCheck($d);
        }

        return Api::ok($this->svc->shape($d, 'platform', null, $extra));
    }

    /**
     * W4：监管页顶部的数字——各状态数量 + 需要平台关注的几类（卡在发布中、授权同步失败、等发布结束后终止、待复核的终止单）。
     */
    public function summary(): JsonResponse
    {
        $by = DB::table('dlg_delegations')->where('status', '!=', Status::DRAFT)->select('status', DB::raw('count(*) as c'))->groupBy('status')->pluck('c', 'status')->all();
        $att = [];
        foreach (['publishing_stuck', 'sync_error', 'terminate_deferred', 'publish_abandoned', 'pending_review'] as $k) {
            $q = DB::table('dlg_delegations');
            $this->attention($q, $k);
            $att[$k] = $q->count();
        }

        return Api::ok(['by_status' => array_map('intval', $by), 'attention' => $att,
            'open' => (int) DB::table('dlg_delegations')->whereIn('status', Status::OPEN)->count(),
            'publishing_stuck_minutes' => (int) config('delegation.publishing_stuck_minutes', 120)]);
    }

    /** 卡在发布中：能不能发起终止（沙箱任务状态、已过分钟数） */
    public function forceTerminateCheck(int $id): JsonResponse
    {
        return Api::ok($this->svc->forceTerminateCheck($this->svc->find($id)) + ['pending_review' => $this->svc->pendingForceTerminate($id)]);
    }

    /** 卡在发布中：发起双人终止（另一位平台管理员在 /admin/reviews/{id}/approve 复核后执行） */
    public function forceTerminate(Request $r, int $id): JsonResponse
    {
        $reason = $this->reason($r);
        if (mb_strlen($reason) < 4) {
            throw PartnerException::validation(['reason' => ['原因至少 4 个字']]);
        }

        return Api::ok($this->svc->requestForceTerminate($r, $this->svc->find($id), $reason));
    }

    /** @param \Illuminate\Database\Query\Builder $q */
    private function attention($q, string $kind): void
    {
        match ($kind) {
            'publishing_stuck' => $q->where('status', Status::PUBLISHING)->whereExists(fn ($e) => $e->from('dlg_publishes as p')->whereColumn('p.delegation_id', 'dlg_delegations.id')
                ->where('p.status', 'PUBLISHING')->where('p.created_at', '<', Clock::now()->subMinutes((int) config('delegation.publishing_stuck_minutes', 120))->format('Y-m-d H:i:s'))),
            'sync_error' => $q->whereNotNull('access_sync_error')->whereColumn('access_version', '!=', 'access_synced_version'),
            'terminate_deferred' => $q->where('flags', 'like', '%'.DelegationService::FLAG_TERMINATE_AFTER_PUBLISH.'%'),
            'publish_abandoned' => $q->where('flags', 'like', '%'.DelegationService::FLAG_PUBLISH_ABANDONED.'%'),
            'pending_review' => $q->whereIn('id', DB::table('pt_admin_requests')->where('action', DelegationService::FORCE_TERMINATE_ACTION)->where('status', 'PENDING')
                ->pluck('target_id')->map(fn ($v) => (int) $v)->all() ?: [0]),
            default => throw PartnerException::validation(['attention' => ['不认识的筛选：'.$kind]]),
        };
    }

    private function publishes(object $d): array
    {
        return DB::table('dlg_publishes')->where('delegation_id', $d->id)->orderByDesc('id')->limit(20)->get()->map(fn ($p) => [
            'id' => (int) $p->id, 'submission_id' => (int) $p->submission_id, 'status' => (string) $p->status, 'task_id' => $p->installer_task_id,
            'rollback_task_id' => $p->rollback_task_id, 'created_at' => DelegationService::iso($p->created_at), 'published_at' => DelegationService::iso($p->published_at),
            'rollback_until' => DelegationService::iso($p->rollback_until),
        ])->all();
    }

    public function auditLogs(Request $r, int $id, AuditLogs $logs): JsonResponse
    {
        [$page, $size] = $this->paging($r, 200);

        return Api::ok($logs->list((int) $this->svc->find($id)->id, $r->query(), $page, $size));
    }

    public function timelineOf(int $id): JsonResponse
    {
        return Api::ok($this->timeline($this->svc->find($id)));
    }

    public function pause(Request $r, int $id): JsonResponse
    {
        $d = $this->svc->pause($this->svc->find($id), 'platform', $this->userId($r), 'PLATFORM', $this->reason($r));

        return Api::ok($this->svc->shape($d, 'platform'));
    }

    public function resume(Request $r, int $id): JsonResponse
    {
        $d = $this->svc->resume($this->svc->find($id), 'platform', $this->userId($r), ['PLATFORM', 'CUSTOMER', 'FREEZE', 'COOP']);

        return Api::ok($this->svc->shape($d, 'platform'));
    }

    public function terminate(Request $r, int $id): JsonResponse
    {
        $d = $this->svc->find($id);
        if ($d->status === Status::PENDING_ACCEPT) {
            $reason = $this->reason($r);
            $d = $this->svc->transition($d, Status::TERMINATED, 'platform', $this->userId($r), ['terminated_at' => now(), 'terminated_by' => 'PLATFORM', 'terminated_reason' => $reason], 'terminated', ['reason' => $reason], true);
            $this->svc->finalize($d);
        } else {
            $d = $this->svc->terminate($d, 'platform', $this->userId($r), $this->reason($r), true);
        }

        return Api::ok($this->svc->shape($this->svc->find((int) $d->id), 'platform'));
    }

    public function designLocks(Request $r, CompanyDirectory $companies): JsonResponse
    {
        $q = DB::table('dlg_design_locks as l')->join('dlg_delegations as d', 'd.id', '=', 'l.delegation_id')->where('l.active_key', 1);
        if ((int) $r->query('company_id', 0) > 0) {
            $q->where('l.company_id', (int) $r->query('company_id'));
        }
        $items = $q->orderByDesc('l.id')->limit(500)->get(['l.*', 'd.no', 'd.deliver_by', 'd.customer_name', 'd.scope_json'])->map(function ($l) {
            $name = null;
            foreach ((array) (json_decode((string) $l->scope_json, true)['systems'] ?? []) as $s) {
                if ((int) ($s['system_id'] ?? 0) === (int) $l->system_id) {
                    $name = $s['system_name'] ?? null;
                }
            }

            return ['id' => (int) $l->id, 'company_id' => (int) $l->company_id, 'company_name' => $l->customer_name, 'system_id' => (int) $l->system_id,
                'system_name' => $name, 'delegation_id' => (int) $l->delegation_id, 'delegation_no' => $l->no,
                'locked_at' => DelegationService::iso($l->locked_at), 'expected_end_at' => DelegationService::iso($l->deliver_by)];
        })->all();

        return Api::ok(['items' => $items, 'total' => count($items)]);
    }

    public function forceUnlock(Request $r, int $lockId, DesignLocks $locks): JsonResponse
    {
        $lock = $locks->forceUnlock($lockId, $this->userId($r), $this->reason($r));
        if ($lock === null) {
            throw new PartnerException('NOT_FOUND', '锁不存在或已释放', 404);
        }
        $d = DB::table('dlg_delegations')->where('id', $lock->delegation_id)->first();
        if ($d !== null) {
            $this->svc->log($d, 'design_lock_force_unlocked', 'platform', $this->userId($r), null, null, ['system_id' => (int) $lock->system_id, 'reason' => $this->reason($r)]);
        }

        return Api::ok(['unlocked' => true]);
    }
}
