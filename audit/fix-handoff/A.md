# A · 网关守卫与 overlay 机制 —— 交接单

2026-12-06。验收在服务器 `/tmp/jdy2-fix-A/` 完成，目录已删除，没有碰 `/opt/jdy2`（只读复制了一份网关 vendor 到临时目录）、没有写库、没有重启任何服务。

## 一、改了哪些文件

全部在白名单内。没有整文件覆盖上游文件。

| 文件 | 新增 / 修改 | 内容 |
|---|---|---|
| `overlay/patch-upstream.mjs` | 改 | 末尾加 `patches.d` 加载器；F13（站内信兜底轮询）按上游两种形态自动选锚点；头注释补清单 |
| `overlay/patches.d/10-gateway.mjs` | 新 | 网关 5 组锚点，见下 |
| `overlay/newcube/backend/config/jdy2_guard.php` | 新 | 本包全部开关和阈值（只读 `.env`，无口令值） |
| `overlay/newcube/backend/config/cors.php` | 新 | CORS 白名单（Z-141） |
| `.../app/Providers/Jdy2GatewayGuardServiceProvider.php` | 新 | 挂守卫、排顺序、改鉴权别名、出站统一带口令、注册内部接口 |
| `.../app/Http/Middleware/Jdy2AuthenticateWithUsersServiceToken.php` | 新 | 继承上游鉴权类重写 `handle()`：共享缓存、负缓存、401/5xx 归一、清缓存 |
| `.../app/Http/Middleware/Jdy2PlatformRouteGuard.php` | 新 | 平台 / 归属守卫 + 控制面企业暂停检查 |
| `.../app/Http/Middleware/Jdy2MustChangePasswordGuard.php` | 新 | 强制改密 |
| `.../app/Http/Middleware/Jdy2PublicAuthFlowGuard.php` | 新 | 公开短信流程开关、去 `plan_id`、限流 |
| `.../app/Http/Middleware/Jdy2GatewayResponseFilter.php` | 新 | 套餐读过滤、菜单去占位页 |
| `.../app/Http/Controllers/Api/V1/Jdy2AuthCacheController.php` | 新 | 内部接口：让鉴权缓存立即作废 |
| `.../app/Support/Jdy2/AuthMeCache.php`、`GatewayIdentity.php` | 新 | 缓存与身份判断的公共代码，含「守卫在鉴权之后执行」的断言 |
| `.../app/Http/Controllers/Api/V1/AiBridgeController.php` | 改 | 拒绝二次编码 / `..` / `internal` 路径；SSE 按用户限并发、限时长；超时改白名单 |
| `.../app/Services/BridgePlan/BridgePlanClient.php` | 改 | 已知绑定的企业，桥连续查不到超过宽限期后按锁定处理 |

`10-gateway.mjs` 动了上游这几处（都在 `newcube/backend`）：

- `bootstrap/providers.php`：+1 行注册 `Jdy2GatewayGuardServiceProvider`。
- `bootstrap/app.php`：+5 行 `trustProxies`。
- `AuthEngineController.php`：建企业超时 `usersHttp(60)` 改读配置（默认 90）；`me()` 开头 +6 行，复用鉴权中间件本次请求刚取到的结果。
- `AuthenticateWithUsersServiceToken.php`：+2 行注释，不改行为。这是「绊线」：这个类的 `handle()` 已被 overlay 子类整体重写，上游以后改了这两段，补丁会在这里失败，提醒人把子类对一遍。

加载器与契约的两点出入（都是放宽）：`ctx` 多给了 `fs`；`export default` 可以是 async。文件名不合约定的会打一行「未加载」，加载或执行抛异常记入失败。

## 二、新增的 `.env` / `jdy2.conf` 键

写进**网关** `.env`。前 5 个是计划第 2 节约定好的，请 H 写；其余都有默认值，不写也能跑。

