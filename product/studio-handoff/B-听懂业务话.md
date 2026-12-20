# B 组 · 让 AI 工作台听懂小白的业务话：交接单（2026-12-17）

依据：product/41-AI对话产品化方案.md 第 2、4 节；product/cube-ai-design/小白提问测试集.json（99 句）；小白实测结果-20261217.md。
约束执行：没动 git；没调真实模型；没部署；没碰 upstream/、hardsys；测试都在开发服 `/srv/jdy-work/XBB/` 里用 jdy-safe-run 跑。工作区里别人未提交的改动没有回退；ChatService 里附件「指代不清只问一句」的逻辑原样保留。

## 1 统计对比（同一份 99 句，没点选任何东西）

规则层（`tests/Unit/Xiaobai/XiaobaiRoutingTest.php`，不调模型，直接看 IntentRouter 的判定）：

| 去向 | 修前 | 修后 |
|---|---|---|
| 一轮处理（直接进修改 / 答对 / 认成改数据；理想去向本来就允许出方案的也算） | 24 | 88 |
| 先猜一个、带推荐改法确认一句 | 0 | 11 |
| 反问（「先在右边点一下」） | 11 | 0 |
| 绕去出方案 | 60 | 0 |
| 走偏（当提问、当改数据、误判成挪位置） | 4 | 0 |
| 规则判成：出方案 / 直接改 / 反问（修后是先猜再确认）/ 提问 / 数据 / 表态 | 78 / 4 / 11 / 5 / 1 / – | 2 / 81 / 11 / 2 / 2 / 1 |
| 规则有把握、不再多调一次模型 | 0 | 12 |

- 修后还出方案的 2 句：「收费的要先跟业主说好价钱」「通过了自动变成员工」，测试集的理想去向本来就允许出方案。
- 81 句直接改里，有 22 句是平台对话里暂时做不到的（到期提醒、谁只能看哪些数据、每月统计、重复提示、校验、夜间派单、扫码填报）。规则只负责把它们送到修改那一步，那一步的提示词要求如实说做不到并给替代办法，**这 22 句能不能一轮说清楚，取决于 A 组的执行和回复**。
- 「先猜再确认」的 11 句是 S10 那类连业务都不说的话（「不好用」「还是不对」「太乱了」），回复都是一句业务话加一个推荐改法，例如：「是刚才那一步（整改单的『整改照片』以后不拍就交不了）不对吧？我建议先把这一处改回原来的样子……先改回去，可以吗？」

模型层（`tests/Unit/Xiaobai/XiaobaiModelLayerTest.php`，假模型扮演实测里最差的分类：每句都回「能说得具体一点吗？比如是哪张表单、哪个字段。」）：

| 结果 | 修前 | 修后 |
|---|---|---|
| 技术反问原样到了用户眼前 | 99 | 0 |
| 换成先猜再确认 | 0 | 17 |
| 照样进修改 / 回答（话里有明确改法的，不让模型空问） | 0 | 82（其中 12 句规则有把握，根本没调模型） |

## 2 改了什么

