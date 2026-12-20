# B 包交接单：自建服务接 billing（ai / page / docgen / survey / weboffice）

## 1. 做了什么（文件清单）

一共新增或修改了 96 个文件。只改了白名单里的 5 个服务，没有动 `hardsys/`。

**五个服务都有的公共部分**（每个服务各放一份，内容相同，只有 `config/billing.php` 里的 `service` 名不一样。以后要改，五份一起改）：
- `app/Support/Billing/BillingClient.php`：按 §5.2 调 billing。
  - 请求头：`X-Billing-Internal-Token`、`X-Company-Id`、`X-User-Id`、`X-Service-Name`。
  - 权益快照缓存 60 秒，缓存键是 `billing:ent:{cid}`。billing 不可用时会记一个 `billing:down` 标记，过期时间由 `down_ttl` 决定。
  - 提供的方法：
    - `feature` / `check`：STOCK 和 CAP 类计量先拿本地快照预判，只有本地判定超了才去调 `/check`。
    - `reserve` / `commit` / `release` / `metered`：用于 FLOW 类计量。
    - `acquire` / `releaseSlot`：用于 RATE 类并发槽位。
    - `stockReport`：上报存量。
    - `flushPending`：补交待补账。
  - 幂等键会自动加上服务名前缀，例如 `ai-service:ledger:123`。
  - exempt 企业或 `enforce=false` 的企业：本地直接放行，只问一次快照；用量照常上报。
  - `BILLING_ENABLED=false`，或者 URL、token 任一为空时，整套逻辑都不生效，服务按原来的方式运行。
- `app/Support/Billing/BillingDenied.php`：保存 billing 返回的 status 和 body，通过自带的 `render()` 原样回给前端。它继承的是 `Exception` 而不是 `RuntimeException`，因为业务代码里的 `catch (RuntimeException)` 会把它当成 422 吞掉。
- `app/Support/Billing/BillingResult.php`。
- `config/billing.php`。
- `database/migrations/2026_12_07_200000_create_billing_pending_commits_table.php`：待补账表。
- `app/Console/Commands/BillingFlushPending.php`：命令 `billing:flush-pending`。
- `tests/BillingFake.php`。
- `phpunit.xml`：加了 `BILLING_ENABLED=false`，这样老测试不受影响。
- `.env.example`：只加了键名。

**各服务自己的部分：**

| 服务 | 文件 | 接入点 |
|---|---|---|
| ai | `app/Billing/AiBilling.php`；改了 `QuotaService`、`QuotaReservations`、`QuotaException`、`QuotaGuard`、`UsageContext`、`UsageRecorder`、`Models/AiUsageLedger`、`Http/Middleware/PlanGate`、`Jobs/RunPipelineJob`、`Tools/Runtime/{ToolRunner,PromptStep,OcrStep}`、`Http/Controllers/PublishController` | 见下方说明 |
| page | `app/Billing/PageBilling.php`、`Http/Middleware/RequireBillingFeature.php`、`Console/Commands/BillingStockReport.php`；改了 `bootstrap/app.php`、`routes/api.php`、`PagesController`、`Assistant/{Assistant,RunCloser,Runner,Tools}`、`Build/VersionBuilder`；新增 `tests/TestCase.php`（原来没有测试） | 见下方说明 |
| docgen | `app/Docgen/Billing/DocgenBilling.php`、迁移 `2026_12_10_000001_add_billing_reservation_to_dg_jobs.php`；改了 `JobStarter`、`JobRunner`、`Auto/TriggerRunner` | 见下方说明 |
| survey | `app/Survey/Billing/SurveyBilling.php`、`RequireBillingFeature`、`BillingStockReport`、迁移 `2026_12_07_200001_add_over_quota_to_survey_responses.php`；改了 `SurveyController`、`TemplateController`、`FillController`、`routes/api.php`、`bootstrap/app.php` | 见下方说明 |
| weboffice | `app/WebOffice/Billing/WebOfficeBilling.php`、`RequireBillingFeature`、`BillingStockReport`；改了 `DocumentController`、`routes/api.php`、`bootstrap/app.php` | 见下方说明 |

接入点说明：

**ai**
- 网关级检查：
  - `f_ai_studio`、`f_ai_insight`、`f_ai_tools` 只拦非 GET 的请求。
  - 每次准入都会按 `ai_run_max_points` 检查单次上限。