| 网关 `.env` 键 | 默认 | 说明 |
|---|---|---|
| `GATEWAY_INTERNAL_TOKEN` | 空 | 网关 → ai / weboffice / survey 的 `X-Gateway-Internal-Token`。空则不带 |
| `INTERNAL_SERVICE_TOKEN` | 空 | 网关 → users / company / rules / forms / workflow / oss / datafactory / print 的 `X-Internal-Service-Token`。空则不带。**网关 `.env` 现在没有这个键** |
| `INTERNAL_TOKEN_ENFORCE` | false | 网关自己验口令的地方（`/internal/platform-menu-templates`）是否强制 |
| `CORS_ALLOWED_ORIGINS` | 空 | 逗号分隔。**空时仍是 `*`**，配了才收紧 |
| `AUTH_PUBLIC_SMS_FLOWS` | on | off 时公开注册、找回密码、这两个场景的发码一律 403 |
| `JDY2_GW_TRUSTED_PROXIES` | `127.0.0.1,::1` | 可信反代 |
| `JDY2_GW_PLATFORM_GUARD` | enforce | enforce / log / off。log 只记日志不拦，可用来先观察有没有正常调用方 |
| `JDY2_GW_USERS_API` | deny | `/users`、`/users/{id}`：deny 对所有人 404；platform 只放行平台企业超管 |
| `JDY2_GW_LEGACY_ROUTES` | deny | 遗留 / 演示接口：deny 一律 404；allow 保持原样 |
| `JDY2_GW_SUSPENDED_GUARD`、`JDY2_GW_SUSPENDED_ALLOW` | enforce；`auth/,companies/me/subscription,plan-center/,users/menu` | 控制面的企业暂停检查及放行前缀 |
| `JDY2_GW_WILDCARD_PREFIXES` | `org,weixin,admin-perm,member-menu-grants,ai-generator` | 这些通配透传入口拒绝 `internal` 段和二次编码路径 |
| `JDY2_GW_MUST_CHANGE_PASSWORD`、`..._ALLOW` | enforce；`auth/,users/menu,companies/me/subscription` | 强制改密及放行前缀 |
| `JDY2_GW_STRIP_PUBLIC_PLAN_ID` | true | 公开建企业丢弃 `plan_id` |
| `JDY2_GW_THROTTLE` | enforce | enforce / log / off |
| `JDY2_GW_THROTTLE_*`（11 个） | 见 `config/jdy2_guard.php` | 登录按 IP 120 次/分、按账号连续失败 10 次锁 10 分钟；发码按 IP 30 次/时、按号 5 次/时 10 次/天；注册、重置按 IP 20 次/时；建企业按人 5 家/天、按 IP 30 家/天 |
| `JDY2_GW_ME_CACHE_TTL`、`JDY2_GW_ME_NEGATIVE_TTL`、`JDY2_GW_ME_TIMEOUT` | 15、10、10 | 鉴权缓存秒数（= 吊销最迟多久生效）、无效 token 负缓存、网关 → users 超时 |
| `JDY2_GW_CREATE_ENTERPRISE_TIMEOUT` | 90 | 要大于 users 的 `COMPANY_SERVICE_PROVISION_TIMEOUT`（线上 60） |
| `JDY2_GW_AI_DEFAULT_TIMEOUT`、`JDY2_GW_AI_SLOW_TIMEOUT` | 60、300 | AI 透传超时 |
| `JDY2_GW_AI_SSE_MAX_PER_USER`、`JDY2_GW_AI_SSE_MAX_SECONDS` | 4、1560 | 每用户同时几条流（0 不限）；单条流最长秒数（默认与原来一致，等 G 的自动重连上线后再调小） |
| `BRIDGE_PLAN_LOCK_FAIL_CLOSED`、`BRIDGE_PLAN_LOCK_FAIL_GRACE_MINUTES` | true、30 | 身份桥查不到时对已知绑定企业的处理 |
| `JDY2_GW_PLAN_READ_FILTER` | true | 非平台企业读 `/plans` 过滤未上架 / 未确认 |
| `JDY2_GW_MENU_HIDDEN_ROUTE_KEYS` | 4 个占位页 | `/users/menu` 不下发的 routeKey |

`jdy2.conf` 侧沿用计划里的键名：`JDY2_GATEWAY_INTERNAL_TOKEN`、`JDY2_INTERNAL_SERVICE_TOKEN`、`JDY2_INTERNAL_TOKEN_ENFORCE`、`JDY2_CORS_ORIGINS`、`JDY2_PUBLIC_SMS_FLOWS`。本包没有新增 `jdy2.conf` 键。

## 三、希望 `apply-overlay.sh` 增加的自检（请 H）

1. 叠加后对网关执行 `composer dump-autoload` 和 `php artisan optimize:clear`（新增了 `app/Support/Jdy2/` 和两个 `config/*.php`）。
2. 文件里能 grep 到：`bootstrap/providers.php` 的 `jdy2-audit: A gateway guard`；`bootstrap/app.php` 的 `jdy2-audit: Z-053 trust proxies`。
3. `php artisan route:list --json`：存在 `api/v1/internal/jdy2/auth-cache/revoke`；`api/v1/users/{id}` 的中间件里是 `Jdy2AuthenticateWithUsersServiceToken`（说明别名已指向子类）。
4. 本机 curl 网关（8081）：
   - `POST /api/v1/tenant-tests/provision-fixed` → 404；
   - `GET /api/v1/internal/platform-menu-templates` 带 `X-Forwarded-For: 203.0.113.1` → 404，不带 → 200；
   - `GET /api/v1/plans` 带一个乱写的 Bearer → 401（原来是 500）。
5. 网关日志里出现 `jdy2_guard.middleware_order_broken` 就是守卫排到了鉴权前面，应当让部署失败。
6. `patch-upstream.mjs --check` 只适合已打过补丁的工作副本。在干净上游上跑会报 1 处失败（`table.vue`，一处补丁以另一处补丁的插入文本为锚点，是原有写法，与本包无关）。

## 四、上线后会改变的行为

**会直接拒绝的请求**

