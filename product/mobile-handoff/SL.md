# SL 交接单：短信验证码登录 + 短信找回密码（PC 与手机 H5）

日期 2026-12-07。只新增 overlay 文件、新补丁 `overlay/patches.d/27-sms-auth.mjs`，改了 `mobile-h5/` 的三个登录相关文件；没有执行任何改变 git 状态的命令，没动 /opt/jdy2、/etc，没跑 server/*.sh，没写线上库，没重启服务，没真实发短信。服务器上只用了 `/tmp/jdy2-sl/` 和临时库 `jdy2_tmp_sl`（已删）。

## 一、做了什么

**0. 先查清的现状（只读）**
- 为什么关：审计 Z-001（线上固定短信验证码 + `SMS_DRIVER=log` + 公网注册 / 重置接口 = 知道手机号就能重置任意账号）。A 包在网关加了 `Jdy2PublicAuthFlowGuard`：`AUTH_PUBLIC_SMS_FLOWS=off` 时 `/auth/register`、`/auth/reset-password` 和这两个场景的 `/auth/sms/send` 一律 403 `PUBLIC_SMS_FLOW_CLOSED`；`server/03-backend.sh`、`apply-overlay.sh` 在 `jdy2.conf` 没填短信宝账号时自动写 off。
- 固定验证码：已修。线上 users-service `.env` 的 `SMS_FIXED_CODE` 已是空值；B 包 `Jdy2IdentityServiceProvider` 在 `APP_ENV=production` 或驱动不是 log 时强制忽略它。本包再补一道：两个短信功能任一打开，`sms.fixed_code` 一律作废；本包自己的链路根本不读固定码（`random_int` 生成）。
- 线上配置（只看键名 / 非密钥值）：users-service `APP_ENV=production`、`SMS_DRIVER=log`、没有任何 `SMS_BAO_*` 键；网关 `AUTH_PUBLIC_SMS_FLOWS=off`；`/opt/jdy2/jdy2.conf` 里没有填短信相关键。**结论：短信通道未开通**，本包接口在线上会回 503 `SMS_CHANNEL_UNAVAILABLE`「短信服务未开通」。
- 已有的短信实现：上游 `SmsSender` 接口（`LogSmsSender` / `SmsBaoSender`，短信宝 HTTP 明文、验证码模板）；计费包在外面套的 `MeteredSmsSender`（只记不拦，登录前无企业不计费）；合作伙伴包的 `NotifySmsService`（通知短信，直连短信宝）。本包复用容器里的 `SmsSender`（即短信宝验证码模板 + 计费包装），不新增通道。

**1. 接口（网关只转发，业务全在 users-service）**

| 接口 | 体 | 成功返回 |
|---|---|---|
| `GET /api/v1/auth/sms/options` | – | `{sms_login, sms_reset_password, channel_ready, code_length:6, resend_seconds:60}` |
| `POST /api/v1/auth/sms/code` | `{mobile, scene: login\|reset_password}` | `{message:'如该手机号已注册，将收到短信验证码', expires_in:300, resend_in:60, code_length:6}` |
| `POST /api/v1/auth/sms/companies` | `{mobile, code}` | `{user_id, companies, suspended_companies, sms_login_ticket, ticket_expires_in:300}` |
| `POST /api/v1/auth/sms/login` | `{sms_login_ticket, company_id, client: pc\|h5}` | 同 `/auth/login`：`{user_id, company_id, token, token_type, must_change_password}` |
| `POST /api/v1/auth/sms/reset-password` | `{mobile, code, password}`（`^\w{6,18}$`） | `{message:'密码已重置，请使用新密码登录'}` |

错误体统一 `{code, message, errors:{字段:[message]}}`（PC 取 errors、H5 取 message 都能直接显示）：`SMS_FEATURE_DISABLED` 403、`SMS_CHANNEL_UNAVAILABLE` 503「短信服务未开通」、`SMS_TOO_FREQUENT` / `SMS_DAILY_LIMIT` / `SMS_IP_LIMIT` / `SMS_VERIFY_TOO_MANY` 429（带 `retry_after` 和 `Retry-After` 头）、`SMS_CODE_INVALID` 422「验证码错误或已失效」、`SMS_CODE_ATTEMPTS_EXCEEDED` 429、`SMS_LOGIN_TICKET_INVALID` 422、上游的 `AUTH_ACCOUNT_FROZEN` / `AUTH_NOT_IN_COMPANY` / `AUTH_COMPANY_SUSPENDED` 422；users-service 连不上 503 `AUTH_SERVICE_UNAVAILABLE`。

**2. 安全措施（逐条有 phpunit 用例）**
- 验证码 6 位随机、5 分钟有效（配置只能调严）、只存 HMAC（密钥 APP_KEY）；同一条错 5 次作废，作废后正确码也不行；新发会作废同号同场景旧码；登录码和重置码不能混用；一次性。
- 频控：同号 60 秒冷却（两个场景合计）、同号滚动 24 小时 10 条、同 IP 滚动 1 小时 20 条、同 IP 每小时验错 60 次；外层 nginx `jdy2_sms` 限速区（`/api/v1/auth/sms/` 前缀，每 IP 10r/m）照常生效。
- 不泄露是否注册：未注册号码同样落一条 ghost 记录（永远验不过、不发短信），返回同一句话；冷却 / 上限 / 错误次数序列与已注册号码逐字相同；真正调短信通道放在响应发出之后（php-fpm `terminating`），响应时间也一致。
- 来源 IP：网关把 `$request->ip()`（trustProxies 之后的真实地址）放进 `X-Jdy2-Client-Ip`，丢掉客户端自带的同名头；users-service 只认本机来的该头（配置了服务间口令时还要口令对）。
- 生产禁止固定验证码（见第 0 条）；生产环境 `log` 驱动永远算「未开通」。
- 重置密码：改密、清强制改密标记、删除该用户全部 token（所有端），users-service 通知网关 `internal/jdy2/auth-cache/revoke`，网关转发层收到成功后也立即 `AuthMeCache::revokeUser`（双保险），并从响应去掉内部字段。
- 验证码登录：两步走（照微信扫码登录），票据 48 位随机、5 分钟、一次性（选错企业时放回，可换一家）；签发走上游 `issueCompanySessionToken`（复查成员状态、企业暂停），client 只允许上游 `passwordAuthClients()`（pc / h5 / 小程序补丁放行的 miniprogram）。
- 审计：表 `jdy2_sms_auth_logs` 记录每次发码（accepted / accepted_unregistered / cooldown / daily_limited / ip_limited / channel_unavailable）、送达（sent / failed + 通道原因）、验码（ok / invalid / attempts_exceeded / ip_limited）、登录（ticket_issued / token_issued / ticket_invalid / company_not_allowed / refused / account_blocked）、重置（password_reset + 吊销 token 数）；手机号只存掩码 + HMAC，验证码 / 密码 / token 不落；同时写应用日志 `jdy2_sms_auth.*`。

**3. 文件**
- 网关（`overlay/newcube/backend/`）：`app/Providers/Jdy2SmsAuthServiceProvider.php`（5 条公开路由，只挂 `api` 组）、`app/Http/Controllers/Api/V1/Jdy2SmsAuthController.php`、`tests/Feature/Jdy2SmsAuthGatewayTest.php`。
- users-service（`overlay/newcube/services/users-service/`）：`app/Providers/Jdy2SmsAuthServiceProvider.php`、`app/Http/Controllers/Jdy2SmsAuthController.php`、`app/Jdy2SmsAuth/{SmsAuthService,SmsAuthChannel,SmsAuthAudit,SmsAuthError}.php`、`config/jdy2_sms_auth.php`、`database/migrations/2026_12_10_300001_create_jdy2_sms_auth_tables.php`（`jdy2_sms_auth_codes`、`jdy2_sms_auth_logs`）、`tests/Feature/Jdy2SmsAuthTest.php`。
- 补丁 `overlay/patches.d/27-sms-auth.mjs`：网关、users-service 的 `bootstrap/providers.php` 各 +1 行；vueweb `views/login/index.vue`（「短信登录」页签 + 组件、忘记密码入口按开关）、`views/login/modules/reset-pwd.vue`（找回密码改走新接口，3 处 import / 错误码替换）。marker 前缀 `jdy2-sl:`。
- PC 新文件（`overlay/vueweb/src/`）：`service/api/jdy2-sms-auth.ts`、`hooks/business/jdy2-sms-captcha.ts`、`views/login/modules/jdy2-sms-login.vue`。开关来自 `GET /auth/sms/options`（服务器配置），取不到按全关；`sms_login` 关时不显示页签；`sms_reset_password` 关时点「忘记密码」只提示「找回密码暂未开放，请联系企业管理员重置密码」；`channel_ready=false` 时短信页签里显示「短信服务未开通」，发码时接口也回同一句。
- 手机 H5（只改登录相关）：`mobile-h5/api/auth.js`（新增 `sendAuthSmsCode`；`resetPassword` 改到 `/auth/sms/reset-password`；`loginCompaniesBySms` / `loginBySms` 路径不变、注释改为已实现；上游 `sendSms` 原样保留给修改密码页）、`mobile-h5/pages/login/index.vue`（发码改用新接口、冷却按服务器 `resend_in` / `retry_after`、`SMS_CHANNEL_UNAVAILABLE` 显示「短信服务未开通」、票据失效回第一步、错满 5 次清空验证码）、`mobile-h5/static/config/app-config.js`（只改注释，`SMS_LOGIN` / `SMS_RESET_PASSWORD` 仍为 false）。

## 二、怎么验证（已做）

服务器 `/tmp/jdy2-sl/`：newcube / vueweb 取 `git archive HEAD`，vendor `cp -a` 后 `composer install` 补 dev 依赖；先叠「不含 SL 文件」的 overlay 量基线，再叠完整 overlay。
- 补丁：完整 overlay `patch-upstream.mjs --newcube` 第一遍 exit 0，第二遍「新打 0 处，已打过 132 处」；`--vueweb` 两遍同样 exit 0、第二遍 0 新打。新 PHP 文件全部 `php -l` 通过。`route:list --path=auth/sms` 有 5 条新路由，只挂 `api`。
- users-service `Jdy2SmsAuthTest`：**OK（24 tests, 165 assertions）**，sqlite 与 MySQL 8（临时库 `jdy2_tmp_sl`，migrate / rollback / 再 migrate 都通过，已 DROP）各跑一遍。覆盖：开关、通道未开通 503（含生产 + log 驱动）、非法场景、注册 / 未注册响应逐字相同且只给注册号发短信、未注册号验错序列与注册号逐字相同、60 秒冷却（59 秒仍拒、61 秒放行）、同号日上限（含未注册号）、同 IP 小时上限、X-Jdy2-Client-Ip 只认本机来源、6 位 + 5 分钟过期、错 5 次作废、一次性 + 场景隔离、验错按 IP 上限、固定码无效、Provider 清固定码、pc / h5 登录 token 名 `auth:pc` / `auth:h5` 且 `/auth/me` 可用、票据一次性 / 选错企业可重试 / 非法 client、冻结账号拒绝、伪造票据、重置后 3 个 token 全删 + 新密码可登录 + 网关吊销被调用、未注册号重置等同验证码错、密码规则、审计行顺序且不含手机号明文 / 验证码 / 密码、通道失败（短信宝回 41）审计 failed 且作废验证码。短信通道一律 Http::fake 假装短信宝，从假通道收到的正文里取验证码。
- users-service 全量：196 tests、11 个失败，与不含 SL 时的基线 172 tests / 11 失败逐条相同（上游老用例）。
- 网关 `Jdy2SmsAuthGatewayTest`：**OK（9 tests, 44 assertions）**：路由存在且不鉴权、白名单字段、`X-Jdy2-Client-Ip` 覆盖客户端伪造值、状态码与 `Retry-After` 透传、H5 的 form-urlencoded 体转成 JSON 下传、重置成功吊销网关缓存并隐藏 `revoked_user_id`、失败不吊销、密码不 trim、下游不可达 / 非 JSON 回 503、上游 `/auth/sms/send` 仍受 `AUTH_PUBLIC_SMS_FLOWS` 管而新接口不受。
- 网关全量：280 tests、**18 个失败，与基线（271 tests / 18 失败）逐条相同**，没有新增。
- 端到端（`php -S` 起网关 18581 + users-service 18582，sqlite，`SMS_DRIVER=log` + `JDY2_SMS_ALLOW_LOG_CHANNEL=true` 的本地联调通道，验证码从 users-service 日志取，未发真短信）：options → 发码（form 体）→ 未注册号同一响应 → 60 秒内重发 429 → 错码 422 → 换企业 + 票据 → `client=h5` 登录拿 token → 票据复用 422 → token 调 `/auth/me` 200 → 61 秒后发重置码 → 重置成功（响应里没有 `revoked_user_id`）→ 旧 token 401 → 新密码 `/auth/login` 200；审计表 13 行齐全。进程已停。
- 前端：vueweb（干净上游 + 完整 overlay）`vite build --mode prod` 通过（产物里有 `/auth/sms/options`）；`vue-tsc` 不增，数字见第五节第 1 条。mobile-h5 `npm run build:h5`、`npm run build:mp` 都通过（node_modules 从 H1 的副本复制，没改它），H5 产物里有 `/auth/sms/code`。

## 三、与要求不一致

1. **没做图形验证码 / 滑块**（要求写的是「之外至少做到」）。现有频控 + nginx 限速兜底；如要加，建议在 `/auth/sms/code` 前加一个独立的人机校验接口，本包不动。
2. **发码路径不是 H1 约定的 `/auth/sms/send`，而是 `/auth/sms/code`**：上游网关这条路由的 scene 白名单写死、且归 `AUTH_PUBLIC_SMS_FLOWS` 管，不覆盖上游路由。companies / login 两条与 H1 契约一致；重置走新路径 `/auth/sms/reset-password`（上游 `/auth/reset-password` 会回「手机号未注册」，泄露是否注册，继续关着）。H5 已对齐。
3. 「每日上限」按**滚动 24 小时**计；冷却按**同号两个场景合计**。
4. PC 的开关不是平台管理后台里的开关（没有现成的登录类功能开关可照抄），而是 users-service `.env` 配置经 `GET /auth/sms/options` 下发，改完 `config:clear` 即生效、不用重新构建前端。H5 仍是 `app-config.js` 的两个开关（要求默认关），两边各自打开。
5. 送达在响应之后进行：短信宝拒绝（余额不足等）用户看不到具体原因，只会收不到短信；原因进审计表 `deliver/failed`，该码作废，60 秒后可重发。
6. 验证码登录的账号如果一家企业都没有，提示「请使用账号密码登录后创建企业」（不通过短信签发建企前会话）。
7. 上游的自助注册没有动，仍由 `AUTH_PUBLIC_SMS_FLOWS` 关着；PC 登录页「点击注册」照旧会看到 `PUBLIC_SMS_FLOW_CLOSED` 提示。

## 四、需要总控配合（部署与上线）

**部署（功能默认关，部署后行为不变）**
1. 同步 overlay 后跑补丁（`27-sms-auth.mjs` 随 `patch-upstream.mjs` 自动加载）。新增 `app/Jdy2SmsAuth/` 命名空间：网关、users-service 都执行 `composer dump-autoload -o` 和 `php artisan optimize:clear`（若线上用 `config:cache`，之后重新 cache）。
2. 迁移（users-service 主库）：`php artisan migrate --force --path=database/migrations/2026_12_10_300001_create_jdy2_sms_auth_tables.php`（update.sh 的整体 migrate 也会跑到；幂等，有表就跳过）。建议 `apply-overlay.sh` 照 `partner_migrate` 的写法加这一个文件。
3. vueweb 重新构建（登录页、找回密码面板）；mobile-h5 重新构建可选（`29-mobile-h5.sh`），不构建也只是 H5 仍用旧接口——而开关是关的，看不到入口。
4. 网关不需要新 env。users-service 已有的 `GATEWAY_INTERNAL_URL`（线上已配）用于重置后通知网关清缓存。

**users-service `.env` 新键**（全部可选，括号内为默认）

| 键 | 默认 | 说明 |
|---|---|---|
| `JDY2_SMS_LOGIN` | false | 短信验证码登录总开关 |
| `JDY2_SMS_RESET_PASSWORD` | false | 短信找回密码总开关 |
| `JDY2_SMS_MOBILE_DAILY_MAX` | 10 | 同号滚动 24 小时上限 |
| `JDY2_SMS_IP_HOURLY_MAX` | 20 | 同 IP 滚动 1 小时发码上限 |
| `JDY2_SMS_VERIFY_IP_HOURLY_MAX` | 60 | 同 IP 每小时验错上限 |
| `JDY2_SMS_RESEND_SECONDS` | 60 | 冷却（只能 ≥60） |
| `JDY2_SMS_CODE_TTL_SECONDS` / `JDY2_SMS_MAX_VERIFY_ATTEMPTS` | 300 / 5 | 只能调严（上限 300 秒 / 5 次） |
| `JDY2_SMS_LOGIN_TICKET_TTL` | 300 | 选企业票据有效秒数 |
| `JDY2_SMS_ALLOW_LOG_CHANNEL` | false | 仅本地联调：log 驱动算开通（production 无效），线上不要设 |
| `JDY2_SMS_SEND_AFTER_RESPONSE` | true | 线上保持 true（防计时探测） |
| `JDY2_SMS_CODE_RETENTION_DAYS` / `JDY2_SMS_AUDIT_RETENTION_DAYS` | 2 / 180 | 记录保留天数（发码时约 1% 概率顺手清理） |

建议在 `jdy2.conf` 加同名键 `JDY2_SMS_LOGIN`、`JDY2_SMS_RESET_PASSWORD`，由 `apply-overlay.sh` 写进 users-service `.env`（例如 `set_env "$US_ENV" JDY2_SMS_LOGIN "${JDY2_SMS_LOGIN:-false}"`）。本包没改 server 脚本。

**上线时怎么打开**
1. 开通短信宝并报备签名 / 验证码模板（正文是上游模板「【签名】您的验证码为xxxxxx，有效期5分钟。…」）。`jdy2.conf` 填 `JDY2_SMS_BAO_USER`、`JDY2_SMS_BAO_PASSWORD`（登录密码 32 位小写 MD5）、`JDY2_SMS_BAO_SIGNATURE`，由 `03-backend.sh` 写成 users-service 的 `SMS_DRIVER=smsbao` 等。**同时在 `jdy2.conf` 写 `JDY2_PUBLIC_SMS_FLOWS=off`**：否则脚本见到短信宝账号会自动把网关 `AUTH_PUBLIC_SMS_FLOWS` 改成 on，重新放开上游会泄露是否注册的找回密码（自助注册要不要开另行决定）。
2. users-service `.env`：`JDY2_SMS_LOGIN=true`、`JDY2_SMS_RESET_PASSWORD=true`，`php artisan config:clear`。
3. 自检：`curl https://域名/api/v1/auth/sms/options` 应为 `channel_ready:true` 且两个开关为 true；用自己的手机号走一遍发码 → 登录、发码 → 重置；查 `jdy2_sms_auth_logs` 有 `deliver/sent`。
4. PC 登录页自动出现「短信登录」页签、「忘记密码」可进入，无需重新构建。
5. H5：把 `/opt/jdy2/mobile-h5/dist/static/config/app-config.js` 的 `SMS_LOGIN`、`SMS_RESET_PASSWORD` 改 true（立即生效）；同时改仓库 `mobile-h5/static/config/app-config.js`，否则下次构建会被覆盖回 false。
6. 关闭：users-service 两个开关改回 false + `config:clear`（PC 页签自动消失），H5 两个开关改回 false。

**给 H2 / 其它包**：`mobile-h5/pages/user/change-password.vue` 用的 `sendSms`（上游 `/auth/sms/send` scene=change_password）带着 `skipAuth: true`，而上游这个场景要求 Bearer，应当会 401——这是原有写法，本包按文件边界没动，请 H2 看一下。

## 五、已知问题

1. vue-tsc：干净上游 + 本地完整 overlay（含其它包正在做的文件）先 `vite build` 再 `vue-tsc --noEmit --skipLibCheck`：**加 SL 之前 src 171 条（全部 172），加 SL 之后 src 171 条（全部 172），去掉行号逐条比对完全相同**；SL 的 3 个新文件和被补丁改的 `index.vue` / `reset-pwd.vue` 0 个错误。基线超过 170 是其它包在制文件带来的（市场、公式编辑器等），不是 SL 引入的；登录目录里原有的 i18n 键错误（pwd-login / code-login / register）是上游老问题。
2. 没在真实浏览器里点过 PC / H5 的登录页（没有可用的线上测试账号，且线上库不可写）；UI 只经过构建和类型检查，接口链路经过上面的端到端验证。
3. nginx `jdy2_sms` 限速区是每 IP 10 次 / 分钟（突发 5），覆盖 `/api/v1/auth/sms/` 下全部接口（含 options 以外的四个 POST）：同一出口 IP 的办公室同时很多人用短信登录时可能被 429，可调 `JDY2_RL_SMS`。
4. 重置密码不会清掉 users-service 的「账号连续输错密码锁定」（Z-033），被别人撞锁的账号重置后仍要等锁定窗口结束才能用密码登录（短信登录不受这个锁影响）。
5. 短信正文沿用上游模板，登录与重置共用一条，签名默认值仍是上游写死的「天津盛世安泰科技」——必须在 `jdy2.conf` 填 `JDY2_SMS_BAO_SIGNATURE`。
6. `jdy2_sms_auth_codes` 的清理是发码时概率触发，没有定时任务；量很小，不影响。
7. 服务器 `/tmp/jdy2-sl/` 验证完已删除。
