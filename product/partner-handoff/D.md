# D 包交接单（名录、主页、合作撮合、公海池、新客线索、轻量对话）

## 1. 做了什么

后端（partner-service，模块 `app/Modules/Coop`，表前缀 `pd_`，迁移 `2026_12_08_300001_create_coop_tables.php`，种子 `CoopSeeder`）：
- **名录**：5 个上名录条件 L1 套餐权益 / L2 身份状态 / L3 主页审核通过且完整 / L4 评分达标（新入驻 90 天保护期不看分）/ L5 资质未过期且无下架处罚；任一不满足即下架；每天 02:00 全量重算，A/E 事件触发单个重算。排序 = 评分 35 + 匹配 25 + 响应 15 + 活跃 10 + 付费加权（取 `p_directory_pin_weight`，硬上限 15%）；每页第 1/5/9 位最多 3 个推广位，第一页 2 个新入驻曝光位。企业端不出数字分（Z13）。
- **主页**：免审资料即时生效；主页内容（logo、简介、资质、案例）走审核，审核中名录仍显示旧版，驳回原因逐字段；联系方式（手机、座机、邮箱、网址、微信 / QQ 变体）+ 平台敏感词拦截并指出位置；资质证书号打码、图片走 A 的文件代理加水印；未授权案例显示「某 X 行业企业」。
- **合作状态机**：
  - 需求单定向 ≤3 家，企业同时待答复 ≤10。
  - 答复时限 48h，周末不计；可被 `p_collab_response_hours` 覆盖。
  - 待补充（need_info）暂停计时，企业补充后重新给完整时限。
  - 超时发 `coop.response_overdue`，再过 24h 关闭并发 `coop.request_expired` 和 `coop.response_timeout`。
  - 被拒后 30 天内不能再次发起。
  - 结束前先发 `coop.ending`，再发 `coop.ended`；另有争议、冻结、合同。
  - `active_key` 唯一索引保证同一对企业 / 伙伴只有一条非终态合作，`version` 字段做乐观锁。
- **伙伴主动联系**：
  - 来源：搜索、公海、新客线索。
  - 先发意向邀约，会话受限：企业回复前只能发这 1 条。
  - 企业点「有意向」后，伙伴才能在 14 天保护期内提交正式申请。
  - 企业可选：暂不需要（90 天冷却）、拉黑、关闭「允许主动联系」。
  - 企业每周接收上限取 billing 的 `partner_outreach_weekly`，取不到时默认 3。
  - 伙伴每日上限默认 10。
  - 一周内被 ≥3 家举报或拉黑，自动限制主动联系。
- **公海池**：
  - 只收两类线索：企业公开需求，以及自愿开启「接受推荐」的企业画像。
  - 领取额度 = min(`p_pool_monthly_claims`, 评分档上限 S80/A40/B20/C8/D0)，与新客线索共用月计数。
  - 每条线索 ≤3 家领取（线索行锁 + 计数行锁，MySQL 真并发测过）。
  - 领取后 72h 未发邀约自动释放，并发 `lead.claim_unfollowed`；有意向后 14 天保护。
  - 搜企业需要 `CAP_OUTREACH_SEARCH` 且评分 ≥70，结果脱敏，企业 id 换成加密引用。
- **新客线索**：
  - 每 10 分钟从中心库只读扫描新注册企业（`PARTNER_RO_DB_*` / `PARTNER_CENTRAL_DB`），跳过平台企业、伙伴企业，以及关闭了「允许回访」的企业。
  - 分配方式可配：只给平台客服（轮询 / 按地区）、只给伙伴（按评分加权轮询）、或先平台 N 天再转伙伴。
  - 24h 内需首次联系（记一条跟进即可），超时收回重分；分给伙伴的同时发 `lead.first_contact_overdue`。
  - 伙伴 14 天保护期内未转化则重分；最多重分 5 次。
  - 平台客服 = 平台企业成员 + 平台维护的客服名单；有分人员的转化统计。
