# B 包交接单（流程引擎 + 门槛）

> 状态：已完成。前五节是规定的交接内容，后面「接口」各节给 C / J 对接用（路由见 routes/modules/flow.php）。
> 统一返回 `{code, message, data}`；错误码按契约 §2（`STATE_CONFLICT` 409、`ELIGIBILITY_NOT_MET` 412、`VALIDATION_FAILED` 422、`STAFF_FORBIDDEN` 403、`NOT_FOUND` 404、`DUPLICATE` 409）。
> 写接口支持 `Idempotency-Key` 头（同键重复请求返回首次结果）。

## 1. 做了什么（文件清单，均在 partner-service/，共 62 个文件）

- **迁移**：`database/migrations/2026_12_08_200001_create_partner_eligibility_tables.php`（pe_threshold_sets / bindings / metric_snapshots / refresh_marks）、`2026_12_08_200002_create_partner_flow_tables.php`（pf_forms、flows、flow_versions、bindings、instances、node_runs、tasks、payments（`source` 区分自建单 / A 的身份订单）、timers、events、idempotency、outbox、review_posts(+members)、interventions、exam_*、trainings(+progress)、contract_templates、audit_logs）。
- **门槛 `app/Modules/Eligibility/`**
  - `Metrics/`：MetricCatalog（57 个指标，A–I 类，R 实时 / D 每日）、MetricEnv、MetricValue。
  - `Sources/`：TenantStats（跨租户只读，三种表命名都适配）、ActivityStats（A 的 pt_activity_days）。
  - `Services/`：
    - MetricService（R 缓存 5 分钟；D 读快照，强制重算超 24 小时就算）
    - RuleEvaluator（AND/OR 两层；每项 passed/actual/required/guide_url）
    - ThresholdService（A 套餐 / 角色上的 threshold_code 优先，其次挂载表；10 分钟限频刷新；02:30 预计算）
    - **EligibilityGate**（实现 A 的 ApplicationGate：冷却期 409 COOLDOWN、强制重算、412）
  - `Console/EligibilityPrecompute.php`；`Schedule.php`（02:30）。
- **流程 `app/Modules/Flow/`**
  - `FlowServiceProvider.php`：端口绑定、bind ApplicationGate、订阅 A 事件。
  - `Schedule.php`：每分钟 tick / outbox，每 5 分钟 pay-sync。
  - `Console/FlowRun.php`：`partner:flow tick|outbox|pay-sync`。
  - `Definition/`：
    - NodeTypes（13 种节点、9 种用途）
    - FormSchema（平台表单字段子集 12 种）
    - Graph
    - FlowValidator（V1–V13）
    - FlowCompiler（冻结表单、主路径、校验和）
  - `Runtime/`：
    - Engine（实例 / 节点状态机、退回、撤回、冷却、乐观锁、提交后外发、与 A 的结束同步）
    - ReviewService（认领、或签 / 会签 / 依次、转交、加签、批量）
    - PaymentService（自建单只补差 + A 的身份订单模式）
    - EndEffects（按用途调 A）
    - Interventions（10 种干预，终止 / 强制通过 / 跳过缴费或考试双人）
    - TickService（各类超时）
    - ActionRunner、Outbox、Timers
  - `Services/`：DefinitionService（版本、发布、试走、绑定、表单）、ExamService（考试简版 + 培训）、InstancePresenter。
  - `Ports/`：CorePort / CoreAdapter（转调 A）、ScorePort / ScoreAdapter（E 的 ScoreQuery 可选，没有则「暂不可用」）、BillingClient。
  - `Listeners/FlowEventListener.php`：membership.applied / upgrade_requested / exit_applied / renewal_due / withdrawn / rejected、billing.order_paid，按事件 uid 幂等。
  - `Http/`：FlowController（公共）、EnterpriseController、AdminDefinitionController、AdminRuntimeController、AdminResourceController、InternalController。
  - `Support/`：FlowException、Api、J、Ctx、Idempotency、Audit。
- **路由**：`routes/modules/flow.php`。
- **种子**：
  - `database/seeders/EligibilitySeeder.php`：TH_SW_STD / TH_SW_CERT / TH_SW_GOLD / TH_CHANNEL，加挂载。
  - `database/seeders/FlowSeeder.php`：
    - 审核岗 PARTNER_REVIEW
    - SW_STD_JOIN（兼入驻系统默认）、SW_CERT_JOIN、SW_GOLD_JOIN
    - EXIT_DEFAULT、RENEW_DEFAULT、UPGRADE_DEFAULT、DOWNGRADE_DEFAULT、ADD_ROLE_DEFAULT、REACTIVATE_DEFAULT、PROFILE_CHANGE_DEFAULT
    - 套餐绑定
  - A.md 列出的 10 个 code 全部提供。
