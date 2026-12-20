# PV 交接单：推广视频（帧印接入 + 模板中心 + 服务商生成 + 推广页）（服务商推广 PV1 + PV2）

契约：`product/19-服务商推广研发契约.md`（§2 跨包签名、§3 白名单、§5 约定）；方案：`product/18-服务商推广与邀请绑定方案.md` §2.1 / §3 `pv_*` / §4 PV1、PV2。
开关 `PARTNER_PROMO_VIDEO_ENABLED` 默认 `false`：所有 `/api/v1/partner/promo/**`、`/api/v1/partner/admin/promo/**` 返回 `FEATURE_DISABLED`，菜单不下发（MenuContext 不出这两个 key），帧印回调返回 503（帧印按退避重试最长约 10 小时，开关打开后还能收到），`promo:run` 直接退出。

## 1. 做了什么

### 1.1 帧印（`jianji/**`）

| 能力 | 文件 | 要点 |
|---|---|---|
| 正式域名 + HTTPS | `deploy/prod-deploy.sh`（新） | **反代选 Caddy**：自动申请 / 续期证书，不需要 certbot + 定时任务，单站点配置最短。参数 `--domain`（必填）、`--return-origins`、`--acme-email`、`--update-env`、`--skip-build`、`--keep-5174`、`--init-tenant`、`--dry-run`；环境变量 `ZY_HOME`（默认 `/opt/zhenyin`）、`CADDYFILE`。先自检（root、源码、compose、Ubuntu、DNS 解析）；**已有 `.env` 不覆盖**：只追加缺的 `PUBLIC_BASE_URL=https://域名`、`ZY_BIND=127.0.0.1`、`COOKIE_SECURE=true`、`TRUST_PROXY=127.0.0.1,172.16.0.0/12`、`FETCH_ALLOW_HTTP=false`、`EDITOR_RETURN_ORIGINS`；现值不同只提示，加 `--update-env` 才改（先备份）；`DB_PASSWORD` / `FILE_SIGNING_SECRET` 缺了直接拒绝、从不生成或改动。然后跑原 `server-deploy.sh` → 装 Caddy → 写带 managed 标记的 Caddyfile（上传 520MB、15 分钟超时、HSTS）→ `caddy validate` → ufw 开 80/443 → HTTPS 健康检查通过后才删 5174 规则 |
| 平台租户 / Key | `apps/server/src/cli.ts` 新命令 `init-platform --name`；`deploy/init-platform-tenant.sh`（新） | 一次建租户 + Key + 回调密钥，同名拒绝。脚本把 JSON 写进 `$ZY_HOME/secrets/platform-tenant.json`（目录 700、文件 600，umask 077 先写 .tmp 再校验再 mv），**终端只打印 `tenant_id` 和 `api_key_prefix`**；文件已在则不重复建；`--dry-run` |
| 编辑器发布后返回 | `config.ts`（`EDITOR_RETURN_ORIGINS`、`COOKIE_SECURE`、`TRUST_PROXY`）、`migrations.ts` v4（`editor_links.return_url`）、`services/return-url.ts`（新）、`services/templates.ts`、`api/v1.ts`、`api/editor.ts`、`api/app.ts`、`web/src/editor/Editor.tsx`、`web/src/api.ts` | `POST /v1/templates`、`/v1/templates/:id/editor-sessions` 收 `return_url`：只收 http/https、不带账号密码、origin 在白名单里（白名单写 https 域名），否则 422 `return_url_invalid` / `return_url_not_allowed`；没配白名单一律不收。打开编辑器时按**当前**白名单再校验一次。编辑器顶栏「返回」按钮 + 发布成功后的返回提示条，跳转追加 `zy_template` / `zy_version`，有未保存改动先确认。CSP 仍 `frame-ancestors 'none'`，调用方新标签页打开。`POST /v1/templates` 另收 `sample_asset_id`（本租户的视频素材）。编辑器 cookie 按 `COOKIE_SECURE` 加 Secure；`trustProxy` 可配 |
| 小改 | `docker-compose.yml` | 端口改 `"${ZY_BIND:-0.0.0.0}:5174:5174"`（不配时行为不变） |
| 文档 / 测试 | `README.md`（正式域名、init-platform、return_url）、`apps/server/test/return-url.test.ts`（新） | |

