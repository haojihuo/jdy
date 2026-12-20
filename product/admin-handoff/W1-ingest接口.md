# W1 · 日志中心写入接口（D2 定稿）与 jdy-log-client 用法（给 W2 / W4）

> W1 第一步产物，2026-12-08。代码：`log-service/`（端口 127.0.0.1:9231，库 `jdy2_log`）、`packages/jdy-log-client/`。
> 写入口与客户端均已在服务器临时目录跑通（log-service + 客户端端到端 34 个测试全过，含 MySQL 分区与只追加账号）。
> **审计统一进 log-service，各包不要自建审计表（D2）。**

## 1. 写入口

`POST http://127.0.0.1:9231/api/v1/internal/log/ingest`

| 头 | 说明 |
|---|---|
| `X-Log-Internal-Token` | 口令，`.env` 键 `LOG_INTERNAL_TOKEN`，值 = jdy2.conf 的 `JDY2_LOG_INTERNAL_TOKEN`（31 脚本生成；各服务部署脚本只读不生成） |
| `X-Service-Name` | 调用方服务名，小写 `[a-z0-9._-]`，2–48 位，例如 `custops`、`gateway`。**它就是这批记录的 `source`**，记录体里自报的 `source` 一律忽略 |
| `Content-Type` | `application/json` |

请求体：`{"records": [ {...}, ... ]}`，1–500 条，请求体 ≤2MB。

回包（统一 `{code, message, data}`）：

| 情况 | HTTP | 体 |
|---|---|---|
| 收下（含部分被拒） | 200 | `{"code":"OK","data":{"accepted":N,"duplicates":N,"rejected":[{"index":3,"reason":"module_action_required"}]}}` |
| 口令错 / 没配 | 403 | `LOG_FORBIDDEN` |
| 缺 / 错 `X-Service-Name` | 422 | `LOG_SERVICE_NAME_REQUIRED` |
| records 不是非空数组 / 超过 500 条 | 422 | `LOG_BATCH_INVALID` / `LOG_BATCH_TOO_LARGE` |
| 请求体太大 | 413 | `LOG_BATCH_TOO_LARGE` |

- **幂等**：按 `source（=X-Service-Name）+ kind + source_id` 去重；重投同一条只计 `duplicates`，不会重复入库（哪怕 `at` 变了）。
- **单条被拒**（`rejected[]`）= 这条格式不对，重投也不会过，调用方应当丢弃，不要重投；同批其他照收。
- 整批在一个事务里：5xx / 连不上 → 整批重投即可。

## 2. 记录字段

公共字段（四类都有）：

| 字段 | 必填 | 说明 |
|---|---|---|
| `kind` | 是 | `login` / `audit` / `event` / `security` |
| `source_id` | 是 | 本服务内唯一的记录号，`[A-Za-z0-9._:@/-]{1,128}`。客户端默认生成 `c-<ulid>` |
| `at` | 否 | 发生时间：ISO8601（带时区；不带按 UTC）或 unix 秒 / 毫秒。缺省 = 收到时间。**存 UTC，查询按 +08:00 展示（D5）**；比现在晚 1 天以上拒收 |
| `request_id` | 否 | 网关签发的 `X-Request-Id`（≤64，`[A-Za-z0-9._:-]`），用来把审计、网关日志、nginx 日志串起来 |
| `company_id` | 否 | 受影响的企业 |

`audit`（操作审计，A3 §2.3）：

| 字段 | 必填 | 说明 |
|---|---|---|
| `module` | 是 | 小写 `[a-z0-9_.-]`，≤48，例如 `customer`、`ops_config` |
| `action` | 是 | ≤96，建议 `<module>.<动作>`，例如 `customer.view_detail`、`config.probe` |
| `result` | 是 | `success` / `fail` / `denied` |
| `side` | 否 | `tenant`（默认）/ `platform` / `delegate` / `system`。**平台员工的操作写 `platform`** |
| `actor_user_id` / `actor_company_id` / `actor_name` / `acting_as` | 否 | 操作人（网关转发的 `X-User-Id` / `X-Company-Id`） |
| `target_type` / `target_id` / `target_name` | 否 | 对象，例如 `company` / `12` |
| `method` / `route` / `status` / `error_code` / `duration_ms` | 否 | HTTP 方法、路径、状态码 |
| `level` | 否 | 1–4，敏感级别（L1 普通，L2 敏感读 / 导出，L3 平台写，L4 资金 / 密钥）。默认 1 |
| `reason` / `approval_id` | 否 | 操作原因、双审单号（第二波） |
| `diff` | 否 | 对象，变更前后摘要（会再脱敏一遍，≤8KB） |
| `ip` / `ua` | 否 | 真实客户端 IP、UA |

