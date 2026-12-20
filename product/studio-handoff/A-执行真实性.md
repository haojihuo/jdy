# A 组交接单 · 执行真实性（「说改好了其实没改」「改错了还说没问题」）

日期：2026-12-17。依据：`cube-ai-design/小白实测结果-20261217.md`（假完成 6 次、改错 5 次）、`41-AI对话产品化方案.md` 第 2、4 节。
约束执行情况：没动 git；没改 upstream/、hardsys；没调用真实模型；没部署。测试只在开发服 `/srv/jdy-work/SA/` 隔离目录用 `jdy-safe-run` 跑（phpunit 自带 sqlite 内存库，没建临时库、没开端口）。工作区里别人未提交的改动一处没回退。

## 1 改了什么

### 1.1 回复按实际改动说（假完成）

- **新增 `Modify/ChangeDiff.php`**：比较改动前后的蓝图，用业务话列出真实的变化。覆盖的范围：
  - 单据：新建、删除、改名、挪位置、普通单据改成审批单据；
  - 填写项：增删、改名、必填、只读、隐藏、类型、选项、说明、默认值、关联、宽度、顺序、AI 小工具；
  - 审批：整条换骨架、加步骤、删步骤、改名、换审批人、调顺序、每一步能填哪几项、退回；
  - 统计报表、打印样式。
  - 换骨架时节点还是空的，这里先按骨架展开一遍，所以能说出「会变成 直属上级 → 第 2 级上级」。
  - 有补丁器认的改动、diff 却认不出时，用补丁器的记录兜底（`fallbackTo`），绝不会说成「没改」。
- **新增 `Modify/ExecutionReport.php`**：改完之后的回复全部从 diff 生成。
  - 格式：「这次实际改了：1… 2…」、改完后的审批顺序、「没做到的：…」，最后一句「改得不对的话，点这条消息下面的『撤回这次改动』」。
  - 拿用户原话和方案逐条对账：
    - 方案条目里点名的东西（「」里的名字）在 diff 里找不到，就写「方案里的『…』这次没有对应的改动，系统里没变」；
    - 方案说「复查放在区域经理审核之前」，实际放到了后面，会指出来；
    - 用户要「少填 / 简单点」，结果反而多了必填项，会指出来；把要人填的项改成只读，导致哪一步都填不了，也会指出来。
  - 模型自己写的那句话，只有在它提到的名字 diff 里都有、而且没许诺做不到的能力时，才放在开头保留。「已按方案执行」这类话一律不用。
  - 对账结果存在改动消息的 `payload_json.audit`，`changes` 也存在同一处，供「改错了」认账用。
- **新增 `Modify/CapabilityGaps.php`**：从用户原话和方案摘要里认出要的平台能力，包括：
  - 提醒
  - 定时统计 / 排名
  - 数据可见范围
  - 某项对某些人不可见
  - 自动计算

  如果 diff 里没有真能力，回复里就写「做不到 + 在平台哪里配 / 换什么说法」。替代说法引用的知识库条目：message.date-remind、data.publish-form、data.scope-own、form.field-permission、form.formula-basic。定时统计在加了报表（data flow）时算已满足；审批某一步隐藏某项，在真设了 hidden 时算已满足。
- **`Chat/ProposalService.php`**：
  - `accept()`：不再用「已按方案执行：+方案摘要」。改成：先试应用，算 diff，过破坏性检查，再用 ExecutionReport 生成回复，落地时带上 locks、audit、changes。如果执行不了，回复会说「这次一处都没有改」，列出前 3 条原因，并记进对话。
  - 方案卡（generate）上就把丢失项、落不了地的条目、做不到的能力、顺序不对写出来，丢失项的指纹存进 `analysis_json.confirmed_losses`，点同意就算确认过了。用户在抱怨上一步时，方案开头会先认账。
- **`Jobs/RunPipelineJob.php`**：改完重查那句话改为 `ExecutionReport::recheckText()`。最近一次改动和用户意图没对上时，说「结构检查过了…但这次的改动和您要的还有 N 处没对上：…不能算改好了」，不再一律说「重新检查过了，没有问题」。

