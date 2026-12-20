# C 组交接：说人话、懂平台、界面（2026-12-17）

依据：product/41-AI对话产品化方案.md 第 3、4、5.4、6 节；product/cube-ai-design/小白实测结果-20261217.md。
没调用真实模型，没部署，没动 git。

## 1 做了什么

| 要求 | 做法 |
|---|---|
| 技术词兜底 | 新增 `PlainReply`：AI 说的话给前端之前，先查词表换成业务话；换不了的英文编码（如 `frm_store_archive`、`key`）从话里去掉，并记日志 `ai.plain_reply.unmapped`（同一条消息只记一次，保留 7 天去重）。不再调用模型。用户自己在这一轮说过的技术词不换。接口里 `content` 是换过的，`tech_content` 是原话，只在两者不同时才给。方案卡也换：分析、假设、方案条目、问题。原话放在 `tech` 里，选项原样保留，因为回答要按选项匹配。 |
| 平台能力说明统一 | 新增 `PlatformFacts`：唯一来源是教程资料库 `resources/guide/kb/*.json`，共 17 类、605 条。`PlatformPrimer::capabilities()` 里手写的「短信/邮件/微信推送、定时任务做不到」删掉，换成从资料库生成的 17 条常用能力，每条都有能做、限制、替代办法、版本和入口。修改、出方案时，按用户这句话再检索 4 条相关的，附上「做不到时怎么说」的规则。 |
| 做不到时怎么说 | 规则写进提示词，固定三句：能做到哪一步、哪一点做不到、平台里的替代办法和入口。平台能做、但对话里改不了的，要说「发布后到某菜单设」，不能假装已经做了。兜底：回复里只有「找技术支持／问管理员」时，`PlainReply` 按资料库在后面补一段「在平台里可以自己这样做」。 |
| 思考重复 | 前端按段去重（`dedupeThinking`）：同一段只显示一次；正在往外放、和前面某段开头相同的最后一段，先不显示。`use-turn` 里同一个事件编号只收一次，防止断线重连时重复贴字。 |
| 进度提示、改动说明 | `plainText` 把固定的进度句子换成业务话，比如「正在生成表单字段」改成「正在设计每张单据要填的内容」。改动说明有业务版，比如「进货单里加上了『送货人』」；技术版照旧。 |
| 右侧面板 | 「控件属性」改成「这一项怎么填」。默认只显示三行：记什么、谁来填、必不必填，外加可选项和每行要填的项。编码、控件类型、宽度、公式、显示条件收进技术细节。 |
| 看技术细节开关 | `use-tech-details`：对话标题栏和右侧面板各有一个开关，悬浮窗共用同一个设置。设置按人记在本机。没点过时，企业管理员（identity 为 管理员/admin）和服务商默认打开；企业主、超管和普通员工默认关闭。理由：实测里的小白就是超管老板。要改默认值，只改 `defaultsOn()` 一处。 |

## 2 词表

服务端：`ai-service/app/Domain/Expert/PlainReply.php` 的 `WORDS`。按最长的词先换。

| 技术词 | 换成 |
|---|---|
| 表单权限、发布表单、表单设计 | 原样，因为是界面上的按钮名 |
| 流程表单 | 要审批的单据 |
| 普通表单 | 单据 |
| 子表单、子表、明细表 | 明细 |
| 哪个表单、哪张表单 | 哪张单子 |
| 表单字段 | 填写项 |
| 表单 | 单据 |
| 字段权限 | 谁能看到这一项 |
| 字段类型、控件类型 | 填写方式 |
| 人员字段、成员字段 | 选人的一项 |
| 关联字段 | 从别的单据里选的一项 |
| 字段、控件、记录项 | 填写项 |
| 控件属性 | 这一项怎么填 |
| 单行文本 | 文字 |
| 多行文本 | 多行文字 |
| 下拉多选 | 多选 |
| 下拉框、下拉选择（框）、下拉 | 选项 |
| 流水号 | 自动编号 |
| 审批流程、审批流、审批链 | 审批 |
| 审批节点、流程节点、审批环节 | 审批步骤 |
| 节点 | 步骤 |
| 数据驾驶舱、驾驶舱 | 经营看板 |
| 仪表盘 | 看板 |
| 聚合页 | 汇总表 |
| 数据流 | 统计 |
| 栏目树 | 菜单目录 |
| 栏目 | 菜单 |
| 版式 | 样式 |
| 行业蓝本、蓝本 | 行业常见做法 |
| 数据隔离 | 按人分开看数据 |
| 数据可见范围、可见范围 | 谁能看哪些数据 |
| 换不了的：带下划线的英文编码、json、schema、key、op/ops、id | 从话里去掉，记日志 |