### 2.1 意图识别（ai-service/app/Domain/Generation/Chat/IntentRouter.php）
- 新增 `BUSINESS_SAYINGS`：方案 4.2 的 22 条业务说法，按改动类型分组（只能选、必须拍、谁提的就是谁、写很多字、老板先看、多一个人点头、先分派后整改、过期提醒、只看自己店、打出来、改叫、记退货的地方、统计……）。认出任何一条就算「要改」，走直接改；类型写进 reason，日志里看得出是哪条认出来的。
- `GAPS`：平台对话里暂时做不到的几类（remind、visibility、report、unique、validate、schedule、channel）。照样走直接改，但把握压在 0.9 以下，reason 里写「要如实说」。
- 「提前」从改动动词里拿掉，「提前一个月告诉我」认成提醒，不再当挪位置。
- 出方案的信号只留真正的大调整（模块、一套、管起来、我们企业、实际情况、不符合、完善、整套……）。去掉了流程、关联、负责人、人员、角色、业务、按金额、分级、栏目这些词；句子长不再一律出方案。
- 问句和要求分开（`asksQuestion`）：句首「能不能 / 可不可以」、句尾不带「吗」的是要求；句尾带「吗」或问「是什么 / 怎么用 / 在哪」的是提问；「每个月看看花了多少」是要统计，不是提问。
- 笼统的话、6 个字以内的话：不再回「先在右边点一下」。`guessReply` 按「上一轮刚改的 → 话里提到的单据 → 第一张单据」先猜一个，带推荐改法问一句「可以吗」；完全猜不到时问一句业务话，附 2 张单据的名字。
- 他对我们的猜测回「可以」「对，改吧」：`answersOurGuess` 直接判成改（0.9），修改那一步从对话里读推荐的改法。
- 「行吧先这样」而桌上没有方案：新的 `Intent::ACK`，回一句「好的，就先这样」，不调模型。
- 规则有把握（点到了已有的名字、一句一件事、不是做不到的那几类、系统没发布、不是「把某某的某某改成」这种可能是改数据的句式）时给 0.9，不再多问一次模型。
- 模型那条路的保险：模型回「反问」，可话里已经有明确改法（规则认出了业务说法）→ 改判直接改，由修改那一步先猜；模型的反问里带「表单 / 字段 / 控件 / 右边 / 节点 / 审批流」→ 换成 `guessReply`。
- 改数据：「上礼拜那几张单子金额都填错了」认成改已录入的数据（已发布的系统）。

### 2.2 方案卡还在时的表态（ai-service/app/Domain/Generation/Chat/ChatService.php）
- `answerToProposal`：整句都是点头的话就算同意，不再限 8 个字、不再要求以「同意 / 可以」开头。「行吧先这样」「不是说行了吗，你直接弄啊」「可以就这么办吧」「就按你说的来」都算同意，不调模型、不出新一版。「行政部也要审批」「可以再加一张表」「取消必填」「行，但是审批要改成两级」仍是对方案的意见。
- 「同意 + 另外 / 还有 / 顺便……」：先落方案，再把追加的那句按新的一句话走意图分流（`thenFollowUp`）。方案没落成时不接着办，回复里告诉他那件事还没办。返回的 payload：kind 是追加那件事的结果，`accepted` 键里是落方案的结果，`blueprint_id / version` 追加那件事没出版本时用方案落的那版。
- 「算了」「不要了」「算了吧」「先不改了」「那就算了」：放弃。
- 意图为 ACK 时回一句话，payload 的 kind 用 `question`（前端已有的类型）。
- 直接提问（`answerUserPrompt`）接上了 C 组的 `PlatformFacts::block`：「能不能到期提醒」这类问题带着资料库里相关的能力说明和「做不到时怎么说」的规则去答；回答的系统提示词也改成「平台能不能做以能力说明为准」。测试：`XiaobaiChatTest::test_a_question_about_reminders_is_answered_from_the_knowledge_base`。
- 问句判断里，句尾带「吗」但有改动说法的（「能把金额改成必填吗」）算要求；只是「太多了 / 太累」这类抱怨加「能一次导进去吗」仍是提问。

### 2.3 兜底抽取（ai-service/app/Domain/Requirements/RequirementParser.php）
- 「只能选」「让他们选」「别让他们打字 / 手打 / 乱写」「固定那几种」「就那几个」「别那么多」→ select；「能选好几个」→ 多选。
- 「必须拍」「必须传」「不拍交不了」→ 必填。「太长了填不完」「要能写很多字」→ 多行文本。「谁提的就是谁」→ 默认当前人。
- 「候选人」里的「选人」不再认成选人控件。
- 「请假那个类型」「事由那个」「巡检的时候店名」：去掉「那个」「…的时候」，取出真正的名字。「他们 / 大家 / 人」不当字段名。
- 「拍照那个要必须拍」「附件必须传」只说了类别：已知填写项里这一类只有一个就绑上它（附件必须传 → 合同附件）；有好几个（现场照片、整改照片）就不替模型拍板，作为「没绑定的要求」带着「图片 + 必填」交给修改那一步去猜。

