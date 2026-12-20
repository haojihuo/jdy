# B 包交接单 · 身份服务与消息中心（users / company / rules + crontab）

2026-12-06。没有执行任何 git 写操作，没有动 `/opt/jdy2`、`/etc`，没有重启服务，没有写库。服务器临时目录 `/tmp/jdy2-fix-B/` 已删除。

先说三件需要主管知道的事：

1. **修复时新发现一个可接管任意账号的入口**（不在总表里，已一并修掉，见第 6 节）：企业管理员改成员手机号，改的是平台账号的登录手机号。
2. **`server/14-crontab.sh` 里原有的 `patch_one` 计数对不上服务器和本地的 crontab 上游**（都是 d1c0c7d）。这不是本包引入的，但它决定了 14 脚本现在根本跑不通，见第 7 节。
3. **company-service 打开 `INTERNAL_TOKEN_ENFORCE` 之前**，直接调它的自研服务（hardsys、survey、bridge、docgen、ai）都要先带上 `X-Internal-Service-Token`，见第 4 节。

## 1. 改了哪些文件

全部在白名单内。新增 33 个，修改 4 个。

### users-service overlay（`overlay/newcube/services/users-service/`）

| 文件 | 新增 / 修改 | 作用 |
|---|---|---|
| `config/jdy2.php` | 新增 | 本服务全部加固开关，统一 `config('jdy2.*')` 读 |
| `app/Providers/Jdy2IdentityServiceProvider.php` | 新增 | 挂全局中间件、Sanctum 复查、出站带口令、生产环境忽略固定码、两条新路由、清理命令 |
| `app/Http/Middleware/Jdy2InternalServiceToken.php` | 新增 | 服务间口令检查（Z-036） |
| `app/Http/Middleware/Jdy2IdentityGuard.php` | 新增 | 一律按 JSON 接口（Z-128）；账号维度登录锁定（Z-033）；冻结后删 token 并通知网关（Z-016）；清 `/auth/me` 短缓存；管理员改手机号限制（新发现） |
| `app/Http/Controllers/Jdy2IdentityController.php` | 新增 | `POST /internal/jdy2/membership-removed`、`POST /auth/logout-all` |
| `app/Models/Jdy2PersonalAccessToken.php` | 新增 | `last_used_at` 降频写（Z-191） |
| `app/Support/Jdy2/TokenPolicy.php` | 新增 | 每次鉴权复查账号状态、成员状态、空闲超时、建企前会话有效期（Z-016、Z-077） |
| `app/Support/Jdy2/MeContextCache.php` | 新增 | `/auth/me` 取企业摘要、成员档案的 30 秒缓存（Z-067） |
| `app/Support/Jdy2/GatewayAuthCache.php` | 新增 | 吊销 token 后调网关 `auth-cache/revoke`（配合 A 包） |
| `app/Support/Jdy2/DelegateBindGuard.php` | 新增 | 代绑微信的目标限制（Z-031） |
| `app/Support/Jdy2/ProvisionPassword.php` | 新增 | 默认开户密码没配置就拒绝代开（Z-070） |
| `app/Support/Jdy2/ProvisionCall.php` | 新增 | 建企业开通超时按「开通中」返回（Z-121） |
| `app/Console/Commands/Jdy2PruneTokens.php` | 新增 | `php artisan jdy2:prune-tokens [--dry-run]`（Z-191） |
| `app/Http/Controllers/BridgeTokenController.php` | 修改 | `env()` 改 `config()`；签发前查账号冻结和企业暂停（Z-078） |
| `app/Http/Controllers/BridgeProvisionController.php` | 修改 | `env()` 改 `config()`；`plan_id` 白名单（Z-078） |

### company-service overlay（`overlay/newcube/services/company-service/`）

| 文件 | 新增 / 修改 | 作用 |
|---|---|---|
| `config/jdy2.php` | 新增 | 本服务加固开关 |
| `app/Providers/Jdy2IdentityServiceProvider.php` | 新增 | 挂全局中间件、出站带口令（users / rules / 网关）、开通锁下限、重试命令 |
| `app/Http/Middleware/Jdy2InternalServiceToken.php` | 新增 | 服务间口令检查（Z-036、Z-142） |
| `app/Http/Middleware/Jdy2OrgGuard.php` | 新增 | 企业内提权（Z-015）、公众号代绑（Z-032）、admin-perm 写接口调用者检查（Z-142）、移除成员后通知 users（Z-016）、套餐缓存预热（Z-118） |
| `app/Support/Jdy2/TenantSchemaMarker.php` | 新增 | 租户库「已迁移」标记（Z-126） |
| `app/Support/Jdy2/PlanCache.php` | 新增 | 套餐详情 60 秒缓存（Z-118） |
| `app/Console/Commands/Jdy2RetryProvision.php` | 新增 | `php artisan jdy2:retry-provision [--dry-run]`（Z-121） |
| `app/Http/Controllers/BridgeCompanyController.php` | 修改 | `env()` 改 `config()`（Z-078） |

### rules-service overlay（`overlay/newcube/services/rules-service/`，整个目录是新的）

`config/jdy2.php`、`app/Providers/Jdy2IdentityServiceProvider.php`、`app/Http/Middleware/Jdy2InternalServiceToken.php`（Z-036）。

### 锚点补丁 `overlay/patches.d/20-identity.mjs`（新增，14 处）

