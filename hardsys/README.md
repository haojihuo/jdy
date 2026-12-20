# hardsys —— 「写死系统」项目（5174 测试实例上的第二套 AI 能力）

方案：`docs/写死系统项目方案（AI产品经理+沙箱交付）.md`；里程碑：`docs/写死系统项目里程碑计划.md`；实施记录：`docs/写死系统项目实施记录.md`。
本目录不在上游 git 树里，整目录用 `push-dir.ps1` 推到服务器 `/opt/jdy2/hardsys/`。

## 目录约定

| 本地 | 服务器 | 作用 |
|---|---|---|
| `console/` | `/opt/jdy2/hardsys/console` | 控制面（Laravel 11）：AI 产品经理、联网研究、原型、流水线、沙箱台账、部署、网关鉴权（`/gw/*`）、内部 SDK（`/internal/*`）、评测。端口 `127.0.0.1:9301`，池 `jdy2-hardsys`（用户 `jdy2-hs`），库 `jdy2_hardsys`。 |
| `base-kit/` | （装配时合入工作区） | 生成系统默认框架：后端 `hs.identity` / `hs.can` / 数据范围 / 平台 SDK / 幂等 / 单据号 / 审计 / healthz；前端 Vue3 + Element Plus 壳 + iframe bridge；`runtime/` 运行时镜像；`ai-locked.json` 是 AI 不许改的文件清单。 |
| `samples/safety/` | `/opt/jdy2/hardsys/workspaces/safety` | 第 1 批手写样板「安全管理系统」（隐患上报 → 整改 → 复查闭环），也是 AI 流水线产物的标准答案。 |
| `tools/assemble.ps1` | — | 把 base-kit + 一个样板装配成可部署工作区（`build/{slug}`），跑测试、构建前端、校验 ai-locked；`-Push` 推到服务器并修权限。 |
| `evals/` | `/opt/jdy2/hardsys/evals` | 模型评测用例（`<suite>/cases.json`），`php artisan hs:eval <suite>` 跑，结果进 `hs_model_evals`。 |
| — | `/opt/jdy2/hardsys/workspaces/{slug}` | 每个生成系统的工作区（`jdy2-hs:nginx`，目录 `a+rX`，`*.env` 600），沙箱只读挂载。 |
| — | `/opt/jdy2/hardsys/.env.secrets` | 模型 / 搜索密钥，`640 root:nginx`，手工放置；部署脚本只并入 `console/.env`，从不打印。 |

## 运行时拓扑（第 1 批落地）

```
浏览器 ─ 5174 nginx ─┬─ /api/v1/hardsys/*  → 网关(8081) HardsysBridge → 127.0.0.1:9301 控制面
                     ├─ /hs/{slug}/_hs/enter|logout → 9301（一次性码 → HttpOnly cookie）
                     └─ /hs/{slug}/*  auth_request(/_hs/auth → 9301 /gw/auth)
                                      → unix:/run/jdy2-hs/web/{slug}/app.sock → 沙箱内 socat → php -S
沙箱（rootless podman，--network none --read-only --cap-drop ALL --userns keep-id:10001）
   ├─ /run/hs/gw/gateway.sock  → nginx unix 站点（只放行 /internal/）→ 9301 内部 SDK（服务账号 + scope + 审计）
   └─ /run/hs/db/mysql.sock    → systemd jdy2-hs-dbrelay（socket-proxyd）→ 127.0.0.1:3306（库 jdy2_hs_{slug}）
```

宿主没有任何新增的 TCP 监听；93xx 段只有 `127.0.0.1:9301`。

## AI 产品经理（第 2 批落地）

