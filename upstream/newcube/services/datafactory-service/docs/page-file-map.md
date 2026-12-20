# 页面与文件对应关系

> SPA 挂载：`App.vue` → `<router-view>`。  
> 生产 `base`：`/data-factory/`（`vite.config.ts`）。  
> 开发 `base`：`/`。  
> **最后审计**：2026-05-18 · [变更索引](./change-history/INDEX.md)

---

## 路由一览

| 路由 name | path | 查询参数（常用） | 页面组件 |
|---|---|---|---|
| `flow-list` | `/` | `app_id` | `views/FlowListPage.vue` |
| `flow-designer` | `/designer` | `app_id`、`flowId` | `views/FlowDesignerPage.vue` |

## 1. 数据流列表页

| 项 | 内容 |
|---|---|
| 页面名称 | 数据流列表 |
| 访问路径 | `/` 或 `/data-factory/`（生产） |
| 组件文件 | `frontend/src/views/FlowListPage.vue` |
| 主要依赖组件 | `FlowScheduleLogDrawer.vue`、`FlowScheduleForm.vue`、`FlowRunLogTable.vue`、`FlowRunLogDetailDialog.vue`、`FlowRunStatusTag.vue` |
| API 封装 | `api/flow.ts`（`DF_API_PREFIX`）、`api/http.ts` |
| 调用接口 | `GET {DF_API_PREFIX}/flows`；`POST .../copy`；`DELETE .../{id}`；`POST .../{id}/run`；`GET/POST .../schedule`；`GET .../run-logs` 等 |
| 影响功能 | 列表展示、进入设计器、复制/删除、手动更新数据、调度与日志抽屉 |

**app_id 解析**：`route.query.app_id` → 否则 `VITE_DF_APP_ID` → 默认 `1`。

---

## 2. 数据流设计器（编排画布）

| 项 | 内容 |
|---|---|
| 页面名称 | 数据流编排 / 设计器 |
| 访问路径 | `/designer?app_id=&flowId=` |
| 组件文件 | `frontend/src/views/FlowDesignerPage.vue`（单体大页，含画布、检视器、预览表） |
| 状态管理 | `stores/flowDesigner.ts` |
| 类型定义 | `types/flow.ts`、`types/cleanNode.ts`、`types/flowAggregate.ts`、`types/fieldSchema.ts` |

### 2.1 按节点类型依赖的配置组件

| 节点 type | 配置 UI | 文件路径 |
|---|---|---|
| `input` | 输入源、字段 | 内嵌于 `FlowDesignerPage` + `SourceSelectModal.vue`、`FileImportDrawer.vue` |
| `join` | 关联配置 | `components/data-factory/join/*` |
| `union` | 合并配置 | 内嵌于 `FlowDesignerPage` + `utils/unionNodeConfig.ts` |
| `aggregate` | 分组聚合 | `components/designer/config/AggregateConfigForm.vue` |
| `filter` | 清洗 | `components/designer/config/CleanNodeConfigForm.vue` 及子组件 |
| `row_filter` | 筛选 | `components/data-factory/filter/FilterConfigPanel.vue` |
| `dedupe` | 去重 | `components/data-factory/dedupe/DedupeConfigPanel.vue` |
| `field` | 列设置 | `components/designer/config/CleanNodeConfigForm.vue`（`variant=field`） |
| `output` | 输出 | 内嵌于 `FlowDesignerPage` |

### 2.2 清洗 / 公式子模块

| 功能 | 组件 |
|---|---|
| 公式字段弹窗 | `components/designer/formula/CleanFormulaFieldDialog.vue` |
| 公式编辑区 | `FormulaEditor.vue` |
| 变量列表 | `VariablePanel.vue` |
| 函数列表 | `FunctionTree.vue` |
| 函数说明 | `FunctionDoc.vue` |
| 函数目录数据 | `constants/formulaFunctionCatalog.ts` |
| 前端预览求值 | `utils/cleanNodePreview.ts` |

### 2.3 设计器调用的主要接口

| 场景 | 方法 | 路径（直连本服务时） |
|---|---|---|
| 加载画布 | GET | `/api/v1/flows/{flowId}?app_id=` |
| 保存画布 | POST | `/api/v1/flows/save` |
| 发布 | POST | `/api/v1/flows/{flowId}/publish` |
| 改标题 | PATCH | `/api/v1/flows/title` |
| 数据源列表 | GET | `/api/v1/data-sources` |
| 字段/预览 | GET | `/api/v1/data-sources/{code}/fields`、`/preview` |
| 文件导入 | POST | `/api/v1/file-import/*` |

**预览说明**：表格预览大量在**前端**用 `cleanNodePreview.ts`、`aggregatePreview.ts`、`rowFilterPreview.ts` 等计算；与后端物化共用 `OutputPreviewShapeBuilder` 算法意图对齐，但不一定逐步一致（以测试/联调为准）。

### 2.4 影响的功能

- 节点增删改、连线规则校验  
- 各节点配置持久化（save）  
- 发布前校验（`FlowGraphPublishValidator` 对应错误展示）  
- 输出预览列与样例行  
- 公式字段创建/编辑  

---

## 3. 弹窗 / 抽屉（非独立路由）

| UI | 文件 | 触发位置 |
|---|---|---|
| 选择数据源 | `SourceSelectModal.vue` | 设计器输入节点 |
| 文件导入 | `FileImportDrawer.vue` | 设计器 / 源类型菜单 |
| 源类型菜单 | `SourceTypeMenu.vue` | 设计器 |
| 清洗筛选弹窗 | `FilterDialog.vue` | `CleanNodeConfigForm` |
| 公式字段弹窗 | `CleanFormulaFieldDialog.vue` | `CleanNodeConfigForm` |
| 调度+日志抽屉 | `FlowScheduleLogDrawer.vue` | `FlowListPage` |

---

## 4. 公共与工具

| 文件 | 作用 |
|---|---|
| `api/http.ts` | Axios 实例、`X-Company-Id` |
| `utils/nodeDefaultNames.ts` | 节点默认中文名 |
| `utils/flowRunStatusDisplay.ts` | 运行状态展示文案 |
| `utils/formatRunDateTime.ts` | 时间格式化 |
| `components/common/FieldTypeBadge.vue` | 字段类型角标 |

---

## 5. 页面 → 后端模块映射（简表）

| 页面 | 后端核心 Service |
|---|---|
| FlowListPage | `FlowController`、`FlowRunnerService`、`FlowScheduleService`、`FlowRunLogService` |
| FlowDesignerPage | `FlowCanvasSave/Load`、`DataSourceController`、`FileImportController`、`OutputPreviewShapeBuilder`（物化链） |
