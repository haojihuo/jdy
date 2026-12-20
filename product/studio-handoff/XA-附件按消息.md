# XA 附件按消息生效：交接单（2026-12-17）

用户原话：「我只发了你本地对话的附件，结果其他对话，仍然可以读取」「不是，我说的是对话是每一条消息」。
契约已同步改：product/17 的 A5、A6、AG1 行；product/30 的需求 4、6、11，2.2 节和 3 节 5a。

## 原因（改前）
附件识别结果按会话存、按会话取。各阶段提示词、修改时的「附件里的表格数据」、需求清单里的粘贴文字，都把整个会话的全部附件带上（包括还在输入框里没发出的草稿）。所以某条消息发过附件以后，同一会话后面的每条消息都会让 AI 读到它。
- 各阶段提示词：GenericMode::dataBlock → SessionContext::attachmentsDigest
- 修改：RequirementService::forTurn → AttachmentTables::forSession → ModifyService 的 catalog
- 需求清单：RequirementService::userTexts
- 其他读法：SessionExpert、UserWish、QueryPrivacy、AttachmentBrief

跨会话、跨用户、跨企业没有问题：所有附件查询都带 company_id 和 session_id。这部分没有改动。

## 边界（实现）
- 字段：`ai_gen_sessions.attach_scope_json = {ids, mode, message_id, via, at}`，记「此刻可以交给 AI 的附件」。
- 只在工作台「发送」（StudioSender::open，会话行锁的事务里）时由 `AttachmentScope::onMessage` 重算。点问题卡、确认目录、流水线、方案点选这类不是新消息的操作，不改这个范围。
- 重算规则：
  - 这条消息带了附件，且系统还没生成完（相位不是 ready、published、archived）：mode=generation。这次生成从反问、回答、补充、规划到生成结束都可用。生成中又补的附件并进来。
  - 这条消息带了附件，且系统已生成：mode=turn。这一回合可用；它出的方案还在待定（用户在提意见）时，沿用到方案定下来。
  - 这条消息没带附件：上一件事没办完就沿用，办完了就清空（mode=none）。
  - 话里点名（说了文件全名或去掉扩展名的名字，包括「再次引用」放进输入框的「参考附件「xx」」），或者泛指（「刚才那个文件、上面的附件、按那份表」等，规则见 GENERIC_REFERENCE）：只读指到的那一份，只在这一条消息里有效。泛指时，最近一条带附件的消息里只有一份就是它；有好几份就在回合 meta 里写 `attachment_ask`，ChatService 只回一句「是指哪个文件」，不调模型、不改系统。
- 读取：所有把附件交给模型的地方，统一经 `AttachmentScope::apply` 过滤（SessionContext::attachmentsDigest、AttachmentTables::forSession、RequirementService::userTexts）。
- 老会话：`attach_scope_json` 为 null，且系统还在生成中，照旧用全部附件，不打断正在进行的生成；已经生成完的一份都不带。不是工作台的会话不受影响。
- 界面：附件本来就显示在所属消息下面。悬浮球「附件」页改成只读历史，去掉了删除和重新读取，保留「再次引用到输入框」。

## 改动文件
- 新增：
  - ai-service/app/Domain/Attachments/AttachmentScope.php
  - ai-service/database/migrations/2026_12_29_100001_add_attach_scope_to_sessions.php
  - ai-service/tests/Feature/AttachmentScopeTest.php
- 修改：
  - ai-service/app/Domain/Generation/Turn/StudioSender.php
  - ai-service/app/Domain/Generation/Chat/ChatService.php
  - ai-service/app/Domain/Context/SessionContext.php
  - ai-service/app/Domain/Requirements/AttachmentTables.php
  - ai-service/app/Domain/Requirements/RequirementService.php
  - ai-service/app/Models/AiGenSession.php
- 前端：overlay/vueweb/src/views/ai-studio/modules/dock/dock-attachments.vue
- 文档：product/17、product/30、product/cube-ai-design/附件按消息-试用说明.md

## 上正式站（等用户同意后另行安排）
- 机器和服务：
  - ai-service 在 apps 172.16.0.6、172.16.0.7 和 worker 172.16.0.9 上，上面 8 个后端文件都要发；之后 reload php-fpm，并以运行用户执行 `artisan queue:restart`，AI worker 在 .9 上。
  - 迁移只在一台机器上跑一次，库在 db 172.16.0.8 的 jdy2_newcube_ai。
  - 前端 dist 发到 edge .5 和 apps .6、.7。
- 只按文件清单发。工作区里还有别的没上线的改动（比如 Billing、Insight），不能整棵树发。
- 回退：
  - 迁移只加了一列可空字段，老代码不读它，回退时不用删这一列。
  - 把 8 个文件换回备份、删掉 AttachmentScope.php，然后 reload php-fpm、queue:restart。
  - 前端把 dist.prev 换回来。
- 清理：不需要。附件内容没有写进记忆库，也没有复制到别的会话。正式站会话 29 里，消息 2911、2927 之后的 6 条消息曾经读到全部 9 份附件；上线后这 6 条之后的新消息不会再带。
