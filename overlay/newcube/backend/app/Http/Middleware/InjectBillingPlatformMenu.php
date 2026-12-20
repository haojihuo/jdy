<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\BillingContext;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 往 GET /api/v1/users/menu 的「平台管理」下加 5 个计费菜单（overlay 新增文件，套餐钱包 D 包；契约 product/10 §7 F 包）。
 * 由 BillingBridgeServiceProvider 挂到 api 组。
 *
 *   platform-manage
 *     ├─ platform-manage_billing-plans      套餐与价格   views/platform-manage/billing-plans
 *     ├─ platform-manage_billing-meters     计量项       views/platform-manage/billing-meters
 *     ├─ platform-manage_billing-companies  企业费用     views/platform-manage/billing-companies
 *     ├─ platform-manage_billing-finance    财务审核     views/platform-manage/billing-finance
 *     └─ platform-manage_billing-reports    报表与对账   views/platform-manage/billing-reports
 *
 * routeKey 按 elegant-router 的规则由目录名生成（platform-manage/<dir> → platform-manage_<dir>），与上游已有的
 * platform-manage_package-config 等同一种写法。不带 i18nKey：前端在没有 i18nKey 时显示 title。
 * 只给「平台企业的管理员」（BillingContext::isPlatformAdmin，与 /billing/admin/* 转发同一个判断）下发；
 * 菜单里没有「平台管理」这一级（平台企业的管理员但没有任何平台菜单权限）时，连同「平台管理」一起补上。
 * 前端 views 还没建好时，未知 routeKey 会被前端清洗掉，不会出现死链。
 */
class InjectBillingPlatformMenu
{
    private const PATH = 'api/v1/users/menu';

    public const PARENT = 'platform-manage';

    /** @var list<array{routeKey: string, title: string, localIcon: string}> */
    public const ITEMS = [
        ['routeKey' => 'platform-manage_billing-plans', 'title' => '套餐与价格', 'localIcon' => 'menu-package-config'],
        ['routeKey' => 'platform-manage_billing-meters', 'title' => '计量项', 'localIcon' => 'menu-system-manage'],
        ['routeKey' => 'platform-manage_billing-companies', 'title' => '企业费用', 'localIcon' => 'menu-customer-manage'],
        ['routeKey' => 'platform-manage_billing-finance', 'title' => '财务审核', 'localIcon' => 'menu-enterprise-audit'],
        ['routeKey' => 'platform-manage_billing-reports', 'title' => '报表与对账', 'localIcon' => 'menu-data-factory'],
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethod('GET') || $request->path() !== self::PATH) {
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
            // 和上游菜单模板里的「平台管理」同名同图标；排在「个人中心」之前，没有则放最后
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
        foreach ($children as $c) {
            if (is_array($c) && isset($c['routeKey'])) {
                $have[(string) $c['routeKey']] = true;
            }
        }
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
