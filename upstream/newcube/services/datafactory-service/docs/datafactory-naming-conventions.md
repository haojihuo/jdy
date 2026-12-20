# DataFactory 命名规范（Model / Repository / Migration）

## 1. Eloquent Model 命名规范

- 命名：`Df` + 业务实体（PascalCase）
- 目录：`app/Models`
- 表映射：显式 `protected $table = 'df_xxx'`
- 推荐：`protected $guarded = [];`
- JSON 字段：统一配置在 `$casts` 为 `array`
- 时间字段：`created_at`、`updated_at` cast 为 `datetime`

### 模型与表映射

- `DfDataSource` -> `df_data_sources`
- `DfDataSourceObject` -> `df_data_source_objects`
- `DfDataSourceField` -> `df_data_source_fields`
- `DfFlow` -> `df_flows`
- `DfFlowNode` -> `df_flow_nodes`
- `DfFlowEdge` -> `df_flow_edges`
- `DfNodeInputConfig` -> `df_node_input_config`
- `DfNodeJoinConfig` -> `df_node_join_config`
- `DfNodeAggregateConfig` -> `df_node_aggregate_config`
- `DfNodeFilterConfig` -> `df_node_filter_config`
- `DfNodeOutputConfig` -> `df_node_output_config`
- `DfFlowRun` -> `df_flow_runs`
- `DfFlowRunLog` -> `df_flow_run_logs`
- `DfResultTable` -> `df_result_tables`
- `DfResultTableField` -> `df_result_table_fields`

## 2. Repository 命名规范

- 接口：`{Model}RepositoryInterface`
- 实现：`{Model}Repository`
- 接口目录：`app/Repositories/Contracts`
- 实现目录：`app/Repositories/Eloquent`
- 公共行为抽象：
  - `BaseRepositoryInterface`
  - `BaseEloquentRepository`

### 统一方法契约

- `findById(int $id): ?object`
- `paginate(int $perPage = 20, array $filters = [])`
- `create(array $data): object`
- `updateById(int $id, array $data): ?object`
- `deleteById(int $id): bool`

## 3. Migration 命名规范

- 文件名：`YYYY_MM_DD_HHMMSS_create_df_xxx_table.php`
- 一表一迁移，避免大迁移难回滚
- 索引命名：
  - 唯一索引：`uk_df_xxx_yyy`
  - 普通索引：`idx_df_xxx_yyy`
  - 外键：`fk_df_xxx_yyy`
- 所有字段必须带 `comment`
- 所有表必须带表注释

## 4. 迁移拆分建议

当前项目已有整合迁移：
- `database/migrations/2026_04_21_000001_create_df_full_schema_tables.php`

后续建议拆分为 15 个独立迁移文件，按依赖顺序执行：
1. data source 主档
2. data source objects
3. data source fields
4. flows
5. nodes
6. edges
7~11. node configs
12~13. runs & logs
14~15. result tables