| 上游文件 | 处数 | 对应 |
|---|---|---|
| `{users,company,rules}-service/bootstrap/providers.php` | 各 1 | 注册 `Jdy2IdentityServiceProvider` |
| `users-service/app/Domain/Auth/AuthService.php` | 2 | Z-067 |
| `users-service/app/Domain/Auth/WechatMemberBindService.php` | 1 | Z-031 |
| `users-service/config/auth.php` | 1 | Z-070 |
| `users-service/app/Domain/Users/UserPlatformProvisionService.php` | 1（替换 2 个出现） | Z-070 |
| `users-service/app/Models/User.php` | 1 | Z-079 |
| `users-service/app/Domain/Auth/CreateEnterpriseService.php` | 1 | Z-121 |
| `company-service/app/Services/Tenant/TenantMysqlMigrationService.php` | 2 | Z-126 |
| `company-service/app/Domain/Plans/RulesPlanClient.php` | 2 | Z-118 |

没有整文件覆盖上游。

### crontab

| 文件 | 新增 / 修改 | 作用 |
|---|---|---|
| `server/crontab-patches/apply-patches.php` | 新增 | 给 crontab 上游打 15 处锚点补丁、复制新文件、删 `static/js/oss.js`。可单独对一份副本执行，带 `--check` |
| `server/crontab-patches/files/configs/jdy2_guard.php` | 新增 | 全部检查逻辑（鉴权、cid 归属、token 落盘、上传、回调地址、时间字段、防重、建表降频） |
| `server/14-crontab.sh` | 修改 | 调 `apply-patches.php`；生成 `configs/jdy2_guard_config.php`；建 3 个运行时目录；`crontab-sync.sh` 改为逐行丢弃并包 `flock -n`；nginx 对 `oss.js` 回 404；健康检查文案 |

## 2. 新增或改名的 `.env` / `jdy2.conf` 键

只列键名。没有改名的键。「谁写」一列是给 H 的建议。

### users-service `.env`

| 键 | 默认 | 说明 | 建议来源 |
|---|---|---|---|
| `INTERNAL_TOKEN_ENFORCE` | false | 服务间口令强制开关 | `JDY2_INTERNAL_TOKEN_ENFORCE` |
| `GATEWAY_INTERNAL_URL` | 空 | 网关本机地址，用来调 `auth-cache/revoke`。空则不通知 | `http://127.0.0.1:$GW_PORT` |
| `TOKEN_IDLE_MINUTES` | 0（不启用） | 空闲超时 | `JDY2_TOKEN_IDLE_MINUTES` |
| `SANCTUM_EXPIRATION_MINUTES` | 上游已有 | token 有效期，本包没有新造键 | `JDY2_TOKEN_TTL_MINUTES` |
| `PRELOGIN_TOKEN_TTL_MINUTES` | 30 | 建企前会话有效期 | 可不写 |
| `TOKEN_TOUCH_SECONDS` | 300 | `last_used_at` 降频间隔 | 可不写 |
| `ME_CONTEXT_CACHE_SECONDS` | 30 | `/auth/me` 短缓存 | 可不写 |
| `AUTH_LOGIN_MAX_FAILURES` / `AUTH_LOGIN_LOCK_MINUTES` | 10 / 15 | 账号维度登录锁定 | 可不写 |
| `AUTH_MEMBER_RECHECK` | true | 回退开关：每次鉴权复查成员状态 | 可不写 |
| `MEMBER_MOBILE_GUARD` | true | 回退开关：管理员改手机号限制 | 可不写 |
| `BRIDGE_ALLOWED_PLAN_IDS` | 空 | 身份桥代建企业允许的套餐 id，逗号分隔 | **必须写**，见下 |
| `DEFAULT_PROVISION_PASSWORD` | 上游已有 | 现在为空、过短、纯重复数字或以 `123456` 开头都会拒绝代开 | `JDY2_PROVISION_PASSWORD` |

`BRIDGE_ALLOWED_PLAN_IDS`：bridge-service 的 `BRIDGE_PROVISION_PLAN_ID` 如果有值，必须把同一个值写进这里，否则身份桥的「一键创建企业」会回 422 `PLAN_NOT_ALLOWED`。

### company-service `.env`

| 键 | 默认 | 说明 |
|---|---|---|
| `INTERNAL_TOKEN_ENFORCE` | false | 同上 |
| `ORG_GUARD_ENABLED` | true | 回退开关：提权 / 代绑 / admin-perm 的调用者检查 |
| `TENANT_SCHEMA_MARKER_SECONDS` | 3600 | 租户库已迁移标记的有效期，0 = 回到每请求迁移 |
| `PLAN_CACHE_SECONDS` | 60 | 套餐缓存 |
| `PROVISION_LOCK_MIN_SECONDS` | 300 | 开通锁下限。`TENANT_DB_LOCK_TTL` 小于它时按它算，不用改现有的值 |

### rules-service `.env`

`INTERNAL_SERVICE_TOKEN`（**现在没有这个键，需要 `apply-overlay.sh` 写**）、`INTERNAL_TOKEN_ENFORCE`。

### `jdy2.conf`（14-crontab.sh 读，都有默认值，可不写）

| 键 | 默认 | 说明 |
|---|---|---|
| `JDY2_PLATFORM_COMPANY_ID` | 1 | 平台企业 id。只有它的成员能操作平台端消息、能带别的企业的 `cid` |
| `JDY2_CRONTAB_GUARD_MODE` | enforce | `log` = 只记日志不拒绝，回退用 |
| `JDY2_CRONTAB_FACTORY_URL_PREFIXES` | `http://127.0.0.1:$GW_PORT/api/v1/data-factory/` | 数据工厂定时任务允许回调的地址前缀，逗号分隔，必须以 `/` 结尾 |

### 需要 H 安装的定时任务

| 命令 | 建议频率 | 运行用户 |
|---|---|---|
| `php artisan jdy2:prune-tokens`（users-service） | 每天一次 | fpm 运行用户 |
| `php artisan jdy2:retry-provision`（company-service） | 每 5 分钟 | fpm 运行用户 |

### 需要 H 同步的目录

`server/crontab-patches/` 必须和 `14-crontab.sh` 一起同步到服务器的脚本目录（14 脚本按自己所在目录找它，找不到会 `die`）。

