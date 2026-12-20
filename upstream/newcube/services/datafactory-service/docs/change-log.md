# datafactory-service 变更日志

> 本文件为项目记忆文档的一部分。  
> **完整时间线与详细记录**：见 [change-history/INDEX.md](./change-history/INDEX.md)。  
> **约定**：每次交付在**本文件顶部**追加摘要，并新增 `change-history/YYYY-MM-DD-需求名称.md`。

---

### 2026-10-13 — DF-025 Cron 同步失败用例的 Http::fake 隔离

- **范围**：datafactory-service（仅测试）
- **改动文件**：`tests/Feature/FlowScheduleCronSyncTest.php`
- **说明**：`setUp` 不再注册 `cron.stub/Api.addfactorymessage` 的 200 成功 stub；新增私有 `fakeCronAddFactoryMessage()`，由各用例自行注册。`Http::fake()` 只做 merge 且 first-match wins，原先 setUp 的 200 会抢先命中，使 `test_remote_failure_does_not_leave_enabled_local_row` 的 `500 + {ok:false, code:add_failed}` 永远到不了 `CronServerClient`，远端被伪造成成功，故未抛 `CronServerSyncException`。根因是测试夹具（TEST-BUG），`CronServerClient` / `FlowScheduleService` / 契约均未修改。
- **验证**：`php vendor/bin/phpunit tests/Feature/FlowScheduleCronSyncTest.php --testdox` → 7 passed / 18 assertions（修复前 1 failed / 17 assertions）
- **新增文件**：0；**删除文件**：0
- **风险**：后续在该测试新增用例时，必须自行调用 `fakeCronAddFactoryMessage()`，否则 cron 请求无 stub。

---

### 2026-09-11 — CUBE 主表/子表数据集 source_code 分开

- **范围**：datafactory-service + vueweb
- **改动文件**：`CubeDataSourceRegistrationService.php`、`CubeDataSourceHttpTest.php`、`CubeDatasetDialog.vue`
- **说明**：同一栏目主表与不同子表登记为不同数据源。仅主表 `cube_{systemId}_{columnId}`；带一张子表 `cube_{systemId}_{columnId}_{subformId}`（超 64 字符时截断并附 md5）。同栏目+同子表仍 upsert。向导默认名称在选用子表时加「/ 子表名」。
- **验证**：`php artisan test --filter=CubeDataSourceHttpTest`
- **风险**：旧数据若已把子表字段写在 `cube_{sys}_{col}` 下，再次勾选子表会新增一行，不会改写旧编码。

---

### 2026-09-10 — CUBE 栏目接入支持子表（简道云方式）

- **范围**：datafactory-service + vueweb + forms-service
- **改动文件**：`CubeFieldTypeMapper.php`、`CubeDataSourceAdapter.php`、`CubeGatewayClient.php`、`CubeDataSourceRegistrationService.php`、`CubeDataSourceController.php`、`DataSourcePreviewReader.php`、`DataSourceController.php`、`FormInstanceService.php`、`FormInstancesController.php`、`CubeDatasetDialog.vue`、`api/cube.ts`、`inputSourceFields.ts` 及对应测试
- **说明**：CUBE `fieldSchema` 子表子字段不再丢弃；接入向导主表与子表并排，子表用下拉单选（可「不使用子表」）。勾选子表列后预览与物化按明细行展开、主表字段向下填充。同一数据集禁止勾选两张及以上子表。forms 实例列表可选 `include_subform_values=1` 批量返回子表行。
- **验证**：`php artisan test --filter=CubeFieldTypeMapperTest`；`php artisan test --filter=CubeDataSourceHttpTest`
- **风险**：旧数据集需重新「从栏目接入」才会带 `preview_layout`。上线需同时发布 forms-service 与 datafactory-service。

---

### 2026-06-01 — mysql 扁平原表输入预览字段名

- **范围**：前端 + 后端
- **改动文件**：`frontend/src/utils/inputSourceFields.ts`、`frontend/src/views/FlowDesignerPage.vue`、`app/Services/Flow/DataSourcePreviewReader.php`、`app/Http/Controllers/DataSourceController.php`
- **说明**：有子表 `preview_layout` 仍走 layout 推断；`source_type=mysql` 且无主子表结构时，检查器与 preview layout 以 `/fields`（`df_data_source_fields.field_name`）为准，不再用首行样例覆盖表头。修复「费用报销单2」类库表字段显示成 FYBX/差旅费用等数据内容。

---