### 1.2 不许冒充、不许占位、不许重复

全在 `BlueprintPatcher` 里直接驳回，驳回原因回灌给模型，让它在同一轮里改对：

- **新增 `Modify/FakeCapability.php`**：
  - 「已提醒 / 未提醒 / 已通知」这类选项，以及「到期提醒 / 是否已提醒」这类字段名，都驳回；
  - 名字或用途里带「排名 / 排行 / 自动统计 / 月度统计」的手填表单，也驳回，提示改用报表（regenerate_data_flow）。
- 占位选项：
  - 新加或改出来的选择型字段，选项还是「选项1 / 选项2…」，或者一半以上是「待补充 / 待定 / 示例…」，就驳回（只在动了类型或选项时检查，原来的占位不受影响）；
  - 预检新增警告 `field.options_placeholder`。
- 同名重复：
  - 同一层已有同名字段 / 明细表，驳回，并提示往已有明细里加列要写 `parentFieldId`；
  - 已有同名单据或分组，同样驳回；
  - 预检新增**错误** `field.subform_duplicate`：同一张表里有两张同名明细表。

### 1.3 破坏性改动先确认、需求锁、认账与撤回

- **新增 `Modify/ChangeGuard.php`**：以下几类算破坏性改动：
  - 删表、删字段、删明细、删审批步骤、删报表；
  - 整条审批换掉并且丢了步骤；
  - 悄悄推翻需求锁。

  规则：
  - 用户这句话里点名要删某一项（有删除动词，也说了这一项的名字），就算他已经确认过。
  - 整条审批换掉不算点名，一律要确认。
  - `confirmText()` 用业务话列出「会丢掉什么」和「改完是什么样」，结尾是「确定这样改，回一句『可以』；不想丢，说『算了』」。
- **直接改（`ModifyService::modify`）**：发现破坏性改动时先不落地，`parkForConfirmation()` 把操作存成一张待确认的方案，类型是 `analysis_json.kind = confirm_destructive`，丢失项算作已列出。用户回「可以」或点同意时，走方案的同意路径执行。ChatService 现有的「桌上有方案 + 短句同意」就能接住，不用改。
- **同意方案时**：如果出现方案卡上没列过的丢失（比如出方案之后系统又被改过），就先不执行，重新列一遍再问。
- **新增 `Modify/RequirementLocks.php`（需求锁）**：
  - 每次真正落地的改动里，以下几类连同用户原话记进改动消息的 `payload_json.locks`：
    - 必填、只读、类型；
    - 加的字段、步骤、单据；
    - 审批人；
    - 某一步可填项；
    - 改成审批单据。
  - 锁是断言：改之前成立、改之后不成立，才算违背。所以撤回之后锁自然失效。
  - 用户这句话里点了名（全名，或去掉「名称 / 审批」等尾巴后的叫法），就照做，回复里说一声「按您这次说的，改掉了之前定下的…」；没点名就进确认。
  - 现在还成立的锁会写进修改和方案提示词的参考段：「【用户在本会话里已经定下来的】…」，通过 `ModifyService::context` 的 `reference_text` 带进去。
- **新增 `Modify/LastChange.php`**：用户说「不对 / 改错 / 怎么变成…了 / 没了 / 改回去」时，在直接改和出方案的回复开头说「这是我上一步改的：…。要回到改之前，点那条消息下面的『撤回这次改动』就行」。只看最近 3 句用户话之内的改动。
- **`ModifyService::undoLastChange()`**：撤回最近一次 AI 改动，回到它之前那一版，复用 `SessionService::revertTo`。目前还没接到对话入口，见第 4 节。

### 1.4 新建表单 + 往新表单里加字段，一批完成（实测 2a）

- `BlueprintPatcher::addField` 处理同一批里刚 `add_form`、还没有字段的表单：字段不再驳回，而是写进新表单的用途（「要有这些字段：门店名称（单行文本，必填）、所属区域（下拉：华东/华南）」）。字段生成那一步会照着建，流水线仍然只补这一张。
- `assertInScope` 对同一批里刚建的表单放行，前提是建它的那条操作已经过了选区检查。

