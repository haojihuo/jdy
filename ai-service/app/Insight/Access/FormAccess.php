<?php

namespace App\Insight\Access;

/**
 * 提问者对某张表单的有效数据权限（company-service effective-access 的结果）。
 *
 * createdByUserIds === null  → 全量（manage_all / 超管 / 未设范围）
 * createdByUserIds === []    → 一行都看不到
 * 其它                        → 只能看这些人创建的实例
 */
final class FormAccess
{
    /**
     * @param  list<int>|null  $createdByUserIds
     */
    public function __construct(
        public readonly bool $canRead,
        public readonly ?array $createdByUserIds,
        public readonly string $dataScope = '',
        public readonly bool $isSuperAdmin = false,
        public readonly bool $canCreate = false,
        public readonly bool $canMutate = false,
    ) {}

    public static function denied(): self
    {
        return new self(canRead: false, createdByUserIds: [], dataScope: 'none');
    }

    public static function full(): self
    {
        return new self(canRead: true, createdByUserIds: null, dataScope: 'manage_all');
    }

    /** 能看全部实例：可以直接走 forms 内部聚合接口 */
    public function isFullScope(): bool
    {
        return $this->canRead && $this->createdByUserIds === null;
    }

    /** 范围里一个人都没有 */
    public function isEmptyScope(): bool
    {
        return ! $this->canRead || $this->createdByUserIds === [];
    }

    /**
     * 转成 forms-service 公共接口认的强制头，与网关 FormsEngineController::resolvePublishAccessHeaders 一致。
     *
     * @return array<string, string>
     */
    public function toFormHeaders(): array
    {
        $createdBy = '*';
        if ($this->createdByUserIds !== null) {
            $createdBy = $this->createdByUserIds === [] ? '' : implode(',', $this->createdByUserIds);
        }

        return [
            'X-Form-Access-Enforce' => '1',
            'X-Form-Data-Scope' => $this->dataScope,
            'X-Form-Created-By-In' => $createdBy,
            'X-Form-Can-Create' => $this->canCreate ? '1' : '0',
            'X-Form-Can-Read' => $this->canRead ? '1' : '0',
            'X-Form-Can-Mutate' => $this->canMutate ? '1' : '0',
            'X-Form-Is-Super-Admin' => $this->isSuperAdmin ? '1' : '0',
        ];
    }

    /** 给用户看的范围说明 */
    public function label(): string
    {
        if (! $this->canRead) {
            return '无权查看';
        }
        if ($this->createdByUserIds === null) {
            return '全部数据';
        }
        if ($this->createdByUserIds === []) {
            return '无可见数据';
        }

        return match ($this->dataScope) {
            'self' => '仅本人数据',
            'department', 'dept' => '本部门数据',
            'department_and_sub', 'dept_and_sub' => '本部门及下级数据',
            default => '指定范围（'.count($this->createdByUserIds).' 人）',
        };
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'can_read' => $this->canRead,
            'data_scope' => $this->dataScope,
            'created_by_user_ids' => $this->createdByUserIds,
            'is_super_admin' => $this->isSuperAdmin,
            'label' => $this->label(),
        ];
    }
}
