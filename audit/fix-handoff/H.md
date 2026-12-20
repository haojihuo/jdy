# H 包交接单（运维脚本与上线脚本）

2026-12-06，两个阶段合并后的最终版（取代 `H-阶段一.md`）。怎么上线看 `audit/上线手册.md`。
两个阶段都没有改服务器上的任何东西；验收只用了 `/tmp/jdy2-fix-H/`，已删除。第二阶段新增的内容在各节里标了「二阶段」。

## 一、改了哪些文件

全部在 H 白名单内（`git status` 里 08、09、10、12、18、21 的改动是 E、F 的，不是本包）。

| 文件 | 改了什么 |
|---|---|
| `server/lib.sh` | `guard_db` 改严格校验，新增 `valid_db_name`（Z-102）；MySQL root 不再有写死口令，没有 `mysql-root.cnf` 时不带口令走本机 socket（Z-168）；users、company 池 8 → 32（Z-067）；`guard_path` 放行 MySQL 的 `jdy2-*` 配置片段；新增 `OWN_SERVICES`、`ensure_conf_default`、`fix_runtime_perms`、`ensure_run_lock`、`cron_service`、`ensure_cron_running`、`dist_secret_scan`。原有函数名和签名都没变 |
| `server/04-fpm-nginx.sh` | 见第四节。新增「安全片段」生成段（和上线脚本逐字相同）；Laravel 站点只执行 `index.php`；长连接专用网关池和站点；5174 监听地址可配；校验不过自动还原；`jdy2.conf` 缺域名配置而域名站点存在时拒绝执行（原先会直接删掉 HTTPS 入口）；末尾加止血规则自检；支持 `JDY2_RENDER_ONLY=1` 渲染到临时目录 |
| `server/03-backend.sh` | 所有环境一律 `APP_ENV=production`、`APP_DEBUG=false`、`LOG_LEVEL=info`（Z-004、Z-076）；不再写固定验证码和写死的默认开户密码（Z-001、Z-070）；写 `OSS_RAW_TOKEN`（Z-039）、`CORS_ALLOWED_ORIGINS`（Z-141）、`AUTH_PUBLIC_SMS_FLOWS`（Z-001）、`SANCTUM_EXPIRATION_MINUTES`（Z-077，conf 有值才写）、forms 的 `CRONTAB_TIMEOUT`（Z-187）；`chmod a+rwX` 换成 `fix_runtime_perms`，`.env` 640（Z-062） |
| `server/06-account.sh` | 重写：口令取 `jdy2.conf`（没有就随机生成），验证码从 users-service 日志取，注册和建企业直接调本机 users-service 并带服务间口令，不经公网入口（Z-002、Z-013）；口令不进进程参数；新增 `--rotate` 给已有测试账号换随机口令 |
| `server/07-cron.sh` | 不再往 `jdy2.conf` 写账号口令（Z-002）；两种环境都装每晚备份（Z-060）；`bin` 目录 root:root 755（Z-008）；cron 服务名自适应 |
| `server/harden.sh` | 重写：五个自研服务纳入；`bin`、`run`、代码目录、备份目录的属主和权限（Z-008、Z-060、Z-061）；新增 `--check` 只读检查 |
| `server/update.sh` | 备份目录 700、库名校验（Z-060、Z-102）；登录探测口令走标准输入（Z-002）；`fix_runtime_perms`（Z-062）；每个企业补 Mongo 索引（Z-125）；前端切换前扫密钥；末尾跑 `harden.sh`；只清自己建的备份目录（原先会把人工备份和上线脚本的备份一起按时间删掉） |
| `server/17-oss-service.sh` | `fix_runtime_perms`、`.env` 640；加「上传目录不执行 PHP」探针自检（Z-009） |
| `server/backup.sh` | umask 077、库名校验；密钥清单补 docgen 和写死系统；配置包可选 gpg 加密（`JDY2_BACKUP_GPG_RECIPIENT`） |
| `server/health.sh` | 去掉 `chmod`（Z-168）；加消息中心 ACL 检查（Z-059）、权限检查、每晚备份检查 |
| `server/01-prepare.sh` | MySQL 参数片段并在线生效（Z-123）；php-fpm `process_control_timeout=30s`（Z-116）；`bin`、备份、`run` 目录权限；dnf / apt 都认 |
| `server/05-frontend.sh` | 没装消息中心、二维码时写空地址，不回落外域（Z-107）；微信回调 origin 不是本站时告警（Z-066）；密钥扫描改用公共函数，范围加上上游 `.env` 里的口令，高德安全码只告警（Z-005、Z-169） |
| `server/16-qrstudio.sh` | 不带 token 调上下文接口不是 401 就停（Z-107）；dnf / apt 都认 |
| `server/sync-src.sh` | 同步 overlay 时排除 `vueweb/src/vendor/wps/`；服务清单取 `OWN_SERVICES`（补上 docgen）；落地文件归 root、别人不可写；`crontab-patches/` 跟脚本一起同步 |
| `server/20-df-schedule.sh` | cron 加 `CRON_TZ`（Z-113）；锁文件改用 `ensure_run_lock` |
| `server/entry/jdy2-entry.conf.example` | 入口机到应用机的反代加证书校验（Z-168） |
| `server/jdy2.conf.example` | 补齐全部新键（见第二节） |
| `push.ps1`、`push-dir.ps1` | 按字节处理，不解码再编码，非 UTF-8 文件拒绝推送；解包不带压缩包里的属主和权限（Z-052、Z-008） |
| `server/hotfix-audit-2026-12.sh` | 新文件，见第四节末 |

二阶段新增或再次改动：

