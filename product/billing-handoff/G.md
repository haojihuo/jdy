# G 包交接单：部署脚本（2026-12-07）

## 1. 做了什么（文件清单）

| 文件 | 改动 |
|---|---|
| `server/23-billing-service.sh`（新） | 照 21 的写法（21 有配置快照 / 失败还原，22 没有，取 21）。`bash 23-billing-service.sh` 整套；`bash 23-billing-service.sh selftest` 只做健康检查和自检，不改东西。步骤：<br>0. jdy2.conf：`JDY2_BILLING_PORT=9225`；用 `ensure_conf_secret` 生成 `JDY2_BILLING_INTERNAL_TOKEN`、`JDY2_BILLING_GATEWAY_TOKEN`（32 字节十六进制）、`JDY2_BILLING_DB_PASS`（24 字节），只生成一次、不打印；`ensure_conf_default JDY2_BILLING_ENFORCE true`；两把口令相同就停。<br>1. 库 `jdy2_billing` + 账号 `jdy2_billing`@localhost/127.0.0.1，只对这一个库 `GRANT ALL`；再查一遍别的库上和全局有没有权限，有就停。<br>2. `.env`（没有就从 `.env.example` 复制；先 640 root:nginx 再写口令）：APP_*、DB_*、`BILLING_GATEWAY_TOKEN`、`BILLING_INTERNAL_TOKEN`、`BILLING_ENFORCE`、`COMPANY_SERVICE_URL`(9207)、`RULES_SERVICE_URL`(9204)、`USERS_SERVICE_URL`(9206)、`PLATFORM_COMPANY_ID`、`INTERNAL_SERVICE_TOKEN`（只读 jdy2.conf，不生成）；jdy2.conf 里有值的 `JDY2_BILLING_BANK_*` / `JDY2_WECHAT_PAY_*` / `JDY2_ALIPAY_*` 去掉 `JDY2_` 前缀原样写进 .env（值里有空格、引号等时加双引号）。<br>3. composer install --no-dev（失败换阿里云镜像重试）→ 没有 APP_KEY 就 key:generate → optimize:clear → `migrate --force` → `db:seed --force` → `billing:sync-upstream-plans`（有这个命令才跑，失败就停）→ `billing:migrate-existing`（有才跑，在 seed 之后；`JDY2_BILLING_MIGRATE_EXISTING=0` 可跳过）→ `config:cache` → 权限归位（storage / bootstrap/cache 属组 nginx、去掉 other；代码目录 root、go-w）。<br>4. php-fpm 池 `jdy2-billing`（max_children 16、慢日志 5 秒）+ nginx 站点 `127.0.0.1:9225`（include `jdy2-sec-php.inc`）；`php-fpm -t` / `nginx -t` 不过或中途退出，两份配置都还原（同 21）。<br>5. `/opt/jdy2/bin/billing-task.sh <settle\|lifecycle\|reconcile\|pay-timeout>`（只认这四个；每个一把 flock 锁，锁文件由 `ensure_run_lock` 预建；`timeout` 兜底 600 / 3600 秒；日志 `/opt/jdy2/logs/billing-cron.log`）；`/opt/jdy2/bin/billing-stock-report.sh`（存量上报，见下）；`/etc/cron.d/jdy2-billing`，`CRON_TZ=Asia/Shanghai`：每分钟 settle、每 5 分钟 pay-timeout、00:10 lifecycle、01:00 存量上报、01:30 reconcile。四个 billing 命令里缺哪个就提醒一句，cron 照装。<br>6. 自研服务（ai / page / docgen / survey / weboffice）的 `.env`：只写它们 `.env.example` 里出现的 `BILLING_SERVICE_URL`（或 `BILLING_URL` / `BILLING_BASE_URL`）和 `BILLING_INTERNAL_TOKEN`；B 包接好之前一个都没有，这一节不做事。配置缓存过的重新 config:cache；ai-service 发一次 `queue:restart`（worker 下一分钟由 cron 拉起，读新 .env）。<br>7. 健康 + 自检：`/up` 200；带内部口令问平台企业（`JDY2_PLATFORM_COMPANY_ID`，默认 1）的 `GET /api/v1/internal/billing/entitlements/{id}` 应 200；不带内部口令应 403；`/api/v1/billing/overview`、`/api/v1/billing/admin/editions` 不带网关口令应 403。口令写进 `/run` 下的 600 临时文件，`curl -H @文件` 读，不上命令行。自检不过时脚本以非 0 退出（装好的东西不回滚），不打印 `JDY2_23_DONE`。 |
| `server/lib.sh` | `OWN_SERVICES` 加 `billing-service`（harden / backup / sync-src 都从这里取）。 |
| `server/sync-src.sh` | 可以 `sync-src.sh billing-service`，完了提示跑 23；`all` 时仓库里还没有的服务只提醒、跳过（原先会直接停，billing-service 合进来之前全量同步会失败）。 |
| `server/health.sh` | billing 一段：/up、/health、fpm-ping；不带口令直连内部接口和企业端接口（都应 403）；经网关 `/api/v1/billing/overview`（没登录应 401）；cron 文件在不在；结算日志超过 5 分钟没动就提醒。 |
| `server/update.sh` | `health_backend` 加 billing（/up 不是 200 算失败）；**`restore_db` 不再回退 `jdy2_billing`**（见第 3 节）。 |
| `server/harden.sh` | `/etc/cron.d/jdy2-billing` 在时预建四个锁文件；.env 640、storage 权限、代码目录收紧都通过 `OWN_SERVICES` 自动覆盖 billing-service。 |
| `server/07-cron.sh` | 装完每晚备份后核对 `jdy2_billing` 在备份范围里（backup.sh 本来就按 `jdy2_%` 取全部库，.env 跟 `OWN_SERVICES` 进密钥包，不用改 backup.sh）。 |
| `server/jdy2.conf.example` | 新加一节：`JDY2_BILLING_PORT=9225`、`JDY2_BILLING_ENFORCE=true`、`JDY2_BILLING_MIGRATE_EXISTING=1`、三把自动生成的键（注释掉）、`JDY2_BILLING_BANK_ACCOUNT_NAME/BANK_NAME/BANK_ACCOUNT_NO`（空值）、`JDY2_WECHAT_PAY_*` / `JDY2_ALIPAY_*`（全部注释）；文件末尾「脚本自己生成的键」加三行。 |

