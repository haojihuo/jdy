# C0 · 客户中心字段契约（customer-stats / inventory / 只读定义 + custops 对网关 API）

> W2 产出，2026-12-08。依据：`product/22` D1–D8、`product/admin-plan/A2` §2、§3、§3.5。
> 读者：**W3**（§1–§3：各服务要实现的接口）、**W5**（§4–§6：custops 对网关的 API，前端 mock 按这里写）、W2 自己（custops 按这里调）。
> 口径分歧以本文为准；本文写不到的，W3 / W5 在交接单写清，按「多给字段不报错、少给字段按 null 处理」兼容。

---

## 1. 通用约定（所有服务的 customer-stats / inventory / 定义接口都适用）

| 项 | 约定 |
|---|---|
| 方法 | 只有 `GET`。不得有任何写副作用（不建表、不补行、不刷新缓存表以外的东西）。 |
| 调用方 | 只有 custops-service（127.0.0.1:9232）。网关**不**转发这些路径（都在各服务的 internal 前缀下，网关本来就没注册）。 |
| 鉴权 | 各服务沿用**自己现有的内部口令头**（§2 表「口令头」列），口令错 / 缺 → `403`。不认 `X-Company-Id` 之类身份头，企业号只从 query / path 取。另带 `X-Service-Name: custops`（只记日志，不鉴权）。 |
| 批量参数 | `company_ids=1,2,3`：逗号分隔的十进制正整数，去重后 **1 ≤ 个数 ≤ 200**；超过 200 → `422 TOO_MANY_IDS`；空、非数字、0、负数 → `422 VALIDATION_FAILED`。不存在的企业**不报错**，照样返回一份全 0 / null 的条目（`exists:false` 由 company 提供，其他服务不判断存在性）。 |
| 单企业参数 | path 里的 `{cid}`：路由层 `whereNumber`，≤18 位；`{cid}` 非法 → 404。 |
| 超时 | custops 侧：**连接 0.5s、总 2s**（单服务、单请求）。服务侧目标：200 家企业批量 ≤ 1.5s，单企业 inventory ≤ 1s。做不到就在服务内缓存（`Cache::remember` 60–300s，key 含企业号），**不要**为了快去改业务表。 |
| 成功返回 | HTTP 200，`{"code":"OK","message":"ok","data":{...}}`（与 billing / partner 一致）。 |
| 失败返回 | 非 200，`{"code":"<ERROR_CODE>","message":"中文说明","data":null}`。custops 只看 HTTP 状态：非 200 / 超时 / 非 JSON 都当「这个服务这次不可用」，不解析 message。 |
| 统一错误码 | `403 INTERNAL_TOKEN_INVALID`、`422 VALIDATION_FAILED`、`422 TOO_MANY_IDS`、`404 NOT_FOUND`（定义接口的定义不存在、或不属于该企业）、`503 STATS_UNAVAILABLE`（服务自己的依赖库连不上） |
| 时间 | ISO 8601 **带时区偏移**，统一按北京时间输出：`2026-12-08T09:30:00+08:00`。日期（无时刻）用 `2026-12-08`。没有 → `null`。 |
| 金额 | 整数**分**，键名以 `_cents` 结尾。 |
| 容量 | 一律 **MB，保留 2 位小数的数字**（`12.35`），键名以 `_mb` 结尾。 |
| 计数 | 非负整数。 |
| null 的含义 | **「这项指标这次取不到」**（库/表连不上、口径暂不支持）。不要用 0 表示取不到；0 = 确实没有。 |
| 懒建 / 不存在的表 | 租户表懒建（如 `form_instances_index` 在 company_3/9/10 不存在）、三套表命名（旧单表 / B1 分表 / workflow 恒分表）：表不存在 = 该企业还没用过这个功能 → 计数给 **0**，不是 null，不报错。判断表是否存在用 `information_schema.TABLES`，一次查一个租户库的全部表名，不要逐表 try/catch。 |
| 租户库不存在 | `jdy2_company_<cid>` 不存在（开通失败 / 未开通）：该企业所有租户口径计数给 0，并在条目里给 `"tenant_db": false`（只有读租户库的服务给这个键）。 |
| 部分失败 | 批量里个别企业出错（如某租户库权限异常），整个请求仍 200：该企业的条目里出错的键给 null，并在 `data.errors` 里记 `{"<cid>": "TENANT_DB_ERROR"}`（错误码自定，≤32 字符，**不得带 SQL / 路径 / 口令**）。 |
| 只 COUNT | 只用 `COUNT(*)` / `SUM` / `MAX` / `information_schema` / Mongo `countDocuments`·`dbStats`。**不得读取记录正文**（表单数据、答卷、文件内容、AI 会话原文、消息内容）。 |
| 隐私（契约 D4） | 不返回：业务记录正文、成员手机号 / 邮箱 / 身份证等个人字段原值、任何口令 / 密钥 / token / 连接串。成员只给 `user_id`（姓名由 company accounts 接口在成员页签里给，已脱敏手机）。 |
| 版本 | `data.schema_version = 1`。以后加键不升版本；改口径或删键才升，并保留旧键一个版本。 |

### 1.1 批量接口统一外壳

```
GET {base}{prefix}/customer-stats?company_ids=12,13
200
{
  "code": "OK", "message": "ok",
  "data": {
    "service": "forms",                 // 服务名，见 §2 第一列
    "schema_version": 1,
    "generated_at": "2026-12-08T02:00:03+08:00",
    "companies": {
      "12": { "records_total": 1520, "records_30d": 88, ... },   // 键 = 企业号字符串；请求了的企业**每家都要有条目**
      "13": { "records_total": 0, "records_30d": 0, ..., "tenant_db": false }
    },
    "errors": {}                        // 可省略；有部分失败时见上表
  }
}
```

