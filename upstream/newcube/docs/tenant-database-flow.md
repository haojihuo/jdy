# 公司分库功能流程与使用说明

## 1. 功能目标

公司分库（database-per-tenant）用于实现“一公司一库”：

- 每个公司对应独立数据库：`company_{companyId}`（例如 `company_1`）。
- 由 `company-service` 负责建库与状态维护。
- 由 `backend` 网关在业务请求进入前做“库是否就绪”检查并决定是否放行。

## 2. 组件职责

- `backend`（网关）
  - 解析当前请求的 `company_id`。
  - 在业务接口前置检查租户库状态。
  - 必要时调用 `company-service` 触发建库或查询建库状态。
- `company-service`
  - 提供 `provision-db` 接口。
  - 对同公司请求做并发锁保护，保证幂等。
  - 创建 MySQL/MongoDB 租户库，回写状态（`ready/creating/failed`）。
- 其他原子服务（`metadata/forms/workflow/rules/users/orders/orchestration/oss/edition`）
  - **不负责建库**。
  - 在业务代码中按需把 MySQL 连接动态指向 `company_{companyId}`，并在该库内执行本服务的业务 CRUD。
  - 网关已保证租户库就绪后，再进入这些服务（推荐）。

## 2.1 各服务如何连接租户库（实现约定）

每个原子服务内提供：

- `App\Services\Tenant\TenantConnectionManager`
  - `configureMysql(int $companyId)`：克隆 `mysql` 模板连接为 `tenant_mysql`，并把 `database` 指向 `company_{id}`。
- 业务代码中示例：

```php
app(\App\Services\Tenant\TenantConnectionManager::class)->configureMysql($companyId);

\Illuminate\Support\Facades\DB::connection(\App\Services\Tenant\TenantConnectionManager::MYSQL_CONNECTION)
    ->table('your_table')
    ->where('company_id', $companyId)
    ->get();
```

Mongo 侧建议优先使用项目既有 Mongo 封装；若暂未接入，可参考各服务内 `TenantSelfCrudProbeService` 的驱动层写法。

## 2.2 联调自检接口（各服务）

为便于验证“本服务能否连上租户库并 CRUD”，各服务提供统一路径：

- `POST /api/v1/tenant/self-crud-probe`
- 请求头：`X-Company-Id: {companyId}`

返回 JSON 中包含：

- `tenant_database.mysql` / `tenant_database.mongodb`
- `mysql_probe` / `mongo_probe`

> 该接口仅用于联调验收，线上建议鉴权或下线。

## 3. 标准流程（推荐线上流程）

1. 用户正常登录后，网关可获得 `user_id` 与 `company_id`（或由请求头传入公司 ID）。
2. 用户访问租户业务接口（如订单、表单、流程、规则等）。
3. 网关中间件解析 `company_id`，进入租户库就绪检查。
4. 若缓存命中 `ready`，直接放行到业务控制器。
5. 若未命中，网关调用 `company-service`：
   - `POST /api/v1/companies/{companyId}/provision-db`
6. `company-service` 对 `companyId` 加锁后执行建库：
   - MySQL：`CREATE DATABASE IF NOT EXISTS company_{id}`
   - MongoDB：通过初始化写入触发库创建
7. `company-service` 返回状态：
   - `ready`：建库完成
   - `creating`：已有并发请求在创建
   - `failed`：创建失败并附带错误
8. 网关据此返回业务结果或错误码，前端按状态重试/提示。

## 4. 状态码约定（网关视角）

- `200`：库就绪，可放行业务
- `202`：库创建中（建议前端短暂重试）
- `404`：公司主数据不存在
- `409`：创建失败（业务失败）
- `503`：下游服务不可用（网络、超时、服务异常）

## 5. 配置说明

## 5.1 backend 关键配置

- `ATOMIC_MODE=remote`（线上推荐）
- `ATOMIC_COMPANY_URL=http://<company-service-host>:<port>`
- `TENANT_DB_ENABLED=true`
- `TENANT_DB_AUTO_PROVISION=true`
- `TENANT_DB_PREFIX=company_`
- `TENANT_COMPANY_ID_SOURCE=auth|header|both`
- `TENANT_COMPANY_ID_HEADER=X-Company-Id`

## 5.2 company-service 关键配置

- 控制库（主库）：
  - `DB_DATABASE` 建议独立，如 `newcube_company`
- MySQL 建库权限：
  - 账号需具备创建租户库权限（至少可创建 `company_%`）
- Mongo 建库连接：
  - `MONGODB_HOST`
  - `MONGODB_PORT`
  - `MONGODB_USERNAME`
  - `MONGODB_PASSWORD`
  - `MONGODB_AUTHENTICATION_DATABASE`（通常 `admin`）
- `TENANT_MONGODB_ENABLED=true|false`

> 注意：`company-service` 的建库逻辑读取的是 `MONGODB_HOST/PORT/USERNAME/PASSWORD/AUTHENTICATION_DATABASE`，不是 `MONGODB_DSN`。

## 5.3 其他原子服务关键配置（租户 CRUD）