### 2.4 提示词
- IntentPrompt：quick_edit 的例子换成小白的话；出方案只留大调整，明说不因句子长、「流程 / 关联 / 负责人」出方案；clarify 的 reply 必须先猜一个、带推荐改法，不出现技术词、不让去右边点；「提前一个月告诉我」是提醒；回「可以」是同意上一句的推荐。
- ModifyPrompt：第 3 条从「不要瞎猜……才反问一句」改成按四步顺序先猜；只有两三项都说得通、或会丢数据时才问，问也带猜测和推荐改法；新增 3.1 业务话 → 改动的对照，没给选项就按已有内容或行业推荐一组，绝不留「选项1/2/3」；「改不了的」一节加上提醒、可见范围、统计、重复提示、普通单据转审批，要求 ops 为空、老实说、不能用手填项冒充。
- ProposalPrompt：问题最多 2 个、只问业务；拿不准的先猜、写进假设；analysis / summary 用业务话；做不到的如实说，不能在 summary 里写「已加自动提醒」。示例换成业务话。
- ClarifyPrompt / ExpertClarifyPrompt：客户说了「就两张表」「只要某某和某某」，只把点名的标推荐。ClarifyReviewPrompt：说过「都按推荐来」不再追问；追问只问业务。

### 2.5 建系统阶段（ai-service/app/Domain/Generation/Stages/ClarifyService.php）
- 「都按推荐来」：`submitAnswers(adopted=true)` 在蓝图上记 `adopted_all`，随后的需求复核直接放行，不调模型、不出追问卡。实测里第 3 步那张追问卡不会再出现。
- 「就两张表：巡检记录和整改单」：`onlyWhatTheyNamed` 只勾名字对得上的模块，其余照样列出但不勾、不标推荐；没点名字时按推荐顺序只勾前 N 个。`wantsOnlyAFew` 认「就两张表」「两张表就够了」，并放宽到 3 张。

## 3 需要别的组配合

A 组（ModifyService / ModifyOps / BlueprintPatcher / 执行和自检）：
1. 22 句「平台暂时做不到」现在都会走到修改那一步。提示词要求 ops 为空、如实说，但要靠执行侧兜住：模型硬加一个手填项冒充「自动提醒 / 自动统计」时要拦（实测第 3a、10a 句）。
2. 程序代改（模型反问时程序按硬要求直接改）时，选择项没有选项的不能落「选项1 / 2 / 3」，要么按行业推荐一组，要么先确认。现在兜底能从「只能选」「固定那几种」抽出 select 了，这条会更常被触发。
3. `RequirementEnforcer::ACCEPTS['select']` 只收 select。方案 4.2 第 1 条说选项 5 个以内平铺（radio）更好，建议 select 也收 radio，否则模型做了 radio 会被程序改回下拉。
4. 没绑定的要求现在会带 `required`（「拍照那个要必须拍」→ 图片 + 必填，未绑定）。RequirementService 请模型补绑定时，建议把 required 一起用上。
5. ModifyService.php:395 附近的兜底反问文案还是技术口径（「哪张表单、哪个字段」），请改成先猜一个、带推荐改法。
6. ~~「改错了」回「可以」走修改那一步~~ 已改为按版本撤回（见第 6 节）。
7. ProposalService 代码里仍允许 3 个问题，提示词改成了最多 2 个；如要硬限，在 ProposalService 里截。

C 组（前端、StudioSender、KnowledgePack、GenericMode）：
1. 「同意 + 追加」的返回：kind 是追加那件事的结果（edit / proposal / clarify / question），`accepted` 键里是落方案的结果。只要 `blueprint_id` 不为空就请刷新右侧；kind 是 proposal 时照常摆新方案卡。
2. 「同意 + 追加」时，追加那句会作为一条新的用户消息记进对话（例如只剩「整改完了要有人去复查……」），和用户原话各占一条。如果介意，前端可以把这条隐藏，或者后端加一个「不重复记」的开关（ModifyService / ProposalService 的 recordUserSay）。
3. StudioSender::ADOPT 认「都按推荐来吧」「就按你推荐的来」，没认「都行」「你看着办」「随便」「听你的」，建议补上。
4. ACK 返回 kind=question，前端按普通回答显示即可。
5. 已按 C 组请求在 `ChatService::answerUserPrompt` 接上 `PlatformFacts::block`。C-说人话.md 第 115 行那条可以标成已完成。
6. 先猜再确认的回复以「……可以吗？」结尾，可以考虑在这类回复下面摆【对，改吧】【不是这一项】两个按钮，点按钮等于发「可以」/「不是」。

## 4 测试