`event`（业务事件索引）：`type`（必填，`[a-z0-9_.-]`≤64，如 `customer.snapshot`）、`user_id`、`ref_service`、`ref_table`、`ref_id`、`summary`（≤200）、`amount`（分）、`qty`。

`security`（安全事件）：`type`（必填，如 `export_anomaly`、`config_secret_leak`）、`severity`（`low` / `medium`（默认）/ `high` / `critical`）、`ip`、`user_id`、`detail`（对象）。

`login`（登录日志，一般只有网关写）：`result`（必填 `success` / `fail`）、`event`（`login` 默认 / `logout` / `verify` / `change_password` / `reset_password` / `register` / `token_exchange`）、`method`（`password` / `sms` / `wechat_oa` / `wechat_open` / `wechat_mp` / `sso` / `delegate` / `token` / `other`）、`user_id`、`account_masked`、`account_hash`（64 位十六进制 HMAC）、`client`、`fail_reason`、`ip`、`ua`、`device`。

不认识的字段直接忽略（向前兼容）。

账号规范化（`account_hash` 的输入，网关 / log-service / 客户端三处同规则）：去首尾空白、转小写；像手机号的（去掉空格和 `-` 后是 `[+]86` + 11 位）只留 11 位数字。客户端 `LogClient::login(['account' => ...])` 传原文即可，自动算掩码和 HMAC、不存原文。

**脱敏（D4）**：写入口对所有文本字段和 `diff` / `detail` 再过一遍：键名像口令 / token / 验证码 / 签名 / Cookie / 证件 / 卡号的值换成 `[REDACTED]`；文本里的 11 位手机号（含 +86）打成 `138****5678`；`Bearer xxx` 打码。**调用方仍然不要主动往里放业务正文、个人字段原值、密钥**（D4 客户中心口径）。

## 3. jdy-log-client（PHP / Laravel 11）

### 3.1 接入（W2 custops-service、以后的自研服务）

`composer.json`：

```json
"repositories": [
    { "type": "path", "url": "../packages/jdy-log-client", "options": { "symlink": false } }
],
"require": {
    "jdy2/log-client": "*@dev"
}
```

（和 installer-service 引 `jdy-tenant-kit` 一样；服务器上 `sync-src.sh packages` 会把包同步到 `/opt/jdy2/packages`。）包带 Laravel 自动发现，不用改 `bootstrap/providers.php`。

`.env`（部署脚本从 jdy2.conf 写）：

| 键 | 值 |
|---|---|
| `LOG_SERVICE_URL` | `http://127.0.0.1:${JDY2_LOG_PORT:-9231}` |
| `LOG_INTERNAL_TOKEN` | `$JDY2_LOG_INTERNAL_TOKEN`（只读，不生成；jdy2.conf 没有时留空 = 只进 outbox、不投递，31 跑完后重跑本服务脚本即可） |
| `LOG_SERVICE_NAME` | 服务名，如 `custops`（不填用 `APP_NAME` 去掉 `jdy2-` 前缀） |
| `LOG_CENTER_ENABLED` | `true`（D8 默认；`false` = 什么都不记） |

`php artisan migrate` 会建 outbox 表 `jdy_log_outbox`（包自带迁移）。

### 3.2 写日志

