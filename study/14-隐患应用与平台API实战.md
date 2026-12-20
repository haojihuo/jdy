# 14 · 隐患随手拍应用与平台 API 实战手册

> 负责范围：`apps/yinhuan/`（用脚本通过平台 API 搭出来的「隐患随手拍安全管理系统」）+ `skills/jdy-cloud/`（WorkBuddy 技能包 / `jdy.py` CLI）。
> 目的：从一个真实跑通的业务系统反推平台 API 的**实际**用法与数据格式；后续改需求时直接查。
> 约定：本文不写任何密码 / token / 密钥值。凭据一律走环境变量 `JDY_MOBILE / JDY_PASSWORD / JDY_COMPANY_ID`。
> 路径相对仓库根 `/Users/apple/Desktop/claude-project/low-code/`。行号以 2026-12-06 的本地代码为准。

---

## 1. 概述

| 项 | 说明 |
|---|---|
| 是什么 | 一个「安全隐患上报 → 分派 → 整改 → 验证 → 复核 → 关闭」的闭环系统，**完全用 Python 脚本调平台网关 `/api/v1` 搭出来**，没有手工在设计器里拖 |
| 跑在哪 | 5174 测试环境（`JDY_BASE_URL` 默认 `https://jdy-cloud.jdyclouds.com`），企业 2（无限测试企业），系统 id = 4 |
| 底座 | `apps/yinhuan/common.py` 把 `skills/jdy-cloud/scripts/jdy.py` 加进 `sys.path`，复用它的 `Client`（登录、token 缓存、401 重登）和 `sys_headers`。所以**技能包 CLI 就是隐患应用的 HTTP SDK** |
| 幂等机制 | 每一步建出的 id 写 `apps/yinhuan/state.json`；重跑时已建的跳过；`--force` 重新下发 |
| 产物留档 | 每次发出去的载荷写到 `apps/yinhuan/out/*.json`（form-definition / approval-flow / print-* / flow-* / dashboard / message-* 等），是**最好的请求体样本库** |
| 涉及的平台服务 | 网关、company-service（系统/栏目/发布）、forms-service（表单定义/实例）、workflow-service（审批流/运行时）、print-service（打印模板）、datafactory-service（数据流）、仪表盘（system-apps/.../dashboard）、oss（文件）、crontab 消息中心（**不经网关**）、docgen-service（单据生成规则） |

一句话结论：**平台能力 = 表单 schema（forms）+ 审批流快照（workflow）+ 打印 TemplateData（print）+ 数据流（datafactory）+ 仪表盘 widgets（dashboard）+ 消息任务（crontab）**，六块各自独立存储、只靠 `system_id / column_id / 字段 code` 串起来。改需求时要清楚动的是哪一块。

---

## 2. 隐患系统业务设计

### 2.1 系统结构（state.json 实录）

```
系统 4「隐患随手拍安全管理系统」
├─ 分组 184「隐患治理」
│   ├─ flow_form 185「隐患上报与治理」   definition 200（已发布）  审批流 2   打印模板 1/2/3   消息任务 3/4/17/18/19
│   └─ form      188「随手拍记录」       definition 201（已发布）  单据生成规则 1（→ 185，按子表行拆单）
└─ 分组 186「统计分析」
    └─ dashboard 187「隐患治理看板」      dashboard definition 14（数据来自数据流 25 / 27）
数据工厂：数据源 cube_4_185；数据流 25「隐患治理明细」、27「区域治理统计」（every_10m 重算）
```

### 2.2 state.json 每个键的含义

| 键 | 含义 | 写入者 |
|---|---|---|
| `system_id` | 系统 id（按名字查重） | build.py base |
| `group_main` / `group_stat` | 两个分组栏目 id | base |
| `col_hazard` / `col_dashboard` / `col_snap` | 流程表单 / 看板 / 随手拍栏目 id | base / snap |
| `definition_id` / `snap_definition_id` | 最新保存的表单定义 id（**每次保存都会新增一条**） | base / snap |
| `published_definition_id` / `snap_published_definition_id` | 已发布的定义 id；与上面不等 → 需要重新发布 | base / snap |
| `admin_member` | `{id, name}`：当前账号在组织里的成员 id（iam_user_id，字符串）。安全管理员 / 复核人 / 兜底人都用它 | base |
| `approval_flow_id` | 审批流 id | base |
| `print_templates` | `{notice, receipt, report}` → 模板 id | print |
| `df_source_code` | 数据工厂数据源编码 `cube_{system}_{column}` | flows |
| `flows` | `{detail: 25, area: 27}` 数据流 id | flows |
| `dashboard_definition_id` | 仪表盘定义 id（每次保存新增） | dashboard |
| `message_tasks` | 消息中心任务 id（字符串） | messages |
| `demo_records` / `demo_approvals` | 演示数据：位置 → mongo_instance_id / 审批实例 id | demo_data.py |
| `docgen_rule_id` / `docgen_test_*` | 单据生成规则与测试数据 | docgen_test.py |
| `msg_test_*` / `auto_test` | 消息推送 / 自动生成实测的临时数据（测完清空） | msg_test.py / auto_test.py |

### 2.3 「隐患上报与治理」表单（`form_def.py`）

一条记录 = 一条隐患全生命周期。字段 **id 与 code 取同一个值**（这是关键设计：审批流 `fieldId`、打印 `fieldCode`、数据工厂 `field_code`、消息 `{{code}}` 都能直接用同一个名字）。布局 `layoutMode: double`。

| 区 | 字段 code | 类型 | 要点 |
|---|---|---|---|
| 一、上报 | `hazard_no` | serial_number | 规则 literal `HD` + date `yyyyMMdd` + counter 4 位按天重置 → 形如 `HD-20261203-0001`（服务端用 `-` 连接各段） |
| | `source` | select | 默认「员工随手拍」 |
| | `reporter` | member_picker | `defaultCurrentAccount`，必填、只读 |
| | `report_dept` | department_picker | `defaultCurrentDepartment`，只读 |
| | `report_time` | date_time `YYYY-MM-DD HH:mm:ss` | `defaultCurrentTime`，只读 |
| | `area` / `location` / `category` | select / input_text / select | 区域 8 项、类别 32 项（`CATEGORIES`） |
| | `risk_level` | radio（带颜色） | 一般/较大/重大，默认一般 |
| | `description` / `photos` / `suggestion` / `legal_basis` | textarea / image_upload / textarea ×2 | 照片必填 1–9 张 |
| 二、分派 | `rectifier` `verifier` `rectify_deadline` `verify_deadline` `assign_remark` | member×2 / date×2 / textarea | **全部 readonly**，由审批节点开 editable；两个期限**故意不设缺省值**（见 §2.6） |
| 三、整改 | `rectify_measures` `rectify_amount` `rectify_finished_at` `rectify_photos` `rectify_remark` | | readonly，整改节点可编辑 |
| 四、验证 | `verify_result`(合格/不合格) `verify_time` `verify_opinion` `verify_photos` | | readonly，验证节点可编辑 |
| 五、复核 | `review_result`(通过/退回) `reviewer` `review_time` `review_opinion` | | readonly，复核节点可编辑 |

设计要点：**表单上只读 + 审批节点授权「可编辑」** 实现分段填写。服务端 `FormReadonlyValueGuard` 会在写入时剔除只读字段值（新增时有默认值的除外；审批人编辑不剔除），所以「接口直接写只读字段」是写不进去的（PATCH 回 200 但值不变）。

### 2.4 审批流（`approval_def.py`）

