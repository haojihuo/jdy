# G · 前端安全与性能 —— 交接单

2026-12-06。改动只落在 G 的白名单内；没有改动 git 状态。

## 1. 改了哪些文件

新增：
- `overlay/patches.d/70-frontend.mjs`：G 的全部上游锚点补丁（vueweb 30 多个上游文件，60 处；清单和每处原因写在文件头和各补丁上方）
- `overlay/vueweb/src/utils/jdy2-safe-url.ts`：地址白名单与净化的唯一一份实现（`jdy2IsSafeUrl`、`jdy2IsHttpUrl`、`safeOpenUrl`、`jdy2EscapeHtml`、`jdy2SanitizeHtml`、`jdy2NeutralizeHtmlLinks`、`jdy2IsAllowedIframePageUrl`）
- `overlay/vueweb/src/service/request/jdy2-axios-401.ts`：默认 axios 实例的 401 兜底 + `MUST_CHANGE_PASSWORD` 引导改密
- `overlay/vueweb/src/views/hardsys/frame-sandbox.ts`：写死系统 iframe 的沙箱开关和消息通道
- `overlay/vueweb/src/views/_builtin/iframe-page/[url].vue`：**整文件覆盖上游同名文件（登记）**。原文件 15 行，要改的是唯一那行模板；上游以后改这个文件不会自动合进来

修改（overlay 自有文件）：
- `views/weboffice/index.vue`：文档内超链接改走 `safeOpenUrl`（Z-106）
- `views/hardsys-studio/modules/research-tab.vue`：来源链接只认 http/https、完整转义、拼接后整体再净化；模板里三处 `:href` 也过白名单（Z-105）
- `views/survey-editor/modules/phone-preview.vue`：预览地址解析失败时不发不听、不加载；校验 `ev.source`（Z-173）
- `views/hardsys/view/index.vue`、`views/hardsys/preview/index.vue`：接入 `frame-sandbox.ts`（Z-025，见第 4 节）
- `views/{ai-tools,plan-center,survey,hardsys}/routes.ts`：菜单准入（Z-104）
- `service/api/hardsys.ts`、`views/hardsys-studio/modules/develop-tab.vue`：新状态 `awaiting_publish` 和「确认发布」按钮（Z-094，F 追加）
- `views/hardsys-studio/modules/output-tab.vue`：删掉显示 `workspace_path` 的那一行（F 追加）
- `service/api/survey.ts`：发布响应带 `warnings` 时提示（F 追加）
- `views/ai-studio/composables/use-turn.ts`：SSE 被服务端收尾 / 掐断 / 限流后的重连与轮询兜底（Z-047 前端部分）

上游文件（经 `70-frontend.mjs`，全部幂等）：见该文件头注释。其中 4 个文件不在计划写的「上游目标范围」里，是修到根上必须动的，登记如下：
- `src/components/custom/svg-icon.vue`、`src/router/index.ts`：这两处「解构 `import.meta.env`」和动态下标效果一样，不改的话全部 `VITE_*` 仍然整包进产物（Z-169）
- `src/service/api/form-designer.ts`、`src/service/api/approval-flow.ts`、`src/service/api/approval-runtime.ts`：配合后端的可选入参放在接口层（设计器组件文件归 I）
- `src/views/org-permission/internal-org/components/MemberWechatBindDialog.vue`：计划里写的「两个微信绑定弹窗」之一，但路径落在 I 的 `views/org-permission/**` 下。I 没有对它打补丁，无冲突

## 2. 新增或改名的 `.env` / `jdy2.conf` 键

都是前端构建期变量（写 `vueweb/.env.local`），全部可选，不写就是括号里的默认行为：