### 1.2 单企业 inventory 统一外壳

```
GET {base}{prefix}/customer-stats/{cid}/inventory
200
{
  "code": "OK", "message": "ok",
  "data": {
    "service": "print", "schema_version": 1, "company_id": 12,
    "generated_at": "...",
    "summary": { ...与批量接口该企业条目相同的键... },
    ...服务自己的列表 / 树（§3）...
    "truncated": false                  // 任一列表超过上限（默认 500 项，§3 另有写的以 §3 为准）被截断时为 true
  }
}
```

列表项一律只含 id、名称（**系统 / 栏目 / 表单 / 模板 / 流程 / 页面 / 问卷标题等「搭建物」的名称可以给**，它们是元数据，不是业务正文）、类型、状态、计数、时间。

### 1.3 只读定义接口统一外壳

```
GET {base}{prefix}/customer-stats/{cid}/<kind>/{id}
200 { "code":"OK", "data": { "service":"forms", "company_id":12, "kind":"form_schema", "id":"345",
                             "name":"采购申请", "updated_at":"...", "definition": { ... } } }
404 NOT_FOUND   定义不存在，或不属于 {cid}（必须校验归属，跨企业一律 404）
```

`definition` 只放「定义」：字段表、流程图节点和连线、打印模板版式、页面结构 / 版本摘要、DF 画布。**必须剔除**：默认值里的业务数据样例、数据源连接串 / 口令（DF `df_external_connections` 整表不出）、AI 会话原文、任何 token。单个定义响应 ≤ 2 MB，超出返回 `413 DEFINITION_TOO_LARGE`。

---

## 2. 服务一览（W3 实现，custops 按此调用）

`{base}` = `http://127.0.0.1:<端口>`。custops 的 `.env` 里每个服务一个 `CS_SRC_<NAME>_URL` 和 `CS_SRC_<NAME>_TOKEN`（值由 `server/32-custops-service.sh` 从 jdy2.conf 现有口令写入，不新建口令）。URL 为空 = 该服务不接入（页签对应区块显示「未接入」）。

| service（`data.service`） | 端口 | `{prefix}`（customer-stats 前面的部分） | 口令头 | jdy2.conf 口令键 | 批量 | inventory | 定义 |
|---|---|---|---|---|---|---|---|
| company | 9207 | `/api/v1/internal` | `X-Internal-Service-Token` | `JDY2_INTERNAL_SERVICE_TOKEN` | ✔ | ✔ | ✔ dashboard / aggregate |
| users | 9206 | `/api/v1/internal` | `X-Internal-Service-Token` | 同上 | ✔ | ✔ | — |
| forms | 9202 | `/api/v1/internal` | `X-Internal-Service-Token` | 同上 | ✔ | ✔ | ✔ form_schema |
| workflow | 9203 | `/api/v1/internal` | `X-Internal-Service-Token` | 同上 | ✔ | ✔ | ✔ flow |
| print | 9212 | `/api/v1/internal` | `X-Internal-Service-Token` | 同上 | ✔ | ✔ | ✔ print_template |
| datafactory | 9210 | `/api/v1/internal` | `X-Internal-Service-Token` | 同上 | ✔ | ✔ | ✔ df_flow |
| oss | 9209 | `/api/v1/internal` | `X-Internal-Service-Token` | 同上 | ✔ | — | — |
| billing | 9225 | `/api/v1/internal/billing` | `X-Billing-Internal-Token` | `JDY2_BILLING_INTERNAL_TOKEN` | ✔ | ✔ | — |
| partner | 9229 | `/api/v1/internal/partner` | `X-Partner-Internal-Token` | `JDY2_PARTNER_INTERNAL_TOKEN` | ✔ | ✔ | — |
| market | 9226 | `/api/v1/internal/market` | `X-Market-Internal-Token` | `JDY2_MARKET_INTERNAL_TOKEN` | ✔ | ✔ | — |
| installer | 9227 | `/api/v1/internal/installer` | `X-Installer-Internal-Token` | `JDY2_INSTALLER_INTERNAL_TOKEN` | ✔ | ✔ | — |
| ai | 9213 | `/api/v1/ai/internal` | `X-Ai-Internal-Token` | `JDY2_AI_INTERNAL_TOKEN` | ✔ | ✔ | — |
| page | 9224 | `/api/v1/internal/page` | `X-Internal-Service-Token`（**不用** `page-internal` 那把 ai 专用口令；page `.env` 已有 `INTERNAL_SERVICE_TOKEN`） | `JDY2_INTERNAL_SERVICE_TOKEN` | ✔ | ✔ | ✔ page |
| survey | 9215 | `/api/v1/internal/survey` | `X-Internal-Service-Token`（survey `.env` 已有 `INTERNAL_SERVICE_TOKEN`；新路由组单独验，不挂 gateway.context） | `JDY2_INTERNAL_SERVICE_TOKEN` | ✔ | ✔ | — |
| docgen | 9223 | `/api/v1/internal/docgen` | `X-Docgen-Internal-Token` | `JDY2_DOCGEN_INTERNAL_TOKEN` | ✔ | ✔ | — |
| weboffice | 9214 | `/api/v1/internal/weboffice` | `X-Gateway-Internal-Token`（weboffice `.env` 没有 `INTERNAL_SERVICE_TOKEN`，新路由组单独验网关这把，不挂 gateway.context） | `JDY2_GATEWAY_INTERNAL_TOKEN` | ✔ | — | — |
| hardsys / crontab / qrstudio | — | **不新增接口**：二维码数、消息任务数由 company 从租户库计（§3.1）；hardsys 本波不展示 | — | — | — | — | — |

