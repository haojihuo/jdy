# D 包（网关）交接单 · 2026-12-07

## 1. 做了什么（文件清单）

新建（`overlay/newcube/backend/`）：

| 文件 | 内容 |
|---|---|
| `app/Providers/BillingBridgeServiceProvider.php` | 注册三组路由 + 功能开关中间件 + 平台菜单注入；`mergeIntoAtomic` 并入 4 个配置键 |
| `app/Http/Controllers/Api/V1/BillingBridgeController.php` | `enterprise()` / `admin()` / `notify()` 三个转发入口 |
| `app/Http/Middleware/EnforceBillingFeatures.php` | 功能开关（§3 表），403 `FEATURE_NOT_IN_PLAN`，权益快照缓存 60 秒，fail-open |
| `app/Http/Middleware/InjectBillingPlatformMenu.php` | 「平台管理」下注入 5 个计费菜单 |
| `app/Support/Jdy2/BillingContext.php` | 算 `X-Company-Role`、`X-Platform-Admin`（转发和菜单共用同一个判断） |
| `tests/Feature/Jdy2BillingGatewayTest.php` | 33 个 PHPUnit 用例 |

改动：
- `config/jdy2_bridge.php`：新增 `billing_url`（`ATOMIC_BILLING_URL`，默认 `http://127.0.0.1:9225`）、`billing_gateway_token`（`BILLING_GATEWAY_TOKEN`）、`billing_internal_token`（`BILLING_INTERNAL_TOKEN`）、`billing_enforce`（`BILLING_ENFORCE`，默认 true）。这些键经 `BridgeConfig::mergeIntoAtomic` 并进 `config('atomic.*')`，`config:cache` 后照样能读到。
- `app/Providers/AiBridgeServiceProvider.php`：加了一行 `$this->app->register(BillingBridgeServiceProvider::class)`。
- `app/Http/Middleware/InjectPlanCenterMenu.php`：标题改成「费用中心」，routeKey 仍为 `plan-center`。如果菜单模板表里已有 `plan-center`，标题也统一改掉，并去掉 i18nKey。平台企业不下发这一项，模板里带来的也删掉；`PLAN_CENTER_MENU_FOR_PLATFORM=true` 仍可强制下发。
- `overlay/patches.d/15-billing-gateway.mjs`（新建）：只加两行绊线注释，不改任何行为：
  - `bootstrap/app.php`：`users.service.token.auth` 别名旁边一行；
  - `MenuAssemblyService.php`：菜单行形状处一行。
- `server/apply-overlay.sh`：
  - 新增 `billing_write_env`，由 `audit_write_env` 末尾调用；`backend` 和 `backend-files` 两种模式都会走到。它写网关 .env 的 `ATOMIC_BILLING_URL`、`BILLING_GATEWAY_TOKEN`、`BILLING_INTERNAL_TOKEN`、`BILLING_ENFORCE`，以及上游 users、company、forms、oss、datafactory 五个服务 .env 的 `BILLING_URL`、`BILLING_INTERNAL_TOKEN`。
  - 口令只从 jdy2.conf 读，脚本不生成；读不到就告警并跳过。
  - 新增 `billing_selfcheck`，在 `do_backend_audit` 的行为探测段调用：
    - 结构性检查：5 个文件语法检查、3 条路由在不在；不过就 die。
    - 行为探测：billing `/up` 应 200；不带网关口令应 403；带口令不应是 403；经网关未登录应 401。不过只告警。
  - 原有逻辑没有改动。

**路由与转发规则**
- `ANY /api/v1/billing/admin/{path?}`：只放行平台企业的超管或管理员，其他人在网关直接返回 403 `PLATFORM_ONLY`。
  - 问不到「是不是平台企业」时按拒绝处理（fail-closed）。
  - `billing//Admin/...` 这类大小写或重复斜杠的变体也走同一个判断。
- `ANY /api/v1/billing/{path?}`：只挂 `api` + `users.service.token.auth`。**不挂** `subscription.write.guard`，也不挂 `ensure.company.active`。
- `POST /api/v1/pay/notify/{channel}`（channel 匹配 `[A-Za-z0-9_-]{1,32}`）：
  - 不鉴权；请求体逐字节转发，保留原 Content-Type 和查询串。
  - 渠道的签名头（如 `Wechatpay-*`）照带。
  - 不带过去的头：Authorization、Cookie、`X-Forwarded-*`、`X-Billing-*`、`X-Internal-*`、`X-Gateway-*`，以及身份四项。
  - 身份四项改写为 0 / member / 0。
- 请求头一律由网关重新拼，浏览器自带的一个都不转：
  - 内容：`X-Billing-Gateway-Token`、`X-Company-Id`、`X-User-Id`、`X-Company-Role`、`X-Platform-Admin`、`X-Forwarded-For`。
  - `X-Forwarded-For` 取 `$request->ip()`，只信任本机反代。
  - 企业端请求也带上真实的 `X-Platform-Admin`。
