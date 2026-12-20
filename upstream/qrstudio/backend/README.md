# QRStudio Backend

独立二维码服务后端。嵌入津点云管理配置、签发短码，并提供公开扫码入口。

- Spring Boot 3 + JDK 17
- MyBatis-Plus + Flyway + MySQL
- 默认端口 `18080`

生产扫码域名示例：`https://qrcode.jdyclouds.com`

## 功能

- **配置管理**：入口码 / 字段码的列表、统计、详情、校验、增删改、启停、预览
- **认证**：复用津点云 Bearer Token，经统一外部认证校验入口权限（`app_code: qrstudio`），不建 Session / Cookie
- **CUBE 代理**：系统、表单、字段、业务数据，供配置页选择
- **签码**：随机短码 + 二维码图片；字段码保存后后台预热，打印时按记录查现成码
- **公开扫码**：`GET /q/{shortCode}`。跳转用途 302；停用 / 过期 / 异常 / 失效返回手机结果页
- **日志**：扫码日志、配置操作日志（分页）
- **资源回调**：津点云删除系统 / 表单 / 字段后通知本服务，用于依赖失效处理

码只有两种：

| 类型 | `generationMode` | 用途 |
|------|------------------|------|
| 入口码 | `entry` | 系统入口、表单编辑、数据列表、跳转；查看单条按绑定记录各签一张 |
| 字段码 | `field` | 挂表单字段，给津点云打印模板使用 |

## 架构

```text
津点云宿主 / 打印模板
        │  Bearer + X-Company-Id + X-User-Id
        ▼
   QRStudio 后端  (/api/v1)
        │
        ├── QRStudio 主库 qrstudio_registry（QR_DB_*）
        ├── 津点云企业库 company_{id} 中的 qr_ 表（QR_TENANT_DB_*，动态数据源）
        └── 津点云网关（CUBE / 统一外部认证）

手机扫码 ──► GET /q/{shortCode} ──► 302 或结果页
```

## 数据库分层

主库独立，租户数据共用津点云企业库：

```text
QRStudio 主库 qrstudio_registry
        │  qr_tenant.database_name = company_{companyId}
        ▼
津点云租户库 company_{companyId}
        ├── 津点云原有表（QRStudio 不读写、不修改）
        └── QRStudio 的 qr_ 表
```

- 主库：本地在本机 MySQL，线上在二维码服务器；账号 `QR_DB_URL` / `QR_DB_USERNAME` / `QR_DB_PASSWORD`
- 租户库：本地、测试、线上一律使用津点云已创建的 `company_{companyId}`；账号 `QR_TENANT_DB_URL_TEMPLATE` / `QR_TENANT_DB_USERNAME` / `QR_TENANT_DB_PASSWORD`
- 库名规则固定为 `company_{companyId}`，不可配置；不再使用独立的 `qr_company_{companyId}`
- QRStudio 迁移历史记在租户库的 `qr_flyway_schema_history`，与津点云的 `flyway_schema_history` 完全隔离

## 首次进入自动初始化租户表

认证成功并确认具备二维码应用权限后，QRStudio 用认证上下文里的真实 `companyId`（不取 `X-Company-Id`）检查主库 `qr_tenant`：

- `provision_status=ready` 且登记库名已是 `company_{companyId}`：直接继续处理业务请求
- 记录不存在、`failed`、或登记的仍是历史独立库：连接已有的 `company_{companyId}`，执行 QRStudio 租户迁移创建缺失的 `qr_` 表，成功后登记 `database_name=company_{companyId}` 与 `ready`

QRStudio 不创建津点云企业，不执行 `CREATE DATABASE` / `DROP DATABASE`，也不修改或删除津点云原有表。企业库不存在或连不上时返回明确错误码：

| 错误码 | 含义 |
|--------|------|
| `TENANT_DATABASE_MISSING` | `company_{companyId}` 不存在，需先在津点云确认企业已创建 |
| `TENANT_DATABASE_UNREACHABLE` | 库存在但连不上，检查内网连通性与租户库账号 |
| `TENANT_PROVISION_FAILED` | 迁移失败，详见 `qr_tenant.provision_error` |
| `TENANT_PROVISION_IN_PROGRESS` | 其它请求正在初始化，稍后重试 |

