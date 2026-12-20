# C 包交接单：上游服务接 billing（overlay）

## 1. 做了什么（文件清单）

新增 56 个文件，没有改任何已有文件。

**五个 Laravel 服务都有的公共部分**（company、forms、oss、datafactory、users 各放一份，内容完全相同，改的时候五份一起改）：
- `overlay/newcube/services/<svc>/app/Jdy2Billing/BillingClient.php`：调用 §5.2 的接口。
  - 请求头：`X-Billing-Internal-Token`、`X-Company-Id`、`X-User-Id`、`X-Service-Name`。
  - 权益快照缓存 60 秒。
  - 熔断：连不上、5xx、返回不是 JSON 时，10 秒内不再发请求。
  - 只有当 402/403/409 的 body 里带 §5.1 的码时，才算"业务拒绝"。
- `.../BillingDenied.php`：继承 `Exception`（**不是** RuntimeException，因为上游控制器会把 RuntimeException 转成 503）。它的 `render()` 把 billing 的状态码和 body 原样返回。
- `.../BillingGate.php`：按类型提供 `stock` / `cap` / `feature` / `consume`（FLOW：先 commit 再做事）/ `record`（只记录、不拦）。
  - 返回 true：放行。
  - 抛 BillingDenied：拒绝。
  - 返回 null：回落到上游原有逻辑。
  - 先用本地快照比较；只有本地判定超额时才调 `/check`。
  - exempt 或 `enforce=false` 直接放行。
  - `df_min_schedule_minutes` 是越小越好，检查方向反过来。
- `.../PendingUsage.php`：billing 不可用时放行，并把待补账写进 `storage/app/jdy2-billing-pending.jsonl`。每次 commit 成功后顺手补交（最多每分钟一次），超过 30 天的直接丢弃。
- `config/jdy2_billing.php`、`app/Console/Commands/Jdy2BillingFlush.php`（`jdy2:billing-flush`）、`app/Providers/Jdy2BillingServiceProvider.php`。

**各服务自己的部分：**

| 服务 | 文件 | 拦截点 |
|---|---|---|
| company | `Jdy2Billing/SeatQuota.php`、`CubeSystemQuota.php` | 补丁打在 `CompanyRoleQuotaService::assertCanOccupyRole` / `importSeatBudget`、`CompanyCubeSystemQuotaService::assertCanCreateSystemApp` 的开头。冻结成员不计数。 |
| forms | `Jdy2Billing/FormsQuota.php`、`Http/Middleware/Jdy2BillingFormsQuota.php`、`Console/Commands/Jdy2BillingStockReport.php` | 中间件挂在 `POST /api/v1/forms/instances`（max_records）和 `POST /api/v1/forms/designer/definitions`（max_forms_per_system，只在某个 column 第一次保存时才检查） |
| oss | `Jdy2Billing/StorageQuota.php`、`Http/Middleware/Jdy2BillingOssQuota.php`、`Console/Commands/Jdy2BillingStockReport.php` | 中间件挂在 `POST /api/v1/oss/files`（single_file_mb、storage_mb） |
| datafactory | `Jdy2Billing/DataFactoryQuota.php` | 卡片数（usage / assertCanCreateCard）；df_runs（在 `FlowRunnerService::newRunRecord` 里，幂等键为 `df_run:<run_no>`，被拦下的 failed 记录不计）；最短调度间隔（`FlowScheduleService::save`） |
| users | `Jdy2Billing/MeteredSmsSender.php` | 在容器里给 `SmsSender` 包一层装饰器：短信发出后按条 commit `sms`，只记录、不拦 |

**补丁和 crontab：**
- `overlay/patches.d/50-billing-services.mjs`：5 个服务各在 `providers.php` 里加一行，另有 company 3 处、datafactory 4 处一行调用。marker 统一以 `jdy2-billing:` 开头。
- crontab：
  - `server/crontab-patches/billing-apply-patches.php`：在 Api.php 改 3 处，在 sendcompanymessage.php 改 2 处。它会复制新文件，并生成连接配置。
  - `server/crontab-patches/billing-files/configs/jdy2_billing.php`：curl 加文件缓存，规则和上面的 Laravel 部分一致。
  - crontab 的拦截点：
    - 新建企业定时任务时，先查 `f_message_push`，再查 `crontab_tasks`（按 taskmessage 里 isdel=0 的行计数）。
    - 企业即时推送和定时发送，发送前按接收人数 commit `messages`。超额时本轮不发，返回 billing 的 body。