## 2 新增的修改操作（ModifyOps / BlueprintPatcher）

查了 upstream 的工作流能力（`vueweb/.../approval-flow-designer/types.ts`，以及 workflow-service 的 `ApprovalFieldVisibility`、`ApprovalFormPatch`、退回 rollbackTargets）：节点字段权限（editable / readonly / hidden）和退回按钮，平台底层都支持。

| 操作 | 说法 | 做法 | 限制 |
|---|---|---|---|
| `insert_node` 加 `position: "first"` / `beforeNodeId` | 审批节点插到最前、插到某一步前面 | 原来只能 after 或放最后 | 锚点写错现在**驳回**，不再悄悄放到最后（实测 6c 的根因之一） |
| `move_node` | 调整审批顺序 | position first / last，或 before / afterNodeId | 只挪顶层节点 |
| `set_node_fields` | 某一步可填哪几项、看不到哪几项 | 写节点的 `fields: [{fieldId,label,visibility}]`，平台运行时按它放开编辑、剪掉隐藏值 | 没列的字段保持原样（运行时按只读） |
| `set_node_rollback` | 没弄好打回去重弄 | 给节点加 `rollback` 按钮（scope prev / all_before，resumeMode=current，退回意见必填） | — |
| `convert_to_flow` | 普通单据改成要审批 | node_type form→flow_form，并挂一套骨架（默认 single_approver），流水线展开 | **只在没发布时能做**。company-service 没有改栏目类型的接口，`BlueprintSyncer` 也不同步类型。已发布的会驳回，并提示替代办法：新建一张要审批的单据，选这张单据的记录 |
| `add_field` 加 `parentFieldId` | 往已有明细里加一列 | 新列挂到这张明细最后 | 明细里不能再套明细 |

`ModifyOps::outputSpec` 已写上这些操作的示例，并写明三条规则：选项不许占位；不许用手填项冒充提醒或统计；删除、整条换骨架会先让用户确认，只动一两步时不要用 set_pattern。`ModifyService::flowText` 给模型看的节点清单现在带上「这一步可填 / 看不到哪几项」「可退回重做」。

## 3 测试

新增 `ai-service/tests/Feature/ExecutionTruthTest.php`，共 15 个用例，全部用假模型：

- 假完成 6 条，对应实测 3a、10a、11a、12b、13b、14b；
- 改错 5 条，对应实测 6c、7b、9c、13b、15b；
- 另外 4 条：新建表单和加字段同一批完成；新操作（插最前、挪顺序、某步可填 / 隐藏、退回、转审批单据、已发布驳回、锚点写错驳回）；抱怨上一步时先认账，`undoLastChange` 能撤回；照实回复时开头保留模型的话，重查说「对上了」。

结果（开发服 `/srv/jdy-work/SA`，PHP 8.3，`jdy-safe-run`）：

- 新用例 `ExecutionTruthTest`：**跑过并通过**，30 个用例、141 个断言（原 15 个；按 B 组要求加了 11 句「做不到」的说法，另加程序代改不留占位、先猜再问、方案最多问 2 个、手填项冒充提醒被拦 4 个）。
- 新用例放到改动前的代码上跑（我的文件换回改动前，其余照旧）：原 15 个**全部失败**（12 个失败、3 个报错）。
- 全量测试，对照组是当前工作区去掉我的改动（`/srv/jdy-work/SA/base2`）：
  - 改动前：1782 个用例，9 个没过。分别是 RequirementsTest 6 个、ModifyAtOutlineTest 1 个，以及当时别组还没改完的 Xiaobai 2 个。
  - 改动后：1815 个用例，6 个没过，**全是 RequirementsTest，改动前就没过**。这 6 个和附件选项、`options_from` 有关，不是本组造成的。没有新增失败。
