# MG 包交接单：网关（MarketBridge、菜单、授权闸门、SystemTargetResolver）+ 各服务市场内部口

契约：product/15-应用市场研发契约.md §0、§2、§3、§6、§7.2、§9.1 MG 行、§10；M3 §3.5、§5。
没有执行任何改变 git 状态的命令。服务器只用过 `/tmp/jdy2-mkt-MG/`（已整体删除），没有建 MySQL 临时库。
`AiBridgeServiceProvider.php`、W 包文件（Jdy2Delegation* / Jdy2DesignLock* / Jdy2Audit*、ai-service 扣费归属三处）都没有改。
**ai-service `bootstrap/providers.php`**：MG 没有碰。W3 在那里加的 provider 行原样保留；ai-service 市场接口靠 `routes/api.php` 末尾 1 行 require 加载，不需要注册 provider。

## 1. 做了什么（文件清单）

### 网关（overlay/newcube/backend，全部新建）
- `config/jdy2_market.php`：配置键 `ATOMIC_MARKET_URL`（默认 127.0.0.1:9226）、`MARKET_GATEWAY_TOKEN`、`MARKET_INTERNAL_TOKEN`、`MARKET_LICENSE_ENFORCE`（off/shadow/on，默认 off，写错按 off）、`MARKET_MENU_INJECT`、`MARKET_PLATFORM_VERSION`、`MARKET_SCHEMA_VERSION`，以及快照 TTL。
- `app/Providers/MarketBridgeServiceProvider.php`：
  - 路由：`/api/v1/market/admin/*` 与 `/api/v1/market/*`，挂 `api + users.service.token.auth`（不挂 subscription.write.guard 和 ensure.company.active，理由同 billing：到期企业要来续费）。
  - 内部口：`GET /api/v1/internal/market/platform-info`、`POST /api/v1/internal/market/cache-bust`。
  - 挂中间件：闸门、系统列表装饰。
  - `app->booted()` 里做两件事：① 把闸门插进 middlewarePriority，位置在鉴权 / A 包守卫 / EnforceBillingFeatures / Jdy2DelegationGuard / Jdy2DelegationDesignLock 之后；② 把 InjectMarketMenus 插到 api 组里 InjectPartnerMenus 的外层。
