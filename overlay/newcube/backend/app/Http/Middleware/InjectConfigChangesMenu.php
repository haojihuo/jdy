<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\BillingContext;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 往 GET /api/v1/users/menu 的「平台管理」下加「配置变更单」（overlay 新增文件，平台后台 Y5；A4 §2.1 sys-changes）。
 *   platform-manage_sys-changes   配置变更单   views/platform-manage/sys-changes
 * 写法照 InjectOpsConfigMenu（W4）：只给平台企业超管 / 管理员；没有「平台管理」这一级时连同它一起补上；分组表 g-system 已登记。
 * OPS_CONFIG_CHANGES_ENABLED=false（或 W4 的 OPS_CONFIG_STATUS_ENABLED=false）时不下发。执行器开关关着也下发（页面只读 + 横幅说明）。
 */
class InjectConfigChangesMenu
{
    private const PATH = 'api/v1/users/menu';

    public const PARENT = 'platform-manage';

    public const ITEM = ['routeKey' => 'platform-manage_sys-changes', 'title' => '配置变更单', 'localIcon' => 'menu-enterprise-audit'];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethod('GET') || $request->path() !== self::PATH) {
            return $response;
        }
        if (! (bool) config('jdy2_config_changes.enabled', true) || ! (bool) config('jdy2_ops_config.enabled', true)) {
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
        $have = false;
        $walk = function (array $nodes) use (&$walk, &$have): void {
            foreach ($nodes as $c) {
                if (is_array($c) && isset($c['routeKey'])) {
                    if ($c['routeKey'] === self::ITEM['routeKey']) {
                        $have = true;
                    }
                    if (isset($c['children']) && is_array($c['children'])) {
                        $walk($c['children']);
                    }
                }
            }
        };
        $walk($children);
        if (! $have) {
            $children[] = self::ITEM;
        }
        $menus[$parentAt]['children'] = array_values($children);

        $data['menus'] = $menus;
        $response->setData($data);

        return $response;
    }
}