```php
use Jdy2\LogClient\LogClient;

// 最常用：网关转发来的平台端请求上记一条（操作人取 X-User-Id / X-Company-Id，X-Platform-Admin: 1 时 side=platform，
// 自动带 IP（X-Real-IP / X-Forwarded-For）、UA、X-Request-Id、方法、路径；result 默认 success）
LogClient::auditRequest($request, [
    'module' => 'customer', 'action' => 'customer.view_detail', 'level' => 2,
    'company_id' => $cid, 'target_type' => 'company', 'target_id' => (string) $cid,
]);

LogClient::audit([...]);     // 自己给全字段
LogClient::event(['type' => 'customer.snapshot', 'qty' => 1234]);
LogClient::security(['type' => 'config_secret_leak', 'severity' => 'critical', 'detail' => ['file' => 'x']]);
```

- 只做一次本地 INSERT，**不发网络请求、不抛异常**（返回 `false` = 没记下，已写 warning 日志）。outbox 表写不进去时追加到 `storage/logs/jdy-log-outbox-fallback.jsonl`，下次投递时搬回。
- `source_id` 不传就自动生成；要幂等（同一件事只记一次）就自己传一个稳定的号，例如 `snap-<cid>-<date>`。
- 顶层字段名像口令的整个丢弃，`diff` / `detail` 里的按规则打码，文本里的手机号打码（与 log-service 同规则）。

### 3.3 投递

命令 `php artisan jdy-log:flush`：取到期的行，每批 ≤500 条且 ≤1.5MB 投给 log-service；成功删行（被拒的单条也删）；失败（连不上 / 5xx / 口令错）按 1、2、4…60 分钟退避，超过 7 天未投出的丢弃并记 error。

- 包已把它登记进宿主的 schedule（每分钟，`withoutOverlapping`）：**服务有 `schedule:run` 的 cron 就不用再加**；没有就在自己的 cron 文件里加一行（照 partner / market 写法）：
  `* * * * * nginx cd /opt/jdy2/<服务> && flock -n /opt/jdy2/run/<服务>-log-flush.lock /usr/bin/php artisan jdy-log:flush --no-interaction >> /opt/jdy2/logs/<服务>-log-flush.log 2>&1`
- 测试里不想真投：`config(['jdy_log.token' => ''])`（只进 outbox），或 `Http::fake()`。

## 4. 网关里的代码（W2 的 Custops 桥、W4 的 ops-config 路由）

网关不用 outbox 表，用本地 spool（A3 方案，`App\Support\Jdy2\Jdy2LogSpool`，cron `jdy2:log-flush` 每分钟投递）：

```php
use App\Support\Jdy2\Jdy2LogSpool;

Jdy2LogSpool::record('audit', [
    'side' => 'platform', 'module' => 'ops_config', 'action' => 'config.probe', 'result' => 'success',
    'actor_user_id' => $uid, 'actor_company_id' => $cid, 'target_type' => 'channel', 'target_id' => 'sms', 'level' => 2,
]);
```

- 自动补 `source_id`（`gw-<ulid>`）、`at`、本请求的 `request_id`、IP、UA；永不抛异常，写不进去返回 `false`。
- **注意不要重复记**：W1 的 `Jdy2AuditTap` 已经给网关上**所有写请求**和配置里的敏感读（导出、`platform/customers/*/accounts|info` 等）自动记一条 `module/action` 粗粒度审计（来源 `gateway`）。W2 / W4 只在需要更细语义（「看了哪家客户的哪个页签」「探测了哪个通道」）时自己再记一条，`action` 用自己的名字。
- 下游服务收到的请求头里有 `X-Request-Id`（网关签发，发往 127.0.0.1 的请求都带），记审计时带上即可串起来（`auditRequest` 自动带）。

## 5. 查询（只读，平台端）

`GET /api/v1/log/admin/{login|audit|events|security|access}`，头 `X-Log-Gateway-Token` + `X-Platform-Admin: 1` + `X-User-Id`。网关转发（`/api/v1/platform/logs/*` → log-service）与前端页面是第二波（LG6）；本波只有接口。筛选：`from` / `to`（默认 7 天，最多 90 天）、`company_id`、`user_id`、`ip`（精确或 `10.0.*`）、`result`、`side`、`module`、`action`（`form.*` 前缀）、`type`、`severity`、`request_id`、`source`、`account`（登录日志按账号查，服务端算 HMAC）、`page` / `per_page`（≤100）。每次查询都记 `log_access_audit`。