- **范围**：前端
- **改动文件**：`frontend/src/views/FlowDesignerPage.vue`
- **说明**：左侧 palette 点击改为切换「放置模式」（高亮表示待放置类型，再次点击取消）；在画布空白处单击放置节点；无放置模式时单击空白取消选中。拖拽放置仍可用。修复「选中节点导致左侧高亮 + 误触重复添加」问题。

---

```markdown
### YYYY-MM-DD — 简短标题

- **范围**：前端 / 后端 / 库表 / 文档
- **改动文件**：（列表）
- **说明**：（用户可感知的行为变化）
- **验证**：（命令或手工步骤）
- **风险**：（兼容性、回滚）
- **详细记录**：`docs/change-history/YYYY-MM-DD-xxx.md`
```

---

## 近期变更（新 → 旧）

### 2026-06-01 — 列设置串联恢复上游公式列继承

- **范围**：前端
- **改动文件**：`frontend/src/views/FlowDesignerPage.vue`
- **说明**：`getCleanDirectUpstreamShape` 取直接父节点完整输出；字段列表与预览基于 `buildSelectedFieldsFromUpstreamOutput` / `mergeSelectedFieldsFromUpstream`；公式变量池同步上游公式列；保留单次 `buildCleanPreviewShape`（避免双重清洗空白）。
- **验证**：列设置 A 加公式 → 列设置 B 字段列表含 A 的公式列；A 预览仍有数据；输入节点勾选/子表展示不受影响。
- **风险**：上游列名重复时下游合并可能多行同名列（与历史 columnSettingOutput 行为一致）。

### 2026-06-01 — 输入节点子表字段分组展示恢复

- **范围**：前端
- **改动文件**：`frontend/src/views/FlowDesignerPage.vue`
- **说明**：输入源含子表时，左侧按「主表字段 / 子表字段」分组展示；字段列表与预览均基于 `fields + preview + preview_layout` 合并（`buildInputFieldsForInspector` / `buildInputSourcePreviewDisplay`）。保留勾选回显（`hydrateInputSelectedFieldCodes`）与下游 shape 继承（`buildInputSourcePreviewDisplay` + `pruneDownstreamAfterInputFieldChange`）。
- **验证**：含子表 Excel 输入源 → 左侧出现子表字段分组；取消部分勾选 → 切节点再回来勾选不变；下游筛选/关联列随输入节点可见列变化；勾选/取消子表字段时预览行数在主表/子表模式间切换。
- **风险**：回归期间以 `/fields` 元数据保存的 `select_field_codes` 若与子表 preview 列键不一致，恢复后需重新勾选并保存一次。

### 2026-06-01 — 输入节点字段可见性向下游继承

- **范围**：前端
- **改动文件**：`frontend/src/utils/inputNodeOutputFields.ts`（新增）、`frontend/src/views/FlowDesignerPage.vue`
- **说明**：`buildUpstreamPreviewShape` 对输入节点按 `select_field_codes` 裁剪预览列/行；下游筛选/列设置/关联/去重等统一继承上游输出字段；输入节点取消勾选时递归裁剪下游配置引用。
- **验证**：输入节点隐藏 data_id/提交人/提交时间/更新时间 → 筛选/列设置/关联节点字段列表与预览均为可见列；重新勾选后下游恢复；保存后刷新一致。
- **风险**：字段元数据未加载前可能短暂显示全列，预拉 preview 时会同步拉 fields。

### 2026-06-01 — 输入节点字段勾选切换节点后回显

- **范围**：前端
- **改动文件**：`frontend/src/views/FlowDesignerPage.vue`
- **说明**：重新选中输入节点时从 `config.select_field_codes` 回显勾选，不再在拉取字段列表时默认全选并覆盖配置。
- **验证**：取消部分字段勾选 → 切换其他节点 → 再点回输入节点，勾选与预览列保持一致；保存后刷新仍一致。
- **风险**：无；与关联/输出节点可见列回显逻辑对齐。

### 2026-06-01 — 数据工厂操作审计写入点接入

- **范围**：后端
- **改动文件**：`app/Services/Audit/DataFactoryAuditLogger.php`（新增）、`FlowDeleteService.php`、`FlowPublishService.php`、`FlowCopyService.php`、`FlowScheduleService.php`、`FileImportSourceDeleteService.php`、`FlowController.php`、`FlowScheduleController.php`、`FileImportController.php`、`tests/Feature/DataFactoryAuditLogTest.php`
- **说明**：除既有 `flow.delete` 外，发布/复制/调度保存/删除文件数据源/确认导入成功时写入 `df_data_factory_audit_logs`。
- **验证**：`php artisan test --filter=DataFactoryAuditLogTest`；`php artisan test --filter=FlowDeleteTest`
- **风险**：审计与业务同事务；失败会回滚业务（与删除流一致）。

