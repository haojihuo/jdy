<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 企业端左侧栏一级菜单整理（overlay 新增文件，2026-12-10；配置 config/jdy2_enterprise_menu.php）。
 *
 * 只处理 GET api/v1/users/menu 的 200 JSON：隐藏官网、AI 小工具挪进基础设置、改名、固定排序。
 * 由 Jdy2EnterpriseMenuServiceProvider 在 booted 里放到 api 组紧挨 Jdy2DelegationMenu 的内侧
 * （= 所有菜单注入器、平台分组之外，响应阶段最后整理；委托裁剪仍最后执行）。
 * 只移动 / 改名 / 隐藏已下发的节点，不新增权限：没下发的菜单不会因这里出现。
 */
class Jdy2EnterpriseMenuArranger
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
        $conf = (array) config('jdy2_enterprise_menu', []);
        if (! (bool) ($conf['enabled'] ?? false)) {
            return $response;
        }
        $data = $response->getData(true);
        if (! is_array($data) || ! isset($data['menus']) || ! is_array($data['menus'])) {
            return $response;
        }
        $menus = self::arrange($data['menus'], $conf);
        if ($menus === $data['menus']) {
            return $response;
        }
        $data['menus'] = $menus;
        $response->setData($data);

        return $response;
    }

    /**
     * 纯函数（测试复用）。
     *
     * @param  array<int, mixed>  $menus
     * @param  array<string, mixed>  $conf
     * @return array<int, mixed>
     */
    public static function arrange(array $menus, array $conf): array
    {
        $menus = array_values($menus);
        $keyOf = static fn ($n): ?string => is_array($n) && is_string($n['routeKey'] ?? null) ? $n['routeKey'] : null;

        // 1. 隐藏
        if ((bool) ($conf['hide_website'] ?? true)) {
            $hidden = array_flip(array_map('strval', (array) ($conf['hidden'] ?? [])));
            $menus = array_values(array_filter($menus, static fn ($n): bool => ! isset($hidden[(string) $keyOf($n)])));
        }

        // 2. 改名（子树文字替换先做，再改一级标题）
        $rt = (array) ($conf['rename_text'] ?? []);
        $from = (string) ($rt['from'] ?? '');
        $to = (string) ($rt['to'] ?? '');
        $subtrees = array_flip(array_map('strval', (array) ($rt['subtrees'] ?? [])));
        $rename = (array) ($conf['rename'] ?? []);
        foreach ($menus as $i => $n) {
            $k = $keyOf($n);
            if ($k === null) {
                continue;
            }
            if ($from !== '' && isset($subtrees[$k]) && is_array($n['children'] ?? null)) {
                $menus[$i]['children'] = self::replaceText($n['children'], $from, $to);
            }
            if (isset($rename[$k]) && is_string($rename[$k]) && $rename[$k] !== '') {
                $menus[$i]['title'] = $rename[$k];
                $menus[$i]['i18nKey'] = null;
            }
        }

        // 3. 一级挪成二级
        foreach ((array) ($conf['nest'] ?? []) as $child => $rule) {
            if (! is_array($rule)) {
                continue;
            }
            $ci = self::indexOf($menus, (string) $child);
            if ($ci === null) {
                continue;
            }
            $node = $menus[$ci];
            unset($node['children']);
            if (isset($rule['title'])) {
                $node['title'] = (string) $rule['title'];
                $node['i18nKey'] = null;
            }
            array_splice($menus, $ci, 1);
            $parent = (string) ($rule['parent'] ?? '');
            $pi = self::indexOf($menus, $parent);
            if ($pi === null) {
                // 用户看不到基础设置时仍放在同名父级下（基础设置是前端真实路由，清洗不会丢）
                $menus[] = ['routeKey' => $parent, 'i18nKey' => 'route.'.$parent, 'children' => []];
                $pi = count($menus) - 1;
            }
            $kids = is_array($menus[$pi]['children'] ?? null) ? array_values($menus[$pi]['children']) : [];
            $kids = array_values(array_filter($kids, static fn ($n): bool => $keyOf($n) !== (string) $child));
            $after = self::indexOf($kids, (string) ($rule['after'] ?? ''));
            array_splice($kids, $after === null ? count($kids) : $after + 1, 0, [$node]);
            $menus[$pi]['children'] = $kids;
        }

        // 4. 排序：先抽出末尾组和固定位置项，其余保持原顺序
        $tailKeys = array_values(array_map('strval', (array) ($conf['tail'] ?? [])));
        $positions = (array) ($conf['positions'] ?? []);
        $tail = [];
        $fixed = [];
        $rest = [];
        foreach ($menus as $n) {
            $k = $keyOf($n);
            if ($k !== null && in_array($k, $tailKeys, true)) {
                $tail[$k][] = $n;
            } elseif ($k !== null && isset($positions[$k])) {
                $fixed[$k][] = $n;
            } else {
                $rest[] = $n;
            }
        }
        asort($positions);
        foreach ($positions as $k => $pos) {
            foreach ($fixed[$k] ?? [] as $n) {
                $at = max(0, min(count($rest), (int) $pos - 1));
                array_splice($rest, $at, 0, [$n]);
            }
        }
        foreach ($tailKeys as $k) {
            foreach ($tail[$k] ?? [] as $n) {
                $rest[] = $n;
            }
        }

        return array_values($rest);
    }

    /** @param array<int, mixed> $list */
    private static function indexOf(array $list, string $key): ?int
    {
        foreach (array_values($list) as $i => $n) {
            if (is_array($n) && ($n['routeKey'] ?? null) === $key) {
                return $i;
            }
        }

        return null;
    }

    /**
     * @param  array<int, mixed>  $nodes
     * @return array<int, mixed>
     */
    private static function replaceText(array $nodes, string $from, string $to): array
    {
        foreach ($nodes as $i => $n) {
            if (! is_array($n)) {
                continue;
            }
            if (is_string($n['title'] ?? null) && str_contains($n['title'], $from)) {
                $nodes[$i]['title'] = str_replace($from, $to, $n['title']);
                $nodes[$i]['i18nKey'] = null;
            }
            if (is_array($n['children'] ?? null)) {
                $nodes[$i]['children'] = self::replaceText($n['children'], $from, $to);
            }
        }

        return $nodes;
    }
}
