# 微服务仓库说明

## 分层

| 类型 | 目录 | 职责 |
|------|------|------|
| 原子服务（基础能力） | `metadata-service`、`forms-service`、`workflow-service`、`rules-service`、`users-service`、`company-service`、`orders-service`、`oss-service`、`edition-service` | 单一领域 API，可单独发布、单独扩缩容 |
| 编排服务（编排能力） | `orchestration-service` | 通过 HTTP 组合原子服务，实现跨域流程，**不**承载领域模型持久化 |

平台网关 `../backend` 通过 `ATOMIC_MODE` 在 **进程内 LowCode** 与 **远程微服务** 之间切换；编排入口在网关为 `POST /api/v1/orchestrate/demo-order`。

## 各服务能力说明（功能与 API）

### metadata-service（元数据原子能力）

- **职责**：维护“实体/模型”的元数据注册表（实体 `key`、`title`、`storage`）。
- **API**：
  - `GET /api/v1/metadata/entities`：列出已注册实体
  - `POST /api/v1/metadata/entities`：注册实体（`storage` 取值 `mysql|mongodb`）

### forms-service（表单原子能力）

- **职责**：维护表单 Schema（按 `key` 保存/读取字段定义）。
- **API**：
  - `GET /api/v1/forms/schemas/{key}`：读取指定表单 Schema
  - `POST /api/v1/forms/schemas`：保存表单 Schema（`key` + `fields[]`）

### workflow-service（流程原子能力）

- **职责**：流程引擎基础能力：管理流程定义、启动流程实例。
- **API**：
  - `GET /api/v1/flows/definitions`：列出流程定义
  - `POST /api/v1/flows/definitions`：保存流程定义
  - `POST /api/v1/flows/instances`：启动流程实例

### rules-service（规则原子能力）

- **职责**：规则引擎基础能力：对 `context` 按 `rules[]` 进行规则判断/计算并返回结果。
- **API**：
  - `POST /api/v1/rules/evaluate`：执行规则评估（`context` + `rules[].field/op/value`）

### users-service（用户信息原子能力）

- **职责**：用户信息管理：创建/查询/更新/删除用户基础信息（`name`、`email`、`password` 哈希等）。
- **API**：
  - `GET /api/v1/users`：列出用户（可选 `email`、`limit`）
  - `GET /api/v1/users/{id}`：读取指定用户
  - `POST /api/v1/users`：创建用户
  - `PUT /api/v1/users/{id}`：更新用户（`password` 可选）
  - `DELETE /api/v1/users/{id}`：删除用户

### company-service（企业管理原子能力）

- **职责**：企业管理：公司主数据（名称、唯一编码、联系方式、地址）及公司级微信公众号配置。
- **API**：
  - `GET /api/v1/companies`：列表（可选 `code`、`limit`）
  - `GET /api/v1/companies/{id}`：详情（含 `wechat_appid`、`wechat_appsecret`、`wechat_token`）
  - `POST /api/v1/companies`：创建
  - `PUT /api/v1/companies/{id}`：更新
  - `DELETE /api/v1/companies/{id}`：删除

### orders-service（订单管理原子能力）

- **职责**：业务订单：关联 `company_id`（可选）、标题、状态、金额、明细行 JSON。
- **API**：
  - `GET /api/v1/orders`：列表（可选 `company_id`、`status`、`limit`）
  - `GET /api/v1/orders/{id}`：详情
  - `POST /api/v1/orders`：创建（`title` 必填；`lines[]` 含 `sku`、`qty` 等）
  - `PUT /api/v1/orders/{id}`：更新
  - `DELETE /api/v1/orders/{id}`：删除

### oss-service（统一文件原子能力）

- **职责**：统一处理文件上传、双模式存储（local/object）、临时链接、回收与恢复。
- **API**：
  - `POST /api/v1/oss/files`：上传文件
  - `GET /api/v1/oss/files/{id}`：文件详情
  - `POST /api/v1/oss/files/{id}/temporary-url`：生成临时链接
  - `DELETE /api/v1/oss/files/{id}`：软删除
  - `POST /api/v1/oss/files/{id}/restore`：恢复
  - `POST /api/v1/oss/files/{id}/purge`：物理删除
  - `GET /api/v1/oss/recycle-bin`：回收站列表
  - `POST /api/v1/oss/files/{id}/thumbnails`：触发缩略图任务

### edition-service（版本/发行版原子能力）

- **职责**：维护产品版本/发行版（`key`、`name`）的基础注册能力。
- **API**：
  - `GET /api/v1/editions`：列出版本/发行版
  - `POST /api/v1/editions`：注册版本/发行版（`key` + `name`）

### orchestration-service（编排能力）

- **职责**：通过 HTTP 组合多个原子服务，实现跨域流程编排；本身不承载领域模型持久化。
- **API**：
  - `POST /api/v1/orchestrate/demo-order`：演示编排（元数据查询 → 规则校验 → 启动流程实例）

## 共享组件

- `../packages/nacos-laravel-support`：Nacos **服务注册**与 **心跳**（`nacos:register` / `nacos:heartbeat`），由 `docker/php/entrypoint-microservice.sh` 在容器内拉起心跳循环。

## 独立 Git 仓库

每个 `*-service` 目录可单独 `git init` 推送；拆仓时复制 `packages/nacos-laravel-support` 为子模块或发布到私有 Composer，见 `REPO_TEMPLATE.md`。

## 端口（默认）

| 服务 | 宿主机端口 |
|------|------------|
| metadata-nginx | 9101 |
| forms-nginx | 9102 |
| workflow-nginx | 9103 |
| rules-nginx | 9104 |
| datafactory-nginx | 9110 |
| orchestration-nginx | 9105 |
| users-nginx | 9106 |
| company-nginx | 9107 |
| orders-nginx | 9108 |
| oss-nginx | 9109 |
| edition-nginx | 9111 |
