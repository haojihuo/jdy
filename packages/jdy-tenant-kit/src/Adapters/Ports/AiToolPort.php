<?php

namespace Jdy2\TenantKit\Adapters\Ports;

/**
 * AI 小工具（ai-service E1：GET /internal/tools/{id}/export、POST /internal/tools/import，MG 交付）。
 * 导出的是已发布版本的定义（自包含，无租户引用）；导入时 source=market、带 license_id，市场来源工具禁止被客户再导出 / 复制。
 */
interface AiToolPort
{
    /** @return array<string, mixed>|null {name, description, definition:{...}, reads?, writes?, ...} */
    public function exportTool(int $toolId): ?array;

    /** @param array<string, mixed> $tool @param array<string, mixed> $options {source, license_id, existing_tool_id?} @return int 工具 id */
    public function importTool(array $tool, array $options): int;

    public function deleteTool(int $toolId): void;
}
