<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\Jdy2OpsMenuFilter;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 「平台管理」菜单分组（overlay 新增文件，平台后台 M1；方案 product/21 §1、product/admin-plan/A1 §4.1 第 2 步）。
 *
 * 只处理 GET /api/v1/users/menu 的 200 JSON 响应：找到顶层 platform-manage，把它的 children 按分组表
 * config/jdy2_platform_menu.php 重排成 平台管理 → 分组（platform-manage_g-*）→ 页面，
 * 外加排在最后、不分组的页面（tail）。
 *
 *  - 先把已有的分组节点（g-*）拍平成页面（幂等：已经分过组的输入照样能重排），非分组节点连同它自己的 children 原样保留；
 *  - 按表分桶，组内按表里的顺序排（同一 key 出现多次时保持原相对顺序）；
 *  - 表里没有的 key 按原顺序放进「其他」（fallback），排在所有分组之后；
 *  - tail 里的页面不进分组，按 tail 的顺序直接放在最后（「其他」之后）；没配 tail 就没有这一段；
 *  - 空组不下发；
 *  - **不增删任何页面**：开关、权限、白名单都由内层的各注入器 / menu-context / 上游模板决定。
 *
 * 位置：由 Jdy2AdminMenuServiceProvider 在 booted 里插到 api 组，比所有平台菜单注入器都外层（响应阶段在它们之后执行），
 * 比 Jdy2DelegationMenu 内层（委托会话照旧整块裁掉平台管理）。
 * 开关：JDY2_PLATFORM_MENU_GROUPED（config jdy2_platform_menu.enabled，缺省 false = 原样平铺）。
 */
class Jdy2PlatformMenuGrouper
{
    private const PATH = 'api/v1/users/menu';

    /** 分组节点 routeKey 的统一前缀（含表里没有的历史 / 将来分组，拍平时一并认出） */
    public const GROUP_PREFIX = 'platform-manage_g-';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethod('GET') || $request->path() !== self::PATH) {
            return $response;
        }
        if (! $response instanceof JsonResponse || $response->getStatusCode() !== 200) {
            return $response;
        }
        Jdy2OpsMenuFilter::apply($request, $response); // 平台后台 Y1（F5）：按员工权限点裁平台菜单（只在 JDY2_OPS_RBAC_ENFORCE=on）
        if (! (bool) config('jdy2_platform_menu.enabled', false)) {
            return $response;
        }
        $data = $response->getData(true);
        if (! is_array($data) || ! isset($data['menus']) || ! is_array($data['menus'])) {
            return $response;
        }

        $grouped = self::group($data['menus'], (array) config('jdy2_platform_menu', []));
        if ($grouped === $data['menus']) {
            return $response;
        }
        $data['menus'] = $grouped;
        $response->setData($data);

        return $response;
    }

    /**
     * 纯函数：对整棵菜单做分组（不看开关，测试与守护用）。
     *
     * @param  array<int, mixed>  $menus  users/menu 的 menus
     * @param  array<string, mixed>  $conf  config('jdy2_platform_menu')
     * @return array<int, mixed>
     */
    public static function group(array $menus, array $conf): array
    {
        $parent = (string) ($conf['parent'] ?? 'platform-manage');
        $at = null;
        foreach ($menus as $i => $item) {
            if (is_array($item) && ($item['routeKey'] ?? null) === $parent) {
                $at = $i;
                break;
            }
        }
        if ($at === null || ! isset($menus[$at]['children']) || ! is_array($menus[$at]['children']) || $menus[$at]['children'] === []) {
            return $menus;
        }

        $groups = array_values(array_filter((array) ($conf['groups'] ?? []), static fn ($g): bool => is_array($g) && is_string($g['key'] ?? null) && $g['key'] !== ''));
        $fallback = is_array($conf['fallback'] ?? null) ? $conf['fallback'] : [];
        $fallback += ['key' => self::GROUP_PREFIX.'other', 'title' => '其他', 'localIcon' => 'menu-default'];

        $groupKeys = [(string) $fallback['key'] => true];
        /** @var array<string, array{0: int, 1: int}> $slot routeKey → [组序号, 组内序号]；同一 key 登记多次以第一次为准 */
        $slot = [];
        foreach ($groups as $gi => $g) {
            $groupKeys[(string) $g['key']] = true;
            foreach (array_values((array) ($g['items'] ?? [])) as $pi => $key) {
                if (is_string($key) && ! isset($slot[$key])) {
                    $slot[$key] = [$gi, $pi];
                }
            }
        }

        /** @var array<string, int> $tailSlot routeKey → tail 内序号（不分组、排在最后的页面；优先于分组表） */
        $tailSlot = [];
        foreach (array_values((array) ($conf['tail'] ?? [])) as $pi => $key) {
            if (is_string($key) && ! isset($tailSlot[$key])) {
                $tailSlot[$key] = $pi;
            }
        }

        $leaves = self::flatten($menus[$at]['children'], $groupKeys);

        $buckets = [];
        $other = [];
        $tail = [];
        foreach ($leaves as $seq => $leaf) {
            $key = is_array($leaf) ? ($leaf['routeKey'] ?? null) : null;
            if (is_string($key) && isset($tailSlot[$key])) {
                $tail[] = [$tailSlot[$key], $seq, $leaf];
            } elseif (is_string($key) && isset($slot[$key])) {
                [$gi, $pi] = $slot[$key];
                $buckets[$gi][] = [$pi, $seq, $leaf];
            } else {
                $other[] = $leaf;
            }
        }

        $children = [];
        foreach ($groups as $gi => $g) {
            if (empty($buckets[$gi])) {
                continue; // 空组不下发
            }
            $rows = $buckets[$gi];
            usort($rows, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
            $children[] = self::node($g, array_map(static fn (array $r) => $r[2], $rows));
        }
        if ($other !== []) {
            $children[] = self::node($fallback, $other);
        }
        usort($tail, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        foreach ($tail as $row) {
            $children[] = $row[2];
        }

        $menus[$at]['children'] = $children;

        return $menus;
    }

    /**
     * 把分组节点换成它的 children（递归，兼容嵌套分组）；非分组节点原样保留（包括它自己的 children）。
     *
     * @param  array<int, mixed>  $nodes
     * @param  array<string, true>  $groupKeys
     * @return list<mixed>
     */
    private static function flatten(array $nodes, array $groupKeys): array
    {
        $out = [];
        foreach ($nodes as $n) {
            $key = is_array($n) ? ($n['routeKey'] ?? null) : null;
            if (is_string($key) && (isset($groupKeys[$key]) || str_starts_with($key, self::GROUP_PREFIX))) {
                foreach (self::flatten(is_array($n['children'] ?? null) ? $n['children'] : [], $groupKeys) as $c) {
                    $out[] = $c;
                }

                continue;
            }
            $out[] = $n;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $g
     * @param  list<mixed>  $children
     * @return array<string, mixed>
     */
    private static function node(array $g, array $children): array
    {
        return [
            'routeKey' => (string) $g['key'],
            'title' => (string) ($g['title'] ?? $g['key']),
            'localIcon' => (string) ($g['localIcon'] ?? 'menu-default'),
            'children' => array_values($children),
        ];
    }
}
