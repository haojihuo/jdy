# 帧印 · 视频叠加模板引擎

可视化编辑一次，API 换字换图批量出片。平台方在编辑器里设计模板（文字 / 图片图层、出现时间、进入与退出动画、变量），入驻机构的系统通过 API 传入 `template_id` 和变量值，异步拿到成片。

- 线上（测试环境）：<http://64.83.42.197:5174>（开发者控制台）
- 方案与原型：`docs/proposal.html`

## 架构

```
浏览器编辑器 (React + Canvas2D) ─┐
                                 ├─ 共享场景引擎 packages/engine（同一份代码、同一份字体）
渲染 Worker (Skia + FFmpeg) ─────┘
API 服务 (Fastify) ── PostgreSQL（数据 + 任务队列）── 本地磁盘存储（签名下载链接）
```

| 目录 | 内容 |
|---|---|
| `packages/engine` | 模板结构校验、变量解析与清洗、时间与动画、文字排版、逐帧绘制。浏览器和服务端共用 |
| `apps/server` | API、编辑器会话、渲染 Worker、SSRF 防护、文件校验、Webhook、管理命令 |
| `apps/web` | 编辑器（`/editor/:id`）与开发者控制台（`/`） |
| `tests` | 接口 / 功能 / 并发 / 故障恢复 / 安全 / UI / 一致性测试 |
| `deploy` | 服务器初始化、同步、部署、演示数据脚本 |

### 关键设计

- **预览与成片一致**：编辑器和 Worker 调用同一个 `drawFrame()`，加载同一份 Noto Sans / Serif SC 字体文件。基线、对齐、像素取整都由引擎统一计算，不依赖各渲染器的默认行为。
- **版本不可变**：草稿只在编辑器里用；每次发布生成不可修改的版本快照，出片只读快照。调用方可锁定 `version`。
- **队列在 PostgreSQL**：不额外部署 Redis。领取任务用条件更新保证同一任务只被一个 Worker 拿到；租户间按“最近被服务时间”轮转，避免大租户饿死小租户。
- **逐帧复用**：没有动画的帧直接复用上一帧像素，只有动画段才重画。

## 部署

服务器：Ubuntu 24.04，4 核 4G，Docker Compose 运行 `db`、`app`（API，端口 5174）、`worker`（渲染）。

```bash
# 首次：系统初始化（时区、4G 交换分区、Docker、防火墙只开 22/5174、自动安全更新）
bash deploy/02-server-init.sh
# 部署 / 更新（下载字体、首次生成 .env 秘钥、构建镜像、启动、健康检查）
bash deploy/server-deploy.sh
```

本机（Windows）开发时：`deploy/sync.ps1` 把源码同步到服务器 `/opt/zhenyin/src`，再在服务器上执行部署脚本。

秘钥保存在服务器 `/opt/zhenyin/.env`（数据库密码、文件签名密钥），不进代码库。

### 正式域名 + HTTPS（`deploy/prod-deploy.sh`，反代选 Caddy）

选 Caddy 而不是 nginx：自动申请 / 续期 Let's Encrypt 证书，不用另装 certbot 和定时任务；配置几行，单站点够用。

```bash
# 先把域名 A 记录指到服务器；先看会做什么（不改任何东西）
bash deploy/prod-deploy.sh --domain video.example.com --return-origins https://www.jdy2.example --dry-run
# 正式执行
bash deploy/prod-deploy.sh --domain video.example.com --return-origins https://www.jdy2.example --acme-email ops@example.com
```