- C 组提到的 ExpertDataFlowTest 4 个、ModifyAtOutlineTest 1 个已经修好：
  - 「第一张报表不要了」「这张表单不要了」「这些报表都不要了」，以及选中后说「不要了」，都算用户点名删除，不再停下来确认。
  - 删了数据来源单据，挂在它上面的报表跟着删，算在单据的丢失里，不单独问。
  - 删分组本身不算丢失。
  - ModifyAtOutlineTest 原来断言回复只有「改好了。」，现在回复会照实列出改了什么，所以预期改成「以『改好了。』开头，并列出改名」。

## 4 需要 B 组配合（ChatService / IntentRouter / ModifyPrompt / ProposalPrompt）

1. **`ChatService::quickEdit`**：`ModifyService::modify()` 遇到破坏性改动时，会返回 `proposal`（待确认的方案）和 `confirm_losses`，同时 `needs_clarification=true`。现在 kind 会变成 `clarify`，状态行显示「还需要您说得更具体一点」，这是不对的。请改成：`$result['proposal'] ?? null` 不为空时，kind 用 `proposal`，并把 `proposal` 带进返回值，这样卡片能当场摆出来。现在不改也能用：用户回「可以」，会走 `chatWithPendingProposal` 的同意分支执行；刷新后卡片也在。
2. **对话里「撤回 / 改回去 / 退回上一步」**：请路由到 `ModifyService::undoLastChange($session, $userId)`，返回 `{reverted, reply}`。「改错了 / 不对」被判成 clarify 或 question、不走 ModifyService 时，请在回复前加上 `LastChange::acknowledge($session, $text)` 的结果。返回空串表示不是抱怨，或者最近没有改动。
3. **`ModifyPrompt`**：
   - 第 71 行附近「普通表单不能配审批流」要改：没发布时用 `convert_to_flow`，已发布时照实说做不到，并给出替代办法。
   - 「先分派后整改」「插到最前」这类说法要用 `insert_node position=first` / `move_node`；「这一步要填 X」要用 `set_node_fields`，**不要把要填的东西写进节点名**（实测 9c）；「打回重弄」要用 `set_node_rollback`。
   - 补一句：选择型字段必须给真实选项，没说就推荐一组；不许建手填表冒充统计、不许加「已提醒」冒充提醒。
   - `ModifyOps::outputSpec` 里已经写了这些，提示词正文里点一句就行。
4. **`ProposalPrompt`**：
   - 方案条目要和 ops 一一对应，做不到的能力不要写成方案条目。现在同意后会逐条对账，写了做不到的，回复里会被列为「没做到」。
   - 「批的人太多了」这类要求，优先用 `remove_node` / `update_node_approver` 精简，不要用 `set_pattern` 整条换。整条换会触发确认，并列出会丢掉的步骤。
5. **`IntentRouter`**：「行吧先这样」「不是说行了吗，你直接弄啊」「可以就这么办吧」，这几句请当成同意（实测 1a、1b、6b）。确认破坏性改动时，回复里提示的是「回一句『可以』」，在现有的 ACCEPT_WORDS 里。

## 5 需要 C 组配合（前端 / StudioSender / KnowledgePack）

1. **改动消息**：`payload_json` 里新增了三个键：
   - `audit`：`unmet` 列表和 `changes` 数；
   - `changes`：业务话的改动列表；
   - `locks`：需求锁。
   这三个键不影响现有渲染。如果想在消息上单独标出「没做到的 N 处」，读 `audit.unmet` 就行。
2. **待确认方案卡（`analysis_json.kind = confirm_destructive`）**：卡片上「同意」的文字建议改成「确定这样改」。`plan_json.items` 是改完后的样子；会丢掉的内容在 `analysis` 正文里。
3. **前端 `describe-ops.ts`**：请补上新操作的展示文字：
   - `move_node`：调整审批顺序
   - `set_node_fields`：设置这一步能填的项
   - `set_node_rollback`：允许退回重做
   - `convert_to_flow`：改成要审批的单据
   - `insert_node` 带 `position`：插到最前
4. **流程画布 / flow-inspector**：节点 `fields`（editable / hidden）和 `rollback` 按钮现在可能由 AI 写入，请确认画布上能显示出来。这两项的格式和设计器一致。