| 键 | 用处 | 默认 |
|---|---|---|
| `VITE_HS_IFRAME_SANDBOX` | `on` 时给写死系统的两个 iframe 加 `sandbox`（不含 `allow-same-origin`） | 不加（原因见第 4 节） |
| `VITE_IFRAME_PAGE_ALLOWED_HOSTS` | `/iframe-page/:url` 允许嵌入的主机，逗号分隔，可写 `*.example.com` | 只有本站 |
| `VITE_REGISTER_H5_ORIGIN` | 「企业注册登录页」二维码指向的 H5 源 | 本站 |

补丁脚本的环境变量：`JDY2_FRONTEND_DEP_UPGRADES=1` 时才打依赖升级那一组（第 6 节）。

不再读取：`VITE_MQTT_USERNAME`、`VITE_MQTT_PASSWORD`（代码里恒为空，`vite.config.ts` 的 `define` 也强制置空）。05 脚本里把这两个键置空的那几行可以保留，无害。

## 3. 希望 `apply-overlay.sh` 增加的自检

构建后在 dist 里检查（本次验收实际跑过，都成立）：
- `grep -rlF "$上游 .env 里的 VITE_MQTT_PASSWORD 值" dist` 为空；`grep -rl 'VITE_MQTT_PASSWORD\|VITE_APIFOX_TOKEN\|VITE_WECHAT_OA_APP_ID' dist` 为空（后两个键名出现说明又有人用动态方式读 `import.meta.env`，全部 `VITE_*` 被整包带进去了）
- `grep -rlF '103.236.97.28' dist` 为空
- `ls dist/assets/vendor-core-*.js` 存在，且 `grep -c 'from"./' dist/assets/vendor-core-*.js` 为 0（拆出来的框架包不能反向依赖入口）
- 源码侧：`grep -q 'jdy2-audit: Z-029' vueweb/src/views/user-center/wechat-service/wechat-receive/dialog.vue`

**I 交接单第 3 节的第一条自检不要照搬**：正确的构建产物里也能 grep 到 `route.form-print_editor`（elegant 生成的路由骨架里有 i18nKey，运行时才被 meta 补丁盖掉）和 `create-only`（CSS 类名 `system-manage-create-only`），照搬会误报失败。

## 4. 上线后会改变的行为

- **站内信实时推送**：前端不再带共享 MQTT 账号口令。broker 要求认证时连不上，站内信靠兜底轮询（约 45 秒）；`VITE_MQTT_ENABLED=false` 时与现在无差别。
- **/auth/me 等**：同一登录态 5 分钟内只查一次（原来每次切路由都查）。成员改名、被要求改密、套餐状态变化最迟 5 分钟后在已打开的页面上生效；手动刷新立即生效。token 失效改由请求层发现：发往网关 `/api/v1/` 的请求回 401 就清会话回登录页（原来裸 axios 的 30 多个接口文件没有这个处理）。
- **菜单准入**：`/ai-tools`、`/plan-center`、`/survey*`、`/survey-editor`、`/basic-settings/hardsys-settings` 没有对应菜单的人直接输地址会 403。平台企业没有「套餐中心」菜单，所以平台企业的人进 `/plan-center` 也是 403。
- **`/iframe-page/:url`**：默认只嵌本站 https 地址，其余显示「该地址不在允许嵌入的范围内」。
- **公众号接收消息**：查看弹窗按纯文本显示（消息里的 HTML 标签原样显示出来）。
- **微信扫码登录 / 绑定 / 代绑**：回调消息必须带本页这次发出的 state、且来自二维码 iframe，否则忽略。`VITE_WECHAT_OPEN_REDIRECT_ORIGIN` 仍然可以是外域（H 在 05 里告警），代码侧不再无条件信任那个域发来的消息。
- **附件 / 文档链接 / 调研来源链接**：非 http、https、blob、站内相对路径的地址打不开，提示「地址不受支持」。
- **富文本**：内容里的 `javascript:` 等危险链接属性在加载时被去掉；如果随后保存，存下去的就是去掉后的内容。
- **「企业注册登录页」二维码**：指向本站 `/m/?cid=`（原来写死指向另一套部署）。本站没有部署 H5 的话扫出来是 404，需要设 `VITE_REGISTER_H5_ORIGIN`。
- **环境变量漏配**：`VITE_API_BASE_URL`、AI 地址漏配时请求发往本站，不再发往写死的外部 IP。
- **看板**：标签页在后台时不轮询。
- **生产构建**：去掉 `console.log/info/debug`（`warn/error` 保留）；不再做「审批调试」探测请求。入口包从 2.6MB 拆成入口 1.38MB + `vendor-core` 1.21MB。
- **表单提交**：带 `Idempotency-Key`（同一份内容 10 分钟内重发用同一个键）。后端把单据退回草稿（`approval.reverted_to_draft`）时不再显示「提交成功」，改为显示后端给的说明；数据管理页同时关闭弹窗并刷新列表。分享填报页、审批重提页显示为一条错误提示。
- **表单设计器 / 审批流设计器保存**：带基线（`base_definition_id` / `expected_updated_at`），别人先保存过时收到「已被他人修改，请刷新后再保存」。后端没上线对应守卫时多带的字段被忽略。
- **待办 / 已办 / 抄送列表**：系统超过 50 个的企业分批请求后合并，结果与原来一致。
- **强制改密**：网关回 403 `MUST_CHANGE_PASSWORD` 时自动跳到改密页。
- **写死系统工作台**：流水线自检通过后显示「待确认发布」和按钮，点了才部署；输出页不再显示工作区路径。
- **问卷发布**：后端有提醒时，发布成功的同时弹一条 8 秒的提醒。
- **写死系统 iframe**：默认行为不变（见下）。