- `TENANT_DB_ENABLED=true|false`（默认建议 `false`，联调/上线租户业务时再开启）
- `TENANT_DB_PREFIX=company_`
- `TENANT_MYSQL_TEMPLATE_CONNECTION=mysql`
- `TENANT_MONGODB_ENABLED=true|false`
- `MONGODB_HOST` / `MONGODB_PORT` / `MONGODB_USERNAME` / `MONGODB_PASSWORD` / `MONGODB_AUTHENTICATION_DATABASE`

## 6. 如何使用（业务侧）

前端不需要单独调用“建库接口”。推荐方式：

- 前端只调用正常业务接口（如 `/api/v1/orders`、`/api/v1/forms/...`）。
- 网关中间件自动完成“检测并触发建库”。
- 前端仅处理返回状态（`200/202/409/503`）。

## 7. 测试与验收建议

## 7.1 功能验收

- 首次请求：应触发建库，返回 `200` 或短暂 `202`。
- 重复请求：应稳定 `200 ready`（幂等）。
- 并发请求：只允许一个建库流程，其他请求返回 `202/200`。
- 失败分支：无公司主数据时返回 `404` 语义。

## 7.2 数据验收

- MySQL 存在 `company_{id}` 库。
- MongoDB 存在 `company_{id}` 库。
- `companies` 表中 `provision_status`、`mysql_database`、`mongodb_database` 正确。

## 8. 安全与上线建议

- 线上建议 `APP_DEBUG=false`，避免异常堆栈暴露。
- 测试专用接口（若存在）建议加鉴权/IP 白名单，验证后下线。
- 缓存建议使用 Redis，保障锁能力与状态缓存性能。
- 为各服务分配独立主库与最小权限账号，避免跨服务库污染。

## 9. 新增租户相关源码文件的注释说明（PHPDoc 建议）

以下文件分布在各原子服务目录中（`metadata-service`、`forms-service`、`workflow-service`、`rules-service`、`users-service`、`orders-service`、`orchestration-service`、`oss-service`、`edition-service`）：

- `config/tenant.php`
- `app/Services/Tenant/TenantConnectionManager.php`
- `app/Services/Tenant/TenantSelfCrudProbeService.php`
- `app/Http/Controllers/TenantSelfCrudProbeController.php`
- `routes/api.php`（新增 `tenant/self-crud-probe` 路由处）

### 9.1 `config/tenant.php`（文件头）

建议在 `<?php` 与 `return [` 之间增加：

```php
/**
 * 租户库（database-per-company）业务侧配置。
 *
 * - 本服务不执行建库；仅使用已存在的库名 company_{companyId}。
 * - 建库由 company-service / 网关前置链路完成。
 * - TENANT_DB_ENABLED=false 时，自检探针等业务应拒绝连租户库，避免误连。
 */
```

### 9.2 `TenantConnectionManager.php`

类与方法建议注释要点：

- **类**：说明“不负责建库；动态注册 `tenant_mysql`；Mongo 仅拼 DSN”。
- **常量 `MYSQL_CONNECTION`**：说明为运行时动态注册的连接名。
- **`tenantMysqlDatabaseName`**：说明命名规则 `前缀 + company_id`。
- **`configureMysql`**：说明克隆 `TENANT_MYSQL_TEMPLATE_CONNECTION`（默认 `mysql`）、`purge` 目的。
- **`buildMongoDsn`**：说明与 `.env` 中 `MONGODB_*` 的对应关系及无账号时的无认证 DSN。

### 9.3 `TenantSelfCrudProbeService.php`

类与方法建议注释要点：

- **类**：说明“联调/验收用探针；在租户库表 `tenant_service_probe` 与集合 `tenant_service_probe` 上做最小 CRUD；不写业务主流程逻辑”。
- **常量 `SERVICE_LABEL`**：响应用途、便于区分多服务并行测试。
- **常量 `MONGO_DOC_PREFIX`**：避免多服务探针 `_id` 冲突。
- **`run`**：入参 `company_id` 来源约定（请求头 `X-Company-Id`）；返回结构字段含义；`mongo_probe` 为 `skipped` 时的含义。
- **`probeMysql`**：表结构意图、为何最后删除（闭环验证）。
- **`probeMongo`**：使用 MongoDB PHP 驱动类名字符串的原因（扩展未安装时类存在性检查）。

### 9.4 `TenantSelfCrudProbeController.php`

- **类**：单 action 控制器；仅暴露联调接口；生产需鉴权或移除。
- **`__invoke`**：从 `X-Company-Id` 读取并转 int；HTTP 状态码与业务数组中 `http_status` 一致。

### 9.5 `routes/api.php`

在 `Route::post('/tenant/self-crud-probe', ...)` 上一行可增加：

```php
// 租户库联通性自检（联调用；线上务必鉴权或关闭）
```

### 9.6 自动写入源码

若需在本仓库中**直接为上述 PHP 文件写入 PHPDoc**，请在 Cursor 中切换到 **Agent 模式** 后提出「按第 9 节批量写入注释」，以便修改非 Markdown 文件。

