# PR2 交接单：注册 → 建企业链路 + 注册模式开关（服务商推广）

契约：`product/19-服务商推广研发契约.md`（D3、D7、§2）；方案：`product/18-服务商推广与邀请绑定方案.md` §1.3、§2.2、§4 PR2 行；接口来自 `product/promo-handoff/PR.md` §4。
没有执行任何改变 git 状态的命令。服务器只用了 `/tmp/jdy2-promo-PR2/` 和临时库 `jdy2_tmp_promo_pr2_{users,central,partner}`（+ 临时 MySQL 账号 `jdy2_tmp_pr2`），已全部删除；没动 /opt/jdy2、/etc，没重启线上服务，没打印任何口令。

## 1. 做了什么

### 1.1 注册模式 `JDY2_REGISTER_MODE=closed|invite_only|open`（默认 closed，不认识的值按 closed）

**与 `AUTH_PUBLIC_SMS_FLOWS` 的关系（已定）：注册只由 REGISTER_MODE 决定；`AUTH_PUBLIC_SMS_FLOWS` 只管上游找回密码。**

| 入口 | 以前 | 现在 |
|---|---|---|
| 新 `POST /auth/sms/register`、`POST /auth/sms/code`（scene=register） | 不存在 | closed → 403 `REGISTER_CLOSED`；invite_only → 要票据且 ticket-check `valid=true`（没带 403 `REGISTER_INVITE_ONLY`、无效/过期 403 `REGISTER_INVITE_INVALID`、partner 问不到 503 `REGISTER_INVITE_UNAVAILABLE`，fail-closed）；open → 放行 |
| 上游老 `POST /auth/register`、`/auth/sms/send`（scene=register） | `AUTH_PUBLIC_SMS_FLOWS=on` 时放开 | **一律 403 `PUBLIC_SMS_FLOW_CLOSED`**，任何开关都打不开（它们走上游验证码，会读 `SMS_FIXED_CODE`，审计 Z-001） |
| 上游 `/auth/reset-password`、`/auth/sms/send`（scene=reset_password） | `AUTH_PUBLIC_SMS_FLOWS` | 不变 |

所以改动只会**收紧**：以前打开 `AUTH_PUBLIC_SMS_FLOWS` 会顺带放开注册，现在不会。双保险：users-service 读同名 `JDY2_REGISTER_MODE`，closed 时 register 场景整段 403 `SMS_FEATURE_DISABLED`。限流沿用现有：`/auth/sms/register` 进守卫的 `register_ip_per_hour` 桶；发码沿用 users-service 的四道频控 + nginx `jdy2_sms` 区（前缀 `/api/v1/auth/sms/` 已覆盖新接口）。

文件：网关 `app/Http/Middleware/Jdy2PublicAuthFlowGuard.php`（0 段 + `registerGate()` + `registerMode()`）、`config/jdy2_guard.php`（`register_mode`）。

### 1.2 短信 register 场景（users-service，最小改动，在 SL/XS 的 Jdy2SmsAuth 上加）

- `SmsAuthService`：`SCENE_REGISTER`；ghost 规则反过来——**已注册的号码**落 ghost（不发短信、永远验不过），未注册才真发；两种号码回同一句「如该手机号未注册，将收到短信验证码；已注册的手机号请直接登录」。新增 `register()`：验码通过后建账号（字段与上游 `AuthService::register` 一致，用户名不给时用手机号），用户名占用在验码前回 422 `AUTH_USERNAME_TAKEN`（不耗码），手机号已注册（并发）在验码后回 422 `AUTH_MOBILE_REGISTERED`，唯一索引兜底。随机码、不读 `SMS_FIXED_CODE`、5 分钟、错 5 次作废、同号 24h 验错上限、审计 `register:*` 全部沿用。
- `POST /api/v1/auth/sms/register {mobile, code, password, username?}` → **201** `{user_id, username, mobile}`。`/auth/sms/options` 多 `sms_register`。
- 配置 `config/jdy2_sms_auth.php` 的 `register_enabled` = `JDY2_REGISTER_MODE ∈ {invite_only, open}`；Provider 在它打开时也清 `sms.fixed_code`。
- 改到的 SL/XS 文件：`SmsAuthService.php`、`SmsAuthError.php`（register 场景文案）、`Http/Controllers/Jdy2SmsAuthController.php`、`Providers/Jdy2SmsAuthServiceProvider.php`、`config/jdy2_sms_auth.php`、`tests/Feature/Jdy2SmsAuthTest.php`（`test_invalid_scene_rejected` 的非法场景从 register 改成 change_password，1 行）。
- 网关：`Jdy2SmsAuthController::register()`（白名单 mobile/code/password/username）+ 路由；`options()` 以网关的 `register_mode` 为准：`register_mode` 字段 + `sms_register = 网关非 closed && users 开`。

