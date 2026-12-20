<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\BillingContext;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 往 GET /api/v1/users/menu 的「平台管理」下加「系统设置」的 8 个只读页（overlay 新增文件，平台后台 W4；A4 §2.1、C2、C5）。
 * 由 Jdy2OpsConfigServiceProvider 挂到 api 组、放在 api 组最内层（先注入、后由 Jdy2PlatformMenuGrouper 分组），分组表 g-system 已登记这 8 个 key。
 *
 *   platform-manage_sys-overview   功能开关与接入状态   views/platform-manage/sys-overview
 *   platform-manage_sys-channels   消息与通道           views/platform-manage/sys-channels
 *   platform-manage_sys-docs       文档与打印           views/platform-manage/sys-docs
 *   platform-manage_sys-qr-h5      二维码与移动 H5      views/platform-manage/sys-qr-h5
 *   platform-manage_sys-storage    存储与备份           views/platform-manage/sys-storage
 *   platform-manage_sys-domain     域名与证书           views/platform-manage/sys-domain
 *   platform-manage_sys-guards     安全强制开关         views/platform-manage/sys-guards
 *   platform-manage_sys-growth     注册与推广           views/platform-manage/sys-growth
 *
 * 只给平台企业的超管 / 管理员（BillingContext::isPlatformAdmin，与接口同一个判断）；OPS_CONFIG_STATUS_ENABLED=false 时不下发。
 * 写法照 InjectBillingPlatformMenu：没有「平台管理」这一级时连同它一起补上。
 */
class InjectOpsConfigMenu
{
    private const PATH = 'api/v1/users/menu';

    public const PARENT = 'platform-manage';

    /** @var list<array{routeKey: string, title: string, localIcon: string}> */
    public const ITEMS = [
        ['routeKey' => 'platform-manage_sys-overview', 'title' => '功能开关与接入状态', 'localIcon' => 'menu-basic-settings'],
        ['routeKey' => 'platform-manage_sys-channels', 'title' => '消息与通道', 'localIcon' => 'menu-message-push'],
        ['routeKey' => 'platform-manage_sys-docs', 'title' => '文档与打印', 'localIcon' => 'menu-cube'],
        ['routeKey' => 'platform-manage_sys-qr-h5', 'title' => '二维码与移动 H5', 'localIcon' => 'menu-qr-code'],
        ['routeKey' => 'platform-manage_sys-storage', 'title' => '存储与备份', 'localIcon' => 'menu-data-factory'],
        ['routeKey' => 'platform-manage_sys-domain', 'title' => '域名与证书', 'localIcon' => 'menu-external-org'],
        ['routeKey' => 'platform-manage_sys-guards', 'title' => '安全强制开关', 'localIcon' => 'menu-enterprise-audit'],
        ['routeKey' => 'platform-manage_sys-growth', 'title' => '注册与推广', 'localIcon' => 'menu-external-permission'],
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethod('GET') || $request->path() !== self::PATH) {
            return $response;
        }
        if (! (bool) config('jdy2_ops_config.enabled', true)) {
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