完整 URL 举例：`http://127.0.0.1:9225/api/v1/internal/billing/customer-stats?company_ids=12,13`、`http://127.0.0.1:9202/api/v1/internal/customer-stats/12/inventory`、`http://127.0.0.1:9202/api/v1/internal/customer-stats/12/forms/345/schema`。

> 上游服务（company / users / forms / workflow / print / datafactory / oss）的 internal 口令：overlay 里**新路由文件**自己挂一个验 `X-Internal-Service-Token` 的中间件（`hash_equals`；服务 `.env` 的 `INTERNAL_SERVICE_TOKEN` 为空 → 一律 403，fail-closed）。不要复用会对回环地址放行的旧逻辑。
> 如果某服务口令键在 jdy2.conf 里不存在（如 `JDY2_GATEWAY_INTERNAL_TOKEN` 在旧机器上没生成），custops 该源视为未接入，不报错。

---

## 3. 各服务的键与口径

表里每个键都**必须出现**在每家企业的条目里（取不到给 null）。「来源」写给 W3 参考，以服务内实际表为准。

### 3.1 company（9207）

**企业主数据清单**（custops 夜间快照的「名单」来源，只有 company 有这个接口）：

```
GET {base}/api/v1/internal/customer-stats/companies?after_id=0&limit=200     （limit ≤ 200，按 id 升序游标分页）
data: { "items": [ {...} ], "next_after_id": 200 | null }
```

| 键 | 类型 | 口径 / 来源 |
|---|---|---|
| id | int | companies.id |
| name | string | companies.name |
| code | string\|null | companies.code |
| status | string | `active` / `suspended` / `cancelled`（companies.status 原值，小写） |
| registered_at | time\|null | companies.registered_at（没有则 created_at） |
| provision_status | string\|null | companies.provision_status 原值 |
| creator_user_id | int\|null | companies.creator_user_id |
| cert_status | string | `none` / `pending` / `approved` / `rejected`（company_cert_applications 最新一条；没有 = none） |
| industry | string\|null | 认证资料里的行业，没有 null |
| region | string\|null | 认证资料里的省/市（如 `浙江省 杭州市`），没有 null |
| follower_names | string[] | company_follow_ups.followers_json 里的跟进人姓名（平台员工），没有 `[]` |

**批量统计** `GET {base}/api/v1/internal/customer-stats?company_ids=`（租户库 `jdy2_company_<cid>`）：

| 键 | 类型 | 口径 |
|---|---|---|
| exists | bool | companies 里有这一行 |
| tenant_db | bool | 租户库存在 |
| systems | int | system_apps 行数（未删除） |
| columns_total | int | system_columns 行数（未删除，含 group） |
| columns_by_type | object | `{group, form, flow_form, dashboard, aggregate, custom_page, other}` 各 int；node_type 不在前 6 种的计入 other |
| members | int | iam_user 行数（在职，非删除） |
| admins | int | iam_user 中 permission_level 为超管或管理员的人数 |
| depts | int | org_dept 行数 |
| dashboards | int | dashboard_definitions 行数 |
| aggregates | int | aggregate_definitions 行数 |
| qr_codes | int | 租户 qr_code 行数（表不存在 = 0） |
| msg_tasks | int | 租户 taskmessage 行数（表不存在 = 0） |
| tenant_db_mb | number | information_schema.TABLES 该租户库 data_length+index_length 合计 |
| owner_user_id | int\|null | 企业超管的 user_id |
| max_employees | int\|null | 当前配额（company 侧额度，没有 null） |

**inventory** `GET …/customer-stats/{cid}/inventory`：

```
data.systems: [ { "id": 3, "name": "采购系统", "sort": 1, "updated_at": "...",
                  "columns": [ { "id": 45, "parent_id": 0, "name": "采购申请", "node_type": "flow_form",
                                 "sort": 1, "updated_at": "..." } ] } ]          // columns 按 parent_id 平铺，前端自己组树
data.counts: { "qr_codes": 4, "msg_tasks": 2 }
```
上限：系统 200、每系统栏目 2000，超出截断并 `truncated:true`。

**定义** `GET …/customer-stats/{cid}/columns/{colId}`：dashboard / aggregate 栏目的定义（`kind` = `dashboard` / `aggregate`，`definition` = 原定义 JSON 去掉数据样例）；其他 node_type → 404。

### 3.2 users（9206）

| 键 | 类型 | 口径 |
|---|---|---|
| memberships | int | user_companies 该企业行数 |
| members_active | int | member_status = active |
| members_frozen | int | member_status ≠ active |
| last_entered_at | time\|null | MAX(user_companies.last_entered_at) |
| last_login_at | time\|null | 该企业成员 users.last_login_at 的最大值 |
| owner_user_id | int\|null | is_owner = 1 的 user_id |

inventory：`data.members: [ { "user_id", "member_status", "is_owner", "joined_at", "last_entered_at" } ]`（上限 2000；**不给姓名 / 手机**，成员页签姓名 / 脱敏手机走 company `/platform/customers/{id}/accounts`）。