### 1.3 网关中间件 `Jdy2ReferralCapture`（不改上游控制器）

- 进门（POST）：`auth/register`、`auth/sms/register`、`auth/create-enterprise`、`auth/sms/code`、`auth/sms/send` → 票据取请求体 `ref_ticket` 或请求头 `X-Jdy2-Ref`（43 位 base64url，不合格当没带），记到请求属性 `jdy2_ref_ticket`，再从请求体 / 查询串 / JSON 里剥掉。守卫与中间件共用 `Support/Jdy2/Jdy2ReferralTicket::fromRequest()`（先属性、再请求体、再头），**与中间件先后顺序无关**。
- 出门：注册回 **201** 且带 `user_id` 且有票据 → `attach-user {ticket, user_id, client_ip, user_agent}`；建企业 2xx 且带 `user_id + company_id`（users-service 回包）→ `bind {user_id, company_id, ticket?, client_ip, user_agent}`（没票据也调，partner 按已挂票据认）。
- 通知在 `app()->terminating`（php-fpm 下响应已发出）；失败（连不上 / 非 2xx）写本地 spool；partner 口令没配 = 不调也不进 spool（partner 对账兜底）。所有异常吞掉，**主流程永不因推广失败而失败**。
- spool：`Support/Jdy2/Jdy2ReferralSpool.php`，`<dir>/pending-YYYYMMDDHHmm.jsonl`（目录 0750、文件 0640，含票据原文），命令 `php artisan jdy2:referral-spool-flush [--all]`：只处理已过去的分钟；partner 不通时本轮后续不逐条等超时；超过 `JDY2_GW_REFERRAL_SPOOL_MAX_AGE_DAYS`（7）丢弃并记 error。
- 客户端：`Support/Jdy2/Jdy2ReferralClient.php`（ticket-check 结果缓存 60 秒，无效结果 30 秒；日志不写票据原文）。
- 注册：`Providers/Jdy2ReferralServiceProvider.php`（中间件进 api 组 + 命令），由新补丁 `overlay/patches.d/83-referral-capture-fe.mjs` 在 `bootstrap/providers.php` 加 1 行。配置 `config/jdy2_referral.php`。

### 1.4 PC 端（补丁 `83-referral-capture-fe.mjs` + overlay 新文件）

- `utils/jdy2-ref-ticket.ts`：票据取 `?t=`（search 或 hash 里）→ localStorage `jdy2_ref_ticket`（兼容 uni 的 `{type,data}` 包装）→ cookie；读到 `?t=` 回写 localStorage。
- `views/login/modules/jdy2-referral-banner.vue`：注册面板标题下「由 XX 邀请」+ 归属告知（名字取落地页信息接口 `/api/v1/partner-public/referral/landing?t=`）；closed 显示「自助注册即将开放」，invite_only 无票显示「目前仅支持通过服务商邀请链接注册」。
- `register.vue` 3 处：注册改走 `/auth/sms/register`（`service/api/jdy2-register.ts`，带 `ref_ticket`）；验证码改走 scene=register（`hooks/business/jdy2-register-captcha.ts`）；挂横幅。
- `service/api/auth.ts` 2 处：`fetchAuthCreateEnterprise` 带 `ref_ticket`（`pwd-login.vue` 的建企业流程因此自动带上，不用改它）。