- **对话**：
  - 5 秒短轮询；合作建立前联系方式自动打码，每累计 3 次发 `chat.contact_leak_suspected`；合作后不打码，只留痕。
  - 首次回复发 `chat.first_replied`。
  - 限频：每分钟 ≤20 条，对方未回复前连发 ≤5 条，每天文件 ≤50 个。
  - 离线 10 分钟未读，经 Notifier 发站内信，1 小时内合并。
  - 结束 30 天后只读，180 天后归档；举报快照（前后各 20 条）保存 3 年。
  - 平台查看正文必须写原因，记审计日志。
- **内部接口**（internal.token）：
  - `GET /internal/partner/relations?company_id&partner_subject_id`，返回 `{active, cooperation_id, status, membership_id, role_code, accepted_at}`。
  - `POST /internal/partner/coop/{freeze,unfreeze,end}`：按 `cooperation_id`、`subject_id` 或 `company_id`。
  - `coop/listing/recompute`、`coop/obligations`、`coop/exit-requested`、`coop/file-access`。
- **与 A 的联动**：
  - 用 `PartnerEvents::on` 订阅 `membership.*` 和评分 / 处罚事件。
  - 平台冻结时冻结合作，解冻时恢复。
  - 退出 / 清退时结束合作；主体还有其他能接合作的身份时不连带结束。
  - `membership.exit_requested`：调 `registerObligation(mid,'COLLAB','coop','P3')`，撤回待答复、作废邀约与领取、通知合作中企业，然后 `resolveObligationByRef`，并发 `coop.obligation_settled`。
  - 文件按 A 的 `PartnerFiles::register` 登记：主页审核通过后登记 PROFILE；需求附件、补充材料、方案、合同、对话文件登记 SHARED 给对方企业。
  - 报表 `PartnerAdminController::report('coop'|'directory')` 已挂。
- 定时 `coop:run {sla|nc-scan|offline-notify|daily|retention}`（`Schedule.php`）。

前端（overlay/vueweb）：
- 接口与类型：`service/api/partner-coop.ts`、`typings/partner-coop.d.ts`。
- 9 个页面：
  - 企业端：`service-provider/{directory,profile,cooperations}`。合作详情抽屉 `cooperations/modules/coop-detail.vue` 和对话抽屉 `chat-drawer.vue` 两端共用；发起合作对话框在 `directory/modules/demand-dialog.vue`。
  - 伙伴端：`partner-center/{profile,customers,pool}`。
  - 平台端：`platform-manage/partner-{directory,leads,coop}`。
- 没写 routes.ts（meta 用 J 的 `partner-routes.ts`）。
- 带 query 的入口：`service-provider_profile?id=`、`service-provider_cooperations?id=|tab=outreach|verify_email=`、`partner-center_customers?id=|tab=outreach`、`partner-center_pool?tab=new|claims|search`。

## 2. 测试与验证

- `tests/Modules/Coop` 共 38 个测试，sqlite 和 MySQL 临时库 `jdy2_tmp_partner_D`（用后已删）都全过，其中 1 个默认跳过。覆盖范围：
  - 权限：缺网关口令、非平台管理员、成员越权、非伙伴、内部口令。
  - 非法迁移和重复操作返回 409，不重复发事件；跨企业隔离。
  - 冷却：被拒 30 天、暂不需要 90 天。
  - 上限：每单 3 家、待答复 10 个、每周邀约、月领取 = min(套餐, 档)、每条 3 家。
  - 意向前不能申请；need_info 暂停计时；超时扣分事件只发一次；新客首联超时收回并发事件。
  - 脱敏：公海列表、搜索结果、邀约企业名、对话打码、主页拦截。