## 2. 怎么验证的

- `bash -n` 过：23-billing-service.sh、lib.sh、sync-src.sh、health.sh、07-cron.sh、harden.sh、update.sh、jdy2.conf.example。
- 23 里生成的两个脚本（billing-task.sh、billing-stock-report.sh）单独渲染出来再 `bash -n`，过；看过渲染结果，变量展开正确。
- `env_quote` 用空格、`#`、`"`、`'`、`\`、`$`、纯数字几种值试过，输出符合 phpdotenv 双引号转义规则。
- 服务器只读查看：9225 没被占用；docgen / page 的池、站点、cron 文件名和写法与 21 / 22 一致；jdy2.conf 现有键名（只看键名）；`companies` 表没有 `is_platform` 列，所以自检用 `JDY2_PLATFORM_COMPANY_ID`；curl 8.5（支持 `-H @文件`）。
- **没有 shellcheck**（本机和服务器都没装，没去下载）。**没有在服务器上跑任何脚本**；billing-service 目录本次还不存在，23 没有实跑过。

## 3. 与契约不一致的地方及理由

1. 总控说「secrets 生成到 /etc/jdy2/jdy2.conf」；实际总配置一直是 `/opt/jdy2/jdy2.conf`（lib.sh 的 `JDY2_CONF`，21 / 22 都写这里），照现状写，没新建 /etc/jdy2。
2. jdy2.conf.example 里三把口令写成注释掉的空值，而不是 `KEY=`：`ensure_conf_secret` 只认 `KEY=非空`，留一行空的 `KEY=` 会让 conf 里出现重复键（后一行生效，但看着乱）。样例原有约定也是「自动生成的键只列名字」。
3. update.sh 回退时不恢复 `jdy2_billing`（契约没写，属于部署方面的补充）：update.sh 只更新上游，从不迁移计费库；按旧逻辑上游迁移失败会把计费库也删掉重导，抹掉这段时间已到账的支付回调和扣费。备份照做。
4. 21 / 22 都没有 dry-run，23 也没做；改为加了只读的 `selftest` 模式。
5. 23 的第 6 节会写自研服务（B 包那几个）的 `.env`：契约里没有哪个包负责「自研服务的 .env 写 billing 地址和口令」（apply-overlay.sh 只管上游和网关，08/09/11/21/22 不在任何人的白名单里），只能放在 23；只写 `.env.example` 里有的键，不加新键。
6. 存量上报的命令名没有依据（B.md / C.md 还没有），按约定写成 `billing:stock-report` 的占位清单，运行时只跑真存在的命令。

## 4. 需要别的包配合

- **A（billing-service）**：
  - 提供 `.env.example`（键名和空值）。23 写的键：`BILLING_GATEWAY_TOKEN`、`BILLING_INTERNAL_TOKEN`、`BILLING_ENFORCE`、`COMPANY_SERVICE_URL`、`RULES_SERVICE_URL`、`USERS_SERVICE_URL`、`PLATFORM_COMPANY_ID`、`INTERNAL_SERVICE_TOKEN`；收款账户按 `BILLING_BANK_ACCOUNT_NAME` / `BILLING_BANK_NAME` / `BILLING_BANK_ACCOUNT_NO` 读（不一样就告诉总控，改 conf 样例的键名即可，脚本是按前缀转写的）；微信 / 支付宝按 `WECHAT_PAY_*` / `ALIPAY_*` 前缀读，私钥用文件路径，不要整段 PEM 进 .env。写回上游如果要别的地址或口令，告诉总控。
  - 每次部署都会跑 `db:seed --force`、`billing:sync-upstream-plans`、`billing:migrate-existing`：三个都**必须幂等**，种子只补缺、**不覆盖平台改过的价格 / 配额 / enforce**。
  - 命令名就是 `billing:settle`、`billing:lifecycle`、`billing:reconcile`、`billing:pay-timeout`（cron 以 nginx 跑，单个命令自己不要再加锁或长驻）。
  - 要有 `/up`（Laravel 默认）；最好也有 `/health`（不带敏感信息）。
  - `config:cache` 之后 `env()` 只能在 config 文件里用。
  - 内部接口没口令 → 403，企业端 / 平台端没网关口令 → 403（23 的自检按这个判）。问平台企业的 entitlements 不要有写库以外的副作用。
  - 支付回调走网关转发，REMOTE_ADDR 是 127.0.0.1；要取客户端 IP 用 `X-Forwarded-For`（只信 127.0.0.1 来的）。
- **B（自研服务）**：在各自 `.env.example` 里加 `BILLING_SERVICE_URL=`、`BILLING_INTERNAL_TOKEN=`（用这两个名字 23 才会写）。存量上报命令的实际名字和所在服务写进 B.md，G 改 23 第 5 节的占位表。
- **C（上游 overlay）**：oss / forms 的存量上报命令名同上；上游各服务的 billing 地址和口令由 D 的 apply-overlay.sh 写。
- **D（网关 / apply-overlay.sh）**：从 jdy2.conf 读 `JDY2_BILLING_PORT`、`JDY2_BILLING_GATEWAY_TOKEN`（网关）、`JDY2_BILLING_INTERNAL_TOKEN`（上游服务）；**不要在 apply-overlay 里生成这几把口令**（由 23 生成，两处生成会对不上），没有就提示先跑 23。
- **总控**：部署文档.md（不在 G 的白名单）第 5.4 节的脚本顺序表要加一行 23，12.1「更新」加 `sync-src.sh billing-service` + 23。

### 部署顺序（总控照这个跑；都在服务器上以 root）

```bash
# 0) 合并 A–G 后，把仓库更新到 /opt/jdy2/src
cd /opt/jdy2/src && git pull
bash server/sync-src.sh bin                 # 新脚本（含 23、改过的 lib/health/harden/update/07）
bash server/sync-src.sh billing-service     # 计费服务代码
bash server/sync-src.sh overlay             # C / D / E / F 的 overlay
for s in ai-service docgen-service survey-service weboffice-service; do bash server/sync-src.sh $s; done   # B
# page-service 不能用 sync-src（不在它的清单里，见第 5 节）：本地按 22 脚本开头的 push-dir.ps1 命令推上去
# 1) 计费服务：库、.env、迁移、种子、上游 plan、存量迁移、池、站点、cron、自检
bash /opt/jdy2/bin/23-billing-service.sh            # 末行应为 JDY2_23_DONE
# 2) 自研服务按各自脚本重装（让 B 的代码和迁移上线）；之后再跑一次 23，第 6 节才会把 billing 地址和口令写进它们的 .env
bash /opt/jdy2/bin/08-ai-service.sh && bash /opt/jdy2/bin/18-ai-tool-worker.sh
bash /opt/jdy2/bin/22-page-service.sh
bash /opt/jdy2/bin/21-docgen-service.sh
bash /opt/jdy2/bin/11-survey-service.sh
bash /opt/jdy2/bin/09-weboffice-service.sh
bash /opt/jdy2/bin/23-billing-service.sh            # 再跑一次（幂等），这次第 6 节会写自研服务的 .env
# 3) 网关 + 上游（D、C）
bash /opt/jdy2/bin/apply-overlay.sh backend
# 4) 消息中心补丁（C 的 crontab-patches/billing*）
bash /opt/jdy2/bin/14-crontab.sh
# 5) 前端（E、F）
bash /opt/jdy2/bin/apply-overlay.sh frontend && bash /opt/jdy2/bin/05-frontend.sh
# 6) 权限归位、备份核对、体检
bash /opt/jdy2/bin/harden.sh
bash /opt/jdy2/bin/07-cron.sh
bash /opt/jdy2/bin/health.sh                        # billing 一段全绿；gateway /billing/overview 应 401
bash /opt/jdy2/bin/23-billing-service.sh selftest   # JDY2_23_SELFTEST_OK
```

如果想先只计量不拦：第 1 步之前在 jdy2.conf 写 `JDY2_BILLING_ENFORCE=false`，观察几天后改 true 再跑 23。
如果想先看存量迁移的结果：第 1 步之前写 `JDY2_BILLING_MIGRATE_EXISTING=0`，确认后改 1 再跑 23。

## 5. 已知问题

- 23 没有实跑过（billing-service 还不存在，也不允许跑服务器脚本）；第一次在服务器上跑时要盯着输出。没有 shellcheck。
- 存量上报命令是占位清单（`billing:stock-report`），等 B.md / C.md。
- 计费库和其它库一样只有每晚 2:30 一次备份（外加 update.sh 更新前一次）：钱包数据最多可能丢一天。建议以后给 `jdy2_billing` 加每小时一次的单库备份或开 binlog，这次没做（不在要求里）。
- `page-service` 不在 lib.sh 的 `OWN_SERVICES` 里（原来就这样，不是这次引入的）：harden 不收紧它的 .env / 代码目录、每晚备份的密钥包不带它的 .env、`sync-src.sh all` 不同步它。要不要加，由总控决定（加了会让 sync-src all 镜像同步它，它有 toolchain/node_modules、dist 等，排除规则需要核对）。
- `billing-cron.log` 不做轮转（和 docgen-worker.log 一样），每分钟一行页眉加命令输出。
- 自检用平台企业问权益：如果 A 实现成「首次被问到时给它建一条记录」，每次自检都只是读到同一条，不算副作用；平台企业以外的企业不会被问。