### 2026-05-19 — 合并节点预览列与配置一致

- **范围**：前端 + 后端
- **改动文件**：`frontend/src/utils/unionNodeConfig.ts`、`frontend/src/views/FlowDesignerPage.vue`、`app/Services/Flow/UnionUpstreamSchemaSync.php`、`tests/Unit/UnionUpstreamSchemaSyncTest.php`
- **说明**：数据预览按「合并结果」配置的列名与映射堆叠，不再用上游列并集覆盖；已保存 `result_fields` 时后端预览同样尊重配置顺序。
- **验证**：配置 账户编码/业务单据 等别名列 → 预览表头与配置一致；`phpunit UnionUpstreamSchemaSyncTest`；`npm run build`。
- **风险**：无 `result_fields` 时仍走自动列并集对齐（首次连线）。

### 2026-05-19 — 合并节点拖拽排序与字段提示

- **范围**：前端
- **改动文件**：`frontend/src/utils/unionNodeConfig.ts`、`frontend/src/views/FlowDesignerPage.vue`
- **说明**：`result_fields` 扩展 `source_column`/`field_type`；合并结果列支持 ⋮⋮ 拖拽排序；悬停显示原始列名与类型；类型优先取自列设置。
- **验证**：`npm run build`；列设置改名后合并预览与拖序；悬停查看原始名称。
- **风险**：拖拽与点击改名需点 ⋮⋮ 区域，避免误触。
- **详细记录**：[change-history/2026-05-19-合并节点拖拽与字段提示.md](./change-history/2026-05-19-合并节点拖拽与字段提示.md)

### 2026-05-19 — 合并节点字段名与列设置同步

- **范围**：前端 + 后端 + 文档
- **改动文件**：`frontend/src/utils/unionNodeConfig.ts`、`frontend/src/views/FlowDesignerPage.vue`、`app/Services/Flow/UnionUpstreamSchemaSync.php`、`app/Services/Flow/OutputPreviewShapeBuilder.php`、`tests/Unit/UnionUpstreamSchemaSyncTest.php`
- **说明**：合并节点输出列名与分支映射自动跟随上游列设置（`field`/`filter`）重命名后的预览列；旧配置中的原始列名经别名表迁移；输出/下游预览路径同步解析。
- **验证**：`npm run build`；`php vendor/bin/phpunit tests/Unit/UnionUpstreamSchemaSyncTest.php`；列设置改名后打开合并节点查看映射与预览。
- **风险**：用户在合并节点手动改的与上游不一致的输出列名，会在上游列变更后被自动覆盖为上游列名（符合「与上游一致」需求）。
- **详细记录**：[change-history/2026-05-19-合并节点字段名同步.md](./change-history/2026-05-19-合并节点字段名同步.md)

### 2026-05-19 — 合并节点（union）增强

- **范围**：前端 + 后端 + 文档
- **改动文件**：`frontend/src/utils/unionNodeConfig.ts`、`frontend/src/views/FlowDesignerPage.vue`、`app/Services/Flow/UnionResultBuilder.php`、`app/Services/Flow/OutputPreviewShapeBuilder.php`、`tests/Unit/UnionResultBuilderPostProcessTest.php`
- **说明**：合并节点支持输出列 ↑↓ 排序；字段取值修复（列名/行键不一致）；可配置空值填充（NULL/空字符串）与可选输出去重；预览与后端栈构建语义一致。
- **验证**：`npm run build`；`php vendor/bin/phpunit tests/Unit/UnionResultBuilderPostProcessTest.php tests/Unit/UnionResultBuilderStdClassRowsTest.php`；画布合并 ≥2 上游 → 映射/别名/预览/去重。
- **风险**：去重目前作用于预览栈与物化预览路径；SQL `UNION ALL` 生成未自动追加 `DISTINCT`（与去重节点一致，需下游节点或发布策略另行处理）。
- **详细记录**：[change-history/2026-05-19-合并节点增强.md](./change-history/2026-05-19-合并节点增强.md)

### 2026-05-19 — 列设置节点（field）