## 5.1 回应 B 组交接（B-听懂业务话.md 第 3 节）

1. **手填项冒充自动提醒、自动统计**：补丁器直接驳回。另外，模型回空操作还说「已设置好」时，修改那一步会把这句话去掉，换成「这次系统里没有改动」和「做不到 + 在哪配」。能认出的做不到的能力：
   - 原有 5 类：提醒、定时统计、可见范围、某项不给某些人看、自动计算；
   - 新增 4 类：不能重复（字段唯一）、填错要拦（数据校验）、自动派单、扫码填报（入口码）。

   替代办法都照知识库写，`ExecutionTruthTest::platformGaps` 里有 11 句。
2. **程序代改不留占位**：补丁器拦下「选项1/2/3」，被拦的项不改，回复里补一句「『X』要改成选项，但还不知道有哪几种，这一项我先没动……告诉我有哪几种，我马上加上」（`ModifyService::heldBack`）。
3. **`RequirementEnforcer::ACCEPTS['select']`**：已改成 `['select', 'radio']`。程序代改时仍然用下拉。
4. **ModifyService 兜底反问**：改成 `guessQuestion`，按选区和话里的名字先猜到单据或填写项，再给两种常见改法让用户回一句。
5. **ProposalService**：代码里限制一次最多问 2 个问题。
6. **「可以」接着改上一处**：修改那一步能通过 `history_text` 读到对话，但靠模型照着改回去不稳。更稳的做法是请 B 组把「改回去 / 改回原来的」路由到 `ModifyService::undoLastChange()`，按版本撤回，见第 4 节第 2 条。
7. **和 B 组 ModifyPrompt 的出入**：B 组把「普通单据转审批」写进了「改不了的」。实际情况是，没发布时能用 `convert_to_flow`，已发布时补丁器会驳回并给出替代办法。提示词建议改成「已发布的改不了」。

## 5.2 回应 C 组

- 回复会经过 `PlainReply` 转成大白话。本组的回复本来就是业务话，测试只断言服务层的原文，不依赖技术词。
- 本组没有改 TurnStream。

## 6 没做 / 已知限制

- 「谁能看到哪些单子」「到期提醒」「公式」：对话里仍然做不到，现在只是照实说，并告诉用户在平台哪里配。要真做，需要新增操作，并接通发布后的权限、消息推送配置，不在本次范围。
- 对账靠的是规则，不调模型：方案条目要么点到名字（「」），要么提到改动涉及的字段或步骤名，才算落地。写得很虚的条目，可能被误报成「没有对应改动」。这种情况宁可多报，不会漏报。
- `convert_to_flow` 不支持已发布的系统（平台限制）。
- 需求锁只认「这一轮落地的改动」，不认用户嘴上说过、但还没落地的要求。

## 7 第二轮（回应 B-听懂业务话.md 第 6 节）

1. **`ModifyService::context`**：加上了 `'published' => 是否已发布`，ModifyPrompt 已经会读。
   - 不靠提示词，程序也会拦：已发布系统里的 `convert_to_flow` 由补丁器直接驳回，直接改和方案同意这两条路都一样。
   - 目前只有这一个操作会改栏目类型，B 组说的「ChangeOps」我理解就是指它。
2. **已发布系统在对话里撤回，定下来的做法**：和普通修改走同一条路，不另起一套。
   - 撤回 = 存一版新蓝图，状态保持「已发布」，**不自动同步**。
   - 用户点「同步到系统」时，按「最新版和已发布版的差异」同步进租户库，和 AI 修改之后一样。
   - 撤回成功的回复会加一句：「正在用的系统还没变，点『同步到系统』后才会改过去」。
   - 撤回会让已发布系统少掉单据、填写项、审批步骤或报表时（这些地方可能已经有人录了数据），按 ChangeGuard 的方式先列出会丢什么：
     - 第一次说「撤回」：返回 `needs_confirm=true`，系统不动；
     - 再说一次「撤回」或「确定撤回」：真撤。
   - 是否已经问过，记在那条改动消息的 `payload_json.undo_confirm` 上。
   - 撤回过的那一步会标上 `undone`，不会被重复撤回，「改错了」时也不会再认它一次。
   - 还没发布的系统撤回不用确认。
   - **B 组注意**：确认那句话请用户回「确定撤回」，`wantsUndo` 认得这句。如果用户只回「可以 / 确定」，请也路由到撤回，不要交给模型重改。
