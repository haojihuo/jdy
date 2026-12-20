<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\BillingContext;
use App\Support\Jdy2\GatewayIdentity;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 往 GET /api/v1/users/menu 追加企业端一级菜单「官网」（overlay 新增文件，企业官网 S3；契约 product/28 S3、H2）：
 *
 *   website                    官网
 *     ├─ website_overview      概览        views/website/overview
 *     ├─ website_editor        页面编辑    views/website/editor
 *     ├─ website_style         风格        views/website/style
 *     ├─ website_content       内容        views/website/content
 *     ├─ website_settings      站点设置    views/website/settings
 *     └─ website_publish       发布与版本  views/website/publish
 *   （开通向导 website_wizard 由 S4 提供页面，hideInMenu + activeMenu=website_overview，不进菜单）
 *
 * 谁能看到：
 *   1. 有企业上下文；JDY2_WEBSITE_MENU 不为 false；
 *   2. 角色在 jdy2_website_menu.roles 里（缺省 企业超管 + 管理员 = 27 §9「官网管理员，默认超管」，真正的写权限由 site-service 判）；
 *   3. 套餐有 f_website，口径同 page-service RequireBillingFeature / 网关 EnforceBillingFeatures：
 *      平台企业 / 计费总开关关 / 不接计费或问不到快照 / 快照 exempt 或 enforce=false / 快照没有这个键 → 放行；
 *      只有快照里 f_website 明确为 0/false 才隐藏。
 * 由 Jdy2WebsiteMenuServiceProvider 在 booted 里追加到 api 组末尾（最内层）。幂等：已有 website 就不再加。
 */
class InjectWebsiteMenu
{
    private const PATH = 'api/v1/users/menu';

    public const FEATURE = 'f_website';

    public const ROUTE_KEY = 'website';

    /** @var list<array{routeKey: string, title: string, localIcon: string}> */
    public const CHILDREN = [
        ['routeKey' => 'website_overview', 'title' => '概览', 'localIcon' => 'menu-website'],
        ['routeKey' => 'website_editor', 'title' => '页面编辑', 'localIcon' => 'menu-website'],
        ['routeKey' => 'website_style', 'title' => '风格', 'localIcon' => 'menu-website'],
        ['routeKey' => 'website_content', 'title' => '内容', 'localIcon' => 'menu-website'],
        ['routeKey' => 'website_settings', 'title' => '站点设置', 'localIcon' => 'menu-website'],
        ['routeKey' => 'website_publish', 'title' => '发布与版本', 'localIcon' => 'menu-website'],
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethod('GET') || $request->path() !== self::PATH) {
            return $response;
        }
        if (! (bool) config('jdy2_website_menu.menu', true)) {
            return $response;
        }
        if (! $response instanceof JsonResponse || $response->getStatusCode() !== 200) {
            return $response;
        }
        $companyId = (int) $request->attributes->get('company_id', 0);
        if ($companyId <= 0) {
            return $response;
        }
        $data = $response->getData(true);
        if (! is_array($data) || ! isset($data['menus']) || ! is_array($data['menus'])) {
            return $response;
        }
        foreach ($data['menus'] as $item) {
            if (is_array($item) && ($item['routeKey'] ?? null) === self::ROUTE_KEY) {
                return $response;
            }
        }
        if (! self::roleAllowed($request)) {
            return $response;
        }
        if (! self::featureAllowed($companyId, GatewayIdentity::userId($request))) {
            return $response;
        }

        $menus = $data['menus'];
        $entry = ['routeKey' => self::ROUTE_KEY, 'title' => '官网', 'localIcon' => 'menu-website', 'children' => self::CHILDREN];
        // 放在「个人中心」之前（没有就追加到末尾）；套餐中心是 prepend 最外层，仍会排在最后
        $at = count($menus);
        foreach ($menus as $i => $item) {
            if (is_array($item) && ($item['routeKey'] ?? null) === 'user-center') {
                $at = $i;
                break;
            }
        }
        array_splice($menus, $at, 0, [$entry]);

        $data['menus'] = array_values($menus);
        $response->setData($data);

        return $response;
    }

    public static function roleAllowed(Request $request): bool
    {
        $roles = config('jdy2_website_menu.roles', [BillingContext::ROLE_SUPER_ADMIN, BillingContext::ROLE_ADMIN]);
        $roles = is_array($roles) ? $roles : [];

        return in_array(BillingContext::companyRole($request), $roles, true);
    }

    /** f_website 是否可用（见类注释第 3 条；只有快照明确关掉才 false） */
    public static function featureAllowed(int $companyId, int $userId = 0): bool
    {
        if ($companyId <= 0) {
            return false;
        }
        if (! (bool) config('atomic.billing_enforce', true)) {
            return true;
        }
        if (GatewayIdentity::isPlatformCompany($companyId, $userId) === true) {
            return true;
        }
        $snap = EnforceBillingFeatures::snapshot($companyId);
        if ($snap === null) {
            return true;
        }
        if (($snap['exempt'] ?? false) === true || ($snap['enforce'] ?? true) === false) {
            return true;
        }
        $features = $snap['features'] ?? null;
        if (! is_array($features) || ! array_key_exists(self::FEATURE, $features)) {
            return true;
        }
        $on = $features[self::FEATURE];

        return ! ($on === 0 || $on === '0' || $on === false || $on === null);
    }
}
