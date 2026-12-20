<?php

namespace App\Modules\Sandbox\Http;

use App\Modules\Core\Services\DualReview;
use App\Modules\Sandbox\Services\ResidualService;
use App\Support\Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 平台端 /api/v1/partner/admin/sandbox/residuals/**（委托第二批 W1）：沙箱发布 / 回滚的残留清理队列。
 * 处理（重试 / 标记已处理）一律双人：这里发起，另一位平台管理员在 /api/v1/partner/admin/reviews/{id}/approve 通过后执行。
 */
class AdminResidualController
{
    public function __construct(private readonly ResidualService $svc) {}

    public function index(Request $r): JsonResponse
    {
        $size = max(1, min(100, (int) $r->query('page_size', 20)));
        $page = max(1, (int) $r->query('page', 1));

        return Api::ok($this->svc->list($r->query(), $page, $size));
    }

    public function show(int $id): JsonResponse
    {
        return Api::ok($this->svc->show($id));
    }

    /** body: {delegation_id, ids: int[], action: RETRY|DISMISS, reason} */
    public function request(Request $r, DualReview $dual): JsonResponse
    {
        $p = $this->svc->prepareRequest((int) $r->input('delegation_id', 0), (string) $r->input('action', ''), (array) $r->input('ids', []));
        $reviewId = $dual->request($r, ResidualService::ACTION, 'sbx_residual_dlg', (string) $p['delegation_id'], $p, (string) $r->input('reason', ''));
        $this->svc->markRequested($p['ids'], $reviewId);

        return Api::ok(['review' => DualReview::shape($reviewId)]);
    }

    /** 把 G 第一批已结束的不完整发布 / 回滚、平台放弃后又写进生产的发布补进队列（幂等） */
    public function harvest(): JsonResponse
    {
        return Api::ok(['created' => $this->svc->harvestLegacy() + $this->svc->harvestAbandoned()]);
    }
}
