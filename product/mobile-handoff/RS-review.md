# RS 复核：短信登录 / 找回密码（SL）+ 手机 H5（H1/H2）

日期 2026-12-08。只读复核，没改代码，没跑改变 git 状态的命令。
服务器上只在 `/tmp/jdy2-rs/` 跑过一个 Guzzle 异常文案的小脚本：目标是 `.invalid` 域名，没发短信，没写库，跑完已删。
读过的线上配置只有键名或非密钥值：users-service `APP_ENV=production`、`SMS_DRIVER=log`、`CACHE_STORE=file`；`APP_KEY` 和 `INTERNAL_SERVICE_TOKEN` 两边都已配；网关 `AUTH_PUBLIC_SMS_FLOWS=off`；`/opt/jdy2/jdy2.conf` 里**没有** `JDY2_PUBLIC_SMS_FLOWS` 这一行。

结论：
- **没有 P0。**
- SL 的核心验码逻辑扎实：随机码、HMAC、按条计次、场景隔离、一次性、ghost 记录防枚举。
- 必须修 2 条 P1：
  - 短信通道异常时，短信宝账号和口令会写进审计表；
  - 部署时公开短信流程会被自动打开。
- 建议修 1 条 P1：单号没有跨验证码的验错上限。
- H5 侧 3 条 P1：微信授权的 state 不校验；附件链接直接 `window.open`；富文本回显没过滤。

---

## P0
无。

## P1

### P1-1 短信通道连不上时，短信宝账号、MD5 口令和完整手机号会写进 `jdy2_sms_auth_logs.detail`

**位置**
- `overlay/newcube/services/users-service/app/Jdy2SmsAuth/SmsAuthService.php:87-90`：`'detail' => $e->getMessage()`
- `SmsAuthAudit.php:35`：截到 255 字后落库

**问题**
上游 `SmsBaoSender` 用 GET 方式，`u` / `p` / `m` / `c` 都放在 query 里。连接失败时 Guzzle 的异常文案会在末尾附上完整 URL（`CurlFactory.php:269-271` 只抹掉 userinfo，不抹 query）。

**实测**（线上 users-service 的 vendor，目标是 `.invalid` 域名），异常文案的前 255 字是：

```
cURL error 6: Could not resolve host: … for http://…/sms?u=demo_user&p=aaaa…(32位)&m=13800138000&c=%E3%80%90…
```

**触发场景**
短信宝超时、DNS 故障、网络抖动。每发一条失败的码就落一行。

**后果**
短信宝 API 口令（MD5 就能直接调用）和明文手机号进入业务库、库备份、导出。这与交接单「手机号只存掩码」的说法不符。

**修法**
- detail 只记 `get_class($e)` 加短信宝状态码，例如从 `RuntimeException` 的 message 里取已知中文，或只记前 40 字；连接类异常写成固定的「通道连接失败」。
- 或者在写库前做 `preg_replace('/([?&](u|p|m|c)=)[^&\s]*/', '$1***', …)`。
- 补一个用例：`Http::fake` 抛 `ConnectionException`，断言 detail 里不含 `p=`、`m=`。

### P1-2 部署时只要填了短信宝账号，上游公开短信流程就会被自动打开，重新暴露「手机号是否注册」

**位置**
- `server/03-backend.sh:82-87`
- `server/apply-overlay.sh:471-476`：`JDY2_PUBLIC_SMS_FLOWS` 为空，且填了 `JDY2_SMS_BAO_USER` / `PASSWORD` 时，自动写 `AUTH_PUBLIC_SMS_FLOWS=on`
- `server/jdy2.conf.example:71-73`：注释写的就是「填了短信宝就 on」
- 线上 `jdy2.conf` 现在没有这一行

**触发场景**
上线短信登录时按 SL 第四节第 1 步填短信宝账号，再跑 03 或 apply-overlay。网关上游的 `/auth/sms/send`（scene 为 register 或 reset_password）、`/auth/register`、`/auth/reset-password` 会全部放开：
- 上游重置密码会回「手机号未注册」，可以批量枚举手机号是否注册；
- 上游重置密码不吊销旧 token，也不清网关缓存；
- 自助注册也一并打开。

