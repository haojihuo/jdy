<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * 往 GET /api/v1/users/menu 的结果里加一级菜单「费用中心」（overlay 新增文件，由 PlanCenterBridgeServiceProvider 挂到 api 组）。
 *
 * 套餐钱包 D 包（契约 product/10 D7）：原「套餐中心」改名「费用中心」，routeKey 仍是 plan-center（老链接、首页卡片、AI 额度角标都指向它）。
 * 上游菜单模板里万一已经有 plan-center 这一项（有人在平台菜单模板表里加过），也把标题统一改成「费用中心」。
 *
 * 企业所有成员都能看（只读）。平台企业不加（菜单里有「平台管理」，或 company-service 订阅快照 is_platform=true），
 * 平台企业的套餐在「平台管理 → 套餐配置」里管。
 * 位置：放在「平台管理」/「个人中心」这类收尾菜单之前，没有则放最后（问卷、写死系统等 overlay 菜单之后）。
 */
class InjectPlanCenterMenu
{
    private const PATH = 'api/v1/users/menu';

    private const ROUTE_KEY = 'plan-center';

    /** 菜单标题（D7：原「套餐中心」） */
    private const TITLE = '费用中心';

    /** 费用中心排在这些菜单前面 */
    private const BEFORE = ['platform-manage', 'user-center'];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethod('GET') || $request->path() !== self::PATH) {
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
        $menus = $data['menus'];

        $keys = array_map(static fn ($m) => is_array($m) ? ($m['routeKey'] ?? null) : null, $menus);
        $existing = array_search(self::ROUTE_KEY, $keys, true);
        // 平台企业的人缺省不下发（他们不需要套餐，页面里也只显示「平台企业，无需套餐」；平台的计费在「平台管理」下的 5 个菜单里）。
        // 第二轮 R3-08 曾临时改成缺省下发，因为当时 plan-center 页面有菜单准入、入口点进去是 403；
        // 现在前端对平台企业隐藏了入口并去掉了这个页面的准入，所以改回缺省不下发。PLAN_CENTER_MENU_FOR_PLATFORM=true 可以强制下发。
        if (! (bool) config('jdy2_guard.plan_center_for_platform', false)) {
            if (in_array('platform-manage', $keys, true) || $this->isPlatformCompany($request, $companyId)) {
                if ($existing !== false) {
                    // 菜单模板表里来的 plan-center 也去掉（D7：费用中心对平台企业不下发）
                    array_splice($menus, (int) $existing, 1);
                    $data['menus'] = $menus;
                    $response->setData($data);
                }

                return $response;
            }
        }
        if ($existing !== false) {
            // 已有（菜单模板表里来的）：只统一标题。去掉 i18nKey，前端才会显示 title 而不是旧的翻译
            $menus[$existing]['title'] = self::TITLE;
            unset($menus[$existing]['i18nKey']);
            $data['menus'] = $menus;
            $response->setData($data);

            return $response;
        }

        $entry = ['routeKey' => self::ROUTE_KEY, 'title' => self::TITLE, 'localIcon' => 'menu-package-config'];

        $at = count($menus);
        foreach ($keys as $i => $key) {
            if (in_array($key, self::BEFORE, true)) {
                $at = $i;
                break;
            }
        }
        array_splice($menus, $at, 0, [$entry]);

        $data['menus'] = $menus;
        $response->setData($data);

        return $response;
    }

    /**
     * 平台企业编号只在 company-service 的 PLATFORM_COMPANY_ID 里，网关不知道，问一次订阅快照（3 秒超时）。
     * 问不到就当普通企业处理：页面自己也会显示「平台企业，无需套餐」。
     */
    private function isPlatformCompany(Request $request, int $companyId): bool
    {
        $base = rtrim((string) config('atomic.company_url'), '/');
        if ($base === '') {
            return false;
        }
        try {
            $r = Http::timeout(3)->withHeaders([
                'Accept' => 'application/json',
                'X-Company-Id' => (string) $companyId,
                'X-User-Id' => (string) (int) $request->attributes->get('user_id', 0),
            ])->get($base.'/api/v1/companies/me/subscription');

            return $r->successful() && $r->json('is_platform') === true;
        } catch (Throwable) {
            return false;
        }
    }
}