- **测试**：
  - `tests/Modules/Flow/`：FlowTestCase、FakeMetrics、OnboardingFlowTest、RuntimeRulesTest、AccessTest、PublishValidationTest、PresenterTest、ConcurrencyMysqlTest。
  - `tests/Modules/Eligibility/EligibilityTest.php`。

## 2. 怎么验证的

- 服务器 `/tmp/jdy2-partner-B`：vendor 用 `cp -a` 复制，不是软链。跑完已删目录；临时库 `jdy2_tmp_partner_B` 已删。
- **sqlite 内存库**：`phpunit tests/Modules/Flow tests/Modules/Eligibility` 52 个，全部通过（2 个 MySQL 专用跳过），436 条断言。全量 phpunit 173 个全过。注意：当前仓库里 E 的 `ScoreServiceProvider` 第 37 行把数组传给 A 的 `PartnerAdminController::report()`（参数要求 callable），服务提供者加载时就报 TypeError，全量测试全挂；我只在 /tmp 副本里临时注释掉这一行后跑通，仓库文件没有改。
- **MySQL 临时库**：
  - B 的 52 个全过（443 条断言）。
  - `FLOW_MYSQL_CONCURRENCY=1` 跑 ConcurrencyMysqlTest：4 个进程同时提交同一节点只成功 1 个，后续节点只建 1 次；2 人同时认领同一任务只成功 1 个。
- **覆盖**（按任务要求）：
  - 发布校验每条规则一个反例：V1–V13，V7 / V12 是警告。
  - 退回后数据保留并预填：attempt+1，旧运行 superseded。
  - 缴费只补差：退回后再进入不重复建单；部分已付只对差额建单；重复到账回调幂等。
  - 超时动作：
    - 审核超时自动驳回并转人工退款
    - 企业节点超时关闭（A 身份 REJECTED）
    - 缴费超时关单并过期
  - 双人干预：
    - 跳过缴费，本人复核 409 DUAL_REVIEW_REQUIRED；另一人复核后 A 凭 payment_waived 开通
    - 终止
  - 乐观锁：STALE_REV。
  - 幂等：同一 Idempotency-Key 返回首次结果。
  - 跨企业 404。
  - 门槛：申请时强制重算并冻结，之后指标变化不影响；自然人申请推广渠道（A 事件带 `threshold_skipped=true`）不求值、不冻结门槛，照常建流程。
  - C 包展示字段：企业 / 申请人、运行配置、my_task、return_targets、任务行岗位名 / 认领人、计数、考试公开信息（不含答案）、fix_data 接受 `data` 键。
  - 契约 §10 通用：无令牌 403、非平台 403、成员越权 403、非法状态 409。
  - 业务全链路：
    - 入驻（用 A 的订单，年费 + 保证金 1,480,000 分）
    - 标准档免费、退出（调 startExitSettlement）、续费（renewal_due）、升级（upgrade_requested → applyPlanChange）
    - 撤回双向同步、驳回冷却

## 3. 与契约不一致及理由

1. **入驻 / 升级 / 退出 / 续费的发起入口在 A，不在 B**（P2 §7.1 原来写的是 B 的 `POST applications`）。
   - 理由：A 已按「A 建身份与订单、发事件，B 订阅后建流程」实现。
   - B 的处理：`POST /partner/flow/applications` 只接受 reactivate / profile_change，其余返回 409 `USE_MEMBERSHIP_API`。另加 `GET /partner/flow/by-membership/{id}` 让前端从身份找到流程。
2. **入驻 / 加身份 / 续费 / 升级的缴费节点默认用 A 的订单**（`feeOrder / renewalOrder / changeOrder`），不自建 PARTNER_FEE 单。
   - 理由：A 的 `activate()` 只认 A 自己记的已付，A 也负责驳回 / 撤回时退款。
   - 节点配 `fee_source=custom` 时才按节点费用项自建（「只补差」在这条路径上实现并测试）。
   - V8 相应放宽：上述 4 种用途、fee_source 为 auto 时可以不配费用项。