## 3. 希望 `apply-overlay.sh` 增加的自检

1. `route:list` 里存在：users 的 `api/v1/internal/jdy2/membership-removed`、`api/v1/auth/logout-all`。
2. `php artisan list` 里存在：users 的 `jdy2:prune-tokens`，company 的 `jdy2:retry-provision`。
3. rules-service `.env` 有 `INTERNAL_SERVICE_TOKEN` 且与 users / company 的值相同。
4. 带一个无效 Bearer 直接请求 users 的 `GET /api/v1/auth/me`，应回 **401**（原来是 500）。
5. `INTERNAL_TOKEN_ENFORCE=true` 时：不带口令请求 company 的 `GET /api/v1/internal/company-menu-enable` 回 403，带口令不是 403；rules 的 `GET /api/v1/plans` 同理。开关关着时这一项跳过。
6. users-service 的 `DEFAULT_PROVISION_PASSWORD` 非空且长度 ≥ 8，否则告警「代开账号会被拒绝」。
7. `BRIDGE_PROVISION_PLAN_ID`（bridge-service）有值时，检查它在 users 的 `BRIDGE_ALLOWED_PLAN_IDS` 里。
8. 叠加之后跑一次 `php artisan tenant:migrate --all`（company-service）。原因：以后线上请求在标记有效期内不再迁移，部署时主动迁一遍最稳。命令行不看标记，永远真跑。

14-crontab.sh 自己已有的自检：`oss.js` 还在就 `die`；补丁锚点对不上就 `die`；健康行打印「伪 token 应 401」。

## 4. 上线后会改变的行为

### 登录态

- 成员被冻结、被移出企业，或账号被平台冻结后，旧 token **立即**失效（每次鉴权都查库）。被移除的成员不能再登录这家企业。
- 配了 `GATEWAY_INTERNAL_URL` 时，网关缓存同步作废；没配就最迟 15 秒（A 包的缓存时长）。
- 建企前会话（登录后还没选企业的 token）30 分钟失效，原来是 30 天。
- 无效或过期 token 回 401 而不是 500，前端会走统一的登出逻辑。
- 同一个手机号 15 分钟内连续输错 10 次密码，锁到窗口结束，返回 429。副作用：别人可以故意输错把某个账号锁 15 分钟。
- 新增 `POST /api/v1/auth/logout-all`。**网关还没有这条路由**，需要 A 包加转发后前端才用得上。

### 企业内权限

- 只有超级管理员能调整成员角色；不能改自己的；创建人不能被降级。
- 不是超管的管理员只能新增、导入「员工」，不能冻结或移除超管（后一条是我按同一思路补的，计划里没有逐字列出）。
- 公众号代绑：被代绑者级别必须低于操作者。
- 开放平台代绑：只能给「本企业代开且本人从未登录过」的账号代绑。
- 管理员改成员手机号：同上一条的限制（新发现，见第 6 节）。

### 身份桥（需要 F 包知道）

- 组织同步的操作者必须是该企业的超级管理员，否则同步里涉及角色变更、新增管理员的请求会被 403。
- 同步如果要改一个「已经登录过」的成员的手机号，会被拒绝（422）。
- 平台冻结的账号、已暂停的企业不再能通过 SSO 拿到 token（409）。

### 服务间口令

- 开关默认关，只记告警（`jdy2.internal_token.missing` 等，同一路径每分钟最多一条）。
- 打开开关前必须确认这些调用方都带上了 `X-Internal-Service-Token`：
  - 网关 → users / company / rules（A 包已做）；
  - users ↔ company、company → rules、company → 网关菜单模板（本包已做，验收里确认带上了）；
  - **直接调 company-service 的自研服务**：`hardsys/console/app/Platform/PlatformProbe.php`、`survey-service/app/Survey/PlatformProbe.php`、`bridge-service/app/Bridge/CompanyClient.php`、`docgen-service/app/Docgen/Platform/CompanyClient.php`、`ai-service` 的 `CompanyProbe` / `TenantWriter`；以及 forms / workflow / datafactory 里调 company 的地方。计划 2.1 的表里没有列全这些，我没有逐个核对它们现在带没带。

### 默认开户密码

没配置或配成弱值时，按手机号加一个**未注册**的成员会失败并提示「平台尚未配置代开账号的初始密码」。已注册的手机号不受影响。

### 消息中心 crontab

- 所有接口要求真实登录身份；`cid` 必须等于 token 所属企业。平台企业成员例外。
- 平台端的写接口和全平台发送明细只有平台企业成员能调。普通用户仍能读平台消息列表和详情（收件箱要用它判断是否需要确认）。
- **cron 清单页 `Api.getcrontablist` 实际上被关闭了**：它是浏览器直接打开的页面，带不了登录头。要看清单请在服务器上看 cron 文件。
- 上传只收图片（jpg / png / gif / bmp / webp，内容也要是图片），上限 20MB。
- 数据工厂定时任务只能回调配置的前缀；库里已有的指向别处的旧任务到点会被拒并留下记录。
- cron 清单里不合规的行只丢那一行，其余照装。
- 同一条任务上一轮没跑完，下一轮不启动；同一任务同一分钟只发一次。
- **恢复 crontab ACL 之后，积压的定时消息会集中发出**（计划里已提示，这里重复一次）。
- 修复上线后要人工删除 `runtime/cloudauth/*.token` 旧文件（总表 4 节已列）。之后每家企业要有成员再访问一次消息中心，定时任务才有新的调云凭证。

## 5. 每个 Z 编号的处理结果