3. **测试**：ExecutionTruthTest 新增 3 个用例：发布状态写进提示词并拦下转审批；已发布系统撤回先确认、再撤、不重复撤；未发布系统撤回不用确认。
   - `ExecutionTruthTest` 和 `XiaobaiConfirmUndoTest`：跑过并通过，40 个用例、211 个断言。
   - 全量：1825 个用例，6 个没过，仍然是 RequirementsTest 那 6 个（对照组 base2 里也有），没有新增失败。

## 8 第三轮（C 组发现的退回按钮问题）

- **`set_node_rollback`**：问题属实。节点原来没配按钮（字段缺失或为空）时，原来只写进一个「退回」，同意和拒绝就没了。现在改成先补上默认按钮（同意、拒绝、转交，和 ApprovalFlowBuilder 生成的一致），再追加「退回」。节点原来有按钮的，原样保留，只追加「退回」；重复设置也不会出现两个「退回」。
- **`set_node_fields`**：核查过，不需要改。它只按 fieldId 合并节点里的 `fields`，按钮、审批人、抄送、高级设置、签名、其他字段权限都不动。上游运行时只认被标成 editable 或 hidden 的字段，没列出的字段在运行时的效果和以前一样。
- 新增 2 个用例：没有按钮的节点加退回后，仍有同意、拒绝、转交；设可填项只动点到的那几项。
- 测试结果：
  - `ExecutionTruthTest` 加 `XiaobaiConfirmUndoTest`：44 个用例全部通过。
  - 全量：1829 个用例，6 个没过，仍然是 RequirementsTest 那 6 个，没有新增失败。

## 9 第四轮（开发服复测 R9、R1，见 cube-ai-design/修复后复测-20261217.md）

1. **R9「手机上一页太长」**
   - 补丁器给 `update_field` 设属性时，遇到平台没有的属性（`mobileLayout`、`collapsed` 之类）会直接驳回，并在驳回里写明三件事：
     - 不要再设哪个属性；
     - `set` 只认哪些属性；
     - 页面太长、要折叠或分页时真正能做的四样：`reorder_fields` 把常填的挪前；`divider` 分割线分段；不常用的项设成选填或不显示；明细不能折叠。
   - 这些写在 `BlueprintPatcher::LAYOUT_HINT`，`ModifyOps::outputSpec` 里也写了。
   - 第二次还在设不存在的属性，`ModifyService` 就停下来，不再空转到「AI 试了几次都没做对」：
     - 一共只调 2 次模型，系统不动；
     - 用业务话回复：「没有『折叠』『分页』这种开关」，并列出三种做法让用户挑。
   - 计数器在每次修改或出方案开始时清零。
2. **R1「先分派后整改」只做了一半**
   - 新增 `Modify/StepFields.php`。凡是这次动过审批的单据，按步骤名认出分派、整改、复查，给还没配可填项的步骤补上 `set_node_fields`：

     | 步骤 | 可填项 |
     |---|---|
     | 分派 | 负责人、期限 |
     | 整改 | 整改说明、整改照片 |
     | 复查 | 复查结论 |

   - 只用单据里已有的字段，不替用户新建。对不上的照实说：「『复查』这一步该填复查结论，单据里还没有这样的填写项……要的话跟我说一声」。
   - 已经配过可填项的步骤、纯审批步骤（「审核 / 审批」）不动。
   - 新加的步骤，回复里那一行会带上「这一步可以填：…」；原有步骤的变化单独列一行。
   - 直接改和同意方案都会经过这里。