3. **门槛编码优先读 A 的** `pt_plans.threshold_code` / `pt_role_types.default_threshold_code`，B 的挂载表兜底。流程编码同理：优先 A 事件里带的 flow_code。
4. **续费结束不调 A**：A 在续费单付款回调里已经续期。
5. **「恢复」结束**：直接调 A 的 `PartnerLifecycle::reactivate()`（context 带 flow_instance_id / instance_no / payment_waived / operator_id / reason），不再发 `flow.reactivate_approved`，所以不会和 A 的兜底订阅重复恢复；即使重复，A 对已 ACTIVE 幂等返回。
6. **自然人门槛**：A 的 `membership.applied` 带 `threshold_skipped=true`（套餐 `threshold_by_subject` 对该主体类型不挂门槛）时，B 按 threshold=skip 建流程，不使用挂载表里的兜底门槛。
7. **升级流程的门槛在 B 监听时强制重算**：A 的升级入口不过 ApplicationGate。不满足时调 `cancelChange` 并给超管发站内信。
8. **J 包要的 `condition-sets` 接口**：B 里叫「门槛组」，路径仍按 J 的要求提供 `GET /api/v1/partner/admin/flow/condition-sets`。
   - 返回字段 `code, name, purpose, status`。门槛组本身不分用途，purpose 填已挂载的用途。
   - `flows` 列表也加了 `code / status`。
9. **种子流程直接写入「已发布 v1」**，校验时只放过 V9（审核岗暂无成员）。上线后需要平台在后台给 PARTNER_REVIEW 配成员。

## 4. 需要别的包配合

- **A**
  - 升级流程被驳回 / 撤回时，B 调 `cancelChange`；但该变更单若已付款（status=FLOW），A 现在不会退款，请在 `cancelChange` 里对 FLOW 且已付的单走退款。
  - 升级流程通过后 B 调 `applyPlanChange(NOW)`，请确认 `switchPlan` 会把 FLOW 状态的变更单关闭（open_key=null）。
  - 自然人主体（company_id=null）时 B 的实例 `company_id=0`，归属按 `partner_person.id` 判断（只有本人可见）。
- **C（前端）**
  - 申请从 A 的 `/partner/memberships` 发起，之后用 `by-membership/{id}` 拿流程详情。
  - 412 时用 `data.items` 渲染未满足项。
  - 提交带 `rev` 和 `Idempotency-Key`。
- **E**：提供 `App\Modules\Score\Services\ScoreQuery`，方法 score / tags / violationCount / upheldComplaintCount / servedCompanies / deliveredProjects，参数见 `Ports/ScoreAdapter.php`。没有时相关指标显示「暂不可用」。
- **I（部署）**
  - 迁移、种子（DatabaseSeeder 会调 EligibilitySeeder、FlowSeeder），并确认 schedule:run 的 cron。
  - `.env` 需要 `PARTNER_RO_DB_*`（A 已写键名）。B 没有新增密钥。

## 5. 已知问题

- 考试是简版：只有单选 / 多选 / 判断，按规则从题库抽题，没有防切屏。esign、subflow、等待节点的外部事件模式按 P2 预留，发布时 V11 拦截。
- 退出流程按 12 §8.4 应有「有在途委托 / 合作则等待」一步，种子没做：在途义务由 A 退出结算的 obligations 兜底（流程通过 → EXITING → 义务结清才 EXITED）。
- D 类指标靠 02:30 预计算加企业手动刷新（10 分钟一次）。申请时 ApplicationGate 强制重算，跨租户库慢时申请会变慢：已有 3 秒连接超时，没有异步化。
- 自建订单的年费类退款转人工（MANUAL_REQUIRED + 平台待办）；保证金 / 预存款走 typed-wallets refund-to-cash。
- A 的事件监听在 A 的请求进程内同步执行。B 的监听器失败（例如建流程失败）只记日志，由 A 的重派机制重试，A 的接口照常返回成功；没配入驻流程时会给平台发「flow_missing」待办。

---

# 接口（供 C / J 对接）

## 一、发起入口（重要：入驻 / 升级 / 退出 / 续费不在 B）