- 并发：`PoolConcurrencyTest`（pcntl fork 8 进程抢同一条线索）在 MySQL 上连跑 4 次，每次都正好 3 条领取。重跑方法见文件头。
- 全量 `phpunit`：
  - 之前 131 个测试只失败 A 的 `JAlignmentTest` 第 52 行（coop 报表已被 D 挂上），A 已改成 `zz_unregistered`。
  - 最后一次全量跑在 `tests/Modules/Core/BillingFlowAlignmentTest.php:17` 报 PHP Fatal：`Cannot override final method Assert::callback()`，不是 D 的文件，需该文件的负责包把方法改名。
- 前端在 `/tmp/jdy2-partner-D/vueweb` 跑（C 的副本 + 当前 overlay + patch-upstream）：
  - `vue-tsc` 共 171 个错误（基线 168），D 的文件 0 个；多出的 3 个在 `service/api/partner-core.ts`（J）/ `partner-flow.ts`（B）。
  - `vite build --mode prod` 退出码 0（Build successful）。

## 3. 部署须知

- 迁移 `2026_12_08_300001`；跑 `php artisan db:seed --class=CoopSeeder`，幂等，只补缺。
- `.env` 键（I 的 24 已写）：`PARTNER_RO_DB_HOST/PORT/USERNAME/PASSWORD`、`PARTNER_CENTRAL_DB`、`PLATFORM_COMPANY_ID`（多个平台企业用 `PARTNER_PLATFORM_COMPANY_IDS`）、`BILLING_URL`、`BILLING_INTERNAL_TOKEN`。可选：`PARTNER_RO_USERS_DB`（取注册人手机；只读账号没权限时留空即可）。
- 业务规则在 `pd_config`，平台后台「名录与推广位 → 规则配置」「公海与新客线索 → 分配规则」可改；默认值见 `Support/Cfg.php`。
- 网关菜单 routeKey 以 I.md 为准；隐藏页 `service-provider_profile` 由 J 的 meta 设 `activeMenu`。

## 4. 需要别的包配合

- **A**：
  - A 的文件代理只认整数 oss id；D 的旧格式 id 会跳过登记。
- **E**：
  - 提供 `App\Modules\Score\Services\ScoreQuery::scoreOf(int)`；缺失时 D 按保护期处理（按 70 分算）。
  - 评分 / 处罚事件名以 `score.*`、`partner.score*`、`partner.band*`、`partner.tag*`、`penalty.*` 开头时，D 自动重算名录。
  - E 订阅 D 的事件：`coop.response_overdue`（−2）、`coop.request_expired` / `coop.response_timeout`（−3）、`lead.claim_unfollowed`、`lead.first_contact_overdue`、`chat.contact_leak_suspected`、`chat.first_replied`、`coop.established` / `coop.ended`、`report.resolved`（result=DEDUCT 时扣分）。
  - 「申诉 / 违约账单退出义务」由 E 自己登记（D 只登记 COLLAB）。
  - 总控转来的「J 依赖 `/score/summary`、`partner-center_score?tab=appeals`、`platform-manage_partner-complaints`」属于 E，不在 D 范围。
- **F**：
  - 发起委托前调 `GET /internal/partner/relations`。
  - 订阅 `coop.ending` 收回授权：失败要抛异常，阻止结束。
- **I**：网关透传 `/api/v1/partner/coop/**`、`/api/v1/partner/admin/coop/**`（后者要求平台管理员）；不对外转发 `/api/v1/internal/**`。
- **billing**：`GET /api/v1/internal/billing/entitlements/{cid}` 里的 `data.meters.partner_outreach_weekly.limit`（`exempt` 视为不限）。

## 5. 未完成 / 风险

- `BillingFlowAlignmentTest` 的 `callback()` 方法名和 PHPUnit 的 final 方法冲突，会中断整个测试套件（不是 D 的文件）。
- `/tmp/jdy2-partner-D/ps/vendor` 正被 A 拿去 `cp -a`，所以这个临时目录没删；临时库 `jdy2_tmp_partner_D` 已删。
- 新客扫描依赖只读账号对中心库 `companies` 的 SELECT 权限；`users` 库没权限时只拿不到注册人手机，不报错。
- 对话是短轮询（5 秒）；量大时再换 WebSocket。