| 文件 | 改了什么 |
|---|---|
| `server/apply-overlay.sh` | `do_backend` 末尾新增 `do_backend_audit`：写 9 个 `.env`（见第二节）、刷自动加载和缓存、跑租户库迁移、各包要求的自检；前端叠加后查两处补丁标记；`MP_APPID` 去掉写死的默认值，订阅模板里有单引号时拒绝（Z-168） |
| `server/07-cron.sh` | 新装 `/etc/cron.d/jdy2-maintenance`：`jdy2:prune-tokens`（每天）、`jdy2:retry-provision`（每 5 分钟）、表单对账（每天，默认不带 `--apply`）；生成 `bin/forms-reconcile.sh` |
| `server/lib.sh` | 新增 `dist_audit_check`（G 的构建产物检查） |
| `server/05-frontend.sh`、`server/update.sh` | 构建后调 `dist_audit_check`，不过不切换 |
| `server/harden.sh` | 预建的锁文件按 E、F 的新名字（`ai-worker-N.lock`、`retry-provision.lock`；写死系统的锁已不在 `run` 目录） |
| `server/03-backend.sh` | 跨域白名单改成 `jdy2.conf` 写了才收紧（原先阶段一默认收紧到本站两个入口） |
| `server/jdy2.conf.example` | 补齐 B、C、D、E、F 的键和可选开关；统一时区键 |
| `server/hotfix-audit-2026-12.sh` | 第 9 步按 B 的实际标记判断补丁在不在；头注释写明它在整个上线里的位置 |
| `audit/上线手册.md` | 新文件 |

没有动：`02`、`03b`、`13`、`tmp-fix-platform.sh`、`seed/`。

## 二、新增或改名的 `jdy2.conf` / `.env` 键

`jdy2.conf`（都有默认值，不写也能跑；说明在 `jdy2.conf.example`）：

| 键 | 默认 | 谁读 |
|---|---|---|
| `JDY2_FRONT_LISTEN` | 有域名入口时 `local`，否则 `public` | 04 |
| `JDY2_FRAME_ANCESTORS` | 装了身份桥时为对接约定里的对方控台域名，否则只允许同源 | 04、上线脚本 |
| `JDY2_RATE_LIMIT`、`JDY2_RL_AUTH`、`JDY2_RL_SMS`、`JDY2_RL_API`、`JDY2_STREAM_PER_IP` | on、30r/m、10r/m、100r/s、10 | 04、上线脚本 |
| `JDY2_MAX_BODY`、`JDY2_HSTS_MAX_AGE`、`JDY2_CSP_REPORT_ONLY` | 50m、15552000、脚本内置 | 04、上线脚本 |
| `JDY2_GW_TERMINATE`、`JDY2_GW_LONG_PORT`、`JDY2_GW_LONG_WORKERS` | 600、8082、24 | 04 |
| `JDY2_FPM_SANDBOX` | off | 04 |
| `JDY2_MYSQL_MAX_CONNECTIONS`、`JDY2_MYSQL_BUFFER_POOL_MB` | 600、内存的四分之一（最多 8192） | 01、上线脚本 |
| `JDY2_OSS_RAW_TOKEN`、`JDY2_PROVISION_PASSWORD` | 随机生成 | 03、上线脚本 |
| `JDY2_PUBLIC_SMS_FLOWS` | 填了短信宝为 on，否则 off | 03 |
| `JDY2_TOKEN_TTL_MINUTES`、`JDY2_CORS_ORIGINS`、`JDY2_FORMS_PUSH_TIMEOUT` | 不写、本站两个入口、5 | 03 |
| `JDY2_BACKUP_GPG_RECIPIENT` | 不写（不加密） | backup |
| `JDY2_DEMO_PASS` | 随机生成（原先是脚本里的固定值） | 06、update |
| `JDY2_ALLOW_DROP_DOMAIN` | 只作环境变量用，不写进文件 | 04 |

二阶段新增的 `jdy2.conf` 键（H 的脚本读的）：

| 键 | 默认 | 谁读 |
|---|---|---|
| `JDY2_INTERNAL_TOKEN_ENFORCE` | false | apply-overlay → 网关和 8 个上游服务的 `INTERNAL_TOKEN_ENFORCE` |
| `JDY2_INTERNAL_TOKEN_ENFORCE_SERVICES` | 空 | apply-overlay。**计划里没有的新键**：总开关还不能全开时，按服务名分批打开（原因见上线手册 5.3） |
| `JDY2_GATEWAY_INTERNAL_TOKEN` | 随机生成（08 / 09 / 11 / apply-overlay 谁先跑谁生成） | apply-overlay → 网关 `GATEWAY_INTERNAL_TOKEN` |
| `JDY2_DOCGEN_GATEWAY_TOKEN` | 21 生成 | apply-overlay → 网关 `DOCGEN_GATEWAY_TOKEN` |
| `JDY2_BUSINESS_TIMEZONE` | `Asia/Shanghai` | apply-overlay → forms 的 `JDY2_BUSINESS_TIMEZONE`（C 的流水号）和 datafactory 的 `BUSINESS_TIMEZONE`（D）。两个包的 `.env` 键名不同，`jdy2.conf` 侧统一成这一个键 |
| `JDY2_TOKEN_IDLE_MINUTES` | 不写 | apply-overlay → users 的 `TOKEN_IDLE_MINUTES` |
| `JDY2_BRIDGE_ALLOWED_PLAN_IDS` | 空 | apply-overlay → users 的 `BRIDGE_ALLOWED_PLAN_IDS`（自动并入 `JDY2_BRIDGE_PROVISION_PLAN_ID`） |
| `JDY2_FORMS_RECONCILE_APPLY` | 0 | 07 |
| `JDY2_GW_*`（A 的全部开关）、`JDY2_OSS_*` / `JDY2_PRINT_*` / `JDY2_DATAFACTORY_MENU_GUARD` / `JDY2_DF_*` / `JDY2_FORMS_SCOPE_GUARD`（C、D 的开关） | 不写 = 各服务代码里的默认值 | apply-overlay 透传：写了才写进对应 `.env` |

B、E、F 自己脚本读的键（`JDY2_BRIDGE_*`、`JDY2_SURVEY_*`、`JDY2_HS_*`、`JDY2_AI_WORKERS`、`JDY2_GATEWAY_TOKEN_ENFORCE`、`JDY2_DOCGEN_GATEWAY_TOKEN_STRICT`、`JDY2_PLATFORM_COMPANY_ID`、`JDY2_CRONTAB_*`）只登记进了 `jdy2.conf.example`。