| 用途 | 前端调用 | 之后 |
|---|---|---|
| 入驻 / 加身份 | A：`POST /api/v1/partner/memberships`（A 先调 B 的门槛闸，不满足 412 `ELIGIBILITY_NOT_MET`，`data.items` 同下方进度项；冷却期内 409 `COOLDOWN`） | A 发 `membership.applied` → B 自动建流程实例；前端用 `GET /partner/flow/by-membership/{membershipId}` 拿实例 |
| 升级 | A：`POST /partner/memberships/{id}/upgrade` | 套餐配了升级流程时 B 自动建实例（门槛不满足时 B 撤销变更单并发站内信） |
| 退出 | A：`POST /partner/memberships/{id}/exit` | 配了退出流程时 B 自动建实例 |
| 续费 | A 定时发 `membership.renewal_due` | 套餐配了续费流程时 B 自动建实例（系统发起，状态直接「办理中」） |
| 恢复 / 资料变更 | B：`POST /partner/flow/applications` | 直接建实例 |

缴费节点（入驻 / 续费 / 升级）用 A 的订单（`feeOrder / renewalOrder / changeOrder`），付款页按 `payment.current.order_no` 去收银台；到账后自动推进。

## 二、企业端 `/api/v1/partner/flow/**`（partner.web）

权限：查看 = 超管 / 伙伴事务管理员 / 财务；办理（提交、暂存、撤回、发起）= 超管 / 伙伴事务管理员；考试、培训 = 任一员工本人。看不到的单号一律 404。

| 方法 | 路径 | 说明 |
|---|---|---|
| GET | `eligibility?role_type_code=&plan_code=&purpose=onboard` | 门槛进度（不强制重算，D 类读快照） |
| POST | `eligibility/refresh` | D 类指标立即重算（每企业 10 分钟一次，超频 409 `state=RATE_LIMITED`，带 `next_allowed_at`） |
| GET | `metrics` | 指标目录（名称 / 单位 / 去完成入口） |
| GET | `applications?status=&purpose=&membership_id=&page=&page_size=` | 我的申请列表 |
| POST | `applications` `{purpose: reactivate|profile_change, role_type_code, membership_id, reason?, reuse_last?}` | 其他用途 409 `USE_MEMBERSHIP_API` |
| GET | `by-membership/{membershipId}` | 身份对应的最近一条流程实例（详情形状） |
| GET | `applications/{no}` | 详情 |
| POST | `applications/{no}/withdraw` `{reason?}` | 撤回（按流程设置：默认「缴费前可撤回」，否则 409 `state=WITHDRAW_FORBIDDEN`） |
| GET | `applications/{no}/nodes/{runId}` | 节点办理页 |
| PUT | `applications/{no}/nodes/{runId}/draft` `{data, rev}` | 暂存，返回新 `rev` |
| POST | `applications/{no}/nodes/{runId}/submit` `{data, rev}` | 提交；`rev` 不一致 409 `state=STALE_REV`（`data.current_rev`） |
| GET | `applications/{no}/nodes/{runId}/payment` | 缴费信息 |
| POST | `applications/{no}/nodes/{runId}/exam/start` | 开始考试，返回作答 |
| GET / PUT / POST | `exam-attempts/{id}` / `exam-attempts/{id}/answers {answers}` / `exam-attempts/{id}/submit {answers?}` | 作答 |
| POST | `applications/{no}/nodes/{runId}/training/progress {item_id, seconds}` / `training/confirm {item_id}` | 培训 |

提交数据格式：表单 `{values: {字段code: 值}}`；上传 `{slots: {槽key: [{id, name, size, type}]}}`（文件先走 A 的 `POST /partner/files`）；自检 `{checked: [key], notes: {}, agreement_accepted: true}`。

### 门槛进度 `GET eligibility` 返回
```json
{"code":"OK","message":"ok","data":{
  "set_code":"TH_SW_CERT","set_name":"认证软件服务商门槛","block_apply":true,"reapply_cooldown_days":30,
  "passed":false,"progress":0.67,"evaluated_at":"2026-12-08 10:00:00","cooldown_until":null,
  "items":[
    {"key":"n1","name":"企业已完成认证","label":"企业已完成认证","cmp":"eq","required":true,"actual":true,"passed":true,"available":true,
     "note":null,"progress":1,"unit":null,"source_time":"2026-12-08 10:00:00","guide":{"text":"去认证","route":"company-cert"},"guide_url":"company-cert"},
    {"key":"n2","name":"连续登录天数","label":"连续登录天数 ≥ 30","cmp":"gte","required":30,"actual":12,"passed":false,"available":true,
     "note":null,"progress":0.4,"unit":"天","source_time":"2026-12-08 02:30:00","guide":{"text":"每天登录系统","route":"home"},"guide_url":"home"},
    {"key":"n3","name":"伙伴评分","label":"伙伴评分 ≥ 80","cmp":"gte","required":80,"actual":null,"passed":false,"available":false,
     "note":"暂不可用","progress":0,"unit":"分","source_time":null,"guide":null,"guide_url":null}
  ]}}
```
`available=false` 的项显示「暂不可用」。

