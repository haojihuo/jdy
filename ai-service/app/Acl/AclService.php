<?php

namespace App\Acl;

use App\Models\AiAclGrant;

/**
 * AI 应用权限（R1，2026-12-17 起统一到「组织权限 → 管理员权限配置 → 基础设置 → AI 应用权限」）：
 *
 *  - 企业超管：全部都有（role = admin）。
 *  - 管理员：看管理员权限配置里勾的权限项（company-service internal/admin-perm/effective 的 perm_keys），见 APP_KEYS。
 *  - 旧授权 ai_acl_grants：只读兼容。R1 迁移把管理员的旧授权搬进了权限组并删掉了旧行；剩下的是普通员工的
 *    （管理员权限配置只能放管理员，员工搬不过去），照旧生效，只能由企业超管收回，不能再新增。
 *    两边都有时取高的一边。
 *
 * role 只描述「AI 生成系统」这一项（admin / editor / viewer / none），其余功能看 apps。
 */
final class AclService
{
    /** 管理员权限配置里的权限项（前端 PermissionContent 的「AI 应用权限」分组用同样的键） */
    public const KEY_STUDIO = 'aiStudio';            // AI 生成系统：查看

    public const KEY_STUDIO_EDIT = 'aiStudioEdit';   // AI 生成系统：新建、修改、发布（含查看）

    public const KEY_EXPERTS = 'aiExperts';          // AI 专家库与 AI 设置维护（要同时有 AI 生成系统编辑）

    public const KEY_CUBE_BUILD = 'aiCubeBuild';     // 手动+自动（AI 鼠标搭建）

    public const KEY_INSIGHT = 'aiInsight';          // AI 问数：提问

    public const KEY_INSIGHT_REPORT = 'aiInsightReport'; // AI 问数：生成报告、刷新表单语义（含提问）

    public const KEY_TOOLS = 'aiTools';              // AI 小工具：搭建、修改、发布（填表时用工具不受限）

    public const KEY_GUIDE = 'aiGuide';              // 教程问答 / 资料库 / AI 配置助手（只对平台企业有效）

    public const KEY_CUSTOM_PAGE = 'customPage';     // 自定义页面（含页面助手 AI），page-service 判

    public const KEY_SURVEY = 'survey';              // 问卷管理，survey-service 判

    public const APP_KEYS = [
        self::KEY_STUDIO, self::KEY_STUDIO_EDIT, self::KEY_EXPERTS, self::KEY_CUBE_BUILD, self::KEY_INSIGHT,
        self::KEY_INSIGHT_REPORT, self::KEY_TOOLS, self::KEY_GUIDE, self::KEY_CUSTOM_PAGE, self::KEY_SURVEY,
    ];
    public const ROLE_ADMIN = 'admin';

    public const ROLE_EDITOR = 'editor';

    public const ROLE_VIEWER = 'viewer';

    public const ROLE_NONE = 'none';

    public const ROLES = [self::ROLE_ADMIN, self::ROLE_EDITOR, self::ROLE_VIEWER];

    public function __construct(private readonly CompanyProbe $probe) {}

    /**
     * @return array{role:string, permission_level:string, is_platform:bool, inherited:bool, apps:array<string, mixed>}
     */
    public function resolve(int $companyId, int $userId): array
    {
        $level = $this->probe->permissionLevel($companyId, $userId);
        $isPlatform = $this->probe->isPlatformCompany($companyId, $userId);

        if ($level === 'super_admin') {
            return ['role' => self::ROLE_ADMIN, 'permission_level' => $level, 'is_platform' => $isPlatform, 'inherited' => true, 'apps' => self::allApps()];
        }

        $fromKeys = $level === 'admin' ? self::appsFromKeys($this->probe->permKeys($companyId, $userId)) : self::noApps();

        $grant = AiAclGrant::query()
            ->where('company_id', $companyId)
            ->where('user_id', $userId)
            ->first();
        $legacyRole = $grant !== null && in_array($grant->role, self::ROLES, true) ? $grant->role : self::ROLE_NONE;
        $apps = self::mergeApps($fromKeys, self::appsFromLegacyRole($legacyRole));

        return ['role' => self::roleOf($apps), 'permission_level' => $level, 'is_platform' => $isPlatform, 'inherited' => false, 'apps' => $apps];
    }

    /** @return array<string, mixed> */
    public static function noApps(): array
    {
        return ['studio' => 'none', 'experts' => false, 'cube_build' => false, 'insight' => 'none', 'tools' => false, 'guide' => false, 'custom_page' => false, 'survey' => false];
    }

