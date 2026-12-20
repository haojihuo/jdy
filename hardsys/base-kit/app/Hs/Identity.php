<?php

namespace App\Hs;

/**
 * 当前请求的平台身份（来自网关签名头，不可伪造）。业务代码通过 Hs::user() 取。
 */
final class Identity
{
    public const LEVEL_SUPER = 'super_admin';

    public const LEVEL_ADMIN = 'admin';

    public const LEVEL_EMPLOYEE = 'employee';

    /** @param list<int> $deptIds */
    public function __construct(
        public readonly int $userId,
        public readonly int $companyId,
        public readonly string $name,
        public readonly string $level,
        public readonly array $deptIds,
        public readonly ?int $primaryDeptId,
    ) {}

    public function isSuperAdmin(): bool
    {
        return $this->level === self::LEVEL_SUPER;
    }

    public function isAdmin(): bool
    {
        return $this->level === self::LEVEL_SUPER || $this->level === self::LEVEL_ADMIN;
    }

    public function inDept(int $deptId): bool
    {
        return in_array($deptId, $this->deptIds, true);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'user_id' => $this->userId,
            'company_id' => $this->companyId,
            'name' => $this->name,
            'level' => $this->level,
            'dept_ids' => $this->deptIds,
            'primary_dept_id' => $this->primaryDeptId,
        ];
    }
}