- `/users`、`/users/{id}`（不含 `/users/menu`）：对所有人 404。前端、各自研服务、技能包都没有经网关调它。
- `/platform/customers*`、`/platform/contracts*`、企业认证审核的 4 个接口：只有平台企业的超级管理员能用，其他人 403 `PLATFORM_ONLY`。问不到「是不是平台企业」时回 503。
- `POST /companies`：只有平台企业超管。`PUT/DELETE /companies/{id}`：本企业超管改自己的，或平台企业超管；平台企业自身不能注销。读接口不动。
- `role*`、`orders*`、`demo/*`、`orchestrate/*`、`metadata/*`、`forms/schemas*`、`flows/definitions`、`flows/instances`、`tenant-tests/*`、任何路径里的 `tenant/self-crud-probe`（含 `data-factory/tenant/self-crud-probe`）：404。
- `org`、`weixin`、`admin-perm`、`member-menu-grants`、`ai-generator` 下：带 `internal` 段 404；解码一次后仍带 `%`、或带 `..` 的路径 400。正常的中文路径段不受影响。
- `/internal/platform-menu-templates`：公网来源 404。本机直连仍放行，等 B 的 company-service 带上口令后再开 `INTERNAL_TOKEN_ENFORCE`。
- 企业被暂停后，控制面接口也回 403 `COMPANY_SUSPENDED`（原来只有租户业务接口拦）。
- `must_change_password=true` 的账号：除 `auth/*`、`users/menu`、`companies/me/subscription` 外 403 `MUST_CHANGE_PASSWORD`。线上现有 2 个这样的存量账号。
- 公开建企业不再接受 `plan_id`，一律默认试用套餐。

**限流（新增）**：超限回 429 `TOO_MANY_ATTEMPTS` 带 `Retry-After`。按账号的失败锁定意味着别人连续输错 10 次可以让某个账号 10 分钟内登不上，这是有意的取舍，阈值可调。同一用户第 5 条 AI 实时流回 429 `AI_STREAM_LIMIT`。

**鉴权**

- 过期 / 无效 token 现在回 401（原来是 500）；users-service 故障时回 503 `AUTH_SERVICE_UNAVAILABLE`，不再透传下游报错内容。前端应把 503 当「稍后重试」，不要登出。
- `/auth/me` 结果在网关共享缓存 15 秒。登出、改密、暂停 / 恢复企业、组织成员写操作会立即作废相关缓存；其它途径的吊销最迟 15 秒生效。原来 fpm 下实际没有缓存，所以这是新引入的延迟。
- `$request->ip()` 变成真实来源：问卷的 IP 限填、统计里的 IP、小程序码限流都会跟着变对。

**其它**

- 非平台企业读 `/plans` 只看到已上架且已确认的套餐，读单条未上架的回 404。
- 菜单不再下发 4 个「敬请期待」占位页。
- AI 透传的 300 秒超时只给登记过的写接口和 2 个读接口，其余 60 秒。原来路径里带 `/fields`、`/events`、`/chat` 等字样的 GET 也是 300 秒。
- 身份桥连续 30 分钟查不到时，之前确认过已绑定的企业进入只读（`lock_reason=BRIDGE_UNREACHABLE`）。「已绑定」的记忆从上线后第一次查到开始积累，所以桥现在处于 500 的状态不会让任何企业被锁。
- 配了 `CORS_ALLOWED_ORIGINS` 之后，名单外的网页来源调不了 API；小程序不受影响。

## 五、每个 Z 编号的处理结果

主责 19 条：

| 编号 | 结果 | 说明 |
|---|---|---|
| Z-010 | 已修 | `/users*` 默认整组 404 |
| Z-011 | 已修 | 平台企业超管 |
| Z-012 | 已修 | 写接口校验归属 |
| Z-013 | 已修（网关） | `06-account.sh`（H）和身份桥开通（B）要改走内部接口 |
| Z-014 | 已修 | 平台企业超管 |
| Z-033 | 已修（网关） | users 侧失败锁定归 B，nginx `limit_req` 归 H |
| Z-034 | 已修 | 管理改密这条路默认关闭；缓存改共享并可主动作废。`JDY2_GW_USERS_API=platform` 重新打开后，改密仍不吊销旧 token |
| Z-035 | 只做缓解 | 做了「代开账号强制改密」；加成员改邀请制待业务决策，未做 |
| Z-053 | 已修 | 依赖 nginx 传 `X-Forwarded-For`（现状已传） |
| Z-067 | 已修（网关） | 共享缓存、负缓存，`/auth/me` 不再打两次 users。users 侧合并调用归 B，池大小归 H |
| Z-075 | 只做缓解 | 补了暂停检查。订阅写守卫和菜单启用接口在 company-service 不可达时放行，这两处未改：改成拒绝会让 company 一抖动全站写失败，需要先定策略 |
| Z-076 | 已修（网关兜底） | 根因是 `APP_ENV=local`，归 H |
| Z-079 | 已修（网关） | `org/internal/*` 404。`User::$hidden` 归 B |
| Z-122 | 只做缓解 | AI 超时白名单、建企业超时。网关 fpm 终止时间和 nginx 超时归 H |
| Z-140 | 已修 | 公网 404；强制口令要等 B 带头后开开关 |
| Z-141 | 只做缓解 | 机制已就位，**不配 `CORS_ALLOWED_ORIGINS` 就仍是 `*`** |
| Z-143 | 已修 | 另把 `forms/schemas`、`flows/*` 演示接口一并关了 |
| Z-144 | 已修 | |
| Z-180 | 已修 | |

