# RP：服务商推广（PV 帧印视频 + PR/PR2 推广注册归因）独立复核、修复与部署集成

日期：2026-12-08。范围是 PV.md、PR.md、PR2.md 交付的全部代码，加上本包新写的部署脚本。
本包只改了 /tmp 的副本和本地仓库，没有动 /opt/jdy2、/etc，没有重启线上服务，没有执行改变 git 状态的命令，也没有写入或打印任何密钥。

分级：
- P0：上线后主功能失效或资损
- P1：可被利用，或数据被永久写错
- P2：加固项
- P3：建议项

| 编号 | 级别 | 问题 | 状态 |
|---|---|---|---|
| R-01 | P0 | 中心库时间时区错，所有真实新用户都被判成「老用户」 | 已修 |
| R-03 | P0 | 只读账号读不到 users 库，绑定永远 `skipped ro_unavailable` | 已修（30 脚本列级授权 + 配置） |
| R-02 | P1 | 后到 / 残留的票据覆盖注册时挂上的票据，企业被永久判成 rejected；竞争者发一条 /r/ 链接就能截胡 | 已修 |
| R-07 | P1 | 帧印成片拉回并发：输的一方删掉赢家的文件 | 已修 |
| R-17 | P1 | （本包自查）30 生成的 nginx `/r/` 正则没加引号，`nginx -t` 报错，整段推广入口上不去 | 已修，已用 nginx -t 和真实转发验证 |
| R-05 | P2 | 落地短链乱试邀请码不计入按 IP 限流，可以枚举 | 已修 |
| R-08 | P2 | 用真实服务商预览的成片能直接上架，变成所有伙伴都看到的封面（泄露该服务商资料） | 已修 |
| R-09 | P2 | 成片地址不合法 / 过大时，记录永远卡在「生成中」 | 已修 |
| R-10 | P2 | 本地存储 copy 兜底后临时文件泄漏 | 已修 |
| R-11 | P2 | scene 带 NUL / 空格可以绕过 invite_only 发注册验证码 | 已修 |
| R-15 | P2 | 注册时用户名预检能枚举手机号 | 已修 |
| R-16 | P2 | prod-deploy.sh 不管配置如何，都声称「5174 已只听本机」 | 已修 |
| PV-P2-2 | P2 | 帧印 webhook 在事务里同步下载预览视频 | 未修，记录在案 |
| R-12 | P3 | ticket-check 的缓存让一张票能连注多个号 | 已修 |
| R-13 | P3 | `valid` 宽松比较 | 已修 |
| R-14 | P3 | spool 文件 umask | 已修 |

## 1. 发现与复现

### R-01（P0）中心库时间时区

users-service 和 company-service 跑 `APP_TIMEZONE=UTC`，`users.created_at` 和 `companies.created_at` 按 UTC 写入。partner-service 跑 Asia/Shanghai，`RoCentralPort` 把这些时间原样当本地时间用。结果「用户注册时间晚于票据」恒为假。

复现：
1. 用 invite_only 带票注册。
2. 建企业。
3. 结果是 `pr_tickets.status=REJECTED / user_not_new`，而且 rejected 按企业永久落库。

修复：
- 新增 `RoCentralPort::localTime()`，按 `referral.central_tz`（`REFERRAL_CENTRAL_TZ`，默认 UTC）解析，再转成 app.timezone。
- users、companies、companiesCreatedBy 三处的 `created_at` 都改用它。
- 30 脚本从 users-service 的 `.env` 读 APP_TIMEZONE，写成 `REFERRAL_CENTRAL_TZ`。

### R-03（P0）只读账号无权读 users 库

线上 `jdy2_partner_ro` 只有 `jdy2_newcube_company` 和 `jdy2\_company\_%` 的权限，读不到 `jdy2_newcube_users`；24 还写了 `PARTNER_RO_USERS_DB=""`。

复现：线上开启开关、带票注册再建企业，bind 回 `skipped ro_unavailable`。

