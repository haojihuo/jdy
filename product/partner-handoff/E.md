# E 包交接单（评分、标签、评价、投诉申诉、违约账单）

## 1. 做了什么（文件清单）

后端 partner-service，模块 `app/Modules/Score`，表前缀 `ps_`，共 35 个文件：

- 迁移 `database/migrations/2026_12_08_400001_create_score_tables.php`：24 张表，包括设置、模型及版本、事件类型、处罚规则、事实、奖惩事件、日指标、快照、当前分、标签、服务记录、评价任务、评价、投诉及日志、处罚单、违约账单、申诉、处罚建议、关联关系、指纹、事故窗口。down 可回滚。
- 种子 `database/seeders/ScoreSeeder.php`，幂等，只补缺：
  - 影子期起点 `shadow_started_at` = 首次部署时刻；
  - 评分模型：通用 `*` 加每个角色类型一套（SW_SP 用软件版、CHANNEL 用渠道版、HW_SP 用硬件版），都是 v1 ACTIVE，带 27 个事件类型；
  - 7 条处罚规则，**全部 CONFIRM**；
  - 5 个标签：12 §8.5 的 4 个种子加系统标签「整改中」。
- 路由 `routes/modules/score.php`，共 73 条：
  - 企业端 `/api/v1/partner/score/*`；
  - 伙伴端 `/api/v1/partner/score/me/*`，另有 `/partner/score/summary` 给 J 的概览卡；
  - 平台端 `/api/v1/partner/admin/score/*`；
  - 内部接口 `/api/v1/internal/partner/{scores, eligibility/check, relations/check, renewal-discount, score-facts, score/signals}`。
- 模块文件 `ScoreServiceProvider.php`：
  - 订阅 `PartnerEvents::on('*')`；
  - 用闭包挂报表 `report('score', fn)`。
- 模块文件 `Schedule.php`：`score:run daily` 每天 02:30 跑，`score:run sla` 每 15 分钟跑。
- 模块文件 `Console/ScoreRun.php`：
  - daily 依次做：到期模型生效 → 关联识别 → 快照与百分位 → 标签 → 处罚建议 → 评价任务过期，以及长期合作满 180 天开评价任务；
  - sla 做三件事：投诉时限、违约账单申诉期满后执行、退出义务结清。
- `Services/`，逐个说明：
  - `Formula`：公式函数；
  - `ScoreEngine`：滚动指标、小样本收缩、事件衰减、新入驻 70 分加 90 天保护、日结；
  - `Models`：模型版本、试算、7 天生效 / 立即生效双人；
  - `ScoreEvents`：事件写入、30 天封顶、事故窗口豁免、人工调分 |v|≥5 双人；
  - `Rules`：AUTO / CONFIRM / NOTIFY_ONLY、影子期、清退两人确认；
  - `Tags`：规则标签带迟滞摘除，人工标签必须有到期日且 ≤365 天；
  - `Reviews`：评价任务、真实服务校验、30 天窗口、同企业 180 天只算一份、关联企业权重 0 或 0.3、伙伴回复；
  - `Complaints`：投诉必须有合作 / 委托关系；流程为受理 → 申辩 → 调解 / 裁定 → 终局，按 P4 时限超时升级；
  - `Appeals`：复核人不能是原经办人；
  - `PenaltyBills`：双人复核 → billing 冻结 → 申诉 → 执行 / 撤销 → 欠费标记 ARREARS → 补缴清除；
  - `Relations`：法人、手机、IP、设备等哈希信号，分强 / 中 / 弱三档；
  - `ExitObligations`：退出义务；
  - `ScoreQuery`：对外接口 `scoreOf`、`eligibility`、`renewalDiscount`、`reputation`；
  - `ScoreReports`、`ServiceLinks`、`Settings`。
- 模块文件 `Listeners/EventIngest.php`：把 A、D、F、billing 的事件映射成事实和奖惩；`Support/{Defaults,S,Ctx}.php`；`Http/Controllers/{Company,Partner,Admin,Internal}Controller.php`。
- 测试 `tests/Modules/Score/`，共 5 个文件、20 个用例。

前端 overlay/vueweb，共 10 个文件：

