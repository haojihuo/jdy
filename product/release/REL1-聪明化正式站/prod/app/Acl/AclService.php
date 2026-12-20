<?php

namespace App\Acl;

use App\Models\AiAclGrant;

/**
 * AI 工作台权限：企业超管天然 admin；其余成员看 ai_acl_grants。
 */
final class AclService
{
    public const ROLE_ADMIN = 'admin';

    public const ROLE_EDITOR = 'editor';

    public const ROLE_VIEWER = 'viewer';

    public const ROLE_NONE = 'none';

    public const ROLES = [self::ROLE_ADMIN, self::ROLE_EDITOR, self::ROLE_VIEWER];

    public function __construct(private readonly CompanyProbe $probe) {}

    /**
     * @return array{role:string, permission_level:string, is_platform:bool, inherited:bool}
     */
    public function resolve(int $companyId, int $userId): array
    {
        $level = $this->probe->permissionLevel($companyId, $userId);
        $isPlatform = $this->probe->isPlatformCompany($companyId, $userId);

        if ($level === 'super_admin') {
            return ['role' => self::ROLE_ADMIN, 'permission_level' => $level, 'is_platform' => $isPlatform, 'inherited' => true];
        }

        $grant = AiAclGrant::query()
            ->where('company_id', $companyId)
            ->where('user_id', $userId)
            ->first();

        $role = $grant !== null && in_array($grant->role, self::ROLES, true) ? $grant->role : self::ROLE_NONE;

        return ['role' => $role, 'permission_level' => $level, 'is_platform' => $isPlatform, 'inherited' => false];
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
     * 整体替换本企业的授权名单。
     *
     * @param  list<array{user_id:int, role:string, display_name?:?string}>  $items
     */
    public function replace(int $companyId, array $items, int $grantedBy): void
    {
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
    }
}
