# I 包交接单：网关接入、上游通知接口、部署脚本

契约：product/13-合作伙伴研发契约.md §1 §2 §3 §6 §8 §9（I 行）§10。没碰 git，服务器只用过 `/tmp/jdy2-partner-I/`（已删）。

## 1. 做了什么（文件清单）

**网关（overlay/newcube/backend）**
- `config/jdy2_bridge.php`：加 `partner_url`（ATOMIC_PARTNER_URL，默认 127.0.0.1:9229）、`partner_gateway_token`（PARTNER_GATEWAY_TOKEN）、`partner_internal_token`（PARTNER_INTERNAL_TOKEN）、`partner_delegation_enabled`（PARTNER_DELEGATION_ENABLED，默认 false）、`partner_menu_inject`（PARTNER_MENU_INJECT，默认 true）、`partner_activity_ping`（PARTNER_ACTIVITY_PING，默认 true）。
- `app/Providers/AiBridgeServiceProvider.php`：只加了一行注册 `PartnerBridgeServiceProvider`。
- `app/Providers/PartnerBridgeServiceProvider.php`（新）：路由 `api/v1/partner/admin/{path?}` → 平台端、`api/v1/partner/{path?}` → 企业端，中间件 `api, users.service.token.auth, ensure.company.active`（**不挂** subscription.write.guard）；菜单中间件 prepend 到 api 组；活跃打点 push 到 api 组。
- `app/Http/Controllers/Api/V1/PartnerBridgeController.php`（新）：转发到 9229，**覆盖**客户端传来的同名头：X-Partner-Gateway-Token、X-Company-Id、X-User-Id、X-Company-Role、X-Platform-Admin、X-Forwarded-For；委托会话再带 X-Delegate-Id、X-Real-User-Id（读 request attribute `jdy2_delegate` 的 `delegate_id|delegation_id|id`、`real_user_id`）。`/partner/internal/**` 与路径穿越一律 404；admin 非平台管理员 403 `PLATFORM_ONLY`；超时 / 连不上 / 上游 5xx HTML → 503 `{code:'UPSTREAM_UNAVAILABLE', data:{service:'partner-service'}}`；上游 4xx JSON 原样透传。
- `app/Support/Jdy2/PartnerClient.php`（新）：menu-context（query 带 `company_id、user_id、company_role、platform_admin(1/0)`，后两个由网关 BillingContext 算好；缓存键含角色和平台管理员标记，60s + 24h 旧值兜底 + 失败 15s 熔断）、activity 上报（体里 `day` 与 `date` 都给，A 认 `day`）。
- `app/Http/Middleware/InjectPartnerMenus.php`（新）：按 §8 菜单表注入「服务商」「合作伙伴中心」两个顶层（AI 生成之后、套餐中心 / 平台管理 / 用户中心之前，伙伴中心紧跟服务商），平台项挂到 platform-manage 下（没有就建）。只下发白名单 routeKey；白名单 + `HIDDEN_KEYS`（`service-provider_profile`、`service-provider_delegation-review`、`partner-join`、`delegate-enter`：认得但永不下发，A 在 service_provider_items 里带的前两个被吞掉）正好等于契约 §8 全部 31 个 routeKey（含 J 的 9 个），有单测锁住。partner 挂了且无缓存 → 只给「服务商名录」；委托开关关时委托页不下发；不下发 partner-join / delegate-enter。
- `app/Http/Middleware/Jdy2ActivityPing.php`（新）：每人每企业每天（北京时间）一次，Cache::add 去重，terminate 阶段发，失败删去重键下次重试；匿名 / 委托会话不打点。
- `tests/Feature/Jdy2PartnerGatewayTest.php`（新，30 个用例；含按 A 的 MenuContext 真实返回形状的解析用例、§8 全量 routeKey 覆盖用例）。
- `overlay/patches.d/16-partner-gateway.mjs`（新）：bootstrap/app.php 的 `ensure.company.active` 别名、public/index.php 的 `handleRequest` 两处只加注释的绊线（上游改了就报错）。

