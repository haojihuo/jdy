<?php

namespace App\Modules\Sandbox\Http;

use App\Modules\Core\Services\DualReview;
use App\Modules\Sandbox\Services\SandboxService;
use App\Support\Api;
use App\Support\PartnerException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 平台端 /api/v1/partner/admin/sandbox/**（委托监管里的沙箱任务状态，契约 §8 platform-manage_partner-delegations）。
 * 提前销毁沙箱 = 删一个租户库，走 A 的双人审核（SANDBOX_DESTROY）。
 */
class AdminSandboxController
{
    public function __construct(private readonly SandboxService $svc) {}

    public function index(Request $r): JsonResponse
    {
        $q = DB::table('sbx_sandboxes')->orderByDesc('id');
        if ($r->filled('state')) {
            $q->where('state', strtoupper((string) $r->query('state')));
        }
        foreach (['delegation_id', 'customer_company_id', 'sandbox_company_id'] as $k) {
            if ($r->filled($k)) {
                $q->where($k, (int) $r->query($k));
            }
        }
        $size = max(1, min(100, (int) $r->query('page_size', 20)));
        $page = max(1, (int) $r->query('page', 1));
        $total = (clone $q)->count();
        $items = $q->forPage($page, $size)->get()->map(static fn ($s) => [
            'delegation_id' => (int) $s->delegation_id, 'customer_company_id' => (int) $s->customer_company_id,
            'sandbox_company_id' => $s->sandbox_company_id !== null ? (int) $s->sandbox_company_id : null,
            'state' => $s->state, 'progress' => (int) $s->progress, 'error' => $s->error, 'attempt' => (int) $s->attempt,
            'locked' => $s->locked_at !== null, 'billing_alias' => $s->billing_alias_at !== null,
            'created_at' => (string) $s->created_at, 'ready_at' => $s->ready_at, 'destroyed_at' => $s->destroyed_at,
        ])->all();

        return Api::ok(['items' => $items, 'total' => $total, 'page' => $page, 'page_size' => $size]);
    }

    public function show(int $id): JsonResponse
    {
        $data = $this->svc->statusShape($id);
        $data['publishes'] = DB::table('sbx_publishes')->where('delegation_id', $id)->orderByDesc('id')->get()->map(static fn ($p) => [
            'id' => (int) $p->id, 'submission_id' => (int) $p->submission_id, 'status' => $p->status, 'task_id' => $p->task_id, 'rollback_task_id' => $p->rollback_task_id,
            'published_at' => $p->published_at, 'rolled_back_at' => $p->rolled_back_at, 'report' => json_decode((string) $p->report_json, true),
        ])->all();
        $data['reviews'] = DB::table('sbx_reviews')->where('delegation_id', $id)->orderByDesc('id')->get(['id', 'submission_id', 'status', 'error', 'task_id', 'generated_at'])->all();

        return Api::ok($data);
    }

    public function task(Request $r, int $taskId): JsonResponse
    {
        if ($this->svc->delegationOfTask($taskId) === null) {
            throw new PartnerException('NOT_FOUND', '任务不存在', 404);
        }

        return Api::ok($this->svc->taskProgress($taskId, (int) $r->query('after_seq', 0)));
    }

    public function sync(int $id): JsonResponse
    {
        return Api::ok($this->svc->statusShape($id));
    }

    public function destroy(Request $r, int $id, DualReview $dual): JsonResponse
    {
        $row = DB::table('sbx_sandboxes')->where('delegation_id', $id)->first() ?? throw new PartnerException('NOT_FOUND', '这张委托单没有沙箱', 404);
        if ($row->state === 'DESTROYED') {
            throw PartnerException::stateConflict('DESTROYED', [], '沙箱已销毁');
        }
        $reviewId = $dual->request($r, 'SANDBOX_DESTROY', 'delegation', (string) $id, ['delegation_id' => $id], (string) $r->input('reason', ''));

        return Api::ok(['review' => DualReview::shape($reviewId)]);
    }
}