前端：`overlay/vueweb/src/views/ai-studio/composables/plain-words.ts`。词表是上面的一个子集，另有 9 句进度提示整句替换。

实测的 10 句反问换完后，都不再含「表单、字段、控件、子表单、审批流、驾驶舱、单行文本、下拉框、数据隔离、节点」。例如：
- 「您是指哪个表单上的哪些字段要改成…」换成「您是指哪张单子上的哪些填写项要改成…」
- 「比如审批流程、表单字段还是驾驶舱」换成「比如审批、填写项还是经营看板」

已知的生硬处：「店长字段」会换成「店长填写项」，「子表单『问题明细』」会换成「明细『问题明细』」。以后看日志再补词。

## 3 能力核实：资料库和代码对不上的地方

做法分两步：
1. 机械核对：资料库全部 605 条共引用 1801 处代码出处，逐条检查文件在不在、行号够不够。
2. 人工核对：重点看到期提醒、数据可见范围、定时统计，以及以前手写说明里冲突的几条。

没有核实到的，下面写「未核实」，没有猜。

| # | 条目 | 资料库说法 | 代码实际 | 处理 |
|---|---|---|---|---|
| 1 | data.publish-form、data.open-system（谁能看哪些数据） | 入口写的是「基础设置 → CUBE系统设置 → 发布表单」 | AI 生成的系统在「CUBE系统设置」里被隐藏，权限只能在「AI 系统设置 → 系统卡片 → 表单权限」里调（`overlay/vueweb/src/views/ai-system/components/form-permissions-dialog.vue:26-30`，`ai-system/index.vue:425-431`） | 已写进 `PlatformFacts::STUDIO_NOTES`，工作台里按代码说。**资料库要补**，补完后删掉对应的工作台补充 |
| 2 | data.publish-form | 没提 AI 发布时的默认权限 | AI 发布时给每张单据写了默认的「全员 · 添加并管理本人数据」（`ai-service/app/Publish/TenantWriter.php` publishForm，`BlueprintSyncer.php:237`） | 同上，已写进工作台补充；资料库建议补一句 |
| 3 | data.publish-form | 「仅添加数据」：只能填，看不到列表 | 界面上确实只给新增页（`upstream/vueweb/src/views/cube/system-manage/service/resolve-runtime-mode.ts:6`）；但后端 add_only 可以读本人数据（`upstream/newcube/services/company-service/app/Domain/Forms/FormPublishService.php:299-306`） | 界面说法没错，接口层面不一致，供资料库维护者参考 |
| 4 | 以前的 PlatformPrimer（工作台平台说明） | 写着「短信/邮件/微信推送、定时任务」做不到 | 资料库：日期提醒、提交提醒、定时通知基础版起可以做（`push-message-form-types.ts:95-97` 有 form_datetime、on_submit）；微信服务号推送可以做（integration.wechat-oa） | 已改成以资料库为准 |
| 5 | 以前的 CapabilityCatalog（能力匹配） | 写着「Excel 批量导入导出」做不到，「微信推送、定时任务」做不到 | 资料库 data.import、data.export：普通表单基础版起可以导入导出；流程表单和子表不能导入 | 已改成和资料库一致 |
| 6 | message.date-remind（到期提醒） | 基础版及以上，按表单日期字段提醒 | 平台侧和代码一致（`add-dialog.vue:497-535`、`99n-form-remind-repeat.mjs`）。AI 对话里**没有**设置提醒的操作（`ModifyOps::ALLOWED` 里没有） | 提示词要求如实说「发布后到消息推送设置里配」。**未核实**：消息推送选表单时，能不能选到 AI 托管系统的表单 |
| 7 | integration.scheduled-jobs、datafactory.*（定时统计） | 数据工厂可以按 5、10、30 分钟、每天、每周重算 | `DataFlowBuilder::SCHEDULES` 还多一档 hourly；AI 通用模式生成的统计固定是 daily_1，即每天一次（`GenericDataFlows.php:75`） | 资料库没写「AI 生成的统计每天更新一次」，建议补。专家模式的统计频率**未核实** |
| 8 | billing.pay-methods、billing.alipay-wechat、market.pay-methods | 出处是 `billing-service/app/Billing/Payments/OnlineSkeletonChannel.php:30` | 文件不存在 | 出处失效，内容**未核实** |
| 9 | partner.delegate-data-visibility | 出处是 `overlay/newcube/backend/config/jdy2_delegation.php:50` | 文件只有 44 行 | 行号失效，内容**未核实** |

