# C 包交接单（流程与门槛前端）

> 范围：企业端 `partner-join`（申请 / 我的申请 / 节点办理），平台端 `platform-manage_partner-flows`（流程列表 + `?id=` 画布设计器）、`platform-manage_partner-conditions`（门槛 AND/OR 两级编辑）、`platform-manage_partner-reviews`（审核工作台）。
> 已按 B 包实际代码（`partner-service/app/Modules/Flow`、`Eligibility`、`routes/modules/flow.php`、B.md 草稿）和 A 包路由（`routes/modules/core.php`）对齐。

## 做了什么

全部在 `overlay/vueweb/src/` 下（白名单内），共 40 个文件：

- 接口与类型：`service/api/partner-flow.ts`、`typings/partner-flow.d.ts`（`Api.PartnerFlow.*`）
  - 裸 axios 拆 `{code,message,data}` 信封，失败抛 `PartnerFlowError(code,data,status)`；写接口带 `Idempotency-Key`。
  - 错误提示统一走 J 的 `handlePartnerError / partnerErrorText`（`ELIGIBILITY_NOT_MET` 等弹窗由 J 负责）。
  - B / A 的返回在这一层转成页面结构（实例摘要、详情、节点页 notice→退回提示、缴费 info、任务行、实例详情里挑「我能办的任务」、门槛 set+binding ⇄ 角色×档位×用途、绑定 role_type_code/plan_code ⇄ role_id/tier_id 等），页面不直接依赖后端字段名。
  - 表单字段：库里存 B 的 FormSchema 子集（`{id, code, type: input_text|…|image_upload, specialSettings:{options, format, maxLength…}}`），设计器和渲染器用简化结构，`fieldsToServer / fieldsFromServer` 在读写边界转换。
- 企业端 `views/partner-join/`：`index.vue`（不打 requiresServerMenu；识别 `?purpose=&membership=&instance=`，`?no=` 与 `?instance=` 等价）。
  - `components/`：role-cards、eligibility-items、my-applications、application-detail、form-fields、file-list、flow-status-tag。
  - `components/nodes/`：node-form、node-upload、node-self-check、node-payment、node-exam、node-waiting、node-result，每种节点一个固定页面。
  - 发起入口按 B.md §一分流：
    - 入驻 / 加身份：A `POST /partner/memberships`。
    - 升级、降级、续费、退出：A `POST /partner/memberships/{id}/upgrade|downgrade|renew|exit`。
    - 恢复、资料变更：B `POST /partner/flow/applications`。
    - 之后用 `GET /partner/flow/by-membership/{id}`（重试 5 次）拿实例号。
  - 提交数据格式按 B：
    - 表单：`{values}`。
    - 上传：`{slots:{key:[{id,name,size,type}]}}`。附件先传 oss 私有盘，再 A `POST /partner/files {oss_file_id, scope:PRIVATE}` 登记。
    - 自查：`{checked, notes, agreement_accepted}`。
    - 考试：`nodes/{runId}/exam/start`，然后 `exam-attempts/{id}/answers|submit`。
    - 培训：`nodes/{runId}/training/progress|confirm {item_id}`。
    - 缴费：用 `BillingCheckout(orderNo)`，并每 5 秒轮询。
- 门槛 `views/platform-manage/partner-conditions/`：
  - 左侧是角色 → 全部档位 / 各档位的树，配合用途切换。
  - 右侧是 AND/OR 两级规则树（指标 + 参数 + 比较 + 值）、阻止申请和冷却天数，可以拿企业试算。
  - 未保存时离开页面会拦截。
  - 门槛组被多处挂载时，保存前会提示。
- 流程 `views/platform-manage/partner-flows/`：
  - 列表与绑定两个页签；带 `?id=` 时进入 vue-flow 画布设计器。
  - 设计器包括：组件面板（拖拽或点击添加）、端口连线规则、问题列表（前端校验与服务端 V1~V13）、节点配置面板（企业办理 / 审核 / 缴费 / 控制 / 自动 / 结束），以及版本抽屉、设置、试走高亮路径、发布影响确认、自动布局和未保存拦截。
  - 节点配置键全部用 B 的命名：
    - 审核：`post_code / user_ids / mode / sign_count / or_reject_all / opinion_required`。
    - 跳转：`target / notice`。
    - 等待：出口 `next / timeout`，参数 `hours / until / until_var`。
    - 缴费：`items[{fee_kind, name, amount:{source:fixed|plan|var, cents, var, unit}, wallet_type}]`，退款策略 `to_cash|manual|none`。
    - 自查：单份 `agreement`。
    - 考试：`paper_code / training_code`。
    - 通知：`to: applicant|super_admin|partner_admin|post:<code>|user:<id>`。
    - 自动动作：用 ActionRunner 的类型与参数。
    - 结束（通过）：`effect_when: ''|NOW|PERIOD_END`。
    - 结束：文案 `message`。
    - 企业节点超时：`close|remind`。
- 审核 `views/platform-manage/partner-reviews/`：
  - 页签：我的待办、岗位池（`scope=claimable`）、全部、双人复核（`interventions?status=PENDING`）。
  - 支持筛选、批量通过 / 驳回（`task_ids`），以及认领和释放。
  - 详情抽屉：左边是企业信息、门槛快照、各节点提交数据；右边是办理区（通过 / 驳回 / 退回带目标和 resume_mode / 转办 / 加签 `addsign_user_ids` / 审核字段）和干预区（`{op, reason, params}`，带双人复核提示）。

## 怎么验证的