**users-service（overlay/newcube/services/users-service）**
- `config/jdy2_notify_sms.php`、`app/Jdy2Notify/NotifySmsService.php`、`app/Http/Controllers/Jdy2NotifySmsController.php`、`app/Providers/Jdy2NotifySmsServiceProvider.php`、`tests/Feature/Jdy2NotifySmsTest.php`（新）。
- `overlay/patches.d/51-partner-users.mjs`（新）：providers.php 注册上面的 Provider。
- 接口 `POST /api/v1/internal/jdy2/notify-sms {phone|user_id, template, vars, bill_company_id?, ref_id?, dry_run?}` → `{code:'OK', data:{sent, reason?, segments?}, sent, reason…}`；reason：NOT_CONFIGURED / NO_PHONE / RATE_LIMITED（每号每小时 10 条）/ SEND_FAILED / DRY_RUN。带 bill_company_id 才计该企业 `sms`（BillingGate::record，按条数计段），不带 = 平台通知不计费。

**crontab（server/crontab-patches/）**
- `partner-notify-files/configs/jdy2_partner_notify.php`、`partner-notify-files/web/jdy2_partner_notify.php`、`partner-notify-apply-patches.php`、`partner-notify-tests/CrontabPartnerNotifyTest.php`（新）；`server/14-crontab.sh` 加第 2.8 步和权限。
- 接口 `POST http://127.0.0.1:9217/web/jdy2_partner_notify.php {company_id, user_id, title, content, link?, level?, idempotency_key?}`；写平台库收件箱（viewcid=company_id，company_id=0 任何企业下可见）+ MQTT 推送；**不计 billing messages**；带反代头一律 404；`GET ?ping=1` 自检。

**部署脚本（server/）**
- `24-partner-service.sh`（新）、`25-installer-service.sh`（新，含 `/opt/jdy2/bin/jdy2-sandbox-grant` 和 `/etc/sudoers.d/jdy2-installer` 的生成）。
- 改：`lib.sh`（OWN_SERVICES、guard_path 放行 /etc/sudoers.d/jdy2-*、`partner_delegation_effective`）、`sync-src.sh`（partner-service / installer-service / packages）、`health.sh`、`07-cron.sh`、`harden.sh`、`update.sh`（健康检查、回退跳过 jdy2_partner / jdy2_installer）、`apply-overlay.sh`（`partner_write_env` / `partner_selfcheck`）、`jdy2.conf.example`、`14-crontab.sh`。
- `部署文档.md`：加 11d（24）、11e（25）两行。

## 2. 怎么验证的

在服务器 `/tmp/jdy2-partner-I/`（git archive 出的干净上游 + 本仓库 overlay，用完已删）：
- `php -l` 全部新 PHP 文件；`bash -n server/*.sh` 全过。
- `patch-upstream.mjs` 连跑两次：第一次三处 I 包锚点各打上 1 次，第二次全部「已打过」，rc=0。
- 网关 phpunit（vendor `cp -a` 后 composer install dev）：`Jdy2PartnerGatewayTest` 30 个通过（总控追加改动后在服务器 /tmp 重跑）（1 个真实路由用例因上游 users/menu 依赖库而跳过，中间件已直接覆盖）。网关全量 217 个里 18 个失败，**把 Partner 注册行拿掉后同样这 18 个失败**（上游 / 别的包既有问题，与 I 包无关）；反而拿掉后 F 包的 `Jdy2DelegationGuardTest::test_blacklisted_routes_are_denied` 会多失败一个。
- users-service `Jdy2NotifySmsTest` 9 个通过（按文件路径跑；`--filter` 会因 F 包的 `Jdy2DelegationTokenTest::call()` 可见性致命错误中断，见第 5 节）。
- crontab：`CrontabPartnerNotifyTest` 9 个通过；在 crontab configs/web/mqtt 的拷贝上用假 conf 连跑两次 apply（rc=0、`--check` 通过、配置 640、含 token / internal_token 两把），再用 `X-Internal-Service-Token` 实打 `?ping=1` 返回 `{"ok":true,"ping":true}`。
- 授权助手：把 25 里生成的脚本单独渲染出来，`bash -n` 通过；`grant abc / 0 / 1;x / 01 / 1 2` 全部退出码 2，`check` 输出 OK。
- 确认 Laravel `PendingRequest::timeout / connectTimeout` 接受 float。

