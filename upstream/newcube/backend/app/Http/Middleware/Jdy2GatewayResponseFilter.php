<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\GatewayIdentity;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;
use Symfony\Component\HttpFoundation\Response;

/**
 * 网关响应过滤（overlay 新增文件，审计 Z-144、Z-180）。只处理下面几个只读接口的 200 响应，其余原样返回：
 *
 *  1. GET /api/v1/plans、/api/v1/plans/{id}：非平台企业只能看到「已上架且已确认」的套餐，
 *     未上架 / 未确认的（平台内部在配的、给个别客户的）过滤掉；单条命中过滤时回 404。
 *     写操作已由 RestrictPlatformPlanWrites 挡住，这里补读。问不到是不是平台企业时按非平台处理。
 *  2. GET /api/v1/users/menu：去掉配置里点名的 routeKey（默认是 4 个只有「敬请期待」的占位页）；
 *     父菜单因此变空的一并去掉。
 *  3. GET /api/v1/users/menu（Z-104）：给几个「不进侧栏」的 overlay 页面补下发 routeKey，前端据此做菜单准入：
 *       ai-insight、weboffice     所有已进入企业的成员；
 *       ai-system、ai-studio      ai-service 的 acl/me 说 can.read 的人（AI 有自己的一套授权，不等同于表单设计权限）；
 *                                 ai-service 问不到时退回「菜单里有 basic-settings_cube-system 的人」。
 *       ai-settings、ai-settings_rules  同上（AI 生成增强 A7：企业「AI 生成规则」页，入口在 AI 系统设置页）；
 *     这些页面前端都是 hideInMenu，多下发的条目不会显示在侧栏。hardsys-studio / hardsys_preview 在 InjectHardsysMenu 里按 can_manage 下发。
 *     这只是前端准入用的名单，接口权限仍由各服务自己判。
 *  4. GET /api/v1/users/menu（AI 生成增强，契约 17 · A1 / A7）：平台企业的超级管理员在「平台管理」下多两项
 *       platform-manage_ai-models（AI 模型主备）、platform-manage_ai-rules（AI 生成规则）；
 *     与 ai-service 的判断一致（ModelsController / 平台规则接口只认「平台企业 + super_admin」），其他人不下发。
 *     菜单里没有「平台管理」这一级时连它一起补上（排在「个人中心」之前），做法同 InjectBillingPlatformMenu。
 *  5. GET /api/v1/companies/me/subscription：扩展中心总开关开着时，最外层多一个 ext_center=true，手机端据此决定要不要查表单上的扩展
 *     （契约 product/76 第 14 节）。关着时原样返回，不读也不重写。
 */