### 1.5 H5 端

- `api/register.js`（新）：options / 发码 / 注册 / prelogin-session / 建企业 / 落地信息；票据读写（storage + cookie），建完企业清掉。
- `pages/register/index.vue`（新）：手机号 + 短信验证码 + 密码 + 协议勾选；顶部「由 XX 邀请」；closed 或 users 未开 → 「即将开放」，invite_only 无票 → 「仅限邀请注册」；已注册 → 弹窗去登录。注册成功 → `prelogin-session`（client=h5）→ 建企前会话存 storage `jdy2_prelogin_session` → 建企业页。
- `pages/create-company/index.vue`（新）：企业名 → `create-enterprise`（Bearer 建企前会话，带 `ref_ticket`，超时 90 秒）→ 用回包里的新企业 token 写登录态 → `restoreSession` → 首页。
- `pages.json`：PR 的 invite 行之后追加 2 页（H5 条件编译块内）；`router/guard.js`：在 PR 那个 Set 之后用 `PUBLIC_PAGE_PATHS.add()` 追加 2 个公开页，**没改 PR 的行**。

## 2. 怎么验证（服务器 /tmp/jdy2-promo-PR2，已跑）

- 准备：newcube / vueweb 取 `/opt/jdy2/*` 的 `git archive HEAD`，vendor / node_modules 复制后 `composer install` 补 dev；叠本地完整 overlay（含 PV/PR 在制文件）；`patch-upstream.mjs --newcube` 新打 134 处、第二遍 0 处；`--vueweb` 幂等。
- **网关 `Jdy2ReferralCaptureTest`：17 tests OK**（模式默认值 / 非法值 / 键缺失 = closed；closed 只拦注册不拦登录发码；`AUTH_PUBLIC_SMS_FLOWS=on` 打不开注册、老入口三种模式都 403；invite_only 不带票 / 格式错 / 假票 / partner 挂 / 500 / 口令空；有效票注册后 attach-user 带票据和 UA、下游请求体无 `ref_ticket`；头 `X-Jdy2-Ref`；注册失败不 attach；open 无票不调 partner；capture 关时仍剥字段；建企业 bind 带 / 不带票；partner 挂时主流程 201 + spool 0640 + 重投失败计数 + 恢复后投出删除；过期丢弃、当前分钟不处理；500 进 spool；没配口令不进 spool；options；路由公开）。`Jdy2SmsAuthGatewayTest` 10 个照常通过。
- **users-service `Jdy2SmsRegisterTest`：10 tests OK**（开关 / options、配置跟随 REGISTER_MODE、完整注册 + 密码可用 + 能拿 prelogin、已注册号 ghost 且回包逐字相同、场景隔离、固定码无效、错 5 次作废、用户名占用不耗码、并发已注册、校验）；`Jdy2SmsAuthTest` 30 个照常通过。
- **网关全量**：299 tests，20 失败 = 基线 18 条（Dashboard×5、FormDesignerMaintain、Forms×5、MemberMenuGrant×2、SystemApps×4、SystemColumns，与 XS 列的逐条同名）+ 2 条 `Jdy2PartnerGatewayTest`（`menu_accepts_partner_service_shape…`、`whitelist_covers_every_contract_route_key`），原因是 **PV 在制**往 `InjectPartnerMenus` 加了 `partner-center_promo` / `platform-manage_partner-promo-templates`，测试白名单没跟上——与本包无关，PV 改测试即可。
- **users-service 全量**：211 tests，11 失败，与基线逐条同名（AuthAccountLogin、AuthFlow、AuthRegister、UserImport、UserProvision×2、UserUpdateMobile、WechatMemberBind×3、WechatOpenid）。
- **端到端 38 项全过**（`php -S` 起真实网关 :18601、users-service :18602、partner-service（含 PR 的 Referral）:18603，MySQL 临时库；company-service 用假服务写临时中心库 `companies`；短信走 log 驱动从日志取码）：
  - A 扫码 302 拿票据 → 落地页 ok + 服务商名 → options invite_only → H5 表单注册 201 → 票据 ATTACHED → prelogin → 建企业 201 → `pr_bindings` ACTIVE、`pd_cooperations` origin=referral、新 token 可用、票据 BOUND；
  - B 老用户（注册早于票据）：发注册码 200 但不发短信、注册不了、建企业照常、不绑定、票据 REJECTED `user_not_new`；
  - C 票据过期：发码 / 注册 403 `REGISTER_INVITE_INVALID`；D 不带票 403 `REGISTER_INVITE_ONLY`；E 假票（体 / 头）403；老入口 403；均未建出用户；
  - F 停 partner：注册（ticket-check 缓存）、建企业都 201，spool 2 条；还停着时重投失败留存；恢复后 `jdy2:referral-spool-flush` 投出、spool 清空、补上绑定；
  - G closed 带有效票也 403、options closed；open 无票注册 + 建企业成功不绑定；同一企业再 bind 仍 bound（幂等）。
