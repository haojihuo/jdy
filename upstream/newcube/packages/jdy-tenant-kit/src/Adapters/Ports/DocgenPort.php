<?php

namespace Jdy2\TenantKit\Adapters\Ports;

/** 单据转换（docgen-service 市场口：规则导出 / 导入 / 停用 / 启用，MG 交付 docgen-service/app/Market/**）。 */
interface DocgenPort
{
    /** @return list<array<string, mixed>> 该系统作为来源或目标的规则 */
    public function listRules(int $systemId): array;

    /** @param array<string, mixed> $rule @return int 规则 id */
    public function createRule(array $rule): int;

    public function setEnabled(int $id, bool $enabled): void;

    public function deleteRule(int $id): void;
}