其余 1797 处出处都在，文件存在，行号也在范围内。这只能说明出处没失效，不代表 605 条逐条核对过语义。

## 4 改了哪些文件

服务端，ai-service：
- 新增 `app/Domain/Expert/PlatformFacts.php`：读资料库、检索、排版、做不到时的规则、补「自己怎么做」。
- 新增 `app/Domain/Expert/PlainReply.php`：词表改写、补「自己怎么做」、消息和方案卡的出口。
- `app/Domain/Expert/ExpertTeam.php`：`chatKnowledge()` 后面接上 `PlatformFacts::block()`。原来的专家蓝本部分拆成 `teamKnowledge()`。修改和出方案通过 ModifyService 的 knowledge_text 拿到能力说明，没有改 ModifyService。
- `app/Domain/Generation/Prompt/PlatformPrimer.php`：「不能做」段删掉冲突的说法，末尾接上 `PlatformFacts::primer()`。理解需求、规划目录、修改都会带上。
- `app/Domain/CapabilityFit/CapabilityCatalog.php`：导入导出、推送、定时这 3 处改成和资料库一致。
- `app/Http/Presenters/GenerationPresenter.php`：回复出口挂了一行，`message()` 里的 content 改成 `...PlainReply::present()`；`proposal()` 外面包了一层 `PlainReply::proposal()`。说明：派单里写的 StudioSender 只管「发送」，AI 的回复不经过它；AnswerStream 是教程问答用的。工作台所有 AI 回复都经过这个 presenter 发给前端，所以挂在这里。StudioSender 没动，附件按消息生效的逻辑保留。
- 测试：新增 `tests/Unit/PlainReplyTest.php`、`tests/Feature/PlatformFactsTest.php`；`tests/Feature/OutlinePhaseTest.php`、`tests/Feature/ExpertTeamTest.php` 里两处「不沾就是空串」改成断言 `teamKnowledge()`。

前端，overlay/vueweb/src：
- 新增 `views/ai-studio/composables/plain-words.ts`、`use-tech-details.ts`、`plain-words.test.ts`。
- `views/ai-studio/composables/describe-ops.ts`：加业务说法；原来的说法保留给技术细节。
- `views/ai-studio/composables/use-turn.ts`：同一事件只收一次；直播的话带上 techText。
- `views/ai-studio/modules/chat/thread.ts`：思考去重；每句话带上 techText 和 techChanges。
- `views/ai-studio/modules/chat/ai-message.vue`、`process-line.vue`：按开关显示原话或业务话。
- `views/ai-studio/modules/chat-panel.vue`：标题栏加「看技术细节」开关。
- `views/ai-studio/modules/proposal-card.vue`：开关打开时显示方案原话和技术版操作清单。
- `views/ai-studio/modules/field-inspector.vue`：上面说的三行人话，技术内容收进开关。
- 文案：`form-canvas.vue`、`completeness-badge.vue`（「行业蓝本」改成「同行常见做法」）、`waiting-stage.vue`、`generation-progress.vue`、`stage-rail.vue`、`index.vue`（一句）。
- 悬浮窗：`jdy2/cube-ai/ui/build-strip.vue`（解说兜底换词）、`plan-card.vue`（「N 张表单」改成「要建 N 样东西」）。
- 没碰 dock-attachments.vue。