### 写死系统 iframe 沙箱为什么默认没开（Z-025，需要主管 / F 决定）

计划要求给两个 iframe 加 `sandbox` 且不给 `allow-same-origin`。核对 `hardsys/base-kit` 和控制面后发现，这样做会让**所有已部署的写死系统整体不可用**，不是「部分功能失效」：
- 会话 cookie 是 `SameSite=Strict`（`GatewayController.php` 注释、`base-kit/web/src/hs/api.ts` 的 `withCredentials`），沙箱里文档是不透明源，接口请求变成跨源，cookie 带不上，每个请求都 401；
- `base-kit/web/src/hs/bridge.ts` 收发 postMessage 两边都写死 `window.location.origin`，不透明源下发不出也收不到。

所以做成了构建期开关 `VITE_HS_IFRAME_SANDBOX=on`，默认关（保持现状），与 F 的服务端开关 `JDY2_HS_CSP_SANDBOX`（默认 off）口径一致，F 独立得出了同样的结论。两个开关要一起开。父页这一侧已经两种模式都能用（认本站源或 `'null'` 源、必须是自己那个 iframe 发来的；对不透明源用 `'*'` 发主题 / 角色 / 路由这类不含凭证的消息）。打开的前提：base-kit 改成不依赖同源 cookie 和同源消息，并把已部署系统重新生成。

## 5. 每个 Z 编号的处理结果