```
待分派(appr_assign) → 待整改(appr_rectify) → 待验证(appr_verify) → 待复核(appr_review) → 结束
 指定成员=安全管理员     成员字段 rectifier      成员字段 verifier       指定成员=复核人
 或签 any               会签 all               会签 all               或签 any，抄送发起人
 同意=分派               同意=提交整改           同意=验证通过           同意=复核通过
 拒绝=不予受理(终止)      退回=退回重新分派        退回=驳回整改           退回=退回验证
 退回=退回补充(resume=current)
 空审批人：pause         空审批人：toMember→管理员 同左                   pause
```

- 驳回一律用 `rollback`（`scope: prev`，`commentRequired: true`），不用 `reject`（拒绝 = 整单终止、不能重提）；只有分派节点开 `reject` 当「不予受理」。
- 节点 `fields` 给出该节点可编辑的字段（`visibility: editable`），验证节点额外开了 `rectify_deadline`（驳回时可顺手重设期限）。
- `settings.revokeRule = before_approve`。
- 不开 `autoApprove`：上报人恰好是整改人等情况也要本人处理。

### 2.5 打印模板（`print_def.py`）

三套模板都挂在栏目 185：`notice`《事故隐患整改通知书》（设为默认）、`receipt`《整改回执暨验证意见书》、`report`《治理闭环报告（一患一档）》。A4 竖版、12 列共 678px、红头 + 宋体/仿宋。审批意见取不到，各环节内容都印表单字段；签字栏留手签。详细硬约束见 §4.7。

### 2.6 消息推送（`messages.py`，消息中心 crontab）

**审批流本身不发任何消息**（只在审批中心多一条待办），所以提醒挂在表单上：

| key | 类型 | 收件人 | 触发 | 说明 |
|---|---|---|---|---|
| new | `types=data`（新数据提交） | 指定成员：安全管理员 | 首次提交 | |
| major | data + 条件 `risk_level eq 重大` | 安全管理员 | 首次提交 | `level=urgent`、要求确认已读 |
| rectify_due | `types=form`（表单日期） | 表单成员字段 `rectifier` | `rectify_deadline` 前 15 小时 = 前一天 09:00 | |
| rectify_over | form | `rectifier` | 期限后 33 小时 = 后一天 09:00 | `important` |
| verify_due | form | `verifier` | `verify_deadline` 后 9 小时 = 当天 09:00 | |

已知限制（脚本 docstring 实测记录）：日期提醒是在「日期字段值变化」那一刻排期、收件人当时定死；单据办结/删除不会取消已排作业；所以期限字段不设缺省值，强制在分派时与整改人一起填。

### 2.7 数据工厂与看板（`flows.py` / `dashboard_def.py`）

- 数据工厂**读不到审批状态**，「治理阶段」用公式按各环节字段倒推（`STAGE`，flows.py:44）：复核通过→已关闭；没整改人→待分派；没完成时间→待整改；验证时间空或早于完成时间→待验证；验证不合格→待整改；复核时间空或早于验证时间→待复核。「不予受理」在表单上无痕迹，仍算待分派。
- `detail`：21 个原字段 + 8 个公式列（治理阶段、是否关闭、是否逾期、上报月份、关闭/未关闭/逾期标记、统计时间）。
- `area`：input → field(打标记) → aggregate(按所属区域 count/sum) → output。
- 看板 12 个组件：5 张数字卡、2 饼图、1 折线、2 柱图、3 明细表；**全部来自数据流**（不直接读表单，否则两种来源的数对不上）。

### 2.8 随手拍 → 单据生成（`snap_def.py` / `docgen_test.py`）

「随手拍记录」（普通表单 188）= 一组照片 + 子表 `hazards`（每行一条隐患）。docgen 规则 `split_mode: row` 把每一行生成一张「隐患上报与治理」单，主表字段 `kind: root` 映射、子表列 `kind: row` 映射、`source` 用 `kind: const`。为将来 AI 识图自动填子表做准备。

---

## 3. 搭建脚本流程

### 3.1 入口与顺序

```bash
cd apps/yinhuan        # 先 export JDY_MOBILE / JDY_PASSWORD / JDY_COMPANY_ID（不要写进文件）
python build.py base        # 系统 → 栏目 → 表单定义 → 发布 → 审批流
python build.py snap        # 随手拍记录表单
python build.py print       # 三套打印模板 + 设默认
python build.py flows       # 数据源登记 → 数据流保存/发布/定时
python build.py dashboard   # 依赖 flows：取数据流字段 id → 保存仪表盘 → 发布
python build.py messages    # 消息中心 5 条任务并启用
python build.py status      # 打印 state.json
python demo_data.py         # 10 条演示数据，停在不同环节（--list / --purge）
python e2e.py <mongo_id>    # 一条隐患走完全流程（含驳回、复核退回）
```

修改策略：`base --force` 重新保存定义并发布 + 审批流新开版本；`base --force --keep-flow` 只重发表单不动审批流（在办单据不受影响）；dashboard 每次都重新生成+发布；messages `--force` 会删掉重建（**旧任务名下已排作业随之失效**，慎用）。

### 3.2 step_base 的接口时序（build.py:39-118）

1. `GET /system-apps` 按名字查重 → 无则 `POST /system-apps {name}`
2. `POST /system-apps/{sid}/columns {node_type, name, parent_id?}` ×4
3. `POST /forms/designer/definitions {system_id, column_id, schema, form_key:"hazard"}`（带 `X-System-Id`）
4. 发布前准备：`GET /auth/me` + `GET /org/members?page=1&page_size=200` 找到自己的成员 id；`GET/PUT /system-apps/{sid}/access-members {iam_user_ids}`（**custom 发布范围里的人必须先是系统访问成员**）
5. `PUT /system-apps/{sid}/columns/{col}/publish {definition_id, scopes:[...]}`
6. 审批流：`GET /approval-flows/current?system_id&column_id`；已有 → `POST /approval-flows/versions` 拿新版本 id；`POST /approval-flows {system_id, column_id, flow, id?}`；`POST /approval-flows/{id}/enable {system_id}`

### 3.3 运行时动作（runtime.py `Hazard` 类）

| 方法 | 接口 |
|---|---|
| `upload(path)` | `POST /api/v1/oss/files`（multipart）→ `GET /oss/files/{id}` 取 `access_url` → 拼成图片字段项 |
| `create(values)` | `POST /forms/instances {definition_id, system_id, column_id, submit_mode:"submit", root_values}` |
| `patch(mid, values)` | `PATCH /forms/instances {..., mongo_instance_id, root_values}` |
| `detail(mid)` | `GET /forms/instances/detail?...&mongo_instance_id=` |
| `todos()` | `GET /approval-runtime/tasks/mine?system_id&status=pending&page=1` |
| `instance(id)` | `GET /approval-runtime/instances/{id}?system_id=` |
| `act(task, action, comment, target)` | `POST /approval-runtime/tasks/{task_id}/actions {system_id, action, comment?, target_node_id?}` |

办理模式（demo_data / e2e 通用）：**先 PATCH 写本节点可编辑字段 → 再对待办 act**；每步先核对待办的 `node_id` 是否为预期节点，对不上就停（因此可重复执行）。

### 3.4 其它脚本一览

| 脚本 | 性质 | 用途 |
|---|---|---|
| `demo_data.py` | 写 | 10 条〔演示〕隐患，stage = report/assign/rectify/reject/verify/close |
| `demo_photos.py` | 本地 | 用 PIL 画示意图到 `demo/`（找 Windows 字体，Mac 上会退回默认字体） |
| `e2e.py` | 写 | 单条走全流程 |
| `msg_test.py` | 写 | 消息推送实测（建/改/分派/关闭/删测试单，临时任务） |
| `docgen_test.py` | 写 | 单据生成规则实测（rule/snap/gen/edge/gapcheck/clean） |
| `auto_test.py` | 写 | 单据生成「自动触发」实测：建 3 张临时流程表单 + 4 条规则 A/B/C/D，测链式生成、条件回头路、拒绝触发、撤回、require |
| `rowid_test.py` | 写（测完删） | 验证整单 PATCH 后子表 `mongo_line_id` 会不会变 |
| `probe.py` / `peek*.py` / `auto_ids.py` / `auto_peek.py` / `_check_*.py` | 主要只读 | 摸接口回包形状、看别的系统字段写法、量耗时 |
| `dev_time.py` / `auto_time2.py` | 只读 | 接口耗时测量 |