历史遗留的 `qr_company_*` 库不会被自动迁移数据或清理，代码只切换连接目标；是否处理旧库另行决定。

线上部署前提：二维码服务器能通过内网访问津点云 MySQL、端口可达，且租户库账号在 `company_*` 中有创建与维护 `qr_` 表的权限。

管理端请求需带：

- `Authorization: Bearer <津点云 Token>`
- `X-Company-Id`
- `X-User-Id`（有则带上）

公开扫码 `/q/**`、健康检查、扫码预览页不走管理端鉴权。

## 接口概览

前缀 `/api/v1`，路径与 `frontend/js/api.js` 对齐。

| 模块 | 路径 | 说明 |
|------|------|------|
| 认证 | `POST /auth/bootstrap` | 进门：校验 Token 与入口权限 |
| 认证 | `GET /auth/me` | 当前用户 |
| 认证 | `POST /auth/logout` | 清理本服务侧身份缓存 |
| 宿主 | `GET /context` | 企业上下文 |
| 宿主 | `GET /me/permissions` | 页面按钮权限 |
| CUBE | `GET /cube/systems` | 系统列表 |
| CUBE | `GET /cube/systems/{systemId}/forms` | 表单列表 |
| CUBE | `GET /cube/forms/{formId}/fields` | 字段列表（`formId` 为 `column_id`，需 `systemId`） |
| CUBE | `POST /cube/forms/{formId}/records/query` | 业务数据 |
| 配置 | `GET/POST /qr-configs` | 列表 / 新建 |
| 配置 | `GET/PUT/DELETE /qr-configs/{id}` | 详情 / 修改 / 删除 |
| 配置 | `POST /qr-configs/revalidate` | 列表页按配置 ID 异步复检 CUBE 依赖；资源缺失写 abnormal |
| 配置 | `POST /qr-configs/{id}/enable\|disable` | 启停 |
| 配置 | `POST /qr-configs/validate` | 保存前校验 |
| 配置 | `POST /qr-configs/{id}/preview` | 入口码预览载荷 |
| 配置 | `POST /qr-configs/{id}/preview-batch` | 查看单条批量预览 |
| 打印 | `POST /qr-configs/{id}/print-payloads` | 津点云打印查字段码（与 `field-codes/issue-batch` 相同） |
| 实例 | `GET /qr-configs/{id}/qr-codes` | 配置下已签发的码 |
| 日志 | `GET /qr-configs/{id}/scan-logs` | 扫码日志 |
| 日志 | `GET /qr-configs/{id}/config-logs` | 配置记录 |
| 公开 | `GET /q/{shortCode}` | 扫码解析 |
| 公开 | `GET /q/{shortCode}/image` | 二维码 PNG |
| 探活 | `GET /actuator/health` | 健康检查 |

打印查码时：已有有效码直接返回；缺失的入队后台签发，本次返回 `ready: false`、`errorCode: QR_LOADING`，打印侧应重试，不要当无码跳过。

## 配置

仓库默认 `src/main/resources/application.yml`。本机覆盖复制：

```text
application-local.yml.example → application-local.yml
```

`application-local.yml` 已 gitignore，不要提交密码和 Token。

生产务必覆盖：

| 配置 | 说明 |
|------|------|
| `qrstudio.auth.enabled` | `true` |
| `qrstudio.cube.enabled` / `base-url` | 津点云网关根地址，不要带 `/api` |
| `qrstudio.scan.public-base-url` | 二维码短链前缀，如 `https://qrcode.jdyclouds.com` |
| `qrstudio.mobile-h5.origin` / `deploy-path` | 入口码扫码后的移动 H5 地址，与短链域名分开 |
| `qrstudio.cors.allowed-origins` | 二维码前端 Origin、津点云前端 Origin（打印会直调本 API） |
| `QR_TENANT_DB_URL_TEMPLATE` | 津点云 MySQL 内网地址，`%s` 为库名占位 |
| `QR_TENANT_DB_USERNAME` / `QR_TENANT_DB_PASSWORD` | 租户库账号，需能在 `company_*` 建维护 `qr_` 表 |

