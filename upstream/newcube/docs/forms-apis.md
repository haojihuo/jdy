# 表单接口（正式联调版）

本文件面向“线上环境使用 Nacos、暂不接入真实登录”的联调场景，给出表单 **创建（设计器定义保存）**、**填写数据提交（实例保存）** 与 **数据管理（实例列表 / 实例详情回显 / 子表列表分页）** 的正式接口契约与必要参数。

## 1. 调用路径与部署形态

### 1.1 对外入口（推荐：backend 编排层）

所有调用方优先请求 backend（聚合层）接口：

- `POST /api/v1/forms/designer/definitions`：创建/保存表单定义（设计器 schema）
- `GET /api/v1/forms/designer/definitions`：按 `definition_id` 或 `mongo_object_id` 获取原始 schema（查看/设计器回显）
- `GET /api/v1/forms/designer/data-sources`：选择数据组件用，列举当前系统下 `node_type=form` 的栏目（含 definition 摘要）
- `GET /api/v1/forms/designer/data-sources/display-fields`：选择数据组件用，列举数据源表单的显示字段（含子表层级）
- `POST /api/v1/forms/instances`：提交表单实例数据（按 definition_id）
- `GET /api/v1/forms/instances`：表单实例主列表（分页，子表列用 `subforms` 中的 `line_count` 渲染图标列）
- `GET /api/v1/forms/instances/detail`：单条实例详情（`root_values` + `subform_values`，与 §4 POST 提交结构对齐，用于查看/编辑回显）
- `GET /api/v1/forms/instances/subform-lines`：某一行的指定子表字段的行分页（弹窗子表）
- `PATCH /api/v1/forms/instances`：修改主表实例（`root_values` 合并、可选 `submit_mode`）
- `DELETE /api/v1/forms/instances`：软删除实例
- `POST /api/v1/forms/instances/subform-lines`：子表新增一行
- `PATCH /api/v1/forms/instances/subform-lines`：子表修改一行
- `DELETE /api/v1/forms/instances/subform-lines`：子表删除一行

backend 会根据 `backend/config/atomic.php` 的 `atomic.mode` 决定执行路径：

- `atomic.mode=remote`：HTTP 转发到 `forms-service`
- `atomic.mode=local`：当前仓库默认仅支持 `/forms/schemas` 的本地实现；**设计器保存、设计器查询、实例提交、实例列表、实例详情与子表列表**均会返回 `501`
- 经 backend 访问设计器/实例接口须携带 `**Authorization: Bearer {token}`**（与 [最小登录功能接口说明](./最小登录功能接口说明.md) 一致，中间件 `users.service.token.auth`）

### 1.2 原子服务入口（可选：直连 forms-service）

如需绕开 backend，也可以直连 forms-service：

- `POST /api/v1/forms/designer/definitions`
- `GET /api/v1/forms/designer/definitions`
- `POST /api/v1/forms/instances`
- `GET /api/v1/forms/instances`
- `GET /api/v1/forms/instances/detail`
- `GET /api/v1/forms/instances/subform-lines`

> 注意：直连时需要自行保证租户库已就绪（company-service 分库已完成），否则写入会失败。

## 2. Header 约定（无真实登录版）

为保持线上联调最小依赖，本项目采用 Header 传递公司与用户上下文（不要求真实登录）：

- `X-Company-Id`（必填，int）：租户 company_id，用于计算租户库名 `company_{company_id}`
- `X-User-Id`（可选，int，默认 5）：提交/创建人用户 ID（用于审计字段 created_by）

backend 聚合层在未登录时会读取 `X-User-Id`，否则取 `Auth::id()`。

## 3. 接口一：表单创建（设计器定义保存）

### 3.1 URL

- backend：`POST /api/v1/forms/designer/definitions`
- forms-service：`POST /api/v1/forms/designer/definitions`

### 3.2 Headers

- `X-Company-Id: <int>`（必填）
- `X-User-Id: <int>`（可选）
- `Content-Type: application/json`

