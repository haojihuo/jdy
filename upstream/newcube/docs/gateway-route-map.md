# 网关路由映射说明（gateway-route-map）

> 本文用于描述 Laravel 网关对外路径 `/api/v1/...` 与下游各微服务实际路径 `/api/v1/...` 之间的映射关系，帮助前后端及运维快速定位请求流向。

---

## 一、整体架构概览

- 前端与第三方仅访问网关：`/api/v1/{domain}/...`。
- 网关根据 `ATOMIC_MODE`（见 `backend/config/atomic.php`）决定：
  - **local 模式**：调用 `App\LowCode\`* 或 `Domain` 层实现，直接在网关进程中处理；
  - **remote 模式**：将请求转发至对应的后端原子服务（如 `users-service-nginx`、`company-service-nginx`），路径保持 `/api/v1/...`。
- 目标：无论 local / remote，**对外路径和响应结构保持不变**。

---

## 二、网关域划分

> 以下 domain 命名基于现有代码与目录结构，实际列表需结合 `backend/routes/api.php` 与各 `services/*-service/routes/api.php` 完整补充。

- `users` 域：用户、认证相关接口。
- `companies` 域：企业、组织架构相关接口。
- `orders` 域：订单与交易相关接口。
- `oss` 域：统一文件上传、访问链接、回收管理。
- `metadata` / `forms` / `flows` / `rules` / `editions` 域：元数据、表单引擎、流程编排、规则引擎与版本/发行版等。

---

## 三、典型路由映射示例

### 3.1 Users 域

- **对外路径（Gateway）**：
  - `GET /api/v1/users/menu`：菜单树（`routeKey`、`i18nKey`、`icon`、`children`）
  - `GET /api/v1/users`：用户列表查询
  - `GET /api/v1/users/{id}`：用户详情
  - `POST /api/v1/users`：创建用户
  - `PUT /api/v1/users/{id}`：更新用户
  - `DELETE /api/v1/users/{id}`：删除用户
- **remote 模式下游映射**（示例）：
  - 服务：`users-service-nginx`
  - 下游路径：
    - `GET http://users-service-nginx/api/v1/users/menu`
    - `GET http://users-service-nginx/api/v1/users`
    - `GET http://users-service-nginx/api/v1/users/{id}`
    - `POST http://users-service-nginx/api/v1/users`
    - `PUT http://users-service-nginx/api/v1/users/{id}`
    - `DELETE http://users-service-nginx/api/v1/users/{id}`
- **local 模式实现**：
  - Gateway 内部 `UsersEngineController` 调用 `App\LowCode\UsersEngine\UserInfoService` 完成业务处理，返回与 users-service 一致的统一 envelope。

### 3.2 Companies 域（试点服务）

> `services/company-service` 是本轮标准化试点服务，路由较为纯粹（CRUD），适合优先对齐。

- **对外路径（Gateway）**：
  - `GET /api/v1/companies`：企业列表
  - `GET /api/v1/companies/{id}`：企业详情
  - `POST /api/v1/companies`：创建企业
  - `PUT /api/v1/companies/{id}`：更新企业
  - `DELETE /api/v1/companies/{id}`：删除企业
- **remote 模式下游映射（示例）**：
  - 服务：`company-service-nginx`
  - 下游路径：
    - `GET http://company-service-nginx/api/v1/companies`
    - `GET http://company-service-nginx/api/v1/companies/{id}`
    - `POST http://company-service-nginx/api/v1/companies`
    - `PUT http://company-service-nginx/api/v1/companies/{id}`
    - `DELETE http://company-service-nginx/api/v1/companies/{id}`
- **local 模式实现**：
  - Gateway 内部 `CompanysEngineController` 使用 `CompanyInfoService` 等 Domain 服务处理业务逻辑。
  - 必须与 `company-service` 中的请求/响应契约保持一致（DTO/Resource 可共享或自动生成）。

### 3.3 其他域（示意）

- `orders` 域：
  - Gateway：`/api/v1/orders/...`
  - remote：`http://orders-service-nginx/api/v1/orders/...`
- `oss` 域：
  - Gateway：`/api/v1/oss/...`
  - remote：`http://oss-nginx/api/v1/oss/...`
- `data-factory` 域（数据工厂）：
  - Gateway：`/api/v1/data-factory/...`（`DataFactoryEngineController::proxy` 透传）
  - remote / 联调：`http://datafactory-nginx/api/v1/data-factory/...`（宿主机端口默认 `9110`）
  - 请求头：需携带 `X-Company-Id` 与原子服务一致。
- metadata/forms/flows/rules 域：
  - Gateway：`/api/v1/metadata/...`、`/api/v1/forms/...` 等
  - remote：对应 `metadata-service-nginx` 等。
- `editions` 域（版本/发行版）：
  - 直连原子服务：`GET/POST /api/v1/editions`
  - remote / 联调：`http://edition-nginx/api/v1/editions`（宿主机端口默认 `9111`）
  - 说明：当前网关尚未代理 `editions` 域，需直连 `edition-service` 或后续在 `backend` 增加转发。

> 具体映射关系需在后续梳理各服务后，以表格形式完整列出。

---

## 四、配置与运行时决策（atomic.php）

- `backend/config/atomic.php` 中的 `ATOMIC_MODE` 决定：
  - `local`：Gateway 直接调用 `App\LowCode\...` / `App\Domain\...` 处理；
  - `remote`：通过 HTTP 客户端将请求转发到下游服务；
- 无论哪种模式，以下约束必须满足：
  - 对外 URL 与 HTTP 方法稳定不变；
  - 请求 header 与 body 语义保持一致（如认证、租户标识等）；
  - 响应 JSON envelope 与错误码保持一致（见 `docs/api-standards.md` 与 `docs/error-codes.md`）。

---

## 五、路由映射表模板

> 建议使用下列表格格式维护完整映射关系，便于后续生成文档或做自动校验。


| Domain    | Method | External Path                          | Service Name            | Internal Path                          | Mode         | 备注   |
| --------- | ------ | -------------------------------------- | ----------------------- | -------------------------------------- | ------------ | ---- |
| users     | GET    | `/api/v1/users`                        | `users-service-nginx`   | `/api/v1/users`                        | local/remote | 用户列表 |
| users     | GET    | `/api/v1/users/menu`                   | `users-service-nginx`   | `/api/v1/users/menu`                   | local/remote | 菜单树  |
| users     | GET    | `/api/v1/users/{id}`                   | `users-service-nginx`   | `/api/v1/users/{id}`                   | local/remote | 用户详情 |
| users     | POST   | `/api/v1/users`                        | `users-service-nginx`   | `/api/v1/users`                        | local/remote | 创建用户 |
| users     | PUT    | `/api/v1/users/{id}`                   | `users-service-nginx`   | `/api/v1/users/{id}`                   | local/remote | 更新用户 |
| users     | DELETE | `/api/v1/users/{id}`                   | `users-service-nginx`   | `/api/v1/users/{id}`                   | local/remote | 删除用户 |
| companies | GET    | `/api/v1/companies`                    | `company-service-nginx` | `/api/v1/companies`                    | local/remote | 企业列表 |
| companies | GET    | `/api/v1/companies/{id}`               | `company-service-nginx` | `/api/v1/companies/{id}`               | local/remote | 企业详情 |
| oss       | POST   | `/api/v1/oss/files`                    | `oss-nginx`             | `/api/v1/oss/files`                    | local/remote | 上传文件 |
| oss       | GET    | `/api/v1/oss/files/{id}`               | `oss-nginx`             | `/api/v1/oss/files/{id}`               | local/remote | 文件详情 |
| oss       | POST   | `/api/v1/oss/files/{id}/temporary-url` | `oss-nginx`             | `/api/v1/oss/files/{id}/temporary-url` | local/remote | 临时链接 |
| ...       | ...    | ...                                    | ...                     | ...                                    | ...          | ...  |


> 建议将该表作为事实来源（source of truth），并在 CI 中以脚本方式检查：
>
> - 文档中的 External Path 与 `backend/routes/api.php` 的定义是否一致；
> - Internal Path 与各服务 `routes/api.php` 中的定义是否一致；
> - Mode 与 `ATOMIC_MODE` 以及相关调用实现是否匹配。

---

## 六、与 OpenAPI 的关系

- 各原子服务的 OpenAPI 中记录的是 **内部路径**（`/api/v1/...`）。
- 当前聚合策略（双层契约）：
  - 服务层真源：`services/*-service/openapi/openapi.v1.json`；
  - 前端消费源：`openapi/specs/gateway.v1.json`。
- 默认路径策略：**不重写 `paths`**（当前网关与服务路径一致，均可映射到 `/api/v1/...`）。
- 路径重写触发条件（任一满足即启用）：
  - 网关新增域前缀导致对外路径与服务内部路径不一致；
  - 单服务拆仓后内部路径策略变化；
  - 历史接口兼容需要网关层维持别名路径。
- 启用路径重写后，必须满足：
  - 重写规则以本文件路由映射表为事实来源；
  - 聚合脚本必须执行 path+method 冲突检测；
  - 产出的 `gateway.v1.json` 必须能通过 SDK 生成校验。

## 七、聚合冲突治理规则

- **路径冲突**：不同服务出现同一路径同一 HTTP 方法时，聚合失败并阻断 CI。
- **组件命名冲突**：聚合层自动为 `components` 加服务前缀（如 `users-service__User`）后再合并。
- **响应一致性约束**：所有聚合到网关的接口必须符合 `docs/api-standards.md` 的 envelope 结构，错误码遵循 `docs/error-codes.md`。

