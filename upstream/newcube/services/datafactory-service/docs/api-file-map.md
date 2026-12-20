# 接口与后端文件对应关系

> 默认前缀：`/api/v1`（`routes/api.php`）。  
> 中间件：`ensure.default.company.id.header`（需 `X-Company-Id`，前端 `api/http.ts` 注入）。  
> 经 **backend 网关** 时前缀常为 `/api/v1/data-factory`（`frontend` 的 `VITE_DF_API_PREFIX`）。  
> **最后审计**：2026-05-18 · [变更索引](./change-history/INDEX.md)

---

## 图例

- **调用页面**：本仓 SPA 中实际出现的调用点；网关-only 的调用标「待确认」。
- **物理表**：元数据表；结果数据写入动态表名见输出节点配置。

---

## 1. 健康与探针


| 方法   | 路径                        | 控制器                             | Service      | Model | 数据表 | 调用方  |
| ---- | ------------------------- | ------------------------------- | ------------ | ----- | --- | ---- |
| GET  | `/up`                     | Laravel 内置                      | —            | —     | —   | 运维   |
| GET  | `/health`                 | `HealthController`              | —            | —     | —   | 运维   |
| POST | `/tenant/self-crud-probe` | `TenantSelfCrudProbeController` | 构造注入（待确认具体类） | 待确认   | 待确认 | 联调脚本 |


---

## 2. 数据源


| 方法  | 路径                                   | 控制器                            | Service                   | Model                                    | 数据表                                              | 调用方                     |
| --- | ------------------------------------ | ------------------------------ | ------------------------- | ---------------------------------------- | ------------------------------------------------ | ----------------------- |
| GET | `/data-sources`                      | `DataSourceController@index`   | —（Controller 内 Query）     | `DfDataSource`                           | `df_data_sources`                                | `SourceSelectModal.vue` |
| GET | `/data-sources/test`                 | `DataSourceController@test`    | —                         | `DfDataSource`                           | `df_data_sources`                                | 待确认（调试）                 |
| GET | `/data-sources/{sourceCode}/fields`  | `DataSourceController@fields`  | —                         | `DfDataSourceField`、`DfDataSourceObject` | `df_data_source_fields`、`df_data_source_objects` | `FlowDesignerPage.vue`  |
| GET | `/data-sources/{sourceCode}/preview` | `DataSourceController@preview` | `DataSourcePreviewReader` | 同上 + 样例 JSON                             | 同上 + `config_json` 内样例                           | `FlowDesignerPage.vue`  |


**公共参数**：多数需 `app_id`（query 或约定）。

---

## 3. 数据流（Flows）


| 方法     | 路径                        | 控制器                          | Service                                          | Model                                                | 数据表                                                   | 调用方                                |
| ------ | ------------------------- | ---------------------------- | ------------------------------------------------ | ---------------------------------------------------- | ----------------------------------------------------- | ---------------------------------- |
| GET    | `/flows`                  | `FlowController@index`       | —（Controller 内 join 子查询）                         | `DfFlow`                                             | `df_flows`、`df_result_tables`、`df_node_output_config` | `FlowListPage.vue`                 |
| GET    | `/flows/{flowId}`         | `FlowController@show`        | `FlowCanvasLoadService`                          | `DfFlow`、`DfFlowNode`、`DfFlowEdge`、各 `DfNode*Config` | 全套编排表                                                 | `FlowDesignerPage.vue`             |
| PATCH  | `/flows/title`            | `FlowController@updateTitle` | —                                                | `DfFlow`                                             | `df_flows`                                            | `FlowDesignerPage.vue`             |
| POST   | `/flows/save`             | `FlowController@save`        | `FlowCanvasSaveService`                          | 同上                                                   | 同上 + 事务写入                                             | `FlowDesignerPage.vue`             |
| POST   | `/flows/{flowId}/publish` | `FlowController@publish`     | `FlowPublishService`、`FlowGraphPublishValidator` | `DfFlow`                                             | `df_flows`（发布字段）                                      | `FlowDesignerPage.vue`             |
| POST   | `/flows/{flowId}/copy`    | `FlowController@copy`        | `FlowCopyService`                                | 编排全套                                                 | 全套                                                    | `FlowListPage.vue` → `api/flow.ts` |
| DELETE | `/flows/{flowId}`         | `FlowController@destroy`     | `FlowDeleteService`                              | 同上                                                   | 同上；可选 DROP 物理表                                        | `FlowListPage.vue` → `api/flow.ts` |


**body 常见字段**：`app_id`（必填）、`flow_id`、`nodes`、`edges`、`canvas` 等（以 `FlowController@save` 校验为准）。

---

## 4. 调度


| 方法   | 路径                         | 控制器                            | Service               | Model            | 数据表                 | 调用方                                    |
| ---- | -------------------------- | ------------------------------ | --------------------- | ---------------- | ------------------- | -------------------------------------- |
| GET  | `/flows/{flowId}/schedule` | `FlowScheduleController@show`  | `FlowScheduleService` | `DfFlowSchedule` | `df_flow_schedules` | `FlowScheduleForm.vue` / `api/flow.ts` |
| POST | `/flows/{flowId}/schedule` | `FlowScheduleController@store` | `FlowScheduleService` | `DfFlowSchedule` | `df_flow_schedules` | 同上                                     |


