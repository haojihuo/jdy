<?php

namespace App\Http\Middleware;

use App\Survey\PlatformProbe;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * R1（2026-12-17）：问卷管理端要「组织权限 → 管理员权限配置 → 基础设置 → AI 应用权限 → 问卷管理」。
 * 企业超管天然有；管理员要勾这一项；普通员工没有。需登录填写（/fill/*）和公开填写不经过这里。
 * 挂在 gateway.context、actor 之后（企业号、用户号已经认出来）。
 */
class RequireSurveyManage
{
    public function __construct(private readonly PlatformProbe $probe) {}

    public function handle(Request $request, Closure $next): Response
    {
        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);
        if (! $this->probe->canManageSurveys($companyId, $userId)) {
            return response()->json([
                'code' => 'SURVEY_FORBIDDEN',
                'message' => '当前账号没有「问卷管理」权限，请联系企业超级管理员在「组织权限 → 管理员权限配置 → 基础设置 → AI 应用权限」中开通。',
            ], 403);
        }

        return $next($request);
    }
}
