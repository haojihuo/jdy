<?php

namespace App\Modules\Flow\Http;

use App\Modules\Flow\Runtime\Interventions;
use App\Modules\Flow\Runtime\ReviewService;
use App\Modules\Flow\Services\InstancePresenter;
use App\Modules\Flow\Support\Api;
use App\Modules\Flow\Support\Ctx;
use App\Modules\Flow\Support\FlowException;
use App\Modules\Flow\Support\Idempotency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** 平台端审核任务、实例监控、干预（P2 §7.2 / §6；中间件 partner.admin） */
class AdminRuntimeController extends FlowController
{
    public function __construct(private readonly InstancePresenter $view, private readonly ReviewService $reviews) {}

    /**
     * GET tasks?scope=mine|claimable|all&status=pending&overdue=1
     *   mine：派给我 / 我已认领；claimable：我所在岗位里未认领的；all：全部（管理视图）
     */
    public function tasks(Request $r): JsonResponse
    {
        [$page, $size] = $this->page($r);
        $uid = Ctx::userId($r);
        $scope = (string) $r->query('scope', 'mine');
        $q = DB::table('pf_tasks')->where('status', (string) $r->query('status', 'pending'));
        $posts = DB::table('pf_review_post_members')->where('user_id', $uid)->pluck('post_id')->all();
        if ($scope === 'mine') {
            $q->where(fn ($w) => $w->where('claimed_by', $uid)->orWhere(fn ($x) => $x->where('assignee_type', 'user')->where('assignee_id', $uid)));
        } elseif ($scope === 'claimable') {
            $q->where('assignee_type', 'post')->whereIn('assignee_id', $posts ?: [0])->whereNull('claimed_by');
        }
        if ($r->boolean('overdue')) {
            $q->where('due_at', '<', now());
        }
        if ($r->filled('instance_no')) {
            $q->whereIn('instance_id', DB::table('pf_instances')->where('instance_no', (string) $r->query('instance_no'))->pluck('id'));
        }
        $this->filterTasks($q, $r);
        $total = (clone $q)->count();
        $rows = $q->orderBy('due_at')->orderBy('id')->forPage($page, $size)->get();

        // 各页签计数（待办状态下）：我的 / 可认领 / 全部 / 已超时
        $pending = fn () => DB::table('pf_tasks')->where('status', 'pending');
        $counts = [
            'mine' => $pending()->where(fn ($w) => $w->where('claimed_by', $uid)->orWhere(fn ($x) => $x->where('assignee_type', 'user')->where('assignee_id', $uid)))->count(),
            'claimable' => $pending()->where('assignee_type', 'post')->whereIn('assignee_id', $posts ?: [0])->whereNull('claimed_by')->count(),
            'all' => $pending()->count(),
            'overdue' => $pending()->where('due_at', '<', now())->count(),
        ];

        return Api::ok(['total' => $total, 'page' => $page, 'page_size' => $size, 'counts' => $counts, 'items' => $rows->map(fn ($t) => $this->view->task($t))->all()]);
    }

    /**
     * 审核工作台的筛选（R3 P1-15）：按申请上的流程、角色、用途、关键字（申请号 / 企业名 / 企业 id），按任务所在节点的类型。
     * 前端角色下拉的值是角色编码，参数名叫 role_id；也认 role_type_code。
     */
    private function filterTasks(\Illuminate\Database\Query\Builder $q, Request $r): void
    {
        $iq = DB::table('pf_instances')->select('id');
        $useInst = false;
        foreach (['flow_code' => 'flow_code', 'purpose' => 'purpose', 'role_type_code' => 'role_type_code', 'role_id' => 'role_type_code'] as $param => $col) {
            if ($r->filled($param)) {
                $iq->where($col, (string) $r->query($param));
                $useInst = true;
            }
        }
        $kw = trim(str_replace(['%', '_'], '', (string) $r->query('keyword', '')));
        if ($kw !== '') {
            $useInst = true;
            $subjectIds = \Illuminate\Support\Facades\Schema::hasTable('pt_subjects')
                ? DB::table('pt_subjects')->where('display_name', 'like', '%'.$kw.'%')->limit(500)->pluck('id')->all()
                : [];
            $iq->where(function ($w) use ($kw, $subjectIds): void {
                $w->where('instance_no', 'like', '%'.$kw.'%');
                if (ctype_digit($kw)) {
                    $w->orWhere('company_id', (int) $kw);
                }
                if ($subjectIds !== []) {
                    $w->orWhereIn('subject_id', $subjectIds);
                }
            });
        }
        if ($useInst) {
            $q->whereIn('instance_id', $iq);
        }
        if ($r->filled('node_type')) {
            $q->whereIn('node_run_id', DB::table('pf_node_runs')->select('id')->where('node_type', (string) $r->query('node_type')));
        }
    }

    public function claim(Request $r, int $id): JsonResponse
    {
        return Api::ok($this->view->task($this->reviews->claim($id, Ctx::userId($r))));
    }

    public function release(Request $r, int $id): JsonResponse
    {
        $this->reviews->release($id, Ctx::userId($r));

        return Api::ok(['released' => true]);
    }

