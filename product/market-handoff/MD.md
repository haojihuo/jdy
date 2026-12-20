# MD 交接单：应用市场部署、端到端、安全复核、首批自营商品（第 3 波）

日期：2026-12-08。没有执行改变 git 状态的命令；线上 `/opt/jdy2`、`/etc` 没动，没重启服务，没写线上库。
服务器只用了 `/tmp/jdy2-mkt-MD/` 和临时库 `jdy2_tmp_mkt_md*`，用完都已删除。

## 1. 做了什么（文件清单）

### 1.1 部署脚本（MD 自己的文件）
| 文件 | 内容 |
|---|---|
| `server/26-market-service.sh`（新） | market-service 部署，支持 `--dry-run` 和 `selftest`，可重复跑。<br>**jdy2.conf**：生成五把口令和两份库口令（已有的不动）。写入契约 §0.2 的全部开关（默认 false），另加 `MARKET_DEMO_TRIAL_ENABLED`、`LICENSE_ENFORCE=off`、`BILLING_MARKETPLACE_ENABLED=false`、`SETTLEMENT_CYCLE_MODE=MONTHLY_ONLY`。<br>**校验**：开关取值合法；各把口令互不相同；MySQL `ngram_token_size=2`。<br>**库和账号**：建库 `jdy2_market`，建账号 `jdy2_market` 和只读账号 `jdy2_market_ro`。只读账号只对 `jdy2_newcube_company` 有 SELECT，授权后会核对。<br>**market .env**：写全部键，然后跑 composer、`key:generate`、migrate、`db:seed`（含 FirstBatchSeeder）、`config:cache`。<br>**php-fpm 和 nginx**：写 fpm 池和 nginx 站点（127.0.0.1:9226），失败时还原。<br>**billing .env**：写 `BILLING_MARKET_{CALLER_TOKEN,CALLBACK_URL,CALLBACK_TOKEN,INTERNAL_TOKEN,SERVICE_URL}`、`BILLING_MARKETPLACE_ENABLED`、`BILLING_SETTLEMENT_*`，然后 migrate、`config:cache`。<br>**partner .env**：写 `MARKET_URL`、`MARKET_INTERNAL_TOKEN`，然后 migrate、`db:seed`、`partner:market-score-event-types`、`config:cache`。<br>**cron**：`/etc/cron.d/jdy2-market`：<br>· market `schedule:run`，每分钟<br>· `billing:market-outbox`，每分钟<br>· `billing:settlement`，每天 02:20<br>runner 是 `bin/market-task.sh`（带 flock）。<br>**selftest** 核对：<br>· `/up` 正常<br>· 没口令访问时 403<br>· 用公共口令调 billing 回调时 403<br>· 平台口带 `X-Platform-Admin:0` 时 403<br>· 口令配对一致<br>· cron 已装 |
| `server/27-market-installer.sh`（新） | installer 增量和各服务的市场口，支持 `--dry-run`、`--import-sign-key=<文件>`、`selftest`。<br>**jdy2.conf**：生成 `JDY2_INSTALLER_MARKET_TOKEN` 和 `JDY2_{AI,DOCGEN,DATAFACTORY,FORMS,CRONTAB,QRSTUDIO}_MARKET_TOKEN`。<br>**tenant-kit**：installer 的 `vendor/jdy2/tenant-kit` 是复制件，按 25 的做法安全切换重装（临时目录 → 改名 → 失败回滚），装好后检查 Signer、Envelope、ThreeWayMerger 三个类能加载。<br>**Ed25519 发布签名密钥**：用 kit `Signer::generateKeyFiles` 生成，或用 `--import-sign-key` 导入。已有的不覆盖、不导入；conf 里写了路径但文件不在时直接停。<br>**包加密密钥**：32 字节随机数。和签名私钥一样，都是 nginx 用户、权限 600，放在 `/opt/jdy2/keys/market`（root:nginx 750）。<br>**installer .env**：写市场键和分通道名额（`INSTALLER_LANE_*_WORKERS`），然后 migrate、`config:cache`。<br>**授权**：`jdy2_installer_rw`（@localhost 和 @127.0.0.1）只授 `jdy2_newcube_company.jdy2_sandbox_companies` 一张表的 SELECT，授完核对没有多给别的表。<br>**各服务口令**：ai（之后 `queue:restart`）、docgen、datafactory、forms。<br>**两条 `migrate --path`**：datafactory 的 suspensions 表、forms 的 market instance 表。<br>**crontab 补丁**：先 `--check`，再打补丁，然后核权限、跑 `php -l`。<br>**qrstudio 补丁**：先 `--check`，再打补丁。写 `conf/market.env`（640 root:jdy2-qr）和 systemd drop-in（`EnvironmentFile=-`），只跑 `daemon-reload`，不重启。最后打印「需重启 qrstudio」的步骤（`16-qrstudio.sh --rebuild`）。<br>**nginx**：新建 `/etc/nginx/conf.d/jdy2-market-front.inc`，屏蔽 `/qr/internal/` 和 `/crontab/web/jdy2_market`。按 22 的做法在 front、domain 两份 conf 的写死 include 前插一行；先备份，`nginx -t` 不过就还原。<br>**cron**：`/etc/cron.d/jdy2-market-installer`：<br>· `installer:market-events`<br>· `--lane=market`<br>· `--lane=review`<br>**selftest** 核对：<br>· installer 市场口：没口令 403，有口令 200；拿网关口令调用被拒<br>· 口令配对<br>· ai 有 `MARKET_INTERNAL_TOKEN`（安全项 S5）<br>· 签名私钥能加载，加密密钥长度对<br>· 沙箱表授权 2/2<br>· 5174 端口上 `/qr/internal`、crontab 市场口回 404<br>· 两个补丁的 `--check` 通过<br>· cron 已装 |