配合 12 条：

| 编号 | 结果 | 说明 |
|---|---|---|
| Z-001 | 已做 | `AUTH_PUBLIC_SMS_FLOWS=off` 开关 |
| Z-006、Z-090 | 已做 | 用全局出站中间件按目标地址统一带，没有逐个改 Bridge 控制器。客户端自带的同名头会被覆盖 |
| Z-016 | 已做 | 成员写操作、暂停企业后作废缓存；另提供内部接口（见下） |
| Z-023 | 已做 | |
| Z-036 | 已做 | 带口令的一方 |
| Z-047 | 已做 | 并发上限生效；最长时长默认没变 |
| Z-097 | 已做 | |
| Z-104 | 网关侧已做，前端准入未打通（见文末「第二轮」的更正；本行以下为最初的记录） | G 的交接单还没到，没有要补下发的 routeKey 清单。现在已下发的是：`ai-tools`、`survey`、`survey_list`、`survey_template`、`plan-center`、`hardsys`、`hardsys_view`、`basic-settings_hardsys-settings` |
| Z-114 | 已做，未端到端验证 | 入站 `Idempotency-Key`（8~128 位字母数字及 `_-:.`）透传给 forms-service 的写请求。临时环境里表单请求过不了参数校验，没能看到头到达下游 |
| Z-121 | 已做 | 网关 90 秒 |
| Z-128 | 已做 | |

## 验收记录

- 干净的 `upstream/` 副本叠加当前 `overlay/`（含 B、C、D、I 已写的分文件）后：`patch-upstream.mjs` 第一遍新打 231 处、第二遍已打过 232 处，两遍退出码都是 0，不需要 `JDY2_PATCH_TOLERATE`。
- `node --check` 主脚本和 `patches.d/*.mjs` 全过；overlay 的 PHP 加第一遍打过补丁的 PHP 共 154 个文件 `php -l` 全过。
- 临时目录用一次性 `.env` 跑 `php artisan route:list --json` 成功，207 条路由。
- 功能验收：在 CLI 里起网关 HTTP Kernel，下游指向一个只在临时目录里的假服务，90 项断言全过。覆盖：204 条 api 路由上守卫都排在鉴权之后且别名已指向子类；鉴权缓存与吊销；上面第四节列的每一类拒绝和放行；`log` 模式；出站口令；限流；套餐与菜单过滤；SSE 槽位；超时白名单。
- 没验的：真实浏览器走查；SSE 在真实长连接下的收尾；`Idempotency-Key` 到达下游；CORS 白名单的实际响应头。

## 需要其它包配合的事

- **H**：写网关 `.env` 的 5 个键；`06-account.sh` 不能再靠公开入口传 `plan_id`；将来 nginx 前面加 CDN 时要配 `set_real_ip_from`，并把 CDN 地址加进 `JDY2_GW_TRUSTED_PROXIES`。
- **B**：company-service 拉菜单模板时带 `X-Internal-Service-Token`。冻结账号、踢会话之后可以调 `POST /api/v1/internal/jdy2/auth-cache/revoke`（头 `X-Internal-Service-Token`，体 `{"user_id":…}` 或 `{"company_id":…}`）让网关缓存立即作废；不调就等 15 秒。
- **G**：前端要认这几个新返回：403 `MUST_CHANGE_PASSWORD`、403 `PUBLIC_SMS_FLOW_CLOSED`、429 `TOO_MANY_ATTEMPTS`、429 `AI_STREAM_LIMIT`、503 `AUTH_SERVICE_UNAVAILABLE`。给出 Z-104 的 routeKey 清单后由 A 补下发。
- **E**：`ai-generator/**/internal/**` 从网关进不去了，这类接口只能服务间直连。
- **C**：`forms/schemas*`、`flows/definitions`、`flows/instances` 在守卫层已 404，控制器不用再处理。

## 追加（2026-12-06，主管追加任务）：`POST /api/v1/auth/logout-all` 网关转发

