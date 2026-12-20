<?php

namespace App\Http\Controllers;

use App\Acl\AclService;
use App\Acl\CompanyProbe;
use App\Http\Concerns\ResolvesRequestContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * AI 工作台权限名单（企业级）。
 *
 * GET  /acl/me          当前用户在 AI 工作台的角色与能力
 * GET  /acl/grants      授权名单（admin）
 * PUT  /acl/grants      整体替换授权名单（admin）
 * GET  /acl/candidates  企业成员（选人用；admin）
 */
class AclController extends Controller
{
    use ResolvesRequestContext;

    public function __construct(
        private readonly AclService $acl,
        private readonly CompanyProbe $probe,
    ) {}

    public function me(Request $request): JsonResponse
    {
        $companyId = $this->companyId($request);
        $userId = $this->userId($request);
        $ctx = $userId > 0 ? $this->acl->resolve($companyId, $userId) : ['role' => AclService::ROLE_NONE, 'permission_level' => '', 'is_platform' => false, 'inherited' => false, 'apps' => AclService::noApps()];
        $role = $ctx['role'];

        return response()->json([
            'data' => [
                'company_id' => $companyId,
                'user_id' => $userId,
                'role' => $role,
                'inherited' => $ctx['inherited'],
                'permission_level' => $ctx['permission_level'],
                'is_platform' => $ctx['is_platform'],
                'can' => [
                    'read' => AclService::allows($role, 'read'),
                    'write' => AclService::allows($role, 'write'),
                    'publish' => AclService::allows($role, 'publish'),
                    'experts' => AclService::allows($role, 'experts'),
                    'acl' => AclService::allows($role, 'acl'),
                    'builtin_experts' => $ctx['is_platform'] && $ctx['permission_level'] === 'super_admin',
                    'demo_data' => (bool) config('atomic.demo_data_enabled'),
                ],
                // R1：各项 AI 应用权限（管理员权限配置 → 基础设置 → AI 应用权限）。网关按它下发菜单，前端按它显示入口
                'apps' => $ctx['apps'] + ['cube_build_enabled' => (bool) config('cube_build.enabled', false)],
                'legacy_grant' => $userId > 0 && \App\Models\AiAclGrant::query()->where('company_id', $companyId)->where('user_id', $userId)->exists(),
            ],
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $companyId = $this->companyId($request);
        $grants = $this->acl->grants($companyId);

        // 把超管也列出来（只读，标 inherited），让管理员知道谁天然有权限
        $superAdmins = [];
        foreach ($this->probe->members($companyId, $this->userId($request)) as $m) {
            if (($m['permission_level'] ?? '') === 'super_admin') {
                $superAdmins[] = [
                    'user_id' => $m['user_id'],
                    'role' => AclService::ROLE_ADMIN,
                    'display_name' => $m['display_name'],
                    'inherited' => true,
                ];
            }
        }

        return response()->json(['data' => ['grants' => $grants, 'super_admins' => $superAdmins, 'roles' => AclService::ROLES]]);
    }

    public function replace(Request $request): JsonResponse
    {
        $this->requireAiCapability($request, 'acl', '只有 AI 管理员可以修改权限名单。');
        $companyId = $this->companyId($request);
        $data = $request->validate([
            'grants' => ['present', 'array'],
            'grants.*.user_id' => ['required', 'integer', 'min:1'],
            'grants.*.role' => ['required', 'string', 'in:admin,editor,viewer'],
            'grants.*.display_name' => ['sometimes', 'nullable', 'string', 'max:120'],
        ]);

        $this->acl->replace($companyId, $data['grants'], $this->userId($request));

        return response()->json(['data' => ['grants' => $this->acl->grants($companyId)]]);
    }

    public function candidates(Request $request): JsonResponse
    {
        $keyword = $request->query('keyword');

        return response()->json([
            'data' => $this->probe->members($this->companyId($request), $this->userId($request), is_string($keyword) ? $keyword : null),
        ]);
    }
}