```
工作台 views/hardsys-studio（blank 布局，?systemId=N，轮询 /pm/events）
   │ POST /pm/start · /pm/answer · /pm/message（含「你看着办」）· /pm/defaults · /pm/stop · /pm/resume · /pm/plan
   ▼
PmOrchestrator.run()（RunPmJob，队列 hardsys，timeout 3600；每步开跑写 stats.step_started_at 作保险丝计时起点）
   researching  TermExtractor → ResearchEngine.createCards/runAll → ensureMinCompetitors(≥3 家)
   reporting    ReportWriter.write：3 段各一次 json 调用（标准解读 / 竞品矩阵 / 行业要点+采纳清单）→ 程序核引用 → 另一家模型抽核
                报告记 data.card_ids；有新结论的卡没被覆盖（isStale）→ 重写新版本；模型没给结构化字段 → fillFromCards 兜底
   thinking     PmAgent.step：pm_brain 带 tools 的 agent 循环（search/fetch/read_pdf/lookup_standard/compare_products/
                read_platform_org/read_platform_forms/update_requirements/ask_user/finish）→ QuestionGate（同 key 只问一次、必须有 why、第二意见）
   asking   ⇄   用户回答 / 补充 / 「你看着办」(defaults：pending 取推荐项、其余缺口取默认 → 写进计划书第 9 节)
   planning     完整度 ≥ 95 → PlanWriter（主笔一出稿先落库 draft → 评审 → 修订 → 仲裁 → reviewed）→ plan_ready
                → PUT /plans/{id}（手改 Markdown → 模型只回改动节合并进 JSON + 冲突；程序核坏编号；同步请求 ~60 s，桥接 570 s）→ approve（有冲突须 force）
```

- 保险丝 `Budget`：≤ 2000 次检索 / 每步 ≤ 60 分钟 / ≤ 4M tokens / ≤ 400 循环；超限只收口不报错。
- 模型路由 `config/models.php`：pm_brain glm-5.3 → kimi-k3(reviewer) → qwen3.8-max；research_read kimi-k3；research_conclude glm-5.3；**plan 主笔 glm-5.3、评审 kimi-k3、仲裁 qwen3.8-max**（`hs:eval plan` 基线 kimi 0.967 > glm 0.922，但真实篇幅 kimi 写 >10 分钟撞 `LLM_TIMEOUT`，所以维持 glm 主笔、让 kimi 评审盯「清单外模块」）。
- 搜索词先过 `QueryScrubber`（企业名 / 成员 / 部门名）再出网，`hs_search_log.scrubbed` 记是否剔除过。
- 工具 schema 里 `properties` 为空必须是 `{}`（`PmTools` 与 `PayloadShaper` 都兜了）：智谱按 JSON Schema 严格校验，`[]` 直接 1210。

## 设计级原型（第 3 批落地）

```
工作台 preview-tab「生成原型图」→ POST /pm/prototype（计划书须 approved；忙则 409 或 queued）
   ▼
ProtoOrchestrator.generate()（BuildPrototypeJob，队列 hardsys）
   spec      ProtoGenerator.spec：计划书 JSON → 原型规格（roles / entities+fields / pages+actions+perms）→ ProtoSpec::normalize 修键名 / 补缺省
   scaffold  src/proto/{manifest,data,router}.ts + hardsys.json（程序生成，不经模型）
   pages     每页一次 `prototype` 模型调用（并行 HS_PROTO_CONCURRENCY=2），只许写 src/pages/** 与 src/proto/**（ProtoFiles 白名单）
   lint      ProtoLint：no-axios/fetch/XMLHttpRequest、no-hex/rgb（style 上下文）、no-console/todo、no-iframe/link/object、必须 <script setup lang="ts"> + <HsPage>
   build     ProtoBuilder：拷 base-kit/web（node_modules 符号链接）到 workspaces/{slug}/proto/v{n}/web → 宿主机 pnpm vue-tsc + vite build
             → 报错回喂模型修（≤ HS_PROTO_MAX_BUILD_FIXES=2）→ publish：proto/current → v{n}/dist（原子 rename）
   shoot     Screenshotter：一次性容器 hs-shot-{slug}（Playwright 镜像，--network none，只读挂 dist + tools/shoot，/shots 可写），每页 × 每角色 1440×900
   judge     ProtoJudge：`prototype_judge` 多模态（doubao → qwen）对照 proto/baseline/{list,form,board}.png 打 similarity / usability + issues
             平均 < HS_PROTO_MIN_SCORE=0.75 → 模型带截图 + issues 改页 → 重 build / shoot / judge（≤ HS_PROTO_MAX_ROUNDS=3）→ ready
   ▼
假外壳 views/hardsys/preview（base 布局真侧栏 / 顶栏，其它菜单灰显，横幅 + 角色切换 + 页面跳转）
   iframe → /hs/{slug}/_proto/（nginx alias 静态站；auth_request 看到 /_proto/ 只验会话 cookie、不要求已部署）
   postMessage hs:role / hs:navigate → base-kit `hs/proto.ts` 原型模式切假身份 / 跳路由
对话（prototyping 阶段）→ POST /prototypes/{id}/revise → 新原型版本 + 计划书新版本（第 5 节页面 / 字段改写，status approved，review.source=prototype）
批准 → POST /prototypes/{id}/approve → 系统 status developing，审计 admin.proto.approve
```

