# PR 交接单：邀请码、票据与推荐绑定（服务商推广 PR1 + PR3）

契约：`product/19-服务商推广研发契约.md`（D1–D7、§2 跨包签名、§3 白名单）；方案：`product/18-服务商推广与邀请绑定方案.md` §2.2 / §3 / §4。
开关 `PARTNER_REFERRAL_ENABLED` 默认 `false`：公开入口只给「即将开放」，内部接口全部返回 `{result:'skipped', reason:'disabled'}`，不写任何绑定。本期不发钱（D5）。

## 1. 做了什么

### 1.1 后端（partner-service，模块 `app/Modules/Referral/**`，自动发现）

| 能力 | 文件 | 要点 |
|---|---|---|
| 邀请码 `pr_codes` | `Codes/CodeService.php`（实现 `Contracts\ReferralLinks`）、`Codes/SubjectGate.php` | 8 位 base32（字母表去掉 0/O/1/I），有效会员（ACTIVE/GRACE 且无 PLATFORM_FROZEN/EXPELLED、主体未拉黑）首次用到时懒生成；换码 = 旧码 RETIRED + 新码（已签发的票据照常有效）；主体失效时码自动 SUSPENDED，恢复后自动复用 |
| 公开入口 | `Http/Controllers/PublicController.php` | `GET /api/v1/partner-public/referral/r/{code}`（nginx 把 `/r/<码>` 改写过来）：按 IP、按码限流 → 记 `pr_clicks`（IP / UA 只存 HMAC 摘要 + `ua_kind`、渠道 `s`）→ 签发票据（32 字节随机，库里只存 sha256，30 天）→ 302 到 `/m/#/pages/invite/index?t=<票据>`，同时写 cookie `jdy2_ref_ticket`（Path=/、SameSite=Lax、非 HttpOnly）。无效码 / 停用 / 主体无效 / 限流 / 爬虫 / 开关关闭 → 302 `?invalid=code|inactive|busy|bot|disabled`，不签票据。`GET …/landing?t=` 给落地页展示数据（品牌只取已审核资料）；`GET …/logo?t=` 出 logo |
| 内部接口（给 PR2） | `Http/Controllers/InternalController.php`、`Binding/BindingEngine.php` | attach-user / bind / ticket-check，签名与契约 §2 一致，见 §4 |
| 绑定判定 | `BindingEngine::judge` | 方案 §2.2 第 1–6 条，每条一个原因码：`not_creator`（不是企业创建人）、`user_not_new`（用户注册早于扫码 / 未经票据注册）、`not_first_company`、`company_too_late`（扫码后超过 `REFERRAL_COMPANY_WITHIN_DAYS` 天才建企业）/ `ticket_expired`、`company_has_partner`（已有归属或已是伙伴企业）、`partner_inactive`、`self_referral`（伙伴自己企业 / 主体本人 / 伙伴员工 / 伙伴企业成员 / 手机号与伙伴员工、联系人、推广设置电话相同）。另有 `ticket_invalid`、`ticket_used`、`ticket_user_mismatch`、`no_ticket`、`ro_unavailable`、`user_not_found`、`company_not_found` |
| 绑定落库 | `BindingEngine::commit/afterBound` | `pr_bindings.company_id` 唯一 + 票据行锁 + 3 次重试，幂等（同一企业再调返回同一结果）；绑定后：`Coop\Services\ReferralCooperations::ensure`（origin=`referral`，直接 accepted）、`NewLeadService::closeForCompany('referral_bound')`、发 `referral.bound` 事件（Score 用）、审计 |
| 对账补绑 | `BindingEngine::reconcile`、`Console/ReferralRun.php`、`Schedule.php` | 每 10 分钟：已挂用户、未消费、未过期的票据经 `central_ro` 查该用户建的企业补做 bind；只读库不可用时停本轮，不误判 |
| 每日维护 | `ReferralRun maintain`（03:20） | 票据过期清扫；点击按天汇总 `pr_click_daily`，明细保留 90 天；「有效客户」判定 |
| 有效客户指标 | `Stats/EffectiveClients.php`、`Eligibility/Metrics/MetricCatalog.php` 追加 `referral_effective_clients`「推广有效客户数」 | 绑定后 30 天内活跃天数 ≥ `REFERRAL_EFFECTIVE_ACTIVE_DAYS`（`pt_activity_days`），或已付费（billing summary `total_paid_cents>0`，`REFERRAL_EFFECTIVE_PAID`）。billing 不通时只按活跃判 |
| 漏斗 | `Stats/ReferralStatsService.php`（实现 `Contracts\ReferralStats`） | `{clicks, tickets, registered, companies, bound, effective}`；90 天内读明细、更早读日汇总 |
| Score | `Score/Support/Defaults.php` 追加 `REFERRAL_BOUND`（trigger `referral.bound`）；`Console/ReferralScoreEventTypes.php` | 已上线的评分模型不会自动带新事件类型，部署后跑一次命令补种子（§3） |
| 新客线索 | `Coop/Services/NewLeadService::scan` 加一处 skip | 有 ACTIVE 推荐归属的企业不进新客线索 |
| 治理 | `Admin/Governance.php`、`Admin/Anomalies.php`、`Http/Controllers/AdminController.php` | 改绑 / 解绑：发起人 = 初审，另一位平台管理员复核才执行（`DualReview::assertReviewers`），理由必填，全程审计，记 `pr_binding_changes`；企业「申请更换」进同一队列，初审时定改绑或解绑。异常看板：同 IP / 同设备（按天）、创建人手机号段集中、注册后不活跃比例高——只标记 |
| 退出联动 | `Listeners/MembershipListener.php`、`Binding/SubjectLinkage.php` | `membership.*` 事件：失效 → 停码；清退 / 拉黑 / 退出且不再服务 → 绑定 ORPHAN（记 `pr_binding_changes` ORPHAN）+ 企业回新客线索池；冻结只停码不动绑定 |
| 伙伴端 / 企业端接口 | `PartnerController.php`、`CompanyController.php` | 伙伴：我的码、换码（PARTNER_ADMIN / COOP_MANAGER）、漏斗、推荐来的客户（手机号打码）。企业：推荐服务商、超管申请更换 |