- 背景：B 包在 users-service 新增了 `POST /auth/logout-all`（吊销本人全部 token），网关没有对应路由。
- 改动（2 个文件，均为本包已有的 overlay 新文件，没有新增锚点）：
  - `Jdy2GatewayGuardServiceProvider.php`：注册 `POST /api/v1/auth/logout-all`，中间件 `api` + `users.service.token.auth:optional_company`，与上游 `/auth/logout` 那一组相同（还没选企业的会话也能用）。
  - `Jdy2AuthCacheController.php`：新增 `logoutAll()`，只带 `Authorization` 转发到 users-service 同名接口，状态码和响应体原样回传；下游返回 2xx 后调用 `AuthMeCache::revokeUser()` 把该用户在网关的鉴权缓存整体作废，并清掉当前 token 的条目。users-service 连不上时回 503 `AUTH_SERVICE_UNAVAILABLE`。
- 路径在 `auth/` 下，所以强制改密、企业暂停两道守卫都放行它；它不在限流名单里。
- 验收：两个文件在服务器 `/tmp/jdy2-fix-A/` 下 `php -l` 通过，目录已删除。**只做了语法检查**，没有重跑 `route:list` 和功能断言，也没有对着真实的 users-service 调过。
- 建议 H 的自检加一条：网关 `route:list` 里存在 `api/v1/auth/logout-all`。

## 追加（2026-12-06，主管追加任务）：配合 E 包的两处

依据 `audit/fix-handoff/E.md` 第六节。改 5 个文件，都在本包白名单内，**没有新增或改动锚点**（所以没有重跑两遍幂等应用）。

1. **weboffice 管理员标记**
   - `WebOfficeBridgeController::headers()`：当前登录人是企业管理员或超级管理员时带 `X-User-Is-Admin: 1`，否则不带。这个方法的头是白名单式重建的，客户端自己传的同名头本来就带不到下游，伪造不了。
   - 判定在 `GatewayIdentity::isCompanyAdmin()`：读鉴权中间件已拿到的 `/auth/me` 快照里的 `identity`，等于「企业超级管理员」或「管理员」算管理员，不额外请求下游。最多滞后一个鉴权缓存 TTL（15 秒）；组织成员写操作会让本企业缓存立即作废。
   - 两个标签是 users-service `AuthConstants` 里的文案，做成了配置 `JDY2_GW_ADMIN_IDENTITY_LABELS`（默认 `企业超级管理员,管理员`）。上游改文案时要跟着改，否则管理员会退化成「只有创建者能删文档」，不会放大权限。
2. **docgen 入站口令**
   - `config/jdy2_guard.php` 新增 `docgen_gateway_token`：读网关 `.env` 的 `DOCGEN_GATEWAY_TOKEN`，为空回退 `DOCGEN_INTERNAL_TOKEN`。放在配置文件里，`config:cache` 之后也取得到。
   - `DocgenBridgeController::proxy()` 改从这里取 `X-Docgen-Gateway-Token` 的值；配置文件没叠上时再退回原来的 `atomic.docgen_internal_token`。`DocgenBridgeServiceProvider.php` 只改了注释。
   - 网关 `.env` 新键：`DOCGEN_GATEWAY_TOKEN`（请 H 从 `JDY2_DOCGEN_GATEWAY_TOKEN` 写入）。不写也照常工作。
- 验收：5 个文件在服务器 `/tmp/jdy2-fix-A/` 下 `php -l` 通过；单独加载配置文件确认了回退（只配旧键取旧值，两个都配取新值）。目录已删除。**没有做功能验证**：没有重跑 `route:list` 和 90 项断言，也没有对着真实的 weboffice / docgen 调过。
- 留意：`DocgenBridgeServiceProvider`、`AiBridgeServiceProvider` 等原有 Provider 仍在 `register()` 里用 `env()`，`config:cache` 之后这些项（如 `atomic.docgen_url`）会取不到。这是原有写法，本次没动；线上目前没有开配置缓存。

## 追加（2026-12-06，主管追加任务）：Z-104 补下发 routeKey

依据 `audit/fix-handoff/G.md` 第 7 节。改 3 个文件，都在本包白名单内，**没有新增或改动锚点**。

| routeKey | 下发条件 | 在哪里加的 |
|---|---|---|
| `ai-insight`、`weboffice` | 所有已进入企业的成员 | `Jdy2GatewayResponseFilter` |
| `ai-system`、`ai-studio` | ai-service `acl/me` 返回 `can.read=true` 的人；ai-service 问不到时退回「菜单里有 `basic-settings_cube-system` 的人」 | `Jdy2GatewayResponseFilter` |
| `hardsys-studio`、`hardsys_preview` | hardsys 的 `can_manage`，与 `basic-settings_hardsys-settings` 相同 | `InjectHardsysMenu` |

