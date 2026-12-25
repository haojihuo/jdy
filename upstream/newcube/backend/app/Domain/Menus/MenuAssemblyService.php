<?php

namespace App\Domain\Menus;

use App\LowCode\UsersEngine\MenuTreeService;
use App\Models\PlatformMenuTemplate;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * 平台菜单模板 ∩ 企业启用 ∩ 身份权限 → 侧栏树。
 *
 * - super_admin：全量启用菜单
 * - admin：all_login + cube + 有效 perm_key
 * - employee：all_login + cube + member_menu_grant 的 route_key
 */
class MenuAssemblyService
{
    /**
     * @return list<array<string, mixed>>
     */
    public function assembleForCompany(int $companyId, ?int $platformUserId = null): array
    {
        if ($companyId <= 0) {
            return $this->fallbackHardcodedTree();
        }

        /** @var Collection<int, PlatformMenuTemplate> $templates */
        $templates = PlatformMenuTemplate::query()
            ->where('status', 1)
            ->whereIn('menu_type', ['sidebar', 'cube_parent'])
            ->where('ui_placement', 'sidebar')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        if ($templates->isEmpty()) {
            Log::warning('menu_assembly.empty_template_fallback');
            // jdy2: menu fallback closed —— 备用菜单不带权限规则，只给企业超管
            if (! $this->isCurrentCompanySuperAdmin($companyId, (int) $platformUserId)) {
                return [];
            }

            return $this->fallbackHardcodedTree();
        }

        $enableMap = $this->fetchEnableMap($companyId);
        $hasEnableRows = $enableMap !== [];
        $identity = $this->fetchIdentity($companyId, (int) ($platformUserId ?? 0));

        /** @var array<int, PlatformMenuTemplate> $byId */
        $byId = [];
        foreach ($templates as $tpl) {
            $byId[(int) $tpl->id] = $tpl;
        }

        $includeIds = [];
        foreach ($templates as $tpl) {
            $routeKey = (string) $tpl->route_key;
            $enabled = $hasEnableRows
                ? ($enableMap[$routeKey] ?? false)
                : ($tpl->audience !== 'platform_operator');

            if (! $enabled) {
                continue;
            }

            if (! $this->passesIdentityFilter($tpl, $identity)) {
                continue;
            }

            $id = (int) $tpl->id;
            $includeIds[$id] = true;

            $parentId = $tpl->parent_id !== null ? (int) $tpl->parent_id : null;
            while ($parentId !== null && isset($byId[$parentId]) && ! isset($includeIds[$parentId])) {
                $includeIds[$parentId] = true;
                $parent = $byId[$parentId];
                $parentId = $parent->parent_id !== null ? (int) $parent->parent_id : null;
            }
        }

        return $this->buildTreeFromTemplates($templates, $includeIds);
    }

    /**
     * @param  array{permission_level: string|null, perm_keys: list<string>, granted_route_keys: list<string>}  $identity
     */
    private function passesIdentityFilter(PlatformMenuTemplate $tpl, array $identity): bool
    {
        $level = $identity['permission_level'];
        $rule = (string) ($tpl->visibility_rule ?? 'by_admin_perm');
        $permKey = $tpl->perm_key !== null ? (string) $tpl->perm_key : '';
        $routeKey = (string) $tpl->route_key;

        if ($level === 'super_admin') {
            return true;
        }

        if ($rule === 'all_login' || $rule === 'by_sys_access') {
            return true;
        }

        if ($rule === 'super_admin_only') {
            return false;
        }

        // by_admin_perm：admin 需有效 perm_key；employee 需 member_menu_grant 命中 route_key
        if ($level === 'admin') {
            if ($permKey === '') {
                return false;
            }

            return in_array($permKey, $identity['perm_keys'], true);
        }

        if ($level === 'employee') {
            return in_array($routeKey, $identity['granted_route_keys'], true);
        }

        return false;
    }

    /**
     * 套餐配置等 super_admin_only 资源：与菜单过滤同一身份来源。
     * 身份接口失败、企业上下文缺失、非超级管理员一律拒绝。
     */
    public function isCurrentCompanySuperAdmin(int $companyId, int $platformUserId): bool
    {
        if ($companyId <= 0 || $platformUserId <= 0) {
            return false;
        }

        $identity = $this->fetchIdentity($companyId, $platformUserId);

        return ($identity['permission_level'] ?? null) === 'super_admin';
    }