| Z | 结果 | 说明 |
|---|---|---|
| Z-029 | 已修 | 去掉 v-html，文本渲染 |
| Z-030 | 已修 | 整文件覆盖；白名单 + sandbox。本机冒烟实测 `javascript:` 和外域地址都不加载 |
| Z-066 | 已修（代码侧） | 三个监听器校验 state（一次性）+ 消息来源。回调域改回本站属于构建配置（H）和微信开放平台后台（人） |
| Z-074 | 部分 | dompurify / vue-i18n / axios / xlsx 升级补丁已写好并构建通过，默认不打（第 6 节）。wangeditor 无修复版，只靠 Z-172 缓解 |
| Z-104 | 部分 | 已下发 routeKey 的页面已加准入；其余见第 7 节清单，等 A 补下发 |
| Z-105 | 已修 | |
| Z-106 | 已修 | weboffice + 数据管理附件 |
| Z-108 | 已修 | `previewAsHtml` 取值处再净化 |
| Z-109 | 已修 | 本机冒烟实测：整页刷新后 `/auth/me`、订阅、菜单各 1 次；之后切 3 次路由 0 次 |
| Z-133 | 已修 | 后台标签页暂停。最小间隔没有提高（大屏要 5 秒刷新）；多个组件合并成一次请求没做 |
| Z-169 | 已修（代码侧） | 4 处动态 / 解构读取都改成静态；产物里不再有整包 env。高德安全码仍在产物里（它本来就是前端要用的值，走代理属于 H / 人） |
| Z-170 | 已修 | 4 处真正的代码回退地址。审计列的 `my-message.ts`、`push-message.ts`、`message-task.ts` 三处只是注释里的文档链接，没有动 |
| Z-172 | 已修 | 定点去掉危险地址属性；没有整段过 DOMPurify（原因写在 `jdy2-safe-url.ts`） |
| Z-173 | 已修 | |
| Z-183 | 已修 | |
| Z-193 | 部分 | vite 7.3.7 在依赖升级那一组里，默认不打 |
| Z-005（配合） | 已修（代码侧） | 口令不进包（代码 + define 双保险）。轮换口令、删订阅账号是人工动作 |
| Z-025（配合） | 未启用 | 开关已备好、默认关，原因见第 4 节 |
| Z-117（配合） | 已修 | 接口层带 `base_definition_id`；按 id 读历史版本时清掉基线，避免误报冲突 |
| Z-130（配合） | 只做缓解 | `system_ids` 分批（50）。没有改成分页：三个列表页要用每条任务的 `form_data` 显示摘要，不能带 `omit_form_data`；C 的分页是查完再切片，不省后端开销；首页（I 的文件）只要数量，建议 I 给首页那两次调用带 `omit_form_data=1&per_page=1` 读 `pagination.total` |
| Z-132（配合） | 已修（拆包部分） | gzip、缓存头属于 H。CSS 重复没有处理 |
| Z-047（配合） | 已修 | |
| Z-114 / Z-088 / Z-186（C 追加） | 已修 | 见第 4 节 |
| Z-174 / Z-179 / Z-184（I 追加） | 部分 | 已做：打印模板设计器窄屏提示、「Cube」→「CUBE」、消息服务两个弹窗的 `small`。未做：数据管理页两条空态互相矛盾（要改模板分支，低优先级）；403 带 `reason=plan`（守卫不知道缺菜单是不是套餐原因）；`platform-manage` 3 个文件和审批流设计器 `components/` 3 个文件的弃用写法（只是控制台告警） |
| Z-179 hardsys/routes.ts 标题 | 未改 | 等用户定名 |
| A 追加：5 个新返回码 | 已处理 | `MUST_CHANGE_PASSWORD` 跳改密页；503 `AUTH_SERVICE_UNAVAILABLE` 不登出（原逻辑只认 401）；其余三个网关已带中文 message，现有页面直接显示；401 登出见 Z-109 |
| F 追加 | 部分 | 已做：流水线「待确认发布」状态和「确认发布」按钮（带二次确认，调 `POST /hardsys/systems/{id}/pipeline/{runId}/publish`）；删 `workspace_path` 显示行；问卷发布 `warnings` 提示（放在接口函数里，编辑器和列表两个发布入口都能提示）。未做：模型设置页 `can_edit=false` 时只读；上传新错误码 `HS_UPLOAD_LIMIT` / `HS_UPLOAD_TOO_FAST` / `AI_QUOTA_EXCEEDED` 的专门处理（现在走通用报错，显示后端 message）；问卷管理端预览附件带 `?inline=1` |
| H 追加：空地址显示未配置 | 无需改 | 上游已是如此：二维码页显示「未配置二维码地址」，消息中心抛「消息服务地址未配置」，代码里没有外域回落 |

## 6. 依赖升级（与安全补丁分开上线）

`JDY2_FRONTEND_DEP_UPGRADES=1 node overlay/patch-upstream.mjs …` 时才改 `package.json`：