- 已有 `.env` 不覆盖：只追加缺的键（`PUBLIC_BASE_URL`、`ZY_BIND=127.0.0.1`、`COOKIE_SECURE=true`、`TRUST_PROXY`、`FETCH_ALLOW_HTTP=false`、`EDITOR_RETURN_ORIGINS`）；现值不同只提示，加 `--update-env` 才改（先备份）。数据库密码、文件签名密钥从不改动。
- 容器只监听 127.0.0.1:5174，由 Caddy 对外 443；HTTPS 健康检查通过后才删防火墙 5174 规则（`--keep-5174` 保留）。
- 其他参数：`--skip-build`（只改反代）、`--init-tenant 名称`（顺带建平台租户），环境变量 `ZY_HOME`（默认 `/opt/zhenyin`）、`CADDYFILE`。

建接入平台的租户和 Key（完整 Key 只写进 600 权限的文件，终端只打印前缀；文件已存在则不重复建）：

```bash
bash deploy/init-platform-tenant.sh --name 简搭云 [--dry-run]
# → /opt/zhenyin/secrets/platform-tenant.json：tenant_id、api_key、api_key_prefix、webhook_secret
```

### 挂在别的站点的子路径下（jdy2 开发服务器：`https://<jdy2 域名>/zhenyin/`）

不用 Docker、和 jdy2 同机时用 jdy2 仓库的 `server/35-jianji.sh`（systemd 跑 api + worker、本机 PostgreSQL、nginx 剥前缀反代）。要点：

- `PUBLIC_BASE_URL` 带路径（如 `https://cloud.example.com/zhenyin`）：服务端发的编辑链接、302 跳转、编辑器 Cookie 路径、签名下载链接都带上这个前缀；反代把前缀剥掉再转过来，服务端路由不变。
- 前端构建时给同一个前缀：`ZY_WEB_BASE=/zhenyin/ npm run build`（页面资源、接口、字体、内置音频都按它拼）。
- `API_BASE_URL`（可选，如 `http://127.0.0.1:9240`）：同机调用方直连本机端口（没有 `X-Forwarded-Host`）时，`/v1` 回包里的签名链接用它；回调（webhook）里的链接也用它。经反代来的请求和编辑器始终用 `PUBLIC_BASE_URL`。签名只覆盖文件 key 和过期时间，两种写法都能下载。
- `GET /health` 与 `/healthz` 相同（给 jdy2 的健康检查用）。

### 编辑器发布后返回调用方（`return_url`）

`POST /v1/templates` 和 `POST /v1/templates/:id/editor-sessions` 可带 `return_url`。它的 origin 必须在 `.env` 的 `EDITOR_RETURN_ORIGINS`（逗号分隔，如 `https://www.jdy2.example`）里，否则返回 422 `return_url_not_allowed`；没配白名单时一律不接受。编辑器顶栏出现「返回」按钮，发布成功后提示返回，跳转时追加 `zy_template=<模板ID>&zy_version=<版本号>`。编辑器仍是 `frame-ancestors 'none'`，调用方用新标签页打开。

### 运维命令（在服务器 `/opt/zhenyin/src` 下执行）

```bash
docker compose exec app node dist/main.cjs cli create-tenant --name 平台名 --concurrency 2 --rate 300 --queue 1000
docker compose exec app node dist/main.cjs cli init-platform --name 平台名   # 一次建好租户 + Key + 回调密钥，输出 JSON（含完整 Key，用 init-platform-tenant.sh 落文件）
docker compose exec app node dist/main.cjs cli list-tenants
docker compose exec app node dist/main.cjs cli create-key --tenant tnt_xxx
docker compose exec app node dist/main.cjs cli revoke-key --prefix zy_live_xxxx
docker compose exec app node dist/main.cjs cli set-limits --tenant tnt_xxx --concurrency 3 --rate 600
docker compose logs -f worker            # 渲染日志
docker compose exec db pg_dump -U zhenyin zhenyin > backup.sql   # 备份
```

管理操作只有命令行，没有对外的管理接口。

## API 摘要

鉴权：`Authorization: Bearer zy_live_...`。错误统一为 `{"error":{"code","message","details"}}`。