- 生成流水线占用 `ai_concurrent_runs` 槽位，槽位键是 `gen-session:{id}`。
- `ai_points` 的计量：
  - 准入时预留，键是 `ai-gate:…`。
  - 每写一条用量账就提交一次，键是 `ledger:{id}`。
  - 释放时机：结算归零、主动释放、被淘汰。
- 识图按图片张数计量，计量项是 `ai_vision_images`。
- OCR 计量项是 `ocr_calls`。
- 发布时检查 `max_cube_systems`。

**page**
- 功能开关：
  - 新建、修改、发布、编译要检查 `f_custom_page`。
  - 页面助手的消息、回答、计划要检查 `f_page_assist`。
- 页面助手每次运行：
  - 占用 `ai_concurrent_runs` 槽位（属于大任务）。
  - 预留 `page_assist_runs`。
  - 收尾时，有模型调用就提交，没有就释放。
- 运行预算按 `ai_run_max_points` 封顶。
- 截图按次数计量，计量项是 `screenshots`。
- 编译计量项是 `page_builds`。
- 保存时检查 `storage_mb`。
- 新建页面时检查 `max_custom_pages`。

**docgen**
- 先检查 `f_docgen`。
- 发起生成任务时，按张数一次性预留 `docgen_docs`，键是 `job:{run_token}`。多于一张就算大任务。
- 每建成一份就提交 1，键是 `doc:{防重复键}`。
- 任务结束时整笔释放预留。
- 自动触发碰到 503 时会稍后重试；碰到其它拒绝就标记为失败。

**survey**
- 管理端的写操作要检查 `f_survey`；读和公开填写不拦。
- 检查 `max_surveys`，按本地的问卷数比较。
- 答卷每份提交一次，键是 `response:{id}`。超额的答卷照样收下，只把 `over_quota` 设为 1。
- 附件上传检查 `storage_mb`。

**weboffice**
- 写操作要检查 `f_weboffice`。
- 上传检查 `storage_mb`。
- 打开可编辑文档：
  - 先占用 `wps_concurrency` 槽位，槽位键是 `wps:{file}:{uid}`。
  - 然后预留 `wps_sessions`，签出 token，再提交。

## 2. 怎么验证的

- 服务器上的验证都在 `/tmp/jdy2-billing-B/` 里进行。vendor 用 `cp -a` 从对应的 `/opt/jdy2/<svc>` 复制过来。验证完已经执行 `rm -rf`，确认目录不存在。全程没有动 `/opt/jdy2`、`/etc`、线上库和服务进程。
- 运行 `vendor/bin/phpunit` 的结果：

| 服务 | 结果 |
|---|---|
| ai | OK（828 tests, 20348 assertions），其中新增 `BillingIntegrationTest` 13 个 |
| page | OK（9 tests），全部是新增的 |
| docgen | OK（73 tests），其中新增 5 个 |
| survey | OK（42 tests），其中新增 7 个 |
| weboffice | OK（69 tests），其中新增 6 个 |

- 每个服务的新增测试都覆盖了这些场景：
  - 正常放行。
  - 402、403、409 的 body 原样透传。
  - 幂等键是同一个、带服务名前缀，重入时不会重复提交。
  - billing 不可用时：小操作放行并进入待补账，执行 `billing:flush-pending` 后用同一个键补交；大任务返回 503 `BILLING_UNAVAILABLE`。
  - exempt 企业只调了 `/entitlements`。
  - 存量上报（page、survey、weboffice）。

## 3. 和契约不一致的地方及原因

1. **`ai_points` 的 qty 是小数**（最多 4 位），因为 ai 的用量账本身就是小数点数。billing（A）的 reserve 和 commit 要能接受小数 qty。
2. **page 助手消耗的 `ai_points` 不由 page 提交**。助手调模型走的是 ai-service，由 ai-service 的用量账统一提交，避免重复计费。page 只记 `page_assist_runs`、`screenshots` 和 `page_builds`。
3. **hardsys 的场景（`hardsys_*`）不提交 `ai_points`**，依据是 D3。
4. **`ai_run_max_points` 按单次请求或单个任务检查**：一次流水线累计的点数超过上限就拒，返回 402。
5. **docgen 的 commit 不带 `reservation_id`**。原因是一个任务对应一笔预留，但要逐份提交，任务结束时再释放剩下的预留。所以 A 必须允许"commit 时没有 reservation，或者 reservation 已经过期"。
6. **docgen 没有文件存储**，不上报 `storage_mb`。**ai-service 没有存量类计量**，不做存量上报。
7. **survey 答卷超额时只做标记，不拦截**，避免填写人的数据丢失。commit 被拒时同样只打标记。
8. **weboffice 在编辑器里保存（WPS 回调）时不拦存储**，因为保存失败会让用户的编辑内容丢失。只在上传时拦。
9. 发布时的 `max_cube_systems` 预检用的是快照里的 `used`，ai 本地没有这个计数。
10. 只有当 `BILLING_ENABLED=true`、URL 和 token 三者齐全时才会接入，任何一项缺失都视为关闭。这样可以避免误配置导致全站被拦。
11. ToolDrafter 内部识图（生成工具草稿时）不按 `ai_vision_images` 计量，它的点数已经计入 `ai_points`。