- 请求体：JSON 等格式原样转发；multipart（回单直传）在 PHP 里已被拆开，按字段加文件重新拼一份。
- 响应：状态码和 body 原样回给前端，只带回 Content-Type、Content-Disposition、Retry-After、Cache-Control 四个头。
- 返回 503 `BILLING_UNAVAILABLE` 的情况：billing 没配置、连不上，或 nginx 层返回 502/503/504 且 body 不是 JSON。

**菜单 routeKey（E、F 请按这些名字对齐）**
- 企业端：`plan-center`，标题「费用中心」，`localIcon: menu-package-config`。
- 平台端：挂在 `platform-manage` 下，不带 i18nKey，前端显示 title：

| routeKey | 标题 | 图标 |
|---|---|---|
| `platform-manage_billing-plans` | 套餐与价格 | `mdi:tag-multiple-outline` |
| `platform-manage_billing-meters` | 计量项 | `mdi:gauge` |
| `platform-manage_billing-companies` | 企业订阅 | `mdi:office-building-cog-outline` |
| `platform-manage_billing-finance` | 财务审核 | `mdi:cash-check` |
| `platform-manage_billing-reports` | 收入报表 | `mdi:chart-box-outline` |

routeKey 按 elegant-router 的规则由目录名生成：`views/platform-manage/billing-plans` → `platform-manage_billing-plans`，与上游 `platform-manage_package-config` 同一种写法。

## 2. 怎么验证的（命令和结果）

在服务器 `/tmp/jdy2-billing-D/` 做（已删除），步骤如下：
1. `cp -a /opt/jdy2/newcube/backend`（vendor 是实体拷贝，不是软链）。
2. 把 overlay 叠上去。
3. 部署版 vendor 是 `--no-dev`，没有 phpunit，所以在副本里跑了一次 `composer install` 装 dev 依赖（用本机 composer 缓存）。

结果：
- `node overlay/patch-upstream.mjs --newcube <副本>` 连跑两次：
  - 第一次 15 号文件「+ 已打上」2 处；
  - 第二次「= 已打过」2 处；
  - 第三次全体汇总「新打 0 处，已打过 102 处」。
- `php -l`：新文件和改动文件全部通过。`bash -n server/apply-overlay.sh` 通过。
- `php artisan route:list` 能看到三条新路由。`EnforceBillingFeatures` 在 api 组里，按优先级排在 `Jdy2AuthenticateWithUsersServiceToken` 之后。
- `php vendor/bin/phpunit --filter Jdy2BillingGatewayTest`：**OK（33 tests, 146 assertions）**。覆盖：
  - 伪造的身份头、口令头、XFF 都被覆盖；
  - 三种 identity 正确映射成 role；
  - POST 原文逐字节转发；multipart 重拼；
  - 未登录 401；`..` 返回 404；
  - 402、403、500 原样透传；
  - 连不上或 502 HTML → 503；未配置 → 503；
  - 非平台企业超管、平台企业成员、大小写变体、平台身份问不到时都被 403；平台企业管理员能带上 `X-Platform-Admin: 1`；
  - 回调：微信 JSON、支付宝表单逐字节转发，签名头照带，身份头置 0，不带 Authorization，billing 挂了回 503；
  - 功能开关：路由表 19 例；写拦读放；weboffice 读写都拦；60 秒缓存；exempt 和 `enforce=false` 放行；billing 不通、502、没口令、总开关关闭都放行；平台企业和无企业上下文时跳过；真实路由 `/api/v1/docgen/*` 被拦；
  - 平台菜单：正常注入、不重复、缺少父级时补上、对其他人不注入；
  - 费用中心：改名、已存在时统一标题、平台企业不下发；
  - 路由：billing 两条不挂 `subscription.write.guard`；回调不鉴权、只收 POST。
- 网关全量 phpunit：168 个用例，17 个失败。把 D 包的改动去掉再跑是 135 个用例、同样的 17 个失败（Dashboard、Forms、SystemApps 等上游老用例），所以 D 包没有引入新失败。

## 3. 与契约不一致的地方及理由

1. **f_ai_studio** 契约只写了 `ai-generator/systems*`。但 ai-service 里「生成系统」实际走 `sessions*`（pipeline、publish 等），所以两段都算。
2. **f_page_assist** 按 page-service 的实际路由 `pages/{id}/assistant*` 拦，契约写的是 `assist*`。`pages/{id}/query` 是 POST 形式的读操作，不归 f_custom_page 管。
3. **f_weboffice** 读写都拦：打开文档本身就产生 WPS 成本，契约这一行也没写「写操作」。WPS 回调不带登录态，不受影响。
4. **f_survey** 只拦写操作（按 §3 的规则「读操作照常」）。`survey-public/*` 不算在内。
5. **f_print_designer** 只拦模板的增删改；`print-templates/{id}/export*` 是打印，不拦。
6. **f_message_push 网关拦不到**：消息中心前端直连 crontab 服务（`VITE_CRONTAB_API_BASE_URL`），不经过网关。只能由 C 包在 crontab 侧拦，E 包裁菜单。
7. 平台端的「管理员」判断：平台企业的超管或管理员（按 §2 字面）。上游「平台管理」菜单本身只对超管全开，如果要收紧到只有超管，改 `BillingContext::isPlatformAdmin` 一行即可。
8. 角色来源：鉴权中间件已经取到的 `/auth/me` 里的 `identity` 标签（企业超级管理员 / 管理员 / 企业成员），不额外请求下游。
9. 上游服务的 billing 键名统一用 `BILLING_URL` 和 `BILLING_INTERNAL_TOKEN`（总控定的口径）。网关自己用 `ATOMIC_BILLING_URL`，跟网关里其他 `ATOMIC_*_URL` 同一种写法。网关 .env 也写了 `BILLING_INTERNAL_TOKEN`，功能开关读权益快照要用。
10. 「额度不足」类的 402 / 409 不由网关产生，只做透传。