### 3.3 Body 参数


| 字段          | 类型              | 必填  | 说明                                                      |
| ----------- | --------------- | --- | ------------------------------------------------------- |
| `system_id` | int             | 是   | 业务系统 ID（>0）                                             |
| `column_id` | int             | 是   | 栏目/模块 ID（>0）                                            |
| `schema`    | object | string | 是   | 表单 schema：对象或 JSON 字符串（必须包含 `formSchema`/`fieldSchema`） |
| `form_key`  | string | null   | 否   | 可选业务 key（<=64），用于版本/索引                                  |


#### schema 最小要求

- `schema.formSchema`：object
- `schema.fieldSchema`：array

### 3.4 请求示例

```json
{
  "system_id": 1,
  "column_id": 101,
  "form_key": "leave_apply",
  "schema": {
    "formSchema": { "title": "请假申请" },
    "fieldSchema": [
      { "id": "name", "type": "input", "label": "姓名" }
    ]
  }
}
```

### 3.5 成功响应（201）

返回体（forms-service 领域层返回）：


| 字段                | 类型     | 说明                                |
| ----------------- | ------ | --------------------------------- |
| `id`              | int    | MySQL 租户库 definition 主键           |
| `mongo_object_id` | string | Mongo schema 文档 ObjectId（24位 hex） |
| `version`         | int    | 版本号（当前为 1）                        |
| `tenant_mysql`    | string | 实际写入的租户 MySQL 库名                  |
| `tenant_mongodb`  | string | 实际写入的租户 MongoDB 库名                |


示例：

```json
{
  "id": 12,
  "mongo_object_id": "661f2e3d1d4b8b7a3f6d0c11",
  "version": 1,
  "tenant_mysql": "company_20001",
  "tenant_mongodb": "company_20001"
}
```

### 3.6 常见失败

- `422`：缺少 `X-Company-Id` 或参数校验不通过（例如 schema 结构不合法）
- `503`：`TENANT_DB_ENABLED=false` 或 Mongo 扩展未安装/禁用
- `500`：写入失败（含异常信息 `error`）

## 3.7 接口一补充：获取表单原始 Schema（查看/编辑）

用于“查看表单配置 / 进入设计器编辑态回显”。

### 3.7.1 URL

- backend：`GET /api/v1/forms/designer/definitions`
- forms-service：`GET /api/v1/forms/designer/definitions`

### 3.7.2 Headers

- `X-Company-Id: <int>`（必填）
- `X-User-Id: <int>`（可选）

### 3.7.3 Query 参数（三选一必填）


| 字段                | 类型         | 必填  | 说明                                                      |
| ----------------- | ---------- | --- | ------------------------------------------------------- |
| `definition_id`   | int        | 否   | MySQL `form_designer_definitions.id`（与 3.5 返回的 `id` 对应） |
| `mongo_object_id` | string(24) | 否   | Mongo `form_designer_schemas._id`（24 位 hex）             |
| `system_id`       | int        | 否   | 业务系统 ID；须与 `column_id` 同时传入，用于取该栏目**最新**保存的定义        |
| `column_id`       | int        | 否   | 栏目 ID；须与 `system_id` 同时传入                               |


说明：

- **必须且只能**使用以下三种方式之一，否则返回 `422`：
  - 仅 `definition_id`
  - 仅 `mongo_object_id`
  - `system_id` + `column_id`（按 `form_designer_definitions.id` 降序取最新一条；栏目预览、跨浏览器回显推荐使用）
- 使用 `system_id` + `column_id` 且尚无保存记录时返回 `404`。

### 3.7.4 成功响应（200）

返回结构包含两部分：

- `definition`：定义索引元信息（用于页面展示/定位）
- `schema`：**原始 schema 对象**（`formSchema`/`fieldSchema`/`runtimeState`）

#### `definition` 字段说明


