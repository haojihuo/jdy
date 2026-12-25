<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 往 GET /api/v1/users/menu 的结果里加一级菜单「AI 小工具」（overlay 新增文件，由 AiBridgeServiceProvider 挂到 api 组）。
 *
 * 平台菜单模板表是上游维护的数据，不往里插行；这里在响应上追加：
 *   ai-tools（AI 小工具）—— 前端 routeKey 对应 views/ai-tools/index.vue（elegant 自动生成）。
 * 企业所有成员都能看到：能用的人进去看有哪些工具 / 用量；能搭建的人（AI 工作台 editor 以上）多出创建 / 发布按钮，
 * 由 ai-service 的 ToolsController 按 ai_role 决定。
 * 位置：放在「问卷管理」后、「套餐中心」前（本中间件由 pushMiddlewareToGroup 挂在问卷之后，套餐中心是 prepend 最外层）。
 */
class InjectAiToolsMenu
{
    private const PATH = 'api/v1/users/menu';

    private const ROUTE_KEY = 'ai-tools';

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
        $menus = $data['menus'];
        foreach ($menus as $item) {
            if (is_array($item) && ($item['routeKey'] ?? null) === self::ROUTE_KEY) {
                return $response;
            }
        }

        $menus[] = [
            'routeKey' => self::ROUTE_KEY,
            'title' => config('jdy2_enterprise_menu.ext_center') === true ? '扩展中心' : 'AI 小工具',
            'localIcon' => 'menu-ai-tools',
        ];

        $data['menus'] = $menus;
        $response->setData($data);

        return $response;
    }
}
