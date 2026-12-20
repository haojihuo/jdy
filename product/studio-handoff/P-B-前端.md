# P-B 计划模式第一期 · 前端（契约 43 第 8 节）

日期：2026-12-17。只改了代码和测试，**没部署**，没动开发服 /opt/jdy2、没动 git。接口说明和要 A 块定的事写在 `product/plan-handoff/B.md`。

## 1 做了什么

（`fixtures/` 和 3 个测试文件在 `plan-preview/` 目录里，测试是 `tsx --test`。）

| 契约 | 做法 |
|---|---|
| 8.1 模式开关 | 输入框下面一排、模型选择左边，两段开关「直接改 ｜ 先看方案」，悬停说明照契约。`edit_mode.applicable=false` 时置灰，悬停「系统搭好以后才能切换」。点一下开关先动，同时 `PUT /edit-mode`；失败弹回去并提示。发消息时带 `edit_mode`（只在 applicable 时带）。「先看方案」下占位文案「说说想怎么改，我先画给你看，你点头了再改」。AI 气泡上方小字「先看方案 / 直接改」（按 `message.edit_mode`，null 不显示）。**发送键没动**：`utils/jdy2-send-key.ts` 和它的测试 md5 和开工前一样，composer 里只加了开关，没绑键。 |
| 8.2 方案卡 | `proposal-card.vue` 加了 `planMode` 开关（工作台对话里打开，悬浮窗不传，悬浮窗保持原样）。方案带计划时换成计划版：「比上一版：……」、headline、按单据分组（新单据标「新的单据」，只被引用的不列，变了的分组挂「这版有变化」）、每条前色块（新增 / 修改 / 删除 / 挪 / 跟着变 / 要你定）、总数行、「会丢掉的」红框、「会失效、要你定」橙框（摘要带 `invalid` 时卡上直接三个按钮 → resolve；不带时给〔去原型里选处理办法〕）、「几张单据一起改：要么全部改好，要么一处都不动」、`coverage_note` 灰字。按钮〔查看原型图〕〔不要了〕〔我还要改〕〔就这样做〕。`can_accept=false` 时〔就这样做〕不发请求，打开原型跳到要你定的单据。`confirm_destructive` 和没有计划的老方案完全保持原样。 |
| 8.3 原型弹窗 | 新目录 `modules/plan-preview/`。弹窗默认「全局总览」；顶部固定（标题「原型图 · 只是预览，系统还没改」+ 第 N 版 + 比上一版一句、图例、总数、已发布系统的 sync_note、页签带角标）；底部固定一句说明 +〔不要了〕〔我还要改〕〔就这样做〕。总览：要你定提醒放最上（三个办法 +「去整改单看 ›」）、卡片 + SVG 连线（箭头指向用数据的一方，线上写 label，按 status 上色，removed 打 ✕，挪是紫粗虚线）、跨单据流程、会丢掉的、做不到的、没认出来的关联、coverage 灰字；`folded_related>0` 时灰卡片收起，「还牵涉 N 张，点开看」。单据页：画成填写页（标签 + 输入框），按 status 上色挂角标，改前 → 改后、删除线、挪紫字（可点跳到另一张单）、affected 首行蓝字写原因、invalid 橙虚线闪动 + 三个办法、新单据整页绿框 + header_note +「预计」、整张删除红框、关联全灰、子表画成表格、impact 文案（pending 时「正在查已有数据…」）、流程栏（变了的步骤上色、field_perms 变化列在步骤下、跨单据步骤虚线框接在「结束」后、在途数量）、打印样式。第 2 版起只闪 `changed_since_previous` 的卡片 / 项（闪三下）并挂「这版有变化」；`changed_since_view` 同样闪，文案「和刚才不一样」。「看技术细节」打开时类型后括号附平台叫法。过期方案只剩〔重新出一版〕〔不要了〕，顶上说原因。Esc / 点遮罩关闭。 |
| 8.3 动作 | 打开弹窗先 `GET /preview` 立即画，再 `GET /impact` 补数字和平台读回；`invalid_added` 插到最前并让〔就这样做〕变成不能做；/impact 失败时还在 pending 的改说「没查到」，不写 0。〔我还要改〕关弹窗、焦点回输入框；在单据页签里点的，输入框提示「说说『整改单』哪里不对」，发送时走 `refine` 带 `form_key`。〔就这样做〕带 `preview_hash`；`plan.invalid_pending` 打开弹窗跳 `focus_form`；`plan.stale` 重拉原型回总览并提示；`plan.expired` 提示并重拉。处理会失效 → `resolve {item_id, choice}`，出新一版后弹窗自动换成新一版、回总览。 |
| 8.4 画布与顶栏 | 有 draft 计划时主内容区顶上挂黄条「有一版方案等你确认，系统还没改。右边看到的仍是现在的样子。〔查看原型图〕」；画布、目录不画候选蓝图。同步状态：进页面和每次同步后读 `GET …/import?kind=sync`；`rolled_back` 发一条警告通知（刷新回来只提最近半小时的）；`incomplete` 顶栏常驻红条「同步没完成：系统里有一部分改了、一部分没改……」+〔继续同步〕（按协调要求用「继续同步」，契约原文是「重试同步」）；输入框不另外禁用。原子同步时老的「有改动没能同步到系统」弹窗不出，只在老逻辑时出。 |
| C 块对接（协调追加） | `POST /sync` 回应的 `message` 和 `run.resumed` 写进同步那一行状态；任何请求被 `409 SYNC_INCOMPLETE` 拒时挂上红条并说白话「上次同步没完成……先点『继续同步』，再接着改」（发消息被拒时这句写在气泡上）。没改 C 的后端文件。 |
| 8.5 | `ai-message.vue`：模式小字；有 `payload.audit.plan` 时画「和原型对账」框（全对上打 ✓ 每张一行；没做到的按单据说哪一项和原因；多改的列出来；标题绝不说「已按方案执行」），并把正文里重复的那一段去掉。 |