## 3. 与契约不一致及理由

- **通知口令**：契约只说「带内部口令」。A 包 `NotifyDispatcher` 实际带的是平台公共口令 `X-Internal-Service-Token`（INTERNAL_SERVICE_TOKEN）。两个接口现在**任一对上即放行**：专用口令（crontab `X-Jdy2-Notify-Token`，users-service `X-Notify-Token`，都 = JDY2_PARTNER_NOTIFY_TOKEN）或公共口令。24 也把 `PARTNER_NOTIFY_TOKEN` 写进了 partner 的 .env，A 想换成专用口令时直接加头就行。
- 网关 partner 路由比 billing 多挂了 `ensure.company.active`（停用企业不能操作伙伴业务）。
- 菜单：partner 挂了时用 24h 内的旧缓存兜底（契约只说「只给服务商名录」，那是没缓存时的行为）；拿不到上下文时**不下发**平台项。
- 委托会话不上报活跃（伙伴员工在客户企业里操作，不算客户活跃）。
- 委托开关生效 = jdy2.conf 写 true **且** 审计强制项都开着（服务间口令强制覆盖 users/company/forms/workflow，Z-021；`JDY2_FORMS_SCOPE_GUARD` 不是 off，Z-018；`JDY2_AUTH_MEMBER_RECHECK` 不是 false，Z-016）；否则 24 和 apply-overlay 都写 false 并告警。沙箱开关跟着委托开关：委托没生效时也写 false。

## 4. 需要别的包配合

- **A（partner-service）**：24 写进 .env 的键：DB_*、PARTNER_RO_DB_HOST/PORT/USERNAME/PASSWORD、PARTNER_CENTRAL_DB、PARTNER_TENANT_DB_PREFIX、PARTNER_GATEWAY_TOKEN、PARTNER_INTERNAL_TOKEN、PARTNER_DELEGATION_ENABLED、PARTNER_SANDBOX_ENABLED、PLATFORM_COMPANY_ID、PUBLIC_BASE_URL、BILLING_URL、BILLING_INTERNAL_TOKEN、INSTALLER_URL、INSTALLER_INTERNAL_TOKEN、USERS_SERVICE_URL、COMPANY_SERVICE_URL、FORMS_SERVICE_URL、GATEWAY_INTERNAL_URL、PARTNER_NOTIFY_INBOX_URL、PARTNER_NOTIFY_SMS_URL、PARTNER_NOTIFY_TOKEN、INTERNAL_SERVICE_TOKEN、MAIL_*。网关调你的两个内部接口（头 `X-Partner-Internal-Token`、`X-Service-Name: gateway`、`X-Company-Id`、`X-User-Id`）：
  - `GET /api/v1/internal/partner/menu-context?company_id&user_id&company_role&platform_admin`（已按 A.md「需要 I」传后两个）→ 已核对 A 的 `MenuContext::compute()` 返回 `{service_provider, service_provider_items, partner_center:{visible, items}, platform, is_partner, status, team_roles, todo_count, can_join}` 与网关解析一致（外层 `{data:…}` 也认；多出的字段网关忽略）。`service_provider_items` 不给时网关按角色给默认。平台项网关还会再用自己的 isPlatformAdmin 把一道关。
  - `POST /api/v1/internal/partner/activity {company_id, user_id, day:'Y-m-d', date, at}`，2xx 即成功，非 2xx 网关第二天前会重试。
  - 24 的 selftest 会打：`/up`、menu-context 带 / 不带口令、`/api/v1/partner/me` 不带网关口令 403、`/api/v1/partner/admin/*` 带网关口令但 `X-Platform-Admin: 0` 应 403。路由名不同请告诉 I 或直接改 24 第 8 节。
  - 定时：`/etc/cron.d/jdy2-partner` 每分钟 `schedule:run`（flock partner-schedule.lock）。