    /**
     * @return array{permission_level: string|null, perm_keys: list<string>, granted_route_keys: list<string>}
     */
    private function fetchIdentity(int $companyId, int $platformUserId): array
    {
        $empty = ['permission_level' => null, 'perm_keys' => [], 'granted_route_keys' => []];
        if ($platformUserId <= 0) {
            return $empty;
        }

        $baseUrl = rtrim((string) config('atomic.company_url'), '/');
        if ($baseUrl === '') {
            return $empty;
        }

        $level = null;
        $permKeys = [];
        try {
            $response = Http::timeout(5)
                ->acceptJson()
                ->withHeaders(['X-Company-Id' => (string) $companyId])
                ->get($baseUrl.'/api/v1/internal/admin-perm/effective', [
                    'user_id' => $platformUserId,
                ]);
            if ($response->successful()) {
                $rawLevel = $response->json('permission_level');
                $level = is_string($rawLevel) && $rawLevel !== '' ? $rawLevel : null;
                $keys = $response->json('perm_keys');
                if (is_array($keys)) {
                    foreach ($keys as $key) {
                        if (is_string($key) && $key !== '') {
                            $permKeys[] = $key;
                        }
                    }
                }
            } else {
                Log::warning('menu_assembly.identity_fetch_failed', [
                    'company_id' => $companyId,
                    'user_id' => $platformUserId,
                    'status' => $response->status(),
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('menu_assembly.identity_fetch_exception', [
                'company_id' => $companyId,
                'user_id' => $platformUserId,
                'error' => $e->getMessage(),
            ]);
        }

        $grantedRouteKeys = [];
        if ($level === 'employee') {
            try {
                $grantResponse = Http::timeout(5)
                    ->acceptJson()
                    ->withHeaders(['X-Company-Id' => (string) $companyId])
                    ->get($baseUrl.'/api/v1/internal/member-menu-grants/effective', [
                        'user_id' => $platformUserId,
                    ]);
                if ($grantResponse->successful()) {
                    $keys = $grantResponse->json('route_keys');
                    if (is_array($keys)) {
                        foreach ($keys as $key) {
                            if (is_string($key) && $key !== '') {
                                $grantedRouteKeys[] = $key;
                            }
                        }
                    }
                } else {
                    Log::warning('menu_assembly.member_grant_fetch_failed', [
                        'company_id' => $companyId,
                        'user_id' => $platformUserId,
                        'status' => $grantResponse->status(),
                    ]);
                }
            } catch (\Throwable $e) {
                Log::warning('menu_assembly.member_grant_fetch_exception', [
                    'company_id' => $companyId,
                    'user_id' => $platformUserId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return [
            'permission_level' => $level,
            'perm_keys' => $permKeys,
            'granted_route_keys' => $grantedRouteKeys,
        ];
    }

    /**
     * @param  Collection<int, PlatformMenuTemplate>  $templates
     * @param  array<int, true>  $includeIds
     * @return list<array<string, mixed>>
     */
    private function buildTreeFromTemplates(Collection $templates, array $includeIds): array
    {
        /** @var array<int|string, list<PlatformMenuTemplate>> $childrenByParent */
        $childrenByParent = [];
        foreach ($templates as $tpl) {
            $id = (int) $tpl->id;
            if (! isset($includeIds[$id])) {
                continue;
            }
            $parentKey = $tpl->parent_id !== null ? (int) $tpl->parent_id : 'root';
            $childrenByParent[$parentKey][] = $tpl;
        }

        $build = function ($parentKey) use (&$build, $childrenByParent): array {
            $list = $childrenByParent[$parentKey] ?? [];
            usort(
                $list,
                static fn (PlatformMenuTemplate $a, PlatformMenuTemplate $b): int => ((int) $a->sort_order) <=> ((int) $b->sort_order)
            );

            $out = [];
            foreach ($list as $tpl) {
                $row = [
                    'routeKey' => (string) $tpl->route_key,
                    // jdy2-billing: D menu shape tripwire —— InjectBillingPlatformMenu / InjectPlanCenterMenu 按 routeKey / children 注入
                    'i18nKey' => $tpl->i18n_key,
                    'icon' => $tpl->icon,
                ];
                $kids = $build((int) $tpl->id);
                if ($kids !== []) {
                    $row['children'] = $kids;
                }
                // 无 perm 的父节点若无子项则丢弃（避免空壳）
                $permKey = $tpl->perm_key !== null ? (string) $tpl->perm_key : '';
                $rule = (string) ($tpl->visibility_rule ?? '');
                if ($kids === [] && $permKey === '' && ! in_array($rule, ['all_login', 'by_sys_access', 'super_admin_only'], true)) {
                    continue;
                }
                $out[] = $row;
            }

            return $out;
        };

        return $build('root');
    }

    /**
     * @return array<string, bool>
     */
    private function fetchEnableMap(int $companyId): array
    {
        $baseUrl = rtrim((string) config('atomic.company_url'), '/');
        if ($baseUrl === '') {
            return [];
        }

        try {
            $response = Http::timeout(5)
                ->acceptJson()
                ->withHeaders(['X-Company-Id' => (string) $companyId])
                ->get($baseUrl.'/api/v1/internal/company-menu-enable');
        } catch (\Throwable $e) {
            Log::warning('menu_assembly.enable_fetch_exception', [
                'company_id' => $companyId,
                'error' => $e->getMessage(),
            ]);

            return [];
        }

        if (! $response->successful()) {
            Log::warning('menu_assembly.enable_fetch_failed', [
                'company_id' => $companyId,
                'status' => $response->status(),
            ]);

            return [];
        }

        $items = $response->json('items');
        if (! is_array($items)) {
            return [];
        }

        $map = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $routeKey = (string) ($item['route_key'] ?? '');
            if ($routeKey === '') {
                continue;
            }
            $map[$routeKey] = (int) ($item['is_enabled'] ?? 0) === 1;
        }

        return $map;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fallbackHardcodedTree(): array
    {
        return app(MenuTreeService::class)->getMenuTree();
    }
}