- **与 G 建议不同的一处**：`ai-system`、`ai-studio` G 建议按「能进 CUBE 系统设置的人」。AI 建系统有自己的一套授权（ai-service 的 ACL），可以单独授给没有表单设计权限的人；按 G 的口径加准入会把这些人挡成 403，所以改成先问 ai-service，问不到才用 G 的口径兜底。结果按人缓存 60 秒，即 AI 授权变更后前端准入最多滞后 60 秒加一次菜单重拉。
- 每次 `/users/menu` 因此多一次对 ai-service 的请求（3 秒超时，60 秒缓存）。
- 这 6 个页面前端都是 `hideInMenu`，多下发的条目不会出现在侧栏。条目加在菜单顶层。没有核对小程序端怎么处理 `/users/menu` 里不认识的 routeKey。
- `hardsys`、`hardsys_view`：按 G 的意见不动，仍然只在「有已部署且可见的系统」时下发，G 不要给这两个加准入。没有改成「对有管理权的人始终下发」，那样没有系统时侧栏会多出一个空的「写死系统」菜单。
- `user-center_admin-backend`：不下发。它是 Z-180 里被网关隐藏的 4 个占位页之一，G 给它加准入的话所有人都是 403，对一个只有「敬请期待」的页面来说可以接受。
- `user-center_wechat-service`：不下发。上游已有 `requiresWechatService` 的判断，建议 G 不再加 `requiresServerMenu`。
- 新增网关 `.env` 键（都有默认值）：`JDY2_GW_MENU_GRANT`（默认 true，false 则不补）、`JDY2_GW_MENU_GRANT_ALL`（默认 `ai-insight,weboffice`）、`JDY2_GW_MENU_GRANT_AI`（默认 `ai-system,ai-studio`）。
- **上线顺序**：网关先上，G 再给这 6 个页面加 `requiresServerMenu`。反过来会全员 403。

验收（服务器 `/tmp/jdy2-fix-A/`，已删除）：

- 干净上游叠加当前 overlay（`patches.d` 下 10、20、30、40、70、80 六个文件都在）：两遍退出码都是 0。第一遍「新打 268、已打过 1」，第二遍「已打过 267」，两遍合计差 2 处。上一轮（只有 10、20、80）两遍是对得上的，所以差异来自 30 / 40 / 70 里的某个文件，不是本包；没有再往下查是哪一处。
- 164 个 PHP 文件 `php -l` 全过；`route:list --json` 成功，api 路由比上次多 1 条（对应 `auth/logout-all`，没有单独按名字核对）。
- 原有的网关断言加 5 项菜单补下发断言，共 95 项全过。这一轮也覆盖了前两次追加（`logout-all`、weboffice 管理员头、docgen 口令）改过的文件能正常加载，但这三处本身没有专门的断言。
- `InjectHardsysMenu` 的改动只过了 `php -l`，没有功能断言（需要 hardsys 控制面）。

## 追加（2026-12-06，主管追加任务）：网关 overlay 去掉运行期 `env()`，可以开 `config:cache`

**改动**（都在本包白名单内，没有新增或改动锚点）：

- 新增 `overlay/newcube/backend/config/jdy2_bridge.php`：7 个 Bridge Provider 原来在 `register()` 里 `env()` 读的 21 项全部搬到这里。`.env` 键名、缺省值、规整方式（trim、去尾斜杠、布尔解析、小程序模板的过滤）逐项不变。
- 新增 `app/Support/Jdy2/BridgeConfig.php`：把上面的值并进 `config('atomic.*')`。所有读 `config('atomic.xxx')` 的控制器、中间件都没动。
- 改 7 个 Provider 的 `register()`：`AiBridge`、`WebOfficeBridge`、`SurveyBridge`、`HardsysBridge`、`DocgenBridge`、`PlanCenterBridge`、`MpBridge`，不再出现 `env()`。
- 可信反代：`bootstrap/app.php` 的锚点补丁在启动阶段只能用 `env()`，开了配置缓存后只会得到缺省的本机地址。所以 `config/jdy2_guard.php` 新增 `trusted_proxies`（读同一个键 `JDY2_GW_TRUSTED_PROXIES`），`Jdy2GatewayGuardServiceProvider::boot()` 按它再设一遍，以它为准。锚点本身没改。
- 没有新增 `.env` 键。

**验收**（服务器 `/tmp/jdy2-fix-A/`，一次性 `.env` 里给每一项都写了非缺省值，已删除）：

- 两遍幂等应用退出码都是 0（新打 268 + 已打过 1；第二遍已打过 269，这次两遍对得上）。166 个 PHP 文件 `php -l` 全过。
- 95 项网关断言：`config:cache` 之前全过，之后全过。
- 配置读回：`config:cache` 前后各读一遍 `atomic.*` 的 21 项、`jdy2_guard` 的 6 项、`cors.allowed_origins`，再加一条「把 10.9.9.9 加进可信反代后确实生效」的请求。本包范围内前后完全一致，且都等于 `.env` 里写的值。

**给 H 的结论：A 包范围内可以去掉「不要开 config:cache」的限制，但整体还差一处，建议这一处修掉之前先保留。**

