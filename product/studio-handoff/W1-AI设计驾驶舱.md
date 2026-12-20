# W1 交接单 · 驾驶舱 / 看板：AI 设计、多样化、对话里能改

日期：2026-12-17。起因是用户的原话：「不只是表单、审批流、打印模板、甚至数据，都要聪明」。以前 AI 会说「图表类型、颜色、位置、加一张图对话里改不了」，用户的要求是：「这个也要支持多样化自动生成，不要系统生成」。

约束执行情况：
- 没部署，没动 git，没改开发服 /opt/jdy2。正式站、hardsys、jdy2-hs 都没碰，upstream 只读。
- 没调真实模型。测试全部用 FakeDeepSeekClient。
- 测试只在开发服 `/srv/jdy-work/W1/` 里用 `jdy-safe-run` 跑（JDY_MEM=6G）。vendor 从 `/srv/jdy-work/W2` 用 `cp -a` 复制（composer.lock 一致），`packages/` 也一起 rsync 过去了。
- 夹具：`ai-service/tests/Fixtures/dashboard/session42-blueprint574.json`。来源是会话 42（化工安全，60 张表单，9 块看板）发布时的蓝图，从开发库 `ai_gen_blueprints` id=574 只读导出，字段只保留 id/code/type/label/parentId/required/options。查过，里面没有手机号、身份证号。

## 1 平台能力结论（查 upstream/vueweb dashboard-page、newcube DashboardRuntimeQueryController）

| 能力 | 平台有没有 | 这次怎么用 |
|---|---|---|
| 组件：指标卡、柱状、折线、饼图、排行、明细表、进度、筛选、文字、时钟、计数器 | 有 | 用了除时钟、计数器以外的全部 |
| 图形变体：横向条形、堆叠、平滑、面积、环形、领奖台 / 条形 / 列表排行、进度条 / 环形进度 | 有，都是写在 style 里 | `variant` 字段，映射见 `PageSchemaBuilder::VARIANT_STYLES` |
| 维度按时间粒度分组（年、季、月、周、日） | 有，`dateGranularity` | `dimension.granularity` |
| 聚合：sum / avg / max / min / count / distinct_count | 有 | 校验后使用：非数字项不能 sum |
| 组件级固定条件：eq … between、today … recent_days、is_empty | 有 | `filters`，以及 `time_range`（recent_days 的值写成 `[N]`） |
| 筛选组件联动 | 有，`targetWidgetIds` | 不写 targets 时，联动同一张单据上的全部数据组件 |
| 9 个主题预设 + custom | 有 | `theme`。用了内置预设时，运行态会强制用预设的 colorScheme，组件自己的 colorScheme 不生效。所以单张图另配色只在 clean（custom）下可以做，别的主题下照实说 |
| 地图、雷达、漏斗、甘特、仪表盘指针 | 没有 | 照实说，给最接近的替代 |
| 看板按查看人的数据权限过滤 | 现网没有：`DashboardRuntimeQueryController.php:16` 明确不套 data_scope | 保留提醒：可以给某个部门单独建一块看板、加固定条件，再在表单权限里只发给这个部门（见第 5 节 XJ 的说明） |
| AI 系统进设计器手工改 | 仍然不行（HideAiManagedSystemApps） | 改成在对话里改 |

数据源这次只用表单（`form:{id}`），没有用 `data_factory:{flowId}`。原因有两个：报表输出列的 id 要等跑数后才知道；另外这块属于 W2 的范围。

## 2 做了什么

