# 02 overlay 补丁机制（我们对上游做的全部改动）

> 范围：`overlay/`（newcube/backend、newcube/services、vueweb/src）、`overlay/patch-upstream.mjs`、`server/apply-overlay.sh`、`server/update.sh` 里和 overlay 有关的部分。
> 核对依据：本地仓库（分支起点 `81c6d92` 之后的 `58beee6`）、本地干净上游 `upstream/{newcube,vueweb}`（newcube `bc5cfeb`、vueweb `8991530`，与服务器 HEAD 相同）、服务器 `64.83.33.218:/opt/jdy2` 只读核查（2026-12-06）。
> 文中路径默认相对仓库根 `/Users/apple/Desktop/claude-project/low-code/`；行号以当前本地文件为准。本文不写任何密钥值。

---

## 1. 概述

- **原则：不在上游仓库里提交任何东西。** 上游 newcube（PHP Laravel：网关 `backend/` + `services/*`）和 vueweb（Vue3）都从 gitee 拉 `master`。`update.sh` 每次更新都会 `git reset --hard origin/master`，所以我们的改动必须能**每次重新叠上**。
- overlay 有**两种叠法**：
  1. **整文件拷贝**（`rsync -a overlay/newcube/ → /opt/jdy2/newcube/`、`overlay/vueweb/ → /opt/jdy2/vueweb/`）：新增的 Provider / Controller / 中间件 / 迁移 / 前端页面 / API / store / 图标。共 231 个文件（newcube 40、vueweb 190、外加 `patch-upstream.mjs`）。
  2. **锚点插入**（`overlay/patch-upstream.mjs`）：对上游**已有文件**做小改动。找到一段唯一的「锚点」字符串，在它前或后插入一段文本，或者把一个片段整体替换。脚本里共 75 处 `patch`/`patchReplaceAll` 调用，实际执行 77 次（一个 for 循环跑 2 个文件）。改到的上游文件：**后端 8 个、前端 17 个**。
- **例外：有 2 个上游前端文件是被整文件覆盖的，不是新增文件**：`src/views/home/index.vue` 和 `src/views/home/modules/approval-apps.vue`。这就是 overlay 版首页工作台。脚本头注释写着「其余全是新增文件」，这句话**不准确**，见 §5。
- **大多数新功能接到上游的方式**：
  - 后端：在 `bootstrap/providers.php` 里加一行，注册一个 overlay 的 ServiceProvider。这个 Provider 在运行时注册路由，并往 `api` 中间件组里追加响应过滤中间件（比如往菜单里注入项、隐藏 AI 托管的系统），上游的 routes 和 config 文件一个都不改。
  - 前端：靠 elegant-router 的「按 views 目录自动生成路由」。overlay 把页面放进 `src/views/<模块>/`，再通过锚点把 `<模块>RoutePatches` 合并进 `moduleRoutePatches`。菜单不在前端写，由网关的 `Inject*Menu` 中间件改写 `GET /api/v1/users/menu` 的响应。

---

## 2. 机制原理

### 2.1 叠加流水线

```
本地 overlay/ ──push.ps1 / sync-src.sh overlay（rsync --delete）──► /opt/jdy2/overlay/
                                                                      │
update.sh：git reset --hard origin/master ──► apply-overlay.sh backend|frontend
                                                ├─ rsync -a overlay/newcube/ → newcube/   （不带 --delete）
                                                ├─ node patch-upstream.mjs --newcube …    （锚点插入）
                                                ├─ 写各服务 .env（地址、内部口令、开关）
                                                ├─ composer dump-autoload / optimize:clear / 定点 migrate
                                                └─ 用 route:list、curl、php -l、grep 做自检，不通过就 die
                                                  前端：rsync + patch，然后由 update.sh / 05-frontend.sh 跑 pnpm install（--no-frozen-lockfile）+ vite build
```