### 申请详情 `GET applications/{no}` 返回
```json
{"code":"OK","message":"ok","data":{
  "instance_no":"PA261208100000ABC123","purpose":"onboard","purpose_name":"入驻","role_type_code":"SW","role_type_name":"软件服务商",
  "from_plan_code":null,"to_plan_code":"SW_CERT","membership_id":12,"company_id":1001,"flow_code":"SW_CERT_JOIN","flow_version":1,
  "status":"running","status_name":"办理中","waiting_for":"company","current_actor":"E","current_node_id":"n_form","current_run_id":345,
  "started_at":"2026-12-08 10:00:00","submitted_at":null,"ended_at":null,"end_reason":null,"cooldown_until":null,
  "steps":[{"node_id":"n_form","name":"填写资料","type":"form","actor":"E","state":"current","finished_at":null},
           {"node_id":"n_review","name":"平台审核","type":"review","actor":"P","state":"todo","finished_at":null},
           {"node_id":"n_pay","name":"缴纳年费","type":"payment","actor":"E","state":"todo","finished_at":null},
           {"node_id":"n_end","name":"通过","type":"end_pass","actor":"S","state":"todo","finished_at":null}],
  "current":{ "...": "同节点办理页" },
  "timeline":[{"id":1,"type":"started","at":"2026-12-08 10:00:00","actor":{"type":"company"},"from":null,"to":"draft","reason":null,"payload":{}}],
  "payments":[],
  "threshold":{"set_code":"TH_SW_CERT","set_name":"…","passed":true,"evaluated_at":"…","items":[]},
  "can_withdraw":true}}
```
`state`：done / current / todo / skipped / returned（被退回）。详情还带 `to_plan_name`、`company{id, subject_id, name}`、`applicant{id, name}`（姓名来自用户库只读，拿不到为 null）。当前节点由平台办理时 `current` 只有 `{run_id,node_id,type,name,actor,status,due_at,message:"平台审核中"}`。

### 节点办理页 `GET applications/{no}/nodes/{runId}` 返回
```json
{"code":"OK","message":"ok","data":{
  "run_id":345,"node_id":"n_form","type":"form","name":"填写资料","actor":"E","status":"waiting","attempt":2,"rev":3,
  "entered_at":"…","due_at":"2026-12-15 10:00:00",
  "notice":{"type":"return","reason":"营业执照不清晰","by":"平台审核","at":"…"},
  "config":{"fields":[{"code":"contact","name":"联系人","type":"text","required":true}],"description":"…"},
  "draft":null,"data":null,"prefill":{"source":"previous","data":{"values":{"contact":"张三"}}},
  "editable":true}}
```
退回后 `attempt+1`，`prefill.source=previous` 是上次提交（数据保留）；`last_application` 是「沿用上次申请」。缴费节点另有 `payment`（同下）。
考试节点：`config` 公开 `mode / who / paper_code / training_code / min_people / max_attempts`，另有
`exam: {mode, min_people, who, paper:{code, name, pass_score, time_limit_minutes, max_attempts}, attempts_used, passed_people, last:{score, passed, submitted_at}, open_attempt_id}`；
培训模式为 `exam.training: {training_code, name, items:[{id, title, url, min_seconds, seconds, confirmed}], done}`。不含任何答案。

### 缴费 `GET …/payment` 返回
```json
{"code":"OK","message":"ok","data":{
  "node_id":"n_pay","name":"缴纳年费","source":"core",
  "due":[{"kind":"PARTNER_FEE","amount_cents":980000}],"paid_by_kind":{},
  "current":{"pay_no":"PF261208…","order_no":"BO2026…","amount_cents":980000,"lines":[…],"status":"PENDING","expires_at":"…","paid_at":null},
  "pay_channels":["BALANCE","TRANSFER"],"allow_gift":false,"refund_policy":"to_cash","history":[]}}
```
`current.status`：PENDING 待付 / PAID / CLOSED（超时关闭）。退回后再进入缴费节点只收差额，已缴齐显示「已缴，无需重复缴纳」。

## 三、平台端 `/api/v1/partner/admin/flow/**`（partner.admin）