路由：`partner-service/routes/modules/referral.php`；配置：`config/referral.php`；迁移：`database/migrations/2026_12_12_200001_create_referral_tables.php`（`pr_codes`、`pr_clicks`、`pr_click_daily`、`pr_tickets`、`pr_bindings`、`pr_binding_changes`）。

### 1.2 前端

| 文件 | 说明 |
|---|---|
| `overlay/vueweb/src/service/api/partner-referral.ts` | 伙伴 / 企业 / 平台三端接口与类型 |
| `overlay/vueweb/src/components/partner/referral-code-card.vue` | 给 PV：`import ReferralCodeCard from '@/components/partner/referral-code-card.vue'`，`<ReferralCodeCard />`（props `allowRotate`、`showChannel`；事件 `loaded`、`rotated`；`ref.reload()`）。短链 + 渠道 s、二维码（`qrcode` 生成，下载 PNG）、复制、换码。原先没有 PV 占位文件，直接新建；**没有改 `components/partner/index.ts`**（J 的文件），按路径引用 |
| `overlay/vueweb/src/views/platform-manage/partner-referral/index.vue` + `routes.ts` | 平台「推荐归属」：归属查询 + 详情抽屉、改绑解绑审核、异常看板、推广漏斗 |
| `overlay/vueweb/src/views/service-provider/cooperations/modules/referral-banner.vue` | 企业端「推荐服务商：XX」+「申请更换」；`cooperations/index.vue` 只加 2 行（import + 头部 `<ReferralBanner />`）。无归属或接口不通时整块不显示 |
| `mobile-h5/pages/invite/index.vue` | 落地页：品牌 / logo、平台介绍、归属告知（方案 §2.2 文案）、各状态文案；票据存 localStorage `jdy2_ref_ticket` + 同名 cookie；「注册」→ `/m/#/pages/register/index?t=`；「已有账号」→ 登录页；电脑打开且注册已开放 → `/login/register?t=`；注册未开放 / 开关关 → 「即将开放」 |
| `mobile-h5/pages.json` | 加 1 页（放在 H5 条件编译块内） |

