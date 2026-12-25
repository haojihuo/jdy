<?php

namespace Jdy2\TenantKit\Adapters;

use Jdy2\TenantKit\Package\LogicalPackage;
use Jdy2\TenantKit\Portable\ExportScope;
use Jdy2\TenantKit\Portable\PortablePackage;
use Jdy2\TenantKit\Portable\PortableRefs;

/**
 * 导出时交给适配器的上下文。
 *
 * logical：TenantReader 读出的租户库对象（适配器据此判断哪些栏目在包里）；
 * systemIds：包里的源系统 id；options：导出向导的选项（如 ai_tools: [id]、demo_forms: ['col:12']、dataflow_anchor）；
 * raw[type]：prepare() 暂存的原始对象（源 id => 原始数据），export() 用。
 */
final class ExportContext
{
    /** @var array<string, array<int|string, array<string, mixed>>> */
    public array $raw = [];

    /**
     * @param  list<int>  $systemIds
     * @param  array<string, mixed>  $options
     */
    public function __construct(
        public readonly PortablePackage $package,
        public readonly LogicalPackage $logical,
        public readonly ExportScope $scope,
        public readonly PortableRefs $refs,
        public readonly array $systemIds,
        public readonly array $options = [],
    ) {}

    /** 源栏目是否在包里（数据源、消息、单据转换、二维码只导出包内栏目的） */
    public function hasColumn(int $columnId): bool
    {
        return $this->scope->keys->known('col:'.$columnId) !== null;
    }

    public function isPackageSystem(int $systemId): bool
    {
        return in_array($systemId, $this->systemIds, true);
    }

    /** 包是否把「整系统 / 表单模板」导进来了（只导单打印 / 单审批模板时适配器一般不导任何东西） */
    public function kind(): string
    {
        return $this->package->kind();
    }
}