修复：
- `config/referral.php` 的 users_db 依次取 `REFERRAL_USERS_DB` → `PARTNER_RO_USERS_DB` → 默认 `jdy2_newcube_users`。
- 30 脚本只授列级 SELECT：`users(id,mobile,name,status,created_at)` 和 `user_companies(user_id,company_id,member_status)`，授给 @localhost 和 @127.0.0.1 两个账号，不授表级或库级权限。
- 自检核对 16/16 列权限，并确认没有多余权限。

### R-02（P1）后到票据覆盖已挂票据

复现：
1. 用户 U 扫 A 的码注册，A 的票据变成 ATTACHED。
2. U 之后点了 B 发来的 /r/ 链接（链接会种 cookie / 带 t），建企业时请求里带的是 B 的票据。
3. 原逻辑只看请求里的票据，结果是 user_not_new 或绑到 B；A 那张被丢弃，且企业被判 rejected 后不可再改。

修复（`BindingEngine::bind`）：请求里的票据如果没挂到任何用户（user_id 为 null），而该用户已有 ATTACHED / EXPIRED 票据，就以已挂票据为准；B 那张保持 NEW 不消费。不带票据的分支也走同一逻辑。

### R-07（P1）成片拉回竞态

webhook 回调和轮询可能同时拉同一条成片，两边写同一个存储键。后完成的一方在 catch 里删掉文件，删的正是赢家的文件。

修复：
- 每次拉回用独立键：`renders/Y/m/{id}-{s}-{8位随机}.mp4`。
- put 之后删除本地临时文件。

### R-17（P1，本包自查）nginx 正则未加引号

30 脚本初稿生成的 `location ~ ^/r/([A-Za-z0-9]{4,16})$` 没加引号，nginx 把 `{` 当成块开始，`nginx -t` 报 `pcre2_compile() failed: missing closing parenthesis`。

修复：改为 `location ~ "^/r/([A-Za-z0-9]{4,16})$"`。

验证：把 dry-run 渲染出的 zones 和 inc 装进临时 nginx（127.0.0.1:18699，反代到 e2e 的 partner），结果如下：
- `nginx -t` 通过
- `/r/<码>` 返回 302，Location 是相对地址 `/m/#/pages/invite/index?t=…`
- `/r/a` 返回 404
- landing 返回 200
- `/api/v1/internal/...` 返回 404
- 连打 30 次时，第 20 次起返回 429

### P2

- **R-05 枚举限流**
  - 问题：`PublicController` 先查码再计 IP 限流，乱试的码不计数。
  - 复现：同一 IP 连扫几百个随机码，全部返回 `invalid=code`，从不触发 busy。
  - 修复：按 IP 的 hit 和 check 移到 `byCode()` 之前；按码限流不变。
- **R-08 预览变封面**
  - 问题：管理员用真实服务商（subject_id）预览后可以直接上架，该服务商的名字、电话就成了所有人看到的封面。
  - 修复：用真实服务商预览时，preview_hash 混入 subject，上架时比对失败返回 409，提示「请用样例服务商预览」；每次预览也用独立存储键。
- **R-09 卡在生成中**
  - 问题：成片 URL 非帧印同源（例如 `http://169.254.169.254/...`）或超过大小上限时永远重试，记录一直显示「生成中」。
  - 修复：`ZHENYIN_BAD_OUTPUT` / `ZHENYIN_OUTPUT_TOO_LARGE`，或卡住超过 stuck_hours，直接标 failed，`error_code=fetch_failed`。
- **R-10 临时文件泄漏**：`LocalPromoStorage` 在 rename 失败、走 copy 兜底后删除临时文件。
- **R-11 scene 绕过**
  - 问题：`Jdy2PublicAuthFlowGuard` 用 `===` 比较原始 scene，`"register\u0000"` 或 `" register"` 不命中守卫。
  - 影响：users-service 的 trim 中间件把它还原成 register，结果不带票据也能发注册码。
  - 修复：守卫里统一用 `scene()`，先 trim 再比较，三处比较都改了。