### 2.1 建系统时由 AI 设计看板（失败时有规则兜底）
- `Artifacts/Dashboard/DashboardDesigner.php` 和 `DashboardDesignPrompt.php`：产物阶段的末尾（`ArtifactsService::generate` / `generateInBatches` 在 withMerge 之后），把全部看板放在一次模型调用里设计。
  - 给模型的输入：每块看板的候选单据（看板现有组件用到的单据，加上同组里有报表的单据），以及这些单据的字段（带 code、类型、选项）。另外附上主题和图形菜单（`DashboardThemes::promptMenu`）。
  - 每个组件都要过 `WidgetSpec::normalize` 校验，校验不过的丢掉，记一条 `artifact_notes`（dashboard.design_dropped）。
  - 一块看板剩下的数据组件少于 3 个时，保留规则底稿，只采用模型给的主题。
  - 模型把每块看板都设成同一个主题时，从第二块起按轮换表换掉。
  - 坐标由 `DashboardLayout::pack` 按先后顺序和宽高（1/4…full，s/m/l/xl）计算。模型不写坐标，所以不会出现组件叠在一起。
  - 设计过的看板打上 `__designed = 'ai'`。
  - 开关是 `config('ai_generation.dashboard_designer')`，缺省值为 `! runningUnitTests()`，写法和 generic_data_flows 一样。单元测试里默认关闭，所以老测试不受影响。
  - 任何异常（超预算、模型出错、JSON 不对）都打 warning，然后原样返回规则底稿。用量记进 `sessions->addUsage`。
- `PageBuilder`（规则底稿）也不再千篇一律：
  - 组件都带编号（w1…）。
  - 每块看板按 `DashboardThemes::ROTATION` 轮换一个主题，总览用 deep-ocean 深色大屏风格。clean 主题下再轮换一套图表配色。
  - 维度按类型选图：部门 / 人员用排行（隔一块换成横向条形）；2~6 个选项的下拉 / 单选用饼图或环形图；其余用柱状图。
  - 报表带「已经发生」的日期槽位时，补一张按月趋势的折线 / 面积图（到期日、下次检验日这类往后看的日期不算）。
- 保留设计过的看板（`PageBuilder::keepDesigned`）：改字段、加报表都会触发重新展开（reexpand → PageBuilder），这时 `__designed` 的看板原样保留，只剔掉取数表单或字段已经不在的组件。一个数据组件都不剩时退回底稿。栏目被改过名的，以栏目上的名字为准。`dashboards_removed` 里记着的看板不会再长回来。

### 2.2 对话里改看板（新操作，实现都在 `Modify/Ops/`）
- `DashboardOps.php` 提供 7 个操作：
  - `add_widget`：加图、加筛选、加文字分区标题。
  - `update_widget`：改图表类型 / 变体 / 标题 / 单据 / 维度 / 指标 / 聚合 / 粒度 / 时间范围 / 固定条件 / 前 N / 配色 / 宽高。
  - `remove_widget`。
  - `move_widget`：position first/last、beforeWidgetId、afterWidgetId，可以同时调 width/height。
  - `set_dashboard_theme`：可以带 colorScheme，只在 clean 下生效。
  - `add_dashboard`：挂到「经营驾驶舱」分组下。新看板的 key 是 `frm_cockpit_c{n}`。
  - `remove_dashboard`：记进 `dashboards_removed`。

  每次改完都按先后重新排版，并标记 `__designed = 'chat'`。`dashboardKey` 认 key，也认看板名；`widgetId` 认编号，也认唯一的标题。老看板的组件没有编号，按顺序补 w1…，和 PageBuilder 用同一套规则。

  做不到的会驳回（PatchRejectedException），并附上可用的看板、组件和字段清单：
  - 内置主题下单张图另配色；
  - 非数字项求和；
  - 饼图按日期分组；
  - 平台没有的组件类型；
  - 编出来的字段或看板；
  - 一块看板超过 24 个组件。
- `DashboardDescriber.php`：生成写给模型看的【看板】段。
  - 平时只列目录：key、名字、主题、组件数。
  - 话里说到看板、图表、颜色、布局时，列出每个组件的编号和类型，以及取数单据的字段 code。
  - 选中某块看板时给完整明细（`selectionDetail`）。
  - 看板操作的口语规则和做不到的事（`rules()`）也在这里。
