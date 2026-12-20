# H5 与微信服务号登录流程文档

> 版本 1.3 · 2026-09-02
> 覆盖两个手机端场景的登录全流程、接口清单、时序说明与架构约束。
> 1.2：登录签发不再删除该用户其它 Token，PC / H5 / 服务号可同时在线；Token `name` 记录端标识（`auth:pc` / `auth:h5` / `auth:wechat_oa`）。
> 1.3：Token 默认 30 天过期；每用户最多 20 条，超出删除最旧的。

---

## 目录

1. [场景总览](#1-场景总览)
2. [术语与数据约定](#2-术语与数据约定)
3. [接口清单（一览表）](#3-接口清单一览表)
4. [场景一：普通浏览器 H5 — 手机号 + 密码登录](#4-场景一普通浏览器-h5--手机号--密码登录)
5. [场景二：微信服务号菜单 H5 — OA OAuth 登录](#5-场景二微信服务号菜单-h5--oa-oauth-登录)
6. [Token 管理与会话策略](#6-token-管理与会话策略)
7. [微信身份存储架构](#7-微信身份存储架构)
8. [company-service 内部接口](#8-company-service-内部接口)
9. [错误码与异常场景](#9-错误码与异常场景)
10. [流程图（文本）](#10-流程图文本)

---

## 1. 场景总览

| 场景 | 入口 | 登录方式 | 是否需要微信授权 |
|------|------|----------|------------------|
| 普通浏览器 H5 | 用户在手机浏览器中打开 H5 页面 | 手机号 + 密码 | 否 |
| 微信服务号菜单 H5 | 用户在企业微信服务号菜单中打开链接 | 微信 OA OAuth 静默授权 + 首次绑定 | 是 |

两个场景最终都会获得一个 **Sanctum Bearer Token**，H5 前端将其存入 `localStorage`，后续所有 API 请求通过 `Authorization: Bearer {token}` 携带。

---

## 2. 术语与数据约定

| 术语 | 说明 |
|------|------|
| **company_id (cid)** | 企业ID，H5 页面 URL 通常以 `?cid=123` 的形式携带 |
| **openid** | 微信用户在某一公众号下的唯一标识，不同公众号 openid 不同 |
| **unionid** | 微信开放平台下的跨应用唯一标识，仅当公众号绑定了开放平台时才会返回 |
| **bind_ticket** | OA 登录流程中，openid 未绑定用户时签发的一次性绑定凭证（UUID，300秒有效） |
| **weixin_member_bind** | 租户库中的企业服务号 openid 绑定表，按 company_id 隔离 |
| **users.wechat_unionid** | users 主表中存储的平台级开放平台 unionid（PC 扫码登录用），与企业 OA 绑定无关 |

### 关键约束

- **单会话策略**：用户登录成功时删除所有旧 Token 再签发新 Token
- **Token 存储**：前端存在 `localStorage`，无自动过期（`sanctum.expiration = null`）
- **Token 失效时机**：重新登录、修改密码、调用 logout、清除浏览器缓存
- **Token 失效后恢复**：普通浏览器需重新输入手机号密码；微信内浏览器会重新静默授权

---

## 3. 接口清单（一览表）

### 3.1 网关公开接口（无需 Token）

| # | 方法 | 路径 | 场景 | 说明 |
|---|------|------|------|------|
| 1 | POST | `/api/v1/auth/companies` | 密码登录 | 验证手机号+密码，返回可登录企业列表 |
| 2 | POST | `/api/v1/auth/login` | 密码登录 | 选定企业后签发 Token |
| 3 | POST | `/api/v1/auth/wechat/authorize-url` | OA登录 | 生成微信网页授权跳转链接 |
| 4 | POST | `/api/v1/auth/wechat/oa-login` | OA登录 | 用 OAuth code 静默登录或获取 bind_ticket |
| 5 | POST | `/api/v1/auth/wechat/oa-bindlogin` | OA登录 | 用 bind_ticket + 手机号密码完成绑定并登录 |

### 3.2 网关已认证接口（需 Token）

| # | 方法 | 路径 | 说明 |
|---|------|------|------|
| 6 | GET | `/api/v1/auth/me` | 获取当前用户与企业上下文 |
| 7 | POST | `/api/v1/auth/logout` | 退出登录，删除当前 Token |

### 3.3 company-service 内部接口（服务间调用，不经过网关）

| # | 方法 | 路径 | 请求头 | 说明 |
|---|------|------|--------|------|
| 8 | GET | `/api/v1/internal/weixin-credentials` | X-Company-Id | 获取企业公众号 AppID/Secret |
| 9 | GET | `/api/v1/internal/weixin-member-bind/find-by-openid` | X-Company-Id | 按 openid 在租户库查找已绑定用户 |
| 10 | POST | `/api/v1/internal/weixin-member-bind/bind` | X-Company-Id | 将 openid 绑定到平台用户 |

---

## 4. 场景一：普通浏览器 H5 — 手机号 + 密码登录

### 4.1 流程步骤

```text
用户打开 H5 页面（URL 带 ?cid=123）
  |
  +-- localStorage 有 Token?
  |    +-- 是 -> 调用 GET /auth/me 验证
  |    |         +-- 200 -> 直接进入应用
  |    |         +-- 401 -> Token 失效，清除，走下方流程
  |    +-- 否 -> 显示登录页
  |
  v
步骤1: 用户输入手机号 + 密码
  |
  v
步骤2: POST /api/v1/auth/companies
  请求: { "username": "13800138000", "password": "abc123" }
  响应: { "user_id": 42, "companies": [...], "suspended_companies": [...] }
  |
  +-- companies 为空且 suspended_companies 不为空 -> 显示"所有企业已被关停"提示
  +-- companies 仅一条且 URL 中有匹配的 cid -> 自动选择，进入步骤3
  +-- companies 多条 -> 显示企业选择列表
  |
  v
步骤3: POST /api/v1/auth/login
  请求: { "username": "13800138000", "password": "abc123", "company_id": 123, "client": "h5" }
  响应: { "user_id": 42, "company_id": 123, "token": "1|abc...", "token_type": "Bearer" }
  |
  v
步骤4: 前端将 token 存入 localStorage，进入应用
```

### 4.2 接口调用顺序

| 步骤 | 时机 | 接口 | 必需 |
|------|------|------|------|
| 0 | 页面加载时检查已有 Token | `GET /api/v1/auth/me` | 有 Token 时 |
| 1 | 用户提交手机号密码 | `POST /api/v1/auth/companies` | 是 |
| 2 | 选择企业后 | `POST /api/v1/auth/login` | 是 |

### 4.3 接口详情

#### POST /api/v1/auth/companies

**用途**：验证用户凭据，获取可登录企业列表。

| 请求字段 | 类型 | 必填 | 说明 |
|----------|------|------|------|
| username | string | 是 | 手机号（作为登录账号） |
| password | string | 是 | 登录密码 |

**成功响应 200**：

```json
{
  "user_id": 42,
  "companies": [
    { "company_id": 123, "company_name": "示例科技有限公司" }
  ],
  "suspended_companies": [
    { "company_id": 456, "company_name": "已关停企业" }
  ]
}
```

#### POST /api/v1/auth/login

**用途**：选定企业后签发 Token。

| 请求字段 | 类型 | 必填 | 说明 |
|----------|------|------|------|
| username | string | 是 | 手机号 |
| password | string | 是 | 登录密码 |
| company_id | integer | 是 | 选择的企业ID |
| client | string | 否 | 端标识：`pc` 或 `h5`。H5 建议传 `h5`；未传时按 User-Agent 猜测（手机/微信内置浏览器视为 `h5`，否则 `pc`） |

**成功响应 200**：

```json
{
  "user_id": 42,
  "company_id": 123,
  "token": "1|aBcDeFgHiJkLmNoPqRsTuVwXyZ123456",
  "token_type": "Bearer",
  "must_change_password": false
}
```

---

## 5. 场景二：微信服务号菜单 H5 — OA OAuth 登录

### 5.1 前置条件

- 企业已在平台管理后台配置微信服务号（AppID、Secret、域名白名单）
- 服务号菜单链接格式：`https://h5.example.com/app?cid=123`
- 用户在**微信内置浏览器**中打开该链接

### 5.2 流程步骤

```text
用户点击微信服务号菜单链接（URL 带 ?cid=123）
  |
  +-- localStorage 有 Token?
  |    +-- 是 -> 调用 GET /auth/me 验证
  |    |         +-- 200 -> 直接进入应用（无感登录）
  |    |         +-- 401 -> Token 失效，清除，走下方流程
  |    +-- 否 -> 需要微信授权
  |
  v
步骤1: POST /api/v1/auth/wechat/authorize-url
  请求: { "company_id": 123, "redirect_uri": "https://h5.example.com/app?cid=123" }
  响应: { "authorize_url": "https://open.weixin.qq.com/...", ... }
  |
  v
步骤2: 前端跳转 -> location.href = authorize_url
  | 微信浏览器自动完成静默授权（snsapi_base，用户无感知）
  | 微信回调到 redirect_uri 并附带 ?code=xxx
  v
步骤3: POST /api/v1/auth/wechat/oa-login
  请求: { "company_id": 123, "code": "0614YUFa1PjPeD0jI6Ga1ycUW034YUFq" }
  |
  +-- 响应 A: bound=true（已绑定用户）
  |    -> 前端存 Token，进入应用
  |
  +-- 响应 B: bound=false（首次使用，未绑定）
       -> 前端显示绑定页面
  |
  v
步骤4（仅首次）: 用户输入手机号 + 密码
  |
  v
步骤5: POST /api/v1/auth/wechat/oa-bindlogin
  请求: { "company_id": 123, "bind_ticket": "550e8400-...", "mobile": "13800138000", "password": "abc123" }
  响应: { "bound": true, "token": "1|abc...", ... }
  |
  v
前端存 Token，进入应用
（后续再次从服务号进入时，步骤3即返回 bound=true，实现无感登录）
```

### 5.3 接口调用顺序

| 步骤 | 时机 | 接口 | 必需 |
|------|------|------|------|
| 0 | 页面加载时检查已有 Token | `GET /api/v1/auth/me` | 有 Token 时 |
| 1 | Token 无效或不存在时 | `POST /api/v1/auth/wechat/authorize-url` | 是 |
| 2 | 前端跳转到微信授权 | （浏览器 302，非 API 调用） | -- |
| 3 | 微信回调后提取 code | `POST /api/v1/auth/wechat/oa-login` | 是 |
| 4 | 仅当 bound=false 时 | `POST /api/v1/auth/wechat/oa-bindlogin` | 首次 |

### 5.4 接口详情

#### POST /api/v1/auth/wechat/authorize-url

**用途**：根据企业ID生成微信网页授权跳转链接。

| 请求字段 | 类型 | 必填 | 说明 |
|----------|------|------|------|
| company_id | integer | 是 | 企业ID（从 URL 的 cid 参数获取） |
| redirect_uri | string | 是 | 授权回调地址 |
| scope | string | 否 | snsapi_base（默认，静默）/ snsapi_userinfo（需用户确认） |
| state | string | 否 | 自定义透传参数 |

**成功响应 200**：

```json
{
  "authorize_url": "https://open.weixin.qq.com/connect/oauth2/authorize?appid=wx1234&...",
  "appid": "wx1234567890abcdef",
  "scope": "snsapi_base",
  "company_id": 123
}
```

#### POST /api/v1/auth/wechat/oa-login

**用途**：用微信 OAuth code 静默登录或获取绑定凭证。

| 请求字段 | 类型 | 必填 | 说明 |
|----------|------|------|------|
| company_id | integer | 是 | 企业ID |
| code | string | 是 | 微信 OA OAuth 回调返回的授权码（一次性，5分钟有效） |

**后端处理流程**：

1. 用企业的 AppID/Secret 向微信换取 openid
2. 调用 company-service 内部接口 `GET /internal/weixin-member-bind/find-by-openid`，在租户库按 company_id + openid 查找
3. **已绑定** -> 签发 Token，返回 bound: true
4. **未绑定** -> 生成 bind_ticket（UUID，缓存 300 秒），返回 bound: false

**响应 A -- 已绑定用户**：

```json
{ "bound": true, "user_id": 42, "company_id": 123, "token": "1|abc...", "token_type": "Bearer" }
```

**响应 B -- 未绑定用户**：

```json
{ "bound": false, "bind_ticket": "550e8400-e29b-41d4-a716-446655440000", "expires_in": 300 }
```

#### POST /api/v1/auth/wechat/oa-bindlogin

**用途**：首次使用时，用户输入手机号密码完成绑定并登录。

| 请求字段 | 类型 | 必填 | 说明 |
|----------|------|------|------|
| company_id | integer | 是 | 企业ID（必须与 bind_ticket 一致） |
| bind_ticket | string | 是 | 绑定凭证（UUID，300秒有效，一次性） |
| mobile | string | 是 | 用户手机号 |
| password | string | 是 | 用户登录密码 |

**后端处理流程**：

1. 从缓存取出 bind_ticket 对应的 openid/unionid（一次性消费）
2. 验证 company_id 与 ticket 中的一致
3. 验证手机号 + 密码
4. 调用 company-service `POST /internal/weixin-member-bind/bind`，将 openid 写入租户库
5. 签发 Token

**成功响应 200**：

```json
{ "bound": true, "user_id": 42, "company_id": 123, "token": "1|abc...", "token_type": "Bearer" }
```

**常见 422 错误**：

| 错误字段 | 原因 |
|----------|------|
| bind_ticket | 绑定凭证无效或已过期 |
| mobile | 手机号或密码错误 |
| company_id | 企业 ID 与授权信息不匹配 |
| openid | 该微信已绑定其他成员 |
| target_user_id | 用户不在企业组织中 |

---

## 6. Token 管理与会话策略

### 6.1 Token 生命周期

PC 账密、浏览器 H5 账密、微信服务号菜单（`oa-login`）走不同认证入口，但都调用同一套签发。签发**只新增一条 Token**，不删除该用户已有 Token，因此同一账号可多端同时在线。

Sanctum `personal_access_tokens.name` 记录来源（不做同端互踢）：

| name | 来源 |
|------|------|
| `auth:pc` | PC 账密 / PC 微信扫码 |
| `auth:h5` | 浏览器 H5 账密 |
| `auth:wechat_oa` | 微信服务号菜单静默登录 / 绑定登录 |
| `auth:miniprogram` | 预留给小程序 |
| `prelogin:pc` / `prelogin:h5` | 建企前会话 |

```text
签发 --> 使用 --> 失效
  |                  |
  |  +---------------+
  |  | Token 过期（默认 30 天，`expires_at` / Sanctum expiration）
  |  | 超出每用户上限（默认 20 条，删除最旧）
  |  | 修改密码（其它 Token 删除，当前 Token 保留）
  |  | 重置密码（所有 Token 删除）
  |  | 企业停用（删除该企业下 Token）
  |  | 调用 logout（仅当前 Token 删除）
  |  | 清除浏览器缓存（前端丢失 Token）
  |  +---------------+
  |
  +-- 重新登录只新增 Token，其它端会话仍有效
```

### 6.2 Token 失效后的恢复路径

| 场景 | 恢复方式 |
|------|----------|
| 普通浏览器 H5 | 重新输入手机号 + 密码 |
| 微信服务号 H5 | 重新走静默授权，如已绑定则直接获得新 Token |
| Token 过期（401） | 与上相同；服务号可静默再发，不必用户再输密码 |

### 6.3 GET /api/v1/auth/me

**用途**：H5 页面每次打开时应首先调用此接口检查 Token 是否有效。

**请求头**：`Authorization: Bearer {token}`

**成功响应 200**：

```json
{
  "user_id": 42,
  "company_id": 123,
  "username": "zhangsan",
  "mobile": "13800138000",
  "company_name": "示例科技有限公司",
  "company_status": "active",
  "identity": "创建者",
  "is_owner": true,
  "must_change_password": false,
  "wechat_bound": true,
  "wechat_bound_at": "2026-08-01T10:30:00+08:00"
}
```

### 6.4 POST /api/v1/auth/logout

**用途**：退出登录，删除当前 Token。

```json
{ "message": "Logged out" }
```

---

## 7. 微信身份存储架构

### 7.1 双层存储模型

```text
+-----------------------------------------------------+
| 平台层 (users-service, newcube_users 库)              |
|  users 表                                           |
|  +-- wechat_unionid  <-- 平台开放平台 unionid         |
|  +-- wechat_openid   <-- 平台开放平台 openid          |
|  +-- wechat_bound_at                                |
|  用途：PC 端微信扫码登录，一个用户只有一条记录           |
+-----------------------------------------------------+

+-----------------------------------------------------+
| 企业层 (company-service, company_{id} 租户库)          |
|  weixin_member_bind 表                               |
|  +-- user_id         <-- 平台用户ID                   |
|  +-- iam_user_id     <-- 租户内 iam_user 主键         |
|  +-- openid          <-- 该企业服务号下的 openid       |
|  +-- unionid         <-- 该企业服务号开放平台 unionid  |
|  +-- member_name / bind_source / bound_at            |
|  用途：微信服务号 H5 OA 登录，每企业独立              |
+-----------------------------------------------------+
```

### 7.2 为什么要分开？

- 不同企业有不同的微信服务号，每个服务号下用户的 openid 不同
- 一个用户可以属于多家企业，在每家企业的服务号下有独立的 openid
- 平台的开放平台 unionid（PC 扫码登录用）不应被企业 OA 绑定覆盖
- 按 company_id 隔离到租户库，天然支持多租户

### 7.3 查找/绑定路径

| 操作 | 数据路径 |
|------|----------|
| OA 静默登录查找 | users-service -> company-service `GET /internal/find-by-openid` -> 租户库 weixin_member_bind |
| OA 首次绑定 | users-service -> company-service `POST /internal/bind` -> 租户库 weixin_member_bind |
| PC 扫码登录 | users-service -> users WHERE wechat_unionid = ? |

---

## 8. company-service 内部接口

以下接口仅供 users-service 服务间调用，不经过网关，通过 X-Company-Id 请求头指定租户。

### 8.1 GET /api/v1/internal/weixin-credentials

获取企业公众号配置。响应：`{ "appid": "...", "appsecret": "...", "token": "..." }`

### 8.2 GET /api/v1/internal/weixin-member-bind/find-by-openid

按 openid 查找已绑定成员。参数：X-Company-Id (header) + openid (query)。

找到返回 200：`{ "user_id": 42, "iam_user_id": 101, "openid": "...", "unionid": "...", "member_name": "张三" }`

未找到返回 404：`{ "message": "not_found" }`

### 8.3 POST /api/v1/internal/weixin-member-bind/bind

将 openid 绑定到平台用户。Body：`{ "user_id": 42, "openid": "...", "unionid": "..." }`

校验：用户必须在 iam_user 中存在；openid 不能已绑定其他用户。

成功返回 200：`{ "bound": true, "user_id": 42, "openid": "...", "member_name": "张三", "bind_source": "self", "bound_at": "..." }`

---

## 9. 错误码与异常场景

所有 422 错误返回统一结构：`{ "message": "错误概述", "errors": { "字段": ["信息"] } }`

| 接口 | HTTP状态码 | 场景 | 处理建议 |
|------|-----------|------|----------|
| auth/companies | 422 | 手机号或密码错误 | 提示用户重新输入 |
| auth/login | 422 | 用户不属于所选企业 | 提示选择其他企业 |
| auth/me | 401 | Token 无效、已过期、已登出或改密后被吊销 | 清除 Token，重新登录 |
| wechat/authorize-url | 400 | 企业微信配置缺失 | 提示联系管理员 |
| wechat/oa-login | 400 | 微信 code 无效或过期 | 重新发起授权 |
| wechat/oa-bindlogin | 422 | bind_ticket 过期 | 重新授权获取新 ticket |
| wechat/oa-bindlogin | 422 | 手机号或密码错误 | 提示重新输入 |
| wechat/oa-bindlogin | 422 | 微信已绑定其他成员 | 提示先解绑 |
| wechat/oa-bindlogin | 422 | 用户不在企业组织中 | 提示联系管理员 |

---

## 10. 流程图（文本）

### 10.1 普通浏览器 H5

```text
[用户]          [H5前端]          [网关]           [users-service]
  |  打开页面   |                |                    |
  | -----------> |                |                    |
  |              |  检查Token     |                    |
  |              | -- 是 -->     GET /auth/me           |
  |              |                |--- 转发 --->        |
  |              |                |<-- 200/401 ---      |
  |              |                |                    |
  | <-登录页     |                |                    |
  |  输入手机号+密码              |                    |
  | -----------> |                |                    |
  |              | POST /auth/companies                 |
  |              | -------------->|--- 转发 --->        |
  |              | <-- 企业列表 --|                    |
  | <-选择企业    |                |                    |
  | -----------> |                |                    |
  |              | POST /auth/login                    |
  |              | -------------->|--- 转发 --->        |
  |              | <-- Token ---  |                    |
  | <-进入应用    | 存localStorage  |                    |
```

### 10.2 微信服务号 H5

```text
[用户] [微信]  [H5前端]  [网关]  [users-svc]  [company-svc]
  | 点菜单 |      |        |          |              |
  | ----->| ---->|        |          |              |
  |       |      | 检查Token        |              |
  |       |      | POST authorize-url              |
  |       |      | ------>|-- 转发 -->|              |
  |       |      |        |          | 读微信配置    |
  |       |      |        |          | ------------>|
  |       |      |        |          |<- appid -----|  
  |       |      |<- url -|<- url ---|              |
  |       |<-- 302 微信授权 --      |              |
  | (静默授权)   |                 |              |
  |       |-- ?code=xxx -->         |              |
  |       |      | POST oa-login    |              |
  |       |      | ------>|- 转发 -->|              |
  |       |      |        |          | 换openid     |
  |       |      |        |          | 查绑定       |
  |       |      |        |          | ------------>|
  |       |      |        |          |<- 结果 ------|  
  |       |      |        |          |              |
  |       |      |  [已绑定] <- token |              |
  |       |      |<-Token-|          |              |
  | <-进入应用   |        |          |              |
  |       |      |        |          |              |
  |       |      |  [未绑定] <- ticket|              |
  |       |      |<-ticket|          |              |
  | <-绑定页     |        |          |              |
  | 输入手机号+密码       |          |              |
  | ------------>|        |          |              |
  |       |      | POST oa-bindlogin|              |
  |       |      | ------>|- 转发 -->|              |
  |       |      |        |          | 验密码+绑定  |
  |       |      |        |          | ------------>|
  |       |      |        |          |<- 绑定结果 --|  
  |       |      |        |<- token -|              |
  |       |      |<-Token-|          |              |
  | <-进入应用   |        |          |              |
```

### 10.3 再次访问（已绑定，无感登录）

```text
用户点击服务号菜单
  -> H5 检查 localStorage
  -> 有 Token -> GET /auth/me -> 200 -> 直接进入应用

Token 失效时：
  -> GET /auth/me -> 401
  -> POST authorize-url -> 微信静默授权
  -> POST oa-login -> bound:true -> 获得新 Token -> 进入应用
```

---

## 附录：涉及的代码文件

| 层级 | 文件 | 说明 |
|------|------|------|
| 网关 | `backend/app/Http/Controllers/Api/V1/AuthEngineController.php` | 网关代理控制器 |
| 网关 | `backend/routes/api.php` | 网关路由注册 |
| users-service | `app/Http/Controllers/WechatAuthController.php` | 微信认证控制器 |
| users-service | `app/Domain/Auth/WechatOaLoginService.php` | OA H5 登录核心逻辑 |
| users-service | `app/Domain/Auth/WechatOfficialAccountAuthService.php` | 微信 OAuth code 换取 openid |
| users-service | `app/Domain/Auth/CompanyServiceClient.php` | 调用 company-service 内部 API |
| users-service | `app/Domain/Auth/AuthService.php` | Token 签发与用户验证 |
| users-service | `routes/api.php` | 路由注册 |
| company-service | `app/Http/Controllers/Weixin/WeixinMemberBindInternalController.php` | 内部绑定查找接口 |
| company-service | `app/Http/Controllers/Weixin/WeixinCredentialsController.php` | 内部凭证接口 |
| company-service | `app/Domain/Weixin/WeixinMemberBindService.php` | 绑定业务逻辑 |
| company-service | `app/Models/Tenant/WeixinMemberBind.php` | 绑定数据模型 |
| company-service | `routes/api.php` | 路由注册 |
| OpenAPI | `openapi/specs/h5-login.v1.json` | 接口文档规范 |