**兜底问题**
网关配置的默认值本身也是 on：`overlay/newcube/backend/config/jdy2_guard.php:85`，`env('AUTH_PUBLIC_SMS_FLOWS','on')`。手工新建 `.env` 漏掉这个键时，同样会放开。

**修法**（部署前必须做）
1. 在线上 `/opt/jdy2/jdy2.conf` 写入 `JDY2_PUBLIC_SMS_FLOWS=off`。
2. 03 和 apply-overlay 的自动推断改为空值一律 off，要开必须显式写 on；同时改 `jdy2.conf.example` 的注释。
3. `jdy2_guard.php:85` 的默认值改为 `'off'`。
4. 可选：users-service 的 `JDY2_SMS_RESET_PASSWORD=true` 时，apply-overlay 发现 `AUTH_PUBLIC_SMS_FLOWS=on` 就 warn 或 die，两条找回密码链路不能同时开。

### P1-3 单个手机号没有跨验证码的验错上限，分布式慢速爆破可以累积成功率

**位置**
- `SmsAuthService.php:226-297`：只按单条验证码计次（5 次）和按 IP 计次（60 次每小时）
- `SmsAuthService.php:321-335`：同号每 24 小时 10 条，两个场景合计

**算账**
- 攻击者用 IP 池或 IPv6（见 P2-1）绕过 IP 限制后，对一个号每天最多 10 条码 × 5 次 = **50 次猜测**，命中概率是 50 / 10⁶。
- 持续一年约 **1.8%** 能命中。
- 对 1000 个已知号码并行打，一年期望拿下约 18 个账号。
- 命中 reset 场景就直接改掉密码，命中 login 场景就直接登录。

**代价与可察觉性**
受害人每天会收到 10 条短信，能察觉；但没有任何告警。

**修法**
- 同号滚动 24 小时**验错总数**上限，例如 10 次，两个场景合计，按 mobile 计。超限后对该号的发码和验码统一回 429。
- ghost 号码走同一套计数，不会因此泄露是否注册。
- 审计 `verify/invalid` 按 `mobile_hash` 聚合告警。

## P1（H5，详见下面 H5 小节第 1–3 条）

## P2

### P2-1 IPv6 下 IP 频控形同虚设
**位置**：网关 `Jdy2SmsAuthController.php:82` 取的 `$request->ip()`；users-service `SmsAuthService.php:310-319`、`229`；nginx `04-fpm-nginx.sh:113-116`（`$binary_remote_addr`）。三处都按完整地址分桶。
**问题**：站点监听了 `[::]:443`，一个 /64 段就有 2⁶⁴ 个地址。
**修法**：IPv6 按 /64 归一后再分桶，users-service 和 nginx 都要改；nginx 可用 map 截取前 4 段。

### P2-2 针对单个号码的拒绝服务
**位置**：`SmsAuthService.php:344`（新码作废旧码）、`331`（日上限按号码计）。
**问题**：攻击者每 60 秒给受害人发一次码，或连错 5 次，就能让受害人手上的码一直失效；打满 10 条后，受害人 24 小时内不能用短信登录或重置。
**修法**：可以接受，但应在审计里告警。中期加人机校验（交接单第三节第 1 条，本包没做），只在发码前校验。

### P2-3 短信轰炸和费用消耗没有人机校验兜底
**问题**：已注册号码每天最多 10 条（未注册号码不真发，这点好）。分布式 IP 打已知号码列表时，费用和骚扰会随号码数线性放大。
**修法**：同 P2-2，加图形或滑块校验；同时设全站每小时发码总量熔断，例如超过阈值就自动关闭通道并告警。

### P2-4 短信宝走明文 HTTP
**位置**：上游 `users-service/config/sms.php:24`，默认 `http://api.smsbao.com/sms`。
**问题**：MD5 口令和验证码明文经过公网。
**修法**：03 在填了短信宝账号时写 `SMS_BAO_ENDPOINT=https://api.smsbao.com/sms`。

### P2-5 短信登录让平台管理员账号变成「只凭短信」就能登录或重置
**位置**：`SmsAuthService.php:151-191`、`200-219`。
**问题**：对平台企业（company 1）及运营账号来说，SIM 卡被换、短信被截获就能直接拿到平台权限。
**修法**：配置项 `JDY2_SMS_LOGIN_EXCLUDE_COMPANIES=1`；或者平台企业不放进票据的 `company_ids`，并且拒绝重置平台管理员密码（让他们走人工流程）。