### 1.2 后端（partner-service，模块 `app/Modules/Promo/**`，自动发现）

| 能力 | 文件 | 要点 |
|---|---|---|
| 帧印客户端 | `Zhenyin/ZhenyinClient.php` | Key 只从 config 读；上传素材、建模板（`aspect_policy=pad`、`return_url`、`sample_asset_id`）、编辑链接、模板 / 版本、出片（`Idempotency-Key`）、查任务、下载成片。**下载只认 `base_url` 同源的 `/files/` 路径**（防 SSRF），流式落盘 + 大小上限。错误：未配置 503 `ZHENYIN_NOT_CONFIGURED`、5xx/429 → 503 `UPSTREAM_UNAVAILABLE`、4xx → 422 `ZHENYIN_REJECTED` |
| 回调验签 | `Zhenyin/WebhookVerifier.php`、`Http/Controllers/PublicPromoController.php` | 照 README：`X-Zhenyin-Signature: t=,v1=hex(HMAC-SHA256(secret,"t.body"))`，常量时间比较，时间窗 `PROMO_WEBHOOK_TOLERANCE`（300s）；`X-Zhenyin-Delivery` 落 `pv_webhook_events`（唯一键）防重放，与状态更新同一事务。成功回调在响应发出后立刻拉回成片，失败由每分钟轮询兜底 |
| 模板中心 | `Templates/TemplateService.php`、`Http/Controllers/AdminPromoController.php` | 新建（上传底片或 https 地址 → 帧印建模板 → 返回编辑链接）→ 同步版本（读回变量，保留旧映射，约定 key 自动识别）→ 映射（约定 7 个 key；不认识的 key 手选来源 / 固定值；必填无来源挡上架）→ 预览（样例服务商或指定主体，出完整成片可在线看）→ 上架（锁定 `listed_version` + 映射 + 变量清单，要求预览与当前映射一致；可选夜间预生成）→ 下架。改映射后上架中的模板仍按锁定映射出片 |
| 变量 | `Support/Vars.php`、`Renders/VariableBuilder.php` | 品牌名 / Logo / slogan 只取**已审核**主页版本；电话、联系人、地区取推广设置；`promo_url` 走 `ReferralLinks::url($subjectId, $s)`。Logo 按 sha256 缓存为帧印素材（`pv_asset_cache`） |
| 出片 | `Renders/RenderService.php`、`Http/Controllers/PartnerPromoController.php` | `input_hash` = 模板 + 锁定版本 + 底片 + 变量（Logo 按文件 ID、promo_url 不含 s）；同 hash 已有成片 / 进行中直接复用（不计次）；`Idempotency-Key` = hash（失败重试用 `hash-r<n>`，素材短号 s 不变）；每日上限 `PROMO_DAILY_RENDER_LIMIT`（失败退回）；在途上限 `PROMO_MAX_INFLIGHT` → 429 `PROMO_BUSY`；退出 / 拉黑 / 冻结 / 非有效会员 → 403 `PROMO_NOT_ELIGIBLE`；资料缺 → 422 `PROMO_VARS_MISSING`（逐条说明） |
| 成片存储 / 下载 | `Storage/LocalPromoStorage.php`（默认）、`Storage/OssPromoStorage.php`（阿里云 OSS V1 签名，无 SDK）、`Renders/SignedLinks.php` | 成片拉回 jdy2 存储；下载走签名链接（HMAC，绑定主体，10 分钟），越权 404；90 天清理 → `expired`，可重新生成 |
| 过期提示 | `RenderService::listFor` | 主页资料 / 推广设置变化或模板换了上架版本 → `stale=true`「可重新生成」 |
| 推广设置 | `Renders/PartnerSettings.php` | 电话（手机 / 座机 / 400、800）、联系人（≤10 字）、地区；格式校验 + Coop 敏感词；只有伙伴管理员能改 |
| 漏斗 | `PartnerPromoController::funnel` | `ReferralStats::funnel($subjectId,$from,$to,$s)`；按素材查只能查自己的 s |
| PR 依赖 | `Ports/ReferralPort.php`、`Ports/ReferralBridge.php` | 按契约 §2 签名写的端口。**PR 已交付** `App\Modules\Referral\Contracts\ReferralLinks / ReferralStats` 并绑定，桥接自动转调真实实现；没绑定时返回 null / 全 0（测试用 `tests/Modules/Promo/Fakes/FakeReferral.php`） |
| 定时 | `Schedule.php`、`Console/PromoRun.php` | `promo:run poll` 每分钟（补拉成片、查卡住的任务、预览状态）；`cleanup` 每天 03:30；`batch` 0:30–6:00 每小时（上架勾了预生成的模板，为全部有效服务商分批出片，每批 `PROMO_BATCH_PER_RUN`）。都 withoutOverlapping |
| 菜单 | `Modules/Core/Services/MenuContext.php` | 平台加 `platform-manage_partner-promo-templates`、伙伴中心加 `partner-center_promo`（有效身份），两者都受开关控制 |