| 字段                | 类型            | 说明                                       |
| ----------------- | ------------- | ---------------------------------------- |
| `id`              | int           | MySQL 租户库 `form_designer_definitions` 主键 |
| `system_id`       | int           | 所属业务系统 ID                                |
| `column_id`       | int           | 所属栏目/模块 ID                               |
| `mongo_object_id` | string        | Mongo 中 schema 文档 `_id`（24 位 hex）        |
| `form_key`        | string | null | 业务侧可选的稳定 key（未传则可能为空）                    |
| `title`           | string | null | 表单标题（多从 schema 摘要或首屏标题解析）                |
| `version`         | int           | 定义版本号                                    |
| `status`          | string        | 定义状态，如 `draft`（草稿，可继续编辑）                 |


#### `schema` 字段说明


| 字段             | 类型     | 说明                            |
| -------------- | ------ | ----------------------------- |
| `formSchema`   | object | 设计器页面结构、布局等                   |
| `fieldSchema`  | array  | 扁平字段列表（含子表容器等，通常带 `parentId`） |
| `runtimeState` | object | 运行时状态（若有），编辑回显时可一并返回          |


示例：

```json
{
  "definition": {
    "id": 12,
    "system_id": 1,
    "column_id": 101,
    "mongo_object_id": "661f2e3d1d4b8b7a3f6d0c11",
    "form_key": "leave_apply",
    "title": "请假申请",
    "version": 1,
    "status": "draft"
  },
  "schema": {
    "formSchema": { "title": "请假申请" },
    "fieldSchema": [
      { "id": "name", "type": "input", "label": "姓名" }
    ],
    "runtimeState": {}
  }
}
```

### 3.7.5 常见失败

- `422`：两个定位参数都缺 / 都传 / 格式不对
- `404`：definition 或 schema 不存在
- `503`：租户模式禁用或 Mongo 不可用
- `500`：查询失败（含异常信息 `error`）

## 3.8 选择数据：表单数据源列表

供设计器「选择数据」组件配置数据源时，拉取**当前系统应用**下所有 `**node_type=form`** 的栏目（不含分组、仪表盘、聚合表等）。

### URL

- backend：`GET /api/v1/forms/designer/data-sources`
- forms-service：`GET /api/v1/forms/designer/data-sources`

### Headers

经 backend：`Authorization: Bearer {token}`。直连 forms-service：`X-Company-Id`（必填）。

### Query


| 字段                  | 类型     | 必填  | 说明                            |
| ------------------- | ------ | --- | ----------------------------- |
| `system_id`         | int    | 是   | 系统应用 ID（`system_apps.id`）     |
| `category`          | string | 否   | 固定 `form`（默认）；聚合表另接口          |
| `q`                 | string | 否   | 按栏目 `name` 模糊搜索               |
| `exclude_column_id` | int    | 否   | 排除栏目（编辑当前表单时可传当前 `column_id`） |


### 成功响应（200）

```json
{
  "system_id": 1,
  "category": "form",
  "items": [
    {
      "column_id": 10,
      "system_id": 1,
      "parent_id": 5,
      "name": "请假单",
      "code": "col_10",
      "node_type": "form",
      "status": "active",
      "definition_id": 3,
      "definition_title": "请假申请表",
      "form_key": "leave_form",
      "mongo_object_id": "661f2e3d1d4b8b7a3f6d0c11",
      "has_definition": true
    }
  ]
}
```

`items[].definition_id` 为 `null` 表示该栏目尚未保存过设计器 Schema，仍可作为目标栏目，但实例数据接口需先完成定义保存。

---

## 3.9 接口：选择数据 — 数据源表单显示字段

用于「数据选择过程」中配置「选择数据时的显示字段」。字段来自数据源表单的 `fieldSchema`；若含子表，子表容器与其子字段以 `depth`、`display_path` 表达层级（前端按 depth 缩进展示）。

### URL

- backend：`GET /api/v1/forms/designer/data-sources/display-fields`
- forms-service：`GET /api/v1/forms/designer/data-sources/display-fields`