| 包 | 现在 | 改为 | 依据 |
|---|---|---|---|
| dompurify | 3.2.6 | 3.5.0 | DEP-10 |
| vue-i18n | 11.1.11 | 11.4.19 | DEP-10 |
| axios | 1.11.0 | 1.20.0 | DEP-10 |
| vite | 7.1.4 | 7.3.7 | DEP-19 |
| xlsx | 0.18.5 | `https://cdn.sheetjs.com/xlsx-0.20.3/xlsx-0.20.3.tgz` | DEP-10；npm 上的 xlsx 已停更，修复版只在 SheetJS 官方 CDN 发布 |

- xlsx 包完整性（2026-12-06 从上述地址下载，2,409,319 字节）：sha512 = `a0b0eade3c3b01c2ea2961f60210a9553665f267fa5f661178ff8d7a1d12254cd5fc1759623b61f78b46e6da22301d4f3eb62dc4e09f6a850292fb6e1fedc024`（lockfile 里的写法 `sha512-oLDq3jw7AcLqKWH2AhCpVTZl8mf6X2YReP+Neh0SJUzV/BdZYjth94tG5toiMB1PPrYtxOCfaoUCkvtuH+3AJA==`）。上线构建后请核对 `pnpm-lock.yaml` 里 xlsx 的 integrity 与此一致。
- 四个 npm 版本都已确认在 registry 上存在；带升级的完整 `pnpm install && pnpm build` 通过。**只验证了能构建，没有做运行时回归**（vue-i18n、axios 各跨了多个小版本）。
- 上游自己换了版本时（既不是旧版本也不是目标版本）该项跳过并打一行日志，不算失败。
- 构建服务器要能访问 `cdn.sheetjs.com`。

## 7. 需要网关下发的 routeKey 清单（给 A，Z-104）

下面这些页面现在没有菜单准入，因为网关 `/users/menu` 没有下发对应的 routeKey。A 补下发（并说明下发条件）后，G 再在对应 `routes.ts` 里加 `requiresServerMenu: true`：

| routeKey | 页面 | 建议的下发条件 |
|---|---|---|
| `ai-system` | AI 系统设置 | 能进「CUBE 系统设置」的人 |
| `ai-studio` | AI 生成工作台 | 同上 |
| `ai-insight` | AI 问数 | 所有成员（或按 AI 权限） |
| `weboffice` | 在线文档 | 所有成员 |
| `hardsys-studio` | 写死系统工作台 | `can_manage`（与 `basic-settings_hardsys-settings` 相同） |
| `hardsys_preview` | 原型预览 | `can_manage` |
| `user-center_admin-backend`、`user-center_wechat-service` | 上游用户中心两个管理页 | 上游已有 `requiresWechatService` 等自己的判断，A 评估是否需要 |

`hardsys`、`hardsys_view` 已经下发但**故意没加准入**：只在「有已部署且可见的系统」时下发，而前端菜单授权只在登录 / 刷新时拉一次，第一套系统刚部署完时会把有权限的人挡成 403；能不能打开某个系统由控制面入场码接口按人判断。如果 A 改成对有管理权的人始终下发，可以再加。

## 8. 验收