`apply-overlay.sh` 每次写的 `.env` 键（二阶段）：

| 服务 | 键 |
|---|---|
| 网关 | `GATEWAY_INTERNAL_TOKEN`、`INTERNAL_SERVICE_TOKEN`、`INTERNAL_TOKEN_ENFORCE`、`OSS_RAW_TOKEN`、`AUTH_PUBLIC_SMS_FLOWS`；有值才写：`DOCGEN_GATEWAY_TOKEN`、`CORS_ALLOWED_ORIGINS`、`JDY2_GW_TRUSTED_PROXIES`（配了 `JDY2_TRUSTED_PROXY` 时） |
| users、company、rules、forms、workflow、oss、datafactory、print | `INTERNAL_SERVICE_TOKEN`、`INTERNAL_TOKEN_ENFORCE` |
| users | `GATEWAY_INTERNAL_URL`、`BRIDGE_ALLOWED_PLAN_IDS`；有值才写：`SANCTUM_EXPIRATION_MINUTES`、`TOKEN_IDLE_MINUTES` |
| oss | `OSS_RAW_TOKEN` |
| forms | `CRONTAB_TIMEOUT`、`JDY2_BUSINESS_TIMEZONE` |
| datafactory | `BUSINESS_TIMEZONE` |

`.env`（03 新写的键）：网关 `OSS_RAW_TOKEN`、`CORS_ALLOWED_ORIGINS`、`AUTH_PUBLIC_SMS_FLOWS`；oss `OSS_RAW_TOKEN`（改为取 `jdy2.conf`）；users `SANCTUM_EXPIRATION_MINUTES`；forms `CRONTAB_TIMEOUT`。

nginx 新增 4 个生成文件：`jdy2-00-security.conf`、`jdy2-sec-headers.inc`、`jdy2-sec-front.inc`、`jdy2-sec-php.inc`；新增站点和池 `jdy2-gateway-long`（127.0.0.1:8082）。01 新增 `jdy2-tuning.cnf`（MySQL）和 `/etc/php-fpm.d/jdy2-00-global.conf`。

## 三、`apply-overlay.sh` 的自检，以及需要其它包配合的事

### `apply-overlay.sh` 新增的自检（二阶段）

分两档。**结构性的不过就 `die`**（`update.sh` 会回退）：

- A：`providers.php` 的 `jdy2-audit: A gateway guard`、`app.php` 的 `jdy2-audit: Z-053 trust proxies`；网关路由里有 `internal/jdy2/auth-cache/revoke`、`auth/logout-all`，鉴权中间件是 `Jdy2AuthenticateWithUsersServiceToken`。
- B：users 路由里有 `internal/jdy2/membership-removed`、`auth/logout-all`；有 `jdy2:prune-tokens`、`jdy2:retry-provision` 两条命令。
- C：forms 路由里有 `internal/jdy2/forms/definition-scope`、`approval-payload`，有 `jdy2:forms-reconcile`；`FormInstanceService.php` 的 `jdy2-audit:` 至少 7 处、docgen 两处锚点仍在；`ApprovalRuntimeService.php` 至少 3 处、发起人可改字段那段仍在；网关路由清单里有三个守卫中间件。
- D：`providers.php` 的 `jdy2-audit: D dataplane guard`；oss、print、datafactory 共 8 个文件的标记计数；oss 路由里有归属查询接口。
- 所有 `Jdy2*.php`、`config/jdy2_*.php`、`app/Support/Jdy2/*.php` 逐个 `php -l`。
- 网关日志在探测期间出现 `jdy2_guard.middleware_order_broken`。
- 前端：`dialog.vue` 里有 `jdy2-audit: Z-029`。

**行为探测不过只告警**：网关三条（测试路由 404、内部接口对公网来源 404、无效 token 401）；users 无效 token 401；带服务间口令能调 company、oss 的内部接口；oss 两条、datafactory 两条；ai 的编码绕过 403、`DB_QUEUE_RETRY_AFTER`、`.env` 有没有网关口令；身份桥 `AppServiceProvider.php` 不含非 ASCII 字节。

口令相关的探测在开关关着时只查「带口令能通」，开着（总开关或该服务在分批清单里）才查「不带口令被拒」。

和各包交接单的出入：

- **I 的「产物里 grep 不到 `route.form-print_editor`、`create-only`」没有采用**：G 指出正确的产物里也有这两个串，会误报；I 的交接单没有给出替代写法。改为只查源码里的 `jdy2-audit: Z-178`（查不到只告警）。
- G 的构建产物检查放在 `lib.sh` 的 `dist_audit_check`（05、update 在构建后调），不在 `apply-overlay.sh` 里（它跑在构建之前）。
- D 要求的「网关 `config('oss.raw_token')` 非空」改成直接保证：每次都把 `jdy2.conf` 里的值写进两边 `.env`。
- B 要求的「叠加后跑一次 `tenant:migrate --all`」已加；失败只告警。
- C 说明不需要定点迁移，没有加。
- E 的两条「开关打开后不带口令 401」已加；docgen 的两条没加（单据服务的自检在 21 里）。
- F 的身份桥自检在 12 里；这里只加了损坏文件那一条。

### 需要其它包配合的事

阶段一提的 5 条里，1~4（`run` 目录、站点 include、`/hs/` 的头、cron 时区）E、F 已经做了；第 5 条（空地址显示「未配置」）G 已经做了。新增的：