| 方法 | 路径 | 说明 |
|---|---|---|
| POST | `/v1/templates` | 新建模板，返回 `editor_url`（默认 2 小时有效，`editor_expires_in` 最长 7 天） |
| GET | `/v1/templates` / `/v1/templates/:id` | 列表 / 详情（含最新版本的变量说明） |
| GET | `/v1/templates/:id/versions[/:v]` | 版本列表 / 版本快照 |
| POST | `/v1/templates/:id/editor-sessions` | 重新签发编辑链接，`mode: edit | view` |
| POST | `/v1/templates/:id/duplicate` | 复制模板 |
| DELETE | `/v1/templates/:id` | 软删除，同时吊销编辑链接 |
| POST | `/v1/assets` | 上传素材（multipart，字段 `file`）：MP4/MOV/WebM 视频，PNG/JPG/WebP 图片，MP3/WAV/M4A/AAC/OGG/FLAC 音频 |
| GET | `/v1/assets?kind=image\|video\|audio` | 素材列表 |
| POST | `/v1/renders` | 出片。头 `Idempotency-Key` 防重复 |
| POST | `/v1/renders/batch` | 批量出片，最多 100 条，逐条返回结果（207） |
| GET | `/v1/renders` / `/v1/renders/:id` | 任务列表 / 状态、进度、成片签名链接 |
| POST | `/v1/renders/:id/cancel` | 取消 |

出片请求：

```json
{
  "template_id": "tpl_xxx",
  "version": 3,
  "source": { "video_url": "https://cdn.example.com/a.mp4" },
  "variables": { "title": "双十一 限时首发", "price": "199", "logo": "https://cdn.example.com/logo.png" },
  "output": {
    "quality": "high",
    "upload_url": "https://bucket.oss-cn-hangzhou.aliyuncs.com/out.mp4?签名参数",
    "upload_headers": { "x-oss-meta-org": "42" }
  },
  "callback_url": "https://your.app/hooks/render",
  "metadata": { "org_id": "42" }
}
```

- `source` 二选一：`video_url` 或 `asset_id`。
- 图片变量值：`https://...` 或 `asset:ast_xxx`；音频变量值：`https://...`、`asset:ast_xxx` 或 `lib:bgm_warm` 等内置音频。
- 成片两种交付方式可同时使用：我方存储的签名链接（`output.url`，默认 7 天有效，过期可重新查询获取新链接；文件默认保留 7 天）；以及推送到调用方存储（`upload_url` 为预签名 PUT 地址，结果见 `delivery`）。
- 回调：`POST callback_url`，头 `X-Zhenyin-Signature: t=<时间戳>,v1=<hex>`，其中 `hex = HMAC-SHA256(webhook_secret, "<时间戳>.<原始请求体>")`。失败按 10s、30s、2m、10m、30m、1h、3h、6h 重试，`X-Zhenyin-Delivery` 用于去重。

## 图层与声音（v2）

| 类型 | 说明 | 可用变量的字段 |
|---|---|---|
| 文字 `text` | 自动缩字 / 折行 / 截断，描边、阴影、底色块 | `text` |
| 图片 `image` | PNG / JPG / WebP，圆角 | `src`（图片变量） |
| 形状 `shape` | 矩形 / 圆角矩形 / 椭圆，纯色或线性渐变，描边。常用作字幕条底板 | — |
| 贴纸 `sticker` | 12 种内置矢量贴纸（星星、爆炸签、爱心、箭头、对勾、闪电、皇冠、对话框、定位、播放、飘带、闪光），可改颜色、带一行短文字 | `label` |
| 二维码 `qrcode` | 内容一般绑定链接变量；容错等级 L/M/Q/H；提交时校验容量，超出返回 422 | `content` |
| 打码 `mosaic` | 马赛克 / 高斯模糊，作用在底片上（叠加层之下），固定区域，不跟踪 | — |