服务器 `/tmp/jdy2-fix-G/`（用完已删除），底板是本地 `upstream/vueweb`，带上当时工作区里全部 `patches.d`（10 / 20 / 30 / 40 / 70 / 80）和 I 的全部改动：
- 补丁脚本两遍（干净上游起）：第一遍新打 171 处、已打过 1 处，退出码 0；第二遍新打 0 处、已打过 172 处，退出码 0。其中 G 的 60 处。I 交接单里说的「G 的 form-designer.ts 补丁第二遍失败」是我中途一版的 marker 写错，已修，上面是修后的结果。
- `nice -n 19 pnpm install --no-frozen-lockfile && pnpm build`（用上游自带的 `.env`，里面有 MQTT 口令，正好用来验「不进包」）：构建成功，退出码 0。最终这一版包含 I 的全部改动和 A / C / F / H 转来的追加项。
- 依赖升级那一组单独验过一次：`JDY2_FRONTEND_DEP_UPGRADES=1` 两遍幂等、`pnpm install` + `pnpm build` 通过。那次构建早于后面几项追加（幂等键、审批流基线、确认发布等），追加项不涉及依赖，没有再带升级重建一次。
- 产物检查：第 3 节的自检全部成立。
- 本机冒烟（把构建产物接到 `prototype/mock_server.py` 的副本上，端口 5199，随便填的测试账号）：登录、进首页、切菜单、`/iframe-page/` 两种地址，结果见第 5 节 Z-030、Z-109。**没有真实后端，下面这些没有实测**：微信扫码三条链路（要真实开放平台回调）、401 掉线跳登录、409 冲突提示、退回草稿提示、SSE 重连、富文本清洗、沙箱开关打开后的效果。建议上线前在测试环境各走一遍。

## 9. 需要主管协调的事

1. **Z-025**：前端沙箱默认关，与 F 一致；实际没有缓解到位，根治（独立子域 / base-kit 改造）需要立项（第 4 节）。
2. **I 包的全局错误提示有误报**：冒烟时在登录页输了一个格式不对的密码，除了字段下方的红字，顶部还弹了「页面出现异常，部分内容可能没有正确显示」。控制台是 `[jdy2] 未捕获的页面异常 … {password: Array(1)}` —— 表单校验不通过的 reject 被 `setupJdy2ErrorHandler` 当成了异常。全站所有表单校验失败都会这样，建议 I 在 `jdy2-error-message.ts` 里把 Element Plus 校验失败对象排除掉。
3. **I 的自检条目**会误报（第 3 节）。
4. **A**：第 7 节清单。
5. **依赖升级**何时打开 `JDY2_FRONTEND_DEP_UPGRADES`（第 6 节）。
6. 验收过程中我在服务器上执行过一次 `pkill -f "pnpm install --no-frozen-lockfile"`（想停自己的构建）。当时 `/tmp` 下只有 G 有前端目录，其它包（E、F）的临时目录里没有 node_modules，应当没有误伤；如果当时有别的包正在服务器上跑 pnpm install，请让它重跑一次。

## 第二轮（2026-12-06，依据 audit/review R1~R4）

### 逐条处理