### 3.3 forms（9202）

| 键 | 类型 | 口径 |
|---|---|---|
| tenant_db | bool | 同 company |
| forms_total | int | 有发布版的表单（含流程表单）个数（form_designer_definitions 按 column 去重） |
| records_total | int | form_instances_index 行数（未删除）；表不存在 0 |
| records_30d | int | 近 30 天（含今天，北京时间）created_at 的行数 |
| last_record_at | time\|null | MAX(created_at) |
| mongo_mb | number\|null | Mongo `jdy2_company_<cid>` dbStats 的 dataSize+indexSize；Mongo 连不上 null |

inventory：`data.columns: { "<colId>": { "records": 120, "records_30d": 3, "versions": 4, "last_record_at": "...", "updated_at": "..." } }`（按栏目号聚合，前端与 company 的栏目树合并）。

定义 `GET …/customer-stats/{cid}/forms/{colId}/schema`：`kind=form_schema`，`definition = { "version": 4, "published_at": "...", "fields": [ { "key", "label", "type", "required", "options"?: [...], "sub_fields"?: [...] } ], "layout"?: {...} }`（最新发布版；字段默认值里若是业务数据样例要去掉）。

### 3.4 workflow（9203）

| 键 | 类型 | 口径 |
|---|---|---|
| tenant_db | bool | |
| flows | int | 各系统 `system_<app>_approval_flows` 行数合计 |
| instances_total | int | `_instances` 合计 |
| instances_30d | int | 近 30 天发起的实例 |
| todo_open | int | `_tasks` 未完成（待办）个数 |

inventory：`data.columns: { "<colId>": { "flows": 1, "instances": 40, "instances_30d": 2, "flow_updated_at": "..." } }`。
定义 `GET …/customer-stats/{cid}/flows/{colId}`：`kind=flow`，`definition = { "nodes": [...], "edges": [...], "version": n }`（审批人只给 user_id / 角色 id，不给手机号）。

### 3.5 print（9212）

键：`tenant_db`、`templates`（各系统 print_templates 合计）。
inventory：`data.templates: [ { "id", "name", "system_id", "column_id", "updated_at" } ]`（上限 1000）。
定义 `GET …/customer-stats/{cid}/templates/{id}`：`kind=print_template`，`definition` = 模板版式 JSON（Mongo 正文），预览用空数据，不带任何记录。

### 3.6 datafactory（9210）

| 键 | 类型 | 口径 |
|---|---|---|
| flows | int | df_flows（company_id） |
| flows_published | int | 已发布 |
| schedules | int | 启用中的 df_flow_schedules |
| runs_30d | int | 近 30 天 df_flow_runs |
| runs_failed_30d | int | 其中失败 |
| result_tables | int | df_result_tables |
| result_rows | int\|null | 结果表行数估算（information_schema.TABLES.table_rows 合计，估算值） |

inventory：`data.flows: [ { "id", "name", "status", "published", "scheduled", "runs_30d", "runs_failed_30d", "last_run_at", "updated_at" } ]`。
定义 `GET …/customer-stats/{cid}/flows/{id}`：`kind=df_flow`，画布 JSON，**连接口令、连接串、SQL 里的字面量账号一律剔除**；外部连接只给 `{connection_id, type}`。

### 3.7 oss（9209）

键：`files`（oss_files 未删除，enterprise_id = cid）、`storage_mb`（SUM(size)）、`recycle_files`、`recycle_mb`（回收站）。无 inventory。

### 3.8 billing（9225）

| 键 | 类型 | 口径 |
|---|---|---|
| edition_code | string\|null | subscriptions.edition_code；无订阅行 null |
| edition_name | string\|null | editions 名称 |
| cycle | string\|null | MONTH / YEAR / null |
| sub_status | string | **归一化**：`trial`（is_trial 且未过期）/ `active` / `grace` / `expired`（过了宽限）/ `frozen`（company_settings.overage_suspended）/ `none`（无订阅行） |
| is_trial | bool | |
| is_paid | bool | edition 是付费版且非试用（FREE / INTERNAL / SANDBOX 为 false） |
| expires_at | time\|null | null = 永不过期 |
| grace_ends_at | time\|null | |
| wallet_cash_cents | int | wallets.cash_cents |
| wallet_gift_cents | int | |
| wallet_frozen_cents | int | |
| overage_pending_cents | int | overage_pending_micros / 10000，向上取整 |
| ai_points_month | int | 本月（北京时间自然月）usage_monthly 中 ai_points 的 used |
| ai_points_limit | int\|null | 本月上限（含资源包），null = 不限 |
| paid_12m_cents | int | 近 12 个月实付（payments 成功金额 − 退款） |
| quota_max_ratio | number\|null | 存量计量（成员、系统、记录、存储）used/limit 的最大值，0–1+，无上限的项不参与；全无上限 null |
| is_platform | bool | company_settings.is_platform |
| is_bridge | bool | company_settings.is_bridge |
| is_sandbox | bool | edition_code = SANDBOX |

inventory：
```
data.meters: [ { "meter_key":"ai_points", "name":"AI 点数", "used": 120, "limit": 500, "overage": 0 } ]      // 本月，43 项里有值或有上限的
data.usage_trend: [ { "month":"2026-07", "ai_points": 100, "max_records": 1200, "storage_mb": 30.5 } ]      // 近 6 个月
data.packs: [ { "id", "name", "remaining", "expires_at" } ]
```
订单 / 流水 / 订阅日志等**明细列表**不走这里：前端直接调网关已有的 `GET /api/v1/billing/admin/companies/{id}`、`/companies/{id}/orders`、`/companies/{id}/ledger`（W3 补后两个）。