| 编号 | 结果 | 说明 |
|---|---|---|
| Z-001（配合） | 已修（代码兜底部分） | `APP_ENV=production` 时忽略 `SMS_FIXED_CODE`。线上现在是 `APP_ENV=local`，所以**清掉 `.env` 里的固定码仍然必须由人做** |
| Z-003（仓库部分） | 已修 | 部署时删除 `static/js/oss.js`，nginx 再挡一层。那对 key 的禁用和轮换仍是人工项 |
| Z-007 | 已修 | 见 4 节。企业内「任何成员都能管理本企业的消息任务」没有处理：`/auth/me` 不返回可用的权限信息，属于残留 |
| Z-015 | 已修 | 用全局中间件，没有动 `OrgMemberService` |
| Z-016 | 已修 | 复查放在 Sanctum 回调里，对所有登录路由生效，不只是 `/auth/me` |
| Z-031 | 已修 | 「本企业代开」没有现成字段，用「代开占位邮箱 + 只属于这一家企业」判断 |
| Z-032 | 已修 | |
| Z-033（配合） | 已修（账号维度） | 按 IP 的限流在 A / H |
| Z-036 | 已修（先带后验） | 三个服务都验，开关默认关 |
| Z-057 | 已修 | |
| Z-058 | 已修 | 只有「token 确实属于这家企业」才落盘。token 仍是明文存盘，改成服务口令调云是更大的改动，没做 |
| Z-067（配合） | 只做缓解 | 加了 30 秒缓存，同一个人 30 秒内只打 company 一次。**没有把两次调用合并成一个接口**：上游 `CompanyServiceClient` 是 `final`，合并要在 company 新增接口并重写解析逻辑，收益已被缓存覆盖 |
| Z-070（配合） | 已修 | |
| Z-077 | 已修 | 有效期用上游已有的键；空闲超时默认不启用，等用户定值；全端登出接口已加，网关路由待 A |
| Z-078 | 已修 | |
| Z-079（配合） | 只做缓解 | `$hidden` 只加了微信 openid / unionid。手机号和邮箱没有隐藏：成员列表要显示，隐藏会改掉现有接口的返回 |
| Z-101（配合） | 已修 | 上传白名单和大小上限。清单页的 nginx 拦截在 H |
| Z-118（配合） | 只做缓解 | 套餐读取加 60 秒缓存，并在进入成员写接口前预热，事务里基本不再发 HTTP。「死锁重试一次」没做 |
| Z-121 | 已修（users / company 部分） | 超时返回 `creating`、锁下限 300 秒、重试命令。网关超时提到 90 秒在 A |
| Z-124 | 已修 | 用文件锁加分钟标记，没有给投递表加唯一键 |
| Z-126 | 已修 | |
| Z-128 | 已修（users 部分） | |
| Z-135 | 只做缓解 | `composer.json` 改 https 镜像、去掉 `secure-http:false`。**旧包没有删**：H2O 框架自己依赖 swiftmailer 和 phpexcel，且 swiftmailer 在 `autoload_files` 里每个请求都加载，删目录会直接致命错误 |
| Z-140（配合） | 已修 | company 调网关菜单模板带口令，验收里确认 |
| Z-142 | 已修 | 调用者必须是超管。`perm_key` 只做了格式校验，没有对照菜单模板做白名单 |
| Z-190 | 已修 | php-fpm 下静态变量活不过一个请求，改用 10 分钟的标记文件 |
| Z-191 | 已修 | cron 待 H 安装 |

统计：主责 19 条加配合 8 条共 27 条。已修 23，只做缓解 4（Z-067、Z-079、Z-118、Z-135），未修 0。

## 6. 修复时新发现的问题（不在总表里）

**企业管理员可以通过「改成员手机号」接管任意平台账号。**

- 位置：`company-service` 的 `PATCH /org/members/{id}` 带 `mobile` → `users-service` 的 `PATCH /users/{id}/mobile` → `UserPlatformMobileService::updateForCompanyMember`。
- 过程：任何人自建企业 → 按手机号把受害者加为成员（不需要对方同意，Z-035）→ 把这个成员的手机号改成自己的 → 走短信找回密码 → 以受害者身份登录他所在的所有企业。上游只检查「目标是本企业成员」和「新手机号没被占用」。
- 级别：我判断与 Z-031 同级或更高，因为它不依赖微信开放平台是否配置，现在就能走通（代码确认，没有实际利用）。
- 已做的修复：`Jdy2IdentityGuard` 在 users-service 入口拦截。只有「本企业代开且本人从未登录过」的账号才能被管理员改号，其余回 422 `USER_MOBILE_CHANGE_FORBIDDEN`。手机号没变时照常通过。回退开关 `MEMBER_MOBILE_GUARD`。
- 影响：员工换手机号后，不能再由管理员代改，只能本人改。**目前产品里有没有「本人改手机号」的入口我没有核对**，如果没有，这会成为一个功能缺口，需要用户决定。

## 7. 验收记录

都在服务器 `/tmp/jdy2-fix-B/` 做，已删除。

| 项 | 结果 |
|---|---|
| `node --check` 主脚本和全部 `patches.d/*.mjs` | 通过 |
| 两遍幂等应用（只带 `--newcube`，A 的加载器已就绪） | 第一遍退出码 0，本包 14 处全部「已打上」；第二遍退出码 0，本包 14 处全部「已打过」 |
| `php -l`：本包 overlay 的全部 PHP 加上被本包打过补丁的上游文件，共 45 个 | 无语法错误 |
| users-service 冒烟（sqlite 内存库，真实 vendor 的副本，模拟请求）50 项 | 全部通过。第一次跑有 1 项失败，是测试脚本自己前面多记了一次失败登录，修正脚本后通过 |
| company-service 冒烟（sqlite）36 项（追加后 40 项，见第 8 节） | 全部通过。说明：上游的租户迁移在 sqlite 上跑不了，「移除成员后通知 users」那一项把迁移服务换成了只切连接的替身 |
| rules-service 启动加口令检查 4 项 | 通过 |
| `bash -n server/14-crontab.sh` | 通过 |
| `apply-patches.php` 在干净的 d1c0c7d 上：`--check`、第一遍、第二遍 | 可打 15 / 新打 15 / 已打过 15，退出码都是 0 |
| `apply-patches.php` 在线上已部署的工作副本的拷贝上（旧 14 脚本打过补丁的状态） | 同上 |
| 被改的 crontab PHP 文件 `php -l`（PHP 8.3） | 无语法错误 |
| `jdy2_guard.php` 函数级测试 38 项 | 全部通过 |
| 从 14 脚本里抽出生成 `crontab-sync.sh` 和守卫配置的两段，在临时目录执行 | 生成的脚本语法正确；9 行样例里 2 行合规的装上并包了 `flock`，5 行不合规的各自被丢弃并记日志 |
| 只读统计：线上「未过期、但成员关系不存在或非 active」的 token | 0 枚。所以成员复查上线不会让现有用户掉线 |

