<?php

namespace App\Http\Controllers\Internal;

use App\Gateway\PermissionResolver;
use App\Http\Controllers\Controller;
use App\Models\HsAudit;
use App\Models\HsScope;
use App\Models\HsServiceAccount;
use App\Models\HsSystem;
use App\Platform\PlatformProbe;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 沙箱里 base-kit 的平台数据 SDK 落点（方案 §4.1「平台数据 SDK」/ §4.2「对内」）。
 * 经 unix socket 进来，ServiceAccountAuth 已定下 system / company；这里逐请求校 scope、全量审计、字段脱敏。
 * 第 1 批：users.search / org.tree / perms.resolve / whoami；forms / workflow 第 2 批接。
 */
class SdkController extends Controller
{
    public function __construct(
        private readonly PlatformProbe $probe,
        private readonly PermissionResolver $permissions,
    ) {}

    public function whoami(Request $request): JsonResponse
    {
        $system = $this->system($request);

        return response()->json([
            'system' => ['id' => $system->id, 'slug' => $system->slug, 'name' => $system->name, 'company_id' => $system->company_id],
            'scopes' => $system->scopes()->where('enabled', true)->pluck('scope')->values(),
        ]);
    }

    /** GET /internal/v1/users?keyword=&dept_id=&ids=1,2 */
    public function users(Request $request): JsonResponse
    {
        $system = $this->system($request);
        if ($deny = $this->requireScope($request, $system, 'platform.users.read', 'sdk.users.search')) {
            return $deny;
        }
        $keyword = $request->query('keyword');
        $deptId = $request->filled('dept_id') ? (int) $request->query('dept_id') : null;
        $ids = array_values(array_filter(array_map('intval', explode(',', (string) $request->query('ids', '')))));

        $items = $this->probe->searchMembers($system->company_id, $this->actor($request), is_string($keyword) ? $keyword : null, $deptId, (int) $request->query('limit', 50));
        if ($ids !== []) {
            // 按 id 精确取（显示姓名用）：成员接口不支持 ids，先拿第一页 100 人，不在里面的逐个走带缓存的 member()
            $byId = [];
            foreach ($this->probe->searchMembers($system->company_id, $this->actor($request), null, null, 100) as $m) {
                $byId[$m['user_id']] = $m;
            }
            $items = [];
            foreach ($ids as $id) {
                if (isset($byId[$id])) {
                    $items[] = $byId[$id];
                } else {
                    $m = $this->probe->member($system->company_id, $id);
                    $items[] = ['user_id' => $id, 'display_name' => $m['display_name'], 'level' => $m['level'], 'primary_dept_id' => $m['primary_dept_id'], 'primary_dept_name' => null, 'dept_ids' => $m['dept_ids']];
                }
            }
        }
        $this->audit($request, $system, 'sdk.users.search', 'ok', ['keyword' => $keyword, 'dept_id' => $deptId, 'ids' => count($ids), 'n' => count($items)]);

        return response()->json(['items' => $items]);
    }

    public function orgTree(Request $request): JsonResponse
    {
        $system = $this->system($request);
        if ($deny = $this->requireScope($request, $system, 'platform.org.read', 'sdk.org.tree')) {
            return $deny;
        }
        $items = $this->probe->deptTree($system->company_id, $this->actor($request));
        $this->audit($request, $system, 'sdk.org.tree', 'ok', ['n' => count($items)]);

        return response()->json(['items' => $items]);
    }

    /** GET /internal/v1/perms/resolve?user_id= → 该成员在本系统的权限点与数据范围 */
    public function resolvePerms(Request $request): JsonResponse
    {
        $system = $this->system($request);
        if ($deny = $this->requireScope($request, $system, 'platform.perms.read', 'sdk.perms.resolve')) {
            return $deny;
        }
        $userId = (int) $request->query('user_id', 0);
        if ($userId <= 0) {
            return response()->json(['code' => 'HS_BAD_REQUEST', 'message' => 'user_id 必填'], 422);
        }
        $m = $this->probe->member($system->company_id, $userId);
        $perms = $this->permissions->resolve($system, $userId, $m['level'], $m['dept_ids']);
        $this->audit($request, $system, 'sdk.perms.resolve', 'ok', ['user_id' => $userId, 'n' => count($perms)]);

        return response()->json([
            'user' => ['user_id' => $userId, 'display_name' => $m['display_name'], 'level' => $m['level'], 'dept_ids' => $m['dept_ids'], 'primary_dept_id' => $m['primary_dept_id']],
            'permissions' => (object) $perms,
            'ttl' => (int) config('hardsys.platform.cache_ttl'),
        ]);
    }