### 1.2 公共脚本：只加了市场段，每段都带 `# jdy2-market: MD` 标记
| 文件 | 加了什么 |
|---|---|
| `server/lib.sh` | `OWN_SERVICES+=(market-service)`，以及 dry-run 助手：`mkt_dry_init`、`mkt_conf_secret`、`mkt_conf_default`、`mkt_env`、`mkt_put`、`mkt_run`。dry-run 只写 `/tmp` 或 `/tmp/jdy2-*`，任何时候都不输出口令值 |
| `server/apply-overlay.sh` | `market_write_env`：把网关的 `ATOMIC_MARKET_URL`、`MARKET_GATEWAY_TOKEN`、`MARKET_INTERNAL_TOKEN`、`MARKET_LICENSE_ENFORCE`、`MARKET_MENU_INJECT` 写进 .env；datafactory、forms 的口令在 conf 里有才写；不生成任何口令。<br>`market_selfcheck`：<br>· 对市场相关 PHP 跑 lint<br>· 检查 providers 里的标记<br>· 用 `php -r` 核：`EnforceMarketLicense` 在 api 组和 middlewarePriority 里，`InjectMarketMenus` 和 `menu_inject` 配置一致，`/api/v1/market/home` 能匹配到路由<br>· 行为探测：market `/up`；`platform-info` 不登录回 401；cache-bust 带反代头回 404；`/market/internal` 回 404 |
| `server/sync-src.sh` | 新增 `market-service` 分支；同步 `server/market-patches` 到 `bin/market-patches` |
| `server/health.sh` | market 段：<br>· 服务活着<br>· 没口令访问回 403<br>· 网关回 401<br>· 两份 cron 都装了，每分钟任务没停摆<br>· 开关和闸门的状态<br>· 公网 `/qr/internal` 回 404<br>· qrstudio 补丁 `--check` 通过 |
| `server/harden.sh` | market 定时任务的锁文件；`keys/market` 的权限；installer 的 packages / exports / snapshots 目录设为 700 |
| `server/update.sh` | 检查 market `/up`；回退时不回退 `jdy2_market` 库（回退会让已付款的订单和已发的授权消失） |
| `server/07-cron.sh` | 核对 `jdy2_market` 在每晚备份范围内。<br>新增 `bin/market-backup.sh` 和 `/etc/cron.d/jdy2-market-backup`（02:50）：把 installer 包仓库和 `keys/market` 打成 tar，放在 `$JDY2_BAK/market-files`，留 14 份。 |
| `server/jdy2.conf.example` | 末尾加「应用市场」段：只有键名（都注释掉），外加脚本会自动生成的口令清单 |
| `部署文档.md` | 新增 11f（26）、11g（27） |