- 测试：
  - 每个服务的 `tests/Unit/Jdy2Billing/*Test.php`（共 5 个服务）。
  - `server/crontab-patches/billing-tests/CrontabBillingTest.php`。

## 2. 怎么验证的

在服务器的 `/tmp/jdy2-billing-C/` 上操作。用的是本地 upstream 的干净副本，vendor 用 `cp -a` 复制，再在副本里 `composer install` 补上 dev 依赖（phpunit）。验证完已删除整个目录。

- **补丁**：`node overlay/patch-upstream.mjs --newcube w/newcube --vueweb w/vueweb` 连跑两次。
  - 第一次 exit 0，50-* 新打 12 处。
  - 第二次 exit 0：`新打 0 处，已打过 345 处`。
- **crontab**：先跑 `apply-patches.php`，再跑 `billing-apply-patches.php`。
  - `--check` 结果为可打 5 处。
  - 实际执行两次：第二次 5 处都显示"已打过"。
  - 生成的 config 文件权限是 0640，口令没有回显。
  - 没有口令时不生成 config。
- **语法检查**：所有新文件和被补丁改过的文件都过了 `php -l`。
- **路由**：`artisan route:list -v` 确认 forms / oss 的 POST 路由上挂了 `Jdy2BillingFormsQuota` / `Jdy2BillingOssQuota`。
- **PHPUnit**（billing 一律用 Http::fake 或 transport 替身模拟），全部通过：

| 服务 | 结果 |
|---|---|
| company | 27 tests / 65 assertions OK |
| forms | 4 OK |
| oss | 4 OK |
| datafactory | 7 OK |
| users | 6 OK |
| crontab | 7 tests / 23 assertions OK |

覆盖的场景：
- 没配置时不发任何请求，并回落上游。
- 额度内只请求一次快照，第二次走缓存；exempt 直接放行。
- 402/403 的 body 原样透传，包括经过 Laravel 异常处理器之后。
- `/check` 返回 `allowed:false` 时，映射成 §5.1 的错误。
- 连不上时回落，并触发熔断。
- 口令错误导致的 403 不当成拒绝。
- 冻结成员不计数；更新成员时不把本人算进去。
- commit 带幂等键；不可用时写入待补账，恢复后补交。
- 调度间隔检查方向是反的。
- 验证码超额也不拦。

## 3. 与契约不一致的地方及理由

1. **成员名额的计数口径**：`max_employees` 只数"员工"角色，这是沿用上游和 rules 套餐的口径。契约写的"成员"可以理解为全体成员；如果要改成全员，只需改 `SeatQuota`。
2. **验证码短信只记录、不拦截**：免费版的 `sms` 额度是 0，如果拦，用户连登录、改密码都做不了。注册、找回密码这类登录前的场景没有企业归属，不计费，算平台成本。
3. **FLOW 类先 commit 再执行**（df_runs、messages）：发送或运行失败时会多记一笔。原因是 `/check` 按契约只用于 STOCK / CAP / FEATURE，而先 commit 才能拿到 billing 的 402 body 原样透传。
4. **max_forms_per_system 的检查方式**：作为 CAP 调 `/check`，`qty` 传的是"建完之后这个系统里的表单数"。
5. **数据工厂卡片数只读权益、不调 /check**：额度内按快照放行；只有本地判定超额时才调 `/check` 拿 402。`usage()` 接口返回的数据形状和上游一致，前端的预检不用改。
6. **crontab 的 f_message_push 只在新建任务时检查**：发送时只按 `messages` 额度限制，因为免费版有 500 条 messages 额度，但 f_message_push=0。
7. **max_records 的计数**：取租户库里全部 `*form_instances_index` 表的行数之和，缓存 5 分钟，期间每放行一条就 +1（对应 09 §3 "计数异步汇总"）。docgen 通过内部入口写回的记录不经过这个中间件，所以不检查。

## 4. 需要别的包配合

**D（apply-overlay.sh）**
- 5 个服务的 `.env` 要写同样的键：company-service、forms-service、oss-service、datafactory-service、users-service。
  - `BILLING_URL=http://127.0.0.1:${JDY2_BILLING_PORT:-9225}`
  - `BILLING_INTERNAL_TOKEN=$JDY2_BILLING_INTERNAL_TOKEN`