**定时触发**：`php artisan data-factory:run-schedules` → `DataFactoryRunSchedulesCommand` → `FlowRunnerService`（非 HTTP）。

---

## 5. 运行与日志


| 方法   | 路径                                       | 控制器                          | Service             | Model                      | 数据表                               | 调用方                             |
| ---- | ---------------------------------------- | ---------------------------- | ------------------- | -------------------------- | --------------------------------- | ------------------------------- |
| GET  | `/flows/{flowId}/run-logs`               | `FlowRunLogController@index` | `FlowRunLogService` | `DfFlowRun`                | `df_flow_runs`                    | `FlowRunLogTable.vue`           |
| GET  | `/flows/{flowId}/run-logs/{logId}`       | `FlowRunLogController@show`  | `FlowRunLogService` | `DfFlowRun`、`DfFlowRunLog` | `df_flow_runs`、`df_flow_run_logs` | 详情弹窗、`pollFlowRunUntilTerminal` |
| POST | `/flows/{flowId}/run`                    | `FlowRunLogController@run`   | `FlowRunnerService` | `DfFlowRun`                | `df_flow_runs`                    | `FlowListPage`「更新数据」            |
| POST | `/flows/{flowId}/run-logs/{logId}/rerun` | `FlowRunLogController@rerun` | `FlowRunnerService` | `DfFlowRun`                | `df_flow_runs`                    | `FlowRunLogTable.vue`（待确认）      |


**物化链（run 内部）**：`FlowRunnerService` → `FlowOutputMaterializeService` → `OutputPreviewShapeBuilder` → `ResultTableWriter` → **物理表**（`df_node_output_config.target_table_name`）。

**异步**：`ExecuteFlowMaterializeJob` 队列消费 `FlowRunnerService::processQueuedRun`。

---

## 6. 文件导入


| 方法   | 路径                             | 控制器                            | Service                   | Model                                  | 数据表                                            | 调用方                    |
| ---- | ------------------------------ | ------------------------------ | ------------------------- | -------------------------------------- | ---------------------------------------------- | ---------------------- |
| POST | `/file-import/upload`          | `FileImportController@upload`  | —（Controller + `Storage`） | `DfFileImportJob`、`DfDataSource`       | `df_file_import_jobs`、`df_data_sources`        | `FileImportDrawer.vue` |
| POST | `/file-import/{jobId}/parse`   | `FileImportController@parse`   | —                         | `DfFileImportJob`、`DfFileImportColumn` | `df_file_import_jobs`、`df_file_import_columns` | 同上                     |
| POST | `/file-import/{jobId}/confirm` | `FileImportController@confirm` | —                         | 同上 + `DfDataSourceObject/Field`        | 同上 + 数据源三表                                     | 同上                     |


---

## 7. 节点类型与执行类（非 HTTP，物化/预览用）


| node_type（DB） | 前端 type      | 主要 Service                                            |
| ------------- | ------------ | ----------------------------------------------------- |
| `input`       | `input`      | `DataSourcePreviewReader`、`OutputPreviewShapeBuilder` |
| `join`        | `join`       | `JoinResultBuilder`                                   |
| `union`       | `union`      | `UnionResultBuilder`                                  |
| `aggregate`   | `aggregate`  | `AggregateResultBuilder`                              |
| `filter`      | `filter`     | `CleanNodeResultBuilder`、`CleanFormulaEvaluator`      |
| `row_filter`  | `row_filter` | `FilterNodeExecutor`                                  |
| `dedupe`      | `dedupe`     | `DedupeNodeExecutor`                                  |
| `field`       | `field`      | `CleanNodeResultBuilder`（同 `filter` 清洗引擎）      |
| `output`      | `output`     | `OutputPreviewShapeBuilder`（入口）、`ResultTableWriter`   |


---

## 8. Repository 层（补充）

以下接口**未强制**经 Repository，但存在对应封装，供扩展或历史代码使用：


| 接口契约                              | 实现                            | 主要表               |
| --------------------------------- | ----------------------------- | ----------------- |
| `DfFlowRepositoryInterface`       | `DfFlowRepository`            | `df_flows`        |
| `DfFlowNodeRepositoryInterface`   | `DfFlowNodeRepository`        | `df_flow_nodes`   |
| `DfDataSourceRepositoryInterface` | `DfDataSourceRepository`      | `df_data_sources` |
| …                                 | `app/Repositories/Eloquent/`* | 各 `df_*`          |


---

## 9. 响应格式约定

- 成功常见：`{ ok: true, message: string, data: ... }`  
- 校验失败：HTTP 422（Laravel Validation）  
- 列表分页：`meta.current_page` 等（`FlowController@index`）

具体字段以各 Controller 返回为准，本文不逐字段展开。