## 5 需要别的组配合

**B 组，ChatService：**
- 「回答问题」那一路（`answerUserPrompt`）没用到 `knowledge_text`，所以现在回答问题拿不到能力说明。
- 需要在 `answerUserPrompt` 里加一行：
  ```php
  $text .= "\n\n".\App\Domain\Expert\PlatformFacts::block((string) ($context['instruction'] ?? ''));
  ```
  或者把 `$context['knowledge_text']` 拼进去，二选一。
- 修改和出方案已经能拿到。

**B 组，ChatService / IntentRouter：**
- 实测第 4a 句的状态行写「还需要您说得更具体一点」，可回复其实是「做不到」。
- 判成做不到时，状态行不要再写「说具体一点」。

**A 组，执行后回复：**
- 实测的「假完成」出在执行后照着方案摘要念「已按方案执行」。
- 提示词这边已经禁止把提醒、可见范围做成手填项，也禁止说已经配好。但执行后的回复要按真正执行了的操作来写，这是 A 组的地方。

**资料库维护：**
- 把第 3 节第 1、2、7 条补进资料库，补完后删掉 `PlatformFacts::STUDIO_NOTES` 里对应的条目。
- 修好第 8、9 条的出处。

**TurnStream，服务端思考去重：**
- 现在只在前端去重，落库的思考消息里还是重复的。
- 如果要彻底去掉，在 `TurnStream::expectThinking`／`pushThinking` 里按段比对。这个文件不在我的范围内，没改。

## 6 测试结果

phpunit 在开发服隔离目录跑，用 `jdy-safe-run`，目录是 `/srv/jdy-work/CSAY`（当前工作区）和 `/srv/jdy-work/CSAYB`（去掉我改动的对照）。全程用假模型。

- 新增的两个测试文件：13 条，**跑过并通过**。内容覆盖：
  - 实测 10 句反问的改写；
  - 用户自己说的技术词不换；
  - 编码去掉并记录；
  - 资料库 17 类、605 条全部加载；
  - 平台说明不再和资料库冲突；
  - 10 句口语找到对的条目：能不能到期提醒、整改快到期了提前一天告诉我、店长只看自己店的、整改费用店长看不到、权限管理在哪、每个月自动出数、超时没审批自动提醒、开单就扣库存、能不能发短信等；
  - 「能不能到期提醒」的回答材料里有「部分能做（基础版及以上）」、限制、替代办法和入口；
  - 出方案的提示词里带上了能力说明；
  - 消息和方案卡给出业务话和原话两份；
  - 第 4b 句「找技术支持」的回复后面补上了「表单权限」的入口。
- 相关的老测试，包括 FormulaNormalizer、ExpertPackPlatformBoundary、OutlinePhase、ExpertTeam、AiFit：**跑过并通过**。
- 全量：1624 条，失败加错误共 9 条，其中 8 条在对照目录里一样失败，不是这次改动带来的。具体是：
  - RequirementsTest 6 条
  - AiActionsTest::test_unpublished_system_has_no_data
  - XiaobaiRoutingTest「S10-10 手机上用着别扭」
- 剩下 1 条是我带来的 FormulaNormalizerTest：纯单元测试里没有 config。已修，单独**跑过并通过**。修完后的全量复跑结果见第 7 节。
- 前端：
  - `tsx --test`：plain-words、thread、studio-flow 共 31 条，**跑过并通过**。
  - eslint：新文件没有问题。改过的老文件，剩下的错误都是原来就有的，例如 use-turn 的 complexity、chat-panel 的 no-void、build-strip 第 72 行的 complexity 21；最后一条用改动前的版本对照过，原来就是 21。prettier 的警告也是原来就有的，没有对别人的代码跑 --fix。
  - vite build：见第 7 节。

## 7 最后一次复跑（2026-12-17，隔离目录 /srv/jdy-work/CSAY，同步了当时工作区全部 app/tests/resources）