新增：
- `ai-service/tests/Fixtures/xiaobai/cases.json`：测试集 99 句，加上每句的理想去向（ideal）、单据名和已知名字。
- `ai-service/tests/Unit/Xiaobai/XiaobaiRoutingTest.php`：规则层，数据驱动 99 句，跑完在 STDERR 打统计。
- `ai-service/tests/Unit/Xiaobai/XiaobaiModelLayerTest.php`：模型层，假模型每句都技术反问，看最后给用户的是什么。
- `ai-service/tests/Unit/Xiaobai/XiaobaiSayingsTest.php`：兜底抽取 11 例、问句和要求 12 例、「提前」、先猜再确认、模型反问被换掉、回「可以」直接改、ACK、方案卡表态 25 例、「就两张表」。
- `ai-service/tests/Feature/XiaobaiChatTest.php`：方案卡还在时「行吧先这样」「不是说行了吗，你直接弄啊」「可以就这么办吧」都算同意、不再调模型；「可以就这么办吧，另外……」先落方案再改；「算了吧」放弃；没有方案时「行吧先这样」不调模型。

修前修后都用同一份测试跑：修前把测试拷进改动前的代码快照（`/srv/jdy-work/XBB/before`）跑，修后在 `/srv/jdy-work/XBB/after` 跑。

全量（开发服 `/srv/jdy-work/XBB`，jdy-safe-run，sqlite 内存库）：
- 对照组 base2 = 当时的整个工作区，只把我改的 11 个文件换回改动前的快照、去掉我新加的测试：1540 个，失败 9、错误 2。
- 修后 after = 当时的整个工作区：1794 个，失败 9、错误 2。**失败清单和对照组完全一样，没有新增失败。**
- 这 11 个都不是 B 组的文件引起的：RequirementsTest 6 个、ExpertDataFlowTest 4 个、ModifyAtOutlineTest 1 个，都落在 ModifyService / 需求核对 / 数据流那边，是别的组正在改的。我刚开工时拍的快照里只有 RequirementsTest 那 6 个失败。
- 之后又改了两处小地方（问句判断、接 PlatformFacts），相关的 Xiaobai、IntentRouter、Requirements、ProposalService、StudioChat、AiActions、Clarify*、ExpertClarify、PlatformFacts 测试都重跑通过；最后一次全量见第 5 节。

## 5 最后一次全量
同步最新工作区后（含问句判断、接 PlatformFacts 两处）再跑一次：1798 个，失败 4、错误 2，全是 RequirementsTest 那 6 个，和刚开工时的快照完全一样，也都在对照组的失败清单里。ExpertDataFlowTest、ModifyAtOutlineTest 这次通过了，应该是别的组已经修好。**B 组没有新增失败。**

## 6 接 A 组（A-执行真实性.md 第 4 节），2026-12-17 追加

1. **破坏性改动先确认**（`ChatService::quickEdit`）：`ModifyService::modify()` 返回了 `proposal` 时，kind 给 `proposal`（状态行「方案已拟好，请您确认」），带上 `proposal` 和 `confirm_losses`，`needs_clarification=false`。之后走现有的方案卡分支：「可以」「行吧先这样」「可以就这么办吧」都执行（不再调模型）；「不要」「算了」放弃，系统不动。
2. **撤回**：新增 `Intent::UNDO`（只由规则给，把握 0.95，不调模型）。`IntentRouter::wantsUndo` 认「撤回 / 撤销 / 改回去 / 改回来 / 退回上一步 / 回到刚才 / 还原 / 改错了，恢复」，30 字以内。说功能或在问的不算：「能撤回吗」「让他们能撤回」「撤回按钮」「不合格退回整改人」。`ChatService::undo` 调 `ModifyService::undoLastChange`。撤回成功时 kind=`edit`，`intent.reverted=true`，`blueprint_id` 和 `version` 是撤回后那一版。没有可撤回的改动时 kind=`question`，回「最近没有可以撤回的改动。」
3. **「不对 / 改错了」**：判成 clarify 时，回复换成 `LastChange::acknowledge` 那句，后面接「要我现在直接撤回吗？」。用户回「可以」就走撤回，不交给模型重改。判成 question 时，把那句加在回答前面。`IntentRouter::guessReply` 里「刚才那一步」的说法也改成了「先撤回」。
4. **ModifyPrompt**：
   - 「普通表单不能配审批流」改成：没发布时用 `convert_to_flow`；已发布时照实说做不到，替代办法是新建一张要审批的单据，老单据留着查历史。
   - 「改不了的东西」里只留「已发布系统里转审批」。
   - 业务话对照里补上：先分派后整改 → `insert_node position=first` / `move_node`；这一步要填 X → `set_node_fields`，不写进步骤名；打回重弄 → `set_node_rollback`；批的人太多 → `remove_node` / `update_node_approver`，不用 `set_pattern`。
   - 补了一句：选择项必须带真实选项；不能用手填表冒充统计，也不能加「已提醒」冒充提醒。
   - `ModifyPrompt::user` 在 context 带 `published` 时会写明发布状态。现在 `ModifyService::context` 没带这个键，提示词是按两种情况分开写的。**请 A 组在 context 里加 `'published' => $session->phaseOrDerived()->isPublished()`**，模型就能直接知道。
