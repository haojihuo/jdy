<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\BillingContext;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 往 GET /api/v1/users/menu 的「平台管理」下加 1 页（overlay 新增文件，企业官网 S5；契约 product/28 §1 S5）：
 *
 *   platform-manage_sys-website   企业官网（站点管理 / 主题库 / 区块库 / 内容安全 / 行业起稿模板）   views/platform-manage/sys-website   分组 g-content
 *
 * 只给平台企业的超管 / 管理员（BillingContext::isPlatformAdmin，与 Jdy2PlatformRouteGuard 的 platform_admin 同一个判断）；
 * JDY2_WEBSITE_ADMIN_MENU=false 时不下发（接口仍在，靠网关守卫 / ops.perm 与 site-service 两道把关）。写法照 InjectPageAdminMenu。
 * 由 Jdy2WebsiteAdminServiceProvider 追加到 api 组末尾（最内层）：先注入、再经 ResponseFilter / Grouper / Delegation。
 */
class InjectWebsiteAdminMenu
{
    private const PATH = 'api/v1/users/menu';

    public const PARENT = 'platform-manage';

    /** @var list<array{routeKey: string, title: string, localIcon: string}> */
    public const ITEMS = [
        ['routeKey' => 'platform-manage_sys-website', 'title' => '企业官网', 'localIcon' => 'menu-product-listing'],
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethod('GET') || $request->path() !== self::PATH) {
            return $response;
        }
        if (! (bool) config('jdy2_website_admin.menu', true)) {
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

        $data['menus'] = self::inject($data['menus']);
        $response->setData($data);

        return $response;
    }

    /**
     * 纯函数：把 ITEMS 加到「平台管理」下（没有就建父节点，放在 user-center 前）；已有同 key（含已分组的子孙）不重复加。
     *
     * @param  array<int, mixed>  $menus
     * @return array<int, mixed>
     */
    public static function inject(array $menus): array
    {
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

        return array_values($menus);
    }
}