3. **「谁能看哪些单子」的兜底说法**：改成 AI 生成系统的真实入口「AI 系统设置 → 系统卡片 → 表单权限」，与 C 组 PlatformFacts 的说法一致。
   - **请 C 组注意**：`PlatformFacts::STUDIO_NOTES['form.field-permission']` 还写着「审批每一步能看哪些项……AI 对话里也改不了」。现在已经能改了（`set_node_fields`），这条请更新。
4. **测试**：新增 4 个用例：
   - R9 第二次就停；
   - R9 提示后改用真做法；
   - R1 分派、整改各自能填对应的项；
   - 复查没有对得上的项时照实说。

   结果：
   - `ExecutionTruthTest`：跑过并通过，39 个用例、201 个断言。
   - **`XiaobaiConfirmUndoTest`（B 组文件）现在加载就报致命错误**：第 243 行的 `private function status()` 和 PHPUnit 的 `TestCase::status()` 重名。不是本组的文件，我没改，这次没跑成。
   - 全量（把上面那个文件挪出隔离目录后跑）：1842 个用例，7 个没过。
     - RequirementsTest 6 个，改动前就有；
     - `PlatformFactsTest::test_can_it_remind_before_the_due_date_gets_an_honest_answer` 1 个：断言里要「【AI 工作台补充】」，但 C 组已把这段从资料库摘要里拿掉，属于 C 组正在改的地方，和本组改动无关。

   本组没有新增失败。原来的隔离目录 `/srv/jdy-work/SA` 被别人删了，这次改在 `/srv/jdy-work/SA2` 跑。

## 10 第五轮（historyText；公式 / 不能重复 / 填错拦截的兜底说法）

1. **对话历史不再带状态行和思考内容**：`ModifyService::historyText` 不再收 `kind = status / thinking` 的消息，修改和出方案的提示词里不会再混进「正在分析您的修改意见」之类的句子。`LastChange::latest` 也一样，这两类消息不占「最近 12 条」的名额。新增用例 `test_history_leaves_out_status_and_thinking_lines`。
2. **核实结论：AI 生成的系统里，公式、不能重复、填错拦截这三项都没有地方设，对话里也加不了。**
   - **依据 1**：资料库 `ai.ai-system-manual-edit` 写明「不能用表单设计器」。代码 `overlay/newcube/backend/app/Http/Middleware/HideAiManagedSystemApps.php` 把 AI 托管的系统从可搭建列表里拿掉了。
   - **依据 2**：「不能重复」「格式校验」都是表单设计器表头「数据校验」里的规则（资料库 form.unique-check、form.pattern-check、form.rules-overview），只能在设计器里进。`overlay/vueweb/src/views/ai-system` 里也没有数据校验的入口；那里的「规则」页是 AI 生成规则，不是数据校验。
   - **依据 3**：ai-service 的蓝图和修改操作里没有校验规则。`update_field` 的 `default` 只认选项、`@now`、`@me`、`@dept`，没有公式。
   - **兜底说法改为**：先说「设不了，对话里也加不了」，再给能落地的替代办法：
     - 公式：按单据汇总可以加统计报表，单张单据里的金额由填写人填；
     - 不能重复：单号改成自动编号，批量导入时选「查重字段」；
     - 填错拦截：改成选项、设成必填、在填写说明里写清楚格式，这几样对话里都能直接改。
   - 不再叫用户去「表单设计器」。
   - 还没核实的两条：扫码填报说的「基础设置 → 二维码设置」、到期提醒说的「基础设置 → 消息推送设置」，对 AI 生成的系统是否可选，这次没有逐一核对代码；资料库没有写这两处有例外。请 C 组在补资料库时一并确认。
3. **测试**：
   - `ExecutionTruthTest` 加 `XiaobaiConfirmUndoTest`：跑过并通过，51 个用例、331 个断言。B 组那个方法重名的问题已经改好。
   - 全量：1860 个用例，6 个没过，仍然是 RequirementsTest 那 6 个，改动前就没过，没有新增失败。上一轮那个 PlatformFactsTest 的失败这次已经没有了。