- 还差的一处在 C 包：`Jdy2FormsGuardServiceProvider.php` 第 36 行仍在 `register()` 里 `env('JDY2_FORMS_SCOPE_GUARD', 'on')`。实测 `.env` 写 `off` 时，缓存前读到关、缓存后读到开。方向是安全的（守卫只会保持打开），后果是这个开关在开了配置缓存后关不掉，出问题时没法靠它回退。D 包的 `config/jdy2_dataplane.php` 已经是配置文件写法，没有这个问题。
- 上游网关自己的 `app/`、`routes/`、`bootstrap/` 里没有运行期 `env()`。
- 开了 `config:cache` 之后，改网关 `.env` 必须重新执行 `php artisan config:cache`（或 `optimize:clear`）才生效。`apply-overlay.sh` 往网关 `.env` 写完键之后要补这一步，否则写进去的口令和开关不起作用。
- 只验了网关。users / company / rules / forms 等服务的 overlay 有没有同样的问题不在本包范围，没查；B 的交接单里提到它已把身份桥两个控制器的 `env()` 改成了 `config()`。

## 第二轮（2026-12-06，依据 `audit/review/R1.md` ~ `R4.md`）

改动 10 个文件，都在本包白名单内，**没有新增或改动锚点**：

- 新增 `app/Http/Middleware/Jdy2RequestHygiene.php`（挂在 api 组最前面，不依赖登录态）。
- 修改 `Jdy2PlatformRouteGuard.php`、`Jdy2GatewayResponseFilter.php`、`Jdy2PublicAuthFlowGuard.php`、`Jdy2AuthenticateWithUsersServiceToken.php`、`InjectPlanCenterMenu.php`、`Support/Jdy2/AuthMeCache.php`、`Providers/Jdy2GatewayGuardServiceProvider.php`、`config/jdy2_guard.php`、`overlay/patch-upstream.mjs`。
- 新增网关 `.env` 键（都有默认值）：`JDY2_GW_METHOD_OVERRIDE_GUARD`、`JDY2_GW_PATH_HYGIENE`（enforce / log / off，默认 enforce）、`PLAN_CENTER_MENU_FOR_PLATFORM`（默认 true）。

### 逐条处理结果

| 复核编号 | 结果 | 说明 |
|---|---|---|
| R1-01（阻断） | 已修 | `companies/` 下任何写请求都进归属检查；id 段不是规范的十进制正整数（含 `3.0`、`3%20`、`%203`、`%2B3`、`3e0`、`3%09`、`03`、`0x3`、多段）一律 404。顺带把 `company-cert/applications/` 下的规则也改成前缀匹配。company-service 这两条路由自己仍不验调用者，认为归 B 包 |
| R1-02 | 已修（网关通用规则） | 新中间件：带 `X-HTTP-Method-Override` 头，或查询串 / 表单体 / JSON 体里有 `_method` 的 api 请求一律 400 `METHOD_OVERRIDE_NOT_ALLOWED`。打印守卫自身「哪些 POST 算写」的判断认为归 D 包 |
| R1-03 | 已修（网关通用规则） | 同一中间件：所有 api 路径解码后含 `?`、`#`、控制字符的一律 400，不只是通配入口。datafactory 服务侧「带了网关口令就放行调试接口」认为归 D 包 |
| R1-04、R1-05 | 认为归 D 包 | 数据工厂成员读豁免、打印读守卫默认值 |
| R1-06、R1-07 | 不改代码 | 上线条件，归 H 和主管。网关这边的开关语义没有变 |
| R1-08 | 已修 | 鉴权缓存的时间戳改取「向 users 发请求之前」 |
| R1-09 | 认为归 B 包 | users-service 复查出错应回 503；网关已有 503 分支且不缓存，不用改 |
| R1-10 | 已修 | `users/menu` 只豁免 GET / HEAD；`users/` 下其它任何层级都算这组接口 |
| R1-11、R1-12 | 认为归 D 包 | |
| R1-13 | 已修（部分） | 只有账号、密码都给了（`login` 还要带企业号）的请求才计入按账号的失败次数，缺字段的请求不再计数。真的拿错密码去试仍然能锁别人 10 分钟，这是按账号锁定固有的 |
| R3-02 | 已修 | 守卫只放行 `GET org/internal/platform-users/{正整数}/profile` 这一个确切形态，响应裁到只剩 `display_name`；其它 `org/internal/*` 仍 404。**和主管的要求有出入**：这条调用是浏览器里的前端发的（`form-print/service/org.ts`），不是服务端到服务端，所以没法做成「只对内部开放」，改成了「放行但不给多余字段」 |
| R3-08 | 已由前端解决，网关改回缺省不下发（见文末「收尾」；本行以下为第二轮当时的记录） | 平台企业成员也下发 `plan-center`，入口不再 403。副作用：平台企业成员的侧栏会多出「套餐中心」一项。更干净的修法是前端在没有这个菜单时隐藏入口（`home/modules/plan-mini.vue` 归 I 包、`quota-badge.vue` 归 G 包），前端改完后把 `PLAN_CENTER_MENU_FOR_PLATFORM` 设回 false |
| R3-03 | 认为归 D 包 | `Jdy2OssGuard`。`GatewayIdentity::isPlatformCompany` / `isSuperAdmin` 可以直接用 |
| R3-10 | 网关侧无需改 | 缺的是 users 侧缓存失效，归 B 包 |
| R3-11 | 认为归 C / E / F 包 | 口令校验失败回 401 会让前端登出，应改 403 或 503。网关原样透传状态码，没有在网关改写 |
| R3-12 | 认为归 C 包 | `Jdy2FormsGuardSupport` |
| R3-15 | 不修 | 两层按账号统计是有意保留：网关那层不依赖 users-service 存活。窗口不一致只影响提示的剩余时间 |
| R3-16 | 不修，更正之前的说法 | 技能包 `jdy.py` 的 `roles` / `role-add` / `role-remove` 确实调 `/role`，我第一轮写「技能包不调」是错的。`/role` 仍然关着：那是一张不分企业、任何登录用户都能增删改的遗留表。这三个子命令应从技能包删掉，`skills/` 不在任何包的白名单里，请主管定 |
| R3-20 | 不修 | `/users/menu` 多一次 ai-service 调用，有 60 秒缓存，量不大 |
| R4 S-14 | 已修 | `patch-upstream.mjs --check` 在内存里串联补丁结果，干净上游上也能用了 |
| R2-06、R2-07 | 不改代码 | 上线签收项。网关侧已带口令、已切到 `DOCGEN_GATEWAY_TOKEN` |

