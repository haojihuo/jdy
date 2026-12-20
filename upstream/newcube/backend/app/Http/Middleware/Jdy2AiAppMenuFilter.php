<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\AiAppAccess;
use App\Support\Jdy2\GatewayIdentity;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * R1（2026-12-17）：按「组织权限 → 管理员权限配置 → 基础设置 → AI 应用权限」整理 GET /api/v1/users/menu（overlay 新增文件）。
 *
 * 前端的路由准入（requiresServerMenu）只认这里下发的 routeKey，所以去掉了菜单 = 侧栏不显示 + 直接改网址也进不去（403 页）。
 *
 *   没有「AI 生成系统」  去掉 ai-system、ai-studio、ai-settings、ai-settings_rules
 *   没有「AI 问数」      去掉 ai-insight
 *   没有「AI 小工具」    去掉 ai-tools（填表时用工具不受影响）
 *   没有「教程问答」    去掉 platform-manage_guide-chat、platform-manage_sys-guide
 *   没有「问卷管理」    去掉 survey 及 survey_* 所有页面
 *   有「自定义页面」    补下发 custom-page-studio（设计工作台，不进侧栏）；没有就去掉
 *
 * 由 Jdy2AiAppMenuServiceProvider 放在 api 组最外层（所有菜单注入器、整理器之后才看到最终菜单）。
 * 企业超管：AI 各项由 ai-service 回全有；自定义页面、问卷管理按超管放行。问不到的一律按没有处理。
 */
class Jdy2AiAppMenuFilter
{
    private const PATH = 'api/v1/users/menu';

    private const STUDIO_KEYS = ['ai-system', 'ai-studio', 'ai-settings', 'ai-settings_rules'];

    private const GUIDE_KEYS = ['platform-manage_guide-chat', 'platform-manage_sys-guide'];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethod('GET') || $request->path() !== self::PATH) {
            return $response;
        }
        if (! $response instanceof JsonResponse || $response->getStatusCode() !== 200 || ! (bool) config('jdy2_guard.ai_app_menu', true)) {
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

        $apps = AiAppAccess::aiApps($companyId, $userId) ?? [];
        $drop = [];
        if (($apps['studio'] ?? 'none') === 'none') {
            $drop = array_merge($drop, self::STUDIO_KEYS);
        }
        if (($apps['insight'] ?? 'none') === 'none') {
            $drop[] = 'ai-insight';
        }
        if (($apps['tools'] ?? false) !== true) {
            $drop[] = 'ai-tools';
        }
        if (($apps['guide'] ?? false) !== true) {
            $drop = array_merge($drop, self::GUIDE_KEYS);
        }
        $survey = AiAppAccess::hasKey($companyId, $userId, 'survey');
        $page = AiAppAccess::hasKey($companyId, $userId, 'customPage');
        if (! $page) {
            $drop[] = 'custom-page-studio';
        }

        $menus = self::prune($data['menus'], $drop, ! $survey);
        if ($page && ! self::has($menus, 'custom-page-studio')) {
            $menus[] = ['routeKey' => 'custom-page-studio', 'title' => '自定义页面设计'];
        }
        $data['menus'] = $menus;
        $response->setData($data);

        return $response;
    }

    /**
     * @param  array<int, mixed>  $nodes
     * @param  list<string>  $drop
     * @return array<int, mixed>
     */
    private static function prune(array $nodes, array $drop, bool $dropSurvey): array
    {
        $out = [];
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                $out[] = $node;

                continue;
            }
            $key = (string) ($node['routeKey'] ?? '');
            if (in_array($key, $drop, true) || ($dropSurvey && ($key === 'survey' || str_starts_with($key, 'survey_') || $key === 'survey-editor'))) {
                continue;
            }
            if (isset($node['children']) && is_array($node['children']) && $node['children'] !== []) {
                $kids = self::prune($node['children'], $drop, $dropSurvey);
                if ($kids === [] && $key !== '' && ! self::isPage($node)) {
                    continue; // 子菜单被去光的空壳父级一起去掉
                }
                $node['children'] = $kids;
            }
            $out[] = $node;
        }

        return array_values($out);
    }

    /** 父级自己也是页面的（带 component 的叶子化节点）不当空壳去掉；上游菜单里一级分组都没有 component */
    private static function isPage(array $node): bool
    {
        return isset($node['component']) && is_string($node['component']) && $node['component'] !== '' && ! str_starts_with($node['component'], 'layout.');
    }

    /** @param array<int, mixed> $nodes */
    private static function has(array $nodes, string $key): bool
    {
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }
            if (($node['routeKey'] ?? null) === $key) {
                return true;
            }
            if (isset($node['children']) && is_array($node['children']) && self::has($node['children'], $key)) {
                return true;
            }
        }

        return false;
    }
}
