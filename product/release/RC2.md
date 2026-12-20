# RC2：AI 生成增强 + 手机 H5 + 短信登录/找回 发版切分（2026-12-08）

基线 HEAD = `31fc500`（委托第二批）。只读分析：没有执行任何改变 git 状态的命令（add / commit / stash / checkout / reset 都没用），真实 index 没碰；patch 检查只在临时 index `GIT_INDEX_FILE=/tmp/rc2-index`（`git read-tree HEAD`）上做。
独立性验证在服务器 `/tmp/jdy2-rc2/`，用的临时库是 `jdy2_tmp_rc2_ai`、`jdy2_tmp_rc2_users` 和临时账号 `jdy2_tmp_rc2`，验证完都已删除。没改 /opt/jdy2 和 /etc，没重启服务，没跑 server/*.sh，没读出或打印任何密钥。

产出（都在 `product/release/`）：
- `RC2-files.txt`：506 个整文件路径，另加本文件（可选），一行一个，没有通配符。
- `RC2-mixed.patch`：3 个混合文件，只取本次的内容。在临时 index 上 `git apply --cached --check` 已通过。
- `RC2-files.sha256`：清单里 506 个文件在验证时的 sha256。推广 PV/PR 包和市场 MD 包还在写，所以提交前要先核对一遍。
- 本文件。

## 1. 清单统计

| 分组 | 个数 | 说明 |
|---|---|---|
| ai-service | 96 | AG1 / AG2 / AIK / XA。已修改 28 个（除 `ToolsController`、`Tools/Runtime/ToolRunner`、`routes/api.php` 外的全部修改），新增 68 个（`Domain/{Attachments,CapabilityFit,Context,CustomPage,Research,Rules}`、`Infrastructure/Llm`、6 个迁移 `2026_12_11_1000xx/2000xx`、`routes/ai_context.php`、`routes/ai_rules.php`、8 个测试等） |
| page-service | 19 | 已修改 15 个，新增 4 个（`SpecPagesController`、`RequireAiInternal`、`AutoPublisher`、`SpecRunsTest`） |
| 网关和 users-service 的 overlay：短信 | 13 | SL / XS：`Jdy2SmsAuth*`、迁移 `2026_12_10_300001`、`Jdy2PublicAuthFlowGuard`（默认 off） |
| 网关 overlay：AI 菜单 | 3 | `Jdy2GatewayResponseFilter`、`config/jdy2_guard.php`（AIK 菜单键加上 XS 的 `public_sms_flows` 默认 off，都属于本次）、`Jdy2AiMenuGatewayTest` |
| patches.d | 3 | `27-sms-auth.mjs`、`81-ai-models-platform.mjs`、`82-ai-rules.mjs` |
| PC 前端 overlay | 3 + 17 | 短信：`jdy2-sms-auth.ts`、`hooks/business/jdy2-sms-captcha.ts`、`login/modules/jdy2-sms-login.vue`。AI：studio 的 2 个挂载点和 6 个组件、`ai-system` 下 3 个文件、`ai-settings/rules`、`platform-manage/ai-{models,rules}`、`ai-context.ts`、`ai-rules.ts` |
| server | 7 | `03-backend.sh`、`04-fpm-nginx.sh`、`08-ai-service.sh`、`22-page-service.sh`、`apply-overlay.sh`、`jdy2.conf.example`、`29-mobile-h5.sh`（新） |
| 文档 | 15 | `product/17-AI生成增强契约.md`、`product/ai-handoff/*`（9 个）、`product/mobile-handoff/*`（6 个） |
| mobile-h5 | 330 | HEAD 里没有 mobile-h5，整个目录都是新增。`node_modules`、`dist`、`unpackage`、`singlePage copy 2.html`（里面有账号口令）都被 `.gitignore` 挡掉 |
| 合计 | **506** | 已修改 56 个，新增 450 个。另有 `RC2.md` 1 个、混合文件 3 个，提交后共 **510 个文件** |

逐个核对的依据：契约 17 白名单、各交接单的文件清单，再加上 `git status -uall` 交叉核对。所有已修改文件的 diff 都逐个 grep 过 market / MG / MS2 / MI / MKI / promo / referral / invite。

**核对后不进本次的文件**（这些都不提交）：

- **市场**：
  - ai-service：`ToolsController.php`、`Tools/Runtime/ToolRunner.php`（只有 MS2 / MKI 的市场改动）、`app/Market/**`、`routes/market.php`、`tests/Market/**`
  - billing-service、docgen-service、installer-service 下的全部改动，包括 `TaskController.php`（见下面单独一条）
  - market-service、kit 的 `Adapters/Archive/Inventory/Mapping/Merge3/Portable/Security`
  - 网关：`Market*`、`InjectMarketMenus`、`EnforceMarketLicense`、`MarketClient`、`jdy2_market.php`、`SystemTargetResolver.php`（文件头写明属于市场 MG 包）
  - forms 和 datafactory 的 Market overlay
  - patches.d 的 `17`、`59`、`79`
  - vueweb：`market*`、`tenant-diff`、`billing.ts`、`billing.d.ts`、`plan-center/orders-tab.vue`、`billing-settlements`
  - server：`crontab-patches/market-*`、`market-patches/`、`seed/market/`
  - `server/26`、`server/27` 现在不存在
- **推广**：
  - partner-service 的全部改动（`NewLeadService`、`MenuContext`、`MetricCatalog`、`Promo`、`Referral` 等）
  - `InjectPartnerMenus.php`（只加了 PV 的两个菜单键）
  - `jianji/`、`promo-video/`
  - `mobile-h5/pages/invite/**`（PR 包，2026-12-08 01:05 新出现）
- **其它**：`product/partner-handoff/00-总控联调清单.md`（委托第二批部署记录）、`product/0x-*`、`15`、`18`、`19` 等方案文档、`market-handoff/`。

**TaskController 现状**：
- HEAD（31fc500）已经是 RC 回退后的写法，即 `Rule::in($this->registry->kinds())`，带 RC 注释。
- 工作区里的改动全部是市场 MI 的：去掉了 RC 注释，加了 `instanceof \App\Market\Tasks\MarketHandler` 拦截。
- 和本次无关，**不进清单，也不进补丁**，提交后保持 HEAD 版本。

## 2. 混合文件（RC2-mixed.patch）

| 文件 | 本次取什么 | 留在工作区的 |
|---|---|---|
| `ai-service/routes/api.php` | 末尾 3 行：空行、`require ai_context.php`（AG1）、`require ai_rules.php`（AG2） | 市场 MG 的 `require __DIR__.'/market.php'`。只提交本次时 `routes/market.php` 不存在，如果带上这一行，ai-service 整个起不来 |
| `mobile-h5/pages.json`（新文件） | 整文件，按推广 PR 改动之前的版本新建（291 行），与服务器验证用的源码逐字节相同 | PR 包 01:04 加的 `pages/invite/index` 页面声明 |
| `mobile-h5/router/guard.js`（新文件） | 同上（440 行） | PR 包加的免登录白名单 `'/pages/invite/index'` |

重点核对过、确认是**纯本次内容**的文件（整文件进清单）：

| 文件 | 核对结果 |
|---|---|
| `ai-service/bootstrap/providers.php` | 第二批已经提交了 W3 那一行，现在的 diff 只有 AG1 的 `LlmServiceProvider` 1 行 |
| `ai-service/app/Http/Middleware/PlanGate.php` | 只有 AG1 / AG2 / XA 的 COSTLY 和 FREE 模式，没有市场的 |
| ai-service 里被 AG 改过的 Stages、Pipeline、Publish、Jobs、TenantWriter 等 | 都没有市场内容。市场只改了 `ToolsController` 和 `ToolRunner` 两个文件，这两个都不提交 |
| `server/apply-overlay.sh` | 只有 XS 的短信段：`sms_auth_write_env`、`sms_auth_migrate`、public_sms_flows 默认 off |
| `server/jdy2.conf.example` | XS 的短信段加上 XA 的 AI 段（键名和注释，没有值） |
| `server/03-backend.sh` | XS：`JDY2_PUBLIC_SMS_FLOWS` 默认 off，写 `JDY2_SMS_LOGIN` / `JDY2_SMS_RESET_PASSWORD` |
| `server/04-fpm-nginx.sh` | XS：IPv6 /64 分桶、短信限速只数 code/send/reset-password、`/m/` 的 include（MH_INC） |
| `server/08-ai-service.sh`、`server/22-page-service.sh` | AIK / XA |
| `jdy2_guard.php`、`Jdy2GatewayResponseFilter.php` | AIK 和 XS 的内容，没有市场、推广的 |
| `lib.sh`、`sync-src.sh`、`health.sh`、`harden.sh`、`update.sh`、`07-cron.sh`、`05-frontend.sh` | **没有改动**（跟 HEAD 一样），MD 的「市场段」目前还没写进这些公共脚本。08 / 22 / apply-overlay 新用到的函数（`ensure_conf_secret`、`env_same`、`set_env`、`artisan`、`need_marker`、`need_route`、`php_lint`、`conf_has_val`、`env_eq_val`）在 HEAD 的 lib.sh 或脚本自身里都有定义 |

提交命令（总控执行）：

```bash
cd /Users/apple/Desktop/claude-project/low-code
shasum -a 256 -c product/release/RC2-files.sha256 | grep -v ': OK$'   # 应该没有输出；有 FAILED 就先看是不是 PV/PR/MD 又改了，再决定要不要改成走补丁
grep -v '^#' product/release/RC2-files.txt | sed 's/[[:space:]]*#.*$//' | grep -v '^$' | tr '\n' '\0' | xargs -0 git add --
git apply --cached product/release/RC2-mixed.patch
git diff --cached --stat | tail -1     # 预期 510 个文件（506 + RC2.md + 3 个混合）
git diff --cached --name-only | grep -Ei 'market|promo|referral|invite|jianji|/Tools/|ToolsController|TaskController|InjectPartnerMenus|MenuContext'   # 应该没有输出
git commit -m "feat: AI 生成增强（Kimi 主备、附件、联网、生成规则、能力匹配、自定义页面）+ 手机 H5 + 短信登录/找回"
```

提交后：
- `ai-service/routes/api.php` 在工作区仍显示 M（剩下市场那一行）。
- `mobile-h5/pages.json`、`mobile-h5/router/guard.js` 显示 M（剩下 PR 的两处）。
- `mobile-h5/pages/invite/` 仍是 untracked。
- `RC2-files.txt`、`RC2-mixed.patch`、`RC2-files.sha256` 不在清单里，提交后留在工作区（untracked）。
- 以后市场 MG 提交时，`routes/api.php` 里 market 那一行要放在 `ai_context` 前面还是后面都可以（market.php 注释要求「在业务路由之后」，两种都满足）。

## 3. 独立性验证（服务器 /tmp/jdy2-rc2，验证完已删除）

源码树的做法：
1. 本地 `git archive HEAD` 解开，叠上清单里的 506 个文件，再 `patch -p1` 打上 mixed.patch（内容等同于「HEAD + 清单 + 补丁」提交后的树）。
2. rsync 到服务器的 `/tmp/jdy2-rc2/src`。
3. 树里 grep `App\Market`、`MarketTasks`、`Market*::`、`InjectMarketMenus`、`Promo\`、`Referral\`、`SystemTargetResolver`（范围：ai / page / overlay / patches / server），**0 处**。
4. `ExternalAiGate` 用到的 `App\Tools\Access\ExternalAiConsent` 在 HEAD 里已经有。

| 项 | 结果 |
|---|---|
| ai-service 全量 | vendor 从现网 `cp -a` 后 `composer install` 补 dev 依赖，sqlite 内存库：**897 个全过**（20902 assertions），与 XA 报告一致。`route:list` 正常，AI 新路由 28 条，`RouteCoverageTest` 通过（这个测试会抓 PlanGate 引用了不存在路由的情况） |
| page-service 全量 | **25 个全过** |
| users-service `Jdy2SmsAuthTest` | **OK（30 tests, 227 assertions）** |
| users-service 全量 | 202 tests，**11 个失败**，逐条就是基线那 11 个上游老用例：AuthAccountLogin、AuthFlow、AuthRegister、UserImportBatch、UserProvisionByMobile×2、UserUpdateMobile、WechatMemberBind×3、WechatOpenid |
| 网关全量 | 256 tests（不含市场的 25 个用例），**18 个失败**，逐类与基线相同：DashboardRuntimeQuery×5、FormDesignerMaintain×1、FormsGateway×5、MemberMenuGrant×2、SystemApps×4、SystemColumns×1。`Jdy2AiMenuGatewayTest` 和 `Jdy2SmsAuthGatewayTest` 合计 16 个全过。`route:list` 正常，`auth/sms` 有 5 条新路由 |
| 补丁幂等 | 网关：`/opt/jdy2/newcube` 用 `git archive HEAD` 导出，叠本树 overlay，`patch-upstream --newcube` 第一次新打 128 处，第二次 **新打 0 处**（已打过 128 处）。按 apply-overlay 的做法再 rsync 一次 overlay 后打补丁，仍是 0 处。27 的 marker：网关和 users 的 providers 各 1 处，SmsBaoSender 2 处。vueweb：第一次新打 289 处，第二次 **新打 0 处**（已打过 290 处）。81 / 82 的 marker 在 platform-manage/routes.ts、zh-cn、en-us 各 2 处。27 在 login/index.vue 7 处、reset-pwd.vue 3 处 |
| 迁移 | 临时库 `jdy2_tmp_rc2_ai`：全量 migrate → 6 个 `2026_12_11_*` Ran → rollback --step=6 → 再 migrate，都通过。临时库 `jdy2_tmp_rc2_users`：全量 migrate（含 300001）→ 单独 rollback 300001 → 再 migrate，都通过，有 `jdy2_sms_auth_codes` 和 `jdy2_sms_auth_logs` 两张表。临时库和临时账号已删 |
| vueweb | `/opt/jdy2/vueweb` 用 `git archive HEAD` 导出，软链 node_modules，叠本树 overlay（含现网 overlay 里的 WPS SDK）后打补丁。`vite build --mode prod` **成功**。elegant 生成了 `platform-manage_ai-models`、`platform-manage_ai-rules`、`ai-settings_rules`（共 12 处）。`vue-tsc --noEmit --skipLibCheck`：全部 168 条，**src 167 条（≤170）**；本次的文件（ai-studio、ai-settings、ai-system、platform-manage/ai-*、ai-context.ts、ai-rules.ts、jdy2-sms-*、补丁改过的 login/index.vue 和 reset-pwd.vue）**0 条**，剩下的都是上游存量（form-designer、locales 缺键、wechat 路由类型等） |
| mobile-h5 | `npm ci`（990 包，锁文件含 dompurify）后 `npm run build:h5` **成功**，产物 3.7 MB。`index.html` 没有内联脚本，只有 `/m/assets/…` 和 `/m/static/config/app-config.js` 两个外链。`static/h5` 已被去掉，产物里有 `/auth/sms/code` 和 DOMPurify。产物里没有 invite 页面（promo 字样只出现在问卷 NPS 的 `promoters` 里） |
| `bash -n` | 树里 `server/*.sh` 共 35 个全过（03、04、05、07、08、22、29、apply-overlay、lib、sync-src、health、harden、update 都在内） |
| `php -l` | 清单里 128 个 PHP 文件，加上混合的 `routes/api.php`，都通过 |
| 现网对比（只读） | `/opt/jdy2/page-service` 和 HEAD 比：只差本次的 19 个文件；另外现网多一个 `toolchain/dist`，所以**不要用 rsync --delete 镜像**。`/opt/jdy2/ai-service`：现网没有 HEAD 以外的文件。`/opt/jdy2/mobile-h5` 不存在，H5 是第一次部署 |

## 4. 部署步骤草案（每一步都要先经用户同意；**以下命令都没有执行**）

前提：
- 开关保持关闭：`JDY2_SMS_LOGIN` / `JDY2_SMS_RESET_PASSWORD` 不写或写 false；H5 的 `app-config.js` 三个开关都是 false；`JDY2_AI_PRIMARY=deepseek`。
- 部署后行为：生成主链路仍是 DeepSeek 主、Kimi 备；短信登录不可见；`/m/` 只能账号密码登录。

| # | 步骤 | 体检 |
|---|---|---|
| 0 | **备份**，建 `/root/jdy2-prerc2-<日期>`：<br>· 库：ai-service 库、users 库、page-service 库（mysqldump）<br>· `.env`：`/opt/jdy2/{ai-service,page-service}/.env`、`newcube/backend/.env`、`newcube/services/users-service/.env`<br>· 配置：`/opt/jdy2/jdy2.conf`、`/etc/nginx/conf.d/jdy2-*`、`/etc/cron.d/jdy2-*`<br>· 代码：`/opt/jdy2/{ai-service,page-service,overlay,bin}`（不含 vendor）、`newcube/backend/bootstrap/providers.php`、`users-service/bootstrap/providers.php`、`users-service/app/Domain/Auth/SmsBaoSender.php`<br>· 前端：vueweb 当前的 dist<br>然后把 `/opt/jdy2/src` 换成新提交的 `git archive`，旧的留作 `src.prev-rc2`。**只有用归档提交的方式，才能保证市场、推广的未提交文件不上服务器** | `test ! -e /opt/jdy2/src/market-service && test ! -e /opt/jdy2/src/ai-service/app/Market && test ! -e /opt/jdy2/src/ai-service/routes/market.php && test ! -e /opt/jdy2/src/mobile-h5/pages/invite && test ! -e /opt/jdy2/src/overlay/patches.d/79-market-fe.mjs && ! grep -q market.php /opt/jdy2/src/ai-service/routes/api.php && echo CLEAN` |
| 1 | `sync-src.sh bin`、`sync-src.sh overlay`、`sync-src.sh ai-service`。partner、installer、packages、billing 本次没变，**不同步** | `ls /opt/jdy2/overlay/patches.d/ \| grep -E '^(17\|59\|79)-'`（应为空）；`ls /opt/jdy2/overlay/patches.d/{27,81,82}-*`；`ls /opt/jdy2/bin/29-mobile-h5.sh` |
| 1b | **page-service 不归 sync-src 管**，手工从 `/opt/jdy2/src/page-service/` 拷 19 个文件（逐个 `install -m 644`，属主与现有文件一致；不要镜像删除）：<br>· `app/Billing/{AiService,PageBilling}.php`<br>· `app/Http/Controllers/SpecPagesController.php`（新）<br>· `app/Http/Middleware/RequireAiInternal.php`（新）<br>· `app/Llm/{ModelGateway,ModelRegistry}.php`<br>· `app/Page/Assistant/{Assistant,AutoPublisher(新),RunCloser,RunSink,Tools}.php`<br>· `app/Support/Billing/BillingClient.php`<br>· `bootstrap/app.php`、`config/{assistant,models}.php`、`routes/api.php`、`phpunit.xml`<br>· `tests/Feature/{BillingIntegrationTest,SpecRunsTest}.php` | `diff -rq --exclude=vendor --exclude=.env --exclude=storage --exclude=cache --exclude=toolchain /opt/jdy2/src/page-service /opt/jdy2/page-service \| grep -v '^Only in /opt/jdy2/src/page-service/tests'`（应为空） |
| 1c | **mobile-h5 不归 sync-src 管**，第一次部署：`rsync -rlt --exclude node_modules --exclude 'cli/node_modules' --exclude dist --exclude dist.new --exclude dist.old --exclude unpackage --exclude .npm-cache /opt/jdy2/src/mobile-h5/ /opt/jdy2/mobile-h5/`（这一步与 29 头部写的 push-dir 等价） | `test -f /opt/jdy2/mobile-h5/cli/package-lock.json && test ! -e /opt/jdy2/mobile-h5/pages/invite && echo OK` |
| 2 | **jdy2.conf**（只写键名，值由用户或脚本定）：<br>· `JDY2_PUBLIC_SMS_FLOWS=off`：显式写上。新脚本不写也是 off<br>· `JDY2_AI_PRIMARY`：写 deepseek。不写的话 08 会自动追加 deepseek<br>· `JDY2_SMS_LOGIN`、`JDY2_SMS_RESET_PASSWORD`：本次不写，或写 false<br>· 不用手写、由脚本生成或回填：`JDY2_PAGE_INTERNAL_AI_TOKEN`（08 / 22 用 ensure_conf_secret 生成）；`JDY2_PAGE_MOONSHOT_API_KEY`（08 回填）<br>· **注意**：线上 Kimi 密钥只在 `page-service/.env` 的 `MOONSHOT_API_KEY` 里，jdy2.conf 没有。08 会按 `JDY2_AI_KIMI_API_KEY` → `JDY2_PAGE_MOONSHOT_API_KEY` → page `.env` 的顺序取，写进 ai-service 的 `KIMI_API_KEY`，并且只在取自 page `.env` 时回填 `JDY2_PAGE_MOONSHOT_API_KEY`。所以 `JDY2_AI_KIMI_API_KEY` **留空**，免得两把不一致<br>· 可选：`JDY2_AI_ATTACH_RETENTION_DAYS`、`JDY2_AI_ATTACH_MAX_COMPANY_MB`、`JDY2_AI_CONTEXT_REQUIRE_CONSENT`、`JDY2_AI_KIMI_CHAT_MODEL`、`JDY2_AI_KIMI_VISION_MODEL`、`JDY2_AI_KIMI_BASE_URL`<br>· 不要写：`JDY2_PAGE_AI_KEYS_OVERWRITE`（只在轮换密钥时临时用） | `grep -E '^(JDY2_PUBLIC_SMS_FLOWS\|JDY2_AI_PRIMARY\|JDY2_SMS_LOGIN\|JDY2_SMS_RESET_PASSWORD)=' /opt/jdy2/jdy2.conf` |
| 3 | `bash /opt/jdy2/bin/08-ai-service.sh`，它会做：<br>· 写 `KIMI_*`、`AI_MODELS_PRIMARY`、`PAGE_INTERNAL_AI_TOKEN`、`AI_CONTEXT_REQUIRE_CONSENT`<br>· migrate，并核对 6 个 `2026_12_11` 迁移<br>· 写 `/etc/cron.d/jdy2-ai-attachments-prune`<br>· reload php-fpm、`queue:restart`<br>之后可以再跑 `18-ai-tool-worker.sh`，把小工具 worker 一并换上新代码 | 日志里有「Kimi：KIMI_API_KEY 有（N 位，来自 page-service/.env）」、「主模型：deepseek」、「AI 生成增强：6 个迁移已执行」；`grep -c LlmServiceProvider /opt/jdy2/ai-service/bootstrap/providers.php`（1）；`grep -c market /opt/jdy2/ai-service/routes/api.php`（0）；`cd /opt/jdy2/ai-service && php artisan migrate:status \| grep 2026_12_11`；`curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:9213/api/v1/ai/meta` |
| 4 | `bash /opt/jdy2/bin/22-page-service.sh`：总是写 `AI_INTERNAL_TOKEN`、写 `PAGE_INTERNAL_AI_TOKEN`；已有的 MOONSHOT 等密钥不覆盖 | 日志里有「专用内部口令一致」；`bash -c 'source /opt/jdy2/bin/lib.sh; env_same PAGE_INTERNAL_AI_TOKEN /opt/jdy2/ai-service/.env /opt/jdy2/page-service/.env && echo 一致'`；page-internal 不带口令时应返回 403：`curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1:${JDY2_PAGE_PORT:-9224}/api/v1/page-internal/spec-capability` |
| 5 | `bash /opt/jdy2/bin/apply-overlay.sh all`：<br>· 网关：短信 Provider、AI 菜单、`AUTH_PUBLIC_SMS_FLOWS=off`<br>· 27 补丁（含 SmsBaoSender 掩码）<br>· users 迁移 300001 和 `sms_auth_migrate` 自检<br>· composer dump-autoload、optimize:clear<br>· frontend 段：打 27 / 81 / 82 补丁<br>03 **不用跑**：它写的两个短信键 apply-overlay 也会写，而 03 会对 8 个后端做 composer 和 migrate，影响面大 | `AUDIT_WARN` 为 0；日志有「overlay/sms-auth：…Provider / 路由 / 掩码补丁在」；`grep -E '^AUTH_PUBLIC_SMS_FLOWS=' /opt/jdy2/newcube/backend/.env`（off）；`cd /opt/jdy2/newcube/services/users-service && php artisan migrate:status \| grep 300001`；`curl -s http://127.0.0.1:8081/api/v1/auth/sms/options`（`sms_login:false`，`channel_ready:false`） |
| 6 | `bash /opt/jdy2/bin/04-fpm-nginx.sh`：IPv6 /64 分桶，短信限速只数发码和找回 | `nginx -t`；`grep -c jdy2_rl_ip /etc/nginx/conf.d/jdy2-00-security.conf` |
| 7 | `bash /opt/jdy2/bin/29-mobile-h5.sh`：<br>· 第一次跑会建系统用户 `jdy2-build`<br>· npm ci、build:h5，产物切到 `dist`<br>· 写 `jdy2-mobile-front.inc`，在 front 和 domain 两个站点里各加一行 include<br>· `nginx -t` 后 reload<br>以后再跑 04 会自动保留这行 include | `curl -sI http://127.0.0.1:5174/m \| grep -i location`（`/m/`）；`curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:5174/m/`（200）；`grep -c jdy2-mobile-front.inc /etc/nginx/conf.d/jdy2-front.conf /etc/nginx/conf.d/jdy2-domain.conf`；`grep -E 'SMS_LOGIN\|SMS_RESET_PASSWORD\|WECHAT_OA_LOGIN' /opt/jdy2/mobile-h5/dist/static/config/app-config.js`（都是 false） |
| 8 | `07-cron.sh`：本次不用跑。脚本没改，附件清理的 cron 由 08 单独写 | `cat /etc/cron.d/jdy2-ai-attachments-prune` |
| 9 | `bash /opt/jdy2/bin/05-frontend.sh`：vueweb 重建（登录页的短信页签和找回密码、AI 页面） | `grep -c "platform-manage_ai-models\|ai-settings_rules" /opt/jdy2/vueweb/src/router/elegant/routes.ts`；`grep -rl '/auth/sms/options' /opt/jdy2/vueweb/dist/assets \| head -1` |
| 10 | `bash /opt/jdy2/bin/harden.sh`（权限归位）；`bash /opt/jdy2/bin/health.sh` | health 全绿 |

**上线后检查项**：
- 平台超管登录 → 平台管理 →「AI 模型主备」：
  - 顶部显示「原模型（DeepSeek）主、Kimi 备」。
  - 点「探测全部提供方」（会消耗少量点数，记在平台企业）。Kimi 每一行都通过、回复是 JSON 之后，才按 XA §5 切到 `JDY2_AI_PRIMARY=kimi` 并重跑 08。
  - 如果报 `param_rejected`，在 ai `.env` 设 `KIMI_JSON_MODE=false`。
- 企业端：
  - AI 系统设置页有「生成规则」和「附件与联网」两个入口。
  - studio 里能上传附件，并且能看到「会发送给第三方大模型」的提示。
  - 在测试企业里生成一次，看能力匹配卡。
  - 自定义页面在 `JDY2_PAGE_AI_COMPANIES` 白名单外时显示「只出需求书」。
- 日志：
  - `grep -h 'ai.llm.failover\|ai.llm.primary_resting\|ai.context.consent_lookup_failed' /opt/jdy2/ai-service/storage/logs/laravel-*.log | tail`
  - 第二天 03:20 以后看 `ai-attachments-prune.log`。
- 登录：
  - PC 登录页没有「短信登录」页签；点「忘记密码」提示「暂未开放」。
  - `/api/v1/auth/register`、`/auth/reset-password` 返回 403 `PUBLIC_SMS_FLOW_CLOSED`。
- 手机：
  - 手机浏览器打开 `https://<域名>/m/`，跳转到登录页，账号密码登录后看首页、工作台、我的。
  - 微信内置浏览器、iOS 扫码、审批的同意 / 驳回 / 转交都还没有真机测过（见 H1 / H2），用测试企业走查一遍。
- 菜单：平台超管能看到「AI 模型主备」「AI 生成规则」；普通企业管理员看不到这两项。

**回滚**：
1. 代码：
   - `/opt/jdy2/src` 换回 `src.prev-rc2`，重跑 `sync-src.sh bin`、`overlay`、`ai-service`。
   - page-service 的 19 个文件从备份拷回（新增的 4 个删掉）。
   - 然后重跑 08、22、`apply-overlay.sh all`、05。
2. 配置：`jdy2.conf` 和 4 个 `.env` 从备份恢复后，相应服务 `optimize:clear`。删掉 `/etc/cron.d/jdy2-ai-attachments-prune`。
3. nginx：
   - 删掉 front 和 domain 站点里的 `jdy2-mobile-front.inc` include 行（或者从备份恢复 `/etc/nginx/conf.d/jdy2-*`）。
   - 想保留 IPv6 分桶的话，用旧版 04 重渲染。
   - 最后 `nginx -t && systemctl reload nginx`。`/opt/jdy2/mobile-h5`、`mobile-h5-build` 留着也没有影响。
4. 库：新表不用删，旧代码不会读：ai 的 6 张或组表、users 的 `jdy2_sms_auth_*`。确实要删，用 `migrate:rollback --path=<对应迁移文件>` 单独回退，**不要按 step 回退**，免得误退别的迁移。
5. 只想关功能、不想回滚代码的话：
   - Kimi：`JDY2_AI_PRIMARY=deepseek` 重跑 08（这就是缺省），或者在「AI 模型主备」页选「自动」。
   - 短信：开关本来就是关的。
   - H5：把 `/m/` 的 include 行注释掉，再 reload nginx。

## 5. 风险和提醒

- **工作区还在变**：
  - 推广 PR 包在验证期间（01:04）改了 `mobile-h5/pages.json` 和 `router/guard.js`，所以这两个文件改为走补丁。
  - 提交前**一定要跑** `shasum -c RC2-files.sha256`。再有文件变了，先确认改的人是谁：是本次的就重新验证；是 PV / PR / MD 的，就把这个文件改成走补丁。
  - `server/` 下的公共脚本目前没有市场段。如果 MD 在提交前写进了 apply-overlay、04、lib 这些文件，校验和会报 FAILED。
- vue-tsc：本次的树 src 167 条。AIK / SL 当时数到的 171 条里含市场在制文件，本次的树里没有这些文件，00 清单里「vue-tsc src 171」那一项可以关掉。
- 本次所有 Kimi 调用都是 mock，没有真调过。线上要先「探测」，再决定切换（XA §5）。
- 短信宝没开通，短信功能部署后不可用，接口返回 503「短信服务未开通」。要上线短信，按 SL §4、XS §4 操作，并且必须填 `JDY2_SMS_BAO_SIGNATURE`。