迁移：`database/migrations/2026_12_12_100001_create_promo_tables.php`（只新建表：`pv_templates`、`pv_asset_cache`、`pv_renders`、`pv_partner_settings`、`pv_daily_usage`、`pv_webhook_events`）。路由：`routes/modules/promo.php`；配置：`config/promo.php`。

### 1.3 网关（`overlay/newcube/backend/app/Http/Middleware/InjectPartnerMenus.php`）

`PC_ITEMS` 加 `partner-center_promo`「推广」（团队分工之前），`PLATFORM_ITEMS` 加 `platform-manage_partner-promo-templates`「推广模板」。

### 1.4 前端（overlay/vueweb/src）

- `views/partner-center/promo/index.vue`：邀请码卡片（直接用 PR 的 `components/partner/referral-code-card.vue`，PR 已交付，**没有做占位**）→ 模板库（分类筛选、今日剩余次数、一键生成）→ 我的视频（状态 / 进度，生成中每 8 秒轮询，下载走签名链接，「可重新生成」提示，失败原因，按素材看效果）→ 推广效果漏斗（日期、素材筛选）→ 推广设置。开关关时显示「暂未开放」。
- `views/platform-manage/partner-promo-templates/index.vue`：列表、新建（上传底片 / https 地址 → 新标签页打开编辑器）、详情抽屉（打开编辑器、同步版本、基本信息、变量映射、样例预览 + 看成片、封面、上架（可勾夜间预生成）/ 下架）。编辑器「返回」带 `?zy_template=&zy_version=` 回来时自动同步并打开该模板。
- `service/api/partner-promo.ts`：裸 axios + 自拆信封（同 partner-sandbox.ts），类型就地声明。
- `components/partner/partner-routes.ts`：加 `page('partner-center_promo', …)`、`page('platform-manage_partner-promo-templates', …)` 两条（路由骨架由 elegant 按目录生成）。

## 2. 怎么验证

```bash
# partner-service（不要带从 .env.example 复制的 .env）
php vendor/bin/phpunit tests/Modules/Promo          # 17 tests，282 assertions，全过
php vendor/bin/phpunit                              # 全量 370 tests，0 失败（11 skipped 均为既有）
# 帧印
cd jianji && npm run typecheck && npx vitest run && npm run build   # engine/server/web tsc 干净；5 文件 122 测试全过
bash -n deploy/prod-deploy.sh deploy/init-platform-tenant.sh
ZY_HOME=/tmp/x CADDYFILE=/tmp/x/Caddyfile bash deploy/prod-deploy.sh --domain video.example.com --return-origins https://www.example.com --dry-run  # 打印 DRY_RUN_OK，.env 不变
# 前端
vite build；vue-tsc --noEmit --skipLibCheck   # build 过；vue-tsc 168 → 168（PV 新增 0）
```

