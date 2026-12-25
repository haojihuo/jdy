<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 往 GET /api/v1/users/menu 的「官网」下加一项「域名」（overlay 新增文件，官网自有域名 D3；契约 product/51 §5）：
 *
 *   website                 （S3 InjectWebsiteMenu 注入的一级「官网」）
 *     └─ website_domain     域名    views/website/domain，放在「发布与版本」后面
 *
 * 「官网」没下发就什么都不做，所以谁能看到 = S3 的口径（企业管理员 + f_website）；接口权限由 site-service 自己判，菜单只是入口。
 * 默认关（JDY2_SITE_DOMAIN_MENU=false）：前端 dist 里有这一页之后才能打开，否则点进去是 404。
 */
class InjectSiteDomainMenu
{
    public const ITEM = ['routeKey' => 'website_domain', 'title' => '域名', 'localIcon' => 'menu-website'];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! (bool) config('jdy2_site_domain_menu.enabled', false)
            || ! $request->isMethod('GET') || $request->path() !== 'api/v1/users/menu'
            || ! $response instanceof JsonResponse || $response->getStatusCode() !== 200) {
            return $response;
        }
        $data = $response->getData(true);
        if (! is_array($data) || ! is_array($data['menus'] ?? null)) {
            return $response;
        }
        $menus = self::inject($data['menus']);
        if ($menus !== $data['menus']) {
            $data['menus'] = $menus;
            $response->setData($data);
        }

        return $response;
    }

    /**
     * 纯函数：只往已有的「官网」里补；已有同名子项不重复。
     *
     * @param  array<int, mixed>  $menus
     * @return array<int, mixed>
     */
    public static function inject(array $menus): array
    {
        foreach ($menus as $i => $m) {
            if (! is_array($m) || ($m['routeKey'] ?? null) !== InjectWebsiteMenu::ROUTE_KEY) {
                continue;
            }
            $kids = is_array($m['children'] ?? null) ? array_values($m['children']) : [];
            $keys = array_map(static fn ($c) => is_array($c) ? ($c['routeKey'] ?? null) : null, $kids);
            if (in_array(self::ITEM['routeKey'], $keys, true)) {
                continue;
            }
            $at = array_search('website_publish', $keys, true);
            array_splice($kids, $at === false ? count($kids) : (int) $at + 1, 0, [self::ITEM]);
            $menus[$i]['children'] = $kids;
        }

        return $menus;
    }
}