- `DashboardDiff.php`：用业务话说改了什么（加了 / 去掉 / 换成 / 换主题 / 调先后和大小 / 新建 / 删除看板）。因为单据被删而跟着消失的组件不重复说。

### 2.3 去掉「驾驶舱改不了」的固定说法
- `ModifyPrompt`、`ProposalPrompt` 的规则改成「看板能在对话里直接改」，并在 user 段追加【看板】段和看板操作的用法。只有平台没有的图、内置主题下单独配色、按登录人过滤这几项照实说做不到。
- `ProposalService::STYLING_NOTE` 改了内容：告诉用户怎么说就能改，并给例子；平台没有的图照实说；保留「AI 问数」作为临时出图的办法，下游按「问数」两个字判断这段说过没有。
  - 修改流（`ModifyHonesty::review`）和方案流（`ProposalService` 披露段）都只在这一轮没动到看板时才补这段。
- `ModifyService::pageSelectionDetail`：选中看板时先给组件明细，不再说「做不到：配色、图表类型、摆放、单独加图」。
- 资料库 `resources/guide/kb/ai.json`：`ai.modify-dashboard` 改为 support=yes，同步改了 can / cannot / steps / alternatives / sources；`ai.ai-system-manual-edit` 的「不能手工改看板」补了一句「看板在对话里能改」。PlatformFacts 的 CORE / HINTS 本来就引用这一条，没有改动。

### 2.4 发布 / 同步（全有或全无沿用现有流程）
`PageSchemaBuilder::dashboard()` 多了两个参数 `$page`（看板本身：theme / color_scheme）和 `$fieldTypes`（筛选组件按字段类型出控件）。
- 内置主题：写进 `globalSettings.themePreset` 和 token，每个组件的 style 按预设处理（照 schema.ts 的 applyBuiltInThemeToWidget 移植）。
- clean：保持原来的白卡片，加上组件或看板的 colorScheme。
- 新增 ranking / progress / filter / text 组件、variant、dateGranularity、组件过滤、时间范围、limit / topN、筛选联动。
- 老蓝图没有 theme 时，输出和以前一样。

四个调用方都改成传 `$page` 和字段类型：BlueprintImporter、BlueprintSyncer、Sync/SyncExecutor、Sync/SyncPrecheck。同步仍然走 SyncSteps 比较页面 JSON，再存新版本并发布，没有新加同步路径。

### 2.5 计划模式
- 新增 `Plan/DashboardPlanDiff.php`。`PlanDiff::run` 里把有变化的看板加成原型页：kind=dashboard，group=驾驶舱，带 `theme{key,label,dark,before}`。
  - 组件当作条目列出，status 为 add / change / delete / same。每个条目带 `widget{kind,variant,title,binding,position}`，前端可以画缩略布局。
  - 卡片的计数和其他页面一样。
- 没改的看板不进原型，也不当成「关联」灰卡（否则 ReferenceIndex 的 dashboard 边会把它们都拉成灰卡）。
- 前端还没有专门画看板原型页，目前按通用条目列表显示。

### 2.6 其他
- `GenerationPresenter::pages()` 的仪表盘多返回 `theme / theme_label / theme_dark / designed` 四项。
- 前端（overlay）做了最小改动：
  - `service/api/ai-studio.ts` 的 `AiStudioPageWidget` 增加 id / variant / content、新 kind、`column_key` 改为可选；`AiStudioPageSummary` 增加 theme 等四项。
  - `ai-studio/modules/page-canvas.vue` 的 KIND_LABELS 补上排行、进度、筛选；文字和筛选组件的说明不再显示「算「undefined」…」。
  - 预览还不会按主题换底色，留给前端负责人。

## 3 文件清单