| 复核编号 | 结果 | 说明 |
|---|---|---|
| R2-10 | 已修 | 全仓排查了所有 ECharts `formatter`（overlay 11 处、上游 14 处）。会把返回值当 HTML 的只有 **tooltip 的回调 formatter**，共 7 处，全部转义：上游 `dashboard-page/utils/bar-chart-display.ts`（柱状）、`widget-placeholder.vue` 饼图和折线两处（走 `70-frontend.mjs`，marker `jdy2-audit: R2-10 *`）；overlay `ai-insight/modules/answer-chart.vue`、`survey/stats/index.vue` 两处、`survey/stats/modules/question-stat.vue`。`item.marker` 是 ECharts 自己生成的色块 HTML，保持原样。**不需要改的**：模板字符串形式的 tooltip formatter（`'{b}<br/>{c}'`，ECharts 自己转义）、没写 formatter 的默认 tooltip（同上）、`label` / `legend` / `axisLabel` 的 formatter（画在 canvas 上，不经过 HTML）。仓库里没有用 VChart / G2 的自定义 HTML tooltip（搜 `customContent`、`renderMode` 无结果）。 |
| R2-11 | 交 H | 见下面「给 H：依赖升级的部署入口」。补丁本身不变（默认不打是有意的，和安全补丁分两次上线）。 |
| R2-23 | 已修 | `jdy2-safe-url.ts` 事件属性的快速路径正则放宽到 `[\s/"']on…=`。 |
| R2-24 | 已修 | iframe 白名单的「本站」一项改为比完整的源；白名单里的外部主机只认 443 端口。 |
| R2-25 | 已修（代码侧） | 回调页只向本站源发授权码，不再向配置的外部回调域广播。上线前仍要确认 `VITE_WECHAT_OPEN_REDIRECT_ORIGIN` 为空或等于本站（H 的 05 已告警）。 |
| R2-26 | 不属于代码修复 | 线上产物是旧的；部署后按第 3 节的自检复跑。 |
| R2-20 | 认为归 E / H | SSE 全局上限在 ai-service 和 nginx；前端的重连兜底第一轮已做。 |
| R3-05 | 已修（前端入口） | 成员编辑弹窗里手机号置灰，并在下面说明「成员启用账号后手机号只能由本人修改……尚未登录过的账号填错了请删除后重新添加」。新增成员不受影响。**需要 B 配合才能更精确**：成员列表接口如果给每个成员返回 `mobile_editable: true`（即后端允许改的那种「本企业代开且从未登录」的账号），前端就对这些成员放开输入框；不返回时一律置灰。 |
| R3-06 | 已修 | `enableApprovalFlow` 成功后清空全部版本的基线（之后那次保存不带 `expected_updated_at`，重新打开版本时再记上）。 |
| R3-07 | 已修 | MQTT 重连改为退避（10 秒起每次翻倍，封顶 5 分钟），连续 6 次连不上就停止并断开，由站内信兜底轮询继续刷新；连上过一次就清零；重新登录 / 刷新页面会再试。另请 H 确认上线流程会重跑 `05-frontend.sh`（它把 `VITE_MQTT_ENABLED` 写成 false，那样前端根本不连）。 |
| Z-104（A 第二轮更正） | 已修 | 准入判断原来只认清洗后的菜单（丢掉全部 `hideInMenu` 路由），所以网关补下发的 6 个 key 前端认不到。`70-frontend.mjs` 给 `store/modules/route/index.ts` 加了一份「网关下发的原始 routeKey 集合」，`hasAuthoritativeMenuRoute` 两份都认；随后给 `ai-insight`、`weboffice`、`ai-system`、`ai-studio`、`hardsys-studio`、`hardsys_preview` 加了 `requiresServerMenu`。**防呆**：这 6 个 key 只有新网关才下发；原始集合里连对全员下发的 `ai-insight` 都没有时（前端先于网关上线），对这 6 个页面按改造前处理、不拦，不会出现全员 403。第 7 节清单里这 6 项已办结，`user-center_*` 两项仍未加。 |
| R3-08 | 已修 | AI 额度角标（`ai-studio/modules/quota-badge.vue`）对平台企业不再是入口（不可点、提示语去掉「点击查看套餐中心」，依据订阅快照的 `is_platform`）；首页卡片由 I 处理。另外 `plan-center` 去掉了 `requiresServerMenu`：网关对所有非平台企业成员都下发这个菜单，准入挡不住任何人，唯一被挡的就是从首页套餐卡片 / AI 额度角标点进来的平台企业成员。页面数据权限仍由后端判断。没有动 I 的 `home/modules/plan-mini.vue`。 |
| R3-09 | 已修（角色）；部分（代绑） | 角色：操作人不是超级管理员、编辑的是自己、编辑的是企业创建人时，角色下拉置灰并在上方说明原因；非超管新增成员时角色固定为「员工」。代绑微信：前端不知道成员是否「从未登录」，所以按钮照旧显示，点了由后端给出原因（后端文案是完整的中文句子）；**B 如果在成员列表里返回 `can_delegate_bind: false`，前端就对别人隐藏这个按钮**。导入成员里带管理员的情况没有在前端预判，由后端报错。 |
| R3-10 | 认为归 B | users 侧缓存失效。 |
| R4 B-1 | 认为归 H | `dist_secret_scan` 的正则把 `VITE_SERVICE_EXPIRED_TOKEN_CODES` 当成密钥。这个键的值本来就该在产物里，前端不改。 |
| R1 各条 | 无 G 的条目 | R1 里提到前端的两处（`X-HTTP-Method-Override` 前端没用到；库抖动时有效 token 得到 401 被前端登出）都是后端侧结论。后一条提醒：第一轮我给裸 axios 补了 401 登出，所以网关的 401 负缓存误伤会直接表现为用户被登出，A 修那条时请知悉。 |