### 1.3 网关菜单（按总控 2026-12-08 的决定）
- `overlay/newcube/backend/app/Http/Middleware/InjectMarketMenus.php`（MG 的文件）：只有 market 返回 null（不可用）时才整体跳过。`MARKET_ENABLED` 关闭时，平台管理员照样拿到平台端市场菜单（白名单项）；企业端「应用市场」和伙伴中心的市场项只在开启时注入。
- `overlay/newcube/backend/tests/Feature/MarketGatewayTest.php`：新增 `test_menu_disabled_still_gives_platform_pages_to_platform_admin_only`。

### 1.4 安全复核改的文件（P1 都已修，最小改动）
| 文件（所属包） | 修的问题 |
|---|---|
| `billing-service/app/Billing/Market/MarketRefundService.php`（MH） | S1：新增 `typedGiftPart()`，退款时赠送部分退回赠送子余额 |
| `billing-service/app/Billing/Market/MarketOutbox.php`、`EditionGiftService.php`（MH） | S2：赠品投递、扣减查询改用 billing 专用口令 |
| `billing-service/tests/Feature/MarketRefundTest.php`、`EditionGiftTest.php`（MH） | 新增 1 例；配置键改名 |
| `market-service/routes/modules/license.php`（MA） | S2：`edition-gifts*` 三个口移到 `internal.token:billing-callback` 组 |
| `market-service/tests/Modules/License/LicenseTest.php`（MA） | 用公共口令访问回 403 且不发授权；用专用口令通过 |

### 1.5 首批自营商品（MZ16）
- 新增 `market-service/app/Modules/Seed/{Data/first-batch.json, Services/FirstBatch.php, Console/SeedFirstBatchCommand.php}`、`database/seeders/FirstBatchSeeder.php`、`tests/Modules/Seed/FirstBatchTest.php`。
- 新增 `server/seed/market/{README.md, systems/*.json（13 份蓝图）, loop/run-loop.php}`。
- 共 14 个商品：13 个系统 + 1 个组合（`com.platform.bundle-jxc-crm`）。都是平台自营 RESALE、副本模式、免费或买断、`max_instances=1`，种子只建 DRAFT。商品清单见 `server/seed/market/README.md`。

### 1.6 端到端（`market-service/tests/E2E/**`）以及为打通链路改的别包文件
（见 §2.4）

## 2. 怎么验证的

### 2.1 部署脚本
- 本地和服务器上对 26、27、lib、apply-overlay、sync-src、health、harden、update、07 都跑了 `bash -n`，全部通过。服务器上没有 shellcheck。
- 服务器 `/tmp/jdy2-mkt-MD/main/server` 副本里跑了 `26 --dry-run`、`27 --dry-run`（`MKT_DRY_BASE=/tmp/jdy2-mkt-MD/dry`），都走到 `JDY2_2x_DRYRUN_DONE`，退出码 0。
  - 计划完整：五把口令、全部开关、建库授权、.env 键、fpm 和 nginx、billing / partner 增量、cron；签名和加密密钥、沙箱表授权、四个服务的口令、两条 `migrate --path`（overlay 还没叠时会跳过并提示）、crontab 和 qrstudio 补丁、systemd drop-in、nginx include、「需重启 qrstudio」的步骤。
  - 输出里没有任何口令值。渲染出来的文件里也搜不到 48 位以上的十六进制串。
  - 跑之前打了时间戳，事后比对：`/opt/jdy2`、`/etc` 下只有在线服务自己写的日志 / token（mosquitto.log、crontab cloudauth），脚本没写任何东西。
  - 跑出一个问题：26 还没跑时，27 的 dry-run 因为 `JDY2_MARKET_INTERNAL_TOKEN` 未定义而中断（`set -u`）。已改：只在 dry-run 下用占位值，真跑仍然直接停。
