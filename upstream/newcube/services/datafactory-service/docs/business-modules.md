# datafactory-service 业务模块梳理

> 基于当前代码；表名来自 `database/migrations`。  
> **最后审计**：2026-05-18 · [变更索引](./change-history/INDEX.md)  
> **节点类型约定**：画布前端 `FlowNodeType` 与库表 `df_flow_nodes.node_type` 基本一致；其中 **`filter` = 清洗**，**`row_filter` = 行筛选**（与 `FilterNodeExecutor` 注释一致）。

---

## 模块总览

| 模块 | 一句话 |
|---|---|
| 数据源管理 | 注册/查询数据源，字段与预览 |
| 文件导入 | 上传 Excel/CSV 生成 `file` 数据源 |
| 数据流编排 | 画布 CRUD、节点配置、发布 |
| 节点：输入 | 绑定数据源对象与字段 |
| 节点：关联 | 左右表 JOIN |
| 节点：合并 | 多分支 UNION（配置主要在 `config_json`） |
| 节点：分组聚合 | GROUP BY + 指标 |
| 节点：清洗 | 字段选择、公式、嵌套筛选 |
| 节点：筛选 | 行级条件过滤（`row_filter`） |
| 节点：去重 | 按字段组合键保留首行（`dedupe`） |
| 节点：列设置 | 字段勾选/重命名/排序/公式/排名/累加（`field`） |
| 节点：输出 | 结果数据集/物理表 |
| 运行与物化 | 手动/调度执行，写结果表 |
| 调度中心 | Cron/预设频率，自动物化 |
| 运行日志 | 执行记录与明细 |
| 公式引擎 | 清洗节点公式求值（前后端各一套预览） |
| 租户探针 | 联调 CRUD 探针 |

---

## 1. 数据源管理

| 维度 | 内容 |
|---|---|
| 功能说明 | 按 `app_id` 列出数据源；按 `source_code` 拉字段列表与预览样例行 |
| 前端页面/组件 | `FlowDesignerPage.vue`（选源、预览）；`SourceSelectModal.vue`；`SourceTypeMenu.vue` |
| 后端接口 | `GET /api/v1/data-sources`、`/fields`、`/preview`；`GET .../test` |
| 控制器 | `DataSourceController` |
| Service | `DataSourcePreviewReader`、`PreviewRowNormalizer` |
| Model | `DfDataSource`、`DfDataSourceObject`、`DfDataSourceField` |
| 数据表 | `df_data_sources`、`df_data_source_objects`、`df_data_source_fields` |
| 配置 | `config/database.php`；数据源连接信息在 `df_data_sources.config_json` |

---

## 2. 文件导入

| 维度 | 内容 |
|---|---|
| 功能说明 | 三步：upload → parse → confirm；创建 `DfFileImportJob` 并最终注册 file 数据源 |
| 前端 | `FileImportDrawer.vue`（`FlowDesignerPage` 内唤起） |
| 后端接口 | `POST /api/v1/file-import/upload`、`/{jobId}/parse`、`/{jobId}/confirm` |
| 控制器 | `FileImportController`（逻辑在 Controller 内 + `Storage`） |
| Model | `DfFileImportJob`、`DfFileImportColumn`；确认后写入 `DfDataSource*` |
| 数据表 | `df_file_import_jobs`、`df_file_import_columns` |
| 存储 | `storage/app/private/datafactory/imports/...` |

---

## 3. 数据流编排（画布）

| 维度 | 内容 |
|---|---|
| 功能说明 | 列表、进入设计器、保存画布、改标题、复制、删除、发布校验 |
| 前端页面 | `FlowListPage.vue`（列表）；`FlowDesignerPage.vue`（主画布，约 6000+ 行） |
| 状态 | `stores/flowDesigner.ts` |
| 后端接口 | `GET/POST/PATCH/DELETE /api/v1/flows*`（见 api-file-map） |
| 控制器 | `FlowController` |
| Service | `FlowCanvasSaveService`、`FlowCanvasLoadService`、`FlowCopyService`、`FlowDeleteService`、`FlowPublishService`、`FlowGraphPublishValidator` |
| Model | `DfFlow`、`DfFlowNode`、`DfFlowEdge`、各 `DfNode*Config` |
| 数据表 | `df_flows`、`df_flow_nodes`、`df_flow_edges`、`df_node_input_config`、`df_node_join_config`、`df_node_aggregate_config`、`df_node_filter_config`、`df_node_output_config` |
| 发布字段 | `df_flows.publish_status`、`publish_version`、`published_at`（迁移 `2026_05_06_000001`） |