## 4. 需要别的包配合

- **A（billing）**：
  - 企业端、平台端、回调三组都会带 `X-Billing-Gateway-Token`；回调的身份头恒为 `X-Company-Id: 0`、`X-User-Id: 0`、`X-Company-Role: member`、`X-Platform-Admin: 0`。
  - entitlements 返回 `{code, data:{...}}` 或直接返回快照本体都认。网关看 `exempt`、`enforce`、`features`；可选的 `feature_upgrade_to: {f_xxx: 'PRO'}` 会盖掉网关内置的「最低可用版本」。
  - billing 在 nginx 前面挂了时，网关把非 JSON 的 502/503/504 改成 503 `BILLING_UNAVAILABLE`，所以 billing 自己的 5xx 请尽量回 JSON。
- **C**：
  - apply-overlay 只往 users、company、forms、oss、datafactory 的 .env 写 `BILLING_URL`、`BILLING_INTERNAL_TOKEN`。如果还有别的上游服务要读，请告诉总控。
  - crontab（`/opt/jdy2/crontab`）的 .env 这里没写：它不在 `$JDY2_BE/services` 下，写法未知。如果 C 的 crontab 补丁需要，请在交接单里写清键名和文件。
  - f_message_push 由 C 在 crontab 侧拦。
- **E**：
  - 菜单 routeKey 仍是 `plan-center`。网关已经下发标题「费用中心」，前端如有写死的标题或 i18n 要同步改。
  - 403 `FEATURE_NOT_IN_PLAN` 的 data 是 `{feature, name, upgrade_to}`；503 `BILLING_UNAVAILABLE` 的 data 为 null。
  - 平台端的 403 码是 `PLATFORM_ONLY`。
- **F**：5 个页面目录必须正好是 `views/platform-manage/billing-{plans,meters,companies,finance,reports}`，否则 routeKey 对不上，菜单会被前端清洗掉。
- **G**：
  - 部署顺序：先 23，再 `apply-overlay.sh backend`。apply-overlay 读不到 `JDY2_BILLING_*_TOKEN` 只告警。
  - health.sh 里「经网关 `/api/v1/billing/overview` 未登录应 401」与本包的实现一致。
- **总控**：企业被平台暂停（`company_status=suspended`）时，`Jdy2PlatformRouteGuard` 会把 `/billing/*` 也挡成 403 `COMPANY_SUSPENDED`；放行名单 `JDY2_GW_SUSPENDED_ALLOW` 默认只放了 `plan-center/`。这和套餐过期是两回事：过期不受影响，因为本包没挂订阅写守卫。如果希望被暂停的企业也能充值，在 jdy2.conf 加：
  ```
  JDY2_GW_SUSPENDED_ALLOW=auth/,companies/me/subscription,plan-center/,users/menu,billing/
  ```
  apply-overlay 会把 `JDY2_GW_*` 原样写进网关 .env。或者改 A 审计包的 `config/jdy2_guard.php` 默认值；那不在本包白名单里，所以没改。

## 5. 已知问题

- **测试启动顺序**：框架默认的测试启动顺序会在第一次请求时才建 HTTP Kernel，同步中间件组时把各 overlay Provider 追加到 api 组的中间件全部冲掉。所以上游老用例其实没跑到任何 overlay 守卫。本包测试覆写了 `createApplication()`，按线上 `public/index.php` 的顺序先建 HTTP Kernel；其他包写网关测试时可以照抄。
- **multipart 有内存开销**：重拼时会把文件读进内存。回单一般很小；大文件建议照 §5.3 先传 oss，再传文件 id 或 url。
- **快照缓存与平台判断**：
  - 权益快照按企业缓存 60 秒，问不到时负缓存 10 秒。billing 改套餐后，网关最多滞后 60 秒。
  - 平台企业判断沿用 `company_subscription_snapshot:{id}` 缓存（60 秒）。
- **回调未做网关限流**：回调转发没有加网关层限流；验签、幂等都由 billing 负责。
- **自检依赖 billing 状态**：apply-overlay 的 billing 自检是在服务器上按脚本逻辑写的，没有实际跑过（按约定不能运行 `server/*.sh`）。