- 用临时 nginx.conf 测了渲染出的 `jdy2-market-front.inc`：`nginx -t -c` 通过（syntax ok）。

### 2.2 网关（/tmp 副本：上游 newcube bc5cfeb + 全部 overlay + `patch-upstream.mjs --newcube`，补丁新打 134 处）
- `MarketGatewayTest`：OK，26 例 / 239 断言，包括新增的菜单例。
- `market_selfcheck` 里的 `php -r` 片段输出 OK。overlay 里市场相关 PHP 全部 lint 通过。
- 顺带确认：`subscription.write.guard`（`EnforceCompanySubscriptionWriteGuard`）**不在 middlewarePriority 里**，见 §4 MG。

### 2.3 前端
- 副本做法：/tmp 里放上游 vueweb 8991530，叠全部 overlay，再跑 `patch-upstream --vueweb`（新打 306 处）；node_modules 用软链接接到线上目录。
- `vue-tsc --noEmit`：src 下 170 条错误，没超过 ≤170 的上限，其中市场文件 0 条。
  - 比 MH / MKI 测得的 168 多 2 条，这 2 条不是 MD 带来的：MD 没改任何前端文件。
  - 新增的错误集中在 login、router/patch 一带，这些地方同期有别的包在叠短信登录、推荐码相关的 overlay。
  - 下一个碰前端的包应顺手把 src 错误数压回 168。
- `vite build --mode prod`：成功，退出码 0。

### 2.4 端到端（ME 回填，2026-12-08）
- MD 分支结束时：全量 OK，5 例 / 247 断言。
  - 覆盖：自营全链、伙伴链、开关全关、恶意包样本、AiTool / QrCode / DemoData 回环。
  - 部门占位 + 向导绑定、MANAGED 数据量口（forms Mongo 真查）在自营链里。
- ME 接手后补了两类：
  - 链路③ SettlementChainTest：结算明细、伙伴企业号、先行赔付、欠款事件、冲回。
  - 链路④ TradeExtrasChainTest：K3 组合部分退、软服一体、套餐赠品、推广退款行。
- 最终结果：在 `/tmp/jdy2-mkt-ME/e2e` reset 后全量 **OK，10 例 / 618 断言**。逐链结论见 ME.md §2.1。
- 自营链 422（角色绑定成员不算系统访问成员）：MD 分支的 installer 改动已解决，端到端通过。
- 伙伴主体 1 ≠ 自营：端到端验证通过。
- subscription.write.guard 优先级：ME 已修，网关加了测试。
- 端到端发现的新问题，ME 都已修（ME.md §1.5）：
  - 带审批人的退款记两遍：P1，资金。
  - K3 被退子项授权不收回：P1。
  - settlement_partners 没挂上伙伴企业号。
- 被模拟的部分：
  - 支付走 billing 余额付款，钱包用 tinker 入账。
  - 通知、OSS 用 stub。
  - 适配器回环的端口是内存替身。
  - 时间流逝靠改临时库。
  - 伙伴链的试装失败靠停 workflow 注入。

### 2.5 安全复核
- 测试在服务器 `/tmp/jdy2-mkt-MD/sec`，用 sqlite：
  - billing `MarketRefundTest`：4 例 / 79 断言
  - billing 全量：126 例 / 1827 断言，改前改后各跑一次都过
  - market 全量：115 例 OK，跳过 4 例（MySQL 并发用例）

### 2.6 首批商品
- `/tmp` 回环 13/13 通过：蓝图 → 导出 → 机审 G1–G4 → 签名打包 → 验签 → 装进新企业 → 再导出比哈希 → 回滚，哈希都一致。
- seeder 幂等：首次建 14 个 DRAFT，重跑 `inserted=0`。market 全量 115 OK。
- `--package` 的真实打包只用 Http::fake 测过，没连真实 installer：要先在平台企业里搭好源系统才能跑。

