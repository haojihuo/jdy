<?php

namespace App\Market\Http;

use App\Market\MarketToolMeta;
use App\Market\Resp;
use App\Models\AiTool;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * 市场来源的 AI 小工具禁止客户导出 / 复制（M3 §8.2 防倒卖）。
 *
 * ToolsController 归别的包维护、MG 不能改，所以不在控制器里判断，而是在路由表加载完之后
 * 给「面向客户的导出 / 复制类路由」挂上这个中间件（attach）。网关那边按快照也拦一道（双保险）。
 * 挂在业务分组的中间件之后，X-Company-Id 已经是网关覆盖过的可信值。
 */
class MarketToolCopyGuard
{
    /** 相对 /api/v1/ai 的路由模板：tools/{tool}/(export|copy|duplicate|clone)，以及将来可能出现的带子路径的变体 */
    public const PATTERN = '#^api/v1/ai/tools/\{tool\}/(export|copy|duplicate|clone)(/|$)#';

    /**
     * 给路由表里命中 PATTERN 的路由挂中间件；返回挂上的条数（当前 ai-service 没有这类路由时为 0）。
     *
     * @param  iterable<Route>  $routes
     */
    public static function attach(iterable $routes): int
    {
        $n = 0;
        foreach ($routes as $route) {
            if ($route instanceof Route && preg_match(self::PATTERN, ltrim($route->uri(), '/')) === 1
                && ! in_array(self::class, $route->middleware(), true)) {
                $route->middleware(self::class);
                $n++;
            }
        }

        return $n;
    }

    public function handle(Request $request, Closure $next): Response
    {
        $toolId = (int) ($request->route('tool') ?? 0);
        $companyId = (int) $request->headers->get('X-Company-Id', '0');
        if ($toolId > 0 && $companyId > 0) {
            $tool = AiTool::query()->where('company_id', $companyId)->whereKey($toolId)->first(['id', 'source']);
            if ($tool !== null && MarketToolMeta::isMarket($tool)) {
                return Resp::error('MARKET_TOOL_COPY_FORBIDDEN', \App\Extensions\Wording::of('应用市场安装的 AI 小工具不能导出或复制'), 403, ['tool_id' => $toolId]);
            }
        }

        return $next($request);
    }
}
