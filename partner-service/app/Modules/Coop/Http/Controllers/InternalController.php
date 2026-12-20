<?php

namespace App\Modules\Coop\Http\Controllers;

use App\Modules\Coop\Services\CoopFileAccess;
use App\Modules\Coop\Services\CoopService;
use App\Modules\Coop\Services\DirectoryService;
use App\Modules\Coop\Services\LinkageService;
use App\Modules\Coop\Support\CoopException;
use App\Modules\Coop\Support\Resp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** 内部接口（internal.token；网关不对外转发 /api/v1/internal/**） */
final class InternalController
{
    public function __construct()
    {
        // 路由缓存（route:cache）时 routes/modules/coop.php 不再执行，在这里兜底注册本模块的绑定
        \App\Modules\Coop\CoopServiceProvider::ensureRegistered();
    }

    /** F 发起委托前查：企业与伙伴主体是否有生效合作 */
    public function relations(Request $r, CoopService $svc): JsonResponse
    {
        $cid = (int) $r->query('company_id');
        $sid = (int) ($r->query('partner_subject_id') ?? $r->query('partner_id'));
        if ($cid <= 0 || $sid <= 0) {
            throw CoopException::invalid(['company_id' => ['company_id 与 partner_subject_id 必填']]);
        }

        return Resp::ok($svc->relation($cid, $sid));
    }

    public function cooperation(CoopService $svc, int $id): JsonResponse
    {
        $c = DB::table('pd_cooperations')->find($id);
        if (! $c) {
            throw CoopException::notFound();
        }

        return Resp::ok($svc->summary($c, 'company') + ['subject_id' => (int) $c->subject_id, 'company_id' => (int) $c->company_id,
            'membership_id' => $c->membership_id ? (int) $c->membership_id : null, 'accepted_at' => $c->accepted_at, 'ended_at' => $c->ended_at]);
    }

    /** 冻结：{cooperation_id} 或 {subject_id}（该伙伴全部合作），带 reason */
    public function freeze(Request $r, CoopService $svc, LinkageService $link): JsonResponse
    {
        $reason = (string) $r->input('reason', '平台风控');
        if ($id = (int) $r->input('cooperation_id')) {
            return Resp::ok(['frozen' => $svc->freeze($id, $reason, 'system') ? 1 : 0]);
        }

        return Resp::ok(['frozen' => $link->freezeSubject($this->sid($r), $reason)]);
    }

    public function unfreeze(Request $r, CoopService $svc, LinkageService $link): JsonResponse
    {
        if ($id = (int) $r->input('cooperation_id')) {
            return Resp::ok(['unfrozen' => $svc->unfreeze($id, 'system') ? 1 : 0]);
        }

        return Resp::ok(['unfrozen' => $link->unfreezeSubject($this->sid($r))]);
    }

    /** 结束：{cooperation_id} 或 {subject_id}；reason_code 如 partner_exited / partner_expelled / company_cancelled */
    public function end(Request $r, CoopService $svc, LinkageService $link): JsonResponse
    {
        $code = (string) $r->input('reason_code', 'partner_exited');
        if ($id = (int) $r->input('cooperation_id')) {
            return Resp::ok(['ended' => $svc->systemClose($id, $code) ? 1 : 0]);
        }
        if ($cid = (int) $r->input('company_id')) {
            $n = 0;
            foreach (DB::table('pd_cooperations')->where('company_id', $cid)->whereNotNull('active_key')->pluck('id') as $cid2) {
                $n += $svc->systemClose((int) $cid2, $code) ? 1 : 0;
            }

            return Resp::ok(['ended' => $n]);
        }

        return Resp::ok(['ended' => $link->endSubject($this->sid($r), $code)]);
    }

    public function recompute(Request $r, DirectoryService $dir): JsonResponse
    {
        $sid = (int) $r->input('subject_id', 0);

        return Resp::ok($sid ? $dir->recompute($sid) : ['count' => $dir->recomputeAll()]);
    }

    public function fileAccess(Request $r, CoopFileAccess $fa): JsonResponse
    {
        return Resp::ok($fa->canView((string) $r->query('file_id'), (int) $r->query('company_id'), (int) $r->query('user_id', 0), $r->query('platform_admin') === '1'));
    }

    /** 退出义务查询：该主体还有多少在途合作类事项 */
    public function obligations(Request $r): JsonResponse
    {
        $sid = $this->sid($r);

        return Resp::ok([
            'pending_requests' => DB::table('pd_cooperations')->where('subject_id', $sid)->whereIn('status', ['pending', 'need_info'])->count(),
            'live_cooperations' => DB::table('pd_cooperations')->where('subject_id', $sid)->whereIn('status', CoopService::LIVE)->count(),
            'open_outreaches' => DB::table('pd_outreaches')->where('subject_id', $sid)->whereIn('status', ['pending', 'intent'])->count(),
            'active_claims' => DB::table('pd_lead_claims')->where('subject_id', $sid)->whereIn('status', ['claimed', 'followed', 'intent'])->count(),
        ]);
    }

    public function exitRequested(Request $r, LinkageService $link): JsonResponse
    {
        return Resp::ok($link->exitRequested((int) $r->input('membership_id'), $r->input('subject_id') ? (int) $r->input('subject_id') : null));
    }

    private function sid(Request $r): int
    {
        $sid = (int) ($r->input('subject_id') ?? $r->query('subject_id'));
        if ($sid <= 0) {
            throw CoopException::invalid(['subject_id' => ['subject_id 必填']]);
        }

        return $sid;
    }
}
