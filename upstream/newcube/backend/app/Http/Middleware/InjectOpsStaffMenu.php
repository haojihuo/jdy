<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\BillingContext;
use App\Support\Jdy2\OpsDirectory;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 往 GET /api/v1/users/menu 的「平台管理」下加「员工与角色」（overlay 新增文件，平台后台 Y1）：
 *
 *   platform-manage_sys-staff   员工与角色（员工、角色、权限点、待复核、我的二次验证）   views/platform-manage/sys-staff   分组 g-system
 *
 * 只给平台企业的超管 / 管理员（BillingContext::isPlatformAdmin，与守卫 ops_staff 规则同一个判断；页面里每一块再按权限点显示）；
 * OPS_STAFF_UI_ENABLED=false 或 ops-service 没接入（ATOMIC_OPS_URL / OPS_GATEWAY_TOKEN 为空）时不下发。写法照 InjectPageAdminMenu。
 * 由 Jdy2OpsServiceProvider 追加到 api 组末尾（最内层）：先注入、再经 ResponseFilter / Grouper（F5 过滤在 Grouper 里）/ Delegation。
 */
class InjectOpsStaffMenu
{
    private const PATH = 'api/v1/users/menu';

    public const PARENT = 'platform-manage';

    /** @var list<array{routeKey: string, title: string, localIcon: string}> */
    public const ITEMS = [
        ['routeKey' => 'platform-manage_sys-staff', 'title' => '员工与角色', 'localIcon' => 'menu-admin-permission'],
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethod('GET') || $request->path() !== self::PATH) {
            return $response;
        }
        if (! (bool) config('jdy2_ops.ui_enabled', true) || ! OpsDirectory::configured()) {
            return $response;
        }
        if (! $response instanceof JsonResponse || $response->getStatusCode() !== 200) {
            return $response;
        }
        if ((int) $request->attributes->get('company_id', 0) <= 0) {
            return $response;
        }
        $data = $response->getData(true);
        if (! is_array($data) || ! isset($data['menus']) || ! is_array($data['menus'])) {
            return $response;
        }
        if (! BillingContext::isPlatformAdmin($request)) {
            return $response;
        }

        $menus = $data['menus'];
        $parentAt = null;
        foreach ($menus as $i => $item) {
            if (is_array($item) && ($item['routeKey'] ?? null) === self::PARENT) {
                $parentAt = $i;
                break;
            }
        }
        if ($parentAt === null) {
            $parent = ['routeKey' => self::PARENT, 'title' => '平台管理', 'localIcon' => 'menu-platform-manage', 'children' => []];
            $at = count($menus);
            foreach ($menus as $i => $item) {
                if (is_array($item) && ($item['routeKey'] ?? null) === 'user-center') {
                    $at = $i;
                    break;
                }
            }
            array_splice($menus, $at, 0, [$parent]);
            $parentAt = $at;
        }

        $children = isset($menus[$parentAt]['children']) && is_array($menus[$parentAt]['children']) ? $menus[$parentAt]['children'] : [];
        $have = [];
        $walk = function (array $nodes) use (&$walk, &$have): void {
            foreach ($nodes as $c) {
                if (is_array($c) && isset($c['routeKey'])) {
                    $have[(string) $c['routeKey']] = true;
                    if (isset($c['children']) && is_array($c['children'])) {
                        $walk($c['children']);
                    }
                }
            }
        };
        $walk($children);
        foreach (self::ITEMS as $item) {
            if (! isset($have[$item['routeKey']])) {
                $children[] = $item;
            }
        }
        $menus[$parentAt]['children'] = array_values($children);

        $data['menus'] = $menus;
        $response->setData($data);

        return $response;
    }
}
