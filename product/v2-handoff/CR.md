# CR 交接单：佣金分成规则双审（FD2 遗留 P2-1）

背景：`product/release/FD2-20261208.md` §2 P2-1：billing「推广佣金 → 分成规则」单人保存即生效、可设 0–100%，绕开了等级页的双审。契约 `product/20` §1 第 3 条（规则带版本、计提快照）不变。
验证全部在服务器 `/tmp/jdy2-cr/`（sqlite 内存库 + vueweb 副本）里做，用完已删。没有部署，没有改 git 状态、`/opt/jdy2`、`/etc`，没有写线上库，没碰 hardsys、customer-stats、`server/*.sh`。

## 1. 做了什么（文件清单 + 部署）

### 1.1 billing-service
| 文件 | 内容 |
|---|---|
| `database/migrations/2026_12_14_090001_create_commission_rule_changes_table.php`（新） | 新表 `commission_rule_changes`（变更单）：`base_version`、`rules`（JSON）、`note`、`status` PENDING / APPROVED / REJECTED、`requested_by`、`reviewed_by`、`reviewed_at`、`review_note`（通过备注 / 拒绝原因）、`result_version`。只建表，hasTable 保护，重跑安全；不改已有表 |
| `app/Billing/Commission/CommissionRules.php` | 原 `save()`（立即生效）删除，改为三步：<br>· `submit()`：校验 → 记 PENDING 变更单，**当前版本照常生效**；同时只能有一张 PENDING（再提 409 `CHANGE_PENDING`）；`base_version` 不符 409 `STALE_VERSION`<br>· `approveChange()`：复核人 = 提交人 → 403 `TWO_PERSON_REQUIRED`（同 `FinanceService::approveAdjustment` 的模式）；提交后已有新版本 → 409 `STALE_VERSION`；按**当前**上限 / 单调再校验一次；通过后生成新版本（`effective_from` = 复核时刻，`created_by` = 提交人），旧版本 RETIRED<br>· `rejectChange()`：必须写原因（空 422 `REASON_REQUIRED`）；提交人自己拒绝 = 撤回<br>· `validate()`：每条 `rate_bp` ≤ `maxRateBp()`，超过 422 `RATE_ABOVE_CAP`（data 带 `max_rate_bp`）；同一收入类型 BASIC ≤ GROWTH ≤ CORE ≤ STRATEGIC（某等级没单写就按 `*` 算），倒挂 422 `RATE_NOT_MONOTONIC`（相等允许）。种子 v1（首购 15/25/35/40、续费 10/15/20/25、官方应用 10/15/20/25、AI 5、资源包 10）本身合格<br>· `presentChange()`：带相对基准版本的逐项 `diff` 和 `requested_by_me`<br>· tierAt 兜底比例的封顶从 10000 改为 `maxRateBp()` |
| `app/Http/Controllers/Admin/CommissionAdminController.php` | `PUT admin/commission/rules` 语义改为「提交复核」（返回变更单，不再返回新版本）；新增 `GET rules/changes`、`POST rules/changes/{id}/approve`、`POST rules/changes/{id}/reject`（reason 必填）；`GET rules` 多返回 `max_rate_bp`、`pending_change`。审计：`commission.rules.submit` / `commission.rules.approve`（前后整套规则）/ `commission.rules.reject`（原因） |
| `routes/api.php` | 在 commission 组里加上述 3 条路由（仍在平台管理员中间件下） |
| `config/billing.php` | commission 段加 `max_rate_bp` ← `BILLING_COMMISSION_MAX_RATE_BP`，默认 5000，夹在 1–10000 |
| `tests/Feature/CommissionTest.php` | 原规则改版用例改为 900 提交 + 901 复核；新增 3 个用例（见第 2 节） |

### 1.2 前端（overlay/vueweb/src）
- `views/platform-manage/partner-commission/index.vue`「分成规则」页签：
  - 按钮「保存为新版本」→「提交复核」，确认文案说明需另一位管理员复核、复核前旧版本照常生效；已有待审单时按钮置灰并提示。
  - 顶部「待复核」卡：提交人（自己显示「我」）、时间、说明、逐项改动表（原比例 → 新比例）；「复核通过」按钮对自己提交的置灰（提示不能复核自己的）；「拒绝」（自己的显示「撤回」）必须填原因。
  - 输入框最大值 = 上限；提交前前端先查上限和等级单调；页面写明「每条比例上限 X%；等级越高比例不得更低；需两位管理员」。