1. **5 处直接调上游服务的地方没带服务间口令**（逐个核对了仓库代码，清单和后果在上线手册 5.3）：身份桥调 company 和 users（F）、问卷调 company（F）、写死系统调 company（F）、打印调 company 和 forms（D）、表单消息推送调 company（C）。补上之前 users、company、forms 的强制开关不能开。所以加了 `JDY2_INTERNAL_TOKEN_ENFORCE_SERVICES` 让其余服务先开。
2. **`14-crontab.sh` 在服务器当前的消息中心版本上跑不通**（B 交接单第 7 节）：这挡住了消息中心补丁上线，也就挡住了上线脚本第 9 步。归 B / 主管。
3. **不能开 `config:cache`**：网关原有的 `AiBridgeServiceProvider`、`DocgenBridgeServiceProvider` 等在 `register()` 里读 `env()`。文件在 A 的白名单里，列为待办。`apply-overlay.sh` 发现有配置缓存会告警。
4. 主管在阶段一期间转来的两条消息（I 完成后的 4 件前端事项、A 完成后的 routeKey 清单和 5 个返回码）是 G 的工作，我没有处理。从 G 的交接单看，返回码和 routeKey 清单 G 已经做了；I 提的 `70-frontend.mjs` 不幂等，这次我带着全部 patches.d 在干净副本上跑了两遍，两遍退出码都是 0。

## 四、上线后会改变的行为

用新版 04 重新生成站点后：

| 变化 | 影响谁 |
|---|---|
| `/storage/` 下的 `.php` 等脚本 404；位图和 PDF 照常显示，**其余类型（html、svg、docx、视频等）变成下载**；合同、付款凭证目录 403 | 表单里上传过 svg、视频并在页面内预览的用户（线上现有 66 个文件都是 jpg / png / webp，不受影响） |
| 公网 404：`/wps/` 下除 WPS 回调、签名直链、健康检查外的路径；`/bridge-api/admin`、`/bridge-api/internal`；消息中心的任务清单页、接口文档、`static/js/oss.js`；`/qr/actuator`；`/qrstudio/*.md` | 正常用户无影响（在线文档的业务接口本来就走 `/api/v1/weboffice/`）。在公网直接调身份桥管理接口的运维操作要改到本机调 |
| 登录、注册、重置密码、建企业、发短信、其余接口按来源地址限速，超过返回 429；AI 流式连接和 WebSocket 每个来源地址最多 10 条 | 同一出口 IP 的大企业集中登录时可能碰到；**前面有 CDN / 入口机而没配 `JDY2_TRUSTED_PROXY` 时所有人共用一个桶**，要先配好或 `JDY2_RATE_LIMIT=off` |
| 响应多了 HSTS、nosniff、Referrer-Policy、CSP（只报告）；本站只允许同源嵌入，装了身份桥时再放行约定的对方控台域名 | 其它把本站放进 iframe 的外站会被拒绝，需要的话写 `JDY2_FRAME_ANCESTORS` |
| （二阶段）`apply-overlay.sh` 每次都重写服务间口令、网关口令、`OSS_RAW_TOKEN`、时区和开关；每次跑一遍租户库迁移 | 手工改过这些 `.env` 键的，以 `jdy2.conf` 为准 |
| （二阶段）新增三条定时任务：清过期 token、重试卡住的企业开通、表单对账（只出报告） | 无 |
| （二阶段）跨域白名单默认不收紧，`jdy2.conf` 写了 `JDY2_CORS_ORIGINS` 才生效 | 写了之后名单外的网页来源调不了接口 |
| （二阶段）没填 `JDY2_MP_APPID` 时小程序相关接口回 503，不再悄悄用脚本里写死的那个 AppID | 靠默认 AppID 在跑的环境要把它填进 `jdy2.conf` |
| **5174 明文入口在有域名入口时只监听本机** | 还在用 `http://IP:5174` 访问的人、WPS 控制台里填的 5174 回调地址（要改成域名）。要保留写 `JDY2_FRONT_LISTEN=public` |
| 普通网关池单个请求最长 600 秒（原 1800）；users、company 池 120 秒（原 300）、进程数 32（原 8） | 超过 10 分钟的非 AI 接口会被终止；MySQL 连接数要先调大（01） |
| 构建产物长缓存、首页不缓存、文本响应 gzip | 无 |

用新版 03 重写 `.env` 后：接口出错不再返回堆栈；**没有固定验证码**；没填短信宝时公开注册、找回密码关闭；代开账号初始密码是随机值；表单提交后推送消息中心最多等 5 秒（原 20）；`/api/v1/tenant-tests/*` 不再注册。

全部 9 个包合在一起的用户可感知变化，汇总在 `audit/上线手册.md` 第 7 节。

其它：`harden.sh` 之后非 root、非 php-fpm 用户不能再改代码、读备份；每晚备份在测试环境也会装；`update.sh` 每次更新后给每个企业补 Mongo 索引、跑 harden；测试账号口令变成随机值（旧机器跑一次 `06-account.sh --rotate`）；`mysql-root.cnf` 不存在时不再用写死口令连 MySQL（root 需要口令的机器必须有这个文件）。

`server/hotfix-audit-2026-12.sh`：10 步，`--list`、`--step N[,N]`、`--group A|B|C`、`--rollback N`，默认预演，加 `--apply` 才执行。A 组（1 预检、2 权限、3 nginx 止血、4 关调试、5 两个密钥、6 清固定验证码）不依赖任何代码部署；B 组（7 三个开关、8 删 MQTT 订阅账号）；C 组（9 恢复消息中心 ACL，检查到 B 的鉴权补丁才执行；10 MySQL / php-fpm 参数，只写文件）。每步的「改什么、会改变什么行为、怎么回滚」写在脚本里该步骤前的注释里。第 3 步只对线上站点文件做「插入一行 include」，规则本体在 4 个片段文件里，和 04 用的是同一段代码。预检发现最近访问大半来自同一地址而没配可信代理时，第 3 步自动先不开限速。

## 五、每个 Z 编号的处理结果

主责 31 条：