### 3.9 partner（9229）

| 键 | 类型 | 口径 |
|---|---|---|
| source | string | `natural` / `partner`（有生效的 pr_bindings）/ `bridge`（由 billing is_bridge 决定，partner 不知道时给 natural）/ `market` / `platform`。partner 只需给 `natural` 或 `partner`；custops 合并时按 billing 覆盖 bridge |
| subject_id | int\|null | 当前生效绑定的服务商主体 |
| subject_name | string\|null | 服务商名称（企业名，非个人） |
| bound_at | time\|null | |
| active_days_30d | int | 近 30 天（含今天）pt_activity_days 有记录的天数 |
| active_days_prev_30d | int | 再往前 30 天 |
| dau | int | 昨天（北京时间）去重 user_id |
| wau | int | 近 7 天 |
| mau | int | 近 30 天 |
| last_active_day | date\|null | MAX(day) |
| complaints_open | int | ps_complaints 未结（client_company_id = cid） |
| complaints_open_high | int | 其中 severity 高 |
| delegations_active | int | dlg_delegations 进行中（customer_company_id = cid） |
| sandboxes | int | sbx_sandboxes（属于该客户的） |

inventory：
```
data.binding: { "subject_id", "subject_name", "source", "status", "bound_at", "effective_at" } | null
data.binding_changes: [ { "id", "action", "from_subject_id", "to_subject_id", "status", "created_at" } ]   // 上限 50
data.delegations: [ { "id", "partner_subject_id", "partner_name", "status", "scope", "started_at", "ended_at" } ]   // 上限 50
data.complaints: [ { "id", "status", "severity", "created_at" } ]     // 只元数据，不给正文；上限 50
data.active_trend_30d: [ { "day":"2026-11-09", "users": 3 } ]         // 30 个点，没有活跃的日子给 0
```

### 3.10 market（9226）

键：`licenses`、`licenses_active`（state 有效且未过期）、`orders`、`orders_paid_cents`（已支付合计）、`after_sales_open`。
inventory：`data.licenses: [ { "id", "product_code", "product_name", "state", "expires_at", "seats" } ]`、`data.orders: [ { "id", "order_no", "status", "amount_cents", "created_at" } ]`（最近 20）、`data.after_sales: [ { "id", "status", "created_at" } ]`（未结，上限 50）。

### 3.11 installer（9227）

键：`installations`、`installations_active`、`tasks_failed_90d`、`residuals`。
inventory：`data.installations: [ { "id", "product_code", "version", "system_id", "mode", "status", "sandbox", "demo", "readonly", "updated_at" } ]`、`data.tasks: [ { "id", "type", "status", "created_at", "finished_at" } ]`（最近 20）。

### 3.12 ai（9213）

| 键 | 类型 | 口径 |
|---|---|---|
| points_month | int | ai_usage_ledger 本月 points 合计 |
| calls_month | int | 本月调用次数 |
| failed_month | int | 本月失败次数 |
| gen_sessions | int | ai_gen_sessions（AI 建系统）累计 |
| insight_sessions | int | ai_insight_sessions（问数）累计 |
| tools | int | ai_tools（该企业的） |
| tool_runs_30d | int | 近 30 天 ai_tool_runs |

inventory：`data.by_scene: [ { "scene", "calls", "points", "failed" } ]`（本月）、`data.by_model: [ { "model", "calls", "points", "tokens" } ]`（本月）、`data.top_users: [ { "user_id", "points" } ]`（本月 Top10）、`data.gen_sessions: [ { "id", "status", "created_at", "duration_s" } ]`（最近 20，**不给提示词 / 回复原文**）、`data.tools: [ { "id", "name", "status", "visibility", "runs_30d" } ]`。

### 3.13 page（9224）

键：`pages`、`pages_published`。
inventory：`data.pages: [ { "id", "title", "status", "published_at", "updated_at", "versions" } ]`。
定义 `GET …/customer-stats/{cid}/pages/{id}`：`kind=page`，`definition = { "version", "components_summary": [ { "type", "count" } ], "source_digest": "前 2000 字符，去掉内嵌 token / URL 查询串" }`。

### 3.14 survey（9215）

键：`surveys`、`surveys_published`、`responses`（答卷数）、`responses_30d`。
inventory：`data.surveys: [ { "id", "title", "status", "responses", "updated_at" } ]`（**不给答卷**）。

### 3.15 docgen（9223）

键：`rules`、`rules_enabled`、`jobs_30d`、`jobs_failed_30d`。
inventory：`data.rules: [ { "id", "name", "enabled", "source_column_id", "target_column_id", "updated_at" } ]`。

### 3.16 weboffice（9214）

键：`files`、`versions`、`storage_mb`。无 inventory。

---

## 4. custops-service 对网关的 API（W5 用）

### 4.1 入口与身份