### Headers

经 backend：`Authorization: Bearer {token}`。直连 forms-service：`X-Company-Id`（必填）。

### Query

| 字段 | 类型 | 必填 | 说明 |
| --- | --- | --- | --- |
| `definition_id` | int | 二选一 | 数据源表单定义 ID（`data-sources` 返回的 `definition_id`） |
| `system_id` | int | 与 `column_id` 同用 | 系统应用 ID |
| `column_id` | int | 与 `system_id` 同用 | 数据源栏目 ID；取该栏目最新 definition |

须传 `definition_id`，或同时传 `system_id` + `column_id`。

### 成功响应（200）

```json
{
  "definition_id": 4,
  "column_id": 12,
  "system_id": 1,
  "form_title": "商品检测三",
  "items": [
    {
      "field_id": "field_1",
      "code": "field_1",
      "label": "客户编码",
      "type": "input_text",
      "parent_field_id": null,
      "subform_field_id": null,
      "depth": 0,
      "display_path": "客户编码",
      "selectable": true,
      "is_subform_container": false,
      "order": 1
    },
    {
      "field_id": "field_subform_1",
      "code": "field_subform_1",
      "label": "产品需求明细",
      "type": "subform",
      "parent_field_id": null,
      "subform_field_id": null,
      "depth": 0,
      "display_path": "产品需求明细",
      "selectable": false,
      "is_subform_container": true,
      "order": 2
    },
    {
      "field_id": "field_sub_1",
      "code": "field_sub_1",
      "label": "产品名称",
      "type": "input_text",
      "parent_field_id": "field_subform_1",
      "subform_field_id": "field_subform_1",
      "depth": 1,
      "display_path": "产品需求明细.产品名称",
      "selectable": true,
      "is_subform_container": false,
      "order": 3
    }
  ]
}
```

`items[].selectable=false` 的项（如 `subform` 容器、`tabs`）仅用于展示层级，不可作为表格列勾选。`divider` 不出现在列表中。

### 错误

- `422`：缺少 `definition_id` 或 `(system_id, column_id)`
- `404`：definition 或 schema 不存在

---

## 4. 接口二：表单添加数据（实例提交）

### 4.1 URL

- backend：`POST /api/v1/forms/instances`
- forms-service：`POST /api/v1/forms/instances`

### 4.2 Headers

- `X-Company-Id: <int>`（必填）
- `X-User-Id: <int>`（可选）
- `Content-Type: application/json`

### 4.3 Body 参数


| 字段               | 类型     | 必填  | 说明                                              |
| ---------------- | ------ | --- | ----------------------------------------------- |
| `definition_id`  | int    | 是   | 表单定义 ID（来自 3.5 的 `id`）                          |
| `submit_mode`    | string | 是   | `draft` 或 `submit`                              |
| `root_values`    | object | 是   | 主表字段值（键值对）                                      |
| `subform_values` | object | 否   | 子表：key 为 subform_field_id，value 为行数组（每行 object） |


### 4.4 请求示例

```json
{
  "definition_id": 12,
  "submit_mode": "submit",
  "root_values": {
    "name": "张三",
    "days": 2
  },
  "subform_values": {
    "detail_table_1": [
      { "date": "2026-04-27", "hours": 8 },
      { "date": "2026-04-28", "hours": 8 }
    ]
  }
}
```

### 4.5 成功响应（201）

返回体：


| 字段                  | 类型     | 说明                                       |
| ------------------- | ------ | ---------------------------------------- |
| `instance_id`       | string | Mongo 主单 ObjectId（同 `mongo_instance_id`） |
| `definition_id`     | int    | 表单定义 ID                                  |
| `mongo_instance_id` | string | Mongo 主单 ObjectId                        |
| `lines_inserted`    | int    | 写入的子表行数                                  |
| `tenant_mysql`      | string | 实际写入的租户 MySQL 库名                         |
| `tenant_mongodb`    | string | 实际写入的租户 MongoDB 库名                       |


