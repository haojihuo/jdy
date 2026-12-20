# OpenAPI Specs（双层契约）

本项目采用**双层契约架构**：

- **Layer 1（服务内真源）**：`services/*-service/openapi/openapi.v1.json`
- **Layer 2（平台聚合消费源）**：`openapi/specs/gateway.v1.json`

`openapi/specs/` 承担聚合输入与输出管理；其中 `gateway.v1.json` 是前端/第三方的统一消费入口。

## 目录结构与命名约定

- 服务内真源（手工维护）：
  - `services/*-service/openapi/openapi.v1.json`
- 平台聚合产物（自动生成）：
  - `openapi/specs/gateway.v1.json`

## 责任边界（治理）

- 服务 owner 修改接口时，必须先更新服务内真源（Layer 1）：`services/*-service/openapi/openapi.v1.json`。
- 平台 owner 负责维护聚合脚本与 `gateway.v1.json` 产物稳定性。
- 前端仅消费 `gateway.v1.json`，不得直接消费单服务 spec 作为线上 SDK 输入。

## 规范要求（每个服务 spec）

- **文字说明**：禁止使用「同上」「见上文」等省略写法；Headers / Body 只写必要参数与简短说明，避免冗长提示（如重复强调 Content-Type 不要写在 Body 里）。
- **servers**：服务内 spec 可使用 `"/api"`；聚合后的 `gateway.v1.json` 使用 `"/"`，且 paths 统一为完整路径 `/api/v1/...`（Apifox 等工具直接展示，无需再拼前缀）。
- **paths**：对外路径写完整 `/api/v1/...`（推荐，与 oss-service 一致）；若服务内仍写 `/v1/...`，聚合脚本会自动补 `/api` 前缀。
- **响应结构**：遵循 `docs/api-standards.md` 的 envelope：`code` + `message` + `data` + 可选 `request_id`。
- **错误码**：遵循 `docs/error-codes.md`；OpenAPI 中在 `responses` 给出示例（example）。

## 聚合规则（gateway.v1.json）

由脚本自动生成：`scripts/openapi-aggregate.js`

- 输入：`services/*-service/openapi/openapi.v1.json`；company-service 额外合并同目录 `org.v1.json`（内部组织）；workflow-service 为审批流设计器与审批执行
- 全量聚合若因其它服务组件冲突失败：`node scripts/openapi-patch-workflow.js` 只把 workflow-service 合入现有 gateway 快照
- 输出：`openapi/specs/gateway.v1.json`
- 行为：
  - 合并 `paths`
  - 合并 `components`（自动给组件名加服务前缀，避免冲突）
  - 检测路径冲突（同一路径同一方法冲突将报错）
  - 当前阶段不做路径重写（网关与服务路径一致）；如未来不一致，再按 `docs/gateway-route-map.md` 启用规则化重写

## 常用命令

- 生成聚合 spec：

```bash
node scripts/openapi-aggregate.js --write
```

- 仅校验（不写文件）：

```bash
node scripts/openapi-aggregate.js --check
```