- 浏览器 → 网关 `/api/v1/platform/customer-center/<path>` → custops `http://127.0.0.1:9232/api/v1/platform/customer-center/<path>`（路径原样、query 原样）。
- 网关守卫：平台企业（company 1）的**超管或管理员**（同 `/billing/admin/*` 的判断）；否则网关直接 `403 {"code":"PLATFORM_ONLY"}`，不转发。
- 网关盖头：`X-Custops-Gateway-Token`、`X-Company-Id`、`X-User-Id`、`X-Company-Role`、`X-Platform-Admin: 1`、`X-Forwarded-For`；custops 不认浏览器发来的同名头。
- custops 不可用（连不上 / 未配置）→ 网关 `503 {"code":"CUSTOPS_UNAVAILABLE"}`。
- 开关 `CUSTOMER_CENTER_ENABLED=false`（网关 .env）→ 菜单不下发、转发 `404`。
- 返回格式统一 `{code, message, data}`，`code = "OK"` 为成功。分页参数 `page`（从 1 起）、`page_size`（默认 20，≤ 100）。
- 本波**只读**（D6），唯一的写接口是标签（custops 自己的数据）和「刷新快照」；都写审计。

### 4.2 接口清单

路径都相对 `/api/v1/platform/customer-center`。

| 方法 | 路径 | 说明 |
|---|---|---|
| GET | `/customers` | 客户列表（查快照，不实时扇出），筛选 / 排序见 4.3 |
| GET | `/stats` | 统计卡 |
| GET | `/filters` | 筛选项选项（版本、服务商、标签、地区、行业） |
| GET | `/customers/{id}/overview` | 概况页签（快照 + 实时 company 主数据 + 趋势） |
| GET | `/customers/{id}/tabs/{tab}` | 其余页签，实时扇出，`tab` 见 4.5 |
| GET | `/customers/{id}/definitions/{service}/{kind}/{defId}` | 只读定义查看（写审计）；`service`/`kind` 见 4.6 |
| GET | `/tags` | 全部手工标签 `[ {id, name, color, customers} ]` |
| POST | `/tags` | 新建标签 `{name ≤20 字, color?}` → `{id,...}`；同名 409 `TAG_EXISTS` |
| DELETE | `/tags/{id}` | 删除标签（同时解除所有客户上的这个标签） |
| PUT | `/customers/{id}/tags` | 覆盖该客户的手工标签 `{tag_ids: [1,2]}`（≤20 个） |
| POST | `/customers/{id}/refresh` | 立即重算这一家的快照（同步，≤ 5s），返回新的 overview |
| GET | `/sources` | 数据源状态：`[ {service, configured, circuit: "closed"\|"open"\|"half_open", last_ok_at, last_error_at, fail_count} ]` 与最近一次夜间快照 `{started_at, finished_at, companies, failed_sources[]}` |

### 4.3 `GET /customers`

query（全部可选）：

| 参数 | 取值 |
|---|---|
| keyword | 企业名 / 企业号 / 编码 模糊 |
| edition | edition_code，可逗号多选 |
| sub_status | `trial,active,grace,expired,frozen,none` 多选 |
| company_status | `active,suspended,cancelled` 多选 |
| source | `natural,partner,bridge,market,platform` 多选 |
| subject_id | 服务商主体 id |
| activity | `active,low,dormant,lost` 多选（4.4） |
| expire_within | `7` / `30` / `60` / `90`（天，只看 expires_at 在 [今天, 今天+N]） |
| health_min / health_max | 0–100 |
| risk | `high,medium,low` 多选 |
| tag_id | 手工标签 id，可多选（任一命中） |
| registered_from / registered_to | `YYYY-MM-DD` |
| cert_status | `none,pending,approved,rejected` |
| wallet_min / wallet_max | 元（数字，后端换算分；比较的是 cash+gift） |
| has_apps | `1` / `0`（licenses_active > 0） |
| has_open_complaints | `1` / `0` |
| industry / region | 精确 |
| include_hidden | `1` 时包含平台企业、SANDBOX、身份桥企业（默认隐藏） |
| sort | 快照列名（4.4 里标 S 的列），默认 `registered_at` |
| order | `asc` / `desc`（默认 desc） |
| page / page_size | |

返回：
```
data: {
  "items": [ <CustomerRow> ],
  "total": 132, "page": 1, "page_size": 20,
  "snapshot_date": "2026-12-08",          // 列表数据是哪一天的快照（null = 还没跑过）
  "snapshot_at": "2026-12-08T02:10:00+08:00"
}
```

### 4.4 CustomerRow（快照一行；概况、列表共用）

| 键 | 类型 | 说明 | S |
|---|---|---|---|
| company_id | int | | S |
| name | string | | S |
| code | string\|null | | |
| company_status | string | active / suspended / cancelled | S |
| registered_at | time\|null | | S |
| cert_status | string | | |
| industry / region | string\|null | | |
| edition_code / edition_name | string\|null | | S（edition_code） |
| cycle | string\|null | | |
| sub_status | string | 见 3.8 | S |
| is_trial / is_paid | bool | | |
| expires_at | time\|null | | S |
| days_left | int\|null | 到期剩余天数（北京时间，按日），已过期为负；永不过期 null | S |
| wallet_balance_cents | int\|null | cash + gift | S |
| overage_pending_cents | int\|null | | |
| members_total | int\|null | users.members_active（取不到退 company.members） | S |
| members_active_30d | int\|null | partner.mau | S |
| active_days_30d | int\|null | | S |
| last_active_at | time\|null | max(partner.last_active_day, users.last_entered_at, forms.last_record_at) | S |
| systems | int\|null | | S |
| forms_total | int\|null | columns_by_type.form + flow_form | S |
| records_total | int\|null | | S |
| ai_points_month | int\|null | | S |
| storage_mb | number\|null | oss.storage_mb + forms.mongo_mb + company.tenant_db_mb（有一个取不到就只加能取到的，并在 data_gaps 里记） | S |
| licenses_active | int\|null | | S |
| complaints_open | int\|null | | S |
| source | string | natural / partner / bridge / market / platform | |
| subject_id / subject_name | int / string\|null | 服务商 | |
| activity | string | `active` / `low` / `dormant` / `lost` / `unknown` | |
| activity_score | int\|null | A 分，0–100 | S |
| health_score | int\|null | 0–100 | S |
| health_color | string | `green` ≥70 / `yellow` 40–69 / `red` <40 / `gray`（数据不足） | |
| risk | string | `high` / `medium` / `low` | S |
| potential | string | `high` / `medium` / `low` | |
| risk_reasons | string[] | 如 `["expire_30d","inactive_14d","complaint_high"]`，前端映射中文（4.7） | |
| tags | `{id,name,color}[]` | 手工标签 | |
| follower_names | string[] | 跟进人 | |
| hidden_kind | string\|null | `platform` / `sandbox` / `bridge`：默认隐藏的原因 | |
| data_gaps | string[] | 这一行哪些源当次没取到（如 `["ai","oss"]`）；空数组 = 齐全 | |
| snapshot_at | time | 这一行的采集时间 | S |