    /** POST tasks/{id}/actions {action: approve|reject|return|transfer|addsign, comment, rev, target_node_id?, resume_mode?, transfer_to?, addsign_user_ids?, addsign_mode?, data?} */
    public function act(Request $r, int $id): JsonResponse
    {
        $in = $r->validate([
            'action' => 'required|in:approve,reject,return,transfer,addsign', 'comment' => 'nullable|string|max:1000', 'rev' => 'nullable|integer',
            'target_node_id' => 'nullable|string|max:64', 'resume_mode' => 'nullable|in:restart,current', 'transfer_to' => 'nullable|integer',
            'addsign_user_ids' => 'nullable|array', 'addsign_user_ids.*' => 'integer', 'addsign_mode' => 'nullable|in:before,after', 'data' => 'nullable|array',
        ]);

        return Idempotency::run(Ctx::idemKey($r), 'flow.task.'.$id, 0, fn () => Api::ok($this->reviews->act($id, $in, $this->actor($r, 'platform'))));
    }

    public function batch(Request $r): JsonResponse
    {
        $in = $r->validate(['task_ids' => 'required|array|min:1|max:100', 'task_ids.*' => 'integer', 'action' => 'required|in:approve,reject', 'comment' => 'nullable|string|max:1000']);

        return Api::ok($this->reviews->batch(array_map('intval', $in['task_ids']), $in['action'], (string) ($in['comment'] ?? ''), $this->actor($r, 'platform')));
    }

    // ---- 实例 ----
    public function instances(Request $r): JsonResponse
    {
        [$page, $size] = $this->page($r);
        $q = DB::table('pf_instances');
        foreach (['status', 'purpose', 'role_type_code', 'flow_code', 'waiting_for'] as $f) {
            if ($r->filled($f)) {
                $q->where($f, (string) $r->query($f));
            }
        }
        foreach (['company_id', 'membership_id'] as $f) {
            if ($r->filled($f)) {
                $q->where($f, (int) $r->query($f));
            }
        }
        if ($r->filled('keyword')) {
            $q->where('instance_no', 'like', '%'.str_replace(['%', '_'], '', (string) $r->query('keyword')).'%');
        }
        if ($r->boolean('stuck')) {
            // 长时间无进展：72 小时没有动静的进行中实例
            $q->whereIn('status', ['running', 'suspended'])->where('last_activity_at', '<', now()->subHours(72));
        }
        $total = (clone $q)->count();
        $rows = $q->orderByDesc('id')->forPage($page, $size)->get();

        return Api::ok(['total' => $total, 'page' => $page, 'page_size' => $size, 'items' => $rows->map(fn ($i) => $this->view->brief($i))->all()]);
    }

    public function instance(Request $r, string $no): JsonResponse
    {
        $i = DB::table('pf_instances')->where('instance_no', $no)->first() ?? throw FlowException::notFound('申请不存在');

        return Api::ok($this->view->detail($i, true, Ctx::userId($r)));
    }

    /** POST instances/{no}/intervene {op, reason, params}；terminate / force_pass / 跳过缴费或考试 需要另一位管理员复核 */
    public function intervene(Request $r, string $no, Interventions $iv): JsonResponse
    {
        $in = $r->validate(['op' => 'required|string|in:'.implode(',', Interventions::OPS), 'reason' => 'required|string|max:500', 'params' => 'nullable|array']);
        $i = DB::table('pf_instances')->where('instance_no', $no)->first() ?? throw FlowException::notFound('申请不存在');

        return Idempotency::run(Ctx::idemKey($r), 'flow.iv.'.$no, 0, fn () => Api::ok($iv->request($i, $in['op'], (array) ($in['params'] ?? []), $in['reason'], $this->actor($r, 'platform'))));
    }

    public function interventions(Request $r): JsonResponse
    {
        [$page, $size] = $this->page($r);
        $q = DB::table('pf_interventions as v')->join('pf_instances as i', 'i.id', '=', 'v.instance_id')
            ->select('v.*', 'i.instance_no', 'i.company_id', 'i.purpose', 'i.role_type_code');
        if ($r->filled('status')) {
            $q->where('v.status', (string) $r->query('status'));
        }
        $total = (clone $q)->count();

        return Api::ok(['total' => $total, 'page' => $page, 'page_size' => $size, 'items' => $q->orderByDesc('v.id')->forPage($page, $size)->get()->map(fn ($v) => (array) $v)->all()]);
    }

    public function approveIntervention(Request $r, int $id, Interventions $iv): JsonResponse
    {
        $c = $r->validate(['comment' => 'nullable|string|max:500'])['comment'] ?? null;

        return Api::ok($iv->review($id, true, $c, $this->actor($r, 'platform')));
    }

    public function rejectIntervention(Request $r, int $id, Interventions $iv): JsonResponse
    {
        $c = $r->validate(['comment' => 'nullable|string|max:500'])['comment'] ?? null;

        return Api::ok($iv->review($id, false, $c, $this->actor($r, 'platform')));
    }
}