**合并节点（union）**：`FlowCanvasSaveService` 将配置写入 `df_flow_nodes.config_json`（**无**独立 `df_node_union_config` 表）。

---

## 4. 节点：输入（input）

| 维度 | 内容 |
|---|---|
| 功能说明 | 选择数据源与对象、字段；预览使用 `sample_rows_json` 或预览 API |
| 前端 | `FlowDesignerPage` 输入节点检视器、拖拽「输入」 |
| 配置存储 | `df_node_input_config` |
| 预览 | `OutputPreviewShapeBuilder::shapeFromInput` |

---

## 5. 节点：关联（join）

| 维度 | 内容 |
|---|---|
| 功能说明 | inner/left/right/full，关联条件，字段映射 |
| 前端组件 | `JoinConfigPanel.vue`、`JoinFieldMapper.vue`、`JoinTypeTabs.vue`、`JoinExamplePanel.vue` |
| 配置存储 | `df_node_join_config` |
| Service | `JoinResultBuilder` |
| 预览 | 前端 `FlowDesignerPage` 内 join 预览逻辑 + 后端 `shapeFromJoin` |

---

## 6. 节点：合并（union）

| 维度 | 内容 |
|---|---|
| 功能说明 | 多上游分支 UNION / UNION ALL，列映射（`result_fields` + `source_mappings` 或旧 `union_column_mappings`） |
| 前端 | `FlowDesignerPage` union 检视器；`utils/unionNodeConfig.ts` |
| 配置存储 | `df_flow_nodes.config_json` |
| Service | `UnionResultBuilder`、`UnionNodeConfigNormalizer`、`UnionNodeExecutor`（SQL 拼接） |

---

## 7. 节点：分组聚合（aggregate）

| 维度 | 内容 |
|---|---|
| 功能说明 | 分组字段 + 聚合指标（SUM/AVG/COUNT 等） |
| 前端 | `AggregateConfigForm.vue`；`utils/aggregatePreview.ts` |
| 配置存储 | `df_node_aggregate_config` |
| Service | `AggregateResultBuilder`、`AggregateNodeConfigNormalizer`、`AggregateNodeExecutor` |

---

## 8. 节点：清洗（filter）

| 维度 | 内容 |
|---|---|
| 功能说明 | 启用/重命名字段、**公式字段**、嵌套条件筛选（`filters` 树） |
| 前端 | `CleanNodeConfigForm.vue`；`FilterDialog.vue`、`FilterGroup.vue`、`FilterCondition.vue`；公式：`CleanFormulaFieldDialog.vue`、`FormulaEditor.vue`、`FunctionTree.vue`、`VariablePanel.vue` |
| 预览 | `frontend/src/utils/cleanNodePreview.ts`（`evaluateFormula`） |
| 后端预览/物化 | `CleanNodeResultBuilder`、`CleanFormulaEvaluator`、`CleanFilterEvaluator` |
| 配置存储 | `df_node_filter_config.clean_rules_json`、`filter_conditions_json` |
| 单元测试 | `tests/Unit/CleanNodeResultBuilderTest.php` |

---

## 9. 节点：筛选（row_filter）

| 维度 | 内容 |
|---|---|
| 功能说明 | 仅按条件过滤行，列结构与上游一致；配置 `row_filter_logic` / `row_filter_conditions` |
| 前端 | `FilterConfigPanel.vue`、`FilterConditionRow.vue`；`utils/rowFilterPreview.ts` |
| 后端 | `FilterNodeExecutor`；`OutputPreviewShapeBuilder::shapeFromRowFilter` |
| 配置存储 | `df_flow_nodes.config_json`（**待确认** 是否同步写入 `df_node_filter_config`：当前保存服务主要写清洗到 filter_config 表，row_filter 以 `config_json` 为主） |
| 单元测试 | `tests/Unit/FilterNodeExecutorTest.php` |

---

## 10. 节点：去重（dedupe）

| 维度 | 内容 |
|---|---|
| 功能说明 | 按选定字段组合键保留首行；单上游入线；列结构与上游一致 |
| 前端 | `DedupeConfigPanel.vue`；`utils/dedupePreview.ts` |
| 后端 | `DedupeNodeExecutor`；`OutputPreviewShapeBuilder::shapeFromDedupe` |
| 配置存储 | `df_flow_nodes.config_json`：`dedupe_fields` |
| 单元测试 | `tests/Unit/DedupeNodeExecutorTest.php` |

---

## 11. 节点：列设置（field）