## 2. 怎么验证

2026-12-08 在开发服务器 64.83.33.218 补跑（只用 `/tmp/jdy2-promo-PR/` 和临时库 `jdy2_tmp_promo_PR`，跑完已删库删临时账号；partner-service 副本**不带 .env**，`composer install` 装 dev 依赖）：

| 项 | 命令 | 结果 |
|---|---|---|
| Referral 用例（sqlite） | `php vendor/bin/phpunit tests/Modules/Referral` | 34 个通过（373 断言），1 个跳过 = 并发用例（需 MySQL） |
| Referral 用例（MySQL 临时库） | 同上，加 `DB_CONNECTION=mysql DB_DATABASE=jdy2_tmp_promo_PR …` | 34 个通过，1 跳过，确认 MySQL 方言（DATE / COALESCE 分组等）无问题 |
| 真并发 | `PARTNER_CONCURRENCY=1 DB_CONNECTION=mysql … phpunit tests/Modules/Referral/ReferralBindConcurrencyTest.php` | 通过：8 个进程同时 bind 同一企业（一半带票据、一半不带），只有 1 条 `pr_bindings`、1 条 origin=referral 合作、票据 BOUND，worker 无异常输出 |
| partner 全量 | `php vendor/bin/phpunit` | 370 个，3961 断言，**0 失败**，11 跳过（原有跳过 + 两个并发用例） |
| vue-tsc | `npx vue-tsc --noEmit --skipLibCheck`（/opt/jdy2/vueweb 副本 + 本包文件） | 基线 168 → 加本包后 168，**本包 0 个新错误**（src 167 ≤ 170） |
| vite build | `npx vite build` | 通过（Build successful），产物含 `partner-referral-*.js`；`referral-code-card.vue` 还没有页面引用（等 PV 挂），只经 vue-tsc 检查 |
| mobile-h5 | `cd mobile-h5/cli && npm run build:h5` | 通过，产物含 `pages-invite-index.*.js` |

没有失败，未改代码。复跑命令：

```bash
php vendor/bin/phpunit tests/Modules/Referral
PARTNER_CONCURRENCY=1 DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_DATABASE=jdy2_tmp_promo_PR DB_USERNAME=… DB_PASSWORD=… \
  php vendor/bin/phpunit tests/Modules/Referral/ReferralBindConcurrencyTest.php
```

用例覆盖（`tests/Modules/Referral/`）：扫码（cookie、只存摘要、渠道 s、限流、各类无效码）、落地页各状态、完整流程 + 幂等、last-click、判定 1–6 条和 not_creator 各自原因码、伪造票据、重放、过期、ticket-check、对账补绑（含只读库不可用）、并发 bind（MySQL）、平台双审改绑 / 解绑 / 驳回、企业申请两段审核、清退联动（ORPHAN + 回线索池 + 停码）、冻结只停码、开关关闭、新客扫描跳过、换码、ReferralLinks / 漏斗 / 汇总后 91 天、伙伴端手机号打码、有效客户 + 门槛指标、Score 事件类型命令、异常看板。

## 3. 部署要加的（部署脚本由总控写 `30-partner-promo.sh` / 改 04、24）

**partner-service .env 键**（默认值即代码默认）：