    /** @return array<string, mixed> */
    public static function allApps(): array
    {
        return ['studio' => 'edit', 'experts' => true, 'cube_build' => true, 'insight' => 'edit', 'tools' => true, 'guide' => true, 'custom_page' => true, 'survey' => true];
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    public static function appsFromKeys(array $keys): array
    {
        $has = array_fill_keys(array_values(array_filter($keys, 'is_string')), true);
        $studio = isset($has[self::KEY_STUDIO_EDIT]) ? 'edit' : (isset($has[self::KEY_STUDIO]) ? 'view' : 'none');

        return [
            'studio' => $studio,
            // 专家库是 AI 生成系统的一部分：没有编辑权限时单勾专家库不算
            'experts' => $studio === 'edit' && isset($has[self::KEY_EXPERTS]),
            'cube_build' => isset($has[self::KEY_CUBE_BUILD]),
            'insight' => isset($has[self::KEY_INSIGHT_REPORT]) ? 'edit' : (isset($has[self::KEY_INSIGHT]) ? 'view' : 'none'),
            'tools' => isset($has[self::KEY_TOOLS]),
            'guide' => isset($has[self::KEY_GUIDE]),
            'custom_page' => isset($has[self::KEY_CUSTOM_PAGE]),
            'survey' => isset($has[self::KEY_SURVEY]),
        ];
    }

    /**
     * 旧名单的角色换算成各功能（和 R1 之前的口径一样：viewer 能看能问数；editor 还能搭建、生成报告、做小工具、AI 搭建；admin 再加专家库）。
     *
     * @return array<string, mixed>
     */
    public static function appsFromLegacyRole(string $role): array
    {
        $write = in_array($role, [self::ROLE_ADMIN, self::ROLE_EDITOR], true);
        $read = $write || $role === self::ROLE_VIEWER;

        return [
            'studio' => $write ? 'edit' : ($read ? 'view' : 'none'),
            'experts' => $role === self::ROLE_ADMIN,
            'cube_build' => $write,
            'insight' => $write ? 'edit' : ($read ? 'view' : 'none'),
            'tools' => $write,
            'guide' => $role === self::ROLE_ADMIN,
            'custom_page' => false,
            'survey' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     * @return array<string, mixed>
     */
    public static function mergeApps(array $a, array $b): array
    {
        $rank = ['none' => 0, 'view' => 1, 'edit' => 2];
        $out = [];
        foreach (self::noApps() as $k => $default) {
            $x = $a[$k] ?? $default;
            $y = $b[$k] ?? $default;
            $out[$k] = is_bool($default) ? ($x === true || $y === true) : (($rank[$y] ?? 0) > ($rank[$x] ?? 0) ? $y : $x);
        }

        return $out;
    }

    /** 「AI 生成系统」这一项折算成旧的角色名（StudioCaps、ActionAccess 等仍按角色判） */
    public static function roleOf(array $apps): string
    {
        return match ($apps['studio'] ?? 'none') {
            'edit' => ($apps['experts'] ?? false) === true ? self::ROLE_ADMIN : self::ROLE_EDITOR,
            'view' => self::ROLE_VIEWER,
            default => self::ROLE_NONE,
        };
    }

    /** 有没有任何一项 AI 功能（额度、AI 系统清单等公共读接口用） */
    public static function anyAi(array $apps): bool
    {
        return ($apps['studio'] ?? 'none') !== 'none' || ($apps['insight'] ?? 'none') !== 'none'
            || ($apps['tools'] ?? false) === true || ($apps['cube_build'] ?? false) === true || ($apps['guide'] ?? false) === true;
    }

    /** 某个角色能不能做某类动作 */
    public static function allows(string $role, string $action): bool
    {
        return match ($action) {
            'read' => $role !== self::ROLE_NONE,
            'write' => in_array($role, [self::ROLE_ADMIN, self::ROLE_EDITOR], true),
            'publish' => in_array($role, [self::ROLE_ADMIN, self::ROLE_EDITOR], true),
            'experts' => $role === self::ROLE_ADMIN,
            'acl' => $role === self::ROLE_ADMIN,
            default => false,
        };
    }

    /** @return list<array<string, mixed>> */
    public function grants(int $companyId): array
    {
        return AiAclGrant::query()
            ->where('company_id', $companyId)
            ->orderBy('id')
            ->get()
            ->map(fn (AiAclGrant $g): array => [
                'user_id' => $g->user_id,
                'role' => $g->role,
                'display_name' => $g->display_name,
                'granted_by' => $g->granted_by,
                'updated_at' => $g->updated_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /**
     * 整体替换本企业的旧授权名单（R1 起只许收回或降级：名单里原来没有的人不加，想升级的保持原角色）。
     * 新增授权请到「管理员权限配置 → AI 应用权限」。
     *
     * @param  list<array{user_id:int, role:string, display_name?:?string}>  $items
     */
    public function replace(int $companyId, array $items, int $grantedBy): void
    {
        $rank = [self::ROLE_VIEWER => 1, self::ROLE_EDITOR => 2, self::ROLE_ADMIN => 3];
        $existing = AiAclGrant::query()->where('company_id', $companyId)->pluck('role', 'user_id')->all();
        $kept = [];
        foreach ($items as $item) {
            $userId = (int) ($item['user_id'] ?? 0);
            $role = (string) ($item['role'] ?? '');
            if (! isset($existing[$userId], $rank[$role])) {
                continue; // 原来不在名单里：不新增
            }
            if ($rank[$role] > ($rank[(string) $existing[$userId]] ?? 0)) {
                $role = (string) $existing[$userId]; // 想升级：保持原样
            }
            $kept[] = ['user_id' => $userId, 'role' => $role, 'display_name' => $item['display_name'] ?? null];
        }
        $items = $kept;
        $writersBefore = AiAclGrant::query()->where('company_id', $companyId)->whereIn('role', [self::ROLE_ADMIN, self::ROLE_EDITOR])->pluck('user_id')->map(static fn ($id) => (int) $id)->all();
        $keep = [];
        foreach ($items as $item) {
            $userId = (int) ($item['user_id'] ?? 0);
            $role = (string) ($item['role'] ?? '');
            if ($userId <= 0 || ! in_array($role, self::ROLES, true)) {
                continue;
            }
            $keep[] = $userId;
            AiAclGrant::query()->updateOrCreate(
                ['company_id' => $companyId, 'user_id' => $userId],
                ['role' => $role, 'display_name' => $item['display_name'] ?? null, 'granted_by' => $grantedBy],
            );
        }

        AiAclGrant::query()
            ->where('company_id', $companyId)
            ->when($keep !== [], fn ($q) => $q->whereNotIn('user_id', $keep))
            ->delete();

        $this->stopRevokedCubeRuns($companyId, $writersBefore);
    }

    /** 收回编辑权限的人，他在跑的 AI 鼠标搭建自动停下（S11-3）。企业超管天然有权限，不停。 */
    private function stopRevokedCubeRuns(int $companyId, array $writersBefore): void
    {
        $writersAfter = AiAclGrant::query()->where('company_id', $companyId)->whereIn('role', [self::ROLE_ADMIN, self::ROLE_EDITOR])->pluck('user_id')->map(static fn ($id) => (int) $id)->all();
        $lost = array_values(array_diff($writersBefore, $writersAfter));
        if ($lost === [] || ! \Illuminate\Support\Facades\Schema::hasTable('ai_cube_runs')) {
            return;
        }
        $active = \App\Domain\CubeBuild\Models\CubeRun::query()->where('company_id', $companyId)->whereIn('user_id', $lost)
            ->whereIn('status', \App\Domain\CubeBuild\Models\CubeRun::ACTIVE)->distinct()->pluck('user_id')->map(static fn ($id) => (int) $id)->all();
        foreach ($active as $userId) {
            $this->stopCubeRunsOf($companyId, $userId);
        }
    }

    /**
     * 这个人已经没有 AI 鼠标搭建权限了（管理员权限配置里取消、旧名单收回、离开企业……走哪条路都一样），
     * 停掉他在跑的 AI 鼠标搭建。仍有权限的（含企业超管）不停。AiAccessControl 拒绝 cube-build 请求时也调这里。返回停了几个。
     */
    public function stopCubeRunsOf(int $companyId, int $userId): int
    {
        try {
            if ($companyId <= 0 || $userId <= 0 || ! \Illuminate\Support\Facades\Schema::hasTable('ai_cube_runs')
                || ! \App\Domain\CubeBuild\Models\CubeRun::query()->where('company_id', $companyId)->where('user_id', $userId)->whereIn('status', \App\Domain\CubeBuild\Models\CubeRun::ACTIVE)->exists()
                || ($this->resolve($companyId, $userId)['apps']['cube_build'] ?? false) === true) {
                return 0;
            }

            return app(\App\Domain\CubeBuild\RunService::class)->stopForUser($companyId, $userId);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('ai.cube.stop_on_revoke_failed', ['error' => (new \ReflectionClass($e))->getShortName()]);

            return 0;
        }
    }
}