示例：

```json
{
  "instance_id": "6620b1c21d4b8b7a3f6d0c77",
  "definition_id": 12,
  "mongo_instance_id": "6620b1c21d4b8b7a3f6d0c77",
  "lines_inserted": 2,
  "tenant_mysql": "company_20001",
  "tenant_mongodb": "company_20001"
}
```

### 4.6 常见失败

- `422`：缺少 `X-Company-Id`、`definition_id` 不存在、参数校验不通过
- `503`：租户模式禁用或 Mongo 不可用
- `500`：写入失败（含异常信息 `error`）

## 5. 接口三：数据管理（实例列表与子表分页）

对应类似「数据管理」页：**上方表格**调用实例列表接口；**子表列**仅用图标按钮展示，点击后用同一实例的 `mongo_instance_id` + `fieldSchema` 中该子表容器的字段 id（即提交实例时的 `subform_values` 的 key）请求子表行分页接口。

### 5.1 实例主列表

#### URL

- backend：`GET /api/v1/forms/instances`
- forms-service：`GET /api/v1/forms/instances`

#### Headers

- `X-Company-Id: <int>`（必填）
- `X-User-Id: <int>`（可选）

#### Query 参数


| 字段              | 类型  | 必填  | 说明                    |
| --------------- | --- | --- | --------------------- |
| `definition_id` | int | 是   | 表单定义 ID（与提交实例一致）      |
| `page`          | int | 否   | 页码，默认 `1`             |
| `per_page`      | int | 否   | 每页条数，默认 `20`，最大 `100` |


#### 成功响应（200）


| 字段           | 类型     | 说明                                    |
| ------------ | ------ | ------------------------------------- |
| `items`      | array  | 当前页实例列表                               |
| `pagination` | object | `total`、`page`、`per_page`、`last_page` |


单条 `items[]`：


| 字段                  | 类型            | 说明                                                                                               |
| ------------------- | ------------- | ------------------------------------------------------------------------------------------------ |
| `index_id`          | int           | MySQL `form_instances_index` 主键                                                                  |
| `mongo_instance_id` | string        | Mongo 主单 `_id`（24 位 hex），子表接口必填                                                                  |
| `definition_id`     | int           | 表单定义 ID                                                                                          |
| `status`            | string        | 实例状态，如 `draft` / `submitted`                                                                     |
| `created_by`        | int           | 创建人用户 ID                                                                                         |
| `created_at`        | string | null | ISO8601                                                                                          |
| `updated_at`        | string | null | ISO8601                                                                                          |
| `root_values`       | object        | 主表字段值（表格列渲染数据源）                                                                                  |
| `subforms`          | object        | **键为 subform_field_id**，值为 `{ "line_count": <int> }`；仅有行的子表才会出现键（行为 `0` 的子表可无条目）；图标列可据此显示数量或是否禁用 |


示例：

```json
{
  "items": [
    {
      "index_id": 1,
      "mongo_instance_id": "6620b1c21d4b8b7a3f6d0c77",
      "definition_id": 12,
      "status": "submitted",
      "created_by": 5,
      "created_at": "2026-04-28T12:00:00+08:00",
      "updated_at": "2026-04-28T12:00:05+08:00",
      "root_values": {
        "plan issuer": "Edward He",
        "plan_no": "SCJH-2504230004"
      },
      "subforms": {
        "production_plan_detail": { "line_count": 5 }
      }
    }
  ],
  "pagination": {
    "total": 192,
    "page": 1,
    "per_page": 20,
    "last_page": 10
  }
}
```

#### 常见失败

- `422`：`definition_id` 缺失／无效定义、`X-Company-Id` 缺失等
- `503`：租户或 Mongo 不可用
- `500`：查询失败

---

### 5.2 子表数据列表（弹窗分页）

#### URL

- backend：`GET /api/v1/forms/instances/subform-lines`
- forms-service：`GET /api/v1/forms/instances/subform-lines`