- 入场：`POST /prototypes/{id}/session` 发一次性码 → `enter_url`（`/hs/{slug}/_hs/enter?code=…&next=/hs/{slug}/_proto/`），与第 1 批同一张 cookie。
- 截图镜像默认 `mcr.microsoft.com/playwright:v1.49.0-noble`；直连 MCR 只有 ~120 KB/s，`10-hardsys.sh` §4f 默认经 `HS_SHOT_IMAGE_MIRROR`（DaoCloud `mcr.m.daocloud.io/playwright:v1.49.0-noble`）拉取后 `podman tag` 成官方名；镜像已存在就跳过。
- 原型只有前端静态文件，不进业务沙箱；`workspaces/{slug}/proto/` 由 `jdy2-hs` 写、nginx 读（`a+rX`）。
- 评测 `hs:eval prototype`（列表 / 看板 / 表单三页）：`json_keys files` + `proto_lint`（白名单 + lint 全过 = 1）+ 组件 / 覆盖 / 禁用词，`system_ref` 直接复用 `ProtoGenerator::pageSystem()` 的真实 system prompt。

## 部署

```powershell
cd D:\cursor\津点云AI\jdy2
.\push-dir.ps1 -Local hardsys -Remote /opt/jdy2/hardsys -Exclude vendor,node_modules,.env,storage,bootstrap/cache,.git,.phpunit.cache,.phpunit.result.cache,build
.\push.ps1 -Local server\10-hardsys.sh -Remote /opt/jdy2/bin/10-hardsys.sh -Run
```

`10-hardsys.sh` 幂等：建库 + `jdy2_hsadmin`（只对 `jdy2\_hs\_%` 有权）+ 桥接口令、`.env`（并入 `.env.secrets`）、composer、migrate、php-fpm 池、nginx 9301 站点 + unix 内部站点 + `jdy2-hs-front.inc`（`-t` 后 `reload`）、tmpfiles、dbrelay、构建镜像 `localhost/jdy2-hs-runtime:php8.3`（已有则跳过，`HS_BUILD_IMAGE=1` 强制重建）、**队列 worker**（第 2 批：`/opt/jdy2/bin/hs-worker.sh` 由 `/etc/cron.d/jdy2-hs-worker` 每分钟以 `jdy2-hs` 拉起，`flock /opt/jdy2/run/hs-worker.lock` 单实例，`queue:work database --queue=hardsys --timeout=7200 --max-time=3500`（第 3 批原型任务可到 1 小时以上，`.env` `DB_QUEUE_RETRY_AFTER=7300`），日志 `/opt/jdy2/logs/hs-worker.log`；脚本每次跑都 `queue:restart` 让旧 worker 吃完当前任务后换新代码）、**原型环境**（第 3 批 §4f：拉 / 打标 Playwright 截图镜像、`base-kit/web` 与 `tools/shoot` 以 jdy2-hs `pnpm install --frozen-lockfile`、`workspaces/*/proto` 目录权限；`HS_PULL_SHOT_IMAGE=1` 强制重拉）、健康检查。`HS_SMOKE=1` 顺带跑 `hs:sandbox-smoke`。
5174 网关 / 前端侧的接入由 `apply-overlay.sh` 完成（写 `ATOMIC_HARDSYS_URL / HS_BRIDGE_TOKEN / HS_MENU_INJECT`，叠 overlay，校验 hardsys 路由与 18 个锚点）。服务器上的 `apply-overlay.sh` 没有执行位，要 `bash /opt/jdy2/bin/apply-overlay.sh frontend` 这样调。

### 装配并部署一个系统（以样板为例）

