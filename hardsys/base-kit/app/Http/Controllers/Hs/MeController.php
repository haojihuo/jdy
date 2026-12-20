<?php

namespace App\Http\Controllers\Hs;

use App\Hs\Hs;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** 前端壳启动时调用：我是谁、我有哪些权限点、系统菜单 + 平台成员/部门选择器数据。 */
final class MeController extends Controller
{
    public function me(): JsonResponse
    {
        $user = Hs::user();
        $perms = Hs::permissions();
        $menus = array_values(array_filter(Hs::manifest()->menus(), function (array $m) use ($perms, $user) {
            $need = $m['permission'] ?? null;

            return $need === null || isset($perms[$need]) || $user->isSuperAdmin();
        }));

        return response()->json([
            'user' => $user->toArray(),
            'permissions' => (object) $perms,
            'system' => ['name' => Hs::manifest()->name(), 'slug' => Hs::manifest()->slug(), 'base_path' => config('hs.base_path')],
            'menus' => $menus,
        ]);
    }

    public function users(Request $request): JsonResponse
    {
        $ids = array_values(array_filter(array_map('intval', explode(',', (string) $request->query('ids', ''))), fn ($v) => $v > 0));
        $r = Hs::platform()->users(
            Hs::user(),
            (string) $request->query('keyword', ''),
            $request->query('dept_id') !== null ? (int) $request->query('dept_id') : null,
            $ids,
            min(100, max(1, (int) $request->query('limit', 50))),
        );

        return response()->json(['items' => $r['items'] ?? []]);
    }

    public function depts(): JsonResponse
    {
        $r = Hs::platform()->orgTree(Hs::user());

        return response()->json(['items' => $r['items'] ?? []]);
    }
}
