<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 往 GET /api/v1/users/menu 的结果里加一级菜单「问卷管理」（overlay 新增文件，由 SurveyBridgeServiceProvider 挂到 api 组）。
 *
 * 平台菜单模板表是上游维护的数据，不往里插行；这里在响应上追加：
 *   survey（问卷管理）
 *     ├─ survey_list      我的问卷
 *     └─ survey_template  模板中心
 * 企业所有成员都能看到；能管哪些问卷由 survey-service 按等级（管理员全部 / 成员自己的）控制。
 * 前端 routeKey 对应 views/survey/list、views/survey/template（elegant 自动生成），不存在的 routeKey 会被前端清洗掉。
 */
class InjectSurveyMenu
{
    private const PATH = 'api/v1/users/menu';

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
            if (is_array($item) && ($item['routeKey'] ?? null) === 'survey') {
                return $response;
            }
        }

        $menus[] = [
            'routeKey' => 'survey',
            'title' => '问卷管理',
            'localIcon' => 'menu-survey',
            'children' => [
                ['routeKey' => 'survey_list', 'title' => '我的问卷', 'localIcon' => 'menu-survey'],
                ['routeKey' => 'survey_template', 'title' => '模板中心', 'localIcon' => 'menu-survey'],
            ],
        ];

        $data['menus'] = $menus;
        $response->setData($data);

        return $response;
    }
}