    // ---- 公共能力：签名已定、实现待第 4 批 b（依赖同事给测试 cid）。先校 scope 再回 501，让业务代码的容错路径现在就能被测到 ----

    /** POST /internal/v1/notify {user_ids[], title, content, link?, level?} */
    public function notify(Request $request): JsonResponse
    {
        return $this->pending($request, 'platform.messages.send', 'sdk.notify', ['user_ids' => ['required', 'array', 'min:1'], 'user_ids.*' => ['integer', 'min:1'], 'title' => ['required', 'string', 'max:120'], 'content' => ['required', 'string', 'max:4000'], 'link' => ['nullable', 'string', 'max:500'], 'level' => ['nullable', 'in:info,warn,urgent']], '站内信');
    }

    /** POST /internal/v1/approvals/start {flow_key, payload, applicant_id} */
    public function startApproval(Request $request): JsonResponse
    {
        return $this->pending($request, 'platform.workflow.start', 'sdk.approvals.start', ['flow_key' => ['required', 'string', 'max:64'], 'payload' => ['required', 'array'], 'applicant_id' => ['required', 'integer', 'min:1']], '平台审批');
    }

    /** GET /internal/v1/approvals/tasks?user_id=&status=&flow_key=&page=&page_size= */
    public function tasks(Request $request): JsonResponse
    {
        return $this->pending($request, 'platform.workflow.tasks', 'sdk.approvals.tasks', ['user_id' => ['required', 'integer', 'min:1'], 'status' => ['nullable', 'in:todo,done,all']], '审批待办');
    }

    /** POST /internal/v1/approvals/tasks/{task}/act {action, comment?, to_user_id?} */
    public function actTask(Request $request, string $task): JsonResponse
    {
        return $this->pending($request, 'platform.workflow.tasks', 'sdk.approvals.act', ['action' => ['required', 'in:approve,reject,transfer,addsign'], 'comment' => ['nullable', 'string', 'max:2000'], 'to_user_id' => ['nullable', 'integer', 'min:1']], '审批处理');
    }

    /** @param array<string, mixed> $rules */
    private function pending(Request $request, string $scope, string $action, array $rules, string $label): JsonResponse
    {
        $system = $this->system($request);
        if ($deny = $this->requireScope($request, $system, $scope, $action)) {
            return $deny;
        }
        $v = validator($request->isMethod('GET') ? $request->query() : $request->all(), $rules);
        if ($v->fails()) {
            return response()->json(['code' => 'HS_INVALID', 'message' => (string) $v->errors()->first(), 'errors' => $v->errors()->toArray()], 422);
        }
        $this->audit($request, $system, $action, 'not_implemented', ['scope' => $scope]);

        return response()->json(['code' => 'HS_NOT_IMPLEMENTED', 'message' => "{$label}能力尚未开通（平台侧接口待接入），请稍后在平台里处理", 'scope' => $scope], 501);
    }

    private function requireScope(Request $request, HsSystem $system, string $scope, string $action): ?JsonResponse
    {
        $ok = HsScope::query()->where('system_id', $system->id)->where('scope', $scope)->where('enabled', true)->exists();
        if ($ok) {
            return null;
        }
        $this->audit($request, $system, $action, 'denied', ['scope' => $scope]);

        return response()->json(['code' => 'HS_SCOPE_DENIED', 'message' => "本系统没有开通 {$scope}", 'scope' => $scope], 403);
    }

    private function system(Request $request): HsSystem
    {
        /** @var HsSystem $s */
        $s = $request->attributes->get('system');

        return $s;
    }

    /** 以谁的身份问平台：SDK 调用方会把当前用户带在 X-HS-On-Behalf；没有就用 0（company-service 只要 company 头） */
    private function actor(Request $request): int
    {
        return (int) $request->header('X-HS-On-Behalf', 0);
    }

    /** @param array<string, mixed> $detail */
    private function audit(Request $request, HsSystem $system, string $action, string $result, array $detail = []): void
    {
        /** @var HsServiceAccount $acct */
        $acct = $request->attributes->get('service_account');
        HsAudit::record('service', $action, [
            'system_id' => $system->id,
            'company_id' => $system->company_id,
            'user_id' => $this->actor($request) ?: null,
        ], $result, $acct->account, $detail);
    }
}