---

## 4. 平台 API 实战手册

### 4.0 通用约定

- 基址：`{BASE}/api/v1`；所有请求 `Authorization: Bearer <token>`，`Accept: application/json`，JSON 体。
- **表单引擎 / 打印**（`/forms/*`、`/print-templates/*`）要求请求头 `X-System-Id: <system_id>`，且与 body/query 的 `system_id` 一致（`jdy.sys_headers()`）。
- 网关从 token 解出 company_id / user_id，业务接口**不用再传企业 id**。
- 回包形状不统一：有的直接是对象，有的是 `{items:[...]}`，数据工厂 / 消息中心还会再包一层 `{ok, message, data}`。脚本里到处是 `_d()` / `_unwrap()` / `x.get("items") or x` 的兼容写法——调用方要做同样的兼容。
- 504 ≠ 失败：建企业、flow_form 首次提交、保存数据流都出现过 nginx 504 但后端已完成，先查再重试。
- 错误：422 看 `errors`；403 多为权限 / 套餐只读（`SUBSCRIPTION_EXPIRED`）；409 如 `SYSTEM_APP_HAS_COLUMN_DATA`、租户库未就绪。

### 4.1 登录

```http
POST /api/v1/auth/companies        {"username": "<手机号>", "password": "<密码>"}
  → {"companies": [{"id": 2, ...}, ...]}          # 多企业时必须选一个
POST /api/v1/auth/login            {"username": "<手机号>", "password": "<密码>", "company_id": 2, "client": "pc"}
  → {"token": "...", "user_id": 1, "company_id": 2}
GET  /api/v1/auth/me               → {user_id, display_name, company_name, ...}
GET  /api/v1/companies/me/subscription               # 套餐 / 只读状态
POST /api/v1/auth/logout
```

注意：
- `client` 取值以 users-service `AuthConstants` 为准：`pc / h5 / wechat_oa / miniprogram`。`jdy.py` 发的是 `pc`（正确）；`references/auth-and-env.md` 写的 `"web"` 是错的。
- Sanctum token 约 30 天、每用户最多 20 个有效 token → **必须缓存复用**（`jdy.py` 按 `base|mobile|company` 缓存到临时目录 `jdy-cloud-tokens.json`，权限 600），401 时清缓存重登一次。
- 「用户 id」有两套：平台 `user_id`（登录返回）和组织成员 `iam_user_id`（`/org/members` 的 `id`）。**表单成员字段、审批人、发布范围、系统访问成员都用 iam_user_id**。build.py 用 `/org/members` 匹配 `user_id` 找出自己的成员 id。

### 4.2 建系统

```http
GET  /api/v1/system-apps                    # 全部；另有 /system-apps/accessible、/system-apps/designable
POST /api/v1/system-apps   {"name": "隐患随手拍安全管理系统", "icon": "可选"}   → {"id": 4, ...}
PUT  /api/v1/system-apps/{sid}   {"name": "..."}
DELETE /api/v1/system-apps/{sid}            # 有表单数据时 409 SYSTEM_APP_HAS_COLUMN_DATA
GET  /api/v1/system-apps/{sid}/access-members           → {items:[{iam_user_id|id, ...}]}
PUT  /api/v1/system-apps/{sid}/access-members  {"iam_user_ids": [1, 5]}   # 全量覆盖，先 GET 合并再 PUT
```

### 4.3 建栏目

```http
POST /api/v1/system-apps/{sid}/columns
     {"node_type": "group", "name": "隐患治理"}                                  → {"id": 184}
     {"node_type": "flow_form", "name": "隐患上报与治理", "parent_id": 184}      → {"id": 185}
     {"node_type": "form" | "dashboard" | "aggregate", ...}
GET  /api/v1/system-apps/{sid}/columns           # 扁平列表 [{id, parent_id, node_type, name, status, sort_no, ...}]
GET  /api/v1/system-apps/{sid}/columns/tree | /columns/visible-tree
PUT  /api/v1/system-apps/{sid}/columns/{cid}/name   {"name": "..."}
PUT  /api/v1/system-apps/{sid}/columns/{cid}/move   {"parent_id": 9, "prev_id": 11, "next_id": 12}
DELETE /api/v1/system-apps/{sid}/columns/{cid}   ；POST .../{cid}/restore
```

`node_type`：`group` 目录 / `form` 普通表单 / `flow_form` 审批表单（提交即发起审批）/ `dashboard` 仪表盘 / `aggregate` 聚合表。

### 4.4 建表单与字段 schema

```http
POST /api/v1/forms/designer/definitions        (X-System-Id: 4)
{"system_id": 4, "column_id": 185, "form_key": "hazard", "schema": {SCHEMA}}
  → {"id": 200, ...}            # 每次保存都新建一个 definition（版本递增），需要再发布
GET  /api/v1/forms/designer/definitions?system_id=4&column_id=185       → {definition:{id,...}, schema:{...}}
GET  /api/v1/forms/designer/definitions?definition_id=200
GET  /api/v1/forms/designer/data-sources?system_id=4                     # select_data 可选来源
```

SCHEMA 结构（取自 `out/form-definition.json`）：

```json
{
  "formSchema": {"title": "隐患上报与治理", "layoutMode": "double", "hiddenFieldPolicy": "recompute_on_hidden",
                 "frontendCache": false, "buttonConfig": {"submit": true, "draft": true},
                 "externalStyle": "default", "frontendEvents": "default", "fieldCodeSeq": 36},
  "fieldSchema": [ FIELD, ... ],
  "runtimeState": {"selectedFieldId": null, "visibleFieldCount": 36}
}
```

FIELD 通用外壳：

```json
{"id": "location", "parentId": null, "order": 9, "code": "location", "label": "隐患位置",
 "type": "input_text", "typeLabel": "单行文本",
 "layoutSpan": "full", "effectiveSpan": "full", "layoutSpanCustomized": true,
 "required": true, "readonly": false, "visible": true, "description": "",
 "subformWidth": "standard", "tabId": null,
 "placeholder": "如：2 号车间东侧配电箱", "maxLength": 100,
 "specialSettings": {"placeholder": "...", "maxLength": 100,
                     "defaultMode": "none", "defaultValue": "", "defaultLinkage": null, "defaultFormulaText": ""}}
```

各类型 `specialSettings` 实例（隐患应用实际用过、已在 5174 跑通的写法）：