帧印 mock（`tests/Modules/Promo/Fakes/MockZhenyin.php`，Http::fake，按 `apps/server/src/api/v1.ts` 的形状应答，Idempotency-Key 同键同内容回放、不同内容 409）覆盖：模板全流程、出片 + 回调 + 拉回 + 复用 + Logo 缓存、签名正确 / 错误 / 重放 / 过期、拉回失败轮询补拉 + SSRF 防护、失败重新生成（`-r2` 键）、每日上限（复用不计）、A 下载不了 B 的视频（签发 404、改 o 参数 403）、开关关（接口 + 菜单 + 回调 503）、资料变更 → 可重新生成、退出 / 拉黑 / GRACE、资料缺失、推广设置校验 + 敏感词、轮询兜底 + 90 天清理、夜间批量、概览 / 模板 / 漏斗、PR 桥接、OSS 签名。

## 3. 部署要加的（部署脚本由总控写 `30-partner-promo.sh` / 改 04）

**partner-service .env 键**（默认值即代码默认）：

| .env 键 | jdy2.conf 键（建议） | 默认 | 说明 |
|---|---|---|---|
| `PARTNER_PROMO_VIDEO_ENABLED` | `JDY2_PARTNER_PROMO_VIDEO_ENABLED` | `false` | 总开关 |
| `PROMO_ZHENYIN_BASE_URL` | `JDY2_PROMO_ZHENYIN_BASE_URL` | 空 | 帧印地址，如 `https://video.example.com`（空 = 未配置，后台提示） |
| `PROMO_ZHENYIN_API_KEY` | `JDY2_PROMO_ZHENYIN_API_KEY`（密钥） | 空 | 来自帧印服务器 `secrets/platform-tenant.json` 的 `api_key` |
| `PROMO_ZHENYIN_WEBHOOK_SECRET` | `JDY2_PROMO_ZHENYIN_WEBHOOK_SECRET`（密钥） | 空 | 同文件 `webhook_secret`；空时所有回调 401，靠轮询 |
| `PROMO_CALLBACK_BASE` | `JDY2_PROMO_CALLBACK_BASE` | 空 | jdy2 对外 https 根地址；回调 = `{它}/api/v1/partner-public/promo/zhenyin/webhook`；空 = 不发回调只轮询 |
| `PROMO_EDITOR_RETURN_URL` | `JDY2_PROMO_EDITOR_RETURN_URL` | 空 | `https://<jdy2 域名>/platform-manage/partner-promo-templates`；它的 origin 必须在帧印 `EDITOR_RETURN_ORIGINS` 里 |
| `PROMO_DAILY_RENDER_LIMIT` | `JDY2_PROMO_DAILY_RENDER_LIMIT` | 10 | 每个服务商每天新出片次数 |
| `PROMO_MAX_INFLIGHT` / `PROMO_BATCH_PER_RUN` | 同名加 `JDY2_` | 200 / 100 | 全站在途上限 / 夜间每批 |
| `PROMO_STORAGE` | `JDY2_PROMO_STORAGE` | `local` | `local`（`storage/app/promo`）或 `oss` |
| `PROMO_LOCAL_ROOT` | 可不配 | `storage/app/promo` | 本地目录（注意磁盘：成片约 5–30MB/条，保留 90 天） |
| `PROMO_OSS_ENDPOINT` / `_BUCKET` / `_ACCESS_KEY_ID` / `_ACCESS_KEY_SECRET` / `_PREFIX` | `JDY2_PROMO_OSS_*`（KEY_SECRET 是密钥） | 空 / `jdy2-promo` | 仅 `oss` 时用 |
| `PROMO_RETENTION_DAYS` | `JDY2_PROMO_RETENTION_DAYS` | 90 | 成片保留天数 |
| `PROMO_DOWNLOAD_TTL` | 可不配 | 600 | 签名下载链接秒数 |
| `PROMO_RENDER_QUALITY`、`PROMO_EDITOR_TTL`、`PROMO_POLL_AFTER`、`PROMO_STUCK_HOURS`、`PROMO_WEBHOOK_TOLERANCE`、`PROMO_ZHENYIN_*TIMEOUT`、`PROMO_MAX_OUTPUT_MB`、`PROMO_DOWNLOAD_BASE` | 可不配 | 见 `config/promo.php` | |