- **R-15 用户名预检枚举手机号**
  - 问题：注册时 username 默认等于手机号，预检返回「用户名已占用」，在验码之前就暴露了该号已注册。
  - 修复：
    - username 等于 mobile 时不做预检。
    - 形如手机号的自定义用户名直接拒绝，返回 `AUTH_USERNAME_INVALID`。
    - 验码之后，在事务里再检查占用。
- **R-16 prod-deploy.sh 端口声明**：只有 `ZY_BIND=127.0.0.1` 时才说 5174 只听本机；否则告警，`ss` 发现非本机监听时也告警。
- **PV-P2-2（未修）**：帧印 webhook 在 DB 事务里同步下载预览视频，慢下载会长时间占用事务。预览只有管理员能触发，频率很低；建议后续把下载挪到事务外或队列里。

### P3

已修：
- **R-12 缓存连注**：网关注册 201 后调 `Jdy2ReferralClient::forgetCheck($ticket)`，ticket-check 的 60 秒缓存不再允许同一张票连注多个号。
- **R-13 valid 宽松比较**：改为 `valid === true`。
- **R-14 spool umask**：写 spool 时 umask 设为 0027，文件权限 0640。

未修，记录在案：
- PC 端票据 cookie 从不清除（PR2 P3-2）。
- webhook 的 delivery id 不在签名内（重放已由时间窗加去重表兜住）。
- init-platform-tenant 有 umask 和 eval 写法问题。
- settings PUT 会把未传字段清空。
- 分类接口泄露未上架分类。
- inflight 上限检查不是原子的。
- 本地存储下载经过 PHP，没有用 X-Accel。
- `/auth/sms/register` 不在 nginx 认证限流 map 里（守卫的桶已覆盖）。
- referral 开关关闭时，伙伴端的推广码接口仍可用（会懒生成码）。
- new-lead 可能早于对账补绑就派发。
- REFERRAL 开、PROMO 关时，没有页面展示推广码卡片。

### 复核通过、无问题的项

- 帧印 webhook 用 HMAC 校验原始 body，有时间窗和重放去重。
- 跨伙伴下载成片会被拒绝。
- 成片 URL 有 SSRF 防护（同源签名链接加私网拦截）。
- 模板变量做了清洗。
- 编辑器 return_url 走白名单。
- users-service 不能直连。
- ticket-check 失败时按拒绝处理。
- `AUTH_PUBLIC_SMS_FLOWS` 只能把权限收紧。
- `SMS_FIXED_CODE` 对注册无效。
- 前端没有 v-html。
- 伙伴端和平台端的手机号都做了脱敏。
- 双人复核和审计都在。
- 菜单受开关控制。
- logo 只接受图片，并带 nosniff。
- 所有 Location 头都是相对地址，没有开放重定向。

## 2. 修改的文件

partner-service：
- `app/Modules/Referral/Binding/Ports/RoCentralPort.php`
- `app/Modules/Referral/Binding/BindingEngine.php`
- `app/Modules/Referral/Http/Controllers/PublicController.php`
- `config/referral.php`
- `app/Modules/Promo/Renders/RenderService.php`
- `app/Modules/Promo/Zhenyin/ZhenyinClient.php`
- `app/Modules/Promo/Storage/LocalPromoStorage.php`
- `app/Modules/Promo/Templates/TemplateService.php`
- 新测试：`tests/Modules/Referral/ReferralReviewFixesTest.php`（4 个）、`tests/Modules/Promo/PromoReviewFixesTest.php`（3 个）

网关 overlay：
- `Jdy2PublicAuthFlowGuard.php`
- `Jdy2ReferralClient.php`
- `Jdy2ReferralCapture.php`
- `Jdy2ReferralSpool.php`
- 测试：`Jdy2ReferralCaptureTest.php` 新增 4 个

