# 表单数据接口说明（Apifox 联调版）

本文档面向 **Apifox / Postman** 手工联调，描述低代码 **表单实例数据**（用户填写后提交、列表、详情、子表分页）的 HTTP 契约。表单 **设计器定义**（schema 保存/读取）仅列出联调前置接口；完整设计器契约见 [forms-apis.md](./forms-apis.md)。

**鉴权方式**与 [系统应用内的栏目接口](./系统应用内的栏目接口.md)、[最小登录功能接口说明](./最小登录功能接口说明.md) 一致：先登录拿 **Bearer Token**，后续请求在 Header 中携带 `Authorization`。

---

## 0. 登录拿 Token（必做）

与栏目联调相同，所有经 **backend 网关** 的表单接口均依赖登录会话（`company_id` 绑定在 Token 上）。

### 0.1 查询可登录公司（可选）

- **Method**：`POST`
- **URL**：`{{baseUrl}}/api/v1/auth/companies`
- **Body（JSON）**

| 字段 | 类型 | 必填 | 说明 |
|------|------|------|------|
| `username` | string | 是 | 登录名 |
| `password` | string | 是 | 密码 |

**成功 200**：返回 `user_id`、`companies[]`（含 `company_id`、`company_name`）。联调示例账号见 [最小登录功能接口说明](./最小登录功能接口说明.md)（如 `testuser` / `test123456`）。

### 0.2 登录

- **Method**：`POST`
- **URL**：`{{baseUrl}}/api/v1/auth/login`

**Body（JSON）**

| 字段 | 类型 | 必填 | 说明 |
|------|------|------|------|
| `username` | string | 是 | 登录名 |
| `password` | string | 是 | 密码 |
| `company_id` | int | 是 | 须属于该用户的 `user_companies` |

**成功 200 示例**

```json
{
  "user_id": 5,
  "company_id": 1,
  "token": "1|xxxxxxxx",
  "token_type": "Bearer"
}
```

**Apifox 后置脚本（建议）**

```javascript
const j = pm.response.json();
if (j.token) pm.environment.set("token", j.token);
if (j.company_id != null) pm.environment.set("company_id", String(j.company_id));
if (j.user_id != null) pm.environment.set("user_id", String(j.user_id));
```

**后续请求携带**

```http
Authorization: Bearer {{token}}
```

### 0.3 登出（可选）

- **Method**：`POST`
- **URL**：`{{baseUrl}}/api/v1/auth/logout`
- **Headers**：`Authorization: Bearer {{token}}`

---

## 1. 环境与前置

### 1.1 服务地址（在 Apifox 中配置「环境」）

| 变量名 | 含义 | 示例值 |
|--------|------|--------|
| `baseUrl` | **推荐**：backend 网关根地址，**不要带尾部 `/`** | `http://103.236.97.28:8061` 或 `http://127.0.0.1:8000` |
| `forms_base_url` | 可选：直连 forms-service 根地址（排障） | `http://127.0.0.1:9109` |
| `token` | 登录后写入，见 §0 | （留空，登录后自动填） |
| `company_id` | 登录响应中的公司 ID，租户库 `company_{company_id}` | `1` |
| `user_id` | 登录响应中的用户 ID，实例 `created_by` 来源 | `5` |
| `definition_id` | 表单定义主键（保存设计器后获得） | `1` |
| `mongo_instance_id` | 实例主单 Mongo `_id`（24 位 hex） | 联调时回填 |
| `subform_field_id` | 子表字段在 `fieldSchema` 中的 `id` | 按 schema 填写 |

**完整 URL 拼法**：`{{baseUrl}}/api/v1/forms/instances`（下文路径均省略 `{{baseUrl}}`，以 `/api/v1` 开头）。

### 1.2 全局 Header（Apifox「公共参数」，与栏目一致）

在 Apifox 项目 **全局参数 → Header** 配置一次即可：

```
Authorization: Bearer {{token}}
Accept: application/json
```

| Header | 必填 | 说明 |
|--------|------|------|
| `Authorization` | 是（经 backend） | `Bearer {{token}}`，Token 来自 §0 登录 |
| `Accept` | 建议 | `application/json` |
| `Content-Type` | POST/PUT 需要 | `application/json; charset=utf-8`（含中文时用 UTF-8） |