- **范围**：前端 + 后端 + 文档
- **改动文件**：`frontend/src/types/flow.ts`、`frontend/src/components/designer/config/CleanNodeConfigForm.vue`、`frontend/src/components/designer/formula/CleanFormulaFieldDialog.vue`、`frontend/src/utils/cleanDerivedColumns.ts`、`frontend/src/views/FlowDesignerPage.vue`、`app/Services/Flow/CleanDerivedColumnApplier.php`、`app/Services/Flow/CleanNodeResultBuilder.php`、`app/Services/Flow/CleanNodeConfigNormalizer.php`、`app/Services/Flow/OutputPreviewShapeBuilder.php`、`app/Services/Flow/FlowCanvasSaveService.php`、`app/Services/Flow/FlowGraphPublishValidator.php`、`tests/Unit/CleanDerivedColumnApplierTest.php`
- **说明**：调色板新增「列设置」节点（`field`）；支持字段勾选/重命名/类型/↑↓ 排序；计算字段支持公式、排名、累加汇总；未连上游提示「请连接上游节点」；数据预览分页（100 条/页）。复用清洗引擎，列设置不展示行筛选入口。
- **验证**：`npm run build`；`php vendor/bin/phpunit tests/Unit/CleanDerivedColumnApplierTest.php`；画布拖入列设置 → 连上游 → 配置字段与预览。
- **风险**：配置仍写入 `df_node_filter_config`（与 `filter` 清洗共用）；排名为升序并列同名次；累加按预览行序全表累加。
- **详细记录**：[change-history/2026-05-19-列设置节点.md](./change-history/2026-05-19-列设置节点.md)

### 2026-05-19 — 去重节点（dedupe）

- **范围**：前端 + 后端 + 文档
- **改动文件**：`frontend/src/types/flow.ts`、`frontend/src/utils/dedupePreview.ts`、`frontend/src/components/data-factory/dedupe/DedupeConfigPanel.vue`、`frontend/src/views/FlowDesignerPage.vue`、`app/Services/DataFactory/Executors/DedupeNodeExecutor.php`、`app/Services/Flow/OutputPreviewShapeBuilder.php`、`app/Services/Flow/FlowGraphPublishValidator.php`、`app/Services/Flow/FlowCanvasSaveService.php`、`tests/Unit/DedupeNodeExecutorTest.php`
- **说明**：调色板新增「去重」节点；单上游入线；按所选字段组合键保留首行；未连线提示「请将 1 个节点连接至本节点」；配置 `dedupe_fields`，数据预览实时展示去重结果。
- **验证**：`npm run build`；`php vendor/bin/phpunit tests/Unit/DedupeNodeExecutorTest.php`；按「姓名」去重示例与保存后刷新一致。
- **风险**：物化 SQL 使用 `ROW_NUMBER()`，需 MySQL 8+；未选去重字段时预览透传上游、发布校验要求至少 1 个字段。
- **详细记录**：[change-history/2026-05-19-去重节点.md](./change-history/2026-05-19-去重节点.md)

### 2026-05-19 — 从数据库引入远程数据源

- **范围**：前端 + 后端 + 库表 + 文档
- **改动文件**：`database/migrations/*_df_external_connections*`、`app/Services/Database/*`、`app/Http/Controllers/ExternalConnectionController.php`、`app/Http/Controllers/DatabaseDatasetController.php`、`frontend/src/api/connections.ts`、`frontend/src/components/data-factory/dataset/*`、`frontend/src/components/SourceSelectModal.vue`
- **说明**：「从数据库」引入：MySQL 连接管理、远程表/字段元数据、勾选字段创建 `mysql` 数据集并注册 `df_data_sources`；输入节点可选该数据源；支持中文库表列名白名单与 `quoteIdentifier`。
- **验证**：`php artisan migrate`；创建连接 → 选表选字段 → 创建数据集 → 数据流输入节点预览。
- **风险**：远程连接密码加密存储；依赖 `information_schema` 与连接可用性；`app_id` / `X-Company-Id` 隔离须联调确认。
- **详细记录**：[change-history/2026-05-19-从数据库引入数据源.md](./change-history/2026-05-19-从数据库引入数据源.md)

### 2026-05-18 — 清理 Vite 脚手架 HelloWorld

- **范围**：前端
- **改动文件**：删除 `HelloWorld.vue`、`assets/vite.svg`、`assets/vue.svg`、`public/icons.svg`
- **说明**：Vite 模板组件未接入路由，与业务无关。
- **验证**：`npm run build`
- **详细记录**：[change-history/2026-05-18-清理Vite脚手架HelloWorld.md](./change-history/2026-05-18-清理Vite脚手架HelloWorld.md)

### 2026-05-18 — 移除遗留 connections 页面与文档引用