class Jdy2GatewayResponseFilter
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $path = GatewayIdentity::apiPath($request);
        if ($path === null) {
            return $response;
        }
        // 第二轮 R3-02：打印取填写人姓名的那一条（守卫里唯一放行的 org/internal 路径）。不管下游回什么形态，
        // 成功时只留 display_name；解析不了就回空名字，绝不把原文透出去。
        if ($request->isMethod('GET') && preg_match('#^org/internal/platform-users/[1-9]\\d{0,17}/profile$#', $path) === 1) {
            return $this->trimDisplayName($response);
        }
        if (! $request->isMethod('GET') || ! $response instanceof JsonResponse || $response->getStatusCode() !== 200) {
            return $response;
        }

        if ($path === 'users/menu') {
            return $this->grantPlatformAiPages($request, $this->grantHiddenPages($request, $this->filterMenu($response)));
        }
        if ($path === 'companies/me/subscription') {
            return config('jdy2_enterprise_menu.ext_center') === true ? $this->markExtCenter($response) : $response;
        }
        if ((bool) config('jdy2_guard.plan_read_filter', true) && preg_match('#^plans(/\d+)?$#', $path) === 1) {
            return $this->filterPlans($request, $response, $path !== 'plans');
        }

        return $response;
    }

    /** 按对象读写，空对象不会变成空数组；最外层不是对象就不动 */
    private function markExtCenter(JsonResponse $response): JsonResponse
    {
        $data = $response->getData();
        if (! $data instanceof \stdClass) {
            return $response;
        }
        $data->ext_center = true;
        // 1.0 还写成 1.0，不变成 1
        $response->setEncodingOptions($response->getEncodingOptions() | JSON_PRESERVE_ZERO_FRACTION);
        $response->setData($data);

        return $response;
    }

    private function trimDisplayName(Response $response): Response
    {
        if ($response->getStatusCode() !== 200) {
            return $response;
        }
        $data = json_decode((string) $response->getContent(), true);
        $name = is_array($data) && isset($data['display_name']) && is_string($data['display_name']) ? $data['display_name'] : null;

        return response()->json(['display_name' => $name]);
    }

    private function filterMenu(JsonResponse $response): JsonResponse
    {
        $hidden = (array) config('jdy2_guard.menu_hidden_route_keys', []);
        if ($hidden === []) {
            return $response;
        }
        $data = $response->getData(true);
        if (! is_array($data) || ! isset($data['menus']) || ! is_array($data['menus'])) {
            return $response;
        }
        $data['menus'] = $this->pruneMenu($data['menus'], $hidden);
        $response->setData($data);

        return $response;
    }

    private function grantHiddenPages(Request $request, JsonResponse $response): JsonResponse
    {
        if (! (bool) config('jdy2_guard.menu_grant', true)) {
            return $response;
        }
        $companyId = GatewayIdentity::companyId($request);
        $userId = GatewayIdentity::userId($request);
        if ($companyId <= 0 || $userId <= 0) {
            return $response;
        }
        $data = $response->getData(true);
        if (! is_array($data) || ! isset($data['menus']) || ! is_array($data['menus'])) {
            return $response;
        }

        $titles = [
            'ai-insight' => 'AI 问数', 'weboffice' => '在线文档', 'ai-system' => 'AI 系统设置', 'ai-studio' => 'AI 生成工作台',
            'ai-settings' => 'AI 设置', 'ai-settings_rules' => 'AI 生成规则',
        ];
        $grant = (array) config('jdy2_guard.menu_grant_all', []);
        $aiKeys = (array) config('jdy2_guard.menu_grant_ai', []);
        if ($aiKeys !== []) {
            $canAi = $this->aiCanRead($companyId, $userId);
            if ($canAi === null) {
                $canAi = $this->hasRouteKey($data['menus'], 'basic-settings_cube-system');
            }
            if ($canAi) {
                $grant = array_merge($grant, $aiKeys);
            }
        }
        // 被配置点名隐藏的 routeKey 不能在这里又加回去
        $hidden = (array) config('jdy2_guard.menu_hidden_route_keys', []);

        $changed = false;
        foreach (array_unique($grant) as $key) {
            $key = (string) $key;
            if ($key === '' || in_array($key, $hidden, true) || $this->hasRouteKey($data['menus'], $key)) {
                continue;
            }
            $data['menus'][] = ['routeKey' => $key, 'title' => $titles[$key] ?? $key];
            $changed = true;
        }
        if ($changed) {
            $response->setData($data);
        }

        return $response;
    }

    /** 平台 AI 页面（模型主备、生成规则）的标题与图标 */
    private const PLATFORM_AI_TITLES = [
        'platform-manage_ai-models' => 'AI 模型主备',
        'platform-manage_ai-rules' => 'AI 生成规则',
        'platform-manage_sys-ai-prompts' => 'AI 提示词库', // 平台后台 X4
        'platform-manage_sys-ai-patterns' => 'AI 模式库',
        'platform-manage_sys-ai-experts' => 'AI 行业专家',
        'platform-manage_sys-ai-quota' => 'AI 额度与限流', // 平台后台 Y4
        'platform-manage_sys-ai-tools' => 'AI 小工具模板',
        'platform-manage_guide-chat' => 'AI 配置助手', // 教程问答 + 平台配置（product/guide、product/34）
        'platform-manage_sys-guide' => '教程资料库',
        'platform-manage_biz-flow' => '业务流程', // 业务流程图（product/biz-flow）
        'platform-manage_cost-accounting' => '成本核算', // 成本核算器（product/billing-handoff/CC-成本核算器.md），只给平台超管
    ];

    /** 「AI 小工具模板」跟着扩展中心总开关改叫「扩展模板」，其余照表 */
    private static function platformAiTitle(string $key): string
    {
        if ($key === 'platform-manage_sys-ai-tools' && config('jdy2_enterprise_menu.ext_center') === true) {
            return '扩展模板';
        }

        return self::PLATFORM_AI_TITLES[$key] ?? $key;
    }

    /** 侧栏图标以后端下发的 localIcon 为准；没写的用 menu-system-manage */
    private const PLATFORM_AI_ICONS = [
        'platform-manage_biz-flow' => 'menu-approval-flow',
        'platform-manage_cost-accounting' => 'menu-data-factory',
    ];

    /**
     * 第 4 条：平台企业的超级管理员在「平台管理」下多「AI 模型主备」「AI 生成规则」。
     * 问不到是不是平台企业（null）按不是处理：平台专属页面宁可不下发。
     */
    private function grantPlatformAiPages(Request $request, JsonResponse $response): JsonResponse
    {
        $keys = array_values(array_filter(array_map('strval', (array) config('jdy2_guard.menu_platform_ai', []))));
        if ($keys === []) {
            return $response;
        }
        $companyId = GatewayIdentity::companyId($request);
        $userId = GatewayIdentity::userId($request);
        if ($companyId <= 0 || $userId <= 0) {
            return $response;
        }
        $data = $response->getData(true);
        if (! is_array($data) || ! isset($data['menus']) || ! is_array($data['menus'])) {
            return $response;
        }
        if (GatewayIdentity::isPlatformCompany($companyId, $userId) !== true) {
            return $response;
        }
        if (! GatewayIdentity::isSuperAdmin($companyId, $userId)) {
            // R1：平台企业的管理员在「AI 应用权限」里勾了「教程问答」的，只多下发教程问答、教程资料库两页
            $apps = \App\Support\Jdy2\AiAppAccess::aiApps($companyId, $userId);
            $keys = is_array($apps) && ($apps['guide'] ?? false) === true
                ? array_values(array_intersect($keys, ['platform-manage_guide-chat', 'platform-manage_sys-guide']))
                : [];
            if ($keys === []) {
                return $response;
            }
        }
        $hidden = (array) config('jdy2_guard.menu_hidden_route_keys', []);
        $keys = array_values(array_filter($keys, fn (string $k): bool => ! in_array($k, $hidden, true) && ! $this->hasRouteKey($data['menus'], $k)));
        if ($keys === []) {
            return $response;
        }

        $menus = $data['menus'];
        $parentAt = null;
        foreach ($menus as $i => $item) {
            if (is_array($item) && ($item['routeKey'] ?? null) === 'platform-manage') {
                $parentAt = $i;
                break;
            }
        }
        if ($parentAt === null) {
            // 与上游菜单模板里的「平台管理」同名同图标；排在「个人中心」之前，没有则放最后（同 InjectBillingPlatformMenu）
            $at = count($menus);
            foreach ($menus as $i => $item) {
                if (is_array($item) && ($item['routeKey'] ?? null) === 'user-center') {
                    $at = $i;
                    break;
                }
            }
            array_splice($menus, $at, 0, [['routeKey' => 'platform-manage', 'title' => '平台管理', 'localIcon' => 'menu-platform-manage', 'children' => []]]);
            $parentAt = $at;
        }
        $children = isset($menus[$parentAt]['children']) && is_array($menus[$parentAt]['children']) ? $menus[$parentAt]['children'] : [];
        foreach ($keys as $key) {
            $children[] = ['routeKey' => $key, 'title' => self::platformAiTitle($key), 'localIcon' => self::PLATFORM_AI_ICONS[$key] ?? 'menu-system-manage'];
        }
        $menus[$parentAt]['children'] = array_values($children);
        $data['menus'] = $menus;
        $response->setData($data);

        return $response;
    }

    /** 当前用户有没有 AI 建系统的读权限。null = ai-service 没配置 / 问不到（调用方走兜底规则）。结果缓存 60 秒。 */
    private function aiCanRead(int $companyId, int $userId): ?bool
    {
        $base = rtrim((string) config('atomic.ai_url', ''), '/');
        if ($base === '') {
            return null;
        }
        $cacheKey = 'jdy2:menu:ai_can_read:'.$companyId.':'.$userId;
        try {
            $cached = Cache::get($cacheKey);
            if (is_bool($cached)) {
                return $cached;
            }
            // X-Gateway-Internal-Token 由全局出站中间件自动带
            $r = Http::timeout(3)->acceptJson()->withHeaders([
                'X-Company-Id' => (string) $companyId,
                'X-User-Id' => (string) $userId,
            ])->get($base.'/api/v1/ai/acl/me');
            if (! $r->successful()) {
                return null;
            }
            $can = $r->json('data.can.read') === true;
            Cache::put($cacheKey, $can, 60);

            return $can;
        } catch (Throwable $e) {
            Log::warning('jdy2_guard.menu_ai_acl_failed', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /** @param array<int, mixed> $nodes */
    private function hasRouteKey(array $nodes, string $key): bool
    {
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }
            if (($node['routeKey'] ?? null) === $key) {
                return true;
            }
            if (isset($node['children']) && is_array($node['children']) && $this->hasRouteKey($node['children'], $key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, mixed>  $nodes
     * @param  array<int, string>  $hidden
     * @return array<int, mixed>
     */
    private function pruneMenu(array $nodes, array $hidden): array
    {
        $out = [];
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                $out[] = $node;

                continue;
            }
            if (in_array((string) ($node['routeKey'] ?? ''), $hidden, true)) {
                continue;
            }
            if (isset($node['children']) && is_array($node['children']) && $node['children'] !== []) {
                $kids = $this->pruneMenu($node['children'], $hidden);
                if ($kids === []) {
                    // 原来有子菜单、过滤后一个不剩：父节点只是个空壳，一起去掉
                    continue;
                }
                $node['children'] = $kids;
            }
            $out[] = $node;
        }

        return $out;
    }

    private function filterPlans(Request $request, JsonResponse $response, bool $single): JsonResponse
    {
        $companyId = GatewayIdentity::companyId($request);
        if ($companyId <= 0 || GatewayIdentity::isPlatformCompany($companyId, GatewayIdentity::userId($request)) === true) {
            return $response;
        }
        $data = $response->getData(true);
        if (! is_array($data)) {
            return $response;
        }

        if ($single) {
            // 可能是 {…套餐…} 或 {data: {…}}
            $row = isset($data['data']) && is_array($data['data']) && ! array_is_list($data['data']) ? $data['data'] : $data;
            if (! $this->planVisible($row)) {
                return response()->json(['message' => '套餐不存在'], 404);
            }

            return $response;
        }

        if (array_is_list($data)) {
            $response->setData(array_values(array_filter($data, fn ($row) => ! is_array($row) || $this->planVisible($row))));
        } elseif (isset($data['data']) && is_array($data['data']) && array_is_list($data['data'])) {
            $data['data'] = array_values(array_filter($data['data'], fn ($row) => ! is_array($row) || $this->planVisible($row)));
            $response->setData($data);
        }

        return $response;
    }

    /** @param array<string, mixed> $row */
    private function planVisible(array $row): bool
    {
        // 字段不存在时不据此过滤（上游字段改名不能把套餐列表过滤成空）
        if (array_key_exists('status', $row) && (int) $row['status'] !== 1) {
            return false;
        }
        if (array_key_exists('confirmed', $row) && (int) $row['confirmed'] !== 1 && $row['confirmed'] !== true) {
            return false;
        }
        if (! empty($row['internal_only'])) {
            return false;
        }

        return true;
    }
}