| type | specialSettings 关键项 |
|---|---|
| `serial_number` | `rules: [{type:"literal",value:"HD"}, {type:"date",formatMode:"preset",preset:"yyyyMMdd"}, {type:"counter",digits:4,fixedDigits:true,resetCycle:"day",initialValue:1}]`（每条带唯一 `id`）。**只认 literal/date/counter** |
| `select` | `sourceMode:"custom", enableOptionColor:false, options:[{label,value}], placeholder, defaultMode:"custom"+defaultValue` |
| `radio` | `direction:"horizontal", enableOptionColor:true, options:[{label,value,color}]` |
| `member_picker` | `buttonText, scope:"all_members", allowSelf:true, relatedDepartmentFieldId:"", customScopeMembers:[], defaultCurrentAccount:true/false` |
| `department_picker` | `buttonText, scope:"all", allowSelectParent:true, defaultCurrentDepartment` |
| `date_time` | `format:"YYYY-MM-DD"` 或 `"YYYY-MM-DD HH:mm(:ss)"`, `defaultCurrentTime`, 公式缺省用 `defaultMode:"formula", defaultFormulaText` |
| `number` | `numberFormat:"number", keepDecimalDigits, precision, showThousandsSeparator` |
| `image_upload` | `maxCount, maxSizeMB:10, allowedTypes:".jpg,.jpeg,.png,.gif,.webp", displayMode:"card", enableImageRecognition:false` |
| `textarea` | `rows` |
| `divider` | `styleType:"jd-line-01", align, lineColor, titleColor, marginTop, marginBottom`（不承载数据） |
| `subform` | `addable, deletable, addButtonText, emptyText`；子字段把 `parentId` 设为子表字段 id，`subformWidth: standard/half/double` |

技巧与坑：
- **id = code**：自己生成 schema 时让字段 id 与 code 一致，后面所有引用都简单。`jdy.py form quick` 生成的是 `field_<时间戳>_<序号>_<随机>` 的 id + `f1/f2...` 的 code，两者不同——审批流 `fieldId`/`memberFieldId` 用的是**字段 id**，录数据用 **code**，混用时要分清。
- `fieldCodeSeq` = 字段数；`order` 从 1 连续。
- 只读字段写不进（见 §2.3）；要接口改只读字段，只能在审批节点授权 editable 后由办理人改。
- 想看某种控件该怎么写，用 `peek_fields.py <系统id> <type...>` 去别的系统把设计器存的原样拿出来对照。

### 4.5 发布

```http
PUT /api/v1/system-apps/{sid}/columns/{cid}/publish
{"definition_id": 200,
 "scopes": [
   {"name": "全员上报",   "data_scope": "manage_own", "member_scope": "all",    "sort_order": 0},
   {"name": "安全管理员", "data_scope": "manage_all", "member_scope": "custom", "iam_user_ids": [1], "sort_order": 1}
 ]}
GET /api/v1/system-apps/{sid}/columns/{cid}/publish                       # 当前发布配置（含 definition_id、scopes）
GET /api/v1/system-apps/{sid}/columns/{cid}/publish/effective-access      # 当前用户 can_create / create_locked / can_read / can_mutate ...
```

- `data_scope`：`add_only / manage_own / manage_dept / manage_all`；`member_scope`：`all / custom(iam_user_ids)`。
- **未发布的栏目前端看不到、也录不了数据**。AI 一键生成的导入只建定义不发布，所以 `jdy.py ai auto` 最后会 `publish-all`。
- 仪表盘也走同一个 publish 接口，`definition_id` 填仪表盘定义 id。
- 每次改表单定义 → 新 definition_id → 必须重新 publish 才生效。

### 4.6 审批流

配置：

```http
GET  /api/v1/approval-flows?system_id&column_id              # 全部版本
GET  /api/v1/approval-flows/current?system_id&column_id      # 生效版（可能包在 {flow:{...}} 里）
POST /api/v1/approval-flows/versions {"system_id":4,"column_id":185[, "copy_from_id": 2]}   → {"id": 新版本}
POST /api/v1/approval-flows {"system_id":4,"column_id":185,"flow":FLOW[, "id": 版本id]}    → {"id": 2}
POST /api/v1/approval-flows/{id}/enable {"system_id":4}
DELETE /api/v1/approval-flows/{id}?system_id=4
```

FLOW（节选自 `out/approval-flow.json`）：

```json
{"nodes": [{
   "id": "appr_rectify", "type": "approval", "name": "待整改",
   "approver": {"mode": "memberField", "members": [], "roles": [], "memberFieldId": "rectifier",
                "memberFieldLabel": "整改人", "memberFieldMulti": false, "deptLeaderLevel": 1, "strategy": "all"},
   "cc": {"mode": "member", "members": [], "roles": [], "memberFieldId": "", "memberFieldLabel": "",
          "memberFieldMulti": false, "deptLeaderLevel": 1},
   "fields": [{"fieldId": "rectify_measures", "label": "整改措施", "visibility": "editable"}],
   "buttons": [
     {"key": "approve",  "name": "同意", "label": "提交整改", "enabled": true},
     {"key": "reject",   "name": "拒绝", "label": "拒绝", "enabled": false},
     {"key": "transfer", "name": "转交", "label": "转交", "enabled": false, "candidates": []},
     {"key": "addSign",  "name": "加签", "label": "加签", "enabled": false, "candidates": []},
     {"key": "rollback", "name": "退回", "label": "退回重新分派", "enabled": true,
      "scope": "prev", "resumeMode": "restart", "commentRequired": true}],
   "advanced": {"autoApprove": [], "emptyPolicy": "toMember", "emptyPolicyMembers": [{"id": "1", "name": "企业管理员"}]},
   "signature": {"enabled": false, "required": false}
 }],
 "settings": {"revokeRule": "before_approve"}}
```

取值表（以 workflow-service 源码为准）：

| 项 | 合法值 |
|---|---|
| `approver.mode` | `member`（members `[{id:"iam_user_id字符串", name}]`）/ `memberField` / `initiator` / `deptLeader`(+`deptLeaderLevel`)；`role` 未实现 |
| `strategy` | `all` 会签 / `any` 或签 / `sequence` 依次 |
| `advanced.emptyPolicy` | **`skip` / `pause` / `toMember`(+`emptyPolicyMembers`)**；缺省按 skip，不认识的值按 pause（`ApprovalEmptyApproverPolicy.php`） |
| `advanced.autoApprove` | 如 `["initiator"]`：发起人本人节点自动通过（auto_test 用来做「提交即办结」） |
| `buttons` | 未配置时 approve/reject 默认可用，rollback/transfer/addSign 必须显式 `enabled:true`；rollback `scope: prev/all_before`、`resumeMode: restart/current/actor` |
| `settings.revokeRule` | **`none` / `before_approve` / `any`**；缺省或非法值 = none |
| 条件节点 | `type:"condition"`, `branches:[{condition:{logic:"all|any", rules:[{fieldId,operator,value}]}, children:[...]}]`，必须有 `isDefault:true` 兜底分支 |

运行时：

```http
GET  /api/v1/approval-runtime/tasks/mine?system_id=4&status=pending&page=1[&task_type=approve|cc|resubmit]
     # 不给 system_id 时必须给 system_ids=1,2,3
     → {items:[{id, instance_id, node_id, node_name, form_instance_id, column_id, ...}]}
GET  /api/v1/approval-runtime/instances/mine?system_id=4&status=all
     # status: running/approved/rejected/revoked/cancelled/paused/returned/all
GET  /api/v1/approval-runtime/instances/{id}?system_id=4        → {status, current_node_id, form_instance_id, tasks:[...]}
POST /api/v1/approval-runtime/tasks/{task_id}/actions
     {"system_id":4, "action":"approve|reject|rollback|transfer|addsign", "comment":"...",
      "target_node_id":"appr_assign"?, "assignee_id":5?, "assignee_ids":[5,6]?}
POST /api/v1/approval-runtime/instances/{id}/revoke {"system_id":4, "comment":"..."}
```

- `flow_form` 上 `POST /forms/instances`（submit）即发起审批，回包 `approval.instance.id`。
- action 名是小写 `addsign`，按钮 key 是 `addSign`，别混。
- 没有「按表单记录号查审批实例」的接口被用上：demo_data 只能从 `instances/mine` 里按 `form_instance_id` 找，或从 1 往上逐个 GET 实例（`_handled`，demo_data.py:92）。