R3-05 / R3-09 改的是 `views/org-permission/internal-org/{index,dialog}.vue`，路径在 I 的范围内，按主管本轮指派由 G 打；I 只对同目录的 `memberContent.vue` 打过补丁，没有重叠。这两组补丁是体验修补，写成了「锚点不在就打日志跳过」，上游改动这几段不会让整次更新失败。

### 给 H：依赖升级的部署入口（R2-11）

- 开关：环境变量 `JDY2_FRONTEND_DEP_UPGRADES=1`，在调用 `node overlay/patch-upstream.mjs …` 的进程里导出即可（`apply-overlay.sh`、`update.sh` 都会调它；两处要一致，否则夜间更新会把 `package.json` 打回旧版本）。建议在 `jdy2.conf` 加一个键（如 `JDY2_FRONTEND_DEP_UPGRADES=0|1`），由 `lib.sh` 导出。
- 打开后 `package.json` 变 5 行，`05-frontend.sh` 现有的 `pnpm install --no-frozen-lockfile` 会自己更新 lockfile，不需要别的改动。
- 构建机要能访问 `registry.npmjs.org`（或现有镜像）和 `cdn.sheetjs.com`（xlsx 的 tgz）。出不了网时可以把 tgz 放到本机，用 pnpm 的 `file:` 地址，届时告诉 G 改补丁里的地址。
- 构建后核对 `pnpm-lock.yaml` 里 xlsx 的 integrity 等于第 6 节记的值。
- 回退：把开关改回 0 **不会**自动把已改的 `package.json` 改回去（补丁只管打不管撤）；夜间 `update.sh` 的 `git reset --hard` 会还原，手工回退用 `git -C vueweb checkout package.json pnpm-lock.yaml` 后重新构建。
- 上线顺序建议不变：安全补丁先上并观察，再开这个开关；开之前做一轮回归（vue-i18n、axios 各跨了多个小版本），重点看多语言文案、文件上传下载、导入导出 Excel。

### 给 B：两个可选字段

成员列表（`GET /org/members`）每个成员可选返回 `mobile_editable`（布尔）和 `can_delegate_bind`（布尔），口径就是 `DelegateBindGuard::isProvisionedHereAndNeverLoggedIn`。前端已经按这两个字段写好，不返回时的行为见上表。

### 第二轮验收

服务器 `/tmp/jdy2-fix-G/`（已删除），带全部 `patches.d`（10 / 20 / 30 / 40 / 70 / 80）：
- 补丁两遍（干净上游起）：第一遍新打 194 处、已打过 1 处，退出码 0；第二遍新打 0 处、已打过 195 处，退出码 0。其中 G 的 83 处。
- `nice -n 19 pnpm install --no-frozen-lockfile && pnpm build`：成功，退出码 0。产物自检（第 3 节）仍全部成立。
- R2-10 复现方式补跑：把打过补丁的 `bar-chart-display.ts` 用 esbuild 打出来在 node 里直接调 `formatBarAxisTooltip`，分类名传 `<img src=x onerror=alert(1)>`、系列名传 `<svg/onload=alert(2)>`，输出为 `&lt;img …&gt;<br/><span class=m></span>&lt;svg/onload=…&gt;：—`（业务文字已转义，ECharts 的色块保留）。饼图、折线和 overlay 的 4 处是同一写法，没有逐个跑；浏览器里悬停没有实测。
- 没有实测（需要真实后端或 broker）：MQTT 退避与停止、成员弹窗置灰、审批流启用后保存、准入对 6 个隐藏页面的放行与拦截。