## 3. 与契约不一致的地方及理由
1. **没改 `04`**（不在 MD 白名单里）。nginx 屏蔽规则按 22 的先例由 27 在线插入 include，代价是重跑 04 后要再跑 27。
2. **网关菜单**：按总控 2026-12-08 的决定，市场关闭时也向平台管理员下发平台端菜单。原先 MG 的实现是市场关闭就整体不注入。
3. **datafactory / forms 不跑 `config:cache`**。MG 的说明里建议市场键写入后跑 `config:cache`，但这两个服务以及网关上线时就没用 config cache，现在开启会改变上游行为。27 只写 .env，它们下一次请求就会读到。
4. **市场包仓库和密钥的备份位置**：放在 `$JDY2_BAK/market-files`，没有放进 backup-daily。放进去会打乱 health.sh 的「最新备份」显示和 backup.sh 的保留份数逻辑。这份 tar 不会随 backup.sh 送到备份机，异地要另外配；密钥建议离线另存一份。
5. **S2 修完以后**，billing 里的 `BILLING_MARKET_INTERNAL_TOKEN` 已经不再使用。26 仍按契约写入，以保持配对，留着无害。

### 口令配对表（26、27 写入；selftest 逐对核对）
| jdy2.conf | 写到哪里（必须同值） |
|---|---|
| `JDY2_MARKET_GATEWAY_TOKEN` | market `MARKET_GATEWAY_TOKEN` = 网关 `MARKET_GATEWAY_TOKEN` |
| `JDY2_MARKET_INTERNAL_TOKEN` | market `MARKET_INTERNAL_TOKEN` = billing `BILLING_MARKET_INTERNAL_TOKEN` = partner / installer / ai / 网关 `MARKET_INTERNAL_TOKEN` |
| `JDY2_MARKET_BILLING_CALLBACK_TOKEN` | market `MARKET_BILLING_CALLBACK_TOKEN` = billing `BILLING_MARKET_CALLBACK_TOKEN`（支付回调和赠品投递都用它） |
| `JDY2_BILLING_MARKET_CALLER_TOKEN` | market `BILLING_MARKET_CALLER_TOKEN` = billing `BILLING_MARKET_CALLER_TOKEN` |
| `JDY2_INSTALLER_MARKET_TOKEN` | market `INSTALLER_MARKET_TOKEN` = installer `INSTALLER_MARKET_TOKEN` |
| `JDY2_{AI,DOCGEN,DATAFACTORY,FORMS,CRONTAB,QRSTUDIO}_MARKET_TOKEN` | installer `<X>_MARKET_TOKEN` = 对应服务的同名键（crontab 写在 `configs/jdy2_market_config.php`，qrstudio 写在 `conf/market.env`） |

## 4. 需要别的包配合
- **04（总控 / 部署）**：在 `jdy2-front.conf` 和 `jdy2-domain.conf` 模板的写死系统 include 前加一行 `include /etc/nginx/conf.d/jdy2-market-front.inc;`（文件不存在时可加 `MK_INC` 判断）。加之前，重跑 04 后必须再跑 27。
- **14（crontab）和 16（qrstudio）**：`14 --update` 或 `16 --update` 会冲掉市场补丁。要么让这两个脚本调用 `market-patches` 的 apply，要么在运维手册里写明「更新后重跑 27，qrstudio 还要 `--rebuild`」。health.sh 已能发现补丁丢失。
- **MI / W1**：S3（安装预检没核操作人的设计权）；S4（installer 事件口换专用口令，MA 要同步改）；端到端发现的问题见 §2.4、§5。　— ME：S3、S4 已修（ME.md §1.1）。
- **MG**：`subscription.write.guard` 没进 middlewarePriority，而且排在 `EnforceMarketLicense` 之后，与契约不一致（P2）；S6（crontab 市场口没查 `Forwarded` 头，P3）。　— ME：两项都已修并加测试（ME.md §1.1）。
- **partner**：`phpunit.xml` 应固定 `PARTNER_FILES_ADMIN_ANY` 等键（总控清单末条），避免本地 .env 覆盖后全量失败。
- **总控上架**：按 `server/seed/market/README.md` 的「部署后总控上架步骤」操作：先在平台企业搭 13 个源系统 → 写 `map.json` → `market:seed-first-batch --package` → 补素材 → 提审 → 上架；组合商品最后上。本轮没有在线上上架。