users-service overlay：
- `Jdy2SmsAuth/SmsAuthService.php`
- 测试：`Jdy2SmsRegisterTest.php` 新增 1 个

vueweb：`src/service/api/jdy2-register.ts`（只改注释）

jianji：`deploy/prod-deploy.sh`

## 3. 部署集成（总控执行）

### 新增 `server/30-partner-promo.sh`

风格同 24 / 25，可以重复跑。用法：
- `--dry-run`：不写任何东西，渲染结果放在 `/tmp/jdy2-mkt-dry-30.*`
- `--zy-secrets=<root 600 json>`：只导入缺少的键，不打印，用完 shred
- `nginx`、`selftest`

各步骤：
1. **jdy2.conf 默认值**：开关全关，`JDY2_REGISTER_MODE=closed`。
2. **partner `.env`**：写 promo 和 referral 的键，另外写 `REFERRAL_USERS_DB`、`REFERRAL_CENTRAL_TZ`。
3. **注册模式三处同值**：网关、users-service 的 `JDY2_REGISTER_MODE`，partner 的 `REFERRAL_REGISTER_MODE`。网关和 users-service 不用 config:cache，改完下一个请求生效。
4. **只读账号列级授权**：见 R-03。
5. **迁移和初始化**：migrate；`partner:referral-score-event-types`；建 `storage/app/promo`。原来有配置缓存才重建。
6. **上传上限**：`JDY2_PROMO_UPLOAD_MB` 超过 20 时，同步改 fpm 池和站点配置，`php-fpm -t` 通过后 reload。
7. **nginx**：
   - `jdy2-promo-zones.conf` 定义 http 级限流：pub 60r/m，file 10r/s。
   - `jdy2-promo-front.inc` 包含：`/r/`；`/api/v1/partner-public/{referral,promo}/`（清掉身份头）；底片上传口 `client_max_body_size`。
   - include 行插入 `jdy2-front.conf` 和 `jdy2-domain.conf`，插入前备份；`nginx -t` 失败就还原。
8. **自检**，最后输出 `JDY2_30_DONE`。

### 其他脚本改动

| 文件 | 改动 |
|---|---|
| `07-cron.sh` | 只追加，标记 `# jdy2-promo: RP`：每分钟跑 `jdy2:referral-spool-flush`，用 flock，用户是 `$RUN_USER`（与 php-fpm 相同） |
| `apply-overlay.sh` | 新增 `promo_referral_selfcheck`：检查 provider 标记、php lint、dump-autoload、中间件已进 api 组、路由存在、flush 命令存在、三处注册模式一致（只告警） |
| `04-fpm-nginx.sh` | `front_locations` 在 inc 存在时输出 include，重渲染不会丢 |
| `jdy2.conf.example` | 追加「服务商推广」段，只写键名 |
| `部署文档.md` | 新增 11h 行 |

顺序：sync-src → apply-overlay → 24 → **30** → 07。
- 开推广码：设 `JDY2_PARTNER_REFERRAL=true`，再把 `JDY2_REGISTER_MODE` 设为 invite_only。
- 开视频：先用 `--zy-secrets` 导入帧印密钥，再设 `JDY2_PARTNER_PROMO_VIDEO_ENABLED=true`，然后重跑 30。

## 4. 测试（开发服务器 /tmp/jdy2-promo-RP 和临时库，跑完已全部清理）

### 单元与全量测试

| 套件 | 结果 |
|---|---|
| partner 全量（不带 .env） | 377 tests，0 failures，11 skipped |
| Referral + Promo（sqlite） | 58 OK |
| MySQL 临时库，`PARTNER_CONCURRENCY=1` | Referral 38 OK（含并发），Promo 20 OK |
| 网关 `Jdy2ReferralCaptureTest` | 21 OK |
| 网关全量 | 304 tests，18 failures，与基线 18 条逐条同名（Dashboard×5、FormDesignerMaintain、Forms×5、MemberMenuGrant×2、SystemApps×4、SystemColumns）；`Jdy2PartnerGatewayTest` 已过 |
| users-service `Jdy2SmsRegister` + `SmsAuth` | 40 OK |
| users-service 全量 | 212 tests，11 failures，全部是基线 |
| `patch-upstream.mjs` | newcube 首次打 134 处、第二遍 0 处；vueweb 首次 306 处、第二遍 0 处 |