### P2-6 部署缺口
1. 迁移 `2026_12_10_300001` 没有加进 `apply-overlay.sh:639-649` 的 `partner_migrate`。单独叠 overlay 时不会建表，开关打开后发码会 500。按 SL 的建议补上。
2. users-service 的 `composer dump-autoload` 和 `optimize:clear` 只在配置了 `JDY2_BRIDGE_INTERNAL_TOKEN` 时才执行（`apply-overlay.sh:349-353`），而线上桥是跳过的。PSR-4 回退一般能加载新类，但建议改成无条件执行。
3. `JDY2_SMS_LOGIN` 和 `JDY2_SMS_RESET_PASSWORD` 没有接到 jdy2.conf。线上要手改 users `.env`，03 不会覆盖它们。建议接上，默认 false。

### P2-7 票据取用不是原子操作，可以并发重放
**位置**：`SmsAuthService.php:155`。`Cache::pull` 在 file store 上是先 get 再 forget。
**问题**：同一张票据并发两次请求可以签出两个 token，但都是同一个人、同一家企业，不会越权。
**修法**：可选，改成 `Cache::lock` 包住，或者先 `forget` 成功再继续。

### P2-8 重置密码不清密码错误锁（Z-033），也不解除微信绑定
**问题**：被别人绑了微信的账号，重置密码后对方仍能用公众号或扫码登录。
**修法**：重置后可选择清 `jdy2:login-fail:*` 键；在交接单里注明微信绑定不受影响。

### P2-9 H5 修改密码页发码会 401（功能问题）
**位置**：`mobile-h5/api/auth.js:106-113`，`sendSms` 带了 `skipAuth: true`，而上游 change_password 场景要求 Bearer。
**修法**：去掉 `skipAuth`。

### P2-10 nginx `jdy2_sms` 限速对办公室共用出口不友好
**问题**：一次登录要调 code、companies、login 三次。按每 IP 每分钟 10 次、突发 5 次算，同一出口约 3 个人同时登录就会出现 429。
**修法**：`JDY2_RL_SMS` 调到 30r/m，或者 companies 和 login 不计入这个限速区（只限 `/auth/sms/code`）。

---

## H5（mobile-h5 / server/29-mobile-h5.sh）

### P1-H1 公众号 OAuth 回调不校验 state：登录 CSRF，可以把攻击者的微信绑到受害人账号上
**位置**：
- `mobile-h5/App.vue:113`：`state: oa_${Date.now()}`，生成了但没有保存；
- `pages/login/wechat-callback.vue:50-66`、`102-135`：只取 code；
- 上游 oa-login / oa-bindlogin 也不校验 state。

**触发场景**
1. 攻击者用自己未绑定的微信授权，拿到 code。
2. 把 `https://域名/m/?cid=X&code=<攻击者的code>#/pages/login/wechat-callback` 发给受害人。
3. 回调页是公开页，而且不检查 `WECHAT_OA_LOGIN` 开关，直接进入「请输入手机号和密码绑定」。
4. 受害人输入密码后，攻击者的 openid 就绑到了受害人账号，之后攻击者可以静默登录。

**前提**：该企业配置了公众号。

**修法**
- 前端：state 用随机值，存在 sessionStorage，回调时比对；开关关闭时回调页直接跳回登录页。
- 后端：oa-login 校验 authorize-url 下发的 state，并一次性消费（参照 company-service 的 `confirmByState`）。

### P1-H2 附件「预览」直接用 `window.open` 打开表单里存的 URL
**位置**：`pages/runtime/form/components/fields/RuntimeUploadField.vue:192`；`utils/field/upload-field.js:85` 对 url 原样透传。

**触发场景**
提交者（包括公开表单的匿名填写者，前提是后端不重算 url）把附件 url 写成 `javascript:…` 或外域地址。查看者一点：
- `javascript:` 在同源的 about:blank 里执行，可以读 localStorage 里的 `auth_token`（PC 与 H5 同源，PC 的 token 也会丢）；
- 外域地址没有 noopener，可以做反向标签页劫持。