| .env 键 | jdy2.conf 键（建议） | 默认 | 说明 |
|---|---|---|---|
| `PARTNER_REFERRAL_ENABLED` | `JDY2_PARTNER_REFERRAL` | `false` | 总开关 |
| `REFERRAL_PUBLIC_BASE` | `JDY2_REFERRAL_PUBLIC_BASE` | 空 | 短链域名（不带 `/r`，可带 https://，不带时补 https）。空 = 伙伴端拿不到链接 |
| `REFERRAL_TICKET_DAYS` | `JDY2_REFERRAL_TICKET_DAYS` | 30 | 票据有效期 |
| `REFERRAL_COMPANY_WITHIN_DAYS` | `JDY2_REFERRAL_COMPANY_WITHIN_DAYS` | 7 | 扫码后多少天内建企业才算 |
| `REFERRAL_EFFECTIVE_ACTIVE_DAYS` | `JDY2_REFERRAL_EFFECTIVE_ACTIVE_DAYS` | 3 | 有效客户：30 天内活跃天数 |
| `REFERRAL_EFFECTIVE_PAID` | `JDY2_REFERRAL_EFFECTIVE_PAID` | `true` | 付费也算有效 |
| `REFERRAL_RATE_IP_PER_MIN` / `REFERRAL_RATE_CODE_PER_MIN` / `REFERRAL_RATE_LANDING_PER_MIN` | `JDY2_REFERRAL_RATE_IP_PER_MIN` 等同名 | 30 / 600 / 120 | 应用内限流 |
| `REFERRAL_REGISTER_MODE` | 复制 `JDY2_REGISTER_MODE`（D7，PR2 定义） | `closed` | 落地页据此显示「注册」或「即将开放」 |
| `REFERRAL_PLATFORM_NAME` / `REFERRAL_PLATFORM_INTRO` | 可不配 | 内置文案 | 落地页平台名、介绍 |

复用已有：`PARTNER_SIGNAL_SALT`（IP / UA 摘要盐，没有时退回 app key）、`PARTNER_RO_*` / `PARTNER_CENTRAL_DB` / `PARTNER_RO_USERS_DB`（只读库；`PARTNER_RO_USERS_DB` 写空值时用默认 `jdy2_newcube_users`）。H5 可选运行时配置 `window.__APP_CONFIG__.REFERRAL_REGISTER_OPEN=true|false` 强制覆盖注册按钮。

**迁移**：`php artisan migrate --force`（`2026_12_12_200001_create_referral_tables`，只新建表）。

**定时**：不加 cron 条目——已有 `/etc/cron.d/jdy2-partner` 每分钟 `schedule:run`，模块 `Schedule.php` 注册了 `partner:referral reconcile`（每 10 分钟，withoutOverlapping）和 `partner:referral maintain`（每天 03:20 Asia/Shanghai）。
**部署后一次性**：`php artisan partner:referral-score-event-types`（给现有评分模型补 `REFERRAL_BOUND`，幂等，可先 `--dry-run`）。

**nginx（04-fpm-nginx.sh，放在通用 `/api` 正则 location 之前；只放行 partner-public/referral，内部口不对外）**：

```nginx
    # 服务商推广短链（PR 包）：/r/<邀请码> → partner-service 公开口（记点击、签票据、302 到 H5 落地页）
    location ~ ^/r/([A-Za-z0-9]{4,16})$ {
        limit_req zone=jdy2_api burst=30 nodelay;
        rewrite ^/r/([A-Za-z0-9]+)$ /api/v1/partner-public/referral/r/$1 break;
        proxy_pass http://127.0.0.1:${JDY2_PARTNER_PORT:-9229};
        proxy_set_header Host $H;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
    }
    # 落地页数据与 logo（免登录，不经网关）
    location ^~ /api/v1/partner-public/referral/ {
        limit_req zone=jdy2_api burst=30 nodelay;
        proxy_pass http://127.0.0.1:${JDY2_PARTNER_PORT:-9229};
        proxy_set_header Host $H;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
    }
```
（写法照 04 里 heredoc 的转义；`/r/` 用正则 location 时要排在其它会匹配 `/r` 的正则之前。partner-service 已 `trustProxies(127.0.0.1)`，来源 IP 取 X-Forwarded-For。）

## 4. PR2 怎么调（内部 HTTP，`internal.token`）