| 维度 | 内容 |
|---|---|
| 功能说明 | 勾选/重命名/类型/顺序；公式、排名、累加汇总；单上游；预览分页 100 条 |
| 前端 | `CleanNodeConfigForm`（`variant=field`）、`CleanFormulaFieldDialog`（`enableDerivedKinds`） |
| 后端 | `CleanNodeResultBuilder` + `CleanDerivedColumnApplier`；`shapeFromFilter` 复用 |
| 配置存储 | `df_flow_nodes.config_json` + `df_node_filter_config`（与清洗同表） |
| 单元测试 | `tests/Unit/CleanDerivedColumnApplierTest.php` |

---

## 12. 节点：输出（output）

| 维度 | 内容 |
|---|---|
| 功能说明 | 数据集名、物理表名、写入模式、可见列 |
| 前端 | `FlowDesignerPage` 输出节点检视器 |
| 配置存储 | `df_node_output_config` |
| 结果注册 | `df_result_tables`、`df_result_table_fields` |
| Service | `OutputResultTableProvisioner`、`OutputEffectiveColumnsResolver` |

---

## 13. 运行与物化

| 维度 | 内容 |
|---|---|
| 功能说明 | 「更新数据」→ 创建 `df_flow_runs` → 队列或同步执行 → `FlowOutputMaterializeService` 写物理表 |
| 前端 | `FlowListPage`（更新数据）；列表轮询 `api/flow.ts` `pollFlowRunUntilTerminal` |
| 后端接口 | `POST /api/v1/flows/{id}/run`；`POST .../run-logs/{logId}/rerun` |
| 控制器 | `FlowRunLogController` |
| Service | `FlowRunnerService`、`FlowOutputMaterializeService`、`OutputPreviewShapeBuilder` |
| Job | `ExecuteFlowMaterializeJob` |
| 数据表 | `df_flow_runs`、`df_flow_run_logs`；动态物理表 `df_node_output_config.target_table_name` |

---

## 14. 调度中心

| 维度 | 内容 |
|---|---|
| 功能说明 | 启用/禁用、Cron/预设、下次运行时间；命令行每分钟扫描 |
| 前端 | `FlowScheduleLogDrawer.vue`、`FlowScheduleForm.vue`（从列表页打开） |
| 后端接口 | `GET/POST /api/v1/flows/{id}/schedule` |
| 控制器 | `FlowScheduleController` |
| Service | `FlowScheduleService` |
| Command | `DataFactoryRunSchedulesCommand`（`data-factory:run-schedules`） |
| Model/表 | `DfFlowSchedule` → `df_flow_schedules` |

---

## 15. 运行日志

| 维度 | 内容 |
|---|---|
| 功能说明 | 分页列表、单条详情（含 run 状态与 error_message） |
| 前端 | `FlowRunLogTable.vue`、`FlowRunLogDetailDialog.vue`、`FlowRunStatusTag.vue` |
| 后端接口 | `GET /api/v1/flows/{id}/run-logs`、`.../{logId}` |
| Service | `FlowRunLogService` |
| 数据表 | `df_flow_runs`（列表项主键常为 run id）；`df_flow_run_logs`（明细日志行） |

**待确认**：前端文案「logId」与表 `df_flow_run_logs.id` / `df_flow_runs.id` 的对应关系以 `FlowRunLogController::show` 返回结构为准。

---

## 16. 公式引擎（横切）

| 维度 | 内容 |
|---|---|
| 功能说明 | 清洗节点 `formula_fields[].expression` 求值 |
| 前端 | `formulaFunctionCatalog.ts`、`cleanNodePreview.ts` |
| 后端 | `CleanFormulaEvaluator.php` |
| 能力 | 数学/文本/日期/逻辑函数；顶层算术 `YEAR(NOW())-YEAR([字段])` 等 |

---

## 17. 审计与探针

| 维度 | 内容 |
|---|---|
| 审计 | `df_data_factory_audit_logs` / `DfDataFactoryAuditLog`；`DataFactoryAuditLogger` 写入：`flow.delete`、`flow.publish`、`flow.copy`、`flow.schedule.update`、`datasource.delete`、`file_import.submit` |
| 探针 | `POST /api/v1/tenant/self-crud-probe` → `TenantSelfCrudProbeController` |

---

## 18. 配置文件速查

| 文件 | 用途 |
|---|---|
| `frontend/.env.development` | `VITE_DF_APP_ID`、`VITE_DEV_API_ORIGIN`、`VITE_COMPANY_ID` |
| `frontend/vite.config.ts` | `/api` 代理、`base=/data-factory/` |
| `frontend/src/api/http.ts` | Axios、`X-Company-Id` |
| `frontend/src/api/flow.ts` | `VITE_DF_API_PREFIX`、复制/删除/调度/运行 API |
| `routes/api.php` | 路由表 |
| `bootstrap/app.php` | 调度注册 |