## 2 文件清单

新建（`overlay/vueweb/src/views/ai-studio/modules/plan-preview/`）：
- `plan-model.ts`：纯函数（状态 → 颜色 / 角标 / 图例、卡片排序、闪哪些、能不能就这样做、计划摘要兼容、/impact 合并、对账文字、拦截码识别、开关文案、总览布局）
- `plan-preview-dialog.vue`、`preview-legend.vue`、`preview-overview.vue`、`preview-form.vue`、`preview-flow.vue`、`plan-vars.scss`（颜色变量和闪三下）
- 测试：`plan-model.test.ts`（19 个）、`plan-flow.test.ts`（9 个，真 useStudio + 假服务端）、`plan-render.test.ts`（4 个，用样例 JSON 把弹窗服务端渲染出来查各状态）
- `fixtures/preview.sample.json`、`fixtures/impact.sample.json`：A 块 `ai-service/tests/Fixtures/plan/` 的副本（A 改样例后请同步一份）

修改：
- `service/api/ai-studio.ts`：类型 `AiStudioEditMode(Value)`、`AiStudioPlanSummary`、`AiStudioPlanPreview`、`AiStudioPlanImpactResult` 等；会话 / 能力 / 消息加 `edit_mode`；方案加 `kind`、`plan_summary`；`AiStudioRejected`；同步 run 加 `sync_state / incomplete_phase / steps_summary / resumed`，`syncStudio` 回应加 `message`；函数 `setStudioEditMode`、`fetchStudioPlanPreview`、`fetchStudioPlanImpact`、`resolveStudioPlanItem`；`acceptStudioProposal` 加 `previewHash`；`refineStudioProposal` 第三个参数可传 `{text, formKey}`（老的传字符串照样能用）；`AiStudioChatOutcome.raw`
- `composables/use-studio.ts`：开关状态与切换、发消息带模式、原型弹窗数据与开关、accept / refine / resolve / reject 的计划分支、拦截码处理、同步状态与 SYNC_INCOMPLETE；`settleChat` 保留原始回应（rejected 是对象时取 message，原来会显示成 `[object Object]`）
- `modules/chat/composer.vue`：只加开关（props `editMode / modeValue / modeBusy`，事件 `switchMode`）和样式，发送逻辑一行没动
- `modules/chat-panel.vue`：接开关、方案卡新事件、弹窗、「我还要改」、占位文案、消息 → 模式 / 对账
- `modules/chat/ai-message.vue`：模式小字、对账框
- `index.vue`：待确认黄条、同步没完成红条
- `modules/proposal-card.vue`（D3 也在改确认卡，开工前留了快照，全部是增量追加）：① import 加一行 plan-model；② props 加 `planMode`；③ emits 加 `preview / refine / resolve`；④ 原来 `shown` 里两处读 `proposal.plan` 换成 `legacyPlanOf(proposal)`（防 `plan` 被计划摘要覆盖时崩）；⑤ script 末尾加计划版的 4 个 computed；⑥ template 最前面加一整块 `v-if="summary"` 的计划版卡片，原来那张卡只在开头 `<CardShell` 上加了 `v-else`，里面没动；⑦ style 开头加计划版样式。确认卡（confirm_destructive）的分支没碰。
- 另写了 `product/plan-handoff/B.md`（契约 0 节要求的接口改动交接单）