5. **ProposalPrompt**：方案条目要和 ops 一一对应，做不到的不写成条目，只在 analysis 里说；「批的人太多了」用 `remove_node` / `update_node_approver`；「先分派后整改」用 `insert_node position=first`。
6. **请 A 组确认**：已发布系统在对话里撤回后，租户库要不要同步，由谁来触发。`SessionService::revertTo` 的注释写的是由调用方触发差异同步，`undoLastChange` 里没有做。
7. ChatService 里「答不上来」的兜底文案改成了业务话，不再叫人去点右边。

测试：新增 `ai-service/tests/Feature/XiaobaiConfirmUndoTest.php`，7 个用例：
- 确认卡当场摆出来
- 三种口头同意都会执行
- 「不要」放弃
- 撤回说法的正例和反例
- 撤回不调模型
- 没东西可撤回
- 「不对」后先认错，回「可以」撤回

结果：
- 99 句统计不变：规则层一轮处理 88 / 先猜再确认 11 / 反问 0 / 绕去出方案 0 / 走偏 0；模型层技术反问到用户 0。
- 相关测试全过：Xiaobai×5、IntentRouter、Intent、ModifyScope、AiActions、ChatTurn、ExecutionTruth、ModifyAtOutline、ProposalService、StudioChat。
- 全量：1854 个，失败 4、错误 2，仍是 RequirementsTest 那 6 个，和对照组 base2 比没有新增失败。

## 7 第二轮（回应 A-执行真实性.md 第 7 节 + 协调追加），2026-12-17

1. **已发布系统撤回前的确认**：
   - `undoLastChange` 返回 `needs_confirm` 时，对话返回 kind=`question`，并带 `intent.needs_confirm=true`，系统不动。
   - 新增 `IntentRouter::askedToConfirmUndo`：上一条 AI 话里有「确定撤回」时：
     - 用户回「可以 / 确定 / 行 / 好」（以及所有算同意的说法）→ `UNDO`，真撤，不调模型。
     - 用户回「不要 / 算了 / 不撤了」→ `ACK`，回「好的，不撤了，系统保持现在的样子。」
   - 「确定撤回」本身 `wantsUndo` 就认得。
2. **ACCEPT_BODY 补了这些说法**：确定 / 确认 / 都行 / 都好 / 你看着办 / 你看着来 / 随便 / 听你的。
   - 「都行，另外……」「你看着办吧，还有……」仍按「同意 + 追加」处理。
   - 「随便填几个选项」「听你的，但是金额要必填」不算同意。
   - REJECT_BODY 补了「不撤了」。
3. **新增用例**：
   - XiaobaiConfirmUndoTest 增加 2 个：
     - 已发布撤回时回「可以 / 确定 / 行 / 好」，真撤，不调模型。
     - 回「不要 / 算了 / 不撤了」，什么都不动。
   - XiaobaiSayingsTest 的表态数据加了 15 条。
   - XiaobaiChatTest 的口头同意加了 6 种说法。
4. **全量**：12-17 12:40，同步当前工作区到 `/srv/jdy-work/XBB/after` 后跑。
   - 1874 个用例，失败 4、错误 2，仍是 RequirementsTest 那 6 个，没有新增失败。
   - 99 句统计不变。
