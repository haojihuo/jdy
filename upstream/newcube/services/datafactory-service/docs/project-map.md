# datafactory-service 项目地图

> 基于仓库当前代码扫描生成（`services/datafactory-service`）。  
> **最后审计**：2026-05-18（全量回溯：Git 21 commits + Cursor 对话 + 代码结构）。  
> **历史变更**：[change-history/INDEX.md](./change-history/INDEX.md) · [change-log.md](./change-log.md)  
> 说明：本文描述本微服务边界；经 `backend` 网关访问时路径前缀可能为 `/api/v1/data-factory/*`（见文末「待确认」）。

### 演进里程碑（Git）

| 阶段 | 日期 | 能力 |
|------|------|------|
| 脚手架 | 2026-04-23 | Laravel 微服务 + 独立 `frontend/` |
| 领域模型 | 2026-04-24 | `df_*` 表、Flow 列表/设计器 |
| 导入 | 2026-04-28 | 文件导入数据源 |
| 加工 | 2026-05-09 | join、aggregate |
| 清洗 | 2026-05-11～12 | filter 节点 + 公式 |
| 运维 | 2026-05-13 | 调度、运行日志、异步物化 |
| 筛选 | 2026-05-14～15 | row_filter、清洗/筛选 UX |
| 体验/文档 | 2026-05-18 | 公式引擎修复、项目记忆文档（部分待 commit） |

---

## 1. 服务定位

| 项 | 说明 |
|---|---|
| 技术栈 | Laravel（PHP）+ 同仓 Vue 3 SPA（`frontend/`） |
| 职责 | 数据工厂元数据、画布编排、预览/物化、调度与运行日志 |
| 默认 API 前缀 | `/api/v1`（`routes/api.php`） |
| 健康检查 | `GET /up`（Laravel 内置）、`GET /health`（`HealthController`） |
| 多租户/企业 | 业务 API 组中间件 `ensure.default.company.id.header`，请求头 `X-Company-Id` |

---

## 2. 顶层目录结构

```text
datafactory-service/
├── app/                    # Laravel 应用代码
├── bootstrap/              # 应用启动、路由注册、调度（data-factory:run-schedules）
├── config/                 # Laravel 配置
├── database/
│   ├── migrations/         # df_* 表结构迁移
│   └── seeders/            # 种子（若有）
├── docs/                   # 项目文档（含本记忆文档）
├── frontend/               # Vue 3 + Vite 独立前端工程
├── public/
│   └── data-factory/       # 前端生产构建产物（vite outDir）
├── routes/
│   ├── api.php             # 业务 API 路由（核心）
│   └── web.php             # Web 路由（若有静态页）
├── storage/                # 日志、上传文件（file-import 等）
├── tests/                  # PHPUnit 单元测试
├── vendor/                 # Composer 依赖
├── .env.example            # 环境变量模板
├── composer.json
├── phpunit.xml
└── README.md               # 服务说明与本地运行
```

---

## 3. 后端目录（`app/`）

### 3.1 `app/Http/Controllers/`

| 文件 | 作用 |
|---|---|
| `FlowController.php` | 数据流列表、详情、保存画布、改标题、复制、删除、发布 |
| `DataSourceController.php` | 数据源列表、测试、字段元数据、预览样例行 |
| `FileImportController.php` | Excel/CSV 上传 → 解析 → 确认并注册为 `file` 类型数据源 |
| `FlowRunLogController.php` | 运行日志列表/详情、手动执行、重跑 |
| `FlowScheduleController.php` | 调度规则读取与保存 |
| `HealthController.php` | 健康检查 JSON |
| `TenantSelfCrudProbeController.php` | 租户联调探针（与其它原子服务模式一致） |

### 3.2 `app/Http/Middleware/`

| 文件 | 作用 |
|---|---|
| `EnsureDefaultCompanyIdHeader.php` | 校验/注入 `X-Company-Id`，用于公司维度隔离 |

### 3.3 `app/Models/`

Eloquent 模型，表名前缀 `df_`。核心：`DfFlow`、`DfFlowNode`、`DfFlowEdge`、`DfDataSource*`、`DfNode*Config`、`DfFlowRun`、`DfFlowRunLog`、`DfResultTable*`、`DfFileImport*`、`DfFlowSchedule`、`DfDataFactoryAuditLog`。

### 3.4 `app/Services/Flow/`

编排、预览、物化、节点算法（与画布节点类型对应）：