- **F（委托）**：网关读 request attribute `jdy2_delegate`（数组，`delegation_id`/`delegate_id`、`real_user_id`），已与 Jdy2DelegationGuard 对上。
- **G（installer / 沙箱）**：
  - 25 写进 installer .env：DB_*（jdy2_installer）、DB_TENANT_HOST/PORT/USERNAME/PASSWORD（jdy2_installer_rw）、TENANT_DB_PREFIX、CENTER_COMPANY_DB、SANDBOX_GRANT_COMMAND（`sudo -n /opt/jdy2/bin/jdy2-sandbox-grant`）、INSTALLER_INTERNAL_TOKEN、PARTNER_URL、PARTNER_INTERNAL_TOKEN、COMPANY/FORMS/WORKFLOW/PRINT/DATAFACTORY_SERVICE_URL、BILLING_URL、BILLING_INTERNAL_TOKEN、INTERNAL_SERVICE_TOKEN。
  - 授权：`sudo -n /opt/jdy2/bin/jdy2-sandbox-grant grant <company_id>`（克隆前）/ `revoke <company_id>`（销毁时），输出 OK、退出码 0；2 = 参数不对，3 = 不是未销毁的沙箱或租户库不存在。**依赖企业中心库表 `jdy2_newcube_company.jdy2_sandbox_companies(company_id, destroyed_at)`**，请 G 的 company-service overlay 建它，并在建沙箱库之后、grant 之前写入该行。只授该库读写（无 GRANT OPTION），正式企业库永远只有 SELECT —— 委托「发布到生产」要写客户正式库的话，**不能**走这个账号，需要 G 另定方案（比如走 forms / company 的内部接口）。
  - 25 的 selftest 打 `GET /api/v1/internal/installer/tasks/0`（带 `X-Installer-Internal-Token` 应 404，不带应 403），worker 命令名 `installer:work`（单 worker，flock installer-work.lock，单次最长 2 小时）。不一致请改 25 第 6、8 节。
  - composer 若引用 `../packages/jdy-tenant-kit`：仓库里要有 `packages/`，`sync-src.sh packages` 同步到 `/opt/jdy2/packages`。
- **前端（伙伴中心 / 服务商 / 平台页）**：
  - partner-join、delegate-enter 两个页面网关不下发菜单，**路由不要加 requiresServerMenu**；隐藏页（详情页等）用 `activeMenu` 指向白名单里的父菜单。
  - 菜单 routeKey 必须在 InjectPartnerMenus 的白名单里（§8 表原样），新加页面要先改白名单。
  - 网关 503 `UPSTREAM_UNAVAILABLE` 时页面给「服务暂不可用」，不要当登录失效。
- **billing（D）**：24 会写 billing .env 的 `BILLING_PARTNER_CALLBACK_URL`、`BILLING_PARTNER_INTERNAL_TOKEN` 并 config:cache；键名若不同请改 24。

## 5. 已知问题

- 网关全量测试有 18 个既有失败（Dashboard / Forms / SystemApps / MemberMenuGrant 等，与 I 包无关，拿掉 Partner 注册后同样失败）。
- users-service 的 F 包测试 `tests/Feature/Jdy2DelegationTokenTest.php` 第 97 行 `call()` 声明成了 private/protected，与 Laravel TestCase 的 public `call()` 冲突，PHP 直接致命错误，导致 `phpunit --filter ...` 整个跑不起来；请 F 改名。
- installer-service 目录仓库里还没有（G 未交付），25 的 composer / migrate / worker 未实跑过；partner-service 也未在服务器上实跑 24（§10 不许运行 server/*.sh）。
- 所有 php-fpm 池都以 nginx 运行，sudoers 放行的是运行用户 nginx：任何一个池被打穿都能调授权助手，但助手只对「中心库里登记为未销毁沙箱」的企业授权，风险限于沙箱库。
- 站内信幂等记录放在 crontab runtime 目录（7 天），不是库；partner 外发箱重试超过 7 天的同一键会再落一条。
- 菜单旧缓存兜底 24h：partner 挂了期间伙伴资格变化（被停用）最长 24h 后菜单才消失；接口本身由 partner 鉴权，不受影响。