- 页面 `views/service-provider/feedback`：认 `?target=coop:<id>|delegation:<id>&action=review|complaint`；
- 页面 `views/partner-center/score`（含 components/score-panel.vue、score-chart.vue）：认 `?tab=` 和 `?tab=appeals&penalty=<账单号>`，带这个参数时直接打开违约账单申诉框；
- 页面 `views/platform-manage/partner-score`（含 components/model-editor.vue、tag-rule-builder.vue）；
- 页面 `views/platform-manage/partner-complaints`：认 `?tab=`、`?partner=<主体id>&action=penalty`（J 的伙伴详情入口），旧参数 `?subject_id=&complaint_no=` 也认；
- `service/api/partner-score.ts`：`PartnerScoreApiError` 继承 J 的 `PartnerApiError`；
- `typings/partner-score.d.ts`。
- 错误统一走 J 的 `handlePartnerError`，限制标记用 `PartnerStatusTag` 显示。路由 meta 由 J 的 `partner-routes.ts` 集中提供，本包不写 meta，也不加 requiresServerMenu。

## 2. 怎么验证的

在服务器 `/tmp/jdy2-partner-E/` 副本上跑，vendor 和 node_modules 都是 `cp -a`。验证完已删除副本和临时库。

- `php -l` 本包全部 PHP 文件：0 错误。
- `phpunit tests/Modules/Score`：**OK，20 个用例 / 174 条断言**。覆盖：
  - 公式与衰减；新入驻 70 分加保护期；scoreOf 形状；
  - 事件幂等：D 对同一单同时发 request_expired 和 response_timeout，只扣一次；举报只有 DEDUCT 才扣分；
  - 内部 score-facts 幂等，不带口令返回 403；
  - 日任务同日重跑幂等，且会发 NEW 标签；
  - 影子期内不处罚、平台确认返回 409；影子期结束后可再次触发；
  - AUTO / CONFIRM / NOTIFY_ONLY 三种模式；清退两人确认；
  - 违约账单：
    - 创建人自己复核返回 409 DUAL_REVIEW_REQUIRED；
    - billing 请求体 operator≠approver，幂等键为 `partner-penalty:<账单号>`；
    - 证据登记进 pt_files；
    - 申诉期内 APPEALING 加 PENALTY_APPEALING，到期不执行；
    - 原经办人或原复核人裁定返回 409；驳回申诉后执行，有欠款时打 ARREARS，补缴事件到达后清除；
    - 撤销需双人，且只能在冻结中撤销；
  - 退出义务登记与结清；
  - 关联企业评价权重 0、不加好评分、不计入星级；
  - 评价：无服务记录返回 403、别家企业返回 403、成员越权返回 403、重复评价返回 409；
  - 投诉：无关系返回 403 RELATION_REQUIRED；重复投诉返回 409；别家企业返回 404；未受理先申辩、重复受理都返回 409；裁定后扣分；
  - 权限：无口令、非平台管理员、成员越权都返回 403；企业端信誉卡不返回数字分；
  - 人工调分和模型立即生效都需要双人。
- **全量 phpunit：OK，208 个用例 / 2052 条断言，5 个跳过**（Concurrency 默认跳过）。
- MySQL 8.0.46 临时库 `jdy2_tmp_partner_E`：
  - `migrate` 和 `db:seed` 通过，ScoreSeeder 重跑幂等；
  - `score:run daily` 和 `score:run sla` 都是 exit 0；
  - `route:list` 共 73 条；
  - `migrate:rollback` 通过；
  - 之后已删库。
- 前端：上游 + 当前 overlay，`patch-upstream.mjs --vueweb` 打补丁后：
  - `vite build`：Build successful；
  - `vue-tsc --noEmit --skipLibCheck`（先 build 再跑）：**168 个错误 = 基线 168**，E 的页面、api、typings 中 0 个错误。

## 3. 与契约不一致及理由

1. **违约账单双人复核由 E 自己实现**，没有用 A 的 DualReview。原因是 billing 建违约单时就要求 `operator_id≠approver_id`（H.md），所以复核通过的那一刻直接带两个人去建单。撤销同样要求申请人 ≠ 复核人。
2. **欠费标记 ARREARS 直接设置**，不走「处罚规则 CONFIRM」。原因是 billing 回执已经确定欠款金额，这属于事实标记，不是处罚判断；补缴后自动清除。分数类处罚、投诉附带的限制 / 冻结 / 清退仍然全部按规则走，种子全是 CONFIRM。
3. **影子期 / 只提醒记录让位**：同一身份同一规则如果已有 SHADOW 或 NOTIFIED 记录，影子期或保护期结束后，新状态会替换旧记录。不这样做的话，影子期一过规则就永远触发不了。
4. **举报只认 `result_code=DEDUCT`**（按 D.md）。WARN、NO_OUTREACH、DELIST 由 D 自己处置，E 不重复扣分。D 发来的 `chat.contact_leak_suspected` 新增事件类型 CONTACT_LEAK：−1 分，30 天封顶 3 分，可申诉，平台可在模型里改分值或关掉。
5. **`/partner/score/summary`** 返回 scoreOf 的全部字段，外加 `score`（等于 total，J 按 score 取值）。伙伴本人看得到数字分；企业端 `reputation` 不给数字分（Z13）。
6. 投诉 / 申诉 / 违约账单的证据：**只有纯数字项（oss 文件 id）才登记进 `pt_files`**，链接等文本原样存在单据里，不登记。登记规则：
   - 投诉证据：所有者是投诉企业，以 SHARED 共享给被投诉伙伴企业，`ref_type=complaint`；
   - 申辩证据：所有者是伙伴企业，共享给投诉企业；
   - 申诉证据：PRIVATE，`ref_type=appeal`；
   - 违约账单证据：所有者是平台企业，共享给被罚企业，`ref_type=penalty_bill`。
   
   上线时 `PARTNER_FILES_ADMIN_ANY=false` 后，平台管理员读这些证据走「已登记文件」授权，`ref_id` 是单号。前端证据输入框目前是「文件编号或链接，一行一个」，还没做上传控件。

