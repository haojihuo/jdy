<?php

namespace App\Http\Controllers;

use App\Audit\Audit;
use App\Http\Actor;
use App\Rbac\BuiltinRoles;
use App\Rbac\Catalog;
use App\Rbac\Directory;
use App\Rbac\RoleChangeService;
use App\Rbac\SodChecker;
use App\Support\Api;
use App\Support\OpsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 角色：列表 / 详情（role:view 或 staff:view）；新建 / 修改 / 删除一律提交变更单（role:edit，L3 要 2FA 凭证），复核见 RoleChangeController。
 * 权限点树、SoD 规则与检查、数据范围定义也在这里（都是只读的字典类接口）。
 */
class RoleController
{
    public function index(Request $request): JsonResponse
    {
        Actor::requirePerm($request, 'ops:system:role:view', 'ops:system:staff:view');
        $counts = DB::table('ops_staff_roles')->join('ops_staff', 'ops_staff.id', '=', 'ops_staff_roles.staff_id')
            ->where('ops_staff.status', 'active')->groupBy('role_id')->select('role_id', DB::raw('COUNT(*) AS n'))->pluck('n', 'role_id');
        $pending = DB::table('ops_role_changes')->where('status', 'pending')->where('subject_type', 'role')->whereNotNull('subject_id')->pluck('id', 'subject_id');
        $all = count(Catalog::keys());
        $items = DB::table('ops_roles')->orderByDesc('builtin')->orderBy('id')->get()->map(function ($r) use ($counts, $pending, $all) {
            $perms = $r->code === BuiltinRoles::SUPER ? $all : DB::table('ops_role_permissions')->where('role_id', $r->id)->count();

            return $this->brief($r) + [
                'perm_count' => $perms,
                'staff_count' => (int) ($counts[$r->id] ?? 0),
                'pending_change_id' => isset($pending[$r->id]) ? (int) $pending[$r->id] : null,
            ];
        })->all();

        return Api::ok(['items' => $items, 'perm_total' => $all]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        Actor::requirePerm($request, 'ops:system:role:view', 'ops:system:staff:view');
        $r = DB::table('ops_roles')->where('id', $id)->first();
        if ($r === null) {
            throw new OpsException('ROLE_NOT_FOUND', '角色不存在', 404);
        }
        $perms = Directory::rolePerms($r);
        $staff = DB::table('ops_staff_roles')->join('ops_staff', 'ops_staff.id', '=', 'ops_staff_roles.staff_id')->where('role_id', $id)
            ->orderBy('ops_staff.id')->get(['ops_staff.id', 'ops_staff.name', 'ops_staff.status'])
            ->map(fn ($s) => ['id' => (int) $s->id, 'name' => $s->name, 'status' => $s->status])->all();
        $pending = DB::table('ops_role_changes')->where('status', 'pending')->where('subject_key', 'role:'.$id)->value('id');

        return Api::ok($this->brief($r) + [
            'permissions' => $perms,
            'staff' => $staff,
            'sod' => $r->code === BuiltinRoles::SUPER ? [] : SodChecker::check($perms),
            'pending_change_id' => $pending === null ? null : (int) $pending,
        ]);
    }

    public function store(Request $request, RoleChangeService $svc): JsonResponse
    {
        $a = Actor::requirePerm($request, 'ops:system:role:edit');
        Actor::requireStepUp($request, $a);
        $v = $request->validate([
            'name' => ['required', 'string', 'max:64'],
            'code' => ['nullable', 'string', 'max:64'],
            'description' => ['nullable', 'string', 'max:500'],
            'permissions' => ['present', 'array', 'max:500'],
            'permissions.*' => ['string', 'max:120'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $c = $svc->submitCreate($a, $v, $v['note'] ?? null);
        Audit::log($request, 'ops.role.change_submit', 3, 'ops_role_change', (int) $c->id, ['kind' => 'role.create', 'name' => $v['name'], 'perm_count' => count($v['permissions'])]);

        return Api::ok($svc->present($c, $a), 'ok', 201);
    }

    public function update(Request $request, int $id, RoleChangeService $svc): JsonResponse
    {
        $a = Actor::requirePerm($request, 'ops:system:role:edit');
        Actor::requireStepUp($request, $a);
        $v = $request->validate([
            'name' => ['sometimes', 'nullable', 'string', 'max:64'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'permissions' => ['sometimes', 'nullable', 'array', 'max:500'],
            'permissions.*' => ['string', 'max:120'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $c = $svc->submitUpdate($a, $id, $v, $v['note'] ?? null);
        Audit::log($request, 'ops.role.change_submit', 3, 'ops_role_change', (int) $c->id, ['kind' => 'role.update', 'role_id' => $id]);

        return Api::ok($svc->present($c, $a), 'ok', 201);
    }

    public function destroy(Request $request, int $id, RoleChangeService $svc): JsonResponse
    {
        $a = Actor::requirePerm($request, 'ops:system:role:edit');
        Actor::requireStepUp($request, $a);
        $note = $request->input('note');
        $c = $svc->submitDelete($a, $id, is_string($note) ? $note : null);
        Audit::log($request, 'ops.role.change_submit', 3, 'ops_role_change', (int) $c->id, ['kind' => 'role.delete', 'role_id' => $id]);

        return Api::ok($svc->present($c, $a), 'ok', 201);
    }

    /** 权限点树（按菜单分组；勾选用） */
    public function permissions(Request $request): JsonResponse
    {
        Actor::requirePerm($request, 'ops:system:role:view', 'ops:system:staff:view');
        $groups = [];
        foreach (Catalog::GROUPS as $g => $title) {
            $groups[$g] = ['key' => $g, 'title' => $title, 'items' => []];
        }
        foreach (Catalog::all() as $p) {
            $groups[$p['group']]['items'][] = $p + ['action' => substr($p['key'], strrpos($p['key'], ':') + 1)];
        }

        return Api::ok([
            'groups' => array_values($groups),
            'total' => count(Catalog::keys()),
            'actions' => Catalog::ACTIONS,
            'levels' => [1 => '普通', 2 => '二次确认（填原因）', 3 => '双人 + 2FA', 4 => '双人 + 冷静期'],
        ]);
    }

    public function sodRules(Request $request): JsonResponse
    {
        Actor::requirePerm($request, 'ops:system:role:view', 'ops:system:staff:view');

        return Api::ok(['items' => SodChecker::rules()]);
    }

    /** {role_ids?, permissions?, staff_id?} → 冲突（并集后判断） */
    public function sodCheck(Request $request): JsonResponse
    {
        Actor::requirePerm($request, 'ops:system:role:view', 'ops:system:staff:view');
        $v = $request->validate([
            'role_ids' => ['nullable', 'array', 'max:50'],
            'role_ids.*' => ['integer', 'min:1'],
            'permissions' => ['nullable', 'array', 'max:500'],
            'permissions.*' => ['string', 'max:120'],
            'staff_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $roleIds = array_map('intval', $v['role_ids'] ?? []);
        if (! empty($v['staff_id']) && ! isset($v['role_ids'])) {
            $roleIds = Directory::roleIdsOf((int) $v['staff_id']);
        }
        $agg = Directory::permsOfRoles($roleIds);
        $perms = $agg['perms'];
        foreach ($v['permissions'] ?? [] as $p) {
            if (Catalog::exists($p)) {
                $perms[] = $p;
            }
        }
        $conflicts = $agg['is_super'] ? [] : SodChecker::check(array_values(array_unique($perms)));

        return Api::ok(['conflicts' => $conflicts, 'blocked' => SodChecker::blocked($conflicts)]);
    }

    /** 数据范围的定义（模块与类型） */
    public function scopeDefinitions(Request $request): JsonResponse
    {
        Actor::requirePerm($request, 'ops:system:staff:view');

        return Api::ok([
            'modules' => [['key' => 'customer', 'label' => '企业客户'], ['key' => 'partner', 'label' => '合作伙伴'], ['key' => '*', 'label' => '全部模块']],
            'types' => [['key' => 'all', 'label' => '全部'], ['key' => 'companies', 'label' => '指定客户'], ['key' => 'partners', 'label' => '指定伙伴']],
            'note' => '本波只存储与下发（/ops/me、网关属性、custops 头 X-Ops-Scope）；各业务服务接入过滤前等同「全部」。',
        ]);
    }

    /** @return array<string, mixed> */
    private function brief(object $r): array
    {
        return [
            'id' => (int) $r->id,
            'code' => $r->code,
            'name' => $r->name,
            'description' => $r->description,
            'builtin' => (bool) $r->builtin,
            'locked' => $r->code === BuiltinRoles::SUPER,
            'version' => (int) $r->version,
        ];
    }
}
