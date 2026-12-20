# 03 · 后端网关 backend/（newcube）

> 范围：`upstream/newcube/backend`（干净上游，HEAD `bc5cfeb`）+ newcube 根目录 README.md / AGENTS.md / docs / openapi / docker-compose.yml。
> 服务器 `/opt/jdy2/newcube/backend` 为同一提交 + overlay，只读核对了 `.env` 非密钥项与 `route:list`。
> 文中路径默认相对 `upstream/newcube/backend/`，`文件:行号` 均指上游源码。微服务内部（services/*）由同伴负责，这里只写网关怎么调它们。

---

## 1. 概述

- **它是什么**：Laravel 11 + PHP 8.2 的 **HTTP 网关 / 聚合层**。前端（vueweb、H5、小程序、外部系统）只访问它的 `/api/v1/*`，再由它转发到各原子微服务。
- **两种模式**（`config/atomic.php:9`，`ATOMIC_MODE`）：
  - `local`：进程内调用 `app/LowCode/*`（只是 demo 级实现，覆盖 users/companies/orders/oss/metadata/forms schema/workflow/rules 少数 CRUD）。
  - `remote`：用 `Illuminate\Support\Facades\Http` 转发到 `config('atomic.*_url')`。**服务器上是 `remote`**；鉴权、菜单、订阅、表单、审批、组织等核心功能 **只有 remote 才能用**（local 下返回 501 `REMOTE_MODE_REQUIRED`）。实际上 local 模式已基本废弃。
- **网关自己负责什么**：
  1. 鉴权：把 Bearer 交给 users-service `/api/v1/auth/me` 验证，得到 `user_id / company_id / company_status / username`。
  2. 租户上下文：把这三个值写进 `request->attributes`，转发时**由网关重写** `X-Company-Id / X-User-Id` 头给下游（下游完全信任这两个头）。
  3. 横切拦截：企业暂停（`ensure.company.active`）、租户库就绪（`ensure.tenant.db.ready`）、套餐到期只读（`subscription.write.guard`）。
  4. 自有数据：平台主库里的**菜单模板**和**权限域**两张表，用来组装 `/users/menu` 和管理员权限 / 员工授权的勾选目录。
  5. 少量编排：仪表盘取数（`DashboardRuntimeQueryController`，4112 行，在网关内存里做过滤 / 聚合）、表单发布权限解析、企业认证 OCR、头像上传、套餐到期提醒通知 crontab。
- **没有的东西**：没有 Sanctum / Session 鉴权（`config/auth.php` 是默认值，不用），没有统一异常处理（`bootstrap/app.php:32` 为空），没有统一响应包装，没有请求 ID / 链路追踪，没有限流（上游路由没有 throttle；overlay 的少数路由有）。

---

## 2. 架构

```
浏览器 / H5 / 小程序 / 外部 iframe
        │  Authorization: Bearer <users-service token>
        ▼
nginx 5174/443 ── location ~ ^/(api|storage|up|health…) ──► php-fpm jdy2-gateway（网关 :8081）
        │
        ├─ 全局中间件：SetLocaleFromAcceptLanguage（zh_CN；开关 app.i18n_english_enabled 才认 en）
        ├─ api 组（Laravel 默认）＋ overlay 推进 api 组的中间件（见 §5.3）
        ├─ 路由组中间件：users.service.token.auth → [ensure.company.active → ensure.tenant.db.ready] → subscription.write.guard
        ▼
*EngineController（轻控制器：校验参数 → 拼 URL → Http::timeout(n)->withHeaders(...)->get/post…）
        │   X-Company-Id / X-User-Id（来自 token，不来自客户端）
        │   Authorization（部分控制器透传）、Accept-Language、X-System-Id（部分透传）
        ▼
users 9206 · company 9207 · forms 9202 · workflow 9203 · rules 9204 · metadata 9201 · orchestration 9205
orders 9208 · oss 9209 · datafactory 9210 · print 9212 · crontab 9217（服务器端口，127.0.0.1）
```

- 下游地址配置：`config/atomic.php:11-42`（docker 默认 `http://xxx-nginx`；服务器 `.env` 全部改为 `http://127.0.0.1:92xx`）。
  - 注意 `ATOMIC_EDITION_URL` 在服务器 `.env` 里有值，但上游网关**没有任何代码使用**（AGENTS.md 也说「网关尚未代理 edition-service」）。
  - `atomic.company_timeout / org_proxy_timeout / org_import_timeout` 在代码里被读取，但 `config/atomic.php` 没定义，只能走代码默认值（15 / 60 / 180 秒）。
- docker-compose（`newcube/docker-compose.yml`）：`nginx:8080` + `php`（网关）+ mysql 8.4 / mongodb 7 / mosquitto / nacos + 每个微服务一对 `*-php` / `*-nginx`。`ATOMIC_MODE` 默认 `local`（compose 第 28 行）。jdy2 服务器不用 docker，改用 php-fpm 池 + nginx 站点（见总 README「服务器布局」）。
- Nacos / MQTT：`app/Services/Nacos/NacosConfigClient.php`、`app/Services/Mqtt/MqttPublisher.php` 只被 `DemoOrderController` 用，业务链路没用到。`config/microservices.php` 里的 Nacos 服务名同样没有接入服务发现。

### 2.1 上游给开发者的约定（AGENTS.md 摘要）

- 固定流程：需求理解 → 影响分析 → 实施方案 → 分步实施（每步列改动文件和验证方法）→ 回归检查 → 交付。输出 6 段固定格式（需求理解 / 影响分析 / 实施方案 / 编码结果 / 验证步骤 / 风险说明）。
- 最小改动，不擅自大重构；先找相似模块照着写；**禁止臆造**不存在的 service / 表 / 字段 / 接口；新依赖要说明理由。
- 不允许绕过权限和数据隔离：沿用 `company_id` 过滤和资源存在性检查，不能扩大可见范围。
- 控制器保持轻量，校验统一用 `$request->validate()`；remote 模式统一用 `Http::timeout()->get/post/put/delete`。
- MySQL + Mongo 双写要有补偿（参考 `DemoOrderController`）；外部依赖失败用 `Log::warning`，不能静默吞掉。
- 新接口的查找顺序：`routes/api.php` → `*EngineController` → `app/LowCode/*` → `services/*/routes/api.php` → Domain Service → Model → migrations → `config/atomic.php`。

---

## 3. 路由清单（上游 `routes/api.php`，全部带 `/api/v1` 前缀）

中间件简写：**P**=公开无鉴权；**IAM**=`users.service.token.auth:optional_company`（允许 company_id=null）；**CP**=控制面 `users.service.token.auth + subscription.write.guard`；**T**=租户域 `users.service.token.auth + ensure.company.active + ensure.tenant.db.ready + subscription.write.guard`。

### 3.1 公开 / 认证（`routes/api.php:41-82`）

| 方法 路径 | 控制器@方法 | 下游 | 组 |
|---|---|---|---|
| GET `/platform/health` | PlatformController@health | 无（回 atomic_mode） | P |
| GET\|POST `/weixin/callback` | WeixinEngineController@callback | company `/api/v1/weixin/callback` | P |
| POST `/weixin/member-bind/confirm` | WeixinEngineController@memberBindConfirm | company | P（短期 OAuth state 票据） |
| GET `/weixin/domain-verify/file/{MP_verify_*.txt}` | WeixinEngineController@domainVerifyFile | company | P |
| GET `/internal/platform-menu-templates` | PlatformMenuInternalController@index | 网关本库 `platform_menu_template` | **P（无口令）** |
| POST `/auth/register` `/auth/sms/send` `/auth/reset-password` | AuthEngineController | users `/api/v1/auth/*` | P |
| POST `/auth/prelogin-session` | AuthEngineController@preloginSession | users | P（发 company_id=null 的 token） |
| POST `/auth/companies` | @companies | users | P（第 1 步：账密 → 可选企业列表） |
| POST `/auth/login` | @login | users | P（第 2 步：账密+company_id → token） |
| POST `/auth/wechat/{authorize-url,openid,companies,login,oa-login,oa-bindlogin}` | @wechat* | users | P |
| GET `/data-factory/flows/{flowId}/scheduled-run` | DataFactoryEngineController@scheduledRun | datafactory `/api/v1/flows/{id}/scheduled-run` | P（`X-Cron-Secret` + 可选 IP 白名单，`app/Support/DataFactoryCronCallbackGuard.php`） |
| GET `/auth/me`、POST `/auth/logout` `/auth/change-password` `/auth/create-enterprise` | AuthEngineController | users | IAM |
| POST `/auth/wechat/{bind,unbind,member-bind-ticket,member-bind-confirm}`、GET `/auth/wechat/bind/status` | AuthEngineController | users | IAM |
| POST `/external-auth/context` | AuthEngineController@externalAuthContext | users `/auth/me` + 菜单组装 | 控制器内自校验 Bearer |
| POST `/tenant-tests/provision-fixed` | TenantDbTestController | company provision-db（固定 company 1） | 仅 `APP_ENV=local/testing` 注册（**服务器 APP_ENV=local，已注册**） |

### 3.2 控制面 CP（`routes/api.php:85-174`，只要求登录且绑定企业，**不检查企业是否暂停、不检查租户库**）

| 方法 路径 | 控制器 | 下游 | 备注 |
|---|---|---|---|
| GET `/companies/me/subscription` | CompanySubscriptionEngineController@me | company 同路径 | 订阅快照（readonly/status/expires_at…） |
| GET/POST `/users`，GET/PUT/DELETE `/users/{id}` | UsersEngineController | users `/api/v1/users*` | 透传 Bearer，不带 X-Company-Id |
| GET `/users/menu` | UsersEngineController@menus | 网关组装（见 §4.4） | 返回 `{menus:[…]}` |
| GET/POST `/role`，PUT/DELETE `/role/{id}`，POST `/role/batch-delete` | RolesEngineController | users `/api/v1/role*` | |
| GET/POST `/companies`，GET/PUT/DELETE `/companies/{id}` | CompanysEngineController | company `/api/v1/companies*` | destroy 不带任何身份头（见 §8） |
| GET `/company-cert/me`、`/me/applications`；POST `/company-cert/applications`；POST `/company-cert/licenses/{fileId}/recognize` | CompanyCertEngineController | company + 腾讯 OCR（`app/Services/Tencent/BizLicenseOcrClient.php`） | OCR 结果用一次性 token 绑定（`issueOcrToken`/`consumeOcrToken`） |
| GET `/company-cert/applications[/{id}]`，POST `…/{id}/approve` `…/{id}/reject` | CompanyCertEngineController@forwardAudit | company | 平台审核；带 X-Company-Id/X-User-Id，由 company-service 判平台身份 |
| GET `/industries/cascader/options` `/industries/search` | IndustryEngineController | company | |
| GET/POST `/plans`，GET/PUT/DELETE `/plans/{id}` | PlansEngineController | **rules** `/api/v1/plans*` | 控制器要求「当前企业超管」（`PlansEngineController.php:65-71`）；overlay 另加「写操作仅平台企业」 |
| GET `/platform/customers/summary`、`/platform/customers`；POST `resolve-names`；POST `{companyId}/change-plan` `{companyId}/extend-period`；GET `change-logs` `accounts` `info` `status-logs`；GET/PUT `follow-up`；PUT `suspend` `restore` | PlatformCustomersEngineController / PlatformCustomerFollowUpEngineController | company `/api/v1/platform/customers*`（summary 同时并发调 rules 套餐列表） | **网关不校验平台身份**（见 §8）；改套餐 / 延期后清订阅缓存并异步 POST crontab `/web/Api.rebuildpackageexpiry` |
| GET `/platform/contracts/summary`、`/platform/contracts`、`/platform/contracts/{id}`；GET/POST `/platform/customers/{cid}/contracts`；GET/PUT/DELETE `/platform/customers/{cid}/contracts/{id}` | PlatformContractsEngineController | company `/api/v1/platform/contracts*` | 同上，无平台校验 |
| POST `/orchestrate/demo-order` | OrchestrationProxyController | orchestration | demo |
| GET/POST `/metadata/entities` | MetadataController | metadata | demo |

### 3.3 租户业务域 T（`routes/api.php:177-346`）

| 模块 | 方法 路径 | 控制器 | 下游 |
|---|---|---|---|
| 表单设计器 | GET `/form-designer/maintain-access` | FormsEngineController | company `/api/v1/form-designer/maintain-access` |
| | GET `/forms/designer/data-sources`、`…/data-sources/display-fields` | FormsEngineController | forms 同路径 |
| | POST/GET `/forms/designer/definitions` | FormsEngineController | forms；POST 先要求 maintain-access=edit 且应用在 designable 列表内 |
| 表单数据 | POST/PATCH/DELETE/GET `/forms/instances`，POST `/forms/instances/query`，GET `/forms/instances/detail`，GET/POST/PATCH/DELETE `/forms/instances/subform-lines` | FormsEngineController | forms 同路径；带 system_id+column_id 时先查 company `…/publish/effective-access`，下发 `X-Form-*` 强制头 |
| 旧 schema | GET `/forms/schemas/{key}`、POST `/forms/schemas` | FormsEngineController | forms（不带任何租户头） |
| 系统应用 | GET `/system-apps`、`/accessible`、`/designable`、`/{id}`；POST；PUT/DELETE `/{id}`；GET/PUT `/{id}/access-members` | SystemAppsEngineController | company `/api/v1/system-apps*`；删除后调 `DeletedFormPushTaskStopper` 停推送任务 |
| 栏目 | GET `/system-apps/{sid}/columns`、`/columns/tree`、`/columns/visible-tree`；POST `/columns`；PUT `…/{id}/name` `…/{id}/move`；DELETE `…/{id}`；POST `…/{id}/restore` | SystemColumnsEngineController | company；写操作先 `DesignableSystemAuthorizer` |
| 栏目（旧 id-only） | PUT `/columns/{id}/name` `/move`，DELETE `/columns/{id}`，POST `/columns/{id}/restore` | SystemColumnsEngineController | company（flag-off 兼容） |
| 发布配置 | GET `…/columns/{cid}/publish`、`…/publish/effective-access`；PUT `…/publish` | SystemColumnsEngineController | company |
| 仪表盘 / 聚合表 | GET/POST `…/columns/{cid}/dashboard/definition`，GET `…/dashboard/published`，GET/POST `…/aggregate/definition` | SystemColumnsEngineController | company |
| 仪表盘取数 | POST `…/columns/{cid}/dashboard/runtime-query[/table\|/draft-table\|/draft-dataset\|/aggregate\|/draft-aggregate\|/field-distinct\|/draft-field-distinct]`；GET `/system-apps/{sid}/dashboard/data-factory/flows[/{flowId}/fields]` | DashboardRuntimeQueryController | company（定义 / 权限）+ forms `/api/v1/internal/forms/dashboard-query/*` + datafactory `/api/v1/internal/*`；**网关内存过滤 / 聚合** |
| 组织 | ANY `/org/{path?}` | OrgEngineController | company `/api/v1/org/*`（导入 180s，其余 60s；export / import-template 透传文件） |
| 公众号 | ANY `/weixin/{path?}` | WeixinEngineController@proxy | company `/api/v1/weixin/*`（拦掉 callback / member-bind/confirm / domain-verify） |
| 管理员权限 | GET `/admin-perm/domains`、`/admin-perm/catalog` | AdminPermEngineController | 网关本库（perm_domain / menu_template） |
| | ANY `/admin-perm/{path?}` | AdminPermEngineController@proxy | company `/api/v1/admin-perm/*` |
| 员工菜单授权 | GET `/member-menu-grants/catalog` | MemberMenuGrantEngineController | 网关本库（`assignable_to_employee=1`） |
| | ANY `/member-menu-grants/{path?}` | MemberMenuGrantEngineController@proxy | company `/api/v1/member-menu-grants/*` |
| 订单（demo） | GET/POST `/orders`，GET/PUT/DELETE `/orders/{id}` | OrdersEngineController | orders |
| 流程（旧） | GET/POST `/flows/definitions`，POST `/flows/instances` | WorkflowEngineController | workflow |
| 审批流模板 | GET `/approval-flows`、`/current`、`/{id}`；POST `/approval-flows`、`/versions`、`/{id}/enable`；DELETE `/{id}` | ApprovalFlowEngineController | workflow `/api/v1/approval-flows*` |
| 审批运行时 | POST `/approval-runtime/start`；GET `instances/mine` `instances/by-forms` `instances/{id}` `tasks/mine` `tasks/mine/count`；POST `instances/{id}/revoke` `tasks/{id}/actions` `tasks/{id}/read` | ApprovalRuntimeEngineController | workflow `/api/v1/approval-runtime*` |
| 规则 | POST `/rules/evaluate` | RulesEngineController | rules |
| 文件 | POST `/user/avatar` | UserAvatarController | oss 上传 + company `PATCH /api/v1/internal/org/avatar` |
| | POST `/oss/files`；GET `/oss/files/{id}`、`/{id}/raw`；POST `/{id}/temporary-url` `/{id}/restore` `/{id}/purge` `/{id}/thumbnails`；DELETE `/{id}`；GET `/oss/recycle-bin` | OssEngineController | oss `/api/v1/oss/*`（raw 带 `X-Oss-Raw-Token`） |
| 数据工厂 | ANY `/data-factory/{path?}` | DataFactoryEngineController@proxy | datafactory `/api/v1/*`（拦掉 `/internal/*`，超时 120s，加 `X-Operator-Id`） |
| 打印 | ANY `/print-templates/{path?}`、`/print-template-presets/{path?}` | PrintEngineController | print 同路径（透传 `X-System-Id`；export 320s） |
| demo | GET `/demo/orders/{id}`、POST `/demo/orders` | DemoOrderController | 网关本库 MySQL + Mongo + MQTT |

上游 `routes/api.php` 共约 190 条 `Route::`；服务器 `route:list --path=api/v1` 显示 **203 条**（多出的是 overlay 的 ai-generator / docgen / hardsys / mp / plan-center / survey / survey-public / weboffice 等，见 §5.3）。

### 3.4 路由顺序陷阱
- 通配路由 `ANY /weixin/{path?}`（T 组）与公开的 `/weixin/callback` 共存，靠「公开路由先注册」取胜。新增公开 weixin 路由必须写在 `:43-48` 区域，否则会被 T 组的通配吞掉。
- `/system-apps/{sid}/columns/{cid}/publish…` 必须在 `columns/{id}/name` 之前注册（注释在 `:227`）。
- `/companies/me/subscription`（`:87`）必须在 `/companies/{id}`（`:103`）之前。

---

## 4. 鉴权与多租户

### 4.1 Token 机制
- Token 由 **users-service** 签发（Sanctum personal access token，存在 `jdy2_newcube_users`），网关**不签发、不解析**，只做转发 + `/auth/me` 校验。
- 登录两步走：`POST /auth/companies`（账密 → 可登录企业列表）→ `POST /auth/login {username,password,company_id,client}` → `{user_id, company_id, token, token_type}`（`AuthEngineController.php:159-208`）。`client` 上游只允许 `pc|h5`，服务器工作副本里该文件被 overlay 改了 3 行，放行 `miniprogram`。
- **token 绑定单个企业**。「切换企业」= 重新走登录拿新 token，不是改请求头。
- 建企前：`POST /auth/prelogin-session` 签发 company_id=null 的 token，只能访问 IAM 组（`/auth/me`、`/auth/create-enterprise` 等，`routes/api.php:69-79`）。
- 微信：公众号 / 开放平台扫码登录、绑定、成员绑定票据，全部转发 users-service（`AuthEngineController.php` 330 行之后）。
- 校验中间件 `AuthenticateWithUsersServiceToken`（`app/Http/Middleware/AuthenticateWithUsersServiceToken.php`）：
  - 非 remote 模式直接 501（`:32-36`）；没有 `Bearer ` 前缀返回 401（`:39-41`）。
  - `GET {users_url}/api/v1/auth/me`，超时 15s（`:53-55`）；非 200 **原样透传下游状态码和 body**（`:57-61`）。
  - **进程内静态缓存** `self::$meCache`：key 是 sha256(Authorization)，TTL 45 秒，最多 200 条（`:22-24, :43-73`）。只在同一个 php-fpm worker 内有效。
  - 参数 `required`（默认）要求 company_id>0；`optional_company` 只要求 user_id>0（`:79-85`）。
  - 写入 `attributes`：`company_id`、`user_id`、`company_status`（默认 `'active'`）、`username`（`:87-93`）。
- 外部系统（qrstudio 等 iframe）：`POST /external-auth/context {app_code}`（`AuthEngineController.php:257-299` + `app/Domain/ExternalAuth/ExternalAuthService.php`）。复用当前 Bearer，不签发新 token；`config/external-auth.php:14-19` 注册 app → route_key/permission_key；判定方式是「组装后的菜单树里有没有这个 route_key」。企业暂停时返回 403 `COMPANY_SUSPENDED`。

### 4.2 多企业与 X-Company-Id
- **网关忽略客户端传来的 `X-Company-Id`**。company_id 只取自 token（`/auth/me`）。前端在 `form-designer.ts / oss.ts / company-cert.ts` 等处仍会发 `X-Company-Id`，但到网关就被丢弃，转发时由 `ForwardsServiceAuthorization::tenantContextHeaders()` 用 token 里的值重写（`app/Http/Controllers/Concerns/ForwardsServiceAuthorization.php:45-67`）。
- 中间件 `ResolveCompanyContext`（支持 header / auth / both 三种来源，`config/tenant.php:70-80`）和 `MockDesignerAuth` 在 `bootstrap/app.php:23-30` 里注册了别名，但**没有任何路由使用**，属于遗留代码。
- 唯一信任客户端 `X-Company-Id` 的地方：cron 回调 `scheduled-run`（`DataFactoryEngineController.php:80-84`），由 `X-Cron-Secret` 保护。
- 下游微服务**完全信任** `X-Company-Id / X-User-Id`。安全边界只在网关这一层，所以微服务端口绝不能对外暴露（服务器上都绑 127.0.0.1，这是前提条件）。
- `tenantContextHeaders()` 一定会带 `Accept: application/json`。原因见注释 `:49-50`：不带的话，下游 422 会被 Laravel 变成 302 跳转，HTTP 客户端跟随后得到 200「假成功」。新写转发代码一定要带这个头。

### 4.3 租户库（`jdy2_company_<id>`）
- 命名规则：`config('tenant.db_prefix') . company_id`。上游默认 `company_`，服务器 `.env` 设为 `TENANT_DB_PREFIX=jdy2_company_`。MySQL 和 Mongo 用同一个库名（`TenantDatabaseGuard.php:159-170`）。
- **网关不建库，也不连租户库**。建库由 company-service `POST /api/v1/companies/{id}/provision-db` 完成（`app/Services/Tenant/TenantProvisionClient.php:36-45`）；各微服务自己把连接切到租户库（`docs/tenant-database-flow.md` §2.1，`configureMysql` → `tenant_mysql`）。
- `ensure.tenant.db.ready` → `TenantDatabaseGuard::ensureReady()`：
  - `TENANT_DB_ENABLED=false` 时直接放行（`:33-40`）。**服务器就是 false**，所以这一层在线上不生效，租户库要靠注册 / 开企流程或微服务自己建。
  - 开启后的逻辑：缓存 `tenant:db:status:{cid}`；`ready` 缓存 300s；否则调用 provision。可能返回 `TENANT_DB_CREATING`(202) / `TENANT_DB_CREATE_FAILED`(409) / `TENANT_COMPANY_NOT_FOUND`(404) / `TENANT_PROVISION_UNAVAILABLE`(503) / `TENANT_DB_NOT_READY`(409，auto_provision 关闭时) / `TENANT_COMPANY_ID_MISSING`(403)。

### 4.4 菜单 `/users/menu` 的组装（`app/Domain/Menus/MenuAssemblyService.php`）
公式：**平台菜单模板 ∩ 企业启用 ∩ 身份**。
1. 取模板：`platform_menu_template` 中 `status=1 AND menu_type IN (sidebar, cube_parent) AND ui_placement='sidebar'`，按 `sort_order, id` 排序（`:30-36`）。模板表为空时退回硬编码树 `LowCode/UsersEngine/MenuTreeService`（`:38-42, :334-337`）。
2. 企业启用：`GET company /api/v1/internal/company-menu-enable`（带 X-Company-Id）→ `{items:[{route_key,is_enabled}]}`（`:281-329`）。**拿不到数据时**（失败或企业没有启用行），回退为「所有 `audience != platform_operator` 的模板都算启用」（`:56-59`）。
3. 身份：`GET company /api/v1/internal/admin-perm/effective?user_id=` → `permission_level`（super_admin / admin / employee）+ `perm_keys`；如果是 employee，再调 `GET /api/v1/internal/member-menu-grants/effective` → `route_keys`（`:139-225`）。
4. 过滤（`passesIdentityFilter` `:86-119`）：
   - super_admin：全部通过（**包括 `super_admin_only`**）；
   - `visibility_rule` 为 `all_login` / `by_sys_access`：所有人可见；
   - `super_admin_only`：其他人都不可见；
   - `by_admin_perm`（默认）：admin 要求 `perm_key ∈ perm_keys`；employee 要求 `route_key ∈ granted_route_keys`；
   - 身份接口失败（level=null）：只剩 all_login / by_sys_access。
5. 被选中节点的祖先自动补上（`:72-77`）；建树时如果父节点「无 perm_key、无子节点、且不是 all_login/by_sys_access/super_admin_only」就丢弃（`:263-268`）。输出字段只有 `routeKey / i18nKey / icon / children`。
6. **注意**：`platform_operator` 菜单（平台管理）在网关这里**只受「企业启用」控制**。是否只对平台企业启用，取决于 company-service 写入 `company_menu_enable` 的逻辑。
7. overlay 会在响应后**追加**菜单：问卷、写死系统、AI 工具、套餐中心（`Inject*Menu` 中间件，见 §5.3）。所以平台模板表里看不到这些菜单。
8. `isCurrentCompanySuperAdmin()`（`:125-134`）复用同一个身份接口，用于套餐接口鉴权。
9. 管理命令：`php artisan menu:seed-platform`（写 2 个权限域 + 菜单模板，`database/seeders/PlatformMenuTemplateSeeder.php` 共 23 个 route_key）、`menu:sync-enable`（按模板给租户补齐 `company_menu_enable` 缺失行，只 INSERT）。

### 4.5 权限 / 套餐只读拦截
- **企业暂停**：`EnsureCompanyActive`（`app/Http/Middleware/EnsureCompanyActive.php:19-26`），`company_status != 'active'` 时返回 403 `{message, error_code:'COMPANY_SUSPENDED'}`。**只挂在 T 组**，CP 组（含 `/users`、`/companies`、`/plans`）不受影响。
- **套餐到期 / 冻结只读**：`EnforceCompanySubscriptionWriteGuard`
  - 放行：GET/HEAD/OPTIONS、`api/v1/auth*`、`api/v1/platform/*`、`api/v1/companies/me/subscription`（`:74-95`）。
  - 快照：`GET company /api/v1/companies/me/subscription`，缓存 `company_subscription_snapshot:{cid}` 60 秒（file cache）。`is_platform=true` 或 `readonly` 为空时放行（`:52`）。
  - 拦截：403 `{code:'SUBSCRIPTION_EXPIRED', message:'企业套餐已到期/已冻结，当前为只读模式', data:{status,expires_at,grace_ends_at,remaining_days,readonly:true}}`（`:61-71`）。
  - **fail-open**：company-service 不可达或返回非 2xx 时放行，并记 `Log::warning`（`:117-152`）。
- **业务级权限**由网关预检 + 下游执行：
  - 表单设计器写：`denyUnlessFormDesignerMaintain`（company `form-designer/maintain-access` 返回 `access==='edit'`）+ `DesignableSystemAuthorizer`（应用在 `system-apps/designable` 列表里）。
  - 表单数据：`resolvePublishAccessHeaders`（`FormsEngineController.php:571-639`）把栏目发布的 data_scope 转成 `X-Form-Access-Enforce / -Data-Scope / -Created-By-In / -Can-Create / -Can-Read / -Can-Mutate / -Is-Super-Admin` 头，由 forms-service 强制执行。
  - 套餐配置：`PlansEngineController::forward` 要求当前企业超管（`:65-71`）。

---

## 5. 中间件

### 5.1 注册（`bootstrap/app.php:20-31`）
| 别名 / 位置 | 类 | 作用 | 实际使用 |
|---|---|---|---|
| 全局 append | SetLocaleFromAcceptLanguage | 默认 zh_CN；`app.i18n_english_enabled=true` 时识别 en | 全部请求 |
| `users.service.token.auth[:optional_company]` | AuthenticateWithUsersServiceToken | §4.1 | IAM / CP / T |
| `ensure.company.active` | EnsureCompanyActive | 暂停企业 403 | T |
| `ensure.tenant.db.ready` | EnsureTenantDatabaseReady → TenantDatabaseGuard | 租户库就绪 | T（服务器上已关闭） |
| `subscription.write.guard` | EnforceCompanySubscriptionWriteGuard | 到期只读 | CP / T |
| `resolve.company.context` | ResolveCompanyContext | 从 header/auth 解析 company_id | **未使用** |
| `mock.designer.auth` | MockDesignerAuth | 联调用的假用户 | **未使用**（服务器上 `MOCK_DESIGNER_USER_ENABLED=false`） |

### 5.2 执行顺序
- T 组：`api 组（含 overlay 推入的）→ token.auth → company.active → tenant.db.ready → subscription.write.guard → 控制器`。
- overlay 里需要 company_id 的中间件被推到 api 组末尾，并通过 `$router->middlewarePriority` 让它们排在 token.auth 之后（`overlay/.../PlanCenterBridgeServiceProvider.php:56-75`）。注意注释里的坑：**不能**用 `Kernel::appendToMiddlewarePriority`，否则会冲掉其他 Provider 用 `Route::*MiddlewareToGroup` 加进去的中间件。

### 5.3 jdy2 overlay 叠加到网关上的内容（详情由负责 overlay 的同伴整理，这里只列和网关链路相关的部分）
- Provider：`bootstrap/providers.php` 在服务器上多了 `HardsysBridgeServiceProvider`、`AiBridgeServiceProvider`（后者顺带注册 Survey / PlanCenter / Mp / Docgen / WebOffice 等）。
- 新路由：`/ai-generator/*`（含 3 个 SSE stream）、`/docgen/*`、`/hardsys/*`、`/weboffice/*`、`/survey/*`、`/survey-public/*`（throttle 120/分钟）、`/mp/{config,session,wxacode,subscribe}` + `/mp/notify`（`X-Internal-Token`）、`/plan-center/overview`。
- api 组中间件：`InjectSurveyMenu / InjectHardsysMenu / InjectAiToolsMenu / InjectPlanCenterMenu`（改写 `/users/menu` 响应）、`HideAiManagedSystemApps`、`RestrictPlatformPlanWrites`（`/plans` 写操作要求 `is_platform`，**fail-closed** 返回 503，修复了上游「任何企业超管都能改平台套餐」的问题）、`EnforceBridgePlanLock`（普惠智巡锁定的企业只读，并改写 `/companies/me/subscription` 响应，fail-open）。

---

## 6. 统一响应格式与错误码

### 6.1 结论：**没有统一 envelope，绝大多数是「裸 JSON 透传」**
- 转发型控制器的写法基本都是 `response()->json($r->json(), $r->status())`：**下游返回什么，前端就收到什么**，状态码也原样透传。
- 通配代理（org / weixin / data-factory / print / admin-perm / member-menu-grants）用 `response($r->body(), $r->status())`，按原字节透传，并保留 `Content-Type` / `Content-Disposition`（用于下载）。
- 下游返回非 JSON（如 nginx 502 页面）时，`$r->json()` 为 null，前端会收到 `{}` 或空 body，但状态码保留。
- 文档和实际不一致：`openapi/specs/README.md` 声称遵循 `docs/api-standards.md` 的 `code+message+data+request_id` envelope，`docs/gateway-route-map.md` 说「返回统一 envelope」，但这两份 standards / error-codes 文档**在仓库里不存在**，代码里也没有统一包装。

### 6.2 网关自产响应的几种形状
| 场景 | 形状 | HTTP |
|---|---|---|
| 参数校验失败（Laravel 默认） | `{message, errors:{field:[…]}}` | 422 |
| 未登录 / token 无效 | `{message:'缺少或无效的登录凭证'}`，或 users-service 原样的 `{message:'Unauthenticated.'}` | 401 |
| 缺上下文 | `{code:'MISSING_AUTH_CONTEXT', message}` 或 `{message:'缺少登录信息'}`（两种写法并存） | 401 |
| local 模式不支持 | `{code:'REMOTE_MODE_REQUIRED', message}` 或只有 `{message}` | 501 |
| 企业暂停 | `{message, error_code:'COMPANY_SUSPENDED'}`（**字段名是 error_code，不是 code**） | 403 |
| 套餐只读 | `{code:'SUBSCRIPTION_EXPIRED', message, data:{…}}` | 403 |
| 租户库 | `{code:'TENANT_*', message, company_id, data:{tenant_database:{mysql,mongodb}}}` | 202/403/404/409/503 |
| 外部系统 | `{code:'EXTERNAL_APP_NOT_REGISTERED'\|'EXTERNAL_APP_FORBIDDEN', message}` | 403 |
| 平台写限制（overlay） | `{code:'PLATFORM_ONLY', message}` | 401/403/503 |
| 仪表盘 | `{code:'AGGREGATE_CATEGORY_LIMIT_EXCEEDED', …}` 等 | 4xx |
| 未捕获异常（含下游连不上的 `ConnectionException`） | Laravel 默认 500；**服务器 `APP_DEBUG=true`，会返回带堆栈的 JSON** | 500 |
| 成功 | 下游原样；网关自组的有 `{menus:[…]}`、`{items:[…]}`、`{app_code, allowed, …}`；`/plans` 列表强制为数组 | 200/201 |

- 文案：`lang/zh_CN/api.php`、`lang/en/api.php`（`missing_auth_context / remote_mode_required / forbidden / external_app_*` 等）；大部分中文文案直接用 `\u{…}` 写死在控制器里，没有走 lang 文件。

### 6.3 日志
- `LOG_CHANNEL=daily`（服务器），级别 debug，文件 `storage/logs/laravel-YYYY-MM-DD.log`（默认保留 14 天）。
- 网关只在少数地方打结构化日志（事件名就是 message）：`menu_assembly.*`（身份 / 启用接口失败）、`tenant.db.ensure_result`、`tenant.provision.call_failed`、`subscription write guard: upstream …`、`plans_gateway.*`、`external_auth.me_failed`、`cron.callback.rejected`、`dashboard.runtime_query.*`、`system_column.delete_push_task_stop_*`、`nacos.config.*`。
- **没有访问日志 / 下游调用耗时 / request_id**。排查一个请求需要同时看 nginx access log、网关日志和对应微服务的日志。

---

## 7. 数据模型（网关自有库 `jdy2_newcube`）

| 表 | 迁移 | 用途 | 是否在用 |
|---|---|---|---|
| `platform_menu_template` | `2026_07_09_160100_*` + `2026_08_03_150000_add_basic_settings_qr_code_*` | 平台菜单模板：`parent_id, route_key(uk), title, i18n_key, icon, sort_order, menu_type(sidebar/header/cube_parent), perm_key, domain(cloud/basic), visibility_rule(all_login/super_admin_only/by_admin_perm/by_sys_access), ui_placement, assignable_to_employee, audience(all/platform_operator), status` | **核心** |
| `platform_perm_domain` | `2026_07_09_160000_*` | 管理员权限页签：`domain_key(cloud/basic), name, icon, sort_order, status` | 核心 |
| `users / password_reset_tokens / sessions / cache / jobs` | Laravel 默认 `0001_*` | 网关不用（真实用户在 users-service） | 否 |
| `companies, orders, roles, oss_files, demo_orders` | `2025_03_*`、`2026_04_*` | 只在 local 模式下由 `app/LowCode/*` 使用 | 否（remote 下全部转发） |
| Mongo `demo_order_lines` | `app/Models/Mongo/DemoOrderLine.php` | demo | 否 |

- Model：`app/Models/PlatformMenuTemplate.php`、`PlatformPermDomain.php` 是唯一在用的模型。
- 其他域的数据都在各微服务库：`jdy2_newcube_{users,company,forms,workflow,rules,print,data_factory}`，租户业务数据在 `jdy2_company_<id>`（MySQL + Mongo 同名）。
- 缓存（`CACHE_STORE=file`）里的键：`company_subscription_snapshot:{cid}`(60s)、`tenant:db:status:{cid}`(300s)、OCR token、`metadata:entities:v1`。另有进程内静态 `$meCache`(45s)。

---

## 8. 问题 / 技术债（按严重程度）

1. **[高危] 平台管理接口没有平台身份校验**：`/platform/customers*`（含 `suspend / restore / change-plan / extend-period`）、`/platform/contracts*` 只挂了 CP 组（登录即可）。控制器转发到 company-service 时**不带任何身份头**（如 `PlatformCustomersEngineController.php:158-161, :416-419`），company-service 对应路由（`services/company-service/routes/api.php:54-95`）也没有中间件。结果是**任何企业的任何登录用户都可以暂停或改套餐任意企业、读取全部客户和合同**。前端只是把菜单藏起来了。（`/company-cert/*/approve` 会带身份头，由下游判断，不在此列。）
2. **[高危] `DELETE/PUT /companies/{id}` 能操作任意企业**：`CompanysEngineController::destroy`（`:146-152`）不带任何头，company-service 的 `destroy` 直接执行 `cancel($id)`。
3. **[高危] OSS 按 id 操作跨租户越权**：`/oss/files/{id}` 的 show / raw / temporary-url / delete / restore / purge / thumbnails 转发时都不带 company_id（`OssEngineController.php:140-310`），oss-service 也不校验归属，只有上传和回收站列表带 `enterprise_id`。文件 id 是自增整数，可以遍历。
4. **[中] 表单数据权限可以绕过**：`resolvePublishAccessHeaders` 在请求没带 `system_id + column_id` 时直接返回 null，不下发强制头（`FormsEngineController.php:577-581`，注释写的是「兼容旧调用」）。客户端只要不传这两个参数，就跳过了栏目发布的 data_scope。是否真的能越权，取决于 forms-service 在没有 `X-Form-Access-Enforce` 时的默认行为，**需要和负责 forms 的同伴核实**。
5. **[中] 服务器 `APP_ENV=local` + `APP_DEBUG=true`**：500 会返回堆栈（暴露内部 URL 和路径），并且 `POST /tenant-tests/provision-fixed`（无鉴权）已注册。`.env` 里 `ATOMIC_*_URL` 有重复键。
6. **[中] 多处 fail-open**：订阅只读守卫和 overlay 桥锁在 company-service / 桥不可达时都放行；菜单的企业启用接口失败时，所有非平台菜单都会显示。
7. **[中] 鉴权缓存不一致**：`$meCache` 按 php-fpm worker 各自缓存 45 秒，登出、改密、企业被暂停之后，最长 45 秒内旧 token 在部分 worker 上仍然有效；订阅快照还有 60 秒缓存。
8. **[中] `/internal/platform-menu-templates` 公开且无口令**（只读模板，会泄露菜单结构）；company-service 的 `/internal/*` 也只靠「只监听 127.0.0.1」来保护。
9. **[低] 没有统一响应格式、错误字段名不一致**（`code` 和 `error_code` 都有）、文档和实现不符（envelope、api-standards / error-codes 文档不存在）；下游连接异常大多没有 try/catch，直接 500。
10. **[低] 仪表盘取数在网关内存里聚合**：表单数据集最多 100 条 × 200 页 = 2 万行，数据工厂上限 5 万行全量拉进 PHP 再过滤 / 排序（`DashboardRuntimeQueryController.php:23-37, :2506, :2584`），大表会又慢又占内存；这一个文件 4112 行。
11. **[低] 死代码 / 遗留**：local 模式与 `app/LowCode/*`、`ResolveCompanyContext`、`MockDesignerAuth`、Nacos / MQTT 客户端、`config/microservices.php`、demo 订单 / 编排、`atomic.company_timeout` 等未定义的配置键、`ATOMIC_CRONTAB_URL` 的默认值指向现网域名。
12. **[低] 下游 timeout 写在各个控制器里**（5 / 10 / 15 / 20 / 30 / 60 / 120 / 180 / 320 秒），没有重试，没有熔断。
13. **[低] `oss.raw_token` 有硬编码默认值**（`config/oss.php:8`），生产环境必须在 `.env` 里覆盖（是否已覆盖待核实，本次没有读取密钥值）。

---

## 9. 关键文件速查（路径:行号）

| 关注点 | 位置 |
|---|---|
| 全部路由 | `routes/api.php:39-352`（公开 41-66，IAM 69-79，external-auth 82，CP 85-174，T 177-346，联调 349-351） |
| 中间件别名 | `bootstrap/app.php:20-31` |
| Token 校验 + me 缓存 | `app/Http/Middleware/AuthenticateWithUsersServiceToken.php:22-24, 30-96` |
| 订阅只读守卫 | `app/Http/Middleware/EnforceCompanySubscriptionWriteGuard.php:35-153` |
| 企业暂停 | `app/Http/Middleware/EnsureCompanyActive.php:17-29` |
| 租户库守卫 | `app/Http/Middleware/EnsureTenantDatabaseReady.php:22-40`、`app/Services/Tenant/TenantDatabaseGuard.php:30-170`、`TenantProvisionClient.php:36` |
| 下游头构造 | `app/Http/Controllers/Concerns/ForwardsServiceAuthorization.php:15-67` |
| 下游地址 | `config/atomic.php:9-42`；租户配置 `config/tenant.php:14-95`；外部 app 注册 `config/external-auth.php:14-19` |
| 菜单组装 | `app/Domain/Menus/MenuAssemblyService.php:23-81`（主流程）、`86-119`（身份过滤）、`139-225`（身份接口）、`281-329`（启用接口） |
| 菜单入口 | `app/Http/Controllers/Api/V1/UsersEngineController.php:38-46` |
| 登录 / 外部认证 | `AuthEngineController.php:159-208, 257-299`；`app/Domain/ExternalAuth/ExternalAuthService.php:35-154` |
| 表单权限头 | `FormsEngineController.php:525-545`（maintain）、`571-639`（publish access）、`641-671`（formsClient） |
| 设计权限 | `app/Services/SystemApps/DesignableSystemAuthorizer.php:16-61`；`SystemColumnsEngineController.php:363-428` |
| 通配代理模板 | `OrgEngineController.php:20-92`、`DataFactoryEngineController.php:21-61`、`PrintEngineController.php:33-108`、`WeixinEngineController.php:20-80` |
| cron 回调 | `DataFactoryEngineController.php:66-90`、`app/Support/DataFactoryCronCallbackGuard.php` |
| 套餐 / 客户 | `PlansEngineController.php:63-120`；`PlatformCustomersEngineController.php:29, 141-164, 201-325, 399-466, 484-504` |
| OSS | `OssEngineController.php:22-58`（上传带 enterprise_id）、`140-310`（按 id 操作） |
| 菜单模板表 / 种子 | `database/migrations/2026_07_09_160100_create_platform_menu_template_table.php`、`database/seeders/PlatformMenuTemplateSeeder.php`、`app/Console/Commands/Menu*Command.php` |
| 上游文档 | `newcube/AGENTS.md`、`docs/gateway-route-map.md`、`docs/tenant-database-flow.md`、`openapi/specs/gateway.v1.json`（110 个 path，前端 SDK 的契约来源） |

---

## 10. 改需求速查

| 我要… | 怎么做 |
|---|---|
| 加一个转发到已有微服务的接口 | 在 `routes/api.php` 对应组（租户业务放 T，平台主数据放 CP）加路由 → 在同域 `*EngineController` 里照现有方法写；**必须用 `tenantContextHeaders()`**（带 Accept: json + X-Company-Id / X-User-Id），需要用户 token 的再合并 `authorizationHeaders()`。不要从客户端头或 body 读 company_id。 |
| 整个前缀透传到新微服务 | 抄 `OrgEngineController::proxy`（ANY + `{path?}` + 透传 query / 文件头）；在 `config/atomic.php` 加 `xxx_url`；屏蔽 `/internal/*`（参考 DataFactory `:26-29`）。jdy2 的约定是**用 overlay Provider 注册**（参考 `overlay/newcube/backend/app/Providers/SurveyBridgeServiceProvider.php`），不改上游 routes，以免 `update.sh` 的 reset 把改动冲掉。 |
| 加一个侧栏菜单 | 正规做法：`platform_menu_template` 加行（seeder 或迁移，route_key 要和前端 routeKey 一致）→ `php artisan menu:sync-enable` 给企业补启用行 → 按 visibility_rule / perm_key 决定谁能看到。jdy2 做法：overlay `Inject*Menu` 中间件改写 `/users/menu` 响应。 |
| 新的管理员权限点 | 模板行填 `perm_key + domain(cloud/basic)`，管理员权限页的 `/admin-perm/catalog` 会自动带出；如果员工也可以被授权，设 `assignable_to_employee=1`。 |
| 限制只有平台企业能调 | 网关目前没有现成的中间件，可以参考 overlay `RestrictPlatformPlanWrites`（读订阅快照的 `is_platform`）。**平台客户 / 合同 / 企业 CRUD 应该补上这个限制**（见 §8 第 1、2 条）。 |
| 写操作需要受套餐只读控制 | 放进带 `subscription.write.guard` 的组即可；要豁免就改 `shouldSkip()`（`EnforceCompanySubscriptionWriteGuard.php:74-95`）。 |
| 外部系统（iframe）复用登录 | 在 `config/external-auth.php` 注册 `app_code → route_key, permission_key`，对方调 `POST /api/v1/external-auth/context`。 |
| 前端统一错误处理 | 同时兼容 `code` 和 `error_code`；401 → 重新登录；403 + `SUBSCRIPTION_EXPIRED` → 只读提示；403 + `COMPANY_SUSPENDED` → 暂停页；422 → `errors`；其余直接显示 `message`。 |
| 本地调试 | 必须 `ATOMIC_MODE=remote`，并配好 users / company 等 URL。local 模式下登录直接返回 501。 |
| 排查「菜单少了」 | 依次看：模板 status / ui_placement → company `internal/company-menu-enable` → `internal/admin-perm/effective` 的 permission_level → 员工的 member-menu-grants → 网关日志里的 `menu_assembly.*` → overlay 注入。 |
| 排查「写操作 403」 | 看 body 里的 `code`：`SUBSCRIPTION_EXPIRED`（订阅或桥锁，60 秒缓存）/ `PLATFORM_ONLY` / `error_code: COMPANY_SUSPENDED` / 下游业务 403（设计权限、发布权限）。 |