| 文件 | 作用 |
|---|---|
| `FlowCanvasSaveService.php` | 画布保存：节点/边/各节点配置表写入 |
| `FlowCanvasLoadService.php` | 画布加载回显 |
| `FlowGraphPublishValidator.php` | 发布前图校验 |
| `FlowPublishService.php` | 发布流程 |
| `FlowCopyService.php` / `FlowDeleteService.php` | 复制、删除（含物理表 DROP 选项） |
| `OutputPreviewShapeBuilder.php` | 从输出节点向上游递归生成预览列/行 |
| `FlowOutputMaterializeService.php` | 物化：预览形状 → 物理结果表 |
| `ResultTableWriter.php` | 批量写入 MySQL 结果表 |
| `OutputResultTableProvisioner.php` | 结果表 DDL/注册 |
| `DataSourcePreviewReader.php` | 读输入源样例数据 |
| `JoinResultBuilder.php` | 关联节点内存/SQL 构建 |
| `UnionResultBuilder.php` / `UnionNodeConfigNormalizer.php` / `UnionNodeExecutor.php` | 合并节点 |
| `AggregateResultBuilder.php` / `AggregateNodeConfigNormalizer.php` / `AggregateNodeExecutor.php` | 分组聚合 |
| `CleanNodeResultBuilder.php` / `CleanNodeConfigNormalizer.php` | 清洗节点（`node_type=filter`） |
| `CleanFormulaEvaluator.php` | 清洗公式求值 |
| `CleanFilterEvaluator.php` / `CleanFilterTree.php` / `FilterSqlBuilder.php` | 清洗/筛选条件 |
| `CleanTypeCaster.php` | 字段类型 cast |
| `OutputEffectiveColumnsResolver.php` / `OutputPhysicalColumnNaming.php` | 输出列解析与物理列命名 |

### 3.5 `app/Services/DataFactory/`

| 文件 | 作用 |
|---|---|
| `FlowRunnerService.php` | 创建运行记录、队列物化、同步执行 |
| `FlowRunLogService.php` | 运行日志查询封装 |
| `FlowScheduleService.php` | 调度 CRUD、`next_run_at` 计算 |
| `Executors/FilterNodeExecutor.php` | **筛选**节点（`row_filter`）行过滤 |

### 3.6 `app/Jobs/`

| 文件 | 作用 |
|---|---|
| `ExecuteFlowMaterializeJob.php` | 异步物化队列任务 |

### 3.7 `app/Console/Commands/`

| 文件 | 作用 |
|---|---|
| `DataFactoryRunSchedulesCommand.php` | 定时扫描 `df_flow_schedules` 触发物化 |

### 3.8 `app/Repositories/`

`Contracts/` + `Eloquent/` 对 `df_*` 表的仓储封装。  
**待确认**：部分 Controller 仍直接使用 `Model::query()`，Repository 是否已全部接入需按调用点核对。

### 3.9 `app/Support/`

| 文件 | 作用 |
|---|---|
| `DataFactoryCompany.php` | 从请求解析 `company_id` 等 |

---

## 4. 前端目录（`frontend/`）

```text
frontend/
├── src/
│   ├── api/              # http.ts、flow.ts（部分 API 封装）
│   ├── components/
│   │   ├── designer/     # 画布配置表单、公式编辑器
│   │   ├── data-factory/ # 调度、运行日志、筛选/关联 UI
│   │   ├── FileImportDrawer.vue
│   │   ├── SourceSelectModal.vue
│   │   └── SourceTypeMenu.vue
│   ├── constants/        # formulaFunctionCatalog.ts
│   ├── router/index.ts   # 路由：列表、设计器
│   ├── stores/           # flowDesigner.ts（Pinia）
│   ├── types/            # flow.ts、cleanNode.ts、fieldSchema.ts
│   ├── utils/            # 各节点预览算法（与后端对齐）
│   ├── views/            # FlowListPage、FlowDesignerPage
│   ├── App.vue
│   └── main.ts
├── vite.config.ts        # base=/data-factory/，代理 /api → 9110
└── package.json
```

**构建产物**：`public/data-factory/`（生产访问路径 `/data-factory/`）。

---

## 5. 数据库与配置

| 路径 | 作用 |
|---|---|
| `database/migrations/2026_04_21_000001_create_df_full_schema_tables.php` | 核心 `df_*` 表 |
| `database/migrations/2026_04_28_*` | 文件导入任务/列 |
| `database/migrations/2026_05_06_*` | 发布字段、`node_name` 补丁 |
| `database/migrations/2026_05_07_*` | 审计日志 |
| `database/migrations/2026_05_14_*` | 调度表、运行表扩展列 |
| `config/database.php` | MySQL 连接 |
| `.env.example` | `DB_*`、`NACOS_*`、`SERVICE_CAPABILITY` |

**物理结果表**：由输出节点 `target_table_name` 动态创建，**不在** migrations 中枚举（见 `docs/RESULT_TABLE_LEGACY.md`）。

---

## 6. 路由与入口

| 入口 | 说明 |
|---|---|
| `routes/api.php` | 全部业务 REST API |
| `bootstrap/app.php` | 注册 API、调度 `data-factory:run-schedules` |
| `frontend/src/router/index.ts` | SPA 路由 |

---

## 7. 测试

| 路径 | 说明 |
|---|---|
| `tests/Unit/CleanNodeResultBuilderTest.php` | 清洗节点公式/筛选 |
| `tests/Unit/FilterNodeExecutorTest.php` | 筛选节点执行器 |

---

## 8. 与平台其它服务关系（待确认）

| 项 | 说明 |
|---|---|
| `backend` 网关 | README 提及 `DataFactoryEngineController` 透传 `/api/v1/data-factory/*` → `ATOMIC_DATAFACTORY_URL` |
---

## 9. 已有文档索引

| 文件 | 内容 |
|---|---|
| `docs/datafactory-naming-conventions.md` | 命名规范 |
| `docs/RESULT_TABLE_LEGACY.md` | 结果表遗留说明 |
| `README.md` | 本地运行、前后端分离说明 |
