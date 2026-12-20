<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * jdy2 合作伙伴 F 包（overlay 新增文件）：委托会话下裁剪 GET /api/v1/users/menu（P5 §5.1「委托模式只见委托相关页面」）。
 *
 * 为什么在网关裁：users-service 按「影子成员」的身份组菜单（沙箱里还是 super_admin），各 Inject*Menu 又会往里加
 * 合作伙伴、费用、问卷等入口；前端外壳虽然也拦，但菜单本身不该把账号 / 企业管理类入口给委托人看到。
 * 接口白名单（Jdy2DelegationGuard）才是权限的真闸门，这里只管「看得到什么」。
 *
 * 由 Jdy2DelegationServiceProvider 在所有 Provider 启动完之后 prepend 到 api 组最外层：要在 InjectPartnerMenus
 * 等注入完成之后再裁（它们在响应回程时注入，越外层越后执行）。
 *
 * 白名单（按 routeKey 精确匹配，父节点只要有子节点留下就保留）：
 *   都有：home、cube（系统工作台，系统列表本身已被网关 / company-service 裁到委托范围）、cube_system-manage；
 *   沙箱（搭建）另加：basic-settings_cube-system（系统设计）、basic-settings_approval-flow；
 *       委托范围勾了数据工厂 → basic-settings_data-factory；勾了 AI 工具 / AI 建系统 → ai-* 入口。
 * 其余一律去掉：组织权限、平台管理、费用 / 套餐、个人中心、服务商与合作伙伴中心、问卷、硬件等。
 *
 * W2（F §5 第 26 条）：上游以后新增的菜单默认不进委托会话。第一批对 cube_ 开头的键整段放行，上游 / 平台菜单模板以后
 * 加一个 cube_xxx 就会自动出现在委托人面前；现在改成精确名单（另可用 JDY2_DELEGATION_MENU_EXTRA 追加，逗号分隔），
 * 名单外的一律裁掉，并把被裁掉的 routeKey 记一条 info 日志（同一个键每天一条），运维据此决定要不要加白名单。
 * 菜单格式认不出时仍返回空菜单，并记 warning。
 */
class Jdy2DelegationMenu
{
    private const PATH = 'api/v1/users/menu';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (! $request->isMethod('GET') || $request->path() !== self::PATH) {
            return $response;
        }
        $d = $request->attributes->get(Jdy2DelegationGuard::ATTR);
        if (! is_array($d) || $response->getStatusCode() !== 200) {
            return $response;
        }

        try {
            $data = json_decode((string) $response->getContent(), true);
            if (! is_array($data) || ! is_array($data['menus'] ?? null)) {
                // 认不出格式：委托会话宁可不给菜单
                Log::warning('jdy2.delegation.menu_unrecognized', ['delegation_id' => (int) ($d['delegation_id'] ?? 0)]);

                return $this->replace($response, ['menus' => []]);
            }
            $dropped = [];
            $data['menus'] = self::trim($data['menus'], self::allowed($d), $dropped);
            self::logDropped($dropped, (string) ($d['mode'] ?? ''));

            return $this->replace($response, $data);
        } catch (Throwable $e) {
            Log::warning('jdy2.delegation.menu_trim_failed', ['error' => $e->getMessage()]);

            return $this->replace($response, ['menus' => []]);
        }
    }

    /**
     * @param  array<string, mixed>  $d  jdy2_delegate
     * @return \Closure(string): bool
     */
    public static function allowed(array $d): \Closure
    {
        $sandbox = ($d['mode'] ?? '') === 'sandbox';
        $objects = (array) ($d['scopes']['build']['objects'] ?? []);
        $exact = ['home', 'cube', 'cube_system-manage'];
        foreach (explode(',', (string) config('jdy2_delegation.menu_extra_keys', '')) as $k) {
            if (($k = trim($k)) !== '') {
                $exact[] = $k;
            }
        }
        if ($sandbox) {
            $exact[] = 'basic-settings_cube-system';
            $exact[] = 'basic-settings_approval-flow';
            if (! empty($objects['data_factory'])) {
                $exact[] = 'basic-settings_data-factory';
            }
        }
        $ai = $sandbox && (! empty($objects['ai_tools']) || ! empty($objects['ai_studio']));

        return static function (string $key) use ($exact, $ai): bool {
            return in_array($key, $exact, true) || ($ai && str_starts_with($key, 'ai-'));
        };
    }

    /**
     * @param  array<int, mixed>  $menus
     * @param  list<string>  $dropped  被裁掉的 routeKey（出参，记日志用）
     * @return list<array<string, mixed>>
     */
    public static function trim(array $menus, \Closure $allowed, array &$dropped = []): array
    {
        $out = [];
        foreach ($menus as $m) {
            if (! is_array($m)) {
                continue;
            }
            $key = (string) ($m['routeKey'] ?? $m['route_key'] ?? '');
            $kids = is_array($m['children'] ?? null) ? self::trim($m['children'], $allowed, $dropped) : [];
            if ($kids !== []) {
                $m['children'] = $kids;
                $out[] = $m;
            } elseif ($key !== '' && $allowed($key)) {
                // 白名单里的父节点（如 cube）子项全被裁时仍保留自身；白名单外的父节点没有子项就去掉
                if (isset($m['children'])) {
                    $m['children'] = [];
                }
                $out[] = $m;
            } else {
                $dropped[] = $key !== '' ? $key : '(no-route-key)';
            }
        }

        return $out;
    }

    /** @param list<string> $keys */
    private static function logDropped(array $keys, string $mode): void
    {
        foreach (array_unique($keys) as $key) {
            try {
                if (! Cache::add('jdy2:dlg:menu-dropped:'.$mode.':'.md5($key), 1, 86400)) {
                    continue;
                }
            } catch (Throwable) {
            }
            Log::info('jdy2.delegation.menu_dropped', ['route_key' => mb_substr($key, 0, 100), 'mode' => $mode,
                'hint' => '委托会话菜单白名单外，已裁掉；确需给委托人看见时在 JDY2_DELEGATION_MENU_EXTRA 里加']);
        }
    }

    private function replace(Response $response, array $data): Response
    {
        if ($response instanceof JsonResponse) {
            $response->setData($data);
        } else {
            $response->setContent(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        return $response;
    }
}
