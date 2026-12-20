# XS 交接单：短信登录 + 手机 H5 复核修复（对应 RS-review.md）

日期 2026-12-08。修了 RS 的全部 P1（P1-1、P1-2、P1-3、P1-H1、P1-H2、P1-H3），以及指定的 P2。其余 P2 在第三节逐条写明「接受 / 后续」。

边界：
- 只改了短信登录、mobile-h5 相关文件，以及 server/03、04、29、apply-overlay.sh 的短信段和 jdy2.conf.example。
- AI 生成相关文件（ai-service、page-service、server/08、22）和应用市场文件一个没碰。
- `jdy2_guard.php`、`jdy2.conf.example` 里同时有 XA 的在制改动，本包只改了各自的短信那一段，没动 XA 的段落。
- 没执行任何改变 git 状态的命令。
- 服务器上只用了 `/tmp/jdy2-xs/` 和临时库 `jdy2_tmp_xs`，两者都已删除。没动 /opt/jdy2 和 /etc，没重启服务，没写线上库，没跑 server/*.sh 的写操作，没发真实短信，没读出或打印任何密钥。

## 一、做了什么（逐条对应 RS 编号）

### P1-1 审计表和日志不再出现短信通道口令、账号、请求地址、完整手机号

**users-service `SmsAuthAudit`**
- 新增 `describeFailure()`：异常只转成分类码落库。
  - `channel_connect_failed:<类名>`：通道连不上
  - `channel_http_error:<状态码>`：通道回了非 2xx
  - `channel_rejected:<短信宝固定中文文案>`：只放行白名单里的固定文案
  - `validation:<字段>`：上游账号状态校验没过
  - `error:<类名>`：其它
- 新增 `sanitize()` 兜底：`detail` 落库前一律再过一遍。
  - 整段 URL 换成 `[url]`；
  - `u= / p= / m= / c= / password= / token=` 等置 `***`；
  - 11 位手机号只留前 3 后 4；
  - 32 位以上十六进制串（MD5 口令）换成 `[hex]`。
- `audit_write_failed` 只记类名和 SQLSTATE，不再记带 SQL 和绑定值的异常文案。

**`SmsAuthService` 里所有写日志 / 审计的地方**
- `deliver/failed`、`login/refused` 改用 `describeFailure()`；
- `prune_failed` 只记类名。

**网关 `Jdy2SmsAuthController`**
- `users_unreachable` 只记异常类名。原先记的文案里带完整的内部请求地址。

**上游 `SmsBaoSender`**
- 短信登录复用这个发送器。它在 HTTP 失败、短信宝拒绝时会把完整手机号写进应用日志。
- 补丁 `overlay/patches.d/27-sms-auth.mjs` 新增一处：两处 `'mobile' => $mobile` 改成只留前 3 后 4，marker 为 `jdy2-sl: mask mobile`。
- `apply-overlay.sh` 的自检要求这个 marker 恰好出现 2 处。

**SL 新代码里写日志 / 审计的地方已逐个查过**
- `SmsAuthAudit::log` 的应用日志本来只记掩码、IP、结果，不含 `detail`；
- 控制器、Provider 不写日志；
- 网关守卫只记路径和 IP。

### P1-2 公开短信流程不再被自动打开

- `server/jdy2.conf.example`：写成 `JDY2_PUBLIC_SMS_FLOWS=off`，注释改为「不写也是 off」。
- `server/03-backend.sh`、`server/apply-overlay.sh`：
  - 推断改为 `${JDY2_PUBLIC_SMS_FLOWS:-off}`，没写就是 off。填了短信宝也不再自动开 on。
  - 值为 on 时告警（部署自检）。
- `apply-overlay.sh` 新增 `sms_auth_write_env`（RS P1-2 第 4 条）：网关为 on，同时 users-service 的 `JDY2_SMS_RESET_PASSWORD=true` 时，再告警一次，提示两条找回密码链路不能同时开。
- 网关 `config/jdy2_guard.php`：默认值改为 off，只认显式的 `on / true / 1 / yes`。
- 网关 `Jdy2PublicAuthFlowGuard`：配置键缺失时也按关处理。

### P1-3 同号 24 小时验错总上限

- 新配置 `JDY2_SMS_MOBILE_VERIFY_DAILY_MAX`，默认 10，写在 users-service `.env`。
- 计数口径：同一手机号滚动 24 小时内，两个场景合计、跨验证码累计的 `failed_attempts`。数据来自 `jdy2_sms_auth_codes` 表，不依赖缓存，`optimize:clear` 清不掉。
- 到上限后：
  - 作废该号所有未用的码；
  - 写审计 `verify/mobile_locked_now`，应用日志写 `jdy2_sms_auth.mobile_locked`（掩码 + mobile_hash，便于聚合告警）；
  - 之后 24 小时内，发码和验码都回 429 `SMS_MOBILE_LOCKED`「该手机号验证码错误次数过多，已暂停短信验证 24 小时，请稍后再试或使用密码登录」，带 `retry_after`；
  - 冻结期内即使拿着正确的码也不认。
- 未注册号码的 ghost 记录走同一套计数，表现逐字相同，不泄露是否注册。
- 前端不用改：PC 和 H5 对未知错误码直接显示 `message`，倒计时只对 `SMS_TOO_FREQUENT` 生效。

### P1-H1 公众号回调校验 state

- `utils/core/h5-url.js` 新增 `createOAuthState`、`getOAuthStateFromUrl`、`consumeOAuthState`：
  - state 是 16 字节 `crypto.getRandomValues` 随机数，存 sessionStorage，有效 10 分钟；
  - 回调时比对，用过即删，比较为定长比较。
- `App.vue` 发起授权时用这个 state，替换原来的 `oa_${Date.now()}`。
- `pages/login/wechat-callback.vue`：
  - `WECHAT_OA_LOGIN` 开关关着时，直接回账号登录，不处理 code；
  - state 不一致、没有或已过期时，提示「授权已失效或不是从本页面发起」，不拿 code 去登录或绑定。

### P1-H2 URL 协议白名单

- 新文件 `mobile-h5/utils/core/safe-url.js`，规则与 PC 的 `jdy2-safe-url.ts` 一致：
  - `isSafeUrl` / `safeUrl`：只放行 http、https 和同源相对路径；blob 要调用方显式放行；拒绝 `//host`、`/\host`、`javascript:`、`data:`、`vbscript:`。
  - `safeOpen`：一律带 `noopener,noreferrer`，被拦截时提示「链接地址不安全，已拦截」。
  - `safeAssignLocation`：可限定主机，且只认 https。
  - `isSameSiteUrl`：判断是否本站地址。
- 接入点：

| 位置 | 改动 |
|---|---|
| `RuntimeUploadField.vue` 附件「预览」 | `safeOpen`；图片预览在 H5 下也过 `safeUrl` |
| `App.vue` 跳微信授权页 | `safeAssignLocation(url, {hosts: ['open.weixin.qq.com']})` |
| `utils/ui/h5-download.js` 的 `<a href>` | 只认 blob / http(s) / 相对路径，`rel` 改为 `noopener noreferrer` |
| `utils/core/pc-web-url.js` | 改用同一份白名单 |
| `utils/mp/scan.js` 扫码结果 | `#/pages/...` 链接要求源与本站一致，路径只认 `/pages/...`（同时修了 H5-P2-9） |

- 已全量 grep 过：H5 里没有别的 `window.open`、`location` 赋值或动态 `href`。`scan.js` 的 `innerHTML` 是固定模板，`avatar.js` 等处的 `img.src` 不会执行脚本。

### P1-H3 富文本过滤

- `safe-url.js` 的 `sanitizeRichHtml()`：
  - **H5**：用 DOMPurify。
    - 禁用标签：script、iframe、frame、object、embed、form、表单控件、base、meta、link、style、svg、math、template；
    - 禁用属性：srcdoc、formaction、action，以及事件属性；
    - 地址只认 http(s)、mailto、tel、blob、`data:image|video|audio` 和相对路径；
    - 保留 wangEditor 的 `data-w-e-*` 属性；
    - 过滤后如果仍残留危险标签或协议，再走一遍正则清理（双保险）。
  - **小程序**：没有 DOM，走保守的正则清理。
  - 内容不可疑时原样返回，所以编辑器的 v-model 不会来回触发更新。
- 接入点：
  - `RuntimeRichTextWangEditor.vue`：v-model 初值、`handleCreated`、`setHtml` 三处；
  - `RuntimeRichTextField.vue`：小程序的 `<rich-text :nodes>` 和 `editorCtx.setContents`。
- 已全量 grep 过：H5 没有 v-html，`rich-text` 只有这一处。
- 依赖：`mobile-h5/cli/package.json` 和根目录 `package.json`（给 HBuilderX 用）都加了 `dompurify` 3.2.6。版本与 vueweb 相同，两份锁文件已同步更新，diff 只多出 dompurify 和它的可选依赖 `@types/trusted-types`。
- DOMPurify 只在 `#ifdef H5` 里 import，不进小程序包。

### 指定修的 P2

| RS 编号 | 改动 |
|---|---|
| P2-1 IPv6 /64 | users-service `SmsAuthService::ipBucket()`：IPv6 取前 64 位，IPv4 映射地址（`::ffff:`）按 IPv4 处理；发码和验错两处 IP 频控都改用它。nginx：`04-fpm-nginx.sh` 新增 `map $remote_addr $jdy2_rl_ip`，四个限速 / 限连接的键都从 `$binary_remote_addr` 换成它 |
| P2-6.1 迁移 | `apply-overlay.sh` 新增 `sms_auth_migrate`，在 `partner_migrate` 之后调用：跑 `2026_12_10_300001`（幂等）、权限归位；结构性自检两边 Provider、两条路由、掩码补丁 |
| P2-6.2 自动加载 | 无需改：`do_backend_audit` 第 2 步的 `refresh_app` 已对 users-service 无条件执行 `composer dump-autoload` 和 `optimize:clear`，`sms_auth_migrate` 在它之后 |
| P2-6.3 开关接到 jdy2.conf | `JDY2_SMS_LOGIN`、`JDY2_SMS_RESET_PASSWORD` 由 03 和 apply-overlay 写进 users `.env`。jdy2.conf 写了才写，只接受 true / false；不写就保留 `.env` 现有值（代码默认 false） |
| P2-5 平台管理员只凭短信（建议项，改动小，已做） | 新配置 `JDY2_SMS_LOGIN_EXCLUDE_COMPANIES`，默认 `1`，写成空串表示不排除。短信登录的企业列表和票据都去掉这些企业；这些企业的成员（任何状态）用短信找回密码时，在验码通过之后回 403 `SMS_RESET_NOT_ALLOWED`「该账号不支持短信找回密码，请联系平台管理员重置」，验码通过后才提示，所以不能用来探测号码 |
| P2-9 H5 修改密码页发码 401 | `api/auth.js` 的 `sendSms` 去掉 `skipAuth`，改为带登录态，scene 固定为 `change_password` |
| P2-10 限速对办公室出口不友好（顺手做了） | nginx 的 `jdy2_sms` 区只数 `POST /auth/sms/(code\|send\|reset-password)`，不再数 companies、login。撞码防护由 users-service 的同 IP 每小时验错上限和同号 24 小时验错上限负责 |
| H5-P2-1 CSP | 见下方 |
| H5-P2-2 | `29-mobile-h5.sh` 缺 `jdy2-sec-headers.inc` 时直接 die，不写 nginx |
| H5-P2-3 | `location = /m { absolute_redirect off; return 301 /m/; }`，实测 `Location: /m/` |
| H5-P2-4 | 不再以 root 构建，见下方 |
| H5-P2-5（部分） | 产物里还有 `static/h5/` 时 die |
| H5-P2-6 | `nginx -t` 失败时：如果 include 行原来就在，留空占位 inc，不删，避免悬空 include 让 nginx 整体起不来 |
| H5-P2-7 | `04-fpm-nginx.sh` 的 `front_locations` 照 `PG_INC` 加了 `MH_INC`：有 `jdy2-mobile-front.inc` 就输出 include，放在 /pg/ 前面，front 和 domain 两个 server 都会输出。13 经由 04 渲染，同样保留。29 的头部注释已同步 |
| H5-P2-11 | 微信绑定凭证改存 sessionStorage，用完即删；顺手清掉旧版本留在 localStorage 里的那份 |

**H5-P2-1 CSP 的具体做法**
- `/m/` 单独发三类头：
  - **强制执行**的 `Content-Security-Policy: object-src 'none'; base-uri 'self'; form-action 'self'`：H5 不用插件、不改 base、不提交表单，零风险；
  - **只报告**的目标策略：`default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob: https:; media-src 'self' blob: https:; connect-src 'self'; frame-src 'none'; object-src 'none'; base-uri 'self'; form-action 'self' …`；
  - `Permissions-Policy: camera=(self), geolocation=(self), microphone=(), payment=(), usb=()`。
- 为了能做到 `script-src 'self'`，`mobile-h5/index.html` 删掉了唯一一段内联脚本（兜底的 `window.__APP_CONFIG__ = …`；`config.js` 本来就处理了 `__APP_CONFIG__` 不存在的情况）。产物 index.html 里只剩两个外链 script。
- 全站那条宽松的 Report-Only（来自 `jdy2-sec-headers.inc`）照样会发，两条各自报告。
- 只报告的那条什么时候转强制，见第三节。

**H5-P2-4 构建不再用 root**
- 29 把源码拷进 `/opt/jdy2/mobile-h5-build/src`，交给系统用户 `jdy2-build`：不能登录，第一次跑时自动 `useradd --system`。
- `npm ci` 和 `uni build` 都用 `runuser -u jdy2-build -- env -i …` 运行，HOME 和 npm 缓存都指向它自己的目录。
- 产物由 root 拷回 `dist.new`，并 `chown root`。
- `cli/node_modules` 留在工作目录，锁文件没变就不重装。
- **没加 `--ignore-scripts`**：uni、esbuild、vue-demi 等依赖的安装脚本没逐个验证。现在的做法是让这些脚本以无权限用户身份跑，碰不到 jdy2.conf 和各服务的 `.env`。

## 二、怎么验证（已做）

服务器 `/tmp/jdy2-xs/` 的准备：
- newcube、vueweb 都取 `git archive HEAD`；
- vendor 和 node_modules 从现网目录 `cp -a`，原目录没动；
- composer 补装 dev 依赖；
- 叠上本地完整 overlay（含其它包的在制文件）。

结果：
- **补丁**：`patch-upstream.mjs --newcube` 第一遍新打 133 处，其中 `SmsBaoSender.php` 2 处；第二遍新打 0 处、已打过 133 处。`--vueweb` 退出码 0。
- **users-service `Jdy2SmsAuthTest`**：OK（30 tests, 227 assertions）。
  - sqlite 连跑 3 遍；
  - MySQL 8 临时库 `jdy2_tmp_xs` 跑 2 遍；
  - 临时库已 DROP。
- **新增的 6 个用例**：
  - 通道连不上时，审计和应用日志里不含口令、账号、`sms.test`、`p=`、`m=`、完整手机号，detail 为 `channel_connect_failed:*`；
  - 通道回 500 时，上游日志里的手机号是掩码；
  - `sanitize` 能去掉 URL、口令和手机号；
  - 同号验错到上限：注册号和未注册号的响应序列逐字相同，第 N+1 次回 429 `SMS_MOBILE_LOCKED`，发码也被拒，冻结期内正确的码也不认，24 小时后恢复；
  - IPv6 同一个 /64 共用 IP 上限，`::ffff:` 映射地址按 IPv4；
  - 平台企业不出现在短信登录的企业列表里，选它回 `AUTH_NOT_IN_COMPANY`，平台成员短信重置回 403 且密码不变。
- **users-service 全量**：202 tests，11 个失败。数量与 SL 基线相同（196 tests / 11 失败），失败的全是上游老用例（AuthAccountLogin、AuthFlow、AuthRegister、UserImport、UserProvision×2、UserUpdateMobile、WechatMemberBind×3、WechatOpenid），没有 Jdy2 用例。
- **网关 `Jdy2SmsAuthGatewayTest`**：OK（10 tests，含新增的「`AUTH_PUBLIC_SMS_FLOWS` 不写就是 off、配置键缺失时守卫也关」）。
- **网关全量**：281 tests，18 个失败，与基线的 18 个逐条同名（DashboardRuntimeQuery×5、FormDesignerMaintain、FormsGateway×5、MemberMenuGrant×2、SystemApps×4、SystemColumns）。
  - 上游的 `AuthSmsSendAuthorizationForwardTest` 仍然通过：上游 TestCase 的启动顺序不挂 overlay 守卫，所以默认值改成 off 不影响它。
- **nginx**：私有 nginx（`/tmp/jdy2-xs/ngx`，127.0.0.1:18576）加载 04 渲染出的 `jdy2-00-security.conf`、`jdy2-sec-front.inc` 和 29 生成的 `/m/` inc：
  - `nginx -t` 通过；
  - 用 realip 改写来源地址验证分桶：`2001:db8:1:2::a`、`2001:db8:1:2:ffff::1`、`2001:db8:1:2:abcd:1:2:3` 都落到 `2001:db8:1:2::/64`；`2001:db8::5` 落到 `2001:db8::/64c`；IPv4 和 `::ffff:` 按原地址；
  - `/m` 的 `Location` 是 `/m/`；
  - `/m/` 的响应头里，强制 CSP、Report-Only、Permissions-Policy、nosniff、frame-ancestors 都在；
  - 测完已停。
- **29 的非 root 构建**：把 29 的 0) 到 2) 段原样抠出来跑。因为不能建用户，用 `nobody` 代替 `jdy2-build`。npm ci 和 uni build 成功（约 75 秒），工作目录全部属于 nobody，产物属于 root，`static/h5` 已删。
- **前端构建**：
  - mobile-h5 `build:h5` 和 `build:mp` 都通过。H5 的 index.html 没有内联脚本；DOMPurify 在 H5 主包里，小程序产物里没有；小程序包仍是 3.5M。小程序构建有一条 Circular chunk 警告，H1 的构建日志里就有。
  - vueweb（干净上游 + 完整 overlay）`vite build --mode prod` 通过。
- **`safe-url.js` 用 node 跑过用例**：
  - `javascript:`、`JaVa\nScript:`、`data:`、`//evil`、`/\evil`、`vbscript:` 都被拒；
  - http(s)、相对路径放行，blob 只在显式放行时通过；
  - `isSameSiteUrl` 能拒绝 `ex.com.evil.com` 和 `user@ex.com`；
  - 富文本用例的事件属性、`javascript:` 链接、iframe/srcdoc、script 都被清掉，data:image 保留，普通内容原样返回。
- shell：`bash -n` 03、04、29、apply-overlay 都通过。

## 三、与要求不一致 / 接受 / 后续

**P1 的后端部分**
- P1-H1 后端：users-service 上游的 oa-login / oa-bindlogin 本身不校验 state，属于上游公众号登录，不在本包边界。前端已校验。
- 后续建议：oa-login 校验 authorize-url 下发的 state 并一次性消费，参照 company-service 的 `confirmByState`。

**RS 的 P2，逐条**

| 编号 | 结论 | 理由 |
|---|---|---|
| P2-2 单号拒绝服务 | 接受 | 攻击者能让某个号码 24 小时用不了短信登录 / 找回：本包的验错冻结也会被这样利用，原有的日上限本来就可以。密码登录不受影响，冻结时有 `jdy2_sms_auth.mobile_locked` 告警日志可查。中期靠人机校验缓解 |
| P2-3 人机校验、全站熔断 | 后续 | 人机校验要选型（自建图形码或第三方滑块）并改 PC 和 H5 两套前端，超出本包范围。建议在 `/auth/sms/code` 前加独立的校验接口，只在发码前校验。全站熔断建议按「每小时发码总量超阈值就把通道判为未开通并告警」实现，阈值要等上线后看实际量再定。未注册号码不真发短信，费用只会随已注册号码线性增长 |
| P2-4 短信宝明文 http | 后续 | 03 写 `SMS_BAO_ENDPOINT=https://api.smsbao.com/sms` 需要先用真实账号确认 https 端点可用、返回码一致；本包不能发真实短信，没法验证。开通短信宝时一并改 |
| P2-5 平台管理员只凭短信登录 | 已做 | 见第一节 |
| P2-7 票据取用非原子 | 后续 | 并发重放只能签出同一个人、同一家企业的第二个 token，不越权。改成 `Cache::lock` 包住的工作量小，下次动这块时做 |
| P2-8 重置不清密码锁，也不解绑微信 | 后续 | 重置密码不解除微信绑定：被别人绑了微信的账号，重置后对方仍能用扫码或公众号登录，需要由企业管理员在成员管理里解绑。清 `jdy2:login-fail:*` 要跨网关缓存，留到后续 |
| H5-P2-1 CSP 转强制 | 后续 | 目前只强制了零风险的 object-src、base-uri、form-action。目标策略先只报告：用测试企业在微信内置浏览器和 iOS Safari 走查，确认控制台没有违规（重点看 vue-i18n 和 uni 运行时是否用 eval，富文本里的外链图片和视频），再把 Report-Only 那条改名为 Content-Security-Policy |
| H5-P2-4 `--ignore-scripts` | 后续 | 已改成无权限用户构建。要不要加 `--ignore-scripts`，需要逐个验证 uni、esbuild、vue-demi 的安装脚本 |
| H5-P2-5 关键字粗扫 | 后续 | `static/h5` 检查已加；AppSecret 等关键字的粗扫容易误报，先不加 |
| H5-P2-8 token 只发同源 | 后续 | 小程序的所有请求都是绝对地址（`MP_API_ORIGIN` 和 crontab），要按配置的接口源白名单判断，改 `request.js` 会影响全部请求。当前所有调用方同源或指向配置的源，不可利用 |
| H5-P2-10 换 cid 强制登出 | 后续 | 交互问题：先弹窗确认，再 `logout(oldToken)`，留给 H2 |
| H5-P2-12 问卷登录回跳 | 后续 | 功能问题，属于 H2 的问卷页 |

**其它**
- `hotfix-audit-2026-12.sh` 里有一份自己的 `jdy2_sec_render`（仍按 `$binary_remote_addr` 分桶），不在本包边界。如果再跑它，会把 `jdy2-00-security.conf` 写回旧版（不报错，只是 IPv6 回到按整个地址分桶）；之后再跑一次 04 即可。
- 原「H5-P2-9 扫码限源」已并入 P1-H2 修掉。

## 四、需要总控配合

**部署（行为默认不变，短信功能仍关）**
1. **线上 `/opt/jdy2/jdy2.conf` 写一行 `JDY2_PUBLIC_SMS_FLOWS=off`**。新脚本不写也是 off，写上更直观。现网网关 `.env` 已经是 off。
2. 同步 overlay，跑 `apply-overlay.sh`：
   - 补丁 27 多了 `SmsBaoSender` 的 2 处；
   - `sms_auth_migrate` 自动跑短信表的迁移，并做自检。
3. 跑 04（13 经由 04），nginx 就会带上 IPv6 /64 分桶和新的 sms 限速口径。之后 `/m/` 的 include 行会自动保留（前提是已经跑过 29、`jdy2-mobile-front.inc` 存在）。
4. mobile-h5：
   - push-dir 时 `cli/package.json`、`cli/package-lock.json` 都要带上（锁文件变了，会重新 npm ci）；
   - 跑 `bash 29-mobile-h5.sh`：第一次会建系统用户 `jdy2-build` 和 `/opt/jdy2/mobile-h5-build/`；
   - 旧的 `/opt/jdy2/mobile-h5/cli/node_modules`（如果有）可以删掉，以后不再用。
5. vueweb 不用为本包重新构建（PC 文件没改）。

**上线短信时（在 SL 第四节「上线时怎么打开」的基础上）**
- 开关改为在 jdy2.conf 写 `JDY2_SMS_LOGIN=true`、`JDY2_SMS_RESET_PASSWORD=true`，再重跑 03 或 apply-overlay。也可以照旧直接改 users-service 的 `.env`。
- 可选键（写在 users-service `.env`）：
  - `JDY2_SMS_MOBILE_VERIFY_DAILY_MAX`，默认 10；
  - `JDY2_SMS_LOGIN_EXCLUDE_COMPANIES`，默认 1。如果平台企业的编号不是 1，要改。
- 建议给应用日志里的 `jdy2_sms_auth.mobile_locked` 配告警。也可以定期按 `mobile_hash` 聚合审计表里的 `verify/invalid`。

## 五、已知问题

1. PC 端没改（P1-H2、P1-H3 在 PC 已由审计包的 `jdy2-safe-url.ts` 覆盖）；H5 和 PC 的短信登录页没有在真实浏览器里点过（没有测试账号）。
2. 公众号 state 存在 sessionStorage。微信内置浏览器在授权跳转后，如果换了一个 WebView 实例（极少数机型），state 会对不上，用户会看到「授权已失效」并退回账号登录。安全上这是正确的做法，但需要真机确认出现频率。
3. nginx 的 IPv6 分桶在 `::` 落在前 4 段的写法下，同一个 /64 可能落到几个不同的桶（例如 `2001:db8::/64c` 和 `2001:db8:0:0::/64`），数量很少且有上限；users-service 那层用 `inet_pton` 精确归并。
4. 富文本过滤在 H5 走「不可疑就原样返回」的快速路径。只有出现可疑内容时才整段过 DOMPurify，过滤后的排版可能与原文略有差别，这是预期行为。
5. 服务器 `/tmp/jdy2-xs/`、临时库 `jdy2_tmp_xs` 已删除。