## 4. 需要其它包做的事

**A（billing-service）**
- `acquire` 按 `slot_key` 做到幂等：同一个键重复占槽位，不能多占一个名额。
- `commit` 要接受这几种情况：不带 `reservation_id`、预留已过期、预留已释放。同一个 `idempotency_key` 必须严格只入账一次。
- `/check` 要能接受 FEATURE 类的 key。拒绝时可以返回 200 `{allowed:false}`，也可以返回 402/403 加 §5.1 的码，客户端两种都认。
- 快照里每个 meter 要带上 `type`、`limit`、`used`、`unit`，最好再带 `name` 和 `upgrade_to`。顶层要带 `exempt` 和 `enforce`。
- `ai_points` 的 qty 要接受小数。

**G（部署）**
- 5 个服务的 `.env` 都要加：
  - `BILLING_ENABLED=true`
  - `BILLING_URL=http://127.0.0.1:9225`
  - `BILLING_INTERNAL_TOKEN=`（和 billing 的 `JDY2_BILLING_INTERNAL_TOKEN` 取同一个值）
  - 可选：`BILLING_TIMEOUT`（默认 3）、`BILLING_CACHE_TTL`（默认 60）、`BILLING_DOWN_TTL`（默认 10）、`BILLING_RESERVE_TTL`（默认 1800）、`BILLING_COMMIT_EXEMPT`（默认 true）；ai-service 另有 `BILLING_RUN_SLOT_TTL`（默认 1800）
- 5 个服务都要执行 `php artisan migrate`：
  - 每个服务都会新建 `billing_pending_commits` 表。
  - docgen 会给 `dg_jobs` 加 `billing_reservation_id` 列。
  - survey 会给 `survey_responses` 加 `over_quota` 列。
- cron（每个服务在各自的目录下执行）：
  - ai-service、page-service、docgen-service、survey-service、weboffice-service：`* * * * * cd /opt/jdy2/<svc> && php artisan billing:flush-pending >/dev/null 2>&1`
  - page-service、survey-service、weboffice-service：`40 2 * * * cd /opt/jdy2/<svc> && php artisan billing:stock-report >/dev/null 2>&1`
- 上线顺序：先上线 A，确认 `/entitlements` 能正常返回，再把各服务的 `BILLING_ENABLED` 打开。

**D / E（前端）**
- 以下几种响应会原样透传，前端用统一的"额度不足"对话框处理：
  - 402 `QUOTA_EXCEEDED` / `INSUFFICIENT_BALANCE`
  - 403 `FEATURE_NOT_IN_PLAN`
  - 409 `CONCURRENCY_LIMIT`
  - 503 `BILLING_UNAVAILABLE`
- ai 的 `/quota/summary` 新增了 `source`、`edition`、`overage_enabled`、`meter` 几个字段，原有字段不变。

## 5. 已知问题

- 并发槽位在用户思考或等待期间一直被占着，比如页面助手在等用户回答、WPS 编辑器开着不关。要靠 billing 端的槽位 TTL 自行回收。ai 的槽位 TTL 是 `run_slot_ttl`。
- 权益快照最多有 60 秒的延迟：升级套餐、购买资源包之后，最多 1 分钟才会生效。本地预判"超了"时会再调一次 `/check` 确认，所以不会误拒；但本地预判"没超"时不会去调 billing，可能会多放行一点，这部分以最终 commit 被拒为准。
- billing 长时间不可用时，待补账会在表里堆积。`attempts` 超过 `pending_alert_attempts` 的记录会打日志告警，但不会自动丢弃。
- 测试时有大量 PHPUnit "warnings"，都是原有代码的 doc-comment 元数据弃用提示，和这次改动无关。