**经 backend 调用时**：一般**不需要**再手工加 `X-Company-Id`、`X-User-Id`；网关根据登录会话解析公司/用户，转发 forms-service 时由服务端写入对应 Header。

**直连 forms-service 时**（仅排障）：无 Bearer 校验，须自行传 `X-Company-Id`（必填）、`X-User-Id`（可选，默认 `5`）。

### 1.3 网关鉴权与租户（backend）

| 项 | 说明 |
|----|------|
| 登录 | `ATOMIC_MODE=remote`，`ATOMIC_USERS_URL` 指向 users-service；契约见 [最小登录功能接口说明](./最小登录功能接口说明.md) |
| 栏目 / 系统应用 / **表单设计器与实例** | 统一使用中间件 `users.service.token.auth`：`Authorization: Bearer {token}` → `GET .../auth/me` → 得到 `company_id`、`user_id`，再转发下游并附带 `X-Company-Id`、`X-User-Id` |
| 未带 Token | 返回 **401** `Missing or invalid Authorization header`；`auth/me` 失败同样 **401** |
| 租户库 | `ensure.tenant.db.ready` 要求该公司 `provision_status=ready`，否则可能 **503** |

### 1.4 backend 与 forms-service

| 模式 | 说明 |
|------|------|
| `atomic.mode=remote` | backend 将请求转发到 `ATOMIC_FORMS_URL` 指向的 forms-service |
| `atomic.mode=local` | 实例与设计器接口返回 **501**；仅旧版 `/forms/schemas` 可能本地可用 |

Apifox 联调 **优先使用 `{{baseUrl}}`（backend）+ Bearer Token**；排障时可改 `{{forms_base_url}}` 直连原子服务（见 §1.2 直连 Header）。

### 1.5 数据键约定（提交与回显必须一致）

| 数据块 | JSON 路径 | 键的规则 |
|--------|-----------|----------|
| 主表 | `root_values` | 键 = 字段 **`code`**（如 `field_1`），不用 label |
| 子表外层 | `subform_values` | 键 = 子表容器字段 **`id`**（`subform_field_id`） |
| 子表每一行 | `subform_values[id][]` 中每个元素 | 键 = 子表列字段 **`code`** |

---

## 2. 推荐联调顺序

```text
0) POST /auth/login                     → 写入 token、company_id、user_id（§0）
1) POST /forms/designer/definitions     → 拿到 definition_id（若无现成表单）
2) GET  /forms/designer/definitions     → 可选，核对 fieldSchema 中 code / 子表 id
3) POST /forms/instances                → 提交一条数据，记下 mongo_instance_id
4) GET  /forms/instances                → 列表分页，核对 root_values、subforms.line_count
5) GET  /forms/instances/detail         → 单条回显 root_values + subform_values
6) GET  /forms/instances/subform-lines  → 弹窗子表分页（大子表或只查一个子表时）
```

---

## 3. 接口清单

| 序号 | 方法 | 路径 | 用途 |
|------|------|------|------|
| 0 | POST | `/api/v1/auth/companies` | 查询可登录公司（可选） |
| 0b | POST | `/api/v1/auth/login` | **登录拿 Token**（必做） |
| A | POST | `/api/v1/forms/designer/definitions` | 保存表单定义（拿 `definition_id`） |
| B | GET | `/api/v1/forms/designer/definitions` | 读取表单 schema |
| 1 | POST | `/api/v1/forms/instances` | **添加数据** / 保存草稿 |
| 2 | GET | `/api/v1/forms/instances` | **数据管理主列表**（分页） |
| 3 | GET | `/api/v1/forms/instances/detail` | **单条详情**（编辑/查看回显） |
| 4 | GET | `/api/v1/forms/instances/subform-lines` | **子表行列表**（弹窗分页） |

---

## 4. 前置接口 A：保存表单定义

用于首次联调时创建可提交的表单；若库中已有 `form_designer_definitions.id`，可跳过。

- **Method**：`POST`
- **URL**：`{{baseUrl}}/api/v1/forms/designer/definitions`