5. **和 A 组 1825 个的差异**：
   - 现在 `XBB/after` 和 `SA/new` 的 `app/`、`tests/` 逐文件比对，只差我刚加数据行的 XiaobaiSayingsTest。
   - A 组那次全量（new4.log）在 00:37 跑完，当时还没有我后来加的 XiaobaiConfirmUndoTest 和新增的数据行。所以差异来自两边拿工作区快照的时间不同，不是代码不一样。

## 8 开发服复测缺陷（修复后复测-20261217.md 第 0 节第 1、3 条），2026-12-17

1. **「要我现在直接撤回吗？」回「可以」没撤回**：核实了复测方的推断。
   - 回合的状态行和思考过程（TurnStream 写的 `kind=status/thinking`，role=system，is_conversation=true）都进了 `ModifyService::historyText`，前缀是「AI：」。
   - 本回合的状态行排在用户这句话后面，`ourGuess` 只看最近一行 AI，看到的是「正在分析您的修改意见」。
   - 修法：**不改 ModifyService**。在 IntentRouter 新增 `lastAiReply()`：
     - 把历史按「用户：/AI：」拼回整条消息（多行的回复算一条）。
     - 先定位用户这句话，只看它前面的内容。
     - 再跳过状态行：TurnNarrator 里的固定说法、各种收尾状态、「正在……」。
   - `ourGuess`（同意我们的推荐）和 `askedToConfirmUndo`（撤回前确认）都改用它；`recentChange` 也会跳过状态行。
   - 建议 A 组择机让 `historyText` 只取正文（排除 `kind in (status, thinking)`），这样修改和出方案的提示词里也不会混进状态行和思考。这条不急，B 组这边已经不依赖它。
2. **状态行按回复类型写**：
   - 「还需要您说得更具体一点」来自 `TurnNarrator::chatDoneStatus`，由 `RunChatJob` 调用，不在 C 组的 GenerationPresenter 里。
   - 改法：ChatService 的返回值多带一个 `status_hint`。`chatDoneStatus($kind, $hint = '')` 先看 hint，再看 kind，原有的 kind 说法不变。`RunChatJob` 那一行改成把 hint 传进去。这两个是共用文件，只做了增量改动。
   - 各类 hint 对应的状态行：

     | hint | 什么时候 | 状态行 |
     | --- | --- | --- |
     | `cannot` | 回复里说做不了 / 配不了 / 不支持，或规则判成平台做不到且回复没在问 | 这一项对话里还做不了，已说明替代办法 |
     | `own_up` | 认是上一步改的 | 已说明上一步改了什么，等您决定要不要撤回 |
     | `explained` | 没改，回复里也没在问 | 已说明 |
     | `undone` | 撤回成功 | 已撤回上一步的改动 |
     | `undo_confirm` | 撤回前确认 | 撤回前请您确认 |
     | `nothing_to_undo` | 没东西可撤回 | 最近没有可以撤回的改动 |

   - 只有真在问（先猜再确认）时，状态行才保持「还需要您说得更具体一点」。
3. **用例**：XiaobaiConfirmUndoTest 加了 2 个。
   - 第一个：对话历史里夹着本回合和上一回合的状态行，回「可以」仍然撤回，不调模型，状态行写的是对的。
   - 第二个：逐项核对 `clarifyHint` 和 `chatDoneStatus` 的说法。
   - 测试里的辅助方法原来叫 `status()`，和 PHPUnit 的 `TestCase::status()` 重名，文件一加载就致命报错，已改名为 `statusLine()`。
4. **开发服隔离目录**：原来的 `/srv/jdy-work/XBB` 已经被清掉了，按 product/36 重建了 `/srv/jdy-work/XBB/after`。vendor 取自 XA-fujian，packages 从本地同步。对照清单用的是本地保存的那份 base2 失败清单。
5. **全量**：12-17 跑完，用当时的整个工作区，在 `/srv/jdy-work/XBB/after` 用 jdy-safe-run 跑。没有致命报错，全部跑完。
   - 1890 个用例，失败 4、错误 2，仍是 RequirementsTest 那 6 个，没有新增失败。
   - 99 句统计不变：一轮处理 88 / 先猜再确认 11 / 反问 0 / 绕去出方案 0 / 走偏 0；模型层技术反问到用户 0。