| 编号 | 结果 | 说明 |
|---|---|---|
| Z-001 | 已修（脚本）；线上靠上线脚本第 6 步 | 短信通道要人配；B 的代码兜底、A 的开关是另外两层 |
| Z-002 | 已修（脚本） | 线上那个账号的口令要人换：`06-account.sh --rotate`，或按总表第 4 节手工改 |
| Z-004 | 已修；线上靠上线脚本第 4 步 | |
| Z-005 | 只做缓解 | 05 不写口令并扫描产物（原有）；上线脚本第 8 步删订阅账号；发布账号口令轮换、重建前端要人做 |
| Z-006 | 已修（nginx 这一半） | 服务侧验口令归 E、A |
| Z-008 | 已修；线上靠上线脚本第 2 步 | E、F 脚本对 `run` 目录的 `install -d` 见第三节 |
| Z-009 | 已修；线上靠上线脚本第 3 步 | 上传白名单（第二道）归 D |
| Z-037 | 已修（nginx） | 同上 |
| Z-038 | 只做缓解 | 合同目录 403、非图片强制下载；地址仍是永久公开的 |
| Z-052 | 只做缓解 | 推送脚本已改；**PowerShell 脚本本机没法执行，没有实测**；线上重推要人做 |
| Z-059 | 已修（上线脚本第 9 步 + health 检查），**执行被挡住** | 必须在 B 的消息中心补丁上线之后执行，而 14 脚本在服务器当前的消息中心版本上跑不通（见第三节） |
| Z-060 | 已修 | 加密做成可选项，默认不加密，要人准备 gpg 公钥 |
| Z-061 | 只做缓解 | `.env` 640、池隔离模板；拆 MySQL 账号、Mongo 认证没做 |
| Z-062 | 已修 | |
| Z-063 | 已修（监听地址） | 防火墙、fail2ban 要人做 |
| Z-064 | 第 0 步已由主管完成 | 脚本同步到服务器要人做 |
| Z-065 | 只做缓解 | 安全头、CSP 只报告；token 存储方式没动 |
| Z-070 | 已修；线上靠上线脚本第 5 步 | 已代开而没改密的老账号要另行处理 |
| Z-096 | 已修（nginx） | 限流归 F |
| Z-101 | 已修（nginx 这一半） | 只能按路径拦；上传白名单归 B |
| Z-102 | 已修 | |
| Z-103 | 只做缓解 | 模板默认关（`JDY2_FPM_SANDBOX`），没在真实业务上验证过，开之前要回归 |
| Z-107 | 已修（脚本和 nginx） | 给二维码页签发小范围 token 没做 |
| Z-116 | 已修 | |
| Z-123 | 已修 | 01 在线生效；上线脚本第 10 步只写文件 |
| Z-125 | 已修（update.sh） | 新开通的企业要等下一次更新才补索引 |
| Z-127 | 已修 | |
| Z-132 | 已修（nginx 这一半） | 拆包归 G |
| Z-168 | 已修（脚本部分） | health、lib 口令回落、入口机证书校验、`MP_APPID` 写死默认值都已修；sshd、`jdy2-hs` 的 shell、服务器遗留物要人做（harden 会列出遗留物） |
| Z-171 | 只做缓解 | CSP 只报告，不拦截；没做 SRI |
| Z-188 | 未修 | `config:cache` 不能开：网关原有的几个 Provider 在注册阶段读 `env()`（文件在 A 名下）。上线手册写明不要开，`apply-overlay.sh` 发现有配置缓存会告警；opcache 参数没动 |

配合项（22 条）最终结果：

| 编号 | H 这一半 | 结果 |
|---|---|---|
| Z-003 | nginx 拦 `oss.js` | 已做 |
| Z-013 | 06 不经公网入口建无限套餐企业 | 已做 |
| Z-024 | `JDY2_HS_HOST_TOOLCHAIN` 登记 | 已登记（开关在 F 的 10 里） |
| Z-027 | 上线脚本第 7 步；键登记 | 已做 |
| Z-033 | nginx 限速 | 已做 |
| Z-036 | 写服务间口令和开关 | 已做；全开被 5 处调用方挡住（第三节） |
| Z-039 | `OSS_RAW_TOKEN` 两边同值 | 已做（03、apply-overlay、上线脚本第 5 步） |
| Z-047 | 长连接池、连接数上限 | 已做 |
| Z-049 | 上线脚本第 7 步；键登记 | 已做 |
| Z-053 | realip；可信代理写进网关 | 已做 |
| Z-066 | 05 对外域回调 origin 告警 | 已做 |
| Z-067 | 池参数 | 已做 |
| Z-076 | `APP_ENV=production` | 已做；apply-overlay 探测测试路由 404 |
| Z-077 | 有效期、空闲超时写进 users | 已做（默认不改，待用户定数值） |
| Z-090 | 网关口令写进网关 | 已做 |
| Z-113 | 时区键统一；H 名下 cron 加时区 | 只做缓解（MySQL / 系统时区没动） |
| Z-122 | 池终止时间 | 已做（普通网关池 600 秒，不是 120） |
| Z-141 | 跨域白名单 | 已做（写了才收紧） |
| Z-164 | 单据入站口令写进网关 | 已做 |
| Z-169 | 产物检查 | 已做 |
| Z-187 | forms 推送超时 | 已做 |
| Z-191 | 清 token 的 cron | 已做 |

## 六、验收记录

| 做了什么 | 结果 |
|---|---|
| H 名下 21 个脚本和 `jdy2.conf.example` 在服务器 `bash -n`（bash 5.2） | 全部通过。服务器没有 shellcheck，没跑 |
| 04 用 `JDY2_RENDER_ONLY=1` 渲染到 `/tmp/jdy2-fix-H/`，连同线上 E、F、B 站点的只读副本，`nginx -t -c <临时主配置>` | 通过 |
| 渲染出的池文件加 `[global]` 片段，`php-fpm8.3 -t -y <临时主配置>` | 通过 |
| 在临时目录起一个只监听本机 18174 / 18209 的独立 nginx（自己的 pid 和配置，测完即停），对片段做行为测试 | 45 条路径（公网站点 31、Laravel 站点 14）的状态码都符合预期（含 `%2e`、`../` 绕过写法）；`/storage/` 的下载头、图片类型正确；身份桥不继承公共头；发短信第 7 次起 429、登录第 22 次起 429、`auth/me` 60 次不受限 |
| 04 和上线脚本里的片段生成段 `diff` | 逐字相同；两边生成的文件一致（响应头文件在沙箱里因为没有身份桥目录而不同，属预期） |
| 上线脚本在沙箱里跑（路径替换到 `/tmp/jdy2-fix-H/sb`，站点文件用线上副本，`nginx -t` 真测、reload 用空壳）：预演、执行 2~8、再执行一遍、逐步回滚 | 预演不改任何东西；第二遍没有任何动作；全部回滚后文件内容、属主、权限和执行前逐项相同；日志里没有口令 |
| `lib.sh` 新函数（库名校验、产物密钥扫描、cron 服务探测） | 符合预期 |