**Headers**：使用 §1.2 全局参数（`Authorization: Bearer {{token}}`）；POST 另需 `Content-Type: application/json; charset=utf-8`。

**Body（JSON）**

| 字段 | 类型 | 必填 | 说明 |
|------|------|------|------|
| `system_id` | int | 是 | 业务系统 ID |
| `column_id` | int | 是 | 栏目 ID |
| `schema` | object | 是 | 须含 `formSchema`、`fieldSchema` |
| `form_key` | string | 否 | 业务 key，最长 64 |

**成功 201 示例**

```json
{
  "id": 12,
  "mongo_object_id": "661f2e3d1d4b8b7a3f6d0c11",
  "version": 1,
  "tenant_mysql": "company_1",
  "tenant_mongodb": "company_1"
}
```

**Apifox 后置脚本建议**：`pm.environment.set("definition_id", pm.response.json().id);`

---

## 5. 前置接口 B：获取表单 Schema

- **Method**：`GET`
- **URL**：`{{baseUrl}}/api/v1/forms/designer/definitions`

**Query（二选一必填，不可同时传）**

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| `definition_id` | int | 条件 | MySQL 定义主键 |
| `mongo_object_id` | string(24) | 条件 | Mongo schema 文档 id |

**Headers**：使用 §1.2 全局参数（`Authorization: Bearer {{token}}`）。

**成功 200**：含 `definition`（元信息）与 `schema`（`formSchema`、`fieldSchema`、`runtimeState`）。从 `fieldSchema` 中查找 `type=subform` 的项，记下其 **`id`** 作为后续 `subform_field_id` / `subform_values` 的外层键。

---

## 6. 接口 1：添加表单数据（实例提交）

对应数据管理页点击 **提交** 或 **保存草稿**。

- **Method**：`POST`
- **URL**：`{{baseUrl}}/api/v1/forms/instances`

**Headers**：使用 §1.2 全局参数；POST 另需 `Content-Type: application/json; charset=utf-8`。

**Body（JSON）**

| 字段 | 类型 | 必填 | 说明 |
|------|------|------|------|
| `definition_id` | int | 是 | 表单定义 ID |
| `submit_mode` | string | 是 | `draft`（草稿）或 `submit`（正式提交） |
| `root_values` | object | 是 | 主表字段值，键为字段 `code` |
| `subform_values` | object | 否 | 子表数据；外层 key 为子表字段 `id`，值为行数组 |

**请求示例（无子表）**

```json
{
  "definition_id": 1,
  "submit_mode": "submit",
  "root_values": {
    "field_1": "测试单行",
    "field_2": "多行\n第二行",
    "field_3": 1000
  },
  "subform_values": {}
}
```

**请求示例（含子表）**

```json
{
  "definition_id": 1,
  "submit_mode": "submit",
  "root_values": {
    "field_1": "主表标题"
  },
  "subform_values": {
    "field_1777453000000_subform": [
      { "field_10": "子表第1行", "field_11": 99 },
      { "field_10": "子表第2行", "field_11": 88 }
    ]
  }
}
```

**成功 201 响应字段**

| 字段 | 类型 | 说明 |
|------|------|------|
| `instance_id` | string | 与 `mongo_instance_id` 相同 |
| `definition_id` | int | 表单定义 ID |
| `mongo_instance_id` | string | Mongo 主单 `_id`，24 位 hex |
| `lines_inserted` | int | 写入的子表行数 |
| `tenant_mysql` | string | 租户 MySQL 库名 |
| `tenant_mongodb` | string | 租户 MongoDB 库名 |

**Apifox 后置脚本建议**

```javascript
const j = pm.response.json();
if (j.mongo_instance_id) {
  pm.environment.set("mongo_instance_id", j.mongo_instance_id);
}
```

**常见 HTTP 状态**

| 状态码 | 含义 |
|--------|------|
| 201 | 创建成功 |
| 401 | 未登录或 Token 无效（经 backend 且未带 `Authorization`） |
| 403 | 网关未解析到 `company_id`（登录公司与租户上下文不一致等） |
| 422 | `definition_id` 不存在、Body 校验失败 |
| 503 | 租户未启用或 Mongo 不可用 |
| 500 | 写入失败，body 可能含 `error` |

---