- 动画：进入 `fade / slide_* / zoom / pop / typewriter / count_up`，退出 `fade / slide_* / zoom / pop`，循环 `pulse / blink / shake / float / spin / breathe`（显示期间持续）。`count_up` 让文字里的数字从 0 滚动到目标值，保留千分位和小数位。
- 声音：
  - `audio.tracks`（最多 8 条）：来源可以是内置音乐 `lib:bgm_*`、上传的音频 `asset:ast_xxx`，或音频变量 `{{music}}`（调用方传 URL / `asset:` / `lib:`）。每条都可设区间、锚点、起始偏移、音量（0~200%）、淡入淡出、循环，以及“原视频有人声时自动压低”。
  - 图层音效 `layer.sfx`：图层出现时播放，内置 `lib:sfx_ding / pop / whoosh / click / impact / coin / sparkle / riser`。
  - `audio.base_volume` 设原视频音量，`audio.normalize` 把响度统一到 -16 LUFS。
- 内置音效和音乐由服务端代码合成，没有版权风险，地址是 `/lib/<id>.wav`。
- 音频素材支持 MP3 / WAV / M4A / AAC / OGG / FLAC，单个最大 50MB、15 分钟。单次出片最多混入 24 段声音。
- 旧模板不用改：缺少的新字段按默认值补齐。

## GPU 出片

CPU 模式是默认配置。服务器有 NVIDIA 显卡并装好 `nvidia-container-toolkit` 后，执行：

```bash
docker compose -f docker-compose.yml -f docker-compose.gpu.yml up -d
```

- Worker 会改用 `h264_nvenc` 编码、CUDA 解码，并发数改为 3。
- 启动时会先试编码一次。显卡不可用就自动回退到 `libx264`，日志里会写明原因。
- 每个成片结果的 `output.encoder` 字段标明实际用了哪个编码器。
- 文字、贴纸等叠加层仍由 CPU 绘制。

## 安全措施

- SSRF：服务端代为访问的所有地址（底片、图片变量、回调、推送）只放行公网单播地址；连接时校验 DNS 解析结果，防重绑定；每一跳重定向重新校验。
- 媒体：按魔数识别真实格式，拒绝 HLS / concat 播放列表、SVG、GIF；图片只读文件头判断尺寸，防解压炸弹；FFmpeg 只允许读本地文件和管道，参数以数组传递，不经 shell。
- 编辑器：链接令牌短期有效、只存哈希；打开后换成仅对该模板路径有效的 HttpOnly + SameSite=Strict Cookie，地址栏不留令牌；写操作要求自定义请求头防 CSRF；支持只读链接。
- 多租户：所有查询带租户条件，ID 不可猜；API Key 只存哈希，可吊销（30 秒内生效）。
- 容器：只读根文件系统、去掉全部 capabilities、禁止提权、限制内存和进程数；数据库端口不对外。
- 响应头：严格 CSP、`X-Frame-Options: DENY`、`nosniff`、`Referrer-Policy: no-referrer`。

## 已知限制（v1）

- 测试环境走 HTTP，Cookie 未加 `Secure`。正式上线请配域名和 HTTPS（可在前面加 Caddy / Nginx）。
- 当前允许 http 底片地址（`FETCH_ALLOW_HTTP=true`）以兼容内网 OSS；只接受 https 时改为 `false`。
- Emoji 和思源字体之外的生僻字在服务端没有回退字体，成片中会缺字；编辑器里可能显示系统字体。
- HDR 视频按 SDR 输出，不做色调映射（结果里会有提示）。
- 编辑器浏览器无法解码示例视频时（如 HEVC），预览不显示画面，但不影响出片。
- Worker 被强杀后，任务约 45~75 秒后自动重新排队（心跳超时 45 秒 + 巡检间隔 15 秒）。
- 打码区域是固定的，不会跟踪移动的人脸或车牌。
- 编辑器里试听不包含“自动压低”效果，也不播放外部 URL 音频（受页面安全策略限制）。要听最终效果请用「试渲染」。
- 还不支持多段视频拼接和片段之间的转场。