| 方法 | 路径 | 说明 |
|---|---|---|
| GET | `node-types` | 节点类型、默认出口、用途、动作、费用类型、表单字段类型 |
| GET/POST | `flows` | 列表（每项含 `code, name, purpose, status: PUBLISHED|DRAFT`，另有 flow_code、purpose_name、latest_published_version、bindings 等；J 包下拉用）/ 新建 `{flow_code, name, purpose}` |
| GET | `condition-sets` | 门槛组下拉（J 包用）：`[{code, name, purpose, status: ACTIVE|DISABLED, block_apply}]`；purpose 为已挂载用途（逗号分隔，未挂载为 onboard） |
| GET/PUT | `flows/{code}/draft` | 草稿（PUT `{graph, settings?, name?, updated_at?}`，带 updated_at 乐观锁） |
| POST | `flows/{code}/validate` / `publish` | 校验返回 `{ok, issues:[{rule:"V1",level:"error",node_id,message}]}`；发布不通过 422 带 issues |
| POST | `flows/{code}/dry-run` `{vars, choices, version?}` | 试走 |
| GET | `flows/{code}/versions`、`versions/{v}`；POST `versions/{v}/copy`、`versions/{v}/archive` | 版本 |
| GET/PUT | `bindings` `{items:[{role_type_code, plan_code?, purpose, flow_code}]}` | 流程绑定 |
| GET/POST | `forms`；GET/PUT `forms/{code}/draft`；POST `forms/{code}/publish` | 表单 |
| GET | `metrics` | 指标目录（含参数、取数方式 R/D） |
| GET/POST | `thresholds` | 门槛组列表（含挂载）/ 保存 `{code, name, rule_tree, block_apply, reapply_cooldown_days, guide_overrides, status}` |
| PUT | `threshold-bindings` `{role_type_code, plan_code?, purpose?, set_code}` | 挂载（A 的套餐 / 角色上配的 threshold_code 优先） |
| POST | `thresholds/preview` `{rule_tree | set_code, company_id, force?}` | 试算 |
| GET | `tasks?scope=mine|claimable|all&status=pending&overdue=1&instance_no=` | 审核任务。返回 `counts{mine, claimable, all, overdue}`（待办状态下）；每行有 `post_name`、`claimed_by_name`、`instance`（含 `role_type_name / to_plan_name / company`） |
| POST | `tasks/{id}/claim`、`tasks/{id}/release` | 认领 / 释放（认领 2 小时不办自动释放） |
| POST | `tasks/{id}/actions` `{action: approve|reject|return|transfer|addsign, comment, rev, target_node_id?, resume_mode?, transfer_to?, addsign_user_ids?, data?}` | 办理；驳回 / 退回必须填意见 |
| POST | `tasks/batch-actions` `{task_ids, action: approve|reject, comment}` | 批量 |
| GET | `instances?status=&purpose=&company_id=&membership_id=&keyword=&stuck=1`、`instances/{no}` | 监控。详情多 `vars / runs（每次运行带冻结的 config）/ tasks / interventions`，以及 `my_task`（当前用户在当前审核节点能办的任务，含 `can_claim / can_act`，没有为 null）、`return_targets[{node_id, name, type}]`（按 return_scope 过滤后的可退回节点） |
| POST | `instances/{no}/intervene` `{op, reason, params}` | op：skip / suspend / resume / terminate / force_pass / return_to（params.target_node_id）/ fix_data（params.run_id + params.values 或 params.data[.values]）/ retry_action / remind / release；terminate、force_pass、跳过缴费或考试返回 `{status:"PENDING", dual_review:true}` 等另一人复核 |
| GET | `interventions?status=PENDING` | 待复核 |
| POST | `interventions/{id}/approve` / `reject` `{comment?}` | 复核（发起人自己复核 409 `DUAL_REVIEW_REQUIRED`） |
| GET / GET / PUT | `{res}`、`{res}/{code}`、`{res}/{code}` | res = review-posts（含 members）/ exam-banks（含 questions）/ exam-papers / trainings / contract-templates |

## 四、服务间 `/api/v1/internal/partner/flows/*`
`POST start`、`GET eligibility?company_id=&role_type_code=&plan_code=&purpose=&force=`、`GET instances/{no}`。

## 五、B 发出的事件（PartnerEvents）
`flow.started / submitted / approved / rejected / withdrawn / terminated / expired / discarded / payment_paid`、`flow.action.<type>`、`flow.profile_change_approved`、`flow.reactivate_approved`。载荷含 `instance_no, company_id, membership_id, role_type_code, purpose, flow_code`。