## 7. 接口 2：实例主列表（分页）

数据管理页表格数据源。

- **Method**：`GET`
- **URL**：`{{baseUrl}}/api/v1/forms/instances`

**Headers**：使用 §1.2 全局参数（`Authorization: Bearer {{token}}`）。

**Query**

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| `definition_id` | int | 是 | 表单定义 ID |
| `page` | int | 否 | 页码，默认 `1` |
| `per_page` | int | 否 | 每页条数，默认 `20`，最大 `100` |

**成功 200 结构**

| 字段 | 类型 | 说明 |
|------|------|------|
| `items` | array | 当前页记录 |
| `pagination.total` | int | 总条数 |
| `pagination.page` | int | 当前页 |
| `pagination.per_page` | int | 每页大小 |
| `pagination.last_page` | int | 总页数 |

**`items[]` 单条字段**

| 字段 | 类型 | 说明 |
|------|------|------|
| `index_id` | int | MySQL 索引表主键 |
| `mongo_instance_id` | string | 主单 ID，详情/子表接口必填 |
| `definition_id` | int | 表单定义 ID |
| `status` | string | `draft` 或 `submitted` |
| `created_by` | int | 创建人 |
| `created_at` | string | ISO8601，可空 |
| `updated_at` | string | ISO8601，可空 |
| `root_values` | object | 主表值（列表列展示用） |
| `subforms` | object | 键为 `subform_field_id`，值 `{ "line_count": number }` |

**示例**

```json
{
  "items": [
    {
      "index_id": 1,
      "mongo_instance_id": "6620b1c21d4b8b7a3f6d0c77",
      "definition_id": 1,
      "status": "submitted",
      "created_by": 5,
      "created_at": "2026-04-28T12:00:00+08:00",
      "updated_at": "2026-04-28T12:00:05+08:00",
      "root_values": { "field_1": "测试单行" },
      "subforms": {
        "field_1777453000000_subform": { "line_count": 2 }
      }
    }
  ],
  "pagination": {
    "total": 1,
    "page": 1,
    "per_page": 20,
    "last_page": 1
  }
}
```

---

## 8. 接口 3：单条实例详情（回显）

查看/编辑弹框一次性拉取主表 + 全部子表（与接口 1 Body 字段对齐）。

- **Method**：`GET`
- **URL**：`{{baseUrl}}/api/v1/forms/instances/detail`

**Headers**：使用 §1.2 全局参数（`Authorization: Bearer {{token}}`）。

**Query**

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| `definition_id` | int | 是 | 表单定义 ID |
| `mongo_instance_id` | string(24) | 是 | 主单 Mongo `_id` |

**成功 200 字段**

| 字段 | 类型 | 说明 |
|------|------|------|
| `index_id` | int | MySQL 索引主键 |
| `mongo_instance_id` | string | 主单 ID |
| `definition_id` | int | 表单定义 ID |
| `status` | string | 实例状态 |
| `created_by` | int | 创建人 |
| `created_at` | string | ISO8601，可空 |
| `updated_at` | string | ISO8601，可空 |
| `root_values` | object | 主表值，键为 `code` |
| `subform_values` | object | 与 POST 相同结构；每行对象即提交时的行数据 |

**示例**

```json
{
  "index_id": 1,
  "mongo_instance_id": "6620b1c21d4b8b7a3f6d0c77",
  "definition_id": 1,
  "status": "submitted",
  "created_by": 5,
  "created_at": "2026-04-28T12:00:00+08:00",
  "updated_at": "2026-04-28T12:00:05+08:00",
  "root_values": { "field_1": "测试单行" },
  "subform_values": {
    "field_1777453000000_subform": [
      { "field_10": "子表第1行", "field_11": 99 }
    ]
  }
}
```

**常见 HTTP 状态**

| 状态码 | 含义 |
|--------|------|
| 200 | 成功 |
| 404 | 实例不存在或与 `definition_id` 不匹配 |
| 401 | Token 无效或未携带 |
| 422 | 参数错误；或子表总行数超过详情上限（需改用接口 4 分页） |
| 503 | 租户/Mongo 不可用 |