> 实现上需保证路由表中 `**/forms/instances/subform-lines` 注册在 `/forms/instances` 之前**，避免被错误匹配。

#### Headers

同 5.1。

#### Query 参数


| 字段                  | 类型         | 必填  | 说明                                                        |
| ------------------- | ---------- | --- | --------------------------------------------------------- |
| `definition_id`     | int        | 是   | 表单定义 ID                                                   |
| `mongo_instance_id` | string(24) | 是   | 主列表返回的主单 Mongo `_id`                                      |
| `subform_field_id`  | string     | 是   | 子表在设计器 `fieldSchema` 中的字段 id（与 `subform_values` 的 key 一致） |
| `page`              | int        | 否   | 默认 `1`                                                    |
| `per_page`          | int        | 否   | 默认 `20`，最大 `500`（可与弹窗“100 条/页”等对齐）                        |


#### 成功响应（200）


| 字段                  | 类型     | 说明                                    |
| ------------------- | ------ | ------------------------------------- |
| `mongo_instance_id` | string | 主单 ID                                 |
| `definition_id`     | int    | 表单定义 ID                               |
| `subform_field_id`  | string | 当前查询的子表字段 id                          |
| `items`             | array  | 子表行                                   |
| `pagination`        | object | `total`、`page`、`per_page`、`last_page` |


单条 `items[]`：


| 字段              | 类型     | 说明                 |
| --------------- | ------ | ------------------ |
| `mongo_line_id` | string | Mongo 子表文档 `_id`   |
| `line_no`       | int    | 行号（写入顺序）           |
| `values`        | object | 该行字段键值（与提交时该行对象一致） |


#### 常见失败

- `422`：参数缺失、`_id` 格式不对、`subform_field_id` 为空
- `404`：索引或 Mongo 主单不存在、或与 `definition_id` 不一致（视为不存在）
- `503` / `500`：同 5.1

---

### 5.3 单条实例详情（查看 / 编辑回显）

用于一次性回填 `**root_values`** 与全部 `**subform_values**`（结构与 §4 `POST /forms/instances` 的请求体字段对齐）。若单子实例子表总行数过多，服务端可能返回 `422`，此时请改用 §5.2 按子表分页拉取。

#### URL

- backend：`GET /api/v1/forms/instances/detail`
- forms-service：`GET /api/v1/forms/instances/detail`

> 路由注册顺序：`**/forms/instances/detail`、`/forms/instances/subform-lines` 须在 `/forms/instances`（列表）之前**，避免歧义。

#### Headers

同 5.1：`X-Company-Id`（必填）、`X-User-Id`（可选）。

#### Query 参数


| 字段                  | 类型         | 必填  | 说明                   |
| ------------------- | ---------- | --- | -------------------- |
| `definition_id`     | int        | 是   | 表单定义 ID              |
| `mongo_instance_id` | string(24) | 是   | 主列表返回的主单 Mongo `_id` |


#### 成功响应（200）


| 字段                  | 类型            | 说明                                                                                                                 |
| ------------------- | ------------- | ------------------------------------------------------------------------------------------------------------------ |
| `index_id`          | int           | MySQL `form_instances_index` 主键                                                                                    |
| `mongo_instance_id` | string        | 主单 Mongo `_id`                                                                                                     |
| `definition_id`     | int           | 表单定义 ID                                                                                                            |
| `status`            | string        | 实例状态，如 `draft` / `submitted`                                                                                       |
| `created_by`        | int           | 创建人用户 ID                                                                                                           |
| `created_at`        | string | null | ISO8601                                                                                                            |
| `updated_at`        | string | null | ISO8601                                                                                                            |
| `root_values`       | object        | 主表字段键值（与 §4 Body `root_values` 同源）                                                                                 |
| `subform_values`    | object        | **键为 subform_field_id**（与设计器子表字段 `id`、`§4.subform_values` 一致）；值为该行数组，每项为该行 `**values`**（与写入时该行对象一致），按 `line_no` 升序 |