- 可选键，有缺省值：
  - `BILLING_ENABLED`（true）
  - `BILLING_SERVICE_NAME`（缺省为服务目录名）
  - `BILLING_TIMEOUT`（2）
  - `BILLING_CONNECT_TIMEOUT`（1）
  - `BILLING_CACHE_TTL`（60）
  - `BILLING_DOWN_SECONDS`（10）
- 写完之后要重建 `config:cache`，因为新增了 `config/jdy2_billing.php`。
- 自检可以 grep `jdy2-billing: C provider` 是否已出现在 5 个服务的 `bootstrap/providers.php` 里。

**crontab 部署**（`14-crontab.sh` 不在任何包的白名单里，需要总控指定由谁改）
- 在 `php "$CT_PATCH_DIR/apply-patches.php" "$CT_ROOT"` 之后加一行：
  `php "$CT_PATCH_DIR/billing-apply-patches.php" "$CT_ROOT" --conf="$JDY2_ROOT/jdy2.conf" || die ...`
  - 这一步在打补丁时读取 jdy2.conf 的 `JDY2_BILLING_PORT`、`JDY2_BILLING_INTERNAL_TOKEN`（可选 `JDY2_BILLING_URL`），生成 `$CT_ROOT/configs/jdy2_billing_config.php`（键：`url`、`token`、`runtime_dir`），不回显口令。环境变量同名时优先。
  - 这一行最好也放进 "试打补丁" 用的临时树流程里。
- 然后照 `configs/db.php` 的做法设权限：`chown root:$RUN_GROUP …/jdy2_billing_config.php; chmod 640`。
- `$CT_ROOT/runtime/jdy2-billing/` 要让 php-fpm 池用户和 cron 用户都能写。
- 把 `configs/jdy2_billing.php`、`configs/jdy2_billing_config.php` 加进 php -l 的清单。

**G（cron）**，建议加这些定时任务：
- 每天 02:30：forms-service 和 oss-service 各执行 `php artisan jdy2:billing-stock-report`。
- 每 10 分钟：5 个服务各执行 `php artisan jdy2:billing-flush`。
- 目前没有任何地方调度这两个命令。

**A（billing）**
- `/check` 需要支持 FEATURE（`meter=f_message_push`）和 CAP（`df_min_schedule_minutes` 检查方向相反）。
- 拒绝的返回方式：200 加 `allowed:false` 和 `reason_code`，或者直接返回 §5.1 的 402/403，两种都已兼容。
- `/commit` 在额度不足且不能续用时，应返回 402 `QUOTA_EXCEEDED`。
- 快照的 `meters.<key>` 里如果带上单项 `enforce` 会被采用。
- `X-Service-Name` 取值：`company-service` / `forms-service` / `oss-service` / `datafactory-service` / `users-service` / `crontab`。

**E（前端）**
- 上面这些接口在拒绝时返回 §5.1 的 402/403 body，经网关原样透传。
- 消息中心前端直连 crontab，拦截器需要同样识别这些码。

## 5. 已知问题

- **HTTP 在锁内**：成员和系统名额是在上游已加行锁的事务里判断的。快照命中缓存时不发 HTTP；只有超额时才发 `/check`，以及查冻结成员时调一次 users-service。超时 2 秒后回落到上游逻辑。
- **解冻不检查名额**：解冻成员时没有检查名额，解冻后可能超过上限，要等下次新增成员时才会被拦。
- **forms 中间件顺序**：forms 的计数中间件排在审计的幂等中间件前面，幂等重放会让缓存里的记录数多 +1（偏严，5 分钟后自愈）。
- **crontab 消息计数**：按接收人数计，站内信和微信同时开也只算一次。平台消息（cid=0）不计。
- **待补账文件只属于本机本服务**：如果服务换了机器，文件不会跟着迁移。
- **测试副本**：测试用的是本地 upstream 克隆，没有用服务器上的线上代码。补丁锚点已用这份克隆和全部 patches.d 一起验证过。

## 复核修复（2026-12-07，对应 R-review.md）

五个服务的 `BillingGate.php` / `PendingUsage.php` 仍是同一份（以 users-service 为准复制）。`patches.d/50-billing-services.mjs` 没有改（不在本次白名单），上游插入的调用行不变。