### 更正：Z-104 补下发的 6 个 routeKey 目前做不了前端准入

排查 R3-08 时发现：前端的菜单准入（`store/modules/route/index.ts` 的 `hasAuthoritativeMenuRoute`）用的是**清洗之后**的菜单，清洗会丢掉所有 `hideInMenu` 的路由。我上一轮下发的 `ai-system`、`ai-studio`、`ai-insight`、`weboffice`、`hardsys-studio`、`hardsys_preview` 全是 `hideInMenu` 页面，网关下发了，前端授权集合里也没有它们。

- 现状没有坏：G 还没有给这 6 个页面加 `requiresServerMenu`。
- 但**在前端改之前不能加**，加了就是全员 403。上一轮我写的「网关先上，G 再加准入」不成立。
- 需要 G 改：准入判断改用 `/users/menu` 的原始返回，或者这些页面用 `activeMenu` 指向一个会显示的菜单 key。认为归 G 包。
- Z-104 的状态应从「已做」改回「网关侧已做，前端准入未打通」。

### 验收（服务器 `/tmp/jdy2-fix-A/`，已删除）

- 干净上游上 `--check`：退出码 0，报「新打 269、已打过 1」，且文件没有被写入。
- 两遍幂等应用：新打 269 + 已打过 1；第二遍已打过 270。退出码都是 0。171 个 PHP 文件 `php -l` 全过；`route:list` 成功。
- 网关断言从 95 项扩到 175 项，`config:cache` 前后各跑一遍都全过。新增的 80 项里包含复核员给的复现方式：
  - R1-01：10 种 id 写法 × 4 种方法，全部没有到达下游。
  - R1-02：头 POST + 体 `_method=DELETE`、查询串 `_method=PUT`、只带覆盖头、只有 JSON 体 `_method`，全部 400。
  - R1-03：`data-factory/tenant/self-crud-probe%3F`、`data-sources/test%3F`、`weixin/member-bind/confirm%3F`、`weixin/callback%3F`、`org/internal%3F` 等 9 条路径 × GET / POST，全部 400。
  - R3-02：放行的那一条返回里只有 `display_name`；POST、多一段、少一段、其它 `internal` 路径仍 404。
- 没验的：R1-08 的时序（只改了取时间的位置，没有构造在途吊销）；R3-08 在真实浏览器里的侧栏效果；`Jdy2RequestHygiene` 对上传（multipart）请求的影响只按代码判断，没有发真实上传。

## 收尾（2026-12-06）

- 背景：G、I 已在前端对平台企业隐藏套餐入口，G 去掉了 `plan-center` 页面的 `requiresServerMenu`（已在 `overlay/vueweb/src/views/plan-center/routes.ts` 里确认）。
- 改动 2 个文件：`config/jdy2_guard.php` 把 `PLAN_CENTER_MENU_FOR_PLATFORM` 的缺省值改回 false；`InjectPlanCenterMenu.php` 读配置的兜底值同步改成 false，注释改写。没有动锚点。
- 效果：平台企业成员的侧栏不再多出「套餐中心」，回到第一轮之前的样子；普通企业成员照常下发。设成 true 仍可强制给平台企业下发。
- 第二轮「新增网关 `.env` 键」里这个键的默认值相应更正为 false。
- 验收（服务器 `/tmp/jdy2-fix-A/`，已删除）：171 个 PHP 文件 `php -l` 全过；网关断言 177 项全过（在 175 项基础上加了「缺省配置下平台企业不下发」「普通企业照常下发」两项）；后端补丁两遍幂等，退出码都是 0（这次只带了后端，98 处）。这一轮没有重跑 `config:cache` 之后的那一遍，也没有带前端补丁。