**二阶段**

| 做了什么 | 结果 |
|---|---|
| H 名下全部脚本在服务器 `bash -n`（含改过的 `apply-overlay.sh`、07、05、update、harden、lib、上线脚本） | 全部通过 |
| 在 `/tmp/jdy2-fix-H/` 的干净上游副本上叠 overlay、带全部 patches.d 跑两遍补丁脚本 | 两遍退出码都是 0；第二遍新打 0 处、已打过 267 处 |
| 在这个打过补丁的副本上，执行 `apply-overlay.sh` 里的补丁标记检查和语法检查（从脚本原文取出执行） | 0 项失败；overlay 新文件语法检查 69 个；`FormInstanceService.php` 的标记正好 7 处、`ApprovalRuntimeService.php` 正好 3 处 |
| 07 生成的对账脚本和 cron 文件渲染到临时目录 | 脚本 `bash -n` 通过；cron 三行内容正确 |
| `jdy2.conf.example` 当作 shell 文件 source | 通过 |

二阶段没验的：**`apply-overlay.sh` 里路由、命令、中间件三类自检和全部行为探测没有执行过**。要执行就得跑 artisan，需要 vendor；我本来想把线上的 vendor 软链进临时副本，这个做法被工具的安全检查拦下了——事后看拦得对，`composer dump-autoload` 会顺着软链写进 `/opt/jdy2`。所以这几类只按各包交接单和仓库源码核对了名字，第一次正式叠加时要有人盯着输出（上线手册阶段 5 和第 10 节第 5 条都写了）。`JDY2_GW_*` 等开关的透传、分批开关也只做了语法检查。

阶段一没验的：`push.ps1`、`push-dir.ps1`（本机没有 PowerShell）；`harden.sh`、`06`、`update.sh`、`backup.sh` 的新逻辑没有在真实目录上执行过（会改 `/opt/jdy2`）；上线脚本没有在真服务器上预演（约定要主管同意），第 9、10 步的执行分支和第 3 步的自检只在沙箱里走了前半；`JDY2_FPM_SANDBOX=on` 没在真实业务上试过。

过程中发现并修掉的一个问题：上线脚本预演时 `find | 记录函数` 的管道被提前关闭导致脚本静默退出，已改。

---

## 第二轮（依据 `audit/review/R1~R4.md` 和主管的两次追加）

没有做 git 写操作；服务器只用了 `/tmp/jdy2-fix-H/`，已删除；没有碰 `/opt/jdy2`、`/etc`（只读查看除外）。

### 逐条结果