### 4.7 打印模板

```http
GET    /api/v1/print-templates?system_id=4&column_id=185        (X-System-Id)  → 列表或 {items}
GET    /api/v1/print-templates/{id}                             → {template_data|templateData|data...}
POST   /api/v1/print-templates {"system_id":4,"column_id":185,"name":"事故隐患整改通知书","data":TEMPLATE}  → {"id":1}
PUT    /api/v1/print-templates/{id} {"name":"...","data":TEMPLATE}
PATCH  /api/v1/print-templates/{id}/default {}
DELETE /api/v1/print-templates/{id}
GET    /api/v1/print-template-presets                           # 行业预设
```

TEMPLATE（TemplateData）骨架（`print_def._wrap`，print_def.py:170）：

```json
{"cells": [[{"value": "", "style": {"fill": "#ffffff"}, "merge": null, "binding": null}, ...]],
 "rowHeights": [..], "colWidths": [57,57,57,57,57,57,56,56,56,56,56,56],
 "merges": [{"r1":0,"c1":0,"r2":0,"c2":11}],
 "printOptions": {"backgroundEnabled": true, "watermarkEnabled": false, "watermarkText": "内部资料",
                  "watermarkOpacity": 88, "watermarkAngle": -30, "heightMode": "fixed",
                  "repeatHeader": false, "printPurpose": "document"},
 "paper": {"type": "A4", "orientation": "portrait", "margins": {"top":15,"bottom":17,"left":15,"right":15}, "zoom": 1},
 "repeatRows": [], "subformRegions": [],
 "pageFooter": {"enabled": true, "height": 15, "cells": [[左, 中, 右]], "rowHeights": [32],
                "colWidths": [1,1,1], "merges": [], "excludeFirstPage": false}}
```

- 字段绑定格：`binding: {"type":"field","fieldCode":"location","fieldLabel":"隐患位置","fieldType":"input_text"}`；图片再加 `imageConfig:{maxWidthPercent, maxHeightPx, objectFit:"contain", objectPosition, layout:"row"}`。
- 句子里夹字段：`value` 写 `{{字段code}}`；页码 `{{当前页码}}` / `{{总页数}}`；打印日期 `${printDate}`。多行文本和图片**不能**夹在句子里，必须单独占一个绑定格。
- 合并：锚点格 `merge:{rows,cols}`，被盖格 `merge:{parent:"r:c"}`，并在 `merges` 登记——**两处都写**，只写一处预览错位。
- 前端校验（`template-data-validate.ts`）：行 ≤ 50、列 ≤ 20、行高数 = 行数、每行列数一致、合并不越界不交叉。print_def.check() 照抄了这套校验。
- 实测硬约束：A4 左右 15mm 时可打印宽 680px（列宽合计别写满，外框占 1px → 678）；**行最矮 20px**；框线只能灰色，彩色线要画成 data-URL PNG 图片占一行；`heightMode: fixed` 时行高 = max(设定, 内容)；页脚印在下页边距里。
- 服务端会 `Str::trim` 所有字符串（含全角空格、零宽字符），首行缩进会被吃掉 → 在前面垫 `U+FE00`。空 style 存回来是 `[]`，预览会串色 → 每格显式写 `fill`。
- 简版：`jdy.py print quick` 按表单字段生成「标签 | 值」两列一组的最小模板（50×20 网格）。

### 4.8 看板（仪表盘）

```http
GET  /api/v1/system-apps/{sid}/dashboard/data-factory/flows                # 可用数据流 [{datasetId:"data_factory:25", flowId, datasetName, status, fieldCount}]
GET  /api/v1/system-apps/{sid}/dashboard/data-factory/flows/{flowId}/fields → {datasetName, fields:[{fieldId, fieldName, ...}]}
POST /api/v1/system-apps/{sid}/columns/{cid}/dashboard/definition {"schema": SCHEMA}   → {"id": 14}  # 只存草稿
PUT  /api/v1/system-apps/{sid}/columns/{cid}/publish {"definition_id":14,"scopes":[{"name":"全员可看","data_scope":"manage_all","member_scope":"all","sort_order":0}]}
GET  .../{cid}/dashboard/definition | .../{cid}/dashboard/published
POST .../{cid}/dashboard/runtime-query                                     # 运行时取数
# 聚合表同理把 dashboard 换成 aggregate
```

SCHEMA（`dashboard_def.build`）：

```json
{"pageId": "dashboard_187", "pageType": "dashboard", "pageName": "隐患治理看板", "versionNo": 1,
 "layout": {"type": "grid", "columns": 60, "rowHeight": 10, "gap": 1},
 "widgets": [{
   "widgetId": "w_1", "widgetType": "metric", "rendererKey": "MetricCardRenderer", "title": "隐患总数",
   "position": {"x": 0, "y": 0, "w": 12, "h": 14},
   "datasetId": "data_factory:25",
   "dataSource": {"sourceType": "data_factory", "sourceId": "data_factory:25", "sourceName": "隐患治理明细"},
   "dataBinding": {"dimensions": [{"fieldId": "<fid>", "fieldName": "治理阶段", "sort": "default"}],
                   "metrics": [{"fieldId": "<fid>", "fieldName": "隐患编号", "alias": "隐患数", "aggregation": "count",
                                "calculation": "none", "sort": "default"}],
                   "filters": [{"fieldId": "<fid>", "operator": "eq", "value": "未关闭"}],
                   "filterMatchMode": "all"},
   "style": {"fillMode": "color", "fillColor": "#ffffff"}}],
 "globalSettings": {"theme": "light", "autoRefresh": true, "refreshInterval": 300, ...}}
```

- 组件类型 / 渲染器：`metric`/`MetricCardRenderer`、`pie`/`PieChartRenderer`、`line`/`LineChartRenderer`、`bar`/`BarChartRenderer`、`table`/`DetailTableRenderer`。
- `fieldId` 必须在**数据流发布之后**从 `.../flows/{flowId}/fields` 取，不能用字段名。
- `style` 必须存在（缺了组件不取数）；柱/线图写 `yAxisMin:"0"`，否则 y 轴从最小值附近起。
- 保存只出新草稿，**不 publish 用户看到的还是旧版**。

### 4.9 录数据（表单实例）

```http
POST   /api/v1/forms/instances   (X-System-Id)
       {"definition_id":200,"system_id":4,"column_id":185,"submit_mode":"submit|draft",
        "root_values":{...}, "subform_values":{"hazards":[{...},{...}]}}
       → {"mongo_instance_id":"6b11...","lines_inserted":2,"approval":{"instance":{"id":2,...}}}
PATCH  /api/v1/forms/instances   {..ctx, "mongo_instance_id":"...", "root_values":{...}[, "subform_values", "submit_mode":"submit"]}
GET    /api/v1/forms/instances/detail?..ctx&mongo_instance_id=   → {status, created_by, root_values:{...}}
GET    /api/v1/forms/instances?..ctx&page&per_page
POST   /api/v1/forms/instances/query {..ctx, page, per_page, keyword?, filters?:[{fieldId,operator,value}], field_ids?:[...]}
DELETE /api/v1/forms/instances   {..ctx, "mongo_instance_id":"..."}        # 删单据不结束审批
GET    /api/v1/forms/instances/subform-lines?..ctx&mongo_instance_id&subform_field_id=hazards&page&per_page
POST/PATCH/DELETE /api/v1/forms/instances/subform-lines {..ctx, mongo_instance_id, subform_field_id|mongo_line_id, values}
POST   /api/v1/oss/files  multipart: enterprise_id, biz_domain=cube-form, visibility=private, biz_id="{sid}-{cid}-image", operator_id, file
GET    /api/v1/oss/files/{id}   → {access_url|url}
```