新建（ai-service）：
- `app/Domain/Generation/Artifacts/Dashboard/DashboardThemes.php`：主题、配色、组件、变体、粒度、聚合、时间范围词表，以及说法到 key 的识别。
- `app/Domain/Generation/Artifacts/Dashboard/DashboardLayout.php`
- `app/Domain/Generation/Artifacts/Dashboard/WidgetSpec.php`
- `app/Domain/Generation/Artifacts/Dashboard/DashboardDesigner.php`
- `app/Domain/Generation/Artifacts/Dashboard/DashboardDesignPrompt.php`
- `app/Domain/Generation/Modify/Ops/DashboardOps.php`
- `app/Domain/Generation/Modify/Ops/DashboardDescriber.php`
- `app/Domain/Generation/Modify/Ops/DashboardDiff.php`
- `app/Domain/Generation/Plan/DashboardPlanDiff.php`
- `tests/Feature/W1DashboardDesignTest.php`
- `tests/Fixtures/dashboard/session42-blueprint574.json`

修改（ai-service）：
- `Artifacts/PageBuilder.php`
- `Stages/ArtifactsService.php`：构造函数加了可空的 DashboardDesigner，另外两处 design 调用。
- `Modify/BlueprintPatcher.php`：dispatch 追加一行，另外改了 prunePages。
- `Modify/ModifyOps.php`：ALLOWED 追加；outputSpec 追加一行，把看板 SPEC 插到 AI 小工具前面。
- `Modify/ModifyScope.php`：judge 加了看板 case，describeTarget 也加了。
- `Modify/ModifyService.php`：context 加 `dashboards_text`；pageSelectionDetail；两处注释和文字。
- `Modify/ModifyHonesty.php`
- `Modify/ChangeDiff.php`：between 追加 dashboards()；cascades 里看板一段改成按改之前的看板找。
- `tests/Feature/RetestD5Test.php`：两处断言改成新的 STYLING_NOTE 文字。
- `Prompt/ModifyPrompt.php`
- `Prompt/ProposalPrompt.php`
- `Chat/ProposalService.php`
- `Plan/PlanDiff.php`：追加一段。
- `Http/Presenters/GenerationPresenter.php`
- `Publish/PageSchemaBuilder.php`
- `Publish/BlueprintImporter.php`
- `Publish/BlueprintSyncer.php`
- `Publish/Sync/SyncExecutor.php`
- `Publish/Sync/SyncPrecheck.php`
- `resources/guide/kb/ai.json`

修改（overlay 前端）：`vueweb/src/service/api/ai-studio.ts`、`vueweb/src/views/ai-studio/modules/page-canvas.vue`。

## 4 测试

- 新增 `tests/Feature/W1DashboardDesignTest.php`，8 个用例，全部用会话 42 的真实蓝图：
  - 规则底稿的主题轮换、编号、排行图，以及每块都能转成平台 schema；
  - 对话里加图 / 换环形图 / 本月 / 面积趋势放第一 / 筛选 / 换深色主题，转成 schema 后逐项核对，并检查 ChangeDiff、ModifyHonesty 不再补「改不了」，再删一个组件；
  - 做不到的情况都被驳回并说明原因（5 类）；
  - 对话改动经过 PageBuilder 重新展开后仍然保留；删掉的看板不长回来；新建的看板留着；字段没了的图跟着走；
  - 选区和看板操作的范围判断、【看板】段内容、outputSpec 有没有 AI 小工具两种情况；
  - Designer 应用设计（丢掉不合理的组件；不成形时保留底稿）；
  - Designer 用假模型只调一次；出错时回退；关掉时不调模型；
  - PlanDiff 的看板原型页和卡片；
  - 布局不重叠，有图的一行撑满。
- 定向跑（W1DashboardDesignTest + PageBuilderTest + Session35DashboardTest）：跑过并通过，34 个用例，328 个断言。
- 全量结果见第 6 节。

## 5 合并时要注意

