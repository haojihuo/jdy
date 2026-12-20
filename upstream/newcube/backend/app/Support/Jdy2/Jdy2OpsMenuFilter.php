<?php

namespace App\Support\Jdy2;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * F5：平台管理菜单按员工权限点下发（overlay 新增文件，平台后台 Y1）。由 Jdy2PlatformMenuGrouper 在分组之前调用（Grouper 里只加了一行）。
 *
 * 只在 JDY2_OPS_RBAC_ENFORCE=on 时生效（off / shadow 不过滤）；只处理平台企业的 GET /api/v1/users/menu 200 JSON。
 *  - 超级管理员（menu_all）：不动；
 *  - 其他员工：「平台管理」下字典登记过的菜单（governed_menus）只留 menu_keys 里的；字典外的菜单不受影响；分组节点删空了就去掉；
 *  - 不是员工 / 已停用 / 问不到 ops-service：字典登记过的菜单全部去掉（fail-closed；接口层同样会拒）。
 * 只删不加：谁能看到哪一页仍先由各注入器 / menu-context / 上游模板决定，这里只做交集。
 */
final class Jdy2OpsMenuFilter
{
    private const PATH = 'api/v1/users/menu';

    public static function apply(Request $request, Response $response): void
    {
        if ((string) config('jdy2_ops.enforce', 'shadow') !== 'on') {
            return;
        }
        if (! $request->isMethod('GET') || $request->path() !== self::PATH || ! $response instanceof JsonResponse || $response->getStatusCode() !== 200) {
            return;
        }
        $uid = GatewayIdentity::userId($request);
        $cid = GatewayIdentity::companyId($request);
        if ($uid <= 0 || $cid <= 0 || GatewayIdentity::isPlatformCompany($cid, $uid) !== true) {
            return;
        }
        $data = $response->getData(true);
        if (! is_array($data) || ! is_array($data['menus'] ?? null)) {
            return;
        }
        $staff = OpsDirectory::resolve($request);
        $active = is_array($staff) && ($staff['is_staff'] ?? false) === true && ($staff['active'] ?? false) === true;
        if ($active && ($staff['menu_all'] ?? false) === true) {
            return;
        }
        $governed = is_array($staff['governed_menus'] ?? null) ? $staff['governed_menus'] : null;
        $allowed = $active ? array_flip(array_filter((array) ($staff['menu_keys'] ?? []), 'is_string')) : [];
        $filtered = self::filter($data['menus'], $governed === null ? null : array_flip(array_filter($governed, 'is_string')), $allowed);
        if ($filtered !== $data['menus']) {
            $data['menus'] = $filtered;
            $response->setData($data);
        }
    }

    /**
     * 纯函数（测试用）。$governed = null：没拿到字典（ops-service 不通）→ 平台管理下所有 platform-manage_* 页面都去掉（分组节点除外）。
     *
     * @param  array<int, mixed>  $menus
     * @param  array<string, int>|null  $governed
     * @param  array<string, int>  $allowed
     * @return array<int, mixed>
     */
    public static function filter(array $menus, ?array $governed, array $allowed): array
    {
        foreach ($menus as $i => $item) {
            if (is_array($item) && ($item['routeKey'] ?? null) === 'platform-manage' && is_array($item['children'] ?? null)) {
                $menus[$i]['children'] = self::walk($item['children'], $governed, $allowed);
            }
        }

        return $menus;
    }

    /**
     * @param  array<int, mixed>  $nodes
     * @param  array<string, int>|null  $governed
     * @param  array<string, int>  $allowed
     * @return list<mixed>
     */
    private static function walk(array $nodes, ?array $governed, array $allowed): array
    {
        $out = [];
        foreach ($nodes as $n) {
            if (! is_array($n)) {
                $out[] = $n;

                continue;
            }
            $key = (string) ($n['routeKey'] ?? '');
            $isGroup = str_starts_with($key, 'platform-manage_g-');
            if (is_array($n['children'] ?? null) && $n['children'] !== []) {
                $n['children'] = self::walk($n['children'], $governed, $allowed);
                if ($isGroup && $n['children'] === []) {
                    continue;
                }
            }
            if (! $isGroup && $key !== '' && ($governed === null ? str_starts_with($key, 'platform-manage_') : isset($governed[$key])) && ! isset($allowed[$key])) {
                continue;
            }
            $out[] = $n;
        }

        return $out;
    }
}