- **P1-6 短信 strict**：`BillingGate::record()` 不再经过 `consume()`。两者共用私有 `commit($strict)`：`consume`（先记账再做事）带 `strict=true`，`record`（事后记账）不带 strict——billing 默认只记不拦，超额照样进用量账本；`record` 从不抛异常。待补账里存的始终是不带 strict 的 payload。短信幂等键改为 `sms:sha1(cid|手机号|场景|验证码)`，同一条短信重试只记一次。
- **P2-13 4xx 丢用量**：`commit` 遇到非 §5.1 的 4xx：401 / 403 / 404 / 408 / 425 / 429（口令、路由、限流）→ 放行并进待补账；400 / 409 / 422 等参数类 → 丢弃，写 `error` 日志（带完整 payload）。`PendingUsage::flush` 同样：可重试类留着并停下本轮，参数类丢弃记 error。新增 `PendingUsage::retryable()`。
- **P2-11 df_runs**：`DataFactoryQuota::consumeRun` 改为两步：事务里只问不扣（新增 `BillingGate::flow()`：快照判够就放行，判不够再 `/check`，billing 会算资源包 / 续用 / 余额），记账挂到 `DB::afterCommit`（不在事务里时立即执行），走非 strict 的 `record`——事务回滚就不记。被拒时：定时回调（pending 且没有操作人）不抛异常，而是把 `$initialStatus` 改成 `failed`（参数改为按引用，补丁里传的本来就是局部变量），运行记录按 failed 落库，上游照常推进 `next_run_at`，队列 worker 跳过 failed；手动运行 / 命令行定时仍抛 402（命令行那条上游会捕获并推进 `next_run_at`）。
- **P1-4 存量**：oss `jdy2:billing-stock-report` 改报 2 位小数 MB（整数运算向上取整），只报 oss 自己的附件；`X-Service-Name` 已按服务区分（`config/jdy2_billing.php` 的 `service_name` 默认值各不相同，crontab 为 `crontab`）。
- **crontab**（`billing-files/configs/jdy2_billing.php`、`billing-apply-patches.php`）：
  - `consume` 仍是 strict（发送前），待补账不带 strict；4xx 处理同上（新增 `jdy2_billing_retryable` / `jdy2_billing_push_pending`）；`flush_pending` 以前任何回包都当「已补交」删掉，现在只有 2xx 算补上、可重试类留着、参数类丢弃记日志。
  - **P2-12 计费键**：即时推送用 `jdy2_billing_push_key()`：调用方带了 `idempotency_key` / `request_id`（请求体）或 `Idempotency-Key` / `X-Request-Id`（请求头）就用它，否则用「任务 + 排序后的接收人 + 正文 + 标题/链接/图片/渠道」的哈希（取舍：完全相同的消息发给同一批人只算一次）。定时发送用 `jdy2_billing_cron_key()`：带 job_id 的表单提醒按作业号（和运行时间无关）；没有 job_id 的周期任务每次到点是新的一轮发送，仍按这一轮的起跑分钟区分（手工隔分钟重跑会真的再发一遍，按新一轮计）。
  - 补丁插入的文本变了、marker 没变：已经打过旧版补丁的树不会自动换成新文本（billing 还没部署，目前没有这样的树）。

验证（服务器 `/tmp/jdy2-billing-FY/c`，newcube 取 `git -C /opt/jdy2/newcube archive HEAD`，rsync overlay 后 `patch-upstream.mjs --newcube` 跑两遍：第一遍新打 114、第二遍 0 / 已打过 114，exit 0；vendor `cp -a` 后 `composer install` 补 phpunit；已删除）：

| 服务 | 结果 |
|---|---|
| company | OK（30 tests, 71 assertions；新增 record 不带 strict / consume 带 strict、拒绝不进待补账、4xx 分类与补交） |
| forms | OK（4） |
| oss | OK（4） |
| datafactory | OK（9 tests；新增事务回滚不记账、提交后才记、定时回调被拒落 failed） |
| users | OK（6；断言不带 strict、确定性幂等键） |
| crontab | OK（9 tests, 39 assertions；新增计费键稳定、4xx 分类与补交） |

crontab 补丁：干净上游（本地 upstream/crontab）先 `apply-patches.php` 再 `billing-apply-patches.php` 两遍：第一遍新打 5、第二遍已打过 5；改过的三个文件 `php -l` 通过。

需要 A 配合：`/check` 对 FLOW 计量项照现有实现返回（已支持）；非 strict 的 `/commit` 永不 402。
