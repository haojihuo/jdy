<?php

namespace App\Http\Support;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;

/**
 * 把「这次请求命中的路由」换成中间件做权限 / 额度判定用的相对路径模板。
 *
 * 为什么不用 $request->path()：它是未解码的原始路径，而 Laravel 路由匹配用的是解码后的路径，
 * 所以 `/api/v1/ai/%69nternal/usage` 能命中 internal/usage 路由、却不被「以 internal/ 开头」的判断认出来
 * （审计 Z-023）。这里只看路由定义本身（客户端改不了），参数位统一换成 `*`：
 *   api/v1/ai/sessions/{session}/import-runs/{run}  →  sessions/[星号]/import-runs/[星号]
 * （注释里不能直接写「星号 + 斜杠」，会把注释块关掉；实际值是半角星号。）
 */
final class RouteRel
{
    public const PREFIX = 'api/v1/ai';

    /** 取不到路由（理论上路由中间件里不会发生）返回 null，调用方必须按「拒绝」处理 */
    public static function of(Request $request): ?string
    {
        $route = $request->route();
        if (! $route instanceof Route) {
            return null;
        }

        return self::fromUri($route->uri());
    }

    /** 路由 uri 模板 → 相对模板；不在 /api/v1/ai 下的返回 null */
    public static function fromUri(string $uri): ?string
    {
        $uri = trim($uri, '/');
        if ($uri !== self::PREFIX && ! str_starts_with($uri, self::PREFIX.'/')) {
            return null;
        }
        $rel = trim(substr($uri, strlen(self::PREFIX)), '/');

        return (string) preg_replace('/\{[^}]+\}/', '*', $rel);
    }

    /** 内部回报接口：只认 X-Ai-Internal-Token，浏览器经网关永远到不了 */
    public static function isInternal(string $rel): bool
    {
        return $rel === 'internal' || str_starts_with($rel, 'internal/')
            || preg_match('#^sessions/\*/(import-runs|sync-runs|demo-runs|demo-data/rows)(/|$)#', $rel) === 1;
    }
}
