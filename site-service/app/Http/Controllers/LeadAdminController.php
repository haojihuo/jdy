<?php

namespace App\Http\Controllers;

use App\Site\Leads\LeadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 企业端「没送达的留言」（G4 2026-12-19）：官网概览卡片用。
 * 只有官网管理员能看（site.tenant 里的 site.admin）；站点按网关给的企业号取（site.site），只看得到自己企业的留言。
 *   GET  /api/v1/website/leads/undelivered        表单拒收 / 还在自动重试的留言（解密后的内容 + 原因）
 *   POST /api/v1/website/leads/{id}/retry         按当前绑定的表单重新投递一条
 *   POST /api/v1/website/leads/{id}/dismiss       已线下处理：清掉内容，不再显示
 */
class LeadAdminController extends Controller
{
    public function __construct(private readonly LeadService $leads) {}

    public function undelivered(Request $request): JsonResponse
    {
        return $this->ok($this->leads->undelivered($this->site($request), (int) $request->query('limit', 50)));
    }

    public function retry(Request $request, string $id): JsonResponse
    {
        return $this->ok($this->leads->retryOne($this->site($request), (int) $id));
    }

    public function dismiss(Request $request, string $id): JsonResponse
    {
        $this->leads->dismiss($this->site($request), (int) $id);

        return $this->ok(['dismissed' => true]);
    }
}