## 5. 已知问题

### 5.1 安全复核结论（全部条目）
**资金口径（总控清单必查项）：结论是存在漏洞，定为 P1，已修（S1）。**
- **问题**：伙伴用预存款付市场订单时，先扣赠送子余额，再扣可用余额（`PartnerOrderService::payFromTyped`）。但订单只记了钱包付款合计，没有记其中赠送占多少；退款时整笔都退成了可用余额。
- **后果**：预存款的退出方式是 `TO_MAIN_CASH`，伙伴退出时可用余额转成企业现金，再走现金退款就能提走。这违反契约 10 的 D6「赠送金不退」和原路退款口径。
- **修法**：按付款流水 `market-pay:<单号>` 里的 TYPED_GIFT 借方算出当时扣了多少赠送，减去本单已退回赠送的部分，再按「剩余赠送 / 剩余钱包付款」的比例拆分，向上取整；最后一次退款把剩余赠送全部退回赠送。只读账本，不加列，不加迁移。
- **测试**：赠送 3 万、可用 10 万，付 5 万（赠送 3 万 + 可用 2 万）。先退 2 万，赠送回 1.2 万；再退 3 万，赠送回 1.8 万。最后可用 10 万、赠送 3 万，对账为空。
- **没查的**：非市场订单的预存款退款（伙伴缴费、套餐用预存款付款后退款）有没有同样问题。

| 编号 | 等级 | 位置 | 问题 | 处理 |
|---|---|---|---|---|
| S1 | P1 | billing `MarketRefundService::review` | 预存款里的赠送部分退款后变成可用余额，可经退出转成现金 | 已修 |
| S2 | P1 | market `internal/market/edition-gifts*` | 套餐赠品发放口用的是公共市场内部口令。网关、ai、installer 都持有这把口令，任一方泄露就能给任意企业发 GIFT 授权 | 已修：改为只认 billing 专用回调口令 |
| S3 | P2 | installer `InstallService::guardTarget` | 没核操作人对目标系统的设计权，企业管理员（非超管）能往本企业任意系统里装模板 | 交给 MI　— ME 已修 |
| S4 | P2 | market `internal/market/installer-events` | 用的是公共内部口令，持有口令的服务能伪造安装成功、交付等事件 | 交给 MA / MI 换专用口令　— ME 已修 |
| S5 | P3 | ai `ToolLicenseGate` | 超过 24 小时拿不到授权结果就放行；口令没配时会一直放行 | 27 selftest 核这把口令 |
| S6 | P3 | crontab `jdy2_market_handle` | 没查 `Forwarded` 头 | 交给 MG　— ME 已修 |
| S7 | P3 | billing `StatementService` 与预存款退出规则 | 结算款转进预存款后，伙伴退出时能变成现金，与 C9 字面不一致；但这笔钱本来就归伙伴 | 报总控知悉 |
| S8 | 信息 | kit `Jdpkg::read`、`ZipGuard` | 能挡 zip-slip、符号链接、压缩炸弹、文件数和总大小超限；不在校验清单里的文件直接拒 | 没问题 |

核过、没发现问题的还有：
- 网关口令和平台管理员判断；委托会话一律 403；`/market/internal/*` 一律 404。
- 支付 / 推广回调都回查 billing，并核对单号、企业、金额。
- 安装进度、导出下载、授权、实例都按企业隔离。
- 安装令牌一次性使用；正式安装必须验签；没有原始包上传口。
- 各服务市场口都用 hash_equals 比对口令，没配口令就拒绝。

### 5.2 其它
- 端到端最终结果见 §2.4（ME 回填）。复查结果：`/tmp/jdy2-mkt-MD/` 已删干净（含 `main`），库里没有 `jdy2_tmp_mkt_md*`，也没有 `mde2e` 账号（ME 清理时核对）。
- 前端 src 错误 170，正好压线（不是 MD 带来的）。