评分口径（v1，规则版本 `rules_version: 1`，见 A2 §3.3；权重在 custops `config/custops.php`）：
- A = 60×min(1, active_days_30d/20) + 40×min(1, (mau/members_total)/0.5)；`activity`：A≥60 active，30–59 low，<30 且 last_active_at 在 7 天内 dormant……按 A2：A<30 → dormant；30 天无活跃 → lost；没有任何活跃数据 → unknown。
- health = 0.35A + 0.25U + 0.15B + 0.15P + 0.10E（U：records_30d 与 ai_points_month 的平台分位分；B：min(1, forms_total/10)×100；P：付费 60 + 无欠费 20 + 到期>30 天 20；E：100 − 未结投诉×30 − 失败安装任务×10，下限 0）。
- risk / potential 同 A2 §3.3。早期活跃数据不足（partner 源不可用）时 A 用 users.last_entered_at 估算，`health_color = gray` 的条件：partner 与 users 都取不到。

### 4.5 `GET /customers/{id}/overview` 与 `GET /customers/{id}/tabs/{tab}`

**页签级降级**：每个页签由若干「区块（section）」组成，每个区块对应一个数据源；任一源失败只影响自己的区块。HTTP 永远 200（企业不存在 404 `CUSTOMER_NOT_FOUND`）。

```
data: {
  "company_id": 12,
  "tab": "build",
  "partial": true,                         // 有区块不是 ok
  "sections": {
     "company":  { "status": "ok", "data": { ... inventory.data ... }, "fetched_at": "..." },
     "forms":    { "status": "timeout", "data": null, "message": "暂不可用" },
     "print":    { "status": "circuit_open", "data": null, "message": "暂不可用" },
     "hardsys":  { "status": "not_configured", "data": null, "message": "未接入" }
  }
}
```

区块 `status`：`ok` / `timeout` / `error`（非 200 或非 JSON）/ `circuit_open`（该源近期连续失败，熔断中，直接跳过）/ `not_configured`（未接入）。前端：非 ok 的区块显示「暂不可用」（not_configured 显示「未接入」），其他区块照常渲染。区块 `data` 就是 §3 对应服务 inventory 的 `data`（去掉外壳的 code/message）。

| tab | 区块（section 键）与内容 | 前端另行直调网关已有接口 |
|---|---|---|
| overview（独立路径 `/overview`） | `snapshot`（CustomerRow）、`company`（§3.1 名单接口里该企业那一项，实时）、`activity`（partner inventory 的 `active_trend_30d` + `binding`）、`billing`（billing customer-stats 该企业条目，实时）| — |
| members | `users`（§3.2 inventory）、`company`（§3.1 批量条目：admins、depts、max_employees）| 成员姓名 / 脱敏手机 / 级别：`GET /api/v1/platform/customers/{id}/accounts`（上游，仅平台超管） |
| billing | `billing`（§3.8 inventory：meters / usage_trend / packs）| 订阅与钱包、订单、流水：`GET /api/v1/billing/admin/companies/{id}`、`/orders`、`/ledger`；合同：`GET /api/v1/platform/customers/{id}/contracts` |
| usage | `billing`（同上，前端只用 meters / usage_trend）| — |
| apps | `market`、`installer` | 跳 market-installs（带企业号） |
| build | `company`、`forms`、`workflow`、`print`、`datafactory`、`page`、`ai`（只用 tools）、`survey`、`docgen` | — |
| ai | `ai`（§3.12 inventory）| — |
| storage | `oss`、`forms`、`company`、`weboffice`、`datafactory`（这几个只有批量统计没有 inventory 的，`data` = customer-stats 该企业条目）；另加 `trend`：custops `cs_metric_daily` 近 30 天 `{date, storage_mb, records_total}` | — |
| partner | `partner`（§3.9 inventory）| 跳 partner-referral |
| tickets | `partner`（complaints）、`market`（after_sales）| — |
| followup | `tags`（custops 手工标签）、`company`（follower_names）| 跟进记录：`GET /api/v1/platform/customers/{id}/follow-up`（上游） |
| logs | `audit`：custops 对该企业的平台操作审计（本地 outbox 与 log-service 合并前，只给 custops 自己记的；`[ {at, actor_user_id, action, target, result} ]`，最近 100）| 本企业登录 / 操作时间线：跳日志中心（W1） |

### 4.6 只读定义 `GET /customers/{id}/definitions/{service}/{kind}/{defId}`