复用：`REFERRAL_PUBLIC_BASE`（样例预览里的 promo_url 用，PR 已有）。

**迁移**：`php artisan migrate --force`（`2026_12_12_100001_create_promo_tables`，只新建表）。
**定时**：不加 cron 条目——已有 `/etc/cron.d/jdy2-partner` 每分钟 `schedule:run`，模块自己注册 `promo:run poll|cleanup|batch`。

**nginx（04-fpm-nginx.sh，放在通用 `/api` 正则 location 之前；与 PR 的 `partner-public/referral/` 并列）**：

```nginx
    # 推广视频（PV 包）：帧印回调（验签）与成片签名下载，免登录、不经网关
    location ^~ /api/v1/partner-public/promo/ {
        limit_req zone=jdy2_api burst=30 nodelay;
        proxy_pass http://127.0.0.1:${JDY2_PARTNER_PORT:-9229};
        proxy_set_header Host $H;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_read_timeout 300s;
        proxy_buffering off;          # 本地存储时大文件直接流给浏览器
    }
```

**上传大小**：平台上传底片走 `/api/v1/partner/admin/promo/templates`（经网关）。要支持 500MB 底片，需要 jdy2 nginx 该路径 `client_max_body_size 520m`、网关与 partner-service 的 php-fpm `upload_max_filesize=520M`、`post_max_size=520M`、`max_execution_time`/`request_terminate_timeout` ≥ 600。不想放开就让运营用「https 地址」方式（帧印自己拉），上传失败时页面会提示超限。

**`server/30-partner-promo.sh` 建议内容**（总控写）：
1. `load_conf`；`ensure_conf_default JDY2_PARTNER_PROMO_VIDEO_ENABLED false`、`JDY2_PROMO_DAILY_RENDER_LIMIT 10`、`JDY2_PROMO_STORAGE local`、`JDY2_PROMO_RETENTION_DAYS 90`；`JDY2_PROMO_CALLBACK_BASE` / `JDY2_PROMO_EDITOR_RETURN_URL` 缺省由 jdy2 对外域名拼。
2. 读帧印密钥：若 jdy2.conf 没有 `JDY2_PROMO_ZHENYIN_API_KEY`，且给了 `--zy-secrets <文件>`（人工从帧印服务器 `scp root@<帧印>:/opt/zhenyin/secrets/platform-tenant.json` 到本机 600 文件），用 `jq -r` 读 `api_key` / `webhook_secret` 写进 jdy2.conf（不打印；只打印前缀），然后删除临时文件。
3. `set_env $PT_ROOT/.env` 写上表各键（密钥只经 set_env）；开关同步写。
4. `artisan $PT_ROOT migrate --force`；`artisan $PT_ROOT config:cache`；`mkdir -p storage/app/promo` + `fix_runtime_perms`。
5. nginx：04 加上面的 location（及上传大小），`nginx -t && reload`。
6. 自检：`curl -s -o /dev/null -w %{http_code} -X POST https://<域名>/api/v1/partner-public/promo/zhenyin/webhook` 期望 401（开关开）/ 503（开关关）；`artisan promo:run poll` 不报错；帧印 `curl https://<帧印域名>/healthz`。
7. 之后人跑 `apply-overlay.sh backend`（网关菜单）、`05-frontend.sh`（前端）。支持 `--dry-run`。

**帧印部署步骤**（新服务器或现有帧印机；本轮没动 64.83.42.197）：
1. 本机同步 `jianji/` 到 `/opt/zhenyin/src`（`deploy/sync.ps1` 或 rsync，排除 `node_modules`、`._*`）。
2. 域名 A 记录指向帧印服务器。
3. `bash deploy/prod-deploy.sh --domain <帧印域名> --return-origins https://<jdy2 域名> --dry-run` 看计划，再去掉 `--dry-run` 执行（已有 `.env` 只追加；要把旧 `PUBLIC_BASE_URL` 改成 https 加 `--update-env`，会先备份）。
4. `bash deploy/init-platform-tenant.sh --name 简搭云` → `/opt/zhenyin/secrets/platform-tenant.json`（600）。
5. 按上面第 2 步把 Key / 回调密钥搬进 jdy2.conf，跑 `30-partner-promo.sh`。

