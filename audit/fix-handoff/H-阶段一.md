# H 包交接单 · 第一阶段（运维脚本与上线脚本）

2026-12-06。第二阶段（整合 `apply-overlay.sh`、各包 `.env` 键、定稿上线脚本和 `audit/上线手册.md`）等其余交接单到齐后做，本单届时并入 `H.md`。
本阶段没有改服务器上的任何东西；验收只用了 `/tmp/jdy2-fix-H/`，已删除。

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

没有动：`02`、`03b`、`13`、`tmp-fix-platform.sh`、`seed/`、`apply-overlay.sh`（第二阶段改）。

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

已写进 `jdy2.conf.example` 但脚本还没接的（第二阶段按各包交接单接上）：`JDY2_GATEWAY_TOKEN_ENFORCE`、`JDY2_INTERNAL_TOKEN_ENFORCE`、`JDY2_TOKEN_IDLE_MINUTES`、`JDY2_BRIDGE_AUTO_LINK_TENANT`、`JDY2_HS_QUOTA_ENFORCE`、`JDY2_AI_WORKERS`、`JDY2_HS_WORKERS`。

`.env`（03 新写的键）：网关 `OSS_RAW_TOKEN`、`CORS_ALLOWED_ORIGINS`、`AUTH_PUBLIC_SMS_FLOWS`；oss `OSS_RAW_TOKEN`（改为取 `jdy2.conf`）；users `SANCTUM_EXPIRATION_MINUTES`；forms `CRONTAB_TIMEOUT`。

nginx 新增 4 个生成文件：`jdy2-00-security.conf`、`jdy2-sec-headers.inc`、`jdy2-sec-front.inc`、`jdy2-sec-php.inc`；新增站点和池 `jdy2-gateway-long`（127.0.0.1:8082）。01 新增 `jdy2-tuning.cnf`（MySQL）和 `/etc/php-fpm.d/jdy2-00-global.conf`。

## 三、需要其它包配合的事（H 不能改它们的文件）

1. **E、F 的部署脚本（08、18、21、10）**：现在还在 `install -d -o nginx … /opt/jdy2/run`，每跑一次就把锁文件目录的属主改回运行用户（root 的 cron 锁也在这个目录，可被换成软链）。请改成 `ensure_run_lock <锁文件名> [属主]`（`lib.sh` 已提供）。不改也不会坏功能，只是要等下一次 `harden.sh` 才归位。
2. **E、F、B 的站点模板（08、09、11、12、21、10）**：请在 `location ~ \.php$` 之前加一行 `include /etc/nginx/conf.d/jdy2-sec-php.inc;`。上线脚本第 3 步会给线上现有的这些站点插这一行，但它们的脚本重跑后会丢。`14-crontab.sh` 的站点不用加（已有自己的 `/upload/` 拦截）。
3. **F 的 `jdy2-hs-front.inc`（10）**：`/hs/` 下自己写了 `add_header` 的 location 不会继承公共安全头。要加 CSP sandbox 的话，请同时带上 HSTS 和 nosniff，或 include `jdy2-sec-headers.inc`（注意它里面有 `frame-ancestors` / `X-Frame-Options`，别重复）。另外它把 `/api/v1/hardsys/` 转给 8081、读超时 600 秒，所以普通网关池的终止时间我定在 600 秒，没有按审计建议降到 120。
4. **E、F、B 的 cron 文件**：请都加 `CRON_TZ=Asia/Shanghai`（14 已有）。
5. **G**：没装消息中心 / 二维码时，05 现在写的是空地址（`VITE_CRONTAB_API_BASE_URL=`、`VITE_QRSTUDIO_IFRAME_URL=`），前端对空值要显示「未配置」而不是回落到写死的外域。
6. **A**：nginx 已按来源地址对 `auth/*` 限速（30 次 / 分，突发 20；发短信 10 次 / 分，突发 5），和网关里的命名限流器是两层，阈值如需对齐请告知。`/api/v1/ai-generator/` 现在走单独的网关池（同一份代码，监听 8082）。
7. **主管**：对话里转来两条消息（I 包完成后的 4 件前端事项、A 包完成后的 routeKey 清单和 5 个返回码）说的都是 `overlay/patches.d/70-frontend.mjs` 和 `G.md`，是 G 包的工作，我没有处理，请转给 G。

## 四、上线后会改变的行为

用新版 04 重新生成站点后：