请求头：`X-Partner-Internal-Token: <JDY2_PARTNER_INTERNAL_TOKEN>`、`X-Service-Name: gateway`、`Content-Type: application/json`。地址 `http://127.0.0.1:9229`。回包信封 `{code:'OK', message, data}`；业务结果都在 `data`（HTTP 200），口令错 401/403。票据原文从注册请求的 `t` 参数或 cookie `jdy2_ref_ticket` 取（43 位 base64url）。

```http
GET /api/v1/internal/partner/referral/ticket-check?ticket=<票据>
→ data: {"valid":true,"partner_display_name":"XX科技","expires_at":"2027-01-13T10:00:00+08:00"}
→ data: {"valid":false,"reason":"ticket_invalid|ticket_used|ticket_expired|partner_inactive"}
→ 开关关：{"valid":false,"result":"skipped","reason":"disabled"}
```
`invite_only` 模式下 valid=true 才放行注册。

```http
POST /api/v1/internal/partner/referral/attach-user
{"ticket":"<票据>","user_id":123,"client_ip":"1.2.3.4","user_agent":"..."}   // client_ip / user_agent 可选，进异常看板
→ data: {"result":"attached","reason":null,"subject_id":45}
→ data: {"result":"rejected","reason":"ticket_invalid|ticket_used|ticket_expired|bad_request"}
→ data: {"result":"skipped","reason":"disabled"}
```
只在「这次请求新建了用户」时调（网关保证）；同一用户重复调幂等。

```http
POST /api/v1/internal/partner/referral/bind
{"user_id":123,"company_id":678,"ticket":"<票据，可选>","client_ip":"…","user_agent":"…"}
→ data: {"result":"bound","reason":null,"binding_id":9,"subject_id":45,"status":"ACTIVE"}
→ data: {"result":"rejected","reason":"not_first_company"}     // 原因码见 §1.1
→ data: {"result":"skipped","reason":"no_ticket|ro_unavailable|user_not_found|company_not_found|disabled"}
```
create-enterprise 成功后调；不带 ticket 时按该用户最近挂上的票据。幂等、并发安全；失败不影响建企业，`ro_unavailable` / 漏调由 10 分钟对账补上。

## 5. 风险、与契约不一致、需要别的包配合

1. 测试和构建已在开发服务器补跑（§2），全部通过。
2. **白名单外的最小改动（已做，请总控确认）**：`mobile-h5/router/guard.js` 的 `PUBLIC_PAGE_PATHS` 加 `'/pages/invite/index'` 一行（不加则未登录扫码被踢去登录页，落地页不可用）；`CompanyController` 企业超管判断同时认网关的 `role=super_admin`。
3. **需要总控加的（白名单外，未改）**：
   - `overlay/vueweb/src/components/partner/partner-routes.ts` 加 `page('platform-manage_partner-referral', '推荐归属', 'menu-external-org'),`（或并入 `views/platform-manage/partner-referral/routes.ts` 的补丁）；
   - 网关平台菜单（`InjectPartnerMenus` 平台段）登记 `platform-manage_partner-referral`，否则 requiresServerMenu 进不去；
   - `partner-coop.ts` 的 `ORIGIN_NAMES` 加 `referral: '推广注册'`（目前合作列表 origin 列会显示原文 `referral`）；
   - 04 加 nginx 片段（§3）、24 写 .env 键。
4. **开关关闭时扫码**：契约上线步骤希望先放码后开关；关着时 `/r/` 302 `?invalid=disabled`，落地页显示「即将开放」，不签票据——开关打开前扫码的人不会被记归属。
5. **注册页**：`/m/#/pages/register/index` 和 PC `/login/register` 属 PR2，目前不存在；落地页在注册未开放（`REFERRAL_REGISTER_MODE=closed`）时不会跳过去。
6. **landing 的 used 状态**：票据挂上用户后再开落地页显示「链接已使用」，属预期。
7. **有效客户的「付费」**依赖 billing summary；billing 不通时只按活跃天数判，不报错。
8. 点击 IP / UA 只存 HMAC 摘要；异常看板「手机号段」只存前 7 位、展示前 3 位。