| 复核编号 | 结果 | 做了什么 |
|---|---|---|
| R4 B-1（阻断） | 已修 | `lib.sh` 的 `dist_secret_scan`：键名改成「以 PASS / PASSWORD / SECRET / SECRET_KEY / TOKEN 结尾」才算密钥（`VITE_SERVICE_EXPIRED_TOKEN_CODES`、`JDY2_INTERNAL_TOKEN_ENFORCE_SERVICES` 不再命中）；命中时打印是哪个键。`update.sh`：前端两道检查不过时只是不切换前端并把前端源码退回旧提交，**不再走整轮回退**（不动后端、不删库恢复），退出码 2 |
| R4 B-2（阻断） | 已修 | 上线脚本第 4~7 步改成**按键留底、按键回滚**：只把本脚本改过的键改回原值；当前值不是本脚本写的那个值（之后被改过）的键跳过并报出来；不再整文件备份 `jdy2.conf` 和 `.env`。回滚第 6 步要再确认一次，回滚第 5 步打印后果。第 3、8、10 步仍按文件，但记了执行后的指纹：文件之后又被改过就拒绝，`--force` 才覆盖，覆盖前另存当前文件。手册第 2、6 节已改 |
| R4 B-3（阻断） | 已修（H 的部分） | `lib.sh` 不再用旧机器的 IP 当 `PUBLIC_HOST` 的默认值，没填时取本机地址。14 的脱钩是 B 做的（`JDY2_CRONTAB_SERVER_IP`）；我核对了 14 现在的取值顺序，这台服务器上 `PUBLIC_HOST` 变了不影响它。手册阶段 8 按 B.md 第二轮重写 |
| R4 B-4（阻断） | 已修 | `apply-overlay.sh`：写 `.env` 的那一段拆成 `audit_write_env`，在叠代码之前执行；新增 `backend-files` 模式（只写 `.env`、叠文件、打补丁）。`update.sh`：`reset` 之后立刻调 `backend-files`，再 composer，再完整叠加；回退路径同样处理。手册把上线脚本第 5 步写成阶段 5 的硬前提 |
| R4 S-1 | 已修 | `sync-src.sh hardsys` 单独一套规则。对照了服务器上的实际目录：排除 `/workspaces`、`/gateway`、`/build`（服务器上有、仓库里没有）、`/.env.secrets`、`/console/.env`、`/console/storage`、`/console/bootstrap/cache`、所有 `vendor` / `node_modules` / `dist`；`base-kit` 的 `storage`、`bootstrap/cache` 只保护不排除。F 清单里的项都覆盖了 |
| R4 S-2 | 已修 | 03 不管 `ONLY_APP` 是什么，结尾都把 `OSS_RAW_TOKEN` 写进网关和文件服务两边，代开密码写进 users |
| R4 S-3 | 部分修 | `restore_db`：先验备份文件完好再删库；单个库失败不中断，记下来继续，最后列出没恢复成的库；打印会丢数据的时间窗口。**没做**：导入临时库再切换、MongoDB 同点备份。所以手册要求这一轮不开每日自动更新 |
| R4 S-4 | 已修（04 的部分） | 04 用 `trap` 兜住所有中途退出，nginx 和池一起还原；池已 reload 过的话还原后再 reload。08~12、21 的同类问题认为归 E、F（14 的 B 已修） |
| R4 S-5、S-6、S-7 | 认为归 F | F 第二轮已修 |
| R4 S-8 | 归 E，E 已修 | 主管把它列在我名下；我去看时 E 已经改了 18 和 08，我没有动 |
| R4 S-9 | 已修 | `06-account.sh --rotate` 不受 `production` 限制；先改库，成功后才写 `jdy2.conf` |
| R4 S-10 | 已修 | 同 B-3 的 `lib.sh` 改动；09 那一层 E 已补 |
| R4 S-11 | 已修（手册） | 阶段 9 改成「这一轮不要开每日自动更新」，并列为签收项 |
| R4 S-12 | 部分修 | 03 有失败项时退出码 1。**没做**：跑之前自动备份、seeder 每次重跑的问题 |
| R4 S-13 | 已修 | 13 调 04、05 的输出先落日志再判断退出码；storage 权限改用 `fix_runtime_perms` |
| R4 S-14 | 认为归 A | 补丁脚本的 `--check` 模式 |
| R4 S-15、R3-18 | 已修 | `/storage/` 下 mp4 / webm / mp3 / m4a / wav / ogg 也按原类型出（可内嵌播放）；svg 仍强制下载。手册前置条件加了「上线前查一遍现有附件类型」 |
| R4 S-16 | 部分修 | `backup.sh` 列 Mongo 库失败算失败；手册写了恢复做法和不在备份里的东西。**没做**：恢复脚本、SQL / Mongo 导出加密、扩大备份范围 |
| R4 J-2 | 已修 | `ensure_conf_secret` 加文件锁；手册写明串行 |
| R4 J-4 | 部分修 | 每个来源地址的长连接上限缺省从 10 调到 20。没有改成只数流式路径（分不出哪些路径是流） |
| R4 J-7、J-10、J-11、J-12 | 已修 | 先查单引号再写；`health.sh` 非 root 直接说明；03b 查询失败就停；上线脚本第 2 步自检加上传目录和锁文件 |
| R4 J-1、J-3、J-8 | 已写进手册 / 不修 | J-1、J-3 写进手册阶段 1、4。J-8（每次叠加都跑全部租户库迁移）没改，B 要求每次都跑 |
| R4 J-5、J-6、J-9 | 不在本包 | J-5 归 B（已修）；J-6 是 16 每次重启二维码服务，没改，列为遗留；J-9 归 E、F |
| R4 3.1~3.3（兼容层） | 已修 | `01-prepare.sh` 新增 `compat_layer`：Debian 系上检查并补齐 nginx 用户、`/etc/php-fpm.d` 软链、`php-fpm` 命令、`php-fpm` / `mysqld` 服务别名、`/run/php-fpm` 的 tmpfiles、`/var/log/php-fpm`、nginx 的 `user nginx` 和 `log_format main`、cronie、acl。`--compat-check` 只查不改 |
| R4 六（手册 H-1~H-12） | 已修 | 逐条改进手册 |
| R3-04 | 已修 | 登录档缺省 120 次 / 分、突发 60（和网关对齐）；登录、发短信两档只数 POST |
| R3-12 | 已写进手册 | 阶段 5：forms 的 overlay 和网关在同一次运行里落盘，不要只叠网关 |
| R3-14 | 已写进手册 | 阶段 4 |
| R2-01 | 已修（nginx 这一层） | `$jdy2_deny` 加 `~*^/crontab/.*protocol(api\|storage)`，04 和上线脚本第 3 步都有。比 B 给的写法宽（`web/index.php/…` 这种路径也挡） |
| R2-05 | 已写进手册 | 第 9 节第 6 条（四选一）、签收项第 8 条。开关没动 |
| R2-06、R2-07 | 已写进手册 | 签收项 3a、3b、4、4a（E.md 7.4 的四条） |
| R2-16 | 已修 | `apply-overlay.sh` 行为探测加「带口令取套餐额度应 200」 |
| R2-20 | 第一轮已做 | nginx 限连接和独立的长连接池在 04 里；E 的全平台上限 12 小于 AI 池 16 |
| R1-06、R1-07 | 已写进手册 | 开关全开是签收项；清固定码是人工必做项 |
| B 第二轮追加 | 已做 | `apply-overlay.sh` 自检加 users 的 `me-cache/forget` 路由；`JDY2_CRONTAB_SERVER_IP` 进 `jdy2.conf.example` |
| F 第二轮追加 | 已写进手册 | 身份桥「待确认映射」只有运维接口（7.3 节、第 10 节） |

### 第二轮改动的文件

`server/` 下：`lib.sh`、`01-prepare.sh`、`03-backend.sh`、`03b-company-bootstrap.sh`、`04-fpm-nginx.sh`、`06-account.sh`、`13-domain.sh`、`apply-overlay.sh`、`backup.sh`、`health.sh`、`hotfix-audit-2026-12.sh`、`jdy2.conf.example`、`sync-src.sh`、`update.sh`；`audit/上线手册.md`。

新增或变了缺省值的键：`JDY2_RL_AUTH` 缺省 30r/m → 120r/m；`JDY2_STREAM_PER_IP` 缺省 10 → 20；`JDY2_PUBLIC_HOST` 没填时取本机地址（原先是旧机器的 IP）。`apply-overlay.sh` 多一个参数 `backend-files`。上线脚本多一个参数 `--force`。

### 第二轮会改变的行为

