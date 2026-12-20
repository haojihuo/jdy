# OpenAPI 纳管矩阵（双层契约）

> 本文用于跟踪 `services/README.md` 中的服务是否已纳入双层契约治理。

## 规则

- **Layer 1（服务内真源）**：`services/*-service/openapi/openapi.v1.json`
- **Layer 2（平台侧消费）**：`openapi/specs/gateway.v1.json`
- **聚合消费源**：`openapi/specs/gateway.v1.json`

状态定义：

- `done`：已存在并纳入 CI 校验
- `pending`：尚未补齐
- `n/a`：不适用

## 服务纳管矩阵

| Service | Layer 1: services/*/openapi/openapi.v1.json | 聚合到 gateway.v1.json | 负责人 | 备注 |
| --- | --- | --- | --- | --- |
| company-service | done (`services/company-service/openapi/openapi.v1.json` + `org.v1.json` + `menu-perm.v1.json`) | done | Company Owner | 系统应用 CRUD（含 **max_cube_systems 创建额度 409**）+ **栏目表单发布** + **CUBE 可见栏目树** + **内部组织** + **菜单权限** + **internal/plan-quota-limits** |
| users-service | done (`services/users-service/openapi/openapi.v1.json`) | done | Users Owner | 认证（含短信改密/强制改密）+ **服务间调用**（lookup/batch/search-mobile/provision/ensure） |
| orders-service | pending | pending | Orders Owner |  |
| metadata-service | pending | pending | Metadata Owner |  |
| forms-service | done (`services/forms-service/openapi/openapi.v1.json`) | done | Forms Owner | 表单设计器：定义保存/查询、实例提交/列表/详情/子表分页（gateway 路径，tag「表单设计器」，目录归入 x-tagGroups「系统应用」） |
| workflow-service | done (`services/workflow-service/openapi/openapi.v1.json`：设计器 `/approval-flows/*` + 执行 `/approval-runtime/*`) | done（`node scripts/openapi-patch-workflow.js`；全量聚合暂因其它服务组件冲突不可用） | Workflow Owner | 对外：设计器 7 条 + 待办/待办计数/我发起/抄送/已处理/动作/撤回/详情/启流。forms-service 直调的 readiness / instance-state / sync-form-data / resubmit 不进 gateway |
| rules-service | done (`services/rules-service/openapi/openapi.v1.json`) | pending | Rules Owner | 套餐配置 CRUD + 规则批量评估；全局聚合受现有其他服务契约冲突阻塞 |
| oss-service | done (`services/oss-service/openapi/openapi.v1.json`) | done | OSS Owner | OSS文件管理（上传/详情/临时链/回收站/缩略图占位） |
| datafactory-service | done（额度相关：`flows/quota`、`flows/save`、`flows/{id}/copy`；gateway 路径 `/api/v1/data-factory/*`） | done | DataFactory Owner | 模块权益 `data_factory_cards` 预检与强制校验；其余 DF 接口可后续补全 |
| edition-service | pending | pending | Edition Owner | 版本/发行版列表与注册 |
| orchestration-service | pending | pending | Orchestration Owner | 编排服务也需提供契约 |

## 补齐顺序建议

1. company-service（CRUD 结构清晰）
2. orders-service（CRUD + 结构字段较多）
3. oss-service（文件上传与访问；与网关 `/api/v1/oss/*` 对齐）
4. metadata/forms/rules（基础能力域；workflow-service 审批流/执行已补 Layer 1）
5. orchestration-service（跨服务编排）

## 验证要求

- 每新增一个服务 spec：
  - `node scripts/openapi-aggregate.js --write`
  - `node scripts/openapi-aggregate.js --check`
  - `npx openapi-typescript openapi/specs/gateway.v1.json --output openapi/specs/gateway.v1.d.ts`

