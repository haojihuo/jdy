<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\BillingContext;
use App\Support\Jdy2\LogCenterGateway;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 往 GET /api/v1/users/menu 注入日志中心菜单（overlay 新增文件，平台后台 X2；A3 LG6 / LG7）。
 * 由 LogCenterBridgeServiceProvider 挂到 api 组最内层（先注入、后由 Jdy2PlatformMenuGrouper 分组），分组表 g-audit 已登记平台 10 个 key。
 *
 * 平台端（「平台管理」下，只给平台企业超管 / 管理员，BillingContext::isPlatformAdmin，与接口同一判断）：
 *   platform-manage_log-login / log-audit / log-events / log-ai / log-billing / log-security / log-system / log-tail / log-access / log-timeline
 * 企业端（顶级「安全」org-security，超管 / 管理员；员工不下发，员工从头像下拉进「我的登录记录」）：
 *   org-security_login-log、org-security_operation-log（超管 / 管理员）；org-security_platform-ops、org-security_delegation-ops（仅超管）
 *   操作日志在免费版也下发，页面里提示升级（E5：权益在接口上判）。
 * LOG_CENTER_UI_ENABLED=false 或 LOG_GATEWAY_TOKEN 没配 → 都不下发；LOG_CENTER_TENANT_ENABLED=false → 只不下发企业端。
 * 委托会话的菜单由 Jdy2DelegationMenu 按白名单整块裁掉（不在白名单里）。
 */
class InjectLogCenterMenu
{
    private const PATH = 'api/v1/users/menu';

    public const PARENT = 'platform-manage';

    public const TENANT_PARENT = 'org-security';

    /** @var list<array{routeKey: string, title: string, localIcon: string}> */
    public const ITEMS = [
        ['routeKey' => 'platform-manage_log-timeline', 'title' => '企业 / 用户时间线', 'localIcon' => 'menu-customer-manage'],
        ['routeKey' => 'platform-manage_log-login', 'title' => '登录日志', 'localIcon' => 'menu-internal-org'],
        ['routeKey' => 'platform-manage_log-audit', 'title' => '操作审计', 'localIcon' => 'menu-enterprise-audit'],
        ['routeKey' => 'platform-manage_log-events', 'title' => '业务事件', 'localIcon' => 'menu-approval-flow'],
        ['routeKey' => 'platform-manage_log-ai', 'title' => 'AI 调用', 'localIcon' => 'menu-cube-dynamic-system'],
        ['routeKey' => 'platform-manage_log-billing', 'title' => '计费流水', 'localIcon' => 'menu-package-config'],
        ['routeKey' => 'platform-manage_log-security', 'title' => '安全事件', 'localIcon' => 'menu-admin-permission'],
        ['routeKey' => 'platform-manage_log-system', 'title' => '系统运行', 'localIcon' => 'menu-system-manage'],
        ['routeKey' => 'platform-manage_log-tail', 'title' => '最近日志', 'localIcon' => 'menu-data-factory'],
        ['routeKey' => 'platform-manage_log-access', 'title' => '谁看过日志', 'localIcon' => 'menu-external-permission'],
    ];

    /** 企业端：routeKey => [标题, 图标, 只给超管] */
    public const TENANT_ITEMS = [
        'org-security_login-log' => ['登录日志', 'menu-internal-org', false],
        'org-security_operation-log' => ['操作日志', 'menu-enterprise-audit', false],
        'org-security_platform-ops' => ['平台操作记录', 'menu-admin-permission', true],
        'org-security_delegation-ops' => ['委托操作', 'menu-external-permission', true],
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethod('GET') || $request->path() !== self::PATH) {
            return $response;
        }
        if (! LogCenterGateway::enabled() || ! LogCenterGateway::configured()) {
            return $response;
        }
        if (! $response instanceof JsonResponse || $response->getStatusCode() !== 200) {
            return $response;
        }
        if ((int) $request->attributes->get('company_id', 0) <= 0 || $request->attributes->get('jdy2_delegate') !== null) {
            return $response;
        }
        $data = $response->getData(true);
        if (! is_array($data) || ! isset($data['menus']) || ! is_array($data['menus'])) {
            return $response;
        }

        $menus = $data['menus'];
        $role = BillingContext::companyRole($request);
        $isSuper = $role === BillingContext::ROLE_SUPER_ADMIN;
        $isAdmin = $isSuper || $role === BillingContext::ROLE_ADMIN;

        if ((bool) config('jdy2_log_center.tenant.enabled', true) && $isAdmin) {
            $items = [];
            foreach (self::TENANT_ITEMS as $key => [$title, $icon, $superOnly]) {
                if (! $superOnly || $isSuper) {
                    $items[] = ['routeKey' => $key, 'title' => $title, 'localIcon' => $icon];
                }
            }
            $menus = self::merge($menus, ['routeKey' => self::TENANT_PARENT, 'title' => '安全', 'localIcon' => 'menu-admin-permission'], $items, ['org-permission'], ['user-center']);
        }
        if (BillingContext::isPlatformAdmin($request)) {
            $menus = self::merge($menus, ['routeKey' => self::PARENT, 'title' => '平台管理', 'localIcon' => 'menu-platform-manage'], self::ITEMS, [], ['user-center']);
        }

        $data['menus'] = $menus;
        $response->setData($data);

        return $response;
    }

    /**
     * 把 items 并进顶级节点 parent 的 children（已有的 routeKey 不重复加，递归查）；没有该顶级节点时新建：
     * 放在 after 里第一个找到的节点后面，否则 before 里第一个找到的节点前面，否则末尾。
     *
     * @param  array<int, mixed>  $menus
     * @param  array{routeKey: string, title: string, localIcon: string}  $parent
     * @param  list<array{routeKey: string, title: string, localIcon: string}>  $items
     * @param  list<string>  $after
     * @param  list<string>  $before
     * @return array<int, mixed>
     */
    public static function merge(array $menus, array $parent, array $items, array $after, array $before): array
    {
        $menus = array_values($menus);
        $parentAt = null;
        foreach ($menus as $i => $item) {
            if (is_array($item) && ($item['routeKey'] ?? null) === $parent['routeKey']) {
                $parentAt = $i;
                break;
            }
        }
        if ($parentAt === null) {
            $at = null;
            foreach ($after as $key) {
                foreach ($menus as $i => $item) {
                    if (is_array($item) && ($item['routeKey'] ?? null) === $key) {
                        $at = $i + 1;
                        break 2;
                    }
                }
            }
            if ($at === null) {
                foreach ($before as $key) {
                    foreach ($menus as $i => $item) {
                        if (is_array($item) && ($item['routeKey'] ?? null) === $key) {
                            $at = $i;
                            break 2;
                        }
                    }
                }
            }
            $at ??= count($menus);
            array_splice($menus, $at, 0, [$parent + ['children' => []]]);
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
        foreach ($items as $item) {
            if (! isset($have[$item['routeKey']])) {
                $children[] = $item;
            }
        }
        $menus[$parentAt]['children'] = array_values($children);

        return $menus;
    }
}