示例：

```json
{
  "index_id": 1,
  "mongo_instance_id": "6620b1c21d4b8b7a3f6d0c77",
  "definition_id": 12,
  "status": "submitted",
  "created_by": 5,
  "created_at": "2026-04-28T12:00:00+08:00",
  "updated_at": "2026-04-28T12:00:05+08:00",
  "root_values": {
    "name": "张三",
    "days": 2
  },
  "subform_values": {
    "detail_table_1": [
      { "date": "2026-04-27", "hours": 8 },
      { "date": "2026-04-28", "hours": 8 }
    ]
  }
}
```

#### 常见失败

- `422`：`X-Company-Id` 缺失、`mongo_instance_id` 格式不对、或实例子表总行数超过服务端配置的详情上限（提示中使用分页接口）
- `404`：索引或 Mongo 主单不存在，或与 `definition_id` 不一致
- `503`：租户或 Mongo 不可用
- `500`：查询失败（含异常信息 `error`）

#### 配置说明（forms-service）

- `config('forms.instance_detail_max_lines', 10000)`：单实例详情接口最多加载的子表行总数上限（超出返回 `422`）。可通过发布配置扩展 `config/forms.php` + 环境变量按需调整。

---

### 5.4 修改主表实例

- **URL**：`PATCH /api/v1/forms/instances`（backend / forms-service 路径相同）
- **Body**：`definition_id`、`mongo_instance_id`（必填）；`root_values`（可选，与已有主表值按 code **合并**）；`submit_mode`（可选，`draft` / `submit`）。**至少**提供 `root_values` 或 `submit_mode` 之一。
- **成功 200**：响应体与 §5.3 详情结构相同。

---

### 5.5 删除主表实例（软删除）

- **URL**：`DELETE /api/v1/forms/instances`
- **Query**：`definition_id`、`mongo_instance_id`
- **行为**：MySQL 索引与 Mongo 主单 `status` 置为 `deleted`；列表与详情返回 **404**。子表行文档默认保留（不级联物理删除）。
- **成功 200**：`{ "message": "deleted", "mongo_instance_id": "..." }`

---

### 5.6 子表新增一行

- **URL**：`POST /api/v1/forms/instances/subform-lines`
- **Body**：`definition_id`、`mongo_instance_id`、`subform_field_id`（子表容器 **id**）、`values`（子表列 **code** → 值）
- **成功 201**：`mongo_line_id`、`line_no`、`subform_field_id`、`mongo_instance_id`、`definition_id`

---

### 5.7 子表修改 / 删除一行


| 操作  | 方法       | 路径                                      | 关键参数                                |
| --- | -------- | --------------------------------------- | ----------------------------------- |
| 修改  | `PATCH`  | `/api/v1/forms/instances/subform-lines` | Body：`mongo_line_id`、`values`（整行替换） |
| 删除  | `DELETE` | `/api/v1/forms/instances/subform-lines` | Query：`mongo_line_id`               |


子表行 `mongo_line_id` 来自列表接口 `items[].mongo_line_id` 或新增接口响应。

## 6. Nacos（线上）配置建议

本仓库 backend 在 `atomic.mode=remote` 时通过 `ATOMIC_FORMS_URL` 转发到 forms-service。

在“线上使用 Nacos”的前提下，建议把 `ATOMIC_FORMS_URL` 作为 **Nacos 配置中心**下发的配置项（而不是写死在镜像 .env）：

- `ATOMIC_MODE=remote`
- `ATOMIC_FORMS_URL=http://<forms-service 的网关/ingress 地址>`

> 当前代码已具备 Nacos 健康探测与配置读取能力（`App\\Services\\Nacos\\NacosConfigClient`），但本次接口契约不依赖“运行时服务发现”。如后续需要“按 Nacos Naming 做服务发现”，再单独补一层 client 与重试/熔断策略。

a

