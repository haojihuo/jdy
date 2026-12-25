<?php

namespace Jdy2\TenantKit\Adapters\Ports;

/**
 * 数据工厂（datafactory-service，中心库）。读：现有 GET；写：/datasets/cube-menu、/flows/save → publish → schedule；
 * 删除数据源走 E4 内部口（MG 交付）。listFlows 要把两种 app_id 约定（系统 id、ai-service 固定的 data_factory_app_id）都扫（04 §2.2）。
 */
interface DataFactoryPort
{
    /** @return list<array{source_code: string, system_id?: int, column_id?: int, dataset_name?: string, menu_name?: string, fields?: list<array{field_code: string}>}> */
    public function listDataSources(int $systemId): array;

    /** @param list<string> $fieldCodes  @return string source_code（cube_<sys>_<col>） */
    public function registerDataset(int $systemId, int $columnId, string $datasetName, string $menuName, array $fieldCodes): string;

    public function deleteDataset(int $systemId, string $sourceCode): void;

    /** @return list<array{id: int, flow_name?: string, name?: string}> */
    public function listFlows(int $systemId): array;

    /** @return array{id: int, flow_name: string, nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>, schedule?: array<string, mixed>}|null */
    public function getFlow(int $systemId, int $flowId): ?array;

    /** @return int flow_id */
    public function saveFlow(int $systemId, string $name, array $nodes, array $edges): int;

    public function publishFlow(int $systemId, int $flowId): void;

    /** @param array{is_enabled: bool, preset_key?: string, cron_expression?: string} $schedule */
    public function scheduleFlow(int $systemId, int $flowId, array $schedule): void;

    public function deleteFlow(int $systemId, int $flowId): void;

    /** 数据流发布后的输出字段 @return list<array{fieldId: string, fieldName: string}> */
    public function flowFields(int $systemId, int $flowId): array;

    /** 物化表名 df_rt_*（聚合页 source.tableName 用）；还没物化返回 null */
    public function flowTable(int $systemId, int $flowId): ?string;
}