**没有验的**：

- 没有在真实 MySQL 加真实流量下跑过；冒烟用的是 sqlite 和假的下游响应。
- `Jdy2OrgGuard` 放行之后上游控制器的完整流程，只验了「移除成员」一条。
- crontab 的 HTTP 入口没有端到端跑过（需要 H2O 框架、库和网关），只验了补丁能打上、语法正确、守卫函数的判断。
- `14-crontab.sh` 整体没有执行过。

**crontab 上游版本的问题**（需要主管协调）：

- 服务器 `/opt/jdy2/crontab` 和本地 `upstream/crontab` 的 HEAD 都是 d1c0c7d，内容一致。
- 仓库里 `14-crontab.sh` 原有的 `patch_one` 清单是按更新的上游写的：`configs/cli_cloud.php` 期望 7 处，实际 6 处；还引用了 d1c0c7d 里不存在的 `configs/cli_form_validate.php`。所以这份 14 脚本在 d1c0c7d 上跑到第一条 `patch_one` 就会 `die`，走不到本包的补丁。
- 网关已经在调 `Api.disablecompanyformtasks`，d1c0c7d 里也没有这个接口。
- 本包的 15 处锚点是按 d1c0c7d 写并验证的。**上游升到新版之后需要重新核对一遍**（`php apply-patches.php <目录> --check` 即可）。我拿不到新版上游，没法提前验。

## 8. 追加记录（主管转达 E 包：docgen 的 `PUT /internal/docgen/column-locks`）

- 原来的写法：company 的 `Jdy2InternalServiceToken` 把 `api/v1/internal/docgen/*` 整个豁免了（只靠路由上的 `RequireDocgenToken` 验 docgen 自己的口令）。请求能通，但不符合「要求公共内部口令、受 `INTERNAL_TOKEN_ENFORCE` 控制」。
- 已改（`overlay/newcube/services/company-service/app/Http/Middleware/Jdy2InternalServiceToken.php`）：去掉对 `internal/docgen/*` 的豁免，只保留 `internal/bridge/*`（bridge-service 手里没有公共内部口令）。
- 现在这条路由的行为：
  - 开关关：只带 `X-Docgen-Internal-Token` 照常处理，缺公共口令只记告警。
  - 开关开：还必须带 `X-Internal-Service-Token`，否则 403 `INTERNAL_TOKEN_REQUIRED`。
  - `X-Docgen-Internal-Token` 始终由 `RequireDocgenToken` 无条件验，和原来一样。
  - **不要求 `X-Company-Id` / `X-User-Id`**：`Jdy2OrgGuard` 只认成员、代绑、admin-perm、system-apps 那几条路径，不碰这条。
- 验收（服务器 `/tmp/jdy2-fix-B/`，已删除）：该文件 `php -l` 无错；本包 14 处锚点重新打上；company 冒烟加了 4 项针对这条路由的检查，40 项全部通过。users、rules 的代码没有变，没有重跑。
- 对其它包的影响：forms / workflow 的 overlay 里如果也有 `internal/docgen/*`，是否同样要求公共口令由 C 包决定，本包没有动。

## 9. 追加记录（主管要求：让 `14-crontab.sh` 的补丁段在 d1c0c7d 上跑通，同时兼容更新的上游）

第 7 节末尾「crontab 上游版本的问题」里说的 `patch_one` 计数不符，已在 `server/14-crontab.sh` 里修掉。第 7 节那段保留作为背景，结论以本节为准。

**原因**：原清单照更新的上游写死了数量和位置，与 d1c0c7d 有 5 处不同：

| 原清单 | d1c0c7d 实际 |
|---|---|
| `cli_cloud.php` 现网地址 7 处 | 6 处 |
| `cli_weixin.php` 现网地址 4 处 | 3 处 |
| `cli_form_validate.php` 1 处 | 没有这个文件 |
| 消息配图前缀在 `cli_weixin.php` | 在 `cli_send.php` |
| `installLocalCrontab` 的判断行是 `is_writable($spool) && …` | 是 `is_writable('/var/spool/cron/root')` |

**改法**（只放宽「数量 / 在哪个文件 / 哪种写法」，不放宽「必须改到」）：

- 新增 `patch_all`：一个文件里出现几处换几处，至少 1 处；一处都没有且不是已打过就 `die`。用于 4 个文件的现网地址替换。
- 新增 `patch_all_opt`：同上，但文件不存在时记一句跳过。只用于 `cli_form_validate.php`。
- 新增 `patch_variant`：同一处改动按顺序试几种已知写法；都没有且不是已打过就 `die`。用于「不让 web 进程 sudo 往 root crontab 装东西」那一条，这是安全补丁。
- 消息配图前缀：`cli_send.php`、`cli_weixin.php` 哪个有就换哪个；两个都没有只告警不停，它只影响图片地址。
- `php -l` 循环里 `cli_form_validate.php` 不存在时跳过，其余文件缺了仍算错。
- 其余 `patch_one`（数量在两个版本里一致的）没有动。
- 兜底没变：补丁段末尾扫描残留的现网地址、路径、库名前缀，有残留就 `die`。本包的 15 处审计补丁（含鉴权）仍是任何一处对不上就整批不写并 `die`。