**修法**
- 前端只放行 `https:`、`http:`、`blob:`，且限同源或 OSS 域名，并加 `'noopener,noreferrer'`；
- 后端保存附件字段时按 file_id 重算 url。

### P1-H3 富文本只读回显直接 `editor.setHtml`，没有先过滤（待在测试企业实测）
**位置**：`RuntimeRichTextField.vue:16-21`、`RuntimeRichTextWangEditor.vue:101`。
**问题**：wangEditor 5 的视频节点或链接在 setHtml 时可能保留 iframe 的 srcdoc 或 `javascript:` 链接。这一点本地没有依赖源码，未能核实，需要实测。
**修法**：setHtml 前先过 DOMPurify：禁 iframe，或只白名单视频域名；href / src 只允许 http(s)、`data:image`、blob。PC 端同样处理。

### P2（H5）
1. **没有强制执行的 CSP**：`04-fpm-nginx.sh:75,147` 只是 Report-Only，还带 unsafe-inline 和 unsafe-eval；29 引用的就是这份。建议给 /m/ 单独配一个强制执行的 CSP：`script-src 'self'` 加内联脚本的哈希，`connect-src 'self'`，`frame-src 'none'`，`object-src 'none'`，`base-uri 'self'`，再加 `Permissions-Policy: camera=(self)`。
2. **安全头文件缺失时只 warn 不中止**：`29-mobile-h5.sh:84-85`。location 里自己写了 add_header 后，server 级的头不会继承，/m/ 会少 X-Frame-Options 和 nosniff。建议改成 die。
3. **`location = /m { return 301 /m/; }` 输出的是绝对 Location**：`29-mobile-h5.sh:92`。它取 Host 头，入口机转发时可能变成 `:5174`。建议在这个 location 里加 `absolute_redirect off;`。
4. **依赖安装和构建都以 root 运行**：`29-mobile-h5.sh:48,55`。`npm ci` 以 root 跑了 988 个包的 install 脚本。建议加 `--ignore-scripts`，先在 /tmp 验证能否构建；构建改用低权限用户。
5. **产物检查不够**：`29-mobile-h5.sh:57-69` 没有复核 `static/h5/` 已删除；`dist_secret_scan`（`lib.sh:278`）只比对 jdy2.conf 和 vueweb `.env` 里的值。建议加 `[[ ! -e dist.new/static/h5 ]] || die`，再加关键字粗扫（AppSecret 等）。源码已 grep 过，没有明文密钥。
6. **nginx 回滚的边界**：`29-mobile-h5.sh:139-145`。如果 include 行原来就在、inc 是本次新建的，`nginx -t` 失败时会删掉 inc，留下一个悬空的 include。建议改用 `trap ERR` 统一回滚，失败时写一个占位 inc。
7. **04 / 13 重新渲染会冲掉 include 行，导致 /m/ 404**：`04-fpm-nginx.sh:345-346,549`。按 H1 的建议在 04 里加 `MH_INC`，13 也一起确认。
8. **请求层会给 http 开头的绝对地址也带 Authorization**：`utils/core/request.js:86-91`。目前所有调用方都是同源，不可利用；建议加固为只向同源发 token。
9. **扫码结果不限制来源域**：`utils/mp/scan.js:32-35`。任意域名的 `…#/pages/...` 都会被转成站内路由。只走 `uni.navigateTo`，不会对 location 赋值，也不执行 `javascript:`，所以不算开放重定向。建议要求 origin 等于 `location.origin`。
10. **带不同 `?cid=` 的链接会强制登出**：`router/guard.js:205-209`。会直接 `clearAuth()`，而且旧 token 没有在服务端作废。建议先弹窗确认，确认后调用 `logout(oldToken)`。
11. **`wechat_bind_ticket` 存在 localStorage**：`wechat-callback.vue:135`。建议改存 sessionStorage，用完即删。
12. **问卷登录回跳丢失**（功能问题）：`pages/survey/fill.vue:504` 的回跳地址会被公开页逻辑丢掉，登录后回不到问卷。

---

## 复核过、没发现问题的部分