```powershell
cd D:\cursor\津点云AI\jdy2\hardsys
.\tools\assemble.ps1 -Source samples\safety -Push          # 测试 → 前端构建 → ai-locked 校验 → 推到 workspaces/safety 并 chown/chmod
```

然后在 5174「基础设置 → 写死系统设置」新建系统（选工作区 safety）→ 部署；或服务器上：

```bash
cd /opt/jdy2/hardsys/console
hs hs:deploy safety --company=2 --name="安全管理系统" --visible-all     # 首次：建系统 + 建库建用户 + 起沙箱
hs hs:deploy safety --undeploy
```

## 本地开发

```powershell
cd console
D:\phpEnv\phpEnv\tools\Composer\composer.bat install
D:\phpEnv\phpEnv\php\php-8.2\php.exe vendor\bin\phpunit     # sqlite 内存库 + Http::fake，不碰外网（96 测试 / 1042 断言）
D:\phpEnv\phpEnv\php\php-8.2\php.exe vendor\bin\pint
cd ..\base-kit;        D:\phpEnv\phpEnv\php\php-8.2\php.exe vendor\bin\phpunit   # 14 测试
cd ..;  .\tools\assemble.ps1 -Source samples\safety -SkipWeb                     # 装配到 build\safety 并跑样板 18 测试
```

## 服务器上的命令（以 jdy2-hs 身份）

```bash
cd /opt/jdy2/hardsys/console     # 必须先 cd：runuser 继承 /root 做 cwd 会让 proc_open 直接 Permission denied
hs() { runuser -u jdy2-hs -- env HOME=/home/jdy2-hs XDG_RUNTIME_DIR=/run/user/$(id -u jdy2-hs) DBUS_SESSION_BUS_ADDRESS=unix:path=/run/user/$(id -u jdy2-hs)/bus php artisan "$@"; }
hs hs:models-smoke                              # 每个阶段的 primary 各打一枪
hs hs:search-smoke "GB/T 33000-2016" --fetch
hs hs:sandbox-smoke                             # 没有 DBUS_SESSION_BUS_ADDRESS → podman 退回 cgroupfs → 限制全失效；Runner 会拒绝创建
hs hs:eval smoke
hs hs:eval requirements; hs hs:eval research; hs hs:eval plan; hs hs:eval prototype   # 第 2/3 批评测集，分数进 hs_model_evals，工作台「设置 → 模型」能看
tail -f /opt/jdy2/logs/hs-worker.log                            # AI 产品经理（RunPmJob）/ 原型生成（BuildPrototypeJob）在这里跑
ls -la /opt/jdy2/hardsys/workspaces/{slug}/proto/              # 原型版本 v{n}/{web,dist,shots}，current → 当前发布版本
hs_podman images | grep playwright                            # 截图镜像（mcr.microsoft.com/playwright:v1.49.0-noble）
mysql ... jdy2_hardsys -e "SELECT id,status,phase,stats FROM hs_pm_sessions ORDER BY id DESC LIMIT 5"
hs_podman() { (cd / && runuser -u jdy2-hs -- env HOME=/home/jdy2-hs XDG_RUNTIME_DIR=/run/user/$(id -u jdy2-hs) DBUS_SESSION_BUS_ADDRESS=unix:path=/run/user/$(id -u jdy2-hs)/bus podman "$@"); }
hs_podman ps; hs_podman logs hs-sys-safety      # 容器名 hs-sys-{slug}
curl -s --unix-socket /run/jdy2-hs/web/safety/app.sock http://hs/hs/safety/healthz
systemctl status jdy2-hs-dbrelay.socket
mysql ... jdy2_hardsys -e "SELECT actor,action,result,resource FROM hs_audit ORDER BY id DESC LIMIT 20"
```

跑过 root 的 artisan 后记得 `chown -R jdy2-hs:nginx storage bootstrap/cache`。

## 红线（见 `.cursor/rules/gitee-repos.mdc`）

只新建 / 修改 `jdy2*` 资源；不碰 `/opt/jdy2/newcube`、`/opt/jdy2/vueweb` 上游文件（走 `jdy2/overlay`）；不动 forms / workflow / print / datafactory；
nginx / php-fpm 只 `-t` + `reload`；密钥不进仓库、文档、对话。