（`..ctx` = `definition_id, system_id, column_id`）

值格式（隐患应用实测）：

| 字段类型 | 值 |
|---|---|
| 文本 / 多行 | 字符串 |
| 数字 | 数字（数字字符串也会被服务端转数值） |
| 日期 | `"2026-12-06"` / `"2026-12-04 10:00"` / `"... :ss"`，与字段 format 对应 |
| select / radio | 选项 label 字符串 |
| **成员单选** | `{"id": "1", "name": "企业管理员"}`（id = iam_user_id）；服务端也兼容裸 id、`{iam_user_id}`、`{user_id}`（平台 id） |
| 部门单选 | `{"id": "1", "name": "部门名"}` |
| 图片 | `[{"name","size","type","uid","id","url"}]`（先传 oss） |
| 流水号 | 不传，服务端生成 |
| 子表 | `subform_values: {子表code: [行对象...]}` |

注意：
- 只读字段会被剔除（§2.3）。
- 整单 PATCH 带 `subform_values` = 整表重写（rowid_test.py 专门验证 `mongo_line_id` 是否变化）。
- 审批办结后单据 PATCH 可能 403/409（auto_peek.py patch409 探针）。
- 单据生成规则开了 `lock_target` 后，目标表单不能手工新建（`effective-access.create_locked`）。

### 4.10 数据工厂

数据工厂以「系统」为 app：几乎所有接口都要带 `app_id = system_id`。

```http
POST /api/v1/data-factory/datasets/cube-menu
     {"app_id":4,"system_id":4,"column_id":185,"dataset_name":"隐患上报与治理","menu_name":"隐患上报与治理",
      "fields":[{"field_code":"area"}, ...]}
     → {"source_code":"cube_4_185","data_source_id":26,"field_count":21,...}
     # 重复登记=覆盖，字段清单以最后一次为准 → 每次都按全部要用的字段登记；目前没有删除接口
GET  /api/v1/data-factory/cube/menus/{column_id}/fields?app_id=4&system_id=4   → {fields:[{field_code, field_type}]}
GET  /api/v1/data-factory/cube/apps | /cube/apps/{sid}/menus | /data-sources   (?app_id=)
GET  /api/v1/data-factory/flows?app_id=4&keyword=...&per_page=50
POST /api/v1/data-factory/flows/save   {"app_id":4, "flow_id"?:25, "flow_name":..., "nodes":[...], "edges":[...]}
     → {"flow_id":25,"flow_code":"flow_...","flow_name":...,"formula_reference_errors":[]}
POST /api/v1/data-factory/flows/{id}/publish {"app_id":4}
     → {"ok":true,"data":{"publish_version":3,"materialize":{"inserted":10,"table":"df_rt_1_4_25_..."}}}
POST /api/v1/data-factory/flows/{id}/schedule {"app_id":4,"is_enabled":true,"preset_key":"every_10m"}   # 或 cron_expression
     # preset：every_5m / every_10m / every_30m / hourly / daily_1 / daily_2 / weekly_mon_1 / custom
POST /api/v1/data-factory/flows/{id}/run {"app_id":4}
GET  /api/v1/data-factory/flows/{id}/output-data?app_id=4&page=1&per_page=20
GET  /api/v1/data-factory/flows/{id}/run-logs | /schedule   (?app_id=)
DELETE /api/v1/data-factory/flows/{id}?app_id=4&drop_physical_tables=1      # 参数放 query，DELETE 体不一定透传
```

节点写法（`flows.build_detail / build_area`）：

```json
{"client_id":"n1_input","type":"input","name":"隐患上报与治理","pos_x":80,"pos_y":160,
 "config":{"dataset_code":"cube_4_185","select_field_codes":["hazard_no","area",...]}}
{"client_id":"n2_field","type":"field","name":"算阶段和逾期",
 "config":{"selected_fields":[{"field_code":"area","name":"所属区域","type":"string","enabled":true,"source_column":"area","sort_order":0}],
           "formula_fields":[{"name":"是否关闭","type":"string","expression":"IF([review_result] = '通过', '已关闭', '未关闭')","calc_kind":"formula","sort_order":1}]}}
{"client_id":"n3_group","type":"aggregate","name":"按区域汇总",
 "config":{"groupFields":[{"fieldCode":"所属区域","fieldName":"所属区域","fieldType":"string","sortOrder":0}],
           "metrics":[{"fieldCode":"关闭标记","fieldName":"关闭标记","fieldType":"number","aggregateFunc":"sum","aliasCode":"m_1","aliasName":"已关闭","sortOrder":1}]}}
{"client_id":"n4_output","type":"output","name":"输出",
 "config":{"output_dataset_name":"区域治理统计","output_visible_fields":["所属区域","隐患数","已关闭",...]}}
edges: [{"from_client_id":"n1_input","to_client_id":"n2_field"}, ...]
```

注意：
- 公式里引用 `[字段code]`；字段节点之后的列名变成**中文名**（`selected_fields[].name`），下游 aggregate/output 用中文名引用。
- 公式引用到的字段必须在 input 的 `select_field_codes` 里，否则保存报「无效字段」。
- `IF()` 结果位置要写带引号的数字 `'1'`，裸数字发布校验不过。
- 字段类型照 `cube/menus/.../fields` 报的来（`datetime` 写成 `date` 会截掉时分）。
- 没有日期加减函数；`NOW()` 是服务器时钟（5174 为 UTC），「今天」到北京时间 08:00 才翻篇。
- 数据流每次全量重算，必须设定时，否则看板不更新。
- 节点类型全集：`input / join / multi_join / union / aggregate / filter / field / row_filter / dedupe / output`。

### 4.11 消息中心（crontab，不经网关）

```http
POST {BASE}/crontab/web/Api.<动作>      Content-Type: application/json, Authorization: Bearer <同一个 token>
     body 必带 "cid": "<company_id>"
动作：companymessagelist / companymessagedetail{id} / addcompanymessage{...} / delcompanymessage{id}
      / updatecompanystatus{id, status:"启用"} / mymessagelist{page, pagesize}
```

`addcompanymessage` 请求体照前端「消息推送设置」对话框拼（`messages.task_body`，messages.py:139；样本 `out/message-*.json`），关键字段：`title, types(data|form), level(normal|important|urgent), content(含 {{code}}), pushMethods(["站内信"]), receiveTargets, sendmantype(specifial|form), sendmanids("m:1" / "f:rectifier"), sendtype("<系统> / <表单>::__meta=<urlencoded JSON>"), systemid, projectid(=column_id), conditiontype, condition, filterRules/filter_rules, formMemberFieldKeys, datefield, compare(before|after|local), comparenum, comparerate(minute|hour|day)` 以及一组「发送时间」占位（sendtime/repeatend/sendmonth/sendday/sendhour/sendminute/sendweek）。注意前端字段名本身就有拼写错误：`imageUr1`、`clickAetionWrl`、`specifial`，必须照抄。新建的任务默认停用，要 `updatecompanystatus` 启用；`addcompanymessage` 不一定回 id，要按标题回查。

### 4.12 单据生成（docgen-service）