| service | kind | 转到 |
|---|---|---|
| forms | form_schema | forms `…/customer-stats/{cid}/forms/{defId}/schema`（defId = 栏目号） |
| workflow | flow | workflow `…/customer-stats/{cid}/flows/{defId}`（defId = 栏目号） |
| print | print_template | print `…/customer-stats/{cid}/templates/{defId}` |
| datafactory | df_flow | datafactory `…/customer-stats/{cid}/flows/{defId}` |
| company | dashboard / aggregate | company `…/customer-stats/{cid}/columns/{defId}` |
| page | page | page `…/customer-stats/{cid}/pages/{defId}` |

- `defId`：1–64 位 `[A-Za-z0-9_-]`；其他组合 → 404 `DEFINITION_KIND_UNKNOWN`。
- 返回 = 源服务的 `data` 原样（§1.3）。源失败 → `502 {"code":"SOURCE_UNAVAILABLE"}`；源 404 → 404 `NOT_FOUND`。
- 每次调用（含失败）写一条审计 `customer.definition.view`（L1）。

### 4.7 `risk_reasons` 枚举（前端映射中文）

`expire_30d` 到期 ≤30 天 / `expire_60d` 到期 ≤60 天 / `overage` 有欠费 / `inactive_14d` 连续 14 天无活跃 / `activity_drop` 活跃天数环比降 ≥50% / `low_activity` 活跃度偏低 / `complaint_high` 有高等级未结投诉 / `complaint_open` 有未结投诉 / `install_failed` 近 90 天有失败安装任务。

### 4.8 `GET /stats`

```
data: { "total": 132, "new_this_month": 8, "paid": 20, "trial": 15, "expiring_30d": 6,
        "high_risk": 4, "dormant": 30, "snapshot_date": "2026-12-08" }
```
口径：均基于最新快照、默认排除隐藏企业（`include_hidden=1` 时包含）。

### 4.9 `GET /filters`

```
data: { "editions": [ {code, name} ], "subjects": [ {id, name} ], "tags": [ {id, name, color} ],
        "industries": ["..."], "regions": ["..."] }
```
（全部从快照里 DISTINCT，不实时扇出。）

### 4.10 custops 错误码

| HTTP | code | 场景 |
|---|---|---|
| 403 | `CUSTOPS_FORBIDDEN` | 网关口令不对（浏览器直连 custops） |
| 403 | `PLATFORM_ONLY` | 没有 `X-Platform-Admin: 1` |
| 404 | `CUSTOMER_NOT_FOUND` | 企业号在快照和 company 里都没有 |
| 404 | `TAB_UNKNOWN` / `DEFINITION_KIND_UNKNOWN` / `NOT_FOUND` | |
| 409 | `TAG_EXISTS` | |
| 422 | `VALIDATION_FAILED` | 参数不对，`data.errors` 为字段 → 消息 |
| 429 | `HTTP_429` | 刷新太频繁（同一企业 30s 内一次） |
| 502 | `SOURCE_UNAVAILABLE` | 定义查看的源服务不可用 |
| 503 | `CUSTOPS_UNAVAILABLE` | 网关连不上 custops |

---

## 5. 审计事件（custops 写 log-service，契约 D2）

kind=`audit`，`source = custops`（由 `X-Service-Name` 决定），`source_id = cs_audit_outbox.id`（幂等），`side = platform`。写入格式按 `W1-ingest接口.md` §2：级别 L0–L3 投递时换成 W1 的 `level` 1–4（L0→1、L1→2），摘要放 `diff`。

| action | 级别 | 时机 | target |
|---|---|---|---|
| `customer.list.view` | L0 | 每次列表查询（记筛选条件摘要、返回行数） | — |
| `customer.detail.view` | L0 | 每次 overview / tab | company_id + tab |
| `customer.definition.view` | L1 | 每次定义查看 | `service:kind:defId` |
| `customer.tags.update` | L1 | 改客户标签 | company_id，diff = 前后 tag_ids |
| `tag.create` / `tag.delete` | L1 | | tag id / name |
| `customer.snapshot.refresh` | L1 | 手工刷新 | company_id |

字段：`at`（UTC）、`request_id`（网关 X-Request-Id，没有则 custops 生成）、`company_id`（受影响企业）、`actor_user_id`、`actor_company_id`（=1）、`module = customer-center`、`action`、`target_type`、`target_id`、`method`、`route`、`result`（success / fail）、`error_code`、`level`、`ip`、`duration_ms`。**不记** query 里的关键词原文以外的任何个人信息（关键词本身记摘要：前 20 字）。

log-service 不可用 / 未配置：写 custops 本地 `cs_audit_outbox`，每分钟重投（单批 ≤500），**不阻塞业务请求**。W1 的 `packages/jdy-log-client` 交付后改用它（outbox 表结构兼容）。

---

## 6. 前端 mock 要点（W5）

- 列表 / 概况的数字都可能是 `null`：显示「—」并在悬浮提示「数据暂缺」；`data_gaps` 非空时行尾显示小灰点。
- 页签按 `sections[*].status` 分块渲染；整个请求失败（网络 / 5xx）才整页报错。
- 定义查看器：forms → 表单设计器只读渲染；workflow → 流程图只读；print → 打印预览空数据；datafactory → 画布只读；page → 结构摘要。**所有保存入口关闭**。
- 手机号：本接口不返回手机号；成员页签的手机号来自上游 accounts 接口，前端一律按 `138****1234` 再脱敏一次。
