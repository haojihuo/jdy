<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Api\V1\HardsysBridgeController;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * 往 GET /api/v1/users/menu 的结果里加「写死系统」入口（overlay 新增文件，由 HardsysBridgeServiceProvider 挂到 api 组）。
 *
 * 平台菜单模板表是上游维护的数据，我们不往里插行；这里在响应上追加：
 *   - 一级菜单「写死系统」（routeKey=hardsys），占位子项 hardsys_view；前端拿到已部署系统清单后把子项换成系统列表，
 *     一个都没有时整个一级菜单隐藏（和 CUBE 动态子菜单同一套路）。
 *   - 「基础设置」下加「写死系统设置」（routeKey=basic-settings_hardsys-settings），只给企业超管 / 管理员。
 *
 * 身份判断问控制面 /api/v1/hardsys/me（3 秒超时）；控制面不可达时只加运行入口，不加设置入口。
 */
class InjectHardsysMenu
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
        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);
        if ($companyId <= 0 || $userId <= 0) {
            return $response;
        }

        $data = $response->getData(true);
        if (! is_array($data) || ! isset($data['menus']) || ! is_array($data['menus'])) {
            return $response;
        }
        $menus = $data['menus'];

        $me = $this->menuOf($request);
        $canManage = (bool) ($me['can_manage'] ?? false);
        $hasSystems = is_array($me['items'] ?? null) && $me['items'] !== [];

        // 1) 运行入口：只在有「已部署且对我可见」的系统时才加，没有就不出现
        if ($hasSystems && ! $this->hasRouteKey($menus, 'hardsys')) {
            $menus[] = [
                'routeKey' => 'hardsys',
                'title' => '写死系统',
                'localIcon' => 'menu-hardsys',
                'children' => [
                    ['routeKey' => 'hardsys_view', 'title' => '写死系统', 'localIcon' => 'menu-hardsys'],
                ],
            ];
        }

        // 2) 设置入口：挂到「基础设置」下
        if ($canManage) {
            foreach ($menus as &$item) {
                if (($item['routeKey'] ?? '') !== 'basic-settings') {
                    continue;
                }
                $children = is_array($item['children'] ?? null) ? $item['children'] : [];
                if (! $this->hasRouteKey($children, 'basic-settings_hardsys-settings')) {
                    $children[] = ['routeKey' => 'basic-settings_hardsys-settings', 'title' => '写死系统设置', 'localIcon' => 'menu-hardsys'];
                }
                $item['children'] = $children;
            }
            unset($item);
        }

        // 3) 审计 Z-104：工作台、原型预览两个页面不进侧栏（前端 hideInMenu），但前端要靠 /users/menu 里有没有
        //    这两个 routeKey 做菜单准入，所以对有管理权的人一并下发（条件与「写死系统设置」相同）。
        //    放在顶层而不是「基础设置」下面：有管理权但没有基础设置菜单的人也要拿得到。
        if ($canManage) {
            foreach (['hardsys-studio' => '写死系统工作台', 'hardsys_preview' => '原型预览'] as $key => $title) {
                if (! $this->hasRouteKey($menus, $key)) {
                    $menus[] = ['routeKey' => $key, 'title' => $title, 'localIcon' => 'menu-hardsys'];
                }
            }
        }

        $data['menus'] = $menus;
        $response->setData($data);

        return $response;
    }

    /** @param list<array<string, mixed>> $items */
    private function hasRouteKey(array $items, string $key): bool
    {
        foreach ($items as $i) {
            if (is_array($i) && ($i['routeKey'] ?? null) === $key) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    private function menuOf(Request $request): array
    {
        $base = rtrim((string) config('atomic.hardsys_url'), '/');
        if ($base === '') {
            return [];
        }
        try {
            $r = Http::timeout(3)->withHeaders(HardsysBridgeController::contextHeaders($request))->get($base.'/api/v1/hardsys/menu');

            return $r->successful() ? (array) $r->json() : [];
        } catch (Throwable $e) {
            Log::warning('hardsys_bridge.menu_failed', ['error' => $e->getMessage()]);

            return [];
        }
    }
}