```http
GET  /api/v1/docgen/meta/columns?system_id=4
GET  /api/v1/docgen/meta/fields?system_id=4&column_id=188   → {definition_id, root:[{id,type,label,required,readonly,writable}], subforms:[{id,label,columns}]}
POST /api/v1/docgen/rules  RULE        → {rule:{id, version, status}}
GET/PUT/DELETE /api/v1/docgen/rules/{id}    # PUT 要带当前 version（乐观锁）
POST /api/v1/docgen/rules/{id}/enable | /disable
GET  /api/v1/docgen/rules?system_id&column_id ；/rules/available?system_id&column_id ；/rules/{id}/triggers?limit=100
POST /api/v1/docgen/preview {rule_id, record_ids:[...]}   → {run_token, items:[{key, status:"new"|...}]}
POST /api/v1/docgen/run {run_token, keys:[...]}            → {job:{id}}   # 同一令牌重复提交回同一任务
GET  /api/v1/docgen/jobs/{id}                              → {job:{status: done|partial|failed, done_count, failed_count}}
GET  /api/v1/docgen/links?system_id&column_id&record_id[&approval_instance_id]   → {up:[...], down:[{record_id, link_id}]}
POST /api/v1/docgen/links/{id}/void {reason} ；POST /api/v1/docgen/triggers/{id}/retry
```

RULE：

```json
{"name":"随手拍拆成隐患单","source_system_id":4,"source_column_id":188,"target_system_id":4,"target_column_id":185,
 "split_mode":"row|record","source_subform_id":"hazards",
 "config":{"mappings":[{"target":"location","source":{"kind":"root","field":"location"}},
                       {"target":"category","source":{"kind":"row","field":"h_category"}},
                       {"target":"source","source":{"kind":"const","value":"员工随手拍"}}],
           "manual":{"enabled":true}, "auto":{"enabled":true,"on":"approved|rejected"},
           "conditions":[{"field":"verdict","op":"eq","value":"不通过"}], "require":["handler"],
           "actor":{"mode":"source_creator|field","field":"handler"},
           "submit_mode":"submit","max_items":50,"lock_target":false}}
```

不带条件的「回头路」（A→B→A 成环）保存时 422。

### 4.13 其它（技能包里有、隐患应用没用）

组织：`/org/members`（增删改、stats）、`/org/depts`（tree / move）、`/role`、`/admin-perm/{domains,catalog,groups}`、`/member-menu-grants`、`/auth/prelogin-session` + `/auth/create-enterprise`（建企业，可能 504，租户库 1–2 分钟后就绪）。
AI 生成：`/ai-generator/meta`、`/ai-generator/sessions[...]/{clarify,clarify/answers,clarify/adopt-recommended,outline,fields,fields/confirm,relations,artifacts,precheck,confirm,import,pipeline/start,pipeline/status,pipeline/autofix,publish}`，仅 5174。

---

## 5. 技能包说明（skills/jdy-cloud）

| 文件 | 内容 |
|---|---|
| `SKILL.md` | 触发描述 + 使用手册：先 `auth me`；搭建顺序「系统→栏目→表单→发布→审批/打印/看板」；数据；组织；AI 一键；操作守则（删除先确认、出错按 code 处理） |
| `manifest.yaml` | WorkBuddy 元数据：env（`JDY_PASSWORD` 标 secret）、Python ≥ 3.8、无依赖。注意 `JDY_TIMEOUT` 默认写 60，与脚本一致 |
| `manifest.zip` | 打包产物（10-31 打包，jdy.py 大小与现版一致） |
| `scripts/jdy.py` | 1874 行纯标准库 CLI；每条命令输出一行 JSON 信封 `{ok,status,data,hint}` / `{ok:false,code,message,detail}`；退出码 0/1/2/3/4/5 |
| `references/*.md` | auth-and-env（环境/登录/错误码）、build（系统栏目表单发布页面）、approval-print、data（实例+数据工厂）、org、ai-generator |
| `assets/*.json` | 表单 schema 样例、审批流样例（含条件分支）、AI 目录样例 |

命令 → 接口映射（`jdy.py` 主要函数）：

| 命令组 | 函数（行号） | 接口 |
|---|---|---|
| `auth login/companies/me/switch/logout/subscription` | `cmd_auth` 577 / `Client.login` 256 | `/auth/*`、`/companies/me/subscription` |
| `org ...`（成员/部门/角色/权限组/菜单授权/建企业） | `cmd_org` 608 | `/org/*`、`/role`、`/admin-perm/*`、`/member-menu-grants/*` |
| `system list/get/create/update/delete/members/set-members` | `cmd_system` 758 | `/system-apps*` |
| `column tree/list/add/rename/move/delete/restore/publish-get/access/publish/publish-all` | `cmd_column` 794、`publish_all_forms` 854 | `/system-apps/{sid}/columns*` |
| `form types/get/define/quick/data-sources` | `cmd_form` 891、`parse_fields_dsl` 499、`make_field` 524 | `/forms/designer/*` |
| `approval list/current/get/save/simple/enable/version/delete/todo/mine/instance/act/revoke` | `cmd_approval` 935、`simple_approval_node` 1019 | `/approval-flows*`、`/approval-runtime/*` |
| `print list/get/presets/quick/create/update/default/delete` | `cmd_print` 1132、`build_print_sheet` 1088 | `/print-templates*` |
| `page get/published/save/query/flows --kind dashboard|aggregate` | `cmd_page` 1186 | `/system-apps/{sid}/columns/{cid}/{kind}/*` |
| `data create/list/query/detail/update/delete/subform-*` | `cmd_data` 1212 | `/forms/instances*` |
| `flow list/quota/get/save/publish/run/logs/output/schedule/delete/sources/cube-*/dataset-cube` | `cmd_flow` 1276 | `/data-factory/*` |
| `ai meta/sessions/new/.../auto` | `cmd_ai` 1391、`ai_auto` 1508 | `/ai-generator/*` |
| `raw METHOD /path` | `cmd_raw` 1620 | 任意 |

字段 DSL：`标签:类型[:required][:code=xxx][=选项1|选项2]`，22 种类型 + 中英文别名（`FIELD_TYPES`/`FIELD_ALIASES`）。

---

## 6. 关键文件路径:行号