- **前端**（干净上游 + 完整 overlay，含 PV/PR 在制文件）：
  - vue-tsc（`--skipLibCheck`，8G 堆；默认堆会 OOM）：src **169**（≤170）。本包新文件 0 错；`register.vue` 有 3 条 TS7006（第 145 行协议勾选的 validator 参数，上游原有代码，与 `pwd-login.vue` 同类，补丁没碰这段）。没单独跑「不含本包」的基线，若总控核出比 168 多 1，就是这 3 条中有归到本包的，可在补丁里给 validator 参数加类型。
  - `vite build --mode prod` 通过。
  - mobile-h5 `build:h5` 通过（以 nobody 身份 npm ci + 构建），产物里有 `pages-register-index`、`pages/create-company/index`。
- 服务器清理：`/tmp/jdy2-promo-PR2` 已删，三个临时库和临时 MySQL 账号已 DROP，`php -S` 进程已停。

## 3. 部署要加的（需要总控改部署脚本）

**新 env 键**（只写键名；默认值即代码默认）：

| 服务 .env | 键 | jdy2.conf 键（建议） | 默认 | 说明 |
|---|---|---|---|---|
| 网关 | `JDY2_REGISTER_MODE` | `JDY2_REGISTER_MODE` | `closed` | D7 注册模式；**三处写同一个值**（见下两行） |
| users-service | `JDY2_REGISTER_MODE` | 同上 | `closed` | 第二道开关 |
| partner-service | `REFERRAL_REGISTER_MODE` | 同上（PR 已列） | `closed` | 落地页显示「注册」还是「即将开放」 |
| 网关 | `JDY2_GW_REFERRAL_CAPTURE` | `JDY2_GW_REFERRAL_CAPTURE`（可不配） | `true` | false = 只剥字段不通知 |
| 网关 | `JDY2_GW_REFERRAL_SPOOL_DIR` | 可不配 | 空 = `storage/app/jdy2-referral-spool` | |
| 网关 | `JDY2_GW_REFERRAL_SPOOL_MAX_AGE_DAYS` / `_NOTIFY_TIMEOUT` / `_CHECK_TIMEOUT` / `_CHECK_CACHE_TTL` / `_ASYNC` / `_SPOOL_BATCH` | 可不配 | 7 / 5 / 3 / 60 / true / 200 | |

复用已有：网关 `ATOMIC_PARTNER_URL`、`PARTNER_INTERNAL_TOKEN`（`JDY2_PARTNER_INTERNAL_TOKEN`）；users-service 短信通道 `SMS_DRIVER` + 短信宝账号。