## 4. 接口速查

伙伴端（partner.web，`/api/v1/partner/promo`）：`GET overview`、`GET templates`、`POST templates/{id}/generate`、`GET renders`、`GET renders/{id}`、`POST renders/{id}/download-link`、`GET|PUT settings`（PUT 需伙伴管理员）、`GET funnel?from&to&s`。
平台端（partner.admin，`/api/v1/partner/admin/promo`）：`GET|POST templates`、`GET|PUT templates/{id}`、`POST templates/{id}/editor-link|sync|preview|preview/refresh|file-link|cover|list|unlist`。
公开（`/api/v1/partner-public/promo`）：`POST zhenyin/webhook`、`GET files/{render|preview|cover}/{id}?o&exp&sig`。
错误码：`FEATURE_DISABLED`、`PROMO_NOT_ELIGIBLE`、`PROMO_VARS_MISSING`、`PROMO_DAILY_LIMIT`、`PROMO_BUSY`、`PROMO_MAP_INCOMPLETE`、`ZHENYIN_NOT_CONFIGURED`、`UPSTREAM_UNAVAILABLE`、`ZHENYIN_REJECTED`、`BAD_SIGNATURE`、`LINK_INVALID`。

## 5. 风险、与契约不一致、需要别的包配合

- **网关测试要跟着改（不在 PV 白名单）**：`overlay/newcube/backend/tests/Feature/Jdy2PartnerGatewayTest.php` ① `test_menu_accepts_partner_service_shape_and_swallows_hidden_keys`（约 386 行）伪造的 `partner_center.items` 要加 `'partner-center_promo'`（否则第 396 行 assertSame PC_ITEMS 失败）；② `test_whitelist_covers_every_contract_route_key`（约 404–412 行）`$all` 加 `'partner-center_promo'`、`'platform-manage_partner-promo-templates'`。请总控 / 网关负责方加。
- **与契约「各加 1 项」的偏差**：MenuContext 与 InjectPartnerMenus 各加了 2 个 key（伙伴中心「推广」+ 平台「推广模板」）。平台页是任务明确要求的，只加 1 项无法下发它；按最小改动处理。
- **没在真实帧印上测过**：真实渲染出片、帧印 worker 真回调（HTTPS 投递、重试节奏）、编辑器里发布后「返回」的完整跳转、`sample_asset_id` 在编辑器里的样片显示、Caddy 证书申请与 ufw 收口（只做了 dry-run 和 `bash -n`）、`init-platform-tenant.sh` 真执行（需要 docker）。jianji 自身的 vitest / tsc / build 在 64.83.33.218 跑过（不需要 docker）。
- **没在真实 OSS 上测过**：`OssPromoStorage`（V1 签名只做了算法单测）；默认用 local。
- **大文件**：底片经网关上传受 nginx / php 上传上限约束（见 §3）；成片拉回是流式落盘，但 `local` 下载经 php 输出，量大时建议改 OSS 或 nginx `X-Accel-Redirect`（未做）。
- **PR 依赖**：PR 已交付 `ReferralLinks` / `ReferralStats` 与 `referral-code-card.vue`，PV 直接用，没有占位组件。PR 开关 `PARTNER_REFERRAL_ENABLED=false` 或 `REFERRAL_PUBLIC_BASE` 空时 `url()` 为 null → 含 `promo_url` 的模板生成会报「邀请码还没开通，暂时不能生成带二维码的视频」（`PROMO_VARS_MISSING`），这是预期：PV 开关要在 PR 开关之后开。
- **前端**：在 64.83.33.218 用线上 vueweb + 本地 overlay 对比：不含 PV 文件 vue-tsc 168（src 167），含 PV 文件仍是 168（src 167），PV 文件 0 个错误；vite build 两次都成功，elegant 已生成两个新路由。