- 后端全量 phpunit：1794 个测试，2 个 Errors + 9 个 Failures。逐个核对过，**没有一个是 C 组带进来的**：
  - RequirementsTest 6 个、AiActionsTest::test_unpublished_system_has_no_data、XiaobaiRoutingTest S10-10：去掉 C 组改动的基线目录（CSAYB）里也一样失败，是原来就有的。
  - ExpertDataFlowTest 4 个（删数据流/报表/分组）和 ModifyAtOutlineTest::test_the_instruction_the_user_typed_stays_in_the_conversation（多了「这次实际改了：…」那一段）：把当前 Modify 目录和这两个测试文件放进基线目录（不带 C 组改动）单独跑，同样 5 个失败。这是 A 组 Modify 目录还没改完的部分，请 A 组跟进。
- 已跑并通过的定向测试：FormulaNormalizer、PlainReply、PlatformFacts、ExpertPackPlatformBoundary、OutlinePhase、ExpertTeam、AiFit，共 131 个。
- 前端：tsx --test（plain-words、thread、studio-flow）31 个通过；eslint 只剩本来就有的问题，C 组新文件没有报错；vite build 的结果见下一行。

- vite build（隔离目录 /srv/jdy-work/CSAYFE，只在命令行带了公开的 VITE_ 变量，没有复制 .env）：EXIT=0，构建成功。

## 8 第二轮（接 B 组交接第 3 节，2026-12-17）

1. 「同意，另外……」刷新右侧：`use-studio.ts` 的 afterChat 改了。kind 不是 edit/accepted、但带回了 blueprint_id 时，当作改过：重新拉一次视图，已发布的系统照常推到 CUBE，resume_stage 有值就拉起流水线；kind 是 proposal 时保留选中范围，照常显示新方案卡。追加那件事要追问（needs_clarification）时，方案落下的那一版也照样刷新和推送。
2. 追加那句话重复出现：`thread.ts` 新增 isFollowUpEcho，并在 buildThread 里接上。同一回合里后台补记的一条用户消息（带 turn_id、没附件），只要它的文字被包含在上一条用户原话里，就不显示。控制器先记的那条没有回合号，所以用它后面第一条 AI 消息的回合号来认领；这样用户换一个回合真的再说一遍同样的话，照样显示。后端没改。
3. ADOPT：`StudioSender::ADOPT` 原来就认「都行 / 你看着办 / 随便」，这次补了「都好 / 你看着来 / 听你的」，新增 tests/Unit/StudioSenderAdoptTest.php。注意：这个 ADOPT 只管需求追问卡片（clarify 阶段）。方案阶段「同意」靠的是 ChatService::ACCEPT_BODY / ACCEPT_CORE（B 组文件），那里还没认「都行 / 你看着办 / 随便 / 听你的」，C 组没动，请 B 组补。
4. 「……可以吗？」按钮：thread.ts 新增 asksToConfirm 和 CONFIRM_REPLIES。ai-message.vue 里，对话最后一条 AI 回答、而且不在直播中时，如果最后一句以「可以吗 / 行吗 / 对吗？」结尾，下面显示【可以】【不对】；点了等于用户自己发出这两个字（chat-panel.vue 的 onQuickReply，不带附件）。B 组如果希望否定说成「不是」，改 CONFIRM_REPLIES 一处就行。
5. 服务端（TurnStream）思考去重：按协调要求暂不做。
- 测试：StudioSenderAdoptTest + StudioChatTest 共 26 个通过；前端 node 测试 34 个通过（新加 3 个）；eslint 在改动的文件里没有新增错误（thread.ts 那个箭头函数的复杂度原来就超标，这次只加了 1；chat-panel 的 no-void 没有增加）；vite build 见本节末尾。

## 9 第三轮（接 A 组交接第 5 节，2026-12-17）