**详情子表行数上限**：forms-service 配置 `forms.instance_detail_max_lines`（默认 10000），环境变量 `FORMS_INSTANCE_DETAIL_MAX_LINES`。

---

## 9. 接口 4：子表行分页（弹窗）

列表页子表列点击图标后，按子表字段分页拉明细。

- **Method**：`GET`
- **URL**：`{{baseUrl}}/api/v1/forms/instances/subform-lines`

**Headers**：使用 §1.2 全局参数（`Authorization: Bearer {{token}}`）。

**Query**

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| `definition_id` | int | 是 | 表单定义 ID |
| `mongo_instance_id` | string(24) | 是 | 主单 ID |
| `subform_field_id` | string | 是 | 子表字段 `id`（与 `subform_values` 外层键一致） |
| `page` | int | 否 | 默认 `1` |
| `per_page` | int | 否 | 默认 `20`，最大 `500` |

**成功 200 字段**

| 字段 | 类型 | 说明 |
|------|------|------|
| `mongo_instance_id` | string | 主单 ID |
| `definition_id` | int | 表单定义 ID |
| `subform_field_id` | string | 当前子表字段 id |
| `items` | array | 子表行列表 |
| `pagination` | object | 分页元数据 |

**`items[]` 单条**

| 字段 | 类型 | 说明 |
|------|------|------|
| `mongo_line_id` | string | 子表行 Mongo `_id` |
| `line_no` | int | 行号 |
| `values` | object | 该行字段值（键为列 `code`） |

**示例**

```json
{
  "mongo_instance_id": "6620b1c21d4b8b7a3f6d0c77",
  "definition_id": 1,
  "subform_field_id": "field_1777453000000_subform",
  "items": [
    {
      "mongo_line_id": "6620b1c81d4b8b7a3f6d0c88",
      "line_no": 1,
      "values": { "field_10": "子表第1行", "field_11": 99 }
    }
  ],
  "pagination": {
    "total": 1,
    "page": 1,
    "per_page": 20,
    "last_page": 1
  }
}
```

---

## 10. Apifox 导入与检查清单

### 10.1 建议目录结构

```text
表单数据（低代码）
├── 0-登录              POST .../auth/login
├── 前置-保存表单定义  POST .../designer/definitions
├── 前置-获取表单Schema GET  .../designer/definitions
├── 1-提交实例数据      POST .../instances
├── 2-实例列表          GET  .../instances
├── 3-实例详情          GET  .../instances/detail
└── 4-子表行分页        GET  .../instances/subform-lines
```

### 10.2 联调检查清单

- [ ] `baseUrl` 可访问，`ATOMIC_MODE=remote`，`ATOMIC_USERS_URL`、`ATOMIC_FORMS_URL` 配置正确
- [ ] §0 登录成功，`token` 已写入环境变量，全局 Header 含 `Authorization: Bearer {{token}}`
- [ ] 登录所选 `company_id` 租户库已 provision（否则 503）
- [ ] POST Body 使用 UTF-8，中文不乱码
- [ ] `definition_id` 在租户库 `form_designer_definitions` 中存在
- [ ] `subform_values` 外层 key 为子表 **`id`**，行内 key 为列 **`code`**
- [ ] 提交成功后 `mongo_instance_id` 为 24 位十六进制
- [ ] 列表 `subforms.{id}.line_count` 与提交行数一致
- [ ] 详情 `subform_values` 与 POST 提交结构可逐项对比

### 10.3 尚未提供的接口

| 能力 | 说明 |
|------|------|
| 实例更新 | 无 `PUT`/`PATCH`，编辑保存需后续迭代 |
| 实例删除 | 无删除接口 |
| 列表筛选/排序 | 当前仅 `definition_id` + 分页，无关键词检索 |

---

## 11. 相关文档

- [最小登录功能接口说明](./最小登录功能接口说明.md)：登录、Token、`/auth/me`
- [系统应用内的栏目接口](./系统应用内的栏目接口.md)：Apifox 环境变量与 Bearer 用法参考
- [forms-apis.md](./forms-apis.md)：表单全量接口（含 Nacos、设计器细节）
- 实现路由：[backend/routes/api.php](../backend/routes/api.php)、[services/forms-service/routes/api.php](../services/forms-service/routes/api.php)
