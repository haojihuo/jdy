<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\HsSystem;
use App\Platform\PlatformProbe;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** 当前成员视角：我能不能管写死系统、我的左侧栏该挂哪些系统。 */
class MeController extends Controller
{
    public function __construct(private readonly PlatformProbe $probe) {}

    public function me(Request $request): JsonResponse
    {
        $m = $this->probe->member((int) $request->attributes->get('company_id'), (int) $request->attributes->get('user_id'));

        return response()->json([
            'user_id' => $m['user_id'],
            'level' => $m['level'],
            'dept_ids' => $m['dept_ids'],
            'can_manage' => in_array($m['level'], ['super_admin', 'admin'], true),
        ]);
    }

    /** 左侧栏一级菜单：已部署且对我可见的系统 */
    public function menu(Request $request): JsonResponse
    {
        $companyId = (int) $request->attributes->get('company_id');
        $userId = (int) $request->attributes->get('user_id');
        $m = $this->probe->member($companyId, $userId);
        $items = HsSystem::query()
            ->where('company_id', $companyId)
            ->where('status', 'deployed')
            ->whereNotNull('current_deployment_id')
            ->orderBy('id')
            ->get()
            ->filter(fn (HsSystem $s) => $s->visibleTo($userId, $m['level'], $m['dept_ids']))
            ->map(fn (HsSystem $s) => ['id' => $s->id, 'slug' => $s->slug, 'name' => $s->name, 'icon' => $s->menu_icon, 'entry_path' => '/hs/'.$s->slug.'/'])
            ->values();

        return response()->json(['items' => $items, 'can_manage' => in_array($m['level'], ['super_admin', 'admin'], true)]);
    }

    /** 选人 / 选部门（可见性、角色映射配置用） */
    public function members(Request $request): JsonResponse
    {
        $companyId = (int) $request->attributes->get('company_id');
        $userId = (int) $request->attributes->get('user_id');
        $items = $this->probe->searchMembers($companyId, $userId, $request->query('keyword'), $request->filled('dept_id') ? (int) $request->query('dept_id') : null, 50);

        return response()->json(['items' => $items]);
    }

    public function depts(Request $request): JsonResponse
    {
        $companyId = (int) $request->attributes->get('company_id');
        $userId = (int) $request->attributes->get('user_id');

        return response()->json(['items' => $this->probe->deptTree($companyId, $userId)]);
    }
}