**短信链路（SL）**
- **验证码**：
  - 6 位，`random_int`，只存 HMAC（APP_KEY 已配），hash 里带上场景和号码；
  - 有效期 5 分钟，错误次数上限 5 次，两者都只能往严调（`config` 和 `ttl()` / `maxAttempts()` 双重钳制）；
  - 错满作废，作废后输入正确码也不通过；
  - 新码作废同场景旧码；一次性（`used_at` 加 `lockForUpdate`）。
- **跨场景复用**：hash 和查询都按 scene 隔离，登录码不能拿去重置。
- **固定验证码**：本链路不读 `SMS_FIXED_CODE`，任何配置组合下都不会生效。上游链路方面：production 环境或非 log 驱动时，B 包已把固定码清空；任一短信功能打开时，本包 Provider 也会清空；03 每次都写 `SMS_FIXED_CODE=""`。剩下的唯一组合是「非 production + log 驱动 + 两个开关都关 + 手工填固定码 + 公开流程 on」，线上不满足。
- **防枚举**：
  - 未注册号码落 ghost 行，响应文案逐字相同；
  - 冷却、日上限、IP 上限、验错计数的序列与已注册号码一致；
  - 发短信放在响应之后：线上 users-service 由 php-fpm（`jdy2-users.conf`）提供，Symfony `send()` 会调用 `fastcgi_finish_request`，计时上看不出差别；
  - companies 接口必须先验码通过；
  - 审计表只存掩码和 HMAC（P1-1 的 detail 字段除外）；应用日志只记掩码。
- **选企业**：
  - 票据 48 位随机，存储时用 sha256 作键；
  - 票据里固定了 `user_id` 和 `company_ids`（只含 active 企业），登录时再校验手机号是否一致；
  - `issueCompanySessionToken` → `resolveLoginMembership` 会重新检查成员关系和企业状态；
  - 结论：不能借票据进入不属于自己的企业。
- **client**：只允许 `passwordAuthClients`（pc、h5，加上补丁放行的 miniprogram），token 名为 `auth:<client>`，与密码登录一致。
- **重置后吊销**：
  - 在事务里改密码并删除该用户的全部 Sanctum token；
  - users-service 调网关 `internal/jdy2/auth-cache/revoke`，网关转发层再执行一次 `AuthMeCache::revokeUser`；
  - `revoked_user_id` 已从响应中去掉；
  - 密码经 User 模型的 `hashed` cast 存储。
- **来源 IP**：
  - 网关以 `$request->ip()`（trustProxies 只信任本机）覆盖 `X-Jdy2-Client-Ip`，客户端自带的同名头不会转发下去；
  - 网关的全局出站中间件会给发往 users 的请求带上内部口令；
  - users-service 只在请求来自本机且口令正确时才采信这个头（线上两边口令都已配）。
- **与上游 `/auth/sms/send` 和 `AUTH_PUBLIC_SMS_FLOWS` 的关系**：新接口路径独立，不受该开关影响（符合设计）；上游三条路由仍由 Guard 管控。风险只在部署推断上，见 P1-2。
- **网关转发**：只转发白名单字段，密码不 trim，users-service 不可达时回 503，`Retry-After` 原样透传。
- **前端**：
  - PC 短信登录组件和 H5 登录页没有 v-html；
  - 票据只放在内存里；
  - 「记住账号」只存手机号；
  - 开关取不到时按全关处理。

**H5**
- AI 问数流式输出：markdown 先转成节点树再用 `{{ }}` 渲染，没有 v-html；fetch 请求同源。
- 报告和二维码下载都通过请求头拿 blob，token 不出现在 URL 里。
- 仪表盘 SVG 做了 `escapeXml`，并以 data:image 的方式显示。
- 消息详情只用文本插值；登录回跳只接受站内路径（`uni.reLaunch`）。
- 公开问卷在未登录时不带 token。
- localStorage 的 key 与 PC 不冲突。
- nginx 的 alias 在 location 和目标两侧都带尾斜杠，`^~` 前缀匹配，没有路径穿越。
- 缓存策略：index.html 和 app-config.js 为 no-cache；assets 为 immutable，并且 include 了安全头。
- include 的插入方式：只插一行，已存在则跳过，插入前有备份；产物切换是原子的。
- rm 的路径变量都来自 lib.sh 的常量，脚本开了 `set -u` 并用了 `guard_path`。
- `app-config.js`：地址键为空，开关全关，不含口令，只有 root 能改。