- **范围**：前端 + 后端路由提示 + 文档
- **改动文件**：删除 `frontend/src/views/DataFactoryHome.vue`；修改 `routes/web.php`；更新 `docs/api-file-map.md`、`project-map.md`、`page-file-map.md`
- **说明**：`/api/v1/data-factory/connections` 从未实现且未被路由使用，删除死代码。
- **验证**：`npm run build`；确认无代码引用 `DataFactoryHome` / `connections`。
- **风险**：无
- **详细记录**：[change-history/2026-05-18-移除遗留connections页面.md](./change-history/2026-05-18-移除遗留connections页面.md)

### 2026-05-18 — 项目记忆全量审计与历史补全

- **范围**：文档
- **说明**：扫描代码 + Git（21 commits）+ Cursor 对话，补全 `change-history/*` 与 INDEX；刷新 map 文档审计元数据。
- **验证**：对照 `git log -- services/datafactory-service` 与 INDEX。
- **详细记录**：[change-history/2026-05-18-项目记忆文档审计.md](./change-history/2026-05-18-项目记忆文档审计.md)

### 2026-05-18 — 新增 Cursor 项目记忆规则

- **范围**：文档 / 工具
- **改动文件**：`.cursor/rules/project-memory.mdc`、`docs/change-history/README.md`
- **详细记录**：[change-history/2026-05-18-项目记忆规则.md](./change-history/2026-05-18-项目记忆规则.md)

### 2026-05-18 — 公式引擎与编辑器（Cursor）

- **范围**：前端 + 后端 + 测试
- **说明**：YEAR 差值算术、函数列表 UX、光标插入、数据类型三档中文。
- **详细记录**：[change-history/2026-05-18-公式引擎与编辑器.md](./change-history/2026-05-18-公式引擎与编辑器.md)

### 2026-05-18 — 初始化项目记忆 map（Cursor）

- **范围**：文档
- **改动文件**：`docs/project-map.md`、`business-modules.md`、`page-file-map.md`、`api-file-map.md`
- **说明**：首版目录/模块/页面/接口映射。

---

## Git 历史摘要（旧 → 新）

| 日期 | Commit（首字） | 主题 | 详细记录 |
|------|----------------|------|----------|
| 2026-04-23 | `68f627e3`…`d288bf8a` | 微服务 + frontend | [2026-04-23-微服务与前端脚手架.md](./change-history/2026-04-23-微服务与前端脚手架.md) |
| 2026-04-24 | `97134ee4` | df_* 表与 Flow 页面 | [2026-04-24-数据流Schema与画布骨架.md](./change-history/2026-04-24-数据流Schema与画布骨架.md) |
| 2026-04-28 | `113ffeac` | 文件导入 | [2026-04-28-文件导入CSV.md](./change-history/2026-04-28-文件导入CSV.md) |
| 2026-04-29 | `d865c03d` | 数据工厂 | **待确认**（无独立长文） |
| 2026-05-09 | `5a8a96a9`…`f60d38a0` | 关联 + 聚合 | [2026-05-09-关联与聚合节点.md](./change-history/2026-05-09-关联与聚合节点.md) |
| 2026-05-11 | `67e5093f` | 清洗节点 | [2026-05-11-清洗节点业务.md](./change-history/2026-05-11-清洗节点业务.md) |
| 2026-05-12 | `be8b2b7a` | 清洗完善 | [2026-05-12-清洗节点完善.md](./change-history/2026-05-12-清洗节点完善.md) |
| 2026-05-13 | `cab3ce68`…`730ad499` | 调度/日志/异步更新 | [2026-05-13-调度日志与异步更新.md](./change-history/2026-05-13-调度日志与异步更新.md) |
| 2026-05-14 | `c017e98c` | row_filter 筛选节点 | [2026-05-14-行筛选节点.md](./change-history/2026-05-14-行筛选节点.md) |
| 2026-05-15 | `73bb2fce`…`bbc84ab4` | 筛选/清洗联调 | [2026-05-15-筛选与清洗节点联调.md](./change-history/2026-05-15-筛选与清洗节点联调.md) |

---

## Cursor 对话溯源（摘要）

| 会话 | 主题 |
|------|------|
| `e135ab92-…` | 方案设计、创建微服务、前后端目录、路由前缀、X-Company-Id |
| 当前及续聊（2026-05-18） | 公式修复、编辑器、文档体系、本审计 |
| `e135ab92-…`（续，2026-05-19） | 从数据库引入数据源、去重节点（dedupe）、列设置节点（field） |

---

<!-- 新摘要记录请插入「近期变更」第一节上方 -->