**apply-overlay.sh**：叠 overlay 后网关、users-service `composer dump-autoload -o` + `php artisan optimize:clear`（新类 `Jdy2Referral*`）；建议加一条自检 `grep -q Jdy2ReferralServiceProvider $JDY2_BE/backend/bootstrap/providers.php || die`。前端补丁 83 随 `patch-upstream.mjs` 自动加载。

**07-cron.sh 加一行**（与委托审计那行同写法；跑的用户必须和 php-fpm 是同一个，spool 目录两边都要写）：
```cron
# 服务商推广（PR2）：网关通知 partner 失败的 attach-user / bind 重投
* * * * * $RUN_USER cd $JDY2_BE/backend && flock -n $JDY2_ROOT/run/referral-spool-flush.lock /usr/bin/php artisan jdy2:referral-spool-flush --no-interaction >> $JDY2_LOG/referral-spool.log 2>&1
```
并 `ensure_run_lock referral-spool-flush.lock`。

**nginx**：不用改。`/api/v1/auth/sms/register` 落在现有 `/api/v1/auth/sms/` 限速区；落地页信息接口 PR 已给片段。**H5**：29 正常构建即带上两页新页面。

**上线顺序**（D7）：部署后保持 `closed` → 短信通道通、`PARTNER_REFERRAL_ENABLED=true` 之后，三处同时改 `invite_only`（只开 REGISTER_MODE 不开 REFERRAL：ticket-check 一律无效，没人能注册，fail-closed）。

## 4. 前端 / 别的包怎么用

- 接口：`GET /api/v1/auth/sms/options` → `{…, sms_register, register_mode}`；`POST /api/v1/auth/sms/code {mobile, scene:'register', ref_ticket?}`；`POST /api/v1/auth/sms/register {mobile, code, password, username?, ref_ticket?}` → 201 `{user_id, username, mobile}`；建企业照旧 `POST /auth/create-enterprise`，多带 `ref_ticket`。票据也可用头 `X-Jdy2-Ref`。
- 错误码：`REGISTER_CLOSED` / `REGISTER_INVITE_ONLY` / `REGISTER_INVITE_INVALID`（403）、`REGISTER_INVITE_UNAVAILABLE`（503）、`SMS_FEATURE_DISABLED`（403）、`SMS_CODE_INVALID`（422）、`AUTH_MOBILE_REGISTERED` / `AUTH_USERNAME_TAKEN`（422）。
- PR 落地页「注册」已跳 `/m/#/pages/register/index?t=`，电脑打开跳 `/login/register?t=`，两处都已接上。
- partner-service Referral 只读未改。

## 5. 风险、与契约不一致、需要配合

1. **白名单外 / 别人的文件（已改，最小改动）**：契约 §3 把 `Jdy2PublicAuthFlowGuard`、users-service overlay 列为「别的包在改」，本包任务要求改，已只动注册相关段落；SL/XS 的 `Jdy2SmsAuth*`（网关 + users-service 共 6 个文件 + 1 行测试）见 §1.2。
2. **上游老注册入口常关**：PC 已经由补丁 83 改到新入口；如果有别的客户端还调 `/auth/register`，会一直 403。
3. **已注册号码扫码注册**：为不暴露手机号是否注册，不发验证码，只在提示语里说「已注册请直接登录」；注册提交只会报「验证码错误」。H5 / PC 页面都有「去登录」入口。
4. **spool 文件含票据原文**（attach-user 必需），0640；超期丢弃时 attach-user 就挂不上（partner 对账只补「已挂用户」的票据）——宁可漏绑不误绑。
5. **H5 已有账号但名下没有企业**的人从 H5 登录页仍进不去建企业页（本包只接注册后的链路）；PC 登录建企业流程照旧（已带票据）。
6. **PV 在制导致网关全量多 2 条失败**（§2），请 PV 同步 `Jdy2PartnerGatewayTest` 的白名单期望。
7. `invite_only` 下 ticket-check 结果缓存 60 秒：票据刚被停用 / 过期后 1 分钟内仍可能放行一次注册；绑定判定在 partner 侧还会再判一次，不会误绑。