**验收**（服务器 `/tmp/jdy2-fix-B/`，已删除；没有真跑整个脚本，没有碰 `/opt/jdy2`）。做法是把 14 脚本里「2. 补丁」到「3. 数据库」之间的整段原样抽出来，只补上它用到的变量和 `log` / `warn` / `die`，对临时副本执行：

| 场景 | 结果 |
|---|---|
| `bash -n server/14-crontab.sh` | 通过 |
| `upstream/crontab`（d1c0c7d）干净副本，第一遍 | 整段跑完；审计补丁新打 15 处；`cli_form_validate.php` 记了一句跳过 |
| 同一副本第二遍 | 整段跑完；审计补丁已打过 15 处 |
| 打完之后核对 | 现网地址 / 路径残留 0 处；sudo 那一行已换；`Api.php` 里有鉴权调用；配图前缀已换；`oss.js` 已删；`configs/`、`apps/unit/models/`、`Api.php`、三个 CLI 入口 `php -l` 无错 |
| 合成的「新版」副本（多一处地址、多出 `cli_form_validate.php`、配图前缀挪到 `cli_weixin.php`、sudo 判断用新写法），两遍 | 都整段跑完，新打 15 / 已打过 15，无告警 |
| 反例：把 sudo 判断行改成未知写法 | `die`「几种已知写法都找不到」 |
| 反例：把鉴权补丁的锚点改掉 | `die`「crontab 审计补丁没打上」，`Api.php` 一个字没改 |

**仍然没验的**：

- 「新版」副本是我按原清单里的差异合成的，不是真正的新版上游，我拿不到它。真升级上游之后仍要跑一次确认；锚点不对会 `die`，不会悄悄漏打。
- 补丁段以外的部分（建库、建用户和 ACL、mosquitto、php-fpm 池、nginx、cron 安装）没有执行。脚本里这些部分用的是 `dnf`、`/etc/php-fpm.d`、`systemctl reload php-fpm`，而服务器是 Ubuntu 24.04（`/etc/php/8.3/fpm/pool.d`）。**这部分在这台机器上能不能跑通我没有验证，也不在本次要求的范围内**；上线脚本第 9 步如果依赖整个 14 脚本跑完，需要 H 包确认。

## 第二轮

依据 `audit/review/R1.md`～`R4.md`。没有做 git 写操作；服务器只用了 `/tmp/jdy2-fix-B/`，已删除；没有碰 `/opt/jdy2`、没有写库。测试期间线上 jdy2cron 的 crontab 没有被动过（结束时核对：仍是原来的 2 条任务）。

### 逐条结果

| 复核编号 | 结果 | 说明 |
|---|---|---|
| R2-01（阻断） | 已修 | `Protocolapi`、`Protocolstorage` 整体关闭：两个控制器构造函数最前面插入 `jdy2_protocol_gate()`，一律 404。前端和各服务都没有用到它们（全仓搜过）。另把上游 `configs/protocol_api.php` 改成 `enabled=false`、`allow_private_range=false`；crontab 自己的 nginx 站点加了大小写不敏感的 404。**公网入口那一层要 H 加**，见下 |
| R2-02（阻断） | 已修 | 三层。守卫：按字段查取值范围和步长，`send*` 键也查，在 `Api` 构造函数里对所有动作统一拦（不再只是 `addfactorymessage`）。同步脚本：逐行按取值校验，不合规只丢那一行。兜底：`crontab` 仍拒绝时逐行 `crontab -T` 再筛一遍；还装不上就记 `INSTALL FAILED`、退出码 1、不更新 md5，下一分钟重试 |
| R2-08 | 部分修 | 已修第 1 点：两个「标已读 / 已确认」接口只能改发给自己的记录。第 2 点（平台消息详情对非平台用户裁剪字段）没做：要改上游输出结构，补丁面太大。第 3 点（不查角色）没做：`/auth/me` 只有身份文字，且员工可能被单独授予消息菜单，按身份一刀切会误伤；需要网关下发权限后再做。R2-02 修掉之后，第 3 点不再能冻结全平台 |
| R4 B-3（阻断） | 已修 | 见下「服务器键」 |
| R4 S-4（14 的部分） | 已修 | 池文件和站点文件写之前先留副本，`php-fpm -t` / `nginx -t` 不过就还原再 `die` |
| R4 J-5 | 已修 | 同步失败 `die`；`harden.sh` 非 0 改为告警后继续做健康检查 |
| R3-05 | 已修（只加错误码） | 后端拦截不变。经 company 的 `PATCH /org/members/{id}` 被拒时，响应补上 `code: USER_MOBILE_CHANGE_FORBIDDEN` 和 `errors.mobile`（原来上游只透传一句 message）。状态码仍是 409。前端置灰归 G |
| R3-09 | 不修 | 属实，是第一轮有意的收紧（Z-015、Z-031）。后端已返回明确文案和 `ORG_PERMISSION_DENIED`；前端隐藏入口认为归 G，是否放宽要产品确认 |
| R3-10 | 已修（users 侧） | users 新增 `POST /internal/jdy2/me-cache/forget`；company 在改成员姓名 / 头像 / 角色、换头像、企业改名成功后调用 |
| R1-09（建议） | 已修 | 复查出错回 503，不再回 401 |
| R1-07（上线条件） | 部分修 | 加了一条与环境名无关的兜底：短信驱动不是 `log` 时也忽略固定码。**线上现状（`APP_ENV=local` 且驱动是 `log`）下固定码仍然有效**，必须由人清掉 `.env` 里的 `SMS_FIXED_CODE` 或关掉公开注册 / 找回密码 |
| R1-06（上线条件） | 不改代码 | 开关默认关是计划 2.1 的约定 |
| R1-01 | 认为归 A | company 侧没有补调用者检查：网关转发这两条路由时不带身份头，company 无从判断是谁 |
| R1-13 | 认为归 A | users 侧的计数本来就只认「账号或密码错」，缺字段的 422 不计 |
| R4 H-2（手册阶段 8） | 认为归 H | 手册要按本节重写：14 在 d1c0c7d 上能跑通补丁段；14 自己会恢复 ACL |
| R4 3.2 / 3.3（14 里的 `dnf`、`/etc/php-fpm.d`） | 不修 | 这台机器靠兼容层能跑完（复核员实测结论）。全新 Ubuntu 的适配是所有编号脚本共同的问题，认为归 H |
| 主管追加：`DocgenCompanyServiceProvider` 的 `env()` | 已修 | 改从 `config('jdy2.docgen_internal_token')` 取；`RequireDocgenToken` 读的键名和「没配就拒绝」的行为不变 |