没改：`utils/jdy2-send-key.ts`、`utils/jdy2-send-key.test.ts`、`thread.ts`、悬浮窗 `jdy2/cube-ai/*`、任何后端文件。

## 3 测试与构建（开发服 `jdy-safe-run`，工作目录 `/srv/jdy-work/PLAN-B`，NODE_OPTIONS=--max-old-space-size=9000）

源码 = 本机 `upstream/vueweb/src` + `overlay/vueweb/src`（rsync，排除 .env、node_modules）；node_modules 从 `/srv/jdy-work/CSAYFE` 用 cp -a 复制。构建只在命令行带了 6 个公开的 VITE_ 变量（BASE_URL、ICON_PREFIX 等），没复制 .env。

- 跑过并通过：`views/ai-studio`、`jdy2/cube-ai` 下全部 node 测试（含新的 plan-model / plan-flow / plan-render）+ `utils/jdy2-send-key.test.ts`，共 129 个，129 过，0 失败。`jdy2-send-key.ts` 和它的测试 md5 跟开工前一样。
- 跑过：`vue-tsc --noEmit --skipLibCheck` 全项目退出码 2，共 178 个错误，**`views/ai-studio`、`plan-preview`、`service/api/ai-studio.ts` 里 0 个**（都在别的目录，开工后第一次跑也是 178）。
- 跑过：eslint（改动文件 `--quiet`）：`plan-preview/` 下 0 个错误；改动的老文件里剩 20 个（不算 no-void），都是开工前就有的（bootstrap 复杂度、老的 use-before-define、no-continue、index.vue 的 canModify 等），我新加的已经清掉。
- 跑过并通过：`vite build`，退出码 0。
- 没跑：浏览器里真点一遍（后端 A 块接口还没上，开发服也不能部署）。

## 4 和后端联调还差什么

1. A 块接口全部没上：`/preview`、`/impact`、`/resolve`、`PUT /edit-mode`、`session.edit_mode`、`message.edit_mode`、方案上的计划摘要、accept 的 `plan.*` 拦截码。现在只用 A 的样例 JSON 在测试里联调过。
2. **计划摘要的键名**：契约写 `proposal.plan`，会和已有的 `plan: {summary, items}` 撞（悬浮窗会崩）。建议 A 放 `plan_summary`；前端两种都认。见 `plan-handoff/B.md` 第 1 条。
3. 摘要里请带 `invalid`、`losses`（卡上直接处理会失效、列会丢掉的）。
4. `focus_form` / `preview_hash` 放回应顶层；走回合时 done 载荷的 `rejected[]` 要带 `code`。
5. refine / resolve 要落用户消息；过期方案的〔重新出一版〕现在调 refine，A 不接受的话告诉我换什么。
6. 对账段落请前后留空行（前端按空行去掉正文里那一段，避免说两遍）。
7. 折叠的灰卡片仍放在 `cards[]` 里，`folded_related` 只给个数。
8. **和现有行为的冲突，需要拍板**：已发布系统里，现在「直接改 / 同意方案」之后前端会**自动同步**到在用系统（`afterChat` 里原有逻辑，没改）。契约和原型都写「点『就这样做』只改工作台，点『同步到系统』才改在用系统」。要按契约来，得去掉计划模式下的自动同步，请协调定。
9. 「继续同步」是按协调的话写的，契约 8.4 原文是「重试同步」，以哪个为准请定。
10. 部署前在开发服用真实会话走一遍验收第 2 条（巡检 / 整改 / 复查 / 门店 / 备注）。