- `app/Http/Controllers/Api/V1/MarketBridgeController.php`：
  - 转发照 PartnerBridgeController：浏览器同名头全部覆盖；路径里出现 `..`、`%`、`\` 或 `market/internal/*` → 404；连不上、超时或上游返回 5xx HTML → 503 `UPSTREAM_UNAVAILABLE {service:'market-service'}`。
  - admin 非平台管理员 → 403 `PLATFORM_ONLY`；委托会话（attribute `jdy2_delegate`）访问任何 `/market/**` → 403 `DELEGATE_FORBIDDEN`。
  - platform-info：登录用户直接调；installer 走内部口令版。
  - cache-bust：`{company_id}` 或 `{company_ids:[≤500]}`。
  - 两个内部口在没配口令、口令不对、或带反代头时一律 404。
- `app/Support/Jdy2/MarketClient.php`：
  - 拉取 menu-context 与 runtime-snapshot。新鲜缓存键里带「企业版本号」，cache-bust 把版本号 +1 即整体作废。
  - 最后一次成功结果保留 24 小时，作兜底。
  - 连不上后 15 秒内不再重试（熔断）。
  - 没有任何市场对象的企业，空快照缓存 10 分钟。
  - 另提供 docgen 解析：调子任务 C 的 resolve 口，结果缓存 5 分钟。
- `app/Support/Jdy2/SystemTargetResolver.php`：
  - `designTarget()` 逐字复制 `Jdy2DelegationDesignLock::targetSystem`。
  - 补充四种解析：表单实例（按 definition_id 问 forms 真实归属，与 Jdy2FormsInstanceScope 共用缓存）、审批运行时（system_id）、打印（X-System-Id）、数据工厂（app_id = system_id）。
  - docgen（建规则看请求体，其余按 id 反查，来源和目标两个系统都算）。
- `app/Http/Middleware/EnforceMarketLicense.php`：三档开关；拦截矩阵写在文件头注释里（M3 §5.2 + C2 状态口径）。
  - 托管系统做结构修改 → 423 `MARKET_MANAGED_LOCKED`。
  - 席位超限 → 409 `SEAT_LIMIT`，超管不计。
  - 市场来源 AI 工具：export / copy / duplicate / clone 一律 403 `MARKET_TOOL_COPY_FORBIDDEN`；按授权拦截 run。
  - shadow 模式：命中记 `jdy2_market.license_shadow`；认不出系统记 `jdy2_market.license_unresolved`。
- `app/Http/Middleware/InjectMarketMenus.php`：
  - 「应用市场」放在 AI 组之后、服务商之前。
  - 伙伴项只追加到已有的「合作伙伴中心」下；平台项平铺进「平台管理」，只给平台管理员。
  - 菜单项按白名单过滤，§8 的隐藏页永不下发；委托会话、enabled=false、market 不可用且没有旧缓存时，一律不下发。
- `app/Http/Middleware/MarketSystemAppsDecorator.php`：
  - 适用 `GET system-apps`、`/accessible`、`/designable`、`/{id}`。
  - 加字段：`license_state`、`license_mode`、`market_product_id`、`market_license_id`、`license_expires_at`、`license_group`、`protect_design`。
  - 只在 on 档：已到期的排到最后；托管和已停用的系统从 designable 里拿掉。
- `tests/Feature/MarketGatewayTest.php`：25 个用例。
- `overlay/patches.d/17-market-gateway.mjs`：
  - `bootstrap/providers.php` +1 行，锚在 10-gateway 插入的 Jdy2GatewayGuardServiceProvider 那一行。
  - `routes/api.php` +2 行绊线注释，标在审批发起、访问成员两条路由旁。
  - 文件头注释写了 apply-overlay 应执行的「EnforceMarketLicense 已挂载」自检命令。

### 各服务市场内部口（统一约定：头 `X-Market-Internal-Token` + 可信头 `X-Company-Id`；服务端没配口令 403 `MARKET_TOKEN_NOT_CONFIGURED`；口令错 403；缺企业头 422；带反代头 404；返回 `{code,message,data}`）

**ai-service（E1）**
- 新建：`app/Market/**`（9 个类）、`routes/market.php`、`tests/Market/**`（3 个文件，24 例）。
- 改动：`routes/api.php` 末尾 +1 行 require（另有 1 空行）；`app/Tools/Runtime/ToolRunner.php` 插 3 行调用（beforeRun ×2、afterRun ×1）。
- 接口：
  - `GET /api/v1/internal/tools/{id}/export`
  - `POST /api/v1/internal/tools/import`
  - `POST /api/v1/internal/tools/{id}/suspend|resume`
- 不需要迁移：复用 `ai_tools.source='market'`，其余信息放 `listing.market`。
- ToolRunner 行为：
  - 只对市场工具调 market `tool-license`。结果缓存 60 秒；另存最后成功值 24 小时；超过 24 小时拿不到就放行并告警。
  - 不允许运行时返回 403 `APP_LICENSE_READONLY`（READONLY、TRIAL_FROZEN）或 `APP_LICENSE_SUSPENDED`（其余不允许的状态）。
  - 运行限制：禁止联网节点；只喂 `reads`；输出只写 `writes`；剥掉 URL 和 Markdown 图片外链。

**datafactory（E4）**
- 新建（`overlay/newcube/services/datafactory-service/`）：`config/jdy2_market.php`、`app/Http/Middleware/MarketInternalToken.php`、`app/Providers/MarketDataFactoryServiceProvider.php`、`app/Http/Controllers/MarketDataFactoryController.php`、`app/Market/MarketDataFactoryOps.php`、迁移 `database/migrations/2026_12_11_000001_create_df_market_suspensions_table.php`、`tests/Feature/MarketDataFactoryTest.php`。
- 接口前缀 `/api/v1/internal/market/datafactory`：
  - `POST data-sources/delete`：数据源被引用时返回 409 并列出引用方。
  - `POST flows/suspend`、`POST flows/resume`：以服务端登记表为准做精确还原。
  - `GET apps/{appId}/objects`

**forms（E6 + 示例数据）**
- 新建（`overlay/newcube/services/forms-service/`）：`config/jdy2_market.php`、`app/Http/Middleware/MarketInternalToken.php`、`app/Providers/MarketFormsServiceProvider.php`、`app/Http/Controllers/MarketInstancesController.php`、`app/Market/{MarketInstanceStore,MarketRejected}.php`、迁移 `2026_12_11_000001_create_market_instance_tables.php`（forms 主库 3 张表，带 company_id，不需要逐个企业库建表）、`tests/Feature/MarketInstancesTest.php`。
- 接口前缀 `/api/v1/internal/market/instances`：
  - `POST bulk-patch`：每批 ≤500 条；整批核对，任一不过一个都不写；每个字段记迁移日志；按幂等键去重。
  - `POST bulk-patch/{migration_id}/revert`：迁移后被人改过的字段默认不覆盖，记为冲突；带 force 才覆盖。
  - `POST demo-seed`、`POST demo-purge`

**`overlay/patches.d/59-market-services.mjs`**：给 datafactory、forms 的 `bootstrap/providers.php` 各加 1 行，注册上面两个 Market provider。

**docgen**
- 新建：`docgen-service/app/Market/{routes.php,MarketReply.php,RulePortability.php,Http/RequireMarketToken.php,Http/MarketRulesController.php}`、`tests/Market/DocgenMarketTest.php`。
- 改动：`routes/api.php` 末尾 +1 行 require。
- 接口前缀 `/api/v1/internal/market/docgen`：
  - `GET rules`（导出）
  - `POST rules/import`（导入后为草稿）
  - `POST rules/enable|suspend|resume|delete`
  - `GET rules/{id}/system`、`GET resolve?kind=rule|job|trigger|writeback|follow|link|run_token&id=`
  - 两个解析口也认网关已有的 `X-Docgen-Gateway-Token`，网关的闸门就是用它。

**crontab（E2）**
- 新建：`server/crontab-patches/market-apply-patches.php`、`market-files/configs/{jdy2_market.php,jdy2_market_codec.php}`、`market-files/web/jdy2_market.php`、`market-tests/CrontabMarketTest.php`。
- 入口 `/web/jdy2_market.php`：
  - `?ping=1`
  - `?action=export|import|enable|suspend|resume|delete`
- 编解码：sendmanids、部门、过滤条件中的成员改写成 `role:*` / `dept:*` 占位；`sendtype.__meta` 只在表里有这一列时才处理。

**qrstudio（E3）**
- 新建：`server/market-patches/qrstudio/apply.sh`（幂等，支持 `--check` / `--dry-run`）；`files/main/com/qrstudio/market/**`（11 个 Java 文件）；`files/test/**`（3 个文件，19 例）。
- 上游唯一改动点：`auth/AuthPathMatcher.isPublic()` 插 5 行（锚点补丁）。
- 接口在 `http://127.0.0.1:9218/internal/market/`：
  - `ping`
  - `qr-configs/export|import|suspend|resume|enable|delete`

## 2. 怎么验证的

均在服务器 `/tmp/jdy2-mkt-MG/<子目录>` 中进行，用完已删。

**网关**
- 环境：`git -C /opt/jdy2/newcube archive bc5cfeb backend` 导出干净上游，rsync 本地 overlay，`cp -a` vendor 后 `composer install`。
- 补丁：`node overlay/patch-upstream.mjs --newcube` 连跑两次。第二次网关部分全部显示「已打过」，没有失败；17 的三处都已落地。services 部分报「文件不存在」，是因为这次只导出了 backend。
- `php -l` 全部新文件通过。
- `MarketGatewayTest`：25 个通过（234 个断言）。
- 全量 phpunit 改前改后对比：
  - 基线（拿掉 MG 文件和 providers 那一行）：239 个，18 失败。
  - 加 MG 后：264 个，18 失败，失败清单逐条一致。
  - 另用 `MARKET_LICENSE_ENFORCE=on`、market 地址指向不存在的端口再跑一次：仍是同样的 18 个。
  - 5 个 PHPUnit warning 是 mac 打包带进去的 `._*` 文件，基线里也有。

**其余服务（子任务汇报）**

| 服务 | 结果 |
|---|---|
| ai-service | 全量 835 passed 改前改后相同；`tests/Market` 24 passed（RouteCoverageTest 仍通过） |
| datafactory | 333→339 个用例，129 错误 / 4 失败，与基线逐条一致（错误来自上游迁移查 information_schema，sqlite 跑不了） |
| forms | 232→240 个用例，2 失败，与基线一致 |
| 59 补丁 | 干净上游 `--check` rc=0；连跑两次 rc=0，第二次全部「已打过」 |
| docgen | 全量 73 passed 不变；`tests/Market` 9 passed |
| crontab | market-tests 12 passed；partner-notify 9 个、billing 9 个仍全过；应用器连跑两次 rc=0，`--check` rc=0；`php -S 127.0.0.1:19417` 冒烟 ping / 403 / 404 / 422 符合预期 |
| qrstudio | `apply.sh` 两次幂等；`./mvnw -o` 离线 package 通过；全量单测 267→286，唯一失败 `QrConfigCreateIdempotencyTest…:237` 在基线就有；未启动 jar（需要 MySQL） |

## 3. 与契约不一致的地方及理由

1. **挂载顺序里的 `subscription.write.guard`**
   - 它是上游路由级中间件，不在 middlewarePriority 里，实际在所有 api 组中间件之后执行，也就是在闸门之后。
   - 没有把它塞进 priority：那样会连带改变 billing / 委托守卫的先后。
   - 后果：套餐只读且市场授权受限的企业，看到的是市场错误码而不是套餐只读码。两种都是拒绝，不影响安全。
2. **审批办理、审批详情的 system_id 取请求参数。** 前端每个调用都带 system_id，工作流也按它定位实例表，网关没有不打下游就能由 task 反查系统的口。伪造 system_id 等于自己找不到实例，风险低。
3. **认不出系统时放行并记日志，不拦。** 闸门是收费手段，不是安全边界（M3 §5.4 的 fail-open 精神）。
4. **系统列表装饰的排序和过滤只在 on 档生效**；off / shadow 只加字段。原因：off = 不拦不记，不能改变现有界面。
5. **`/users/menu` 不做 license 装饰。** 菜单里没有系统条目，运行态系统清单来自 `system-apps/accessible`，装饰已覆盖那里。
6. **platform-info 多一个内部口令版**（`/api/v1/internal/market/platform-info`），给 installer 用，因为 installer 没有用户 token。
7. **`market/admin/*` 的委托检查先于平台判定**，也返回 `DELEGATE_FORBIDDEN`。
8. **子任务的不一致：**
   - ai-service 路径定为 `/api/v1/internal/tools/...`。`/api/v1/ai/internal/*` 归另一把口令，RouteCoverageTest 还锁了路由数，放进去会混用口令、测试也会失败。
   - docgen 和 qrstudio 各多一个 `enable` 口（导入默认停用，安装收尾要打开）；qrstudio 另多一个 `ping`。
   - crontab 的 `prev_state` 是对象，不是字符串：要精确还原到 timingtask 行。
   - datafactory、forms 的配置和迁移文件名用的是小写 market（如 `jdy2_market.php`、`*_market_*`）；类文件都是 Market 开头。白名单写的是「*Market* 新文件」，请总控确认能接受。

## 4. 需要别的包配合

**W2（之后统一）**
- 设计锁 `Jdy2DelegationDesignLock::targetSystem` 改为调用 `SystemTargetResolver::designTarget()`。现在两处逻辑相同；上游新增设计写接口时，两处都要加。

**MA（market-service）**
- `GET /internal/market/runtime-snapshot?company_id`，返回 `{code:'OK', data:{version, systems:{<sid>:{state, mode, license_id, product_id, expires_at, seats, readonly_since?}}, tools:{<tool_id>:{state, product_id}}}}`。
  - state 用 C2 枚举；mode 为 COPY / MANAGED；`readonly_since` 是 ISO 时间，用来判断审批 30 天办理窗口。
  - 也接受 systems / tools 是列表、元素带 `system_id` / `tool_id` 的形状。
- `GET /internal/market/menu-context?company_id&user_id&company_role&platform_admin`，返回 `{enabled, features, app_market:{visible, items}, partner_center:[...], platform:[...]}`。routeKey 必须在 InjectMarketMenus 白名单里；新增页面先告诉 MG 改白名单。
- 以上两个口认网关带的 `X-Market-Internal-Token`（= `MARKET_INTERNAL_TOKEN`），头里还有 `X-Service-Name: gateway`。
- 授权状态变化后调网关 `POST http://127.0.0.1:8081/api/v1/internal/market/cache-bust`：
  - 头 `X-Market-Internal-Token`；**不能带反代头**，必须直连 8081。
  - 体 `{company_id}` 或 `{company_ids:[]}`。
- `tool-license` 返回 `{code:'OK', data:{tool_id, allowed, state, license_id, product_id}}`，code 不是 OK 时 ai-service 当作「market 不可用」。
- 网关转发时带的头：`X-Market-Gateway-Token`、`X-Company-Id`、`X-User-Id`、`X-Company-Role`、`X-Platform-Admin`、`X-Forwarded-For`。委托会话在网关就被拒，到不了 market。

**MD（部署）**
- 网关 .env，由 apply-overlay 写入，然后 `config:cache`：
  - `ATOMIC_MARKET_URL`
  - `MARKET_GATEWAY_TOKEN` ← `JDY2_MARKET_GATEWAY_TOKEN`
  - `MARKET_INTERNAL_TOKEN` ← `JDY2_MARKET_INTERNAL_TOKEN`
  - `MARKET_LICENSE_ENFORCE` ← `JDY2_MARKET_LICENSE_ENFORCE`，首发写 `off`
  - `MARKET_MENU_INJECT`
- apply-overlay 自检：照 17 补丁头注释里的 `php -r` 命令执行，输出 OK 才通过。
- ai-service .env：
  - `AI_MARKET_TOKEN` ← `JDY2_AI_MARKET_TOKEN`
  - `MARKET_URL`
  - `MARKET_INTERNAL_TOKEN`
  - 不需要迁移。目前按 env 回退读取，以后若改成 `config:cache`，要补 `config/market.php`。
- docgen .env：`DOCGEN_MARKET_TOKEN`。不需要迁移。
- datafactory .env：`DATAFACTORY_MARKET_TOKEN`，然后 `config:cache`，再在主库执行一次：`migrate --force --path=database/migrations/2026_12_11_000001_create_df_market_suspensions_table.php`。
- forms .env：`FORMS_MARKET_TOKEN`，然后 `config:cache`，再在主库执行一次：`migrate --force --path=database/migrations/2026_12_11_000001_create_market_instance_tables.php`。
- crontab：
  - 27 在 `apply-patches.php` 之后运行：`php server/crontab-patches/market-apply-patches.php $CT_ROOT --conf=$JDY2_CONF`，可先跑 `--check`。
  - 口令取自 `JDY2_CRONTAB_MARKET_TOKEN`，写入 `configs/jdy2_market_config.php`。
  - 配置文件 640；建目录 `runtime/jdy2-market`（2770）；3 个新文件加进 php -l 列表。
- qrstudio：
  - 先 `bash server/market-patches/qrstudio/apply.sh /opt/jdy2/qrstudio --dry-run`，再去掉 `--dry-run` 正式应用。
  - 照 16 第 3 步构建（可用 `-o` 离线）。
  - 口令写 `/opt/jdy2/qrstudio/conf/market.env`（`QRSTUDIO_MARKET_TOKEN`，权限 0640，`root:jdy2-qr`）。**不要**写进 `qrstudio.env`，16 每次会用 `cat >` 重写它。
  - 加 systemd drop-in：`EnvironmentFile=-.../market.env`，然后 daemon-reload，**重启 jdy2-qrstudio 后才生效**。
  - 16 `--update` 之后必须重跑 `apply.sh` 并重新构建；`--check` 退出 3 表示没装好，可作为 health 项。
- 建议（04 不在 MD 白名单内，需总控转达）：nginx 加 `location ^~ /qr/internal/ { return 404; }` 作为双保险。

**MI（installer）**
- 各服务内部口的完整路径、形状见第 1 节。
- 停用接口返回的清单原样存进 `ins_suspend_log`，还原时原样传回。
- 调用顺序：导入 → 启用；卸载时先删数据流，再删数据源。
- bulk-patch 每批 ≤500 条；示例数据的 tag 用 `market-demo:<installation_id>`。
- 网关 `platform-info` 用内部口令版。

**MK**
- ai 工具导出格式为 `jdy2.ai_tool.v1`，reads / writes 条目要带 `key`。
- docgen 导出的 `refs`（snake_case 的 sys/col 路径）需要 kit 改写。
- qrstudio 导出用 `sourceSystemId` / `sourceColumnId`，项键为 `qr:<id>`。

**W3 之后 / ToolsController 的拥有者**
- 客户仍能通过 `GET /tools/{id}` 和 `/versions` 看到市场工具的完整提示词，再手工新建一份。要彻底防住，需要在 show / versions 里隐藏市场工具的提示词；网关挡不住这条路。

**MF1**
- 网关错误码：`APP_LICENSE_READONLY`、`APP_LICENSE_SUSPENDED`（`data.renew_url = /app-market/my-apps?license=<id>`）、`MARKET_MANAGED_LOCKED`（423）、`SEAT_LIMIT`、`MARKET_TOOL_COPY_FORBIDDEN`、`DELEGATE_FORBIDDEN`。
- 系统列表新增字段见第 1 节。

## 5. 已知问题

- 闸门对「认不出系统」的请求放行。数据工厂不带 app_id 的列表、审批「我的待办」这类跨系统列表不在闸门范围内。
- 审批办理 30 天窗口依赖 market 在快照里给 `readonly_since`；不给就一直允许办理。
- 席位判断超管要逐个调 `isSuperAdmin`。只在人数超过席位时才查，大名单会慢一些。
- 菜单旧缓存兜底 24 小时：market 挂了期间，开关变化最长 24 小时后才反映到菜单。接口本身由 market 判定，不受影响。
- 子任务遗留：
  - ai-service：`tests/Market` 不在 phpunit.xml 的 testsuites 里，需单独跑；工作流中间步骤记录（ai_tool_run_steps）没剥 URL；单次点数硬上限没做（属 W3 的扣费文件）。
  - forms：Mongo / 租户库没有真跑过，需要 MD 端到端验证。
  - crontab：`resume` 信任 installer 传回的 `prev_state`；真库写路径只做了冒烟。
  - qrstudio：没有实际启动 jar。
  - docgen：规则常量里写死的成员号不会换成占位，靠 G2 泄漏扫描兜底。

## 6. 与 MK Port 对齐（2026-12-07 追加）

这一节对照的是 `packages/jdy-tenant-kit/src/Adapters/Ports/*.php` 里 8 个 Port 的注释，以及 kit 适配器的实际调用。

**总体做法**
- kit 自己做可移植化：成员换成角色占位、sendtype 编解码、id 换成逻辑键。所以各服务新增了「原始模式」：读口返回真实 id 和原串，写口接收 kit 已经映射好的原始数据，不需要 bindings。
- 原来那套「占位 + bindings」的导出导入接口全部保留。
- 下表列的路径都在原白名单文件内，口令、可信企业头、反代头一律 404 这些约定都不变。

| Port 方法 | 服务口（MI 薄映射） |
|---|---|
| **AiToolPort** exportTool | ai `GET /api/v1/internal/tools/{id}/export`。顶层补了 name、description（原 tool 块保留）。升级时导出客户现状要带 `?purpose=mirror`，否则市场工具返回 403。返回 404 或 403 时 MI 返回 null。 |
| importTool | `POST /api/v1/internal/tools/import`，请求体 `{tool: kit 交回的数组, source, license_id, product_code?, existing_tool_id?, sandbox?, idempotency_key?}`，返回 data.tool_id。`tool`、`existing_tool_id` 是这次新加的别名。 |
| deleteTool | 新增 `POST /api/v1/internal/tools/{id}/delete`，幂等；对客户自建工具返回 409。 |
| **DataFactoryPort** listDataSources / listFlows | df `GET /api/v1/internal/market/datafactory/objects?app_ids=4,99`，两种 app_id 约定一次传上来。data_sources 带 **`source_code`**、`fields[{field_code, field_name, field_type}]`，只含 status=1 的字段。 |
| deleteDataset(sys, code) | `POST …/data-sources/delete {app_id, source_codes:[code]}`。**原来只接受 source_ids，这次改成可以按 source_code 删。** |
| flowFields / flowTable | 新增 `GET …/flows/{id}/output`，返回 `{fields:[{fieldId, fieldName, fieldType}], table, materialized}`。fieldId 就是输出列的 field_code，看板绑定用的是同一个值。 |
| deleteFlow | 新增 `POST …/flows/delete {app_id, flow_ids}`。 |
| getFlow / saveFlow / publishFlow / scheduleFlow / registerDataset | 用上游现有路由，本机直连 datafactory，带 X-Company-Id 和 X-User-Id。 |
| **MigrationPort** listInstances | forms 新增 `POST /api/v1/internal/market/instances/query {system_id, column_id, field_ids, key_by:"id", cursor, limit≤500}`，返回 `{items:[{id, values:{fld_x}}], next}`。 |
| bulkPatch | `POST …/bulk-patch {key_by:"id", patches:[{id, values:{fld_x: v}}], migration_id, idempotency_key}`。**按字段 id 改**，服务端按表单定义换成 root_values 实际的存储键；返回 data.changed。原来按 code 写的形状保留。 |
| **DemoDataPort** listInstances | `POST …/query {with_subforms:true}` → `[{id, root_values, subform_values}]` |
| createInstance | `POST …/demo-seed`，`rows:[{root_values, subform_values}]`；返回的 `inserted[i]` 就是 mongo_instance_id。 |
| deleteInstance | `POST …/demo-purge {instance_ids:[id]}`。只删市场登记过的示例数据。 |
| **MessagePort** listMessages | crontab `GET web/jdy2_market.php?action=list&system_id=`，返回原始行，**sendtype、sendmanids 都是原串**。 |
| addMessage | `POST ?action=add {message}`，返回 201 和新 id（不需要按标题回查）。接收真实成员号；库列名和前端拼错的字段名（imageUr1、clickAetionWrl、specifial…）都认。新规则默认停用。 |
| setEnabled / deleteMessage | `POST ?action=set_enabled {id, enabled}` / `POST ?action=delete {ids}` |
| **DocgenPort** listRules | docgen `GET /api/v1/internal/market/docgen/rules?system_id=&raw=1`，返回真实 id，config 原样（actor.user_id 不换占位）。 |
| createRule / setEnabled / deleteRule | `POST …/rules/create {rule}`（返回 201 和 id，默认草稿）/ `POST …/rules/set-enabled {id, enabled}` / `POST …/rules/delete {ids}` |
| **QrCodePort** listConfigs | qrstudio `GET /internal/market/qr-configs/export?system_id=&raw=1`，返回 snake_case 原始行，含 id、`display_fields`、`expires_date`。 |
| createConfig / setEnabled / deleteConfig | `POST …/raw-create {config, enable:true}`；`POST …/enable`；新增 `POST …/disable`（按包停用，以后 resume 不会把它打开）；`POST …/delete` |

**测试结果（服务器 `/tmp/jdy2-mkt-MG/`，用完已删）**

| 服务 | 结果 |
|---|---|
| ai-service | tests/Market 28 个通过；全量 835 个改前改后相同 |
| datafactory | 333 → 343 个用例，新增 10 个；失败 129 错 / 4 败，与基线逐条相同 |
| forms | 235 → 246 个用例，新增 11 个；失败 2 个，与基线相同 |
| docgen | 全量 73 个通过不变；tests/Market 10 个通过 |
| crontab | market-tests 13 个通过；partner-notify、billing 各 9 个仍通过 |
| qrstudio | 267 → 289 个用例，只有上游原有的那 1 个失败 |

**仍对不上，需要 MK 改**
1. **`Message::splitSendmen` 的格式。** 它只认 `m:1,m:2,f:x`。现网还有两种格式：「指定人员」存的是纯 `11,12`；其他范围是分号分组的 `m:11,12;d:3;f:x`。按现在的拆法会漏掉成员号，并把 `d:`（部门）当成字段。临时办法：MI 调 list 时加 `&sendmanids_format=kit`，返回会规范成 `m:11,m:12,d:3,f:x`。但 kit 仍需要把 `d:` 当作部门引用来处理。
2. **`QrCode::export` 没有跳过「查看单条」**（purpose=view_single）。这种配置绑的是源企业的具体记录，安装时 raw-create 会返回 422。建议 kit 导出时直接跳过；或者由 MI 容错。

**需要 MI 注意**
- **幂等键：** kit 不传 idempotency_key。importTool、createConfig、addMessage、createRule 建议都用「安装任务 id + 包内键」作幂等键，防止重试时重复创建。
- **bulkPatch：** Port 签名里没有 migration_id，由 MI 补上（用安装或升级号生成）。
- **示例数据状态：** 服务端缺省是 submitted，kit 说默认草稿，MI 要显式传 status。
- **flowTable：** 是否以 materialized=true 为准，由 MI 决定。
- **docgen 规则启用：** `set-enabled true` 必须带 X-User-Id，且这个人要有表单设计权限。
- **sendtype 存不下：** 现网企业库没有 sendtype 列，addMessage 时会丢弃 sendtype，回包里 `sendtype_stored=false`。
- **mirror 导出：** 只在升级时导出客户现状才对 AI 工具带 `purpose=mirror`；上架打包时不要带，否则买来的工具可能被重新上架。