### 服务器键（R4 B-3）的做法

- 消息中心的「服务器键」与 `PUBLIC_HOST` 脱钩。取值顺序：`jdy2.conf` 的 `JDY2_CRONTAB_SERVER_IP` → 已部署代码里现有的键 → `PUBLIC_HOST`（只在全新安装时用到）。取到后写回 `jdy2.conf`，以后不随 `JDY2_PUBLIC_HOST` 变。
- 对这台服务器：现在可以按手册补 `JDY2_PUBLIC_HOST`，14 会继续用代码里现有的旧键，不 `die`，任务不失联。
- 确实要换键：改 `JDY2_CRONTAB_SERVER_IP` 再跑 14。脚本会迁移代码里的四处、把 `serverip` 并成一行、把 `timingtask.t_serverip` 改到新键、把旧任务文件改名。
- `--update` 改成先试后切：fetch 之后把新版本导出到临时目录试打一遍全部补丁，失败就 `die`，线上代码不动；通过才 `reset` 并真正打。

### 新增键和需要别的包做的事

| 项 | 归谁 | 内容 |
|---|---|---|
| `JDY2_CRONTAB_SERVER_IP`（`jdy2.conf`） | H 写进 `jdy2.conf.example` | 可不填，14 会自己写回 |
| 公网 nginx 封堵 | **H** | `$jdy2_deny` 加一条，大小写不敏感：`^/crontab/(web/)?protocol(api\|storage)\.`。代码层和 crontab 自己的站点已经关了，这是第三层，也是 14 重跑之前唯一能立即生效的止血 |
| 上线手册阶段 8 | H | 按上面「服务器键」重写；说明 14 跑完后定时任务就会开始执行 |
| 前端 | G | 成员编辑里手机号按 `USER_MOBILE_CHANGE_FORBIDDEN` 提示或置灰；代绑、调角色按钮按条件隐藏 |
| `apply-overlay.sh` 自检 | H | `route:list` 里多一条 users 的 `api/v1/internal/jdy2/me-cache/forget` |

### 验收

| 项 | 结果 |
|---|---|
| overlay 两遍幂等（`--newcube`） | 退出码 0 / 0；本包 14 处第一遍全「已打上」、第二遍全「已打过」 |
| `php -l`（本包 overlay 全部 PHP 和被打补丁的上游文件） | 无错 |
| users 冒烟 | 52 项全过，其中第二轮新增 5 项（R3-10 两项、R1-07、R1-09 两项） |
| company 冒烟 | 45 项全过，其中第二轮新增 6 项（R3-05 两项、R3-10 三项、docgen 口令） |
| `bash -n server/14-crontab.sh` | 通过 |
| 补丁段在干净 d1c0c7d 上两遍 | 新打 21 / 已打过 21（第一轮 15 处，加 R2-08 两处、R2-01 四处）；`configs/`、模型、三个控制器、三个 CLI 入口 `php -l` 无错 |
| R4 B-3 复现：部署后把 `PUBLIC_HOST` 换成别的值再跑 | 沿用旧键，整段跑完，不 `die` |
| 显式换键 | 代码里旧键和旧任务文件名残留 0 处，四处都是新键 |
| `--update` 试打（临时 git 仓库） | 上游改掉鉴权锚点：`die`，线上 HEAD 不变、守卫还在、`oss.js` 没回来。上游无害提交：试打通过后 reset，补丁重新打上 |
| R2-02 复现（守卫函数） | `minute=99`、`*/0`、`hour=-`、`sendminute=99` 全部拒绝；前端实际发的值（`09`、`00`、`*`、`15`）通过；企业成员 `addcompanymessage` 带 `sendminute=99` 在入口回 400 |
| R2-02 复现（同步脚本，安装命令换成「整份 `crontab -T` 不过就拒绝」的替身） | 11 行样例：2 行合规装上，9 行越界各自丢弃并记日志。把取值校验临时关掉：`crontab -T` 逐行兜底丢掉 8 行，其余装上。替身一律拒绝时：记 `INSTALL FAILED`、退出码 1、md5 不更新 |
| R2-01 | 两个控制器都插入了总闸；总闸函数默认直接以 `not_found` 结束请求；配置两项已改 |

**没有验的**：

- `serverip` / `timingtask` 的迁移 SQL 没有执行过（不能写库），只读过一遍。它假设这套实例只有一台执行机，会把 `serverip` 里所有键并成当前键。
- crontab 的 HTTP 入口仍然没有端到端跑过，R2-01 的 404 是「补丁已插入加函数行为」两段分别验的，没有对真实服务发请求。
- 池文件 / 站点文件的还原逻辑、`harden.sh` 那一行只过了 `bash -n`。
- company 的 R3-05、R3-10 是直接调中间件、用假的下游响应验的，没有走上游控制器全程。