## 复核修复（2026-12-07，对应 R-review.md）

改动只在 5 个自建服务里；`BillingClient.php` / `BillingResult.php` 五份仍然一字不差（以 ai-service 为准复制）。

- **P1-4 存量上报**：`BillingClient::stockReport` 发数值，向上取整到 2 位小数（`ceil(round(v*100,6))/100`）；page / survey / weboffice 调用处改为传原始 MB（不再先 `round(…,4)`，免得小量被舍成 0）。每个服务只报自己的量，`X-Service-Name` 取各自 `config/billing.php` 的 `service`（billing 按服务分存、按企业求和）。
- **P1-5 ai 预留键**：`AiBilling::reserve` 的键改为 `ai-gate:{cid}:{runKey}`，不再用 actionKey + 15 分钟桶。`PlanGate::runKey()`：客户端带 `Idempotency-Key` / `X-Request-Id` 时由它派生（同一次运行的重试复用同一笔预留），否则每个请求一个新 ULID。`QuotaService::admit` 加了可选参数 `$runKey`。本地「同一动作只占一笔」的去重仍按 actionKey。
- **reserve 409**：`BillingResult` 记下 HTTP 状态；`BillingClient::reserve` 遇到非 CONCURRENCY_LIMIT 的 409（键已提交 / 已释放）时换一个新键重试一次，仍冲突就按 billing 不可用处理（大任务 503、小操作放行），不抛未处理异常。对所有服务生效（docgen 的 `job:{run_token}` 同样受益）。
- **P2-16 锁泄漏**：`QuotaReservations::guarded` 拿不到锁（退化为不预占）时，把 billing 刚开的预留当场 release；同一动作已有在途预占时，这次新开的 billing 预留（和旧的不是同一笔）也当场 release。
- **P2-16 过宽的 billing:down**：只有连不上 / 5xx / 401 / 403（口令问题）才写全局 `billing:down`；单家企业的 429、422、409 只影响这一次调用。
- **P2-10 WPS 槽位**：槽位 ttl 改为 `billing.wps_slot_ttl`（默认 600 秒，上限 600），不再等于 token 有效期 7200 秒。`ResolveWebOfficeToken`（所有 WPS 回调都经过）调用 `WebOfficeBilling::renewEdit()`：可编辑 token 每分钟最多续一次（同一槽位键再 acquire，billing 只刷新过期时间），失败只记日志，不影响保存。编辑器关掉后最多 10 分钟自动回收。新增可选 env `BILLING_WPS_SLOT_TTL`（G 包可不加）。
- **P2-14 页面助手错误码**：`AiService::assertAvailable` 只抛 402 `QUOTA_EXCEEDED`，data 按 §5.1（meter=ai_points, name, limit, used, need, unit, can_overage=false, upgrade_to）；`AssistantError` / `AssistantController` 把 data 原样带出。不再出现 `AI_NOT_IN_PLAN` 403、`AI_QUOTA_EXCEEDED` 409。
- **P2-15 docgen 重复占额度**：逐份 commit 带上任务的 `reservation_id` 和 `keep_reservation=true`（billing 已支持：从预留里扣掉这一份，预留变小），任务结束仍释放剩余。`BillingClient::commit` 的 `$extra` 支持 `keep_reservation`（仅在带预留时发送）。
- 「事后记账」在这 5 个服务里本来就不带 strict（`commit` 没有 strict 参数），无需改。

验证（服务器 `/tmp/jdy2-billing-FY/b`，vendor 从 `/opt/jdy2/<svc>` `cp -a` 后 `composer install` 补 dev 依赖，已删除）：

| 服务 | 结果 |
|---|---|
| ai | OK（832 tests, 20366 assertions；新增预留键 / 409 换键 / 并发同动作释放 / 锁超时释放 / 429 不触发全局熔断 5 个，替换旧的「同动作复用键」1 个） |
| page | OK（11 tests；新增 §5.1 错误码、存量 2 位小数） |
| docgen | OK（73 tests；commit 带预留号 + keep_reservation 的断言） |
| survey | OK（42 tests） |
| weboffice | OK（70 tests；新增槽位 ttl 600 + 回调续期） |

需要 A 配合：`/stock-report` 接受小数并按 `(company, meter, service)` 存；`/reserve` 对已提交 / 已释放的键返回 409（码不要用 `CONCURRENCY_LIMIT`）；`/commit` 继续支持 `keep_reservation`。