## 4. 需要别的包配合

- **A 包**：
  - 对 `membership.exit_requested`，E 登记 COMPLAINT / APPEAL / PENALTY 三类义务，owner 为 `SCORE`，ref 分别是 `complaint:<no>`、`appeal:<no>`、`bill:<no>`；每次迁移后和每 15 分钟会 `resolveObligationByRef`。
  - **注意**：A 自己的 exit_requested 监听器如果发现「没有义务」就立即结束退出，会和其他模块的登记抢时序。测试里观察到：先走总线时，E 登记那一刻身份已经不是 EXITING。建议 A 等所有监听器都执行完再判断能否结束退出，或者延后到 lifecycle 任务里判断。
  - billing 违约单回调请继续转成 `billing.order_paid`（ref_type=PARTNER_PENALTY、ref_id=账单号），E 靠它清除 ARREARS。`billing.penalty_frozen` 和 `billing.penalty_executed` 事件 E 目前不消费：执行由 E 主动调 billing 发起，状态以 E 拿到的回执为准。
- **D 包**：
  - 名录、公海、搜索请调 `ScoreQuery::scoreOf`，签名和形状没变；或调内部接口 `/eligibility/check`，action 取 DIRECTORY / ENTERPRISE_SEARCH / POOL_CLAIM / RECEIVE_COOP。
  - E 发出 `partner.score.changed`、`partner.band.changed`、`partner.tag.*`、`partner.suggestion.created`、`penalty.executed`、`partner.penalty.finalized`。
- **F 包（委托）**：E 按以下事件名和字段计分：
  - 事件名：`delegation.created / confirmed / accepted / submitted / reviewed / submission_rejected / completed / terminated / delivery_overdue|overdue / build_published / accept_expired`；
  - 字段：`delegation_id`、`client_company_id`、`round`、`response_minutes`、`contact_user_id`、`overdue_days`、`extension_agreed`；
  - 请对照核实；不一致时 E 改 EventIngest 适配。
- **I 包 / users-service**：IP、设备、法人、手机号的哈希信号请推送到 `POST /api/v1/internal/partner/score/signals`，格式 `{items:[{company_id, kind, hash, day?}]}`，只传哈希，不传原文。A 的 `pt_activity_days` 不含 IP，没有这个来源时，关联识别只能靠强信号。
- **J 包**：
  - 伙伴详情「新增违约账单」跳 `platform-manage_partner-complaints?partner=<id>&action=penalty`，已支持；
  - 钱包页申诉跳 `partner-center_score?tab=appeals&penalty=<账单号>`，已支持，账单号用 `ps_penalty_bills.bill_no`（PB 开头）；
  - 如果钱包页拿到的是 billing 的 order_no（PN 开头），请改用 `GET /partner/score/me/penalties` 里的 bill_no，或者告诉我，我加兼容。
- **H 包**：`penalty_deduct_order` 默认 `[CASH, DEPOSIT]`，平台可改。

## 5. 已知问题

- 未实现的部分：
  - s4（委托用量）的拉取；
  - a1 的活跃天数用的是登录活跃，不是写操作；
  - 评价的企业系数固定为 1，没有数据来源；
  - 重新入驻不继承旧分；
  - 工作日只跳过周末，不算法定节假日。
- `delegation.accepted` 在 P4 和 P5 的含义有歧义，目前按 payload 里有没有 response_minutes 区分。
- 投诉在伙伴进入退出中之后才提交的，不会补登记退出义务（只在 exit_requested 时登记一次）。