| 位置 | 说明 |
|---|---|
| `apps/yinhuan/common.py:14` | 把 jdy.py 加进 sys.path（隐患应用的 SDK 来源） |
| `apps/yinhuan/common.py:38` | `client()`：环境变量凭据、token 缓存文件、`JDY_BIND_IP` 绕代理 |
| `apps/yinhuan/common.py:66` | `call()`：统一带 X-System-Id、出错打印 |
| `apps/yinhuan/build.py:39-118` | `step_base`：系统/栏目/定义/访问成员/发布/审批流版本 |
| `apps/yinhuan/build.py:121` | `step_snap` |
| `apps/yinhuan/build.py:164` | `step_print`（按 state 或同名查找 → PUT/POST → 设默认） |
| `apps/yinhuan/build.py:197` | `step_dashboard`（取数据流 fieldId → 保存 → 发布） |
| `apps/yinhuan/form_def.py:38-105` | `Builder`：各类型字段的标准写法 |
| `apps/yinhuan/form_def.py:108-179` | 隐患表单字段清单 |
| `apps/yinhuan/form_def.py:137-141` | 期限不设缺省值的原因注释 |
| `apps/yinhuan/approval_def.py:25` | `_buttons` 五个按钮完整写法 |
| `apps/yinhuan/approval_def.py:40-88` | 四节点审批流 |
| `apps/yinhuan/print_def.py:8-23` | 打印硬约束说明 |
| `apps/yinhuan/print_def.py:69` | `_cell`（U+FE00 垫字、显式 fill） |
| `apps/yinhuan/print_def.py:98-163` | `Sheet`：put/merge/rule/pair/wide |
| `apps/yinhuan/print_def.py:170` | `_wrap`：TemplateData 外壳、页脚 |
| `apps/yinhuan/print_def.py:231/273/319` | 通知书 / 回执 / 闭环报告 |
| `apps/yinhuan/print_def.py:416` | `check()` 前端校验规则复刻 |
| `apps/yinhuan/flows.py:44-67` | 治理阶段 / 逾期公式 |
| `apps/yinhuan/flows.py:95-140` | 两条数据流节点 |
| `apps/yinhuan/flows.py:146-200` | 登记数据源 → 保存 → 发布 → 定时 |
| `apps/yinhuan/dashboard_def.py:17-112` | 仪表盘 widget 写法 |
| `apps/yinhuan/messages.py:18-41` | 消息推送实测结论与已知问题 |
| `apps/yinhuan/messages.py:83` | `crontab()` 直连消息中心 |
| `apps/yinhuan/messages.py:139-216` | `task_body` 请求体 |
| `apps/yinhuan/messages.py:222-224` | 09:00 偏移常量 |
| `apps/yinhuan/runtime.py:14-90` | 运行时动作封装 |
| `apps/yinhuan/demo_data.py:21-65` | 10 条演示数据 |
| `apps/yinhuan/demo_data.py:92` | `_handled`：逐个扫审批实例 |
| `apps/yinhuan/docgen_test.py:65` | 单据生成规则体 |
| `apps/yinhuan/auto_test.py:144-161` | 自动触发规则 A/B/C/D |
| `apps/yinhuan/state.json` | 线上 id 记录 |
| `apps/yinhuan/out/` | 全部请求/回包样本 |
| `skills/jdy-cloud/scripts/jdy.py:181/234/256` | `raw` / `call`（401 重登）/ `login` |
| `skills/jdy-cloud/scripts/jdy.py:357-482` | 字段类型表与默认 specialSettings |
| `skills/jdy-cloud/scripts/jdy.py:1019` | `simple_approval_node` |
| `upstream/newcube/services/workflow-service/app/Domain/Workflow/Runtime/ApprovalEmptyApproverPolicy.php` | emptyPolicy 真值 |
| `upstream/newcube/services/workflow-service/app/Domain/Workflow/Runtime/ApprovalRevokePolicy.php:20-28` | revokeRule 真值 |
| `upstream/newcube/services/workflow-service/app/Domain/Workflow/Runtime/ApprovalRollbackPolicy.php:15-35` | 按钮默认启用规则、rollback scope/resumeMode |
| `upstream/newcube/services/forms-service/app/Domain/Forms/FormReadonlyValueGuard.php` | 只读字段剔除规则 |
| `upstream/newcube/services/forms-service/app/Domain/Forms/FormSerialNumberGenerator.php:176-186` | 流水号只认 literal/date/counter |
| `upstream/newcube/services/datafactory-service/app/Services/Flow/AggregateNodeConfigNormalizer.php:14-110` | 聚合节点只认 groupFields/aggregateFunc/aliasName |

---

## 7. 问题 / 技术债

### 7.1 技能包文档与源码不一致（会直接导致错误配置）

1. **聚合节点示例写错**（`references/data.md`）：示例用 `groups` / `agg` / `alias`，后端 `AggregateNodeConfigNormalizer` 只认 `groupFields|group_fields`、`aggregateFunc|aggregate_func`、`aliasName|alias_name`。照抄会**无分组、全部按 count**，且不报错。应以 flows.py 的写法为准。
2. **emptyPolicy 取值写错**（`references/approval-print.md`）：文档写 `skip / admin / members`，实际只有 `skip / pause / toMember`；`admin`、`members` 会被归一化成 `pause`，流程停住。
3. **revokeRule 写错**：文档写 `never`，实际是 `none`（非法值同样按 none，结果碰巧一样但容易误导）。
4. **登录 client 写错**：`auth-and-env.md` 写 `client: "web"`，users-service 只认 `pc/h5/wechat_oa/miniprogram`；脚本本身发 `pc` 是对的。
5. **流水号样例写错**：`assets/form-definition.example.json` 用 `{"type":"fixed","value":"EQ"}`，生成器只认 `literal`，前缀 `EQ` 会被静默丢掉。
6. 成员字段值：`references/data.md` 说「成员给 iam_user_id（整数）」，后端兼容，但设计器 / 隐患应用 / 审批解析主路径都是 `{id,name}` 对象；建议文档改成对象写法为主。
7. `approval act --do rollback --target-node` 的示例与 `approval simple` 生成的节点矛盾：simple 节点 `buttons: {}`，rollback 默认关闭，退回会被拒。

### 7.2 技能包 CLI 本身

- `simple_approval_node` 生成 `buttons: {}`、`advanced: {emptyPolicy: "skip"}`、`signature: {}`，与设计器存的完整结构差很多（审批人解析不到就**静默跳过**节点，存在「没人批就过了」的风险）。
- `form quick` 字段 id 与 code 不同（随机 id + f1/f2），后续审批 `memberFieldId` 要用 id、录数据要用 code，容易混；选项只有 `{label,color}` 没有 `value`（隐患应用写了 `value`）。
- 字段默认 `defaultMode: "custom"` + 空值，隐患应用用 `"none"`；目前服务端判定等价，但与设计器语义不一致。
- `print quick` 生成 50×20 网格、列宽 108×20 远超 A4 可打印宽度（680px），预览会被裁；只作占位。
- 技能包没封装：仪表盘内容生成、消息中心、单据生成、oss 上传——这些在隐患应用里都是手写的。

### 7.3 隐患应用的平台限制 / 绕路

- **审批流不发消息**；消息只能挂表单（新数据 / 日期字段），日期提醒在「字段值变化时」排期、收件人当场定死，办结/删除不撤销已排作业。
- 消息中心不经网关，直连 `/crontab/web/Api.*`，前端字段名有拼写错误（`imageUr1`/`clickAetionWrl`/`specifial`），`addcompanymessage` 不回 id；「新数据提交」任务被故意写成 2 月 30 日以避免 5174 旧版消息中心每年重发（上游已修，5174 未更新时才需要）。
- 数据工厂读不到审批状态，「治理阶段」靠字段倒推，「不予受理」识别不出；`NOW()` 是 UTC、无日期加减函数，逾期判断差 8 小时。时区问题有两处：MySQL/PHP 的 UTC 与机器 America/New_York（cron 需 `CRON_TZ`）。
- 审批意见取不到打印，各环节内容只能印表单字段。
- 找审批实例只能扫（demo_data `_handled` 从 1 扫到 400），缺「按表单记录查审批实例」的网关接口（auto_test 注释：网关没开 instance-state）。
- 打印模板服务端 trim 字符串、空 style 存成 `[]` 等行为要靠 U+FE00 / 显式 fill 绕。

### 7.4 隐患应用代码层面

- `state.json` 是**环境绑定**的（system 4、column 185…），换企业/服务器要先清空，脚本没有区分环境的机制；`dev_time.py` 写死 `system_id=4, column_id=188`，`peek_sys5.py` 写死系统 5。
- `e2e.py` / `demo_data.py` 的日期写死在 2026-11/12，长期看会全部「逾期」。
- `docgen_test.py --with-ref` 映射 `snap_ref` 字段，但 `form_def.py` 里没有这个字段，带这个参数会保存失败。
- `demo_photos.py` 只找 Windows 字体，Mac/Linux 上中文会乱码。
- `messages.py --force` 删除重建会让旧任务名下已排的日期提醒全部失效；`build.py base --force`（不带 `--keep-flow`）会新开审批流版本。
- 大量写数据的实测脚本（auto_test / docgen_test / msg_test / rowid_test / demo_data）直接打 5174，靠「〔测试〕/〔演示〕」前缀 + clean 子命令收尾，中途失败会残留数据（auto_ids.py / peek_left.py 用来人工核对）。
- `out/` 目录与 `state.json` 放在源码目录里，混有线上 id 与样本数据（不含密钥），换环境前要清理；`config.json` 被引用但不存在（可选文件，用于文书上的单位名）。