1. 破坏性改动的待确认卡片：GenerationPresenter::proposal 新增 `kind`，取 analysis_json.kind，默认 plan。proposal-card.vue 遇到 `confirm_destructive` 时，标题改成「这样改会丢掉一些内容，先跟你确认」。正文就是 A 组用业务话写的「会丢掉什么」（已经过 PlainReply）；条目前加一句「改完以后是这样：」；按钮是【可以】（同意执行）和【不要】（不改）。
2. describe-ops.ts 的两套说法（普通说法 / 技术说法）补齐了：insert_node 带 position=first（最前面加了一步审批）、move_node（调整了审批的先后顺序）、set_node_fields（这一步审批能填 N 项、看不到 M 项。op 里只有字段 id，所以只说个数）、set_node_rollback（没弄好可以退回上一步 / 前面任意一步重做）、convert_to_flow（改成了要审批的单据）、add_field 带 parentFieldId（明细里加了一列「X」）。
3. 流程画布：AI 写入的 fields 和 rollback 按钮，格式和设计器一致，normalizeFlowNodes 原样保留，点节点后的右侧面板本来就能显示。这次又在 flow-canvas.vue 画布上方给每一步加了一行标签，如「区域经理分派」能填 2 项、看不到 1 项、可以退回重做，点标签就选中那一步。面板里的叫法也改成了业务话：能填 / 只能看 / 看不到、退回上一步。没改设计器自己的 flow-chain（不在 C 组范围）。注意：A 组的 set_node_rollback 在节点原来没有 buttons 时，只会写进一个 rollback 按钮，面板里就只列这一个；同意 / 拒绝是否需要一起补上，请 A 组确认。
4. 「可以撤回」按钮：thread.ts 新增 offersUndo 和 quickReplies。对话最后一条回答末尾提到「可以撤回」或「撤回这次改动」、而这条消息自己没带撤回链接（没有 blueprint_id）时，下面显示【撤回】，点了发出「撤回」。「最近没有可以撤回的改动」不显示。「撤回」能不能真的路由到 ModifyService::undoLastChange，要看 B 组（A 组交接第 4 节第 2 条）。
5. TurnStream：A 组交接写的是「本组没有改 TurnStream」，但协调说要等 A 组确认，所以这次仍然没做。
- 测试：前端 node 测试 36 个通过（新加 A 组操作说法和快捷回话两组）；改动文件 eslint 没有新错（flow-canvas 新写的代码已去掉 continue）；后端 StudioSenderAdopt、PlainReply、PlatformFacts、StudioChat、ProposalService 共 48 个通过。vue-tsc 和 vite build 结果见下一行。
- vue-tsc：views/ai-studio 下没有类型错误；vite build（隔离目录 CSAYFE）：EXIT=0，构建成功。

## 10 第四轮：服务端思考去重（A 组确认没碰 TurnStream 之后，2026-12-17）

- `TurnStream::pushThinking` 新增 dedupeParagraphs，按 scope 分段。新的一段开头只要还是本回合前面某段的开头（比较时不管空白和标点），就先不发，写出不一样的内容后连同压着的部分一起放出去；一直对得上到这段结束，就整段不发。推给前端的增量和落库的思考都只有一遍。不同专家（scope）各管各的，不互相去重。系统写的整段思考（thinking()）也会经过这一步。换了进程接着写同一回合（resume）时，已经落库的段落也算见过，不会再出第二遍。
- 已知局限：段与段之间的空行如果被模型拆在两个 chunk 里（先来一个 "\n"，后来一个 "\n"），这一处认不出分段；前端的 dedupeThinking 继续保留做兜底。
- 重连不重发：`TurnController::stream` 每帧带 `id: <事件号>`，重连时取 `after` 和 `Last-Event-ID` 里较大的那个。前端用的是 fetch，自己带 after 游标，原来就不会重发；这次补的是代理或浏览器自动重连（只带 Last-Event-ID）的情况。前端解析器本来就忽略 id 行，前端没改。
- 新增 tests/Feature/TurnThinkingDedupeTest.php（5 个），TurnStreamTest、StreamLimitTest 都通过。后端全量结果见下一行。
- 后端全量（按当前工作区重新同步 app/tests/resources/config/database/routes/bootstrap 后再跑）：1847 个，2 个 Errors + 4 个 Failures，都在 RequirementsTest，6 个都是原来基线就有的失败，没有新增。上一轮的 AiActionsTest、XiaobaiRouting S10-10，以及 A 组的 5 个，这次都通过了。

