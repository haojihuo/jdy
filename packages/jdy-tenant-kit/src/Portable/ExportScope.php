<?php

namespace Jdy2\TenantKit\Portable;

/**
 * 一次导出的上下文：业务键分配器、成员 → 角色归并表、资产映射、报告。
 *
 * mode：
 *  - publish：上架导出（严格）：未归入角色的成员、部门、包外引用、没抓到的资产都**去掉并报 error**，包里绝不留源企业 id；
 *  - mirror：升级时把客户现状转成可移植形态做三方合并（无损）：上述内容原样保留（$member / ext: 前缀），再还原回去不丢东西。
 */
final class ExportScope
{
    public const PUBLISH = 'publish';

    public const MIRROR = 'mirror';

    /** @var array<string, list<string>> 角色业务键 → 用到它的对象业务键（manifest.roles[].used_by） */
    public array $roleUsage = [];

    /** @var array<int, string> oss 文件 id → 资产 sha256 */
    public array $assetIds = [];

    /** @var array<string, array{fileId: int, sha: string}> 包内资产来源（报告用） */
    public array $assetSources = [];

    /** @var callable(int): ?int|null 定义 id → 栏目 id（适配器原始数据里的 definition_id 用） */
    private $definitionColumn;

    /**
     * @param  array<int, string>  $memberRoles  iam_user_id → 角色业务键（role:safety_admin）
     * @param  list<int>  $systemIds  包里的系统（源 id）
     */
    public function __construct(
        public readonly KeyAllocator $keys,
        public readonly array $memberRoles = [],
        public readonly string $mode = self::PUBLISH,
        public readonly Report $report = new Report(),
        public readonly array $systemIds = [],
        ?callable $definitionColumn = null,
    ) {
        $this->definitionColumn = $definitionColumn;
    }

    public function strict(): bool
    {
        return $this->mode === self::PUBLISH;
    }

    public function definitionColumn(int $definitionId): ?int
    {
        return $this->definitionColumn !== null ? ($this->definitionColumn)($definitionId) : null;
    }

    public function useRole(string $role, string $objectKey): void
    {
        if (! in_array($objectKey, $this->roleUsage[$role] ?? [], true)) {
            $this->roleUsage[$role][] = $objectKey;
        }
    }
}
