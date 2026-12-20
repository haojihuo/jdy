<?php

namespace App\Http\Controllers;

use App\Support\Api;
use App\SupportView\SupportViewAudit;
use App\SupportView\SupportViewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Y3 代查看·企业端「授权平台协助」（路径相对 /api/v1/tenant/support-grants；support.gate:tenant = 网关口令 + 企业超管 + 非平台企业）。
 *   GET  /                    生效授权 + 最近授权（含每张授权下的申请与会话，员工只显示「平台客服 张*」）
 *   POST /                    生成授权 {minutes: 15–240, ticket_no?, note?}；范围固定只读；同时只能有一张生效授权
 *   POST /{id}/revoke         撤销 {reason?}：进行中的会话立即结束（网关侧下一次请求即 401）
 * 每次访问的明细（逐请求）由网关从 log-service 回查（side=support），不经过这里。
 */
class SupportViewTenantController extends Controller
{
    public function __construct(private readonly SupportViewService $svc)
    {
    }

    public function index(Request $request): JsonResponse
    {
        return Api::ok($this->svc->tenantOverview($this->cid($request)));
    }

    public function store(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'minutes' => 'required|integer',
            'ticket_no' => 'nullable|string|max:64',
            'note' => 'nullable|string|max:200',
        ])->validate();
        $name = rawurldecode((string) $request->headers->get('X-User-Name', ''));
        $grant = $this->svc->createGrant($this->cid($request), (int) $request->attributes->get('user_id'), $name !== '' ? $name : null,
            (int) $v['minutes'], $v['ticket_no'] ?? null, $v['note'] ?? null);
        SupportViewAudit::record($request, 'tenant', 'grant_create', 2, [
            'company_id' => $this->cid($request), 'target_type' => 'support_grant', 'target_id' => (string) $grant['id'],
            'diff' => ['minutes' => $grant['minutes'], 'scope' => 'readonly', 'expires_at' => $grant['expires_at']],
        ]);

        return Api::ok($grant, 'ok', 201);
    }

    public function revoke(Request $request, int $id): JsonResponse
    {
        $reason = $request->input('reason');
        $out = $this->svc->revokeGrant($this->cid($request), (int) $request->attributes->get('user_id'), $id, is_string($reason) ? $reason : null);
        SupportViewAudit::record($request, 'tenant', 'grant_revoke', 2, [
            'company_id' => $this->cid($request), 'target_type' => 'support_grant', 'target_id' => (string) $id,
            'diff' => ['ended_sessions' => $out['ended_sessions']],
        ]);

        return Api::ok($out);
    }

    private function cid(Request $request): int
    {
        return (int) $request->attributes->get('company_id', 0);
    }
}