- 上线脚本回滚第 4~7 步不再整文件还原；备份目录里不再有 `jdy2.conf` 和 `.env` 的整份副本（改成每个键一个小文件）。
- 音视频附件可以在页面里播放了（第一轮会变成下载）。
- 同一出口的登录限速放宽到和网关一致。
- `update.sh` 前端检查不过时后端更新保留、前端不切换，退出码 2。
- 03 有迁移或填充失败时退出码 1（17 调它，会跟着停）。
- `JDY2_PUBLIC_HOST` 没填的机器上，在线文档的拉取白名单、二维码的来源白名单里的 IP 从旧机器的地址变成本机地址（重跑 09、13、16 后生效）。

### 第二轮验收

| 做了什么 | 结果 |
|---|---|
| 全部脚本在服务器 `bash -n`（bash 5.2） | 通过 |
| B-1 复现：用线上真实的 `vueweb/.env`，产物里放入 `VITE_SERVICE_EXPIRED_TOKEN_CODES` 的值，调 `dist_secret_scan` | 通过（原先返回 1）。再放入上游 `.env` 里 MQTT 口令的值：返回 1，并指出键名 |
| B-2 复现（沙箱，路径替换到 `/tmp`）：执行 4~7 步 → 模拟补 `jdy2.conf`、往 `.env` 加服务间口令、有人改了一个键 → 晚回滚第 4、5 步 | 第 4 步只改回 8 个键，被人改过的那个跳过并报出；固定码仍为空；后补的 `jdy2.conf` 键和服务间口令都在。第 5 步只删掉自己加的 4 个键、1 个键改回原值。回滚第 6 步不确认就不执行 |
| 第 3 步执行后模拟「04 重新生成过」再回滚 | 拒绝；加 `--force` 才还原，当前文件另存。第 8 步执行后立刻回滚正常。日志里没有口令 |
| 04 渲染到临时目录 + 线上 E、F、B 站点的只读副本，`nginx -t -c` | 通过 |
| 临时目录里起独立 nginx（只监听本机测试端口，测完即停）验新规则 | 协议网关 4 种路径写法都是 404，正常消息接口不受影响；mp4 / mp3 按原类型出，svg 仍是下载；登录 POST 第 63 次起 429；扫码状态的 GET 80 次不受限 |
| `01-prepare.sh --compat-check`（只读）在开发服务器上 | 「兼容层齐全」 |
| 04 和上线脚本里的安全片段段落 `diff` | 逐字相同 |

**没有验的**：

- `apply-overlay.sh` 改顺序之后只过了语法检查，没有执行过（和第一轮一样，路由类自检和行为探测也没执行过）。
- `update.sh` 的新流程（`backend-files`、前端不切换、`restore_db`）没有执行过。
- `01-prepare.sh` 兼容层的「补」分支没有执行过（会改 `/etc`），只跑了检查分支；全新 Ubuntu 上从头装的结果没有验证。
- 04 的 `trap` 还原、03 / 06 / 13 / 03b / `sync-src.sh hardsys` 的改动只过了语法检查。
- 上线脚本仍然没有在真服务器上执行过。

---

## 收尾（依据 `audit/review/R5.md` 和主管的收尾清单）

| 事项 | 结果 |
|---|---|
| R5-01：`DATAFACTORY_MEMBER_READ_EXEMPT` 缺省改为 false | `jdy2.conf.example` 加 `JDY2_DATAFACTORY_MEMBER_READ_EXEMPT`（注释写明影响）；`apply-overlay.sh` 透传到网关 `.env`；手册 7.2 写了影响和两种回退办法，5.4 归类 |
| R5-01：`PRINT_READ_GUARD` 的旧缺省 | `jdy2.conf.example` 和手册 5.4 更正为 `enforce` |
| D 第二轮新键 | 核对了代码里的键名和缺省值：`OSS_PLATFORM_CERT_READ`（true）、`OSS_PLATFORM_CERT_DOMAINS`、`OSS_PLATFORM_CERT_MENU_KEYS`（网关）、`DF_DEBUG_ROUTES_ENABLED`（datafactory，false）。都有缺省值，不需要必写；四个都加进了透传表和 `jdy2.conf.example`（注释掉的）。调试开关写成 true 时 `apply-overlay.sh` 告警 |
| R2-11：`JDY2_FRONTEND_DEP_UPGRADES` | `lib.sh` 从 `jdy2.conf` 读、校验（0 / 1）、缺省 0 并导出，`apply-overlay.sh`、`update.sh` 调补丁脚本时拿到的是同一个值；05 和 update 在日志里说明当前状态；`jdy2.conf.example` 加键；手册第 10 节第 11 条写明单独一次上线的步骤和回退 |
| `JDY2_FORMS_SCOPE_GUARD=off` | 手册 5.4 和 `jdy2.conf.example` 写明它是整个关闭栏目守卫、只能应急；`apply-overlay.sh` 看到 off 每次告警 |
| `PLAN_CENTER_MENU_FOR_PLATFORM` | 透传表、`jdy2.conf.example`、手册 5.4 和 7.2 都按缺省 false 写。**写的时候 A 的代码里缺省还是 true**（`config/jdy2_guard.php:135`），等 A 改完才和文档一致；A 不改的话，要在 `jdy2.conf` 里显式写 `JDY2_PLAN_CENTER_MENU_FOR_PLATFORM=false` |

改动文件：`server/lib.sh`、`apply-overlay.sh`、`05-frontend.sh`、`update.sh`、`jdy2.conf.example`、`audit/上线手册.md`。

验收：改过的脚本本机和服务器 `bash -n` 通过；`jdy2.conf.example` 能被 source；在服务器 `/tmp/jdy2-fix-H/` 里用一份临时的 conf 验了 `lib.sh` 对这个键的三种情况（没写 → 0；写 1 → 导出 1；写别的 → 报错退出）。透传逻辑本身没有执行过（要跑 `apply-overlay.sh`），只核对了键名和代码里 `env()` 读的名字逐个一致。