1. **共享注册点**（都只追加，改之前重读过当时的版本）：
   - `ModifyOps::ALLOWED` 和 `outputSpec`；
   - `BlueprintPatcher::dispatch`：追加一行。另外 `prunePages` 改了过滤条件：文字组件保留；用到的字段被删的组件也去掉；只剩文字的看板整块去掉；组件被去掉时重新排版，并修了「只掉组件不掉看板时改动没存回去」的老问题；
   - `ModifyPrompt` 的规则那三行被替换成新口径。
   
   W3 的 `ModifyService` 只动了 context 一行、pageSelectionDetail 开头和两处文字。
2. **前端**：预览还不按 `theme` 换底色，计划模式的看板原型页也没有专门的画法。数据都已经给到：`pages[].theme*`，以及 PlanDiff 的 `forms[key].theme` 和 `fields[].widget`。
3. **XJ（看板统计范围，overlay 里还没部署）**：工作区里有 `overlay/newcube/backend/app/Support/Jdy2/DashboardAccess.php` 和 `DashboardDataScope`，作用是给看板加上 `globalSettings.dataScope`（viewer / all），新看板缺省按查看人。开发服 /opt/jdy2 里还没有。XJ 上线后要做两件事：
   - 把 `DashboardDescriber::rules()`、`ProposalPrompt` 和资料库里「看板不按登录人过滤」的说法改掉；
   - 考虑让 PageSchemaBuilder 按看板写 dataScope。现在 AI 看板首次保存时没有这个键，按 XJ 的规则会被定成 viewer。
4. **成本**：建系统多一次模型调用，会话 42 规模大约输入 1 万 token、输出 5~6 千 token。只在 generate / generateInBatches 里调用；reexpand（修改之后）不调模型。要关掉就设 `ai_generation.dashboard_designer=false`。
5. **老系统**：已发布系统的看板没有 theme 和编号，同步结果和以前一样。对话里第一次改它时，才会补上编号和 `__designed=chat`，主题仍为空（清爽白）。
6. W2 的文件（DataFlowBuilder / DataFlowCatalog / GenericDataFlows / RankingDataFlows / 报表操作 / 演示数据）都没有改动。用到的接口只有蓝图里的 `data_flows[].slots`。

## 6 全量测试（开发服 /srv/jdy-work/W1，jdy-safe-run，JDY_MEM=6G）

第二次全量（最终代码）跑过，共 2208 个用例，2 个错误、8 个失败：
- 6 个 RequirementsTest：基线里本来就有。
- 4 个小白路由用例（XiaobaiRoutingTest 的 S1-8 / S3-9 / S6-4，以及 XiaobaiSayingsTest #8「每个月看看各部门花了多少」）：规则把这几句判成了 question（「在问系统里的实际数据」）。这几处由 IntentRouter / DataQuestion 判定，这两个文件我没动。工作区里它们是别人在 22:02–22:06 新改的（应该是 W2 的数据问答），这次跑测试时一起同步过去了。合并时请对应的负责人确认。

第一次全量暴露了 4 处和本次改动有关的问题，已经修掉，并且单独重跑通过：
- RetestD5 的 n2 / merge_d：断言的是旧的 STYLING_NOTE 文字（「看板的配色」），已改成断言新文字（`tests/Feature/RetestD5Test.php` 第 79–80 行、第 424 行）。
- RetestD5 的 n5：prunePages 现在会把字段被删的组件一起拿掉，ChangeDiff 原来按改之后的看板找连带丢失，于是找不到了。已改成按改之前的看板找（`ChangeDiff::cascades` 看板那一段）；DashboardDiff 不再重复报这些组件。
- ExpertDataFlowTest 的删表单用例：删表单连带掉的看板被当成了「要确认的丢失」。现在单据没了跟着退场的看板记为 `dashboard_board_dropped`，只说明，不要求确认；只有用户主动删的才是 `board_removed`，需要确认。
- 第一次全量里 CapabilityAnswerTest 和 PatternBuilderTest 各失败 1 个，第二次全量都通过了。当时的失败来自同一工作区里别人正在改的文件。