## 11 第五轮：开发服复测的两处问题（product/cube-ai-design/修复后复测-20261217.md，2026-12-17）

### 11.1 资料库过时条目：只在生成层修，资料库原文没动

`PlatformFacts` 新增 `studio($id)` / `studioView()`。工作台里用到的条目都先过这一层，`line()`、`primer()`、`block()`、`howTo()` 全走它；`find()` 仍然返回资料库原文（B 组 XiaobaiChatTest 在用）。

| 第 3 节编号 | 条目 | 生成层怎么处理 | 代码出处 |
|---|---|---|---|
| 1、2 | data.publish-form | 整段替换 summary、steps、nav：入口是「AI 系统设置 → 系统卡片 → 表单权限」；发布默认「全员 · 添加并管理本人数据」；店长设「添加并管理本部门数据」（门店先建成部门）；区域经理和老板设「全部数据」 | ai-system/components/form-permissions-dialog.vue:26-30、55-58、330；ai-system/index.vue:425-431 |
| 1 | data.open-system | 替换 summary、steps、nav：「AI 系统设置 → 可见成员 / 表单权限」 | ai-system/index.vue:425-431 |
| 7 | integration.scheduled-jobs、datafactory.realtime | 替换 alternatives：按月、按门店出数在对话里让 AI 加统计报表；「AI 系统设置」里没有统计设置 | ModifyOps::ALLOWED 有 regenerate_data_flow；卡片按钮见 ai-system/index.vue:425-445 |
| 8、9 | billing.pay-methods、billing.alipay-wechat、market.pay-methods、partner.delegate-data-visibility | `UNVERIFIED`：工作台里不检索、不引用 | 出处文件不存在 / 行号越界 |
| 3 | data.publish-form「仅添加数据」 | 界面说法和代码一致，不用改 | — |
| 4、5、6 | PlatformPrimer、CapabilityCatalog、message.date-remind | 前几轮已经按资料库改过；date-remind 本身和代码一致 | — |

其余条目通用处理：资料库共有 182 条企业侧条目写了「CUBE系统设置 / 栏目配置 / 发布表单 → 内部权限」，这些是手工搭的系统的入口，AI 生成的系统在那里是隐藏的。在工作台里，权限那几步一律换成「在 AI 系统设置的系统卡片上点表单权限设置」，搭建那几步换成「AI 生成的系统不能手工改结构，回 AI 工作台用对话改」（依据资料库 ai.ai-system-manual-edit 和卡片代码）；入口里的「CUBE系统设置」去掉，补上「AI 系统设置」；替代办法里提到 CUBE系统设置 的那几条去掉。

primer 新增一段 `STUDIO_ENTRANCES`：写明卡片上只有「可见成员 / 表单权限 / 打开工作台 / AI问数 / 产品编辑」这几个按钮，不要编出「AI 系统设置」里没有的设置（复测 R3）。

留给以后改资料库：上表 7 条，加上这 182 条的 AI 系统入口说明。资料库改好后，删掉 STUDIO_OVERRIDES、UNVERIFIED 里对应的条目和通用替换。

关于 R4 的「兜底段」：那段文字不是资料库直接给出的，来自 A 组的 `CapabilityGaps.php:114`（写死的文案）。当前工作区里 A 组已经改成「AI 系统设置 → 表单权限，店长设本部门数据」，和 C 组的覆盖说法一致。还有几处没核实：同一个文件里 FORMULA、UNIQUE、VALIDATE 三条让用户去「表单设计器」，但资料库 ai.ai-system-manual-edit 写的是「AI 生成的系统不能用表单设计器」。数据校验能不能在 AI 生成的系统上配置，C 组没核实，请 A 组确认。

### 11.2 界面名不改写

`PlainReply::UI_NAMES` 列了前端写死的界面名（表单日期提醒、表单权限、发布表单、表单设计器、审批流设置、流程设计、消息推送设置、AI 系统设置、字段唯一、字段属性、审核节点、栏目配置、新建仪表盘等），再加上 `PlatformFacts::uiNames()` 从资料库自动收集的叫法（nav 菜单名，以及步骤、摘要、替代办法里用「」括起来的按钮和选项名）。凡是含技术词的界面名都照原样保留：在 strtr 里映射成它自己，按最长优先匹配，所以整个名字都保住。用户话里提到界面名，不再算他说过技术词。