### 端到端：46 项全过

覆盖 PR2 原有的 38 项，加上 R-01、R-02、R-03、R-11、R-15 的回归。环境：
- 用 php -S 起真实网关 :18601、users-service :18602（UTC）、partner :18603（Asia/Shanghai），company-service 用假服务 :18604。
- partner 的只读账号用临时账号，只有和 30 脚本相同的列级权限。

场景：
- **A**：扫码 → 落地页（state=ok 且显示服务商名）→ 注册 → 票据 ATTACHED → prelogin → 建企业 → 绑定 ACTIVE、`origin=referral`、票据 BOUND、新 token 可用。这一路同时证明时区和列级授权都对。
- **B**：老用户发码返回 ghost 200，不发短信、注册不了；建企业成功但不绑定，票据 `REJECTED/user_not_new`。
- **C**：过期票据，发码和注册都返回 403 `REGISTER_INVITE_INVALID`。
- **D**：不带票，返回 403 `REGISTER_INVITE_ONLY`。
- **E**：伪造票据（请求体或请求头）返回 403；老入口 `/auth/register`、`/auth/sms/send` 返回 403；C/D/E 都没有建出用户。
- **R-11**：NUL 或空格 scene 返回 4xx，不发短信。
- **R-15**：手机号形式的用户名返回 422 `AUTH_USERNAME_INVALID`。
- **R-02**：注册挂 A 的票据、建企业带 B 的票据，结果归 A，B 的票据保持 NEW。
- **F**：停掉 partner 后注册和建企业都返回 201，spool 里 2 条；partner 还停着时 flush，条目留存且 attempts=2；恢复后（跨过一分钟）flush，spool 清空，绑定补上。
- **G**：
  - closed：带有效票也返回 403，options 显示 closed。
  - open：不带票注册和建企业都成功，不绑定。
  - 同一企业重复 bind 仍返回 bound（幂等）。

### 部署脚本

- `30 --dry-run`：EXIT 0，输出 `JDY2_30_DRYRUN_DONE`；10 个 conf 默认值、partner、网关、users 的键、列级授权 0/16 → 4 条 GRANT、nginx include 插入位置都正确。线上 partner 还没有推广模块，所以待跑迁移为 0，脚本已提示先跑 sync-src。
- 渲染出的 nginx 配置已用临时 nginx 实测，见 R-17。
- `bash -n`：30、07、apply-overlay、04、lib 全部通过。

### 前端

- **vue-tsc**：src 169（≤170）。推广相关文件 0 错。
  - register.vue 第 145 行的 3 条 TS7006 是上游原有的 `validator: (_rule, value, callback)`；补丁 83 只加了一行 import，把它下移了一行，所以**不算本项目新增，没有修**。
  - 比旧基线 168 多出的 1 条在 zh-cn.ts（`platform-manage_ai-rules`），来自其他包的补丁 82。
- **vite build --mode prod**：通过。
- **mobile-h5 build:h5**：通过，产物包含 `pages-invite-index`、`pages-register-index`、`pages-create-company-index`。

### 清理

以下都已删除或停止：
- 临时库 `jdy2_tmp_promo_rp` / `_users` / `_central`
- 临时账号 `jdy2_tmp_rp`、`jdy2_tmp_rp_ro`
- `/tmp/jdy2-promo-RP`、`/tmp/jdy2-mkt-dry-30.*`
- php -S 进程和临时 nginx

线上 nginx 和 php-fpm 保持 active，没有动过。服务器上剩下的 `jdy2_tmp_mkt_me_*` 属于 ME 包，不是本包的。