| 变化 | 影响谁 |
|---|---|
| `/storage/` 下的 `.php` 等脚本 404；位图和 PDF 照常显示，**其余类型（html、svg、docx、视频等）变成下载**；合同、付款凭证目录 403 | 表单里上传过 svg、视频并在页面内预览的用户（线上现有 66 个文件都是 jpg / png / webp，不受影响） |
| 公网 404：`/wps/` 下除 WPS 回调、签名直链、健康检查外的路径；`/bridge-api/admin`、`/bridge-api/internal`；消息中心的任务清单页、接口文档、`static/js/oss.js`；`/qr/actuator`；`/qrstudio/*.md` | 正常用户无影响（在线文档的业务接口本来就走 `/api/v1/weboffice/`）。在公网直接调身份桥管理接口的运维操作要改到本机调 |
| 登录、注册、重置密码、建企业、发短信、其余接口按来源地址限速，超过返回 429；AI 流式连接和 WebSocket 每个来源地址最多 10 条 | 同一出口 IP 的大企业集中登录时可能碰到；**前面有 CDN / 入口机而没配 `JDY2_TRUSTED_PROXY` 时所有人共用一个桶**，要先配好或 `JDY2_RATE_LIMIT=off` |
| 响应多了 HSTS、nosniff、Referrer-Policy、CSP（只报告）；本站只允许同源嵌入，装了身份桥时再放行约定的对方控台域名 | 其它把本站放进 iframe 的外站会被拒绝，需要的话写 `JDY2_FRAME_ANCESTORS` |
| **5174 明文入口在有域名入口时只监听本机** | 还在用 `http://IP:5174` 访问的人、WPS 控制台里填的 5174 回调地址（要改成域名）。要保留写 `JDY2_FRONT_LISTEN=public` |
| 普通网关池单个请求最长 600 秒（原 1800）；users、company 池 120 秒（原 300）、进程数 32（原 8） | 超过 10 分钟的非 AI 接口会被终止；MySQL 连接数要先调大（01） |
| 构建产物长缓存、首页不缓存、文本响应 gzip | 无 |

用新版 03 重写 `.env` 后：接口出错不再返回堆栈；**没有固定验证码**；没填短信宝时公开注册、找回密码关闭；代开账号初始密码是随机值；表单提交后推送消息中心最多等 5 秒（原 20）；`/api/v1/tenant-tests/*` 不再注册。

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
| Z-059 | 已修（上线脚本第 9 步 + health 检查） | 必须在 B 的消息中心补丁上线之后执行 |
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
| Z-168 | 部分已修 | health、lib 口令回落、入口机证书校验已修；`MP_APPID` 写死默认值在 `apply-overlay.sh`，第二阶段改；sshd、`jdy2-hs` 的 shell、服务器遗留物要人做（harden 会列出遗留物） |
| Z-171 | 只做缓解 | CSP 只报告，不拦截；没做 SRI |
| Z-188 | 未修 | `config:cache` 要等各包把 overlay 里直接调 `env()` 的地方清掉才能开，否则这些配置全部读成空；opcache 参数没动 |

配合项：Z-003（nginx 拦 `oss.js`，已做）、Z-013（06 已改）、Z-033（nginx 限速，已做）、Z-039（03 和上线脚本第 5 步，已做）、Z-047（长连接池和连接数上限，已做）、Z-053（realip 原有，限速依赖它，已在注释和预检里提示）、Z-066（05 告警，已做）、Z-067（池参数，已做）、Z-076（`APP_ENV=production`，已做）、Z-077（TTL 已接，空闲超时等 B 的键名）、Z-113（H 名下的 cron 已加时区）、Z-122（池终止时间，已做）、Z-141（03 写白名单，已做）、Z-169（扫描范围，已做）、Z-187（超时值，已做）。Z-024、Z-027、Z-036、Z-049、Z-090、Z-164、Z-191 的 `.env` 行和 cron 在第二阶段随 `apply-overlay.sh` 一起做（Z-027、Z-049 线上先由上线脚本第 7 步处理）。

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

没验的：`push.ps1`、`push-dir.ps1`（本机没有 PowerShell）；`harden.sh`、`06`、`update.sh`、`backup.sh` 的新逻辑没有在真实目录上执行过（会改 `/opt/jdy2`）；上线脚本没有在真服务器上预演（约定要主管同意），第 9、10 步的执行分支和第 3 步的自检只在沙箱里走了前半；`JDY2_FPM_SANDBOX=on` 没在真实业务上试过。

过程中发现并修掉的一个问题：上线脚本预演时 `find | 记录函数` 的管道被提前关闭导致脚本静默退出，已改。