### 11.3 状态行「还需要您说得更具体一点」

这句写在 `TurnNarrator::chatDoneStatus`（Turn 目录），不在 GenerationPresenter 里。B 组已经在 `ChatService` 里返回 status_hint（cannot / explained / own_up / undone 等），RunChatJob 按 hint 选择说法；复测的时候这些改动应该还没上线。C 组没有改。

- 新增和修改的测试（PlatformFactsTest）：只给 AI 系统入口（3 句话）；605 条里没有一条把人带去 CUBE系统设置；每月出数指向对话；没核实的条目不引用；界面名在改写后保留。PlatformFactsTest + PlainReplyTest 共 18 个通过。后端全量结果见下一行。
- 后端全量（按当前工作区重新同步）：1858 个，2 个 Errors + 4 个 Failures，6 个都在 RequirementsTest，是原来基线就有的，没有新增。
- 接 A 组反馈：`STUDIO_NOTES['form.field-permission']` 改成「审批每一步能填、只能看、看不到哪几项，可以直接在对话里跟 AI 说」，谁能看哪些单子仍指向「AI 系统设置 → 系统卡片 → 表单权限」，和 A 组 CapabilityGaps 的兜底段一致。PlatformFactsTest 里要求出现「【AI 工作台补充】」的断言已经去掉（data.publish-form 改成整段覆盖了，不再追加这段），另外新增一个用例检查这条说明。这次改完单独跑了 PlatformFacts、PlainReply、ExecutionTruth、XiaobaiChat、ExpertTeam、OutlinePhase，共 144 个，全部通过。

## 12 第六轮：只读核实 A 组留下的两个入口（2026-12-17）

结论：对 AI 生成、**已发布**的系统，两个入口都能选到、都能用，生成层没有改写，只补了一个用例防止误伤（PlatformFactsTest::test_message_push_and_qr_code_entrances_stay_as_the_library_says）。

1. 到期提醒（「基础设置 → 消息推送设置」）：
   - 选系统用的是 `getSystemConfigList()` → `fetchSystemAppList()` → `GET /api/v1/system-apps`（upstream/vueweb/src/views/message-service/push-setting/push-message/add-dialog.vue:713-714、service/mock/system-config.ts:15-17、service/api/system-app.ts:62-71）。company-service 的 `SystemAppsController::index` 列出企业下全部系统，不做过滤。
   - AI 系统只在 `GET /api/v1/system-apps/designable` 这一个接口上被隐藏（overlay/newcube/backend/app/Http/Middleware/HideAiManagedSystemApps.php:24，注释写明运行态列表、菜单、表单渲染都不动），所以消息推送里能选到 AI 系统和它的单据。
   - 日期项：提醒只认格式不是「YYYY-MM」的 date / date_time 项（add-dialog.vue:531-539）。AI 生成的日期项默认格式是「YYYY-MM-DD」（ai-service/app/Domain/Generation/Contract/FieldDefaults.php:57、72），能选。
   - 企业端菜单整理（jdy2_enterprise_menu.php）只隐藏官网菜单，没有隐藏消息推送或二维码设置。
2. 扫码填报（「基础设置 → 二维码设置」）：
   - qrstudio 选系统走 `GET /api/v1/system-apps/accessible`，选表单走 `/system-apps/{id}/columns/visible-tree`（upstream/qrstudio/backend/.../CubeSystemAppClient.java:48-59、129-139，CubeSystemService.java:72、501），都不在隐藏名单里。
   - 前提：配二维码的人得能访问这套系统，也就是在「AI 系统设置」卡片的「可见成员」里；单据要已发布（AI 发布时默认全员可用）。
   - **未核实**：study/13 记过一条，服务器的移动端 H5 地址（JDY2_QR_H5_ORIGIN / PATH）没配，入口码扫开后会落到「移动 H5 地址未配置」。这是部署配置问题，不是代码问题，当前开发服和生产是否已经配上没查（只读核实，没上服务器看配置）。
