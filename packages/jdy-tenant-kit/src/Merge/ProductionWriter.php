<?php

namespace Jdy2\TenantKit\Merge;

/**
 * 回写生产的唯一出口：**只走各服务的写接口**（P5 §0-7、契约 §7，与 ai-service TenantWriter 同一组 URL 与请求头），
 * 以保住业务校验、懒建表、缓存一致。installer-service 的 HttpProductionWriter 是正式实现；
 * kit 的测试替身 tests/Support/EmulatedWriter 在临时库上模拟同样的语义（insert-only 定义、审批多版本、打印原地改）。
 *
 * 读方法（latest*、active*、count*）允许走只读库连接 —— jdy2_installer_rw 对正式库只有 SELECT。
 * 失败一律抛 WriteFailure（带步骤、对象、HTTP 状态），由 MergeApplier 决定停还是继续。
 */
interface ProductionWriter
{
    public function createApp(string $name): int;

    public function renameApp(int $app, string $name): void;

    public function deleteApp(int $app): void;

    public function countAppData(int $app): int;

    public function createColumn(int $app, string $nodeType, string $name, ?int $parentId, string $clientNodeId): int;

    public function renameColumn(int $app, int $column, string $name): void;

    public function moveColumn(int $app, int $column, ?int $parentId): void;

    /** 软删（上游 system_columns 有 deleted_at，可 restore） */
    public function deleteColumn(int $app, int $column): void;

    public function restoreColumn(int $app, int $column): void;

    public function countColumnData(int $app, int $column): int;

    /** 表单「再存一版」，返回新 definition_id */
    public function createDefinition(int $app, int $column, array $schema): int;

    public function latestDefinitionId(int $app, int $column): ?int;

    /**
     * 写发布配置（整份替换）。$scopes 为 null = 「从未发布过才写默认（全员 · 本人数据）」，已有配置不动（TenantWriter::publishForm 语义）。
     *
     * @param  list<array<string, mixed>>|null  $scopes
     */
    public function publishForm(int $app, int $column, ?array $scopes): void;

    public function createApprovalFlow(int $app, int $column, array $flow): int;

    public function createApprovalFlowVersion(int $app, int $column): int;

    public function saveApprovalFlow(int $app, int $column, int $flowId, array $flow): void;

    public function enableApprovalFlow(int $app, int $flowId): void;

    public function activeApprovalFlowId(int $app, int $column): ?int;

    public function createPrintTemplate(int $app, int $column, string $name, array $data): int;

    public function updatePrintTemplate(int $app, int $templateId, string $name, array $data): void;

    public function deletePrintTemplate(int $app, int $templateId): void;

    /** $kind = dashboard | aggregate */
    public function createPageDefinition(int $app, int $column, string $kind, array $schema): int;

    /** @param list<array<string, mixed>>|null $scopes null = 保留现有范围（没有则全员） */
    public function publishPage(int $app, int $column, int $definitionId, ?array $scopes): void;

    public function publishedPageDefinitionId(int $app, int $column): ?int;
}