在服务器 `/tmp/jdy2-partner-C/` 上验证（rsync `/opt/jdy2/vueweb`，软链 node_modules，再叠上 C 的文件以及 J 的 `components/partner/**`、`service/api/partner-core.ts`、`typings/partner-core.d.ts`）：
- `npx vite build --outDir dist.c`：结果见下。
- `npx vue-tsc --noEmit`：`error TS` 行数与未叠 C 时的基线对比，C 的文件为 0 错误。结果见下。
- 用完已删除 `/tmp/jdy2-partner-C`。

最终结果（2026-12-07，含 B 对齐和 fee_source 之后）：
- vite build：`Build successful`。
- vue-tsc：`src/` 下非依赖库的错误 171 行，未叠 C 的基线是 168 行。多出的 3 行都在与 C 无关的 `src/vendor/wps/*.d.ts`、`views/basic-settings/data-factory/vite-env.d.ts`。同一次运行还多报了一批 `node_modules/**/*.d.ts` 的库类型错误（总数 524，与 J 交接单记录的 524 一致），属于环境的库检查噪声。
- C 的文件（partner-join、partner-flows、partner-conditions、partner-reviews、partner-flow.ts / .d.ts）**0 错误**。

## 与契约不一致的地方及理由

1. 设计器不是空白布局的独立路由，而是 `platform-manage_partner-flows?id=<flow_code>`（隐藏详情页，meta 由 J 的 partner-routes.ts 给 activeMenu）。这样省掉一个菜单白名单项。
2. 题库 / 试卷、审核岗位、合同模板、平台表单（`forms`）没有做管理页面。设计器里只能从 B 的 `{res}` 列表下拉选择。表单节点用内联字段（`config.fields`），没有用 `form_code`。
3. 门槛页按「角色 × 档位 × 用途」编辑。保存时自动生成门槛组编码 `TH_<角色>_<档位|ALL>_<用途>`（已挂载的沿用原编码），再调 `threshold-bindings` 挂载。门槛组不能跨挂载点单独命名或复用（B 支持，页面没暴露）。
4. 可申请角色卡片由前端拼出来：A `GET /partner/role-types`（含 plans、held），加上每个（角色, 档位）调一次 B `GET eligibility`，再加上 B `applications`（在途）。角色多时请求较多（约 角色数 × 档位数 次）。
5. 续费：A 的 renew 直接返回续费单，不一定建流程。页面在拿不到实例号时提示「去我的申请查看」，不会报错。
6. 路由 meta 不写 routes.ts，用 J 的 `components/partner/partner-routes.ts`。

## 需要别的包配合

**B：**
- 实例详情 / 节点页没有企业名、申请人、各历史运行的节点配置。审核页显示为「企业 #id」，历史节点数据的字段名回退为 code。建议 `detail(platform)` 补 `company{id,name}`、`applicant{id,name}`、`runs[].config`（冻结配置）。
- 任务行没有岗位名、认领人姓名、实例的档位名。建议 `task()` 补 `post_name`、`claimed_by_name`、`instance.to_plan_name / role_type_name`。
- `tasks` 不返回各页签计数，前端多调两次 `page_size=1` 取 total。可选补 `counts`。
- 平台详情里「我能办的任务」由前端按 `claimed_by / assignee_id == 当前用户` 从 `tasks` 里挑。建议直接返回 `my_task` 和退回候选 `return_targets`（按 return_scope 过滤后）。
- 企业节点页对考试节点请在 `PUBLIC_CONFIG` 放出 `mode / pass_score / time_limit_minutes / max_attempts / trainings[{id,title,url,min_seconds}]`，以及已用次数和最近成绩。
- 干预的 `params` 键：前端传 `target_node_id / run_id / data`，请确认与 Interventions 一致（return_to 已按 `target_node_id` 读）。
- `metrics` 返回请保证是数组，或 `{items}`。

- 缴费节点：入驻 / 加身份 / 续费 / 升级默认 `fee_source=auto`，用 A 的身份订单，前端按 `payment.current.order_no` 打开收银台。设计器提供「身份订单 / 自建费用项」切换，前端校验和 V8 一样放宽。

**A：**
- 企业端 `GET /partner/role-types` 已用。请确认 `held.plan_code`、`plans[].prices[{months,price_cents}]`、`deposit_required_cents / prepay_required_cents` 稳定。
- `POST /partner/files` 登记附件、`GET /partner/files/{id}` 取文件流：平台审核人（平台企业）需要能读企业的 PRIVATE 文件。合同模板由平台上传，企业下载需要 SHARED / PROFILE 可见，或者给模板单独开读取口。
- 平台下拉 `GET /admin/role-types`、`GET /admin/plans`、`GET /admin/wallet-types`（拿不到钱包类型时设计器用 DEPOSIT / PREPAID 兜底）。

**J：** routeKey 与 meta 已由 partner-routes.ts 覆盖。membership 页跳转 `partner-join?purpose=&membership=` 或 `?instance=`，两种都已识别。

## 已知问题

- 企业端打开附件是先拉 blob 再 `window.open(blob:)`。大文件会占内存；浏览器拦截弹窗时需要用户允许。
- 「我的申请」的页签（待我办理 / 平台处理中 / 已结束）是前端在当前页里筛选的，翻页总数不精确（B 只支持 `status`）。
- 自查协议的阅读计时以服务端节点进入时间为准，前端计时只用于体验，两者可能差几秒。
- 设计器字段编辑器只支持简化类型（单行、多行、数字、金额、日期、单选、多选、下拉、手机、邮箱、地区、附件、图片、分隔线）。从平台表单导入的其他字段类型读进来会降级为单行文本。
- 未在真实数据上联调（B 尚未部署）。所有形状按 B 源码对齐，字段缺失时页面会容错显示。