数据库：

- 主库 `qrstudio_registry`：Flyway 自动迁移，账号 `QR_DB_URL` / `QR_DB_USERNAME` / `QR_DB_PASSWORD`
- 租户库 `company_{id}`：津点云已有库，QRStudio 只维护其中的 `qr_` 表

租户库连接串不得带 `createDatabaseIfNotExist=true`，启动时会直接报错：企业库必须由津点云创建。

```text
# 本地
QR_TENANT_DB_URL_TEMPLATE=jdbc:mysql://127.0.0.1:3306/%s
# 线上
QR_TENANT_DB_URL_TEMPLATE=jdbc:mysql://<津点云MySQL内网地址>:3306/%s
```

## 本地启动

本机若默认 `java` 仍是 8，请先指定 JDK 17。推荐用仓库自带的 Maven Wrapper：

```powershell
$env:JAVA_HOME="D:\JDK-17"
$env:Path="$env:JAVA_HOME\bin;$env:Path"
cd D:\qrstudio\backend
.\mvnw.cmd spring-boot:run
```

本地不需要手动开通企业库：本机津点云已有 `company_1`、`company_4` 等库，首次认证通过后 QRStudio 会自动在其中建好 `qr_` 表。若日志出现 `TENANT_DATABASE_MISSING`，先确认津点云本地已创建该企业。

## 冒烟检查

```powershell
curl http://127.0.0.1:18080/actuator/health
curl -H "X-Company-Id: 1" http://127.0.0.1:18080/api/v1/qr-configs
curl http://127.0.0.1:18080/scan-preview/disabled
curl http://127.0.0.1:18080/q/demo
```

预期：

- `/actuator/health` → `{"status":"UP"}`
- `/api/v1/qr-configs` → 分页结构（空库时 `items: []`）
- `/scan-preview/disabled` → 手机端「配置已停用」HTML
- `/q/demo` → 404 结果页（短码不存在）

浏览器提示「拒绝连接」时，说明后端未启动或未监听 `18080`。

## 打包

建议按以下顺序发布，确保 JAR 内容与 Git 提交号一致：

1. 在仓库根目录检查改动，并确认没有把密码、Token 或本地配置加入提交：

```powershell
cd D:\qrstudio
git status
git diff --check
```

2. 提交并推送本次代码：

```powershell
git add <本次要提交的文件>
git commit -m "描述本次修改"
git push
```

3. 推送成功后，在 `backend/` 目录执行打包脚本：

```powershell
cd D:\qrstudio\backend
.\package-release.ps1
```

脚本使用 Maven Wrapper 打包，并按「构建时间 + Git 提交短号」生成版本 JAR，例如：

```text
target/releases/qrstudio-20260818-101530-a1b2c3d.jar
```

其中 Git 提交短号对应刚刚推送的代码。脚本默认跳过测试；`target/releases/` 不提交到 Git。

## 与前端联调

复制 `frontend/js/config.local.js.example` → `frontend/js/config.local.js`（不提交），`apiBaseUrl` 指向本机后端：

```js
export const config = {
  apiBaseUrl: "http://127.0.0.1:18080/api/v1",
  companyId: 1,
  timeout: 15000
};
```

跨机时 CORS 需写入实际前端 Origin（`127.0.0.1` 与 `localhost` 不同源）。

## 已知限制

- 入口码已跳转系统入口、新建、查看单条；字段码、列表、编辑单条仍返回「业务跳转准备中」
- 未登录扫码尚未 302 到宿主登录页（需配置登录地址）
- 表单停用、无权限的扫码校验尚未完整接入

细则见 `frontend/VALIDATION_RULES.md` §13。
