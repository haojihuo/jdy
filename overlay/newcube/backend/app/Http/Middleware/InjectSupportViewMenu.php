<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\BillingContext;
use App\Support\Jdy2\Jdy2SupportViewClient;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 往 GET /api/v1/users/menu 注入 Y3 代查看菜单（overlay 新增文件；契约 product/24 Y3）。由 Jdy2SupportViewServiceProvider 挂到 api 组最内层。
 *   平台企业超管 / 管理员：「平台管理」下 platform-manage_support-view「代查看」（分组表 g-customer 已登记）
 *   其他企业超管：顶级「安全」org-security 下 org-security_support-grants「平台协助授权」（没有「安全」时新建，放在「组织权限」后）
 * 开关关 / custops 没配、委托会话、代查看会话（只读 token）都不下发。
 */
class InjectSupportViewMenu
{
    private const PATH = 'api/v1/users/menu';

    public const PLATFORM_ITEM = ['routeKey' => 'platform-manage_support-view', 'title' => '代查看', 'localIcon' => 'menu-external-permission'];

    public const TENANT_ITEM = ['routeKey' => 'org-security_support-grants', 'title' => '平台协助授权', 'localIcon' => 'menu-external-permission'];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (! $request->isMethod('GET') || $request->path() !== self::PATH) {
            return $response;
        }
        if (! (bool) config('jdy2_support_view.enabled', false) || ! Jdy2SupportViewClient::configured()) {
            return $response;
        }
        if (! $response instanceof JsonResponse || $response->getStatusCode() !== 200) {
            return $response;
        }
        $cid = (int) $request->attributes->get('company_id', 0);
        if ($cid <= 0 || $request->attributes->get('jdy2_delegate') !== null || $request->attributes->get(Jdy2SupportViewGuard::ATTR) !== null) {
            return $response;
        }
        $data = $response->getData(true);
        if (! is_array($data) || ! isset($data['menus']) || ! is_array($data['menus'])) {
            return $response;
        }
        if (BillingContext::isPlatformAdmin($request)) {
            $data['menus'] = InjectLogCenterMenu::merge($data['menus'], ['routeKey' => 'platform-manage', 'title' => '平台管理', 'localIcon' => 'menu-platform-manage'], [self::PLATFORM_ITEM], [], ['user-center']);
        } elseif (! in_array($cid, (array) config('jdy2_support_view.platform_company_ids', [1]), true)
            && BillingContext::companyRole($request) === BillingContext::ROLE_SUPER_ADMIN) {
            $data['menus'] = InjectLogCenterMenu::merge($data['menus'], ['routeKey' => InjectLogCenterMenu::TENANT_PARENT, 'title' => '安全', 'localIcon' => 'menu-admin-permission'], [self::TENANT_ITEM], ['org-permission'], ['user-center']);
        } else {
            return $response;
        }
        $response->setData($data);

        return $response;
    }
}