- `service/api/partner-commission.ts`（任务范围外的唯一一处，仅追加）：`CommissionRuleChange` 类型、`CommissionRuleSet.max_rate_bp / pending_change`，`fetchAdminCommissionRuleChanges` / `approveAdminCommissionRuleChange` / `rejectAdminCommissionRuleChange`；`saveAdminCommissionRules` 返回类型改为变更单。别处没有调用 `saveAdminCommissionRules`。

### 1.3 部署（未做，交总控）
billing：同步代码后 `php artisan migrate --force`（只新建一张表）；可选在 jdy2.conf 加 `BILLING_COMMISSION_MAX_RATE_BP`（不加 = 5000）。前端：overlay 照常 apply + build。线上规则 v1 最高 40%，在 50% 上限内，迁移后无需处理。

## 2. 怎么验证的（服务器 /tmp/jdy2-cr，已删）
- **billing 全量**：146 个通过，2254 个断言（Commission 14 个 / 302 断言，新增 3 个）：
  - `test_rule_change_needs_second_admin_and_pending_keeps_old_version`：提交后 GET 仍是 v1、`pending_change.requested_by_me` 对 900 为 true / 对 901 为 false；**待审期间续费计提按 v1（20%、rule_version 1）**；再提交 409 `CHANGE_PENDING`；**900 自审 403** 且无新版本；901 复核 → v2、`created_by` = 900、v1 RETIRED；重复复核 409；之后的付款按 v2（22%），之前的明细不变；审计各 1 条。
  - `test_rule_change_reject_does_not_take_effect`：拒绝缺原因 / 空白原因 422；拒绝后状态 REJECTED、原因留存、**版本仍是 v1**、审计 1 条；拒绝后可重提并由他人通过；非平台管理员 403。
  - `test_rule_rate_cap_and_tier_monotonic`：5001 bp / 10000 bp → 422 `RATE_ABOVE_CAP`；成长 < 基础、战略 < 核心、`*` 与单写等级混用倒挂 → 422 `RATE_NOT_MONOTONIC`；相等允许；上限配到 6000 时 55% 可提交，复核前调回 5000 → 复核 422 且单子仍 PENDING。
  - 原 `test_first_purchase_renew_upgrade_and_tier_snapshot` 改为两人流程后通过（含 `STALE_VERSION`）。
- **partner 全量**（本地工作树，不带 .env）：396 个，0 失败，11 跳过（partner 未改动）。
- **前端**：`/opt/jdy2/vueweb` 副本 + 本地 overlay + `patch-upstream.mjs`：vue-tsc（`--noEmit --skipLibCheck`）src 错误 开工前 169 → 改后 169，错误列表逐行 diff 相同，partner-commission 两个文件 0 个；`vite build --mode prod` 通过。

## 3. 与契约不一致的地方及理由
- 待审修改放在新表 `commission_rule_changes`，不在 `commission_rule_sets` 里加 PENDING 版本：这样 `setAt()` / 计提查找完全不用改，版本号也不会因拒绝留空洞；版本仍只在复核通过时生成，契约「规则表带版本、计提快照」不变。
- 新版本 `effective_from` = 复核时刻（不是提交时刻），保证复核前旧版本生效。
- 双审按 `X-User-Id` 认人，和 billing 现有调账 / 退款 / 账单双审同一口径（FD2 P3 已记的问题，本包不改）。
- 提交人可以自己「拒绝」= 撤回（与调账单一致）；复核必须是另一人。

## 4. 需要别的包配合
- 总控 / 部署：按 1.3 跑 billing 迁移 + 前端构建；`routes/api.php`、`config/billing.php` 我只在 commission 段内追加，若 FD3 同时改这两个文件请按段合并。
- partner：`TierAdminController` 的 422 提示「请到推广佣金 → 分成规则修改（带版本、双人复核）」现在与实际一致，不需要改。
- 页面菜单 / 权限不变（沿用平台管理员）。

## 5. 已知问题
- 只校验单条上限和等级单调，不校验跨收入类型关系（如升级与首购是否相同），老板方案未要求。
- 等级编码之外的自定义等级（`extra` 行）不参与单调校验，只受上限约束。
- 同一时间只能有一张待审单；若需要并行草案需另开需求。
- FD2 P2-2（结算提现后退款套现）不在本包范围，仍未修。