- `server/apply-overlay.sh:21-272`：`do_backend`。
  - `:24` rsync，`:27` 调 patcher。
  - `:30-68` 写网关 `.env`：`ATOMIC_AI_URL`、`AI_INTERNAL_TOKEN`、`ATOMIC_HARDSYS_URL`、`HS_*`、`ATOMIC_SURVEY_URL`、`ATOMIC_BRIDGE_URL`、`BRIDGE_*`、`MP_*`、`ATOMIC_DOCGEN_URL`、`DOCGEN_INTERNAL_TOKEN`。值都从 `/opt/jdy2/jdy2.conf` 读。
  - `:69-91` 自检网关路由（ai-generator ≥3、weboffice、hardsys、survey ≥2、plan-center/overview、mp/* =5、docgen），以及 AuthEngineController 里 `miniprogram` 是否 ≥3 处。
  - `:96-105` 统一写 `INTERNAL_SERVICE_TOKEN`。
  - `:107-125` 检查 company-service 的 plan-center usage 接口。
  - `:127-161` forms-service：docgen 的两处锚点、定点 migrate、403/422 探测。
  - `:163-196` company-service：DocgenCreateLock、锁表 migrate。
  - `:198-235` workflow-service：finished-instances，并 grep 上游的 `ApprovalRuntimeSchema::instancesTable` 和 `TenantConnectionManager::configureMysql` 是否还在。
  - `:237-246` users-service：AuthConstants 白名单。
  - `:248-271` 身份桥的路由。
- `server/apply-overlay.sh:274-281`：`do_frontend`，只做 rsync 和 patch，**不做任何前端自检**。
- `--check`：只跑 patcher 的检查模式，不 rsync、不写文件（`:18-19`、`:28`）。

### 2.2 patch-upstream.mjs 的锚点语法

文件：`overlay/patch-upstream.mjs`。头注释 `:2-77` 是「改了上游哪里」的官方清单，但不完整，见 §5。

**`patch({ file, marker, anchor, insert, before=false })`**（`:107-144`）

| 步骤 | 行为 |
|---|---|
| 文件不存在 | 记 failure（`:108-111`） |
| CRLF 兼容 | 文件里有 `\r\n` 时，把 anchor 和 insert 里的 `\n` 换成 `\r\n`（`:114-117`） |
| 幂等判断 | 文件里**任意位置**出现 `marker` 就当作已经打过，跳过（`:118-122`） |
| 找锚点 | 找不到时，如果命中 `JDY2_PATCH_TOLERATE`（按路径片段匹配，逗号分隔）就记 `tolerated` 放过，否则记 failure（`:123-133`） |
| 唯一性 | 锚点出现 2 次及以上就记 failure（`:134-137`） |
| 写入 | `before` 为 true 插在锚点前，否则插在锚点后；`--check` 模式下不写（`:98-101`、`:138-143`） |

**`patchReplaceAll({ file, marker, search, replacement, expect })`**（`:150-169`）：数 `search` 出现几次。0 次且有 marker → 已经打过。次数不等于 `expect` → failure。否则全部替换。

**结束**（`:938-945`）：打印「新打 N / 已打过 M / 放过 K」。有 failure 时 `exit 1`。两个目录参数都没给时 `exit 2`。

**写法约定**（读代码总结出来的）：
- **marker 要选插入文本里独有的一段**，比如 `// jdy2-overlay: xxx`、`jdy2: export patchInstance`。如果选的 marker 上游原本就有，补丁会被永久跳过。`:607` 的注释提醒过这一点：`patchInstance` 在上游的解构里本来就有，所以 marker 改用了带注释的那一行。
- **同一个锚点上做多次「插在后面」，最终顺序是反的**。比如服务器上 `providers.php` 里 Hardsys 排在 Ai 前面，`moduleRoutePatches` 里 aiTools 排第一。目前这些位置对顺序不敏感。
- **Vue 模板里只能插、不能改**：要改上游文案时，先在旧元素前插新元素，再插 `<!-- … -->` 把旧元素注释掉。例子是套餐配置页（`:472-522`）。

### 2.3 失败与回滚

- **patcher 自己不回滚。** `patch()` 是一处一处直接写盘的，失败只收集起来，最后统一 `exit 1`。所以出错时**前面已经打上的补丁不会撤销**，工作树处于「半打状态」。好在锚点插入是幂等的，修好之后重跑就行。
- **真正的回滚在 `server/update.sh`**：
  - `:73-78`：`apply_overlay` 用 `bash` 显式调用 apply-overlay（2026-10-20 曾因为丢了 +x 执行位踩过坑），日志写到 `$JDY2_LOG/overlay-{backend,frontend}.log`。
  - `:134`：后端 overlay 失败时调 `rollback`。`:160`：前端 overlay 失败时调 `rollback`。
  - `:100-116` `rollback()` 的动作：
    - 后端：`reset --hard OLD_BE` → 重新 composer → **重新叠 overlay** → 如果已经跑过迁移就从备份恢复 `jdy2_*` 库 → reload php-fpm。
    - 前端：**只有 `dist.prev` 存在时**才 reset 回 OLD_FE、重新叠 overlay、换回旧 dist。
- `update.sh:162-164`：overlay 往 `package.json` 加了 5 个依赖，所以 pnpm 必须用 `--no-frozen-lockfile`，服务器上的 `pnpm-lock.yaml` 因此会被改写，git diff 里能看到 +279 行。

### 2.4 后端「零侵入挂载」的套路（新加后端功能就照这个做）

`overlay/newcube/backend/app/Providers/AiBridgeServiceProvider.php`：

- `:27-48` `register()`：把 `.env` 里的配置补进 `config('atomic.*')`（**不改上游的 `config/atomic.php`**）。然后 `$this->app->register()` 带起 WebOffice / Survey / PlanCenter / Mp / Docgen 这 5 个 Provider，所以这 5 个**不需要在 providers.php 里加锚点**。
- `:50-60` `boot()`：注册路由，再 `Route::pushMiddlewareToGroup('api', …)` 挂上 `HideAiManagedSystemApps` 和 `InjectAiToolsMenu`。
- `:62-83`：路由复用上游业务路由那一组中间件，也就是 `api`、`users.service.token.auth`、`ensure.company.active`、`ensure.tenant.db.ready`、`subscription.write.guard`。SSE 有 3 条单独的路由，其余用 `/ai-generator/{path?}` 通配透传。

`PlanCenterBridgeServiceProvider.php:44-75` 是**最需要注意的写法**：
- `InjectPlanCenterMenu` 用 `prependMiddlewareToGroup` 放在最外层，这样套餐中心能排在所有注入菜单的最后。
- 两个写守卫（`RestrictPlatformPlanWrites`，以及按条件挂的 `EnforceBridgePlanLock`）先 `push` 进 api 组，再追加进 `Router::$middlewarePriority`，保证它们排在鉴权之后（这时 request 里已经有 company_id）。
- 注释特别警告：**不能用 `Kernel::appendToMiddlewarePriority`**，它会把 Kernel 的中间件组整个同步回 Router，把其他 Provider 用 push 加进去的中间件全部冲掉。

---

## 3. 补丁逐条清单

### 3.1 后端（newcube）：8 个上游文件、11 处调用

| # | 目标文件（相对 newcube/） | mjs 行 | 锚点 / 方式 | marker | 作用 / 功能域 |
|---|---|---|---|---|---|
| B1 | `backend/app/Http/Controllers/Api/V1/AuthEngineController.php` | 175-181 | **整体替换** `'client' => 'sometimes\|nullable\|string\|in:pc,h5',`，要求正好 3 处 | `in:pc,h5,miniprogram'` | 微信小程序：网关的 prelogin-session / login / wechat/login 放行 `client=miniprogram`。apply-overlay 会再 grep 确认 ≥3 处并跑 `php -l` |
| B2 | `backend/bootstrap/providers.php` | 182-187 | 在 `App\Providers\AppServiceProvider::class,` 之后 | `AiBridgeServiceProvider` | **AI 接入总入口**，同时带起 WebOffice / Survey / PlanCenter / Mp / Docgen 这 5 个 Provider |
| B3 | 同上 | 189-194 | 同一个锚点 | `HardsysBridgeServiceProvider` | 写死系统 hardsys：`/api/v1/hardsys/*` 透传，加上菜单注入 |
| B4 | `services/users-service/bootstrap/providers.php` | 196-201 | `AppServiceProvider::class,` 之后 | `BridgeTokenServiceProvider` | 身份桥：`POST /api/v1/internal/bridge/issue-token`、`provision-enterprise` |
| B5 | `services/company-service/bootstrap/providers.php` | 203-208 | 同上 | `BridgeCompanyServiceProvider` | 身份桥按名字搜企业 `GET internal/bridge/companies`；套餐中心用量 `GET internal/plan-center/usage` |
| B6 | `services/forms-service/bootstrap/providers.php` | 211-216 | 同上 | `DocgenFormsServiceProvider` | 单据生成：内部建单入口 `POST internal/docgen/instances` |
| B7 | `services/forms-service/app/Domain/Forms/FormInstanceService.php` | 219-228 | `store()` 签名末尾 4 行，最后一行是 `int $systemId = 0` | `jdy2-overlay: docgen readonly mode (param)` | 给 `store()` 加可选参数 `$readonlyMode='create'` |
| B8 | 同上 | 229-236 | 整体替换 `prepareWriteValues(..., 'create');`，要求 1 处 | `…(use)` | 把 `$readonlyMode` 传下去。内部入口传 `'none'` 时只读字段不会被剔除 |
| B9 | `services/company-service/bootstrap/providers.php` | 240-245 | `AppServiceProvider::class,` 之后 | `DocgenCompanyServiceProvider` | 单据生成：全局中间件 `DocgenCreateLock` 改写 effective-access 的 `can_create`，另加锁表接口 |
| B10 | `services/workflow-service/bootstrap/providers.php` | 249-254 | 同上 | `DocgenWorkflowServiceProvider` | 单据生成：只读接口 `GET internal/docgen/finished-instances` |
| B11 | `services/users-service/app/Domain/Auth/AuthConstants.php` | 258-268 | `passwordAuthClients()` 方法头加 PC、H5 两行，共 5 行 | `jdy2-overlay: miniprogram password login` | 小程序账密登录：白名单加入 `AUTH_CLIENT_MINIPROGRAM` |

### 3.2 前端（vueweb）：17 个上游文件、64 处调用

| # | 目标文件（相对 vueweb/） | mjs 行 | 锚点 | 作用 / 功能域 |
|---|---|---|---|---|
| F1 | `src/router/routes/patch.ts` | 275-301、449-454 | `const BLANK_LAYOUT_ROUTE_NAMES = new Set([\n` 之后，共 5 次 | 以下路由改用 blank 全屏布局：`ai-studio`、`ai-insight`、`weboffice`、`report-view`、`hardsys-studio`、`survey-editor` |
| F2 | `src/router/routes/index.ts` | 304-316、355-367、435-447、458-470、579-591 | import 插在 `import { generatedRoutes } from '../elegant/routes';` 之前；展开插在 `const moduleRoutePatches = [\n` 之后 | 合并 5 组路由 meta 补丁：aiSystem、hardsys、survey、planCenter、aiTools |
| F3 | `src/views/basic-settings/cube-system/system-config/list.vue` | 321-335 | 插在「新建系统」按钮 `<ElButton type="primary" class="shrink-0" @click="emit('create')">` 之前 | 加「AI生成系统」渐变按钮，跳到 `ai-system` |
| F4 | `package.json` | 338-351 | `"dependencies": {\n` 之后 | 加 `mammoth`、`pdfjs-dist`（专家库解析 docx/pdf），以及 `@vue-flow/core`、`background`、`controls`（AI 小工具的工作流画布） |
| F5 | `src/store/modules/route/index.ts` | 370-402 | 4 处：插在 `import { useSystemConfigListStore }` 之前；插在 `const merged = injectCubeSystemSubmenus(...)` 之后；插在 `watch(() => systemListStore.accessibleItems` 之前；插在 `await systemListStore.fetchAccessibleList();` 之后 | hardsys：侧栏「写死系统」的子菜单换成已部署系统清单，清单变化时重建菜单 |
| F6 | `src/store/modules/route/shared.ts` | 405-431 | 插在 `const { hideInMenu, activeMenu } = route.meta;` 之前，2 次 | `hardsys_view`、`hardsys_preview` 按 `systemId` 选中对应的侧栏项 |
| F7 | `src/views/platform-manage/package-config/index.vue` | 472-522 | 中文文案锚点 `<div class="module-title">流量</div>`、`{{ … }} 额度</span>`、`AI流量预留`，每处「前插新元素 + 注释掉旧元素」，共 6 次调用 | 平台套餐配置：`ai_traffic_quota` 显示成「AI 额度（点 / 月）」 |
| F8 | `src/views/form-designer/modules/runtime/runtime-field.vue` | 524-538 | import 插在 runtime-registry 之后；组件插在「未知字段类型」`<span v-else>` 之后 | AI 小工具：每个字段下方挂 `AiBindingBar` |
| F9 | `src/views/form-designer/modules/properties/panels/component-properties-panel.vue` | 539-556 | import 插在 PropSubformWidth 之后；分组插在 `<PropertySection v-if="showRelationSection" title="字段关联">` 之前 | 设计器属性面板加「AI 小工具」分组 |
| F10 | `src/views/form-designer/modules/runtime/form-runtime.vue` | 557-577 | 3 处：import；`provide(RUNTIME_SCOPE_KEY, props.scope);` 之后；`async function confirmUnfinishedRichTextUpload()` 函数体第一行 | AI 填写体检：提交前跑 AI 检查，返回 false 就拦截提交 |
| F11 | `src/views/cube/system-manage/pages/data-manage/table.vue` | 593-674、741-819、868-902 | **10 处调用**（共有 8+ 个不同锚点）：`advanced-search` 的 import、解构 `loadRowRuntimeModel,\n  getRowMongoId,\n`、`const advancedSearchPopoverOpen`、「批量打印」按钮的结尾、`<FormPrintBatchPrintDialog`、`const draftDrawerVisible`、`canCreateByPublish,\n  canReadByPublish,`、「新增」按钮，另有 1 处 replaceAll 用来修旧版文案 | 「批量 AI」按钮和对话框（AI 小工具第 4 批）；「生成单据」按钮和对话框（docgen）；「仅由规则生成」提示 |
| F12 | `src/views/cube/system-manage/service/use-system-manage-page.ts` | 608-614、822-828、858-867 | 插在返回对象结尾 `    createInstance,\n  };\n` 之前，共 3 次 | 导出 `patchInstance`、`editingMongoInstanceId`、`createLockedByRule` |
| F13 | `src/views/message-service/modules/mqtt/index.ts` | 676-696 | 3 处（`mqtt-subscribe-token` 的 import、dispose、init 的结尾） | 站内信 HTTP 兜底轮询（新文件 `jdy2-badge-poll.ts`）。**当前服务器上打不上，见 §6** |
| F14 | `src/views/basic-settings/cube-system/column-config/preview.vue` | 698-739 | 4 处：PublishDialog 的 import、`canMaintainFormDesigner` 的定义、打印模板按钮之前、`<PublishDialog` 之前 | docgen：栏目配置工具栏加「生成规则」按钮和 `DocgenRulesDialog` |
| F15 | `src/views/cube/system-manage/pages/data-manage/dialog.vue` | 829-854 | 3 处：StandardDialog 的 import、解构 `rowDialogVisible,\n  rowDialogLoading,`、`<div class="cube-form-preview-shell row-edit-dialog__form-shell">` 之前 | docgen：查看或编辑单据时显示「关联单据」`DocgenLinksPanel` |
| F16 | `src/views/approval-app/todo-detail/index.vue` | 908-930（for 循环） | ApprovalFormView 的 import；插在 `<ElEmpty v-if="!loading && !instance" description="实例不存在" />` 之前 | docgen：审批待办详情里显示关联单据 |
| F17 | `src/views/approval-app/components/readonly-detail.vue` | 同上 | 同上 | 「我发起的 / 已办 / 抄送」详情里显示关联单据 |

### 3.3 整文件覆盖：2 个上游文件，不走锚点

| 文件 | 说明 |
|---|---|
| `overlay/vueweb/src/views/home/index.vue` | 首页改成「工作台」：AI 横幅、4 张审批卡、我的系统、套餐与用量、AI 问数、公告。依赖新增的 `home/modules/{hero-launch,my-systems,insight-entry,plan-mini,announcements}.vue` |
| `overlay/vueweb/src/views/home/modules/approval-apps.vue` | 审批卡片改成横向紧凑样式 |

### 3.4 服务器实际叠加结果核对（2026-12-06，只读）

- `/opt/jdy2/overlay` 和本地 `overlay/` 在**忽略 CRLF 之后内容完全一致**。服务器上的文件是 CRLF，因为是从 Windows 推上去的。唯一的差异：服务器多了 `vueweb/src/vendor/wps/web-office-sdk-solution.es.{js,d.ts}`，这是 WPS SDK，被 `.gitignore` 的 `**/vendor/` 排除了，只在服务器上有。
- `/opt/jdy2/bin/apply-overlay.sh` 和本地完全一致。`/opt/jdy2/bin/update.sh`、`lib.sh` **比本地旧**：服务器版还在用硬编码的 MySQL root 连接方式，`PUBLIC_HOST` 也不同。
- `git -C /opt/jdy2/newcube diff`（排除 vendor 之后）：**8 个文件，+14/-5**，和 §3.1 的 B1–B11 完全对应。untracked 文件 40 个，正好是 overlay/newcube 的 40 个新文件。
  - 注意：直接 `git diff --stat` 会看到 19126 个文件、约 218 万行的删除。原因是上游把 `vendor/`（含 dev 依赖）提交进了 git，而我们用 `composer install --no-dev` 把 dev 依赖删掉了。这是噪音，看 diff 时要加 `-- . ':(exclude)*/vendor/*'`。
- `git -C /opt/jdy2/vueweb diff --stat`：24 个文件，+1051/-129。由以下几部分组成：
  - §3.2 里**除了 F13 mqtt 之外**的 16 个文件。
  - §3.3 的 2 个覆盖文件。
  - `pnpm-lock.yaml`（`--no-frozen-lockfile` 改写的）。
  - elegant-router 在构建时自动重新生成的 4 个文件：`src/router/elegant/{imports,routes,transform}.ts`、`src/typings/elegant-router.d.ts`。
  - `packages/scripts/bin.ts`：只是 mode 从 644 变成了 755。
  - untracked 文件 476 个，其中包括 overlay 的 190 个文件和构建产物 dist 等。
- 在服务器上跑 `node overlay/patch-upstream.mjs --newcube newcube --vueweb vueweb --check`：**除 F13 的 3 处外全部「已打过」**。F13 的 3 处报「找不到锚点」，所以 `--check` 的退出码是 1。

---

## 4. overlay 新增文件一览

### 4.1 网关 `overlay/newcube/backend/`

| 类型 | 文件 | 要点 |
|---|---|---|
| Provider | `app/Providers/AiBridgeServiceProvider.php` | `/api/v1/ai-generator/*` 透传到 ai-service（9213），含 3 条 SSE；带起另外 5 个 Provider；挂 HideAiManaged、InjectAiToolsMenu 两个中间件 |
| | `HardsysBridgeServiceProvider.php` | `/api/v1/hardsys/*` 透传到控制面（9301），挂 `InjectHardsysMenu`（开关 `HS_MENU_INJECT`） |
| | `SurveyBridgeServiceProvider.php` | `/api/v1/survey/*`（需登录）和 `/api/v1/survey-public/*`（`throttle:120,1`，免登录）透传到 9215，挂 `InjectSurveyMenu` |
| | `PlanCenterBridgeServiceProvider.php` | `GET /api/v1/plan-center/overview`；`InjectPlanCenterMenu`（prepend）；`RestrictPlatformPlanWrites`、`EnforceBridgePlanLock`（通过 middlewarePriority 排序） |
| | `MpBridgeServiceProvider.php` | `/api/v1/mp/{config,session,wxacode,subscribe}`（需登录）和 `/mp/notify`（内部口令） |
| | `DocgenBridgeServiceProvider.php` | `/api/v1/docgen/*` 转发到 9223 |
| | `WebOfficeBridgeServiceProvider.php` | `/api/v1/weboffice/*` 透传到 9214 |
| 控制器 | `app/Http/Controllers/Api/V1/{Ai,Hardsys,Survey,PlanCenter,Mp,Docgen,WebOffice}BridgeController.php` | 主要是 HTTP 透传，带企业上下文和内部口令。PlanCenter（324 行）和 Mp（347 行）里有业务逻辑 |
| 中间件 | `HideAiManagedSystemApps` | 只过滤 `GET system-apps/designable`，把 AI 托管的系统隐藏。按企业缓存 20 秒，失败时放行（fail-open） |
| | `InjectAiToolsMenu`、`InjectSurveyMenu`、`InjectHardsysMenu`、`InjectPlanCenterMenu` | 改写 `GET /api/v1/users/menu` 的响应，追加一级菜单（**不往上游菜单模板表插数据**） |
| | `RestrictPlatformPlanWrites` | `api/v1/plans*` 的非 GET 请求只允许平台企业发起，否则 403 `PLATFORM_ONLY`；取不到快照时回 503（fail-closed）。这是在堵上游的口子：任何企业超管都能改平台套餐 |
| | `EnforceBridgePlanLock` | 绑定了普惠智巡、且套餐被锁定的企业，写请求一律 403 `SUBSCRIPTION_EXPIRED`，同时改写 `companies/me/subscription` 的返回；桥不可达时放行（fail-open） |
| 服务 | `app/Services/BridgePlan/BridgePlanClient.php` | 查身份桥的 TENANT_PLAN 快照 |

### 4.2 微服务 `overlay/newcube/services/`

| 服务 | 新增文件 | 接口 / 鉴权 |
|---|---|---|
| users-service | `Providers/BridgeTokenServiceProvider`、`Controllers/BridgeTokenController`、`BridgeProvisionController` | `POST internal/bridge/issue-token`、`provision-enterprise`；请求头 `X-Internal-Token` 要等于 `BRIDGE_INTERNAL_TOKEN`，env 为空时接口关闭 |
| company-service | `BridgeCompanyServiceProvider`、`BridgeCompanyController`、`PlanCenterUsageController`；`DocgenCompanyServiceProvider`、`Middleware/DocgenCreateLock`（**全局** `pushMiddleware`）、`RequireDocgenToken`、`DocgenColumnLocksController`；迁移 `2026_12_05_000001_create_docgen_column_locks_table.php` | `internal/bridge/companies`、`internal/plan-center/usage`、`internal/docgen/column-locks`（GET、PUT） |
| forms-service | `DocgenFormsServiceProvider`、`DocgenInternalController`、`RequireDocgenToken`；迁移 `2026_12_04_000001_create_docgen_idempotency_table.php` | `POST internal/docgen/instances`，请求头 `X-Docgen-Internal-Token` |
| workflow-service | `DocgenWorkflowServiceProvider`、`DocgenFinishedInstancesController`、`RequireDocgenToken` | `GET internal/docgen/finished-instances`。直接读上游的 `ApprovalRuntimeSchema::instancesTable` 和 `TenantConnectionManager::configureMysql`，apply-overlay 会 grep 确认它们还在 |

迁移文件由 apply-overlay **按单个文件路径执行**（`--path=…`，`apply-overlay.sh:143`、`:177`），不会触发上游的其他迁移。

### 4.3 前端 `overlay/vueweb/src/`（190 个文件）

| 模块 | 目录 / 路由名 | 说明 |
|---|---|---|
| AI 系统设置 | `views/ai-system/`（`ai-system`）；`components/expert-library/*` 是专家库 | 从「AI生成系统」按钮进入 |
| AI 工作台 | `views/ai-studio/`（`ai-studio`，blank 布局） | 对话式生成表单、流程、页面、打印、数据流；`industry-templates.ts` |
| AI 问数 | `views/ai-insight/`（`ai-insight`，blank） | |
| AI 小工具 | `views/ai-tools/`（`ai-tools`）：`center/`（含 `workflow/` 画布）、`runtime/`（`ai-binding-bar`、`batch-run-dialog`、`use-ai-pre-submit`）、`designer/` | 菜单由 `InjectAiToolsMenu` 注入 |
| 写死系统 | `views/hardsys/`（`hardsys`、`hardsys_view`、`hardsys_preview`）、`views/hardsys-studio/`（blank）、`views/basic-settings/hardsys-settings/`、`store/modules/hardsys/` | |
| 问卷 | `views/survey/{list,template,stats}`、`views/survey-editor/`（blank） | |
| 套餐中心 | `views/plan-center/` | |
| 单据生成 | `views/docgen/*`（对话框、面板，**没有独立路由**） | 通过 F11、F14–F17 挂进上游页面 |
| 在线文档 / 报告 | `views/weboffice/`（blank，依赖服务器上的 `src/vendor/wps`）、`views/report-view/`（blank，`constant` 免登录） | |
| 首页 | `views/home/index.vue`、`approval-apps.vue`（**覆盖上游**）、`home/modules/{hero-launch,my-systems,insight-entry,plan-mini,announcements}.vue`（新增） | |
| API | `service/api/{ai-generator,ai-studio,ai-system,ai-insight,ai-expert,ai-tools,ai-quota,hardsys,survey,plan-center,docgen,weboffice}.ts` | 都打到网关 `/api/v1/<前缀>/*` |
| 杂项 | `utils/system-app-channel.ts`、`assets/svg-icon/{ai-sparkle,menu-*}.svg`、`views/message-service/modules/mqtt/jdy2-badge-poll.ts`、`views/basic-settings/data-factory/utils/flowCanvasView.ts`（**放在上游目录里的新文件**，import 上游的 `../types/flow`、`./nodeDefaultNames`）、`views/basic-settings/approval-flow-designer/utils/normalize-flow.ts` | |
| 垃圾 | `src/index.vue`（**0 字节空文件**） | 会被 rsync 进服务器，建议删掉 |

前端路由的工作方式：
1. elegant-router 插件在 vite build 时扫描 `src/views/**/index.vue`，自动生成 `src/router/elegant/*`，这就是服务器 diff 里那 4 个生成文件的来源。
2. `views/<模块>/routes.ts` 只提供 `name + meta`，比如 `hideInMenu`、`constant`。
3. 通过 F2 合并进 `moduleRoutePatches`。
4. 需要全屏的页面再通过 F1 加进 `BLANK_LAYOUT_ROUTE_NAMES`。
5. 菜单项由网关注入，前端会把不存在的 routeKey 清洗掉。

---

## 5. 风险与技术债

### 5.1 当前就存在的问题

1. **F13（站内信兜底轮询）在当前上游版本上打不上。** 服务器 vueweb 是 `8991530`，它的 `mqtt/index.ts` 里没有 `mqtt-subscribe-token` 的 import，也没有 `clearCredentialTimer()`；锚点是按更新的上游写的。
   - 后果：现在跑 `apply-overlay.sh frontend` 或 `--check` 都会 exit 1。如果 update.sh 再跑前端更新，就会走回滚。
   - 唯一的绕法是手动 `export JDY2_PATCH_TOLERATE=message-service/modules/mqtt`。这个变量**任何脚本、jdy2.conf、文档里都没有配置**。
   - `jdy2-badge-poll.ts` 已经被 rsync 进 src，但没有被引用，是死代码。
2. **新服务器没有配置自动更新。** `/etc/cron.d` 里没有 update.sh 的任务，`/opt/jdy2/.gitee-credentials` 也不存在；`git ls-remote` 也连不上。所以「每天 0 点 reset 再重叠」在 64.83.33.218 上**实际没有运行**，上游停在 11-09 的提交。
3. **服务器的 `bin/update.sh`、`bin/lib.sh` 比本地旧**（本地已改用 `mysql-root.cnf`、`JDY2_PUBLIC_HOST`、`JDY2_ENV`）。在服务器上手动跑之前，要先 `sync-src.sh bin`。
4. **头注释清单和实际不符**：
   - 漏了 `home/index.vue`、`approval-apps.vue` 这两个整文件覆盖。
   - 漏了 form-runtime、平台套餐配置页的补丁。
   - README、部署文档里写的「后端 6 处 + 前端 27 处」是 11-04 的旧数字，现在是 11 + 64 次调用。
5. **WPS SDK 只存在于服务器的 `/opt/jdy2/overlay/vueweb/src/vendor/wps/`**，仓库里没有（被 gitignore 了）。`sync-src.sh overlay` 用的是 `rsync --delete`（`server/sync-src.sh:33`），执行一次就会把服务器 overlay 里的 SDK 删掉。不过已经拷进 vueweb 的副本因为是 untracked 文件，暂时还在。换新机器部署时在线文档会报「SDK 未部署」。

### 5.2 机制本身的技术债

1. **整文件覆盖会静默吞掉上游的更新。** rsync 会无条件覆盖首页那两个文件，上游以后改了首页，我们这边不会有任何报错。如果上游哪天新增了一个和 overlay 同路径的文件，也会被悄悄覆盖。目前 overlay/newcube 的 40 个文件在上游都不存在。
2. **新文件永远不会被清掉。** 叠加用的 rsync 不带 `--delete`，`git reset --hard` 也不删 untracked 文件。从 overlay 里删掉的文件会一直留在 `/opt/jdy2/{newcube,vueweb}` 里，前端甚至可能还会被 elegant-router 生成成路由。删文件时要到服务器上手动清理，或者 `git clean`，用之前务必确认范围。
3. **patcher 不是原子操作。** 失败时前面的补丁已经写盘，这时工作树是半打状态。手动跑 apply-overlay 失败后，**不要直接 build**。
4. **前端回滚有盲区**（`update.sh:109-113`）：
   - 只有 `dist.prev` 存在时才 reset 前端源码。而上一轮成功后 `:176` 会删掉 `dist.prev`，所以「前端 overlay 阶段就失败」时，源码停在新 commit 上、而且只打了一半。
   - 第二天 `OLD_FE == NEW_FE`，会判定无变化直接退出（`:35`），**不会自动重试**。
   - 线上 dist 还是旧的，不影响访问，但源码树是脏的。
5. **marker 判重太宽松**：文件里任何位置出现 marker 就算已打过。如果上游自己写出了同样的字符串，比如 `'weboffice',`、`'ai-insight',`、`'  createLockedByRule,\n'`，补丁就会被误判为已打过、悄悄跳过。
6. **`package.json` 加依赖导致 lockfile 每次都被改写**，只能 `--no-frozen-lockfile`，依赖解析没法完全复现。
7. **网关的全局响应改写中间件**（Inject*Menu、HideAiManaged）每次请求都会跑 path 判断，其中 InjectHardsysMenu 还会同步请求控制面（3 秒超时）。另外 `DocgenCreateLock` 是 company-service 的**全局**中间件。这几处都是「改响应」型的耦合：上游改了接口的响应结构，它们会悄悄失效，不会报错。

### 5.3 锚点脆弱度分级（上游更新时最可能失效的地方）

| 等级 | 补丁 | 原因 |
|---|---|---|
| 稳 | B2–B6、B9、B10（providers.php）；F1；F2；F4 | 框架约定式的行，很少变 |
| 中 | B1（要求正好 3 处）；B11（5 行多行锚点）；F3；F5；F6；F8；F9；F10；F14 | 依赖具体的代码行、按钮写法、函数名 |
| **脆** | **F11 table.vue（10 处调用，8+ 个锚点，依赖解构顺序、按钮文案「批量打印」、缩进）**、**F12（返回对象结尾 `createInstance,\n  };`）**、**F15 dialog.vue（解构顺序）**、**F16/F17（依赖 `v-if/v-else-if` 链前的 ElEmpty）**、**F7（依赖中文文案「流量」「AI流量预留」）**、**B7（PHP 方法签名最后一个参数，上游加参数或加尾逗号就会失效）** | 业务代码频繁改动的区域，锚点是多行精确匹配，**空格、换行、顺序**任何一点变化都会失效 |
| 已失效 | F13 mqtt | 见 §5.1 |

额外的隐性依赖，锚点检查查不出来，要靠 build 或运行时才能发现：
- `flowCanvasView.ts` import 了上游的 `types/flow`、`nodeDefaultNames`。
- `DocgenFinishedInstancesController` 依赖上游的类和方法，apply-overlay 只 grep 了 2 个。
- `AiBridgeServiceProvider` 复用的中间件别名（`users.service.token.auth` 等）。
- 前端补丁插入的代码引用了上游的变量，比如 `selectedRowIds`、`dynamicTableRows`、`selectedFd`、`effectiveAccess`、`resolvedSystemId`。**锚点在、但变量改了名时，patch 能打上，vite build 才会失败**。

---

## 6. 改需求速查

### 6.1 写 overlay 还是改上游？

- **一律写 overlay，不要在 `/opt/jdy2/{newcube,vueweb}` 里直接改，也不要往 gitee 上游提交。** 直接改的东西会在下一次 `reset --hard` 时丢失。即使目前没有 cron，手动跑 update.sh 或 05 系列脚本也会触发 reset。
- 优先级，从高到低：
  1. **纯新增**：新的 Provider、路由、中间件，或者新的 views 目录 + routes.ts。零锚点或只用稳定锚点。
  2. **运行时挂钩**：在 Provider 的 `boot()` 里 push 中间件改响应，或者在 `register()` 里补 config。上游文件**一行都不用动**。比如菜单注入、can_create 改写都是这么做的。
  3. **锚点补丁**：只有前两种做不到时才用，比如改上游组件模板、加函数参数。插入的内容尽量**短**，只放一行 import 加一个组件标签，逻辑写在 overlay 的新文件里。
  4. **整文件覆盖**：尽量别用。如果用了，必须在头注释和本文档里登记，并且每次上游更新时人工比对一次。
- 只有当改动是**上游本身的 bug、或者是通用能力**时，才考虑推动上游修改；上游修好后，删掉对应的补丁。

### 6.2 加一个新补丁的步骤

1. 在本地干净上游 `upstream/vueweb` 或 `upstream/newcube` 里找锚点，用 `grep -c` 确认**只出现 1 次**。优先选 import 行、`providers.php` 这类框架行，不要选业务逻辑行或中文文案。
2. 在 `overlay/patch-upstream.mjs` 对应的 `if (newcube)` 或 `if (vueweb)` 段里加一个 `patch({...})`：
   - `marker` 用插入文本里独有的字符串，PHP、TS 里建议带 `// jdy2-overlay: <功能> (<用途>)` 这样的注释。
   - 需要插在锚点前时设 `before: true`。
   - 片段替换用 `patchReplaceAll`，并写死 `expect`。
3. **同时更新头注释清单**（`:14-77`）和本文档 §3。
4. 本地自检：`node overlay/patch-upstream.mjs --vueweb upstream/vueweb --check`。本机目前没有安装 node，可以在服务器上对 `/opt/jdy2` 跑 `--check`，这是只读的。
5. 后端补丁的话，在 `apply-overlay.sh` 的 `do_backend` 里加对应的自检：`grep` marker、`php -l`、`route:list` 计数、不带口令 curl 应该回 403。可以参考 `:130-161` 的写法。
6. 部署流程：`push.ps1` 或 `sync-src.sh overlay` → `apply-overlay.sh all` → `05-frontend.sh`。部署前先把服务器 overlay 里的 `vendor/wps` 备份一下，见 §5.1 第 5 条。

### 6.3 加一个新的后端功能 / 新页面

- **后端**：
  1. 新建 `overlay/newcube/backend/app/Providers/XxxBridgeServiceProvider.php`。
  2. 在 `AiBridgeServiceProvider::register()` 里用 `$this->app->register(XxxBridgeServiceProvider::class)` 带起它，**这样不需要新增锚点**。
  3. 路由沿用上游业务路由的那组中间件。
  4. 配置写进 `config('atomic.xxx')`，`.env` 的值由 `apply-overlay.sh` 从 jdy2.conf 写入。
  5. 在 `apply-overlay.sh:69-85` 加一条 route:list 自检。
- **微服务**：在对应服务的 `bootstrap/providers.php` 上**加一个锚点**，照 B4、B6 的写法。如果需要新表，迁移放在 overlay 里，在 apply-overlay 里用 `--path=` 单独执行。
- **前端页面**：
  1. 新建 `overlay/vueweb/src/views/xxx/index.vue` 和 `routes.ts`（导出 `xxxRoutePatches`）。
  2. 在 patcher 里加两条 F2 风格的补丁（import 一条、展开一条）；需要全屏再加一条 F1。
  3. 菜单项用网关的 `InjectXxxMenu` 中间件注入，照 `InjectSurveyMenu.php` 的写法，push 进 api 组。
  4. 排在套餐中心之前，因为 `InjectPlanCenterMenu` 是 prepend 在最外层的。
- **在上游已有页面上加按钮或面板**：
  1. 组件写在 `views/<你的模块>/` 下。
  2. 上游文件里只插「一行 import + 一个组件标签（加上 v-if）」。
  3. 需要上游内部状态时，参照 F12，在 composable 的返回对象里多导出一个字段。

### 6.4 上游更新后锚点失效，怎么处理

1. 在服务器上跑 `bash /opt/jdy2/bin/apply-overlay.sh --check`，或者看 `/opt/jdy2/logs/overlay-{backend,frontend}.log`，找到报 `找不到锚点` 或 `出现了多次` 的那几行。
2. 到 `upstream/<repo>` 里 `git log -p -- <文件>`，看上游把那一段改成了什么，改 anchor（marker 保持不变，已打过的环境才能继续判重）。
3. 如果暂时来不及修，可以手动设 `JDY2_PATCH_TOLERATE=<路径片段>` 放过，**只放过找不到锚点这一种情况**，而且对应功能会缺失。修好后去掉这个变量。
4. 锚点能打上但 build 失败时，查 `$JDY2_LOG/vite-build.log`，通常是插入代码引用的上游变量改了名（见 §5.3 的隐性依赖）。

### 6.5 常用的只读核对命令

```bash
# 服务器：overlay 实际改了上游哪些已有文件（后端要排除 vendor 噪音）
git -C /opt/jdy2/newcube diff --stat -- . ':(exclude)*/vendor/*'
git -C /opt/jdy2/vueweb  diff --stat
git -C /opt/jdy2/newcube status --porcelain --untracked-files=all | grep '^??' | grep -v /vendor/   # overlay 新增的文件
# 锚点体检（只读）
cd /opt/jdy2 && node overlay/patch-upstream.mjs --newcube newcube --vueweb vueweb --check
# 本地 overlay 和服务器是否一致（忽略 CRLF）
#   本地：(cd overlay && find . -type f | sort | while read f; do printf '%s %s\n' "$(tr -d '\r' <"$f" | md5 -q)" "$f"; done)
#   服务器：同样的命令，把 md5 -q 换成 md5sum | cut -c1-32
```