### 对第一轮记录的更正

第 7 节写 users 冒烟 50 项、company 36 项（第 8 节写 40 项），数错了。按输出里通过的行数，第一轮实际是 users 47 项、company 35 项，加第 8 节的 4 项后是 39 项。结论（全部通过）不变。

## 收尾

依据 `audit/review/R5.md` R5-02 判给本包的三项。改动都在 users / company 的 overlay 里，没有新增锚点补丁；没有做 git 写操作；服务器只用了 `/tmp/jdy2-fix-B/`，已删除。

### 1. R1-01 第二层：企业改名 / 注销的服务侧检查（已修）

- 位置：company 的 `Jdy2OrgGuard::checkCompanyWrite`，开关 `COMPANY_WRITE_GUARD`（`enforce` / `log` / `off`，缺省 `enforce`），与 `INTERNAL_TOKEN_ENFORCE` 无关。
- 规则：`PUT` / `PATCH` / `DELETE /companies/{id}` 必须满足其一：带有效的 `X-Internal-Service-Token`；或 `X-Company-Id` 等于 `{id}` 且 `X-User-Id` 是该企业超管。
- id 段不是规范的十进制正整数（`7.0`、`7%20`、`%2B7`、`7e0`、`07`）一律 404，带对口令也不行。
- **上线前提（必须）**：上游网关转发这两条路由时不带任何身份头，只靠 A 包在出站时加的服务间口令通过这道检查。所以**网关 `.env` 必须已经有 `INTERNAL_SERVICE_TOKEN`**（A 的交接单写的是「现在没有这个键」，由 `apply-overlay.sh` 写入）。口令没写进网关就上线本包，企业改名和注销会全部 403。建议 H 在 `apply-overlay.sh` 里加一条自检：网关和 company 两边的 `INTERNAL_SERVICE_TOKEN` 都非空且相同；不满足时把 company 的 `COMPANY_WRITE_GUARD` 临时写成 `log`。

### 2. R2-04 遗留：SSO 令牌限定企业（已修）

- 身份桥签出的令牌多带一个能力标记 `jdy2:sso-company-scoped`（`BridgeTokenController`）。令牌本来就绑着企业，`TokenPolicy` 每次核对该企业的成员状态；这次补的是「不能拿它做账号级的事」。
- 带这个标记的令牌调以下接口回 403（不是 401，不会把人登出）：`auth/wechat/bind`、`auth/wechat/unbind`、`auth/wechat/member-bind-ticket`、`auth/wechat/member-bind-confirm`、`auth/create-enterprise`、`auth/logout-all`。
- `GET auth/memberships` 只返回申请的那一家企业。
- 没有拦 `auth/change-password`：它要发到本人手机的短信验证码。
- 只对上线后新签的令牌生效；已经签出的旧 SSO 令牌没有标记，按普通令牌处理，直到过期。
- **需要 F 知道**：SSO 进来的用户不能在这个会话里绑微信、新建企业、退出所有设备，要做这些得用账号密码登录。R2-04 的其余部分（事件按手机号认领成员、事件改权限等级、两把密钥分开）在 bridge-service，不在本包。

### 3. G 请求的两个字段（已做）

- `GET /org/members` 的每个成员和 `GET /org/members/{id}` 多返回 `mobile_editable`、`can_delegate_bind`（布尔）。
- 口径：`mobile_editable` = 本企业代开且本人从未登录（和后端拦截用的 `DelegateBindGuard` 同一个判断）；`can_delegate_bind` = 同上，或者这一行就是操作者自己（给自己绑不算代绑）。
- 实现：company 在出口调 users 新接口 `POST /internal/jdy2/account-flags`（一页成员一次调用，两条查询）。users 没答上来时不加这两个字段，响应原样返回。开关 `ORG_MEMBER_FLAGS`（缺省开）。
- 这两个字段只是给前端的提示，后端的拦截不依赖它。成员列表每次多一次到 users 的本机调用（超时 3 秒）。
- `can_delegate_bind` 说的是开放平台代绑（Z-031）的口径，按 G 交接单 204 行的要求。公众号代绑（Z-032）的规则是「对方级别低于操作者」，不在这个字段里。

### 新增键

| 服务 | 键 | 缺省 | 说明 |
|---|---|---|---|
| company | `COMPANY_WRITE_GUARD` | enforce | 见第 1 项 |
| company | `ORG_MEMBER_FLAGS` | true | 见第 3 项 |

`apply-overlay.sh` 自检可加：users 的 `route:list` 里有 `api/v1/internal/jdy2/account-flags`。

### 验收

| 项 | 结果 |
|---|---|
| overlay 两遍幂等（`--newcube`） | 退出码 0 / 0；本包 14 处第一遍全「已打上」、第二遍全「已打过」 |
| `php -l`（本包 overlay 全部 PHP 和被打补丁的上游文件） | 无错 |
| users 冒烟 | 63 项全过，其中收尾新增 11 项（`account-flags` 2 项、SSO 令牌 9 项） |
| company 冒烟 | 65 项全过，其中收尾新增 20 项（企业改名 / 注销 14 项、成员字段 6 项） |

第一次跑 company 冒烟有 5 项失败，都是测试脚本的问题，改脚本后通过，被测代码没有改：
- 上一轮「企业改名后清缓存」那一项没带口令，被新加的检查挡住，测试里补上口令。
- 成员字段 4 项：测试里后注册的假响应不生效（框架按先注册的匹配）。

**没有验的**：

- 企业改名 / 注销只验了守卫的放行和拒绝，放行之后上游控制器的行为没有看。经真实网关的端到端没有跑。
- 成员字段是直接调中间件、用假的 users 响应验的；users 的 `account-flags` 是单独验的。两边没有连起来跑过。
- SSO 令牌用假的 company 响应验的，没有经过真实的 bridge-service。
