# 数据回滚说明（REL7 聪明化正式站发布，**后端 F24 + 前端 FEREL v2**，2026-12-19）

> **REL7 相对 REL6（后端 F24 + 前端 FEREL v2）**：只把前端合并包换成 FEREL v2（rel1-fe-merge-20261219.tgz，md5 b6a88bde…；只换 chat-panel.vue，修「打开会话就弹页面出现异常」的 TDZ 问题）。**后端文件、迁移、专家种子、配置键与 REL6 逐字节相同**，所以本文的数据库部分与 REL6 版相同；只改了标题、备份目录名（$BK = /root/jdy2-preREL7-$TS）和参照路径（REL7）。前端没有数据写入，回滚仍是 fe-rollback.sh（《发布步骤单》§11）。

> （REL6 原文）**REL6 相对 REL5（基于 F24）**：F24 改了 15 个 ai-service 代码文件（全在 REL5 清单里），**没有新迁移、没有专家种子变化、没有新配置键**，所以本文的数据库部分与 REL5 / REL4 / REL3 / REL2 版相同；只改了标题、备份目录名（$BK = /root/jdy2-preREL6-$TS）和参照路径（REL6）。
> F24 对平台数据的影响只在**发布后客户新生成并同步的审批流 / 生成规则**：① 第一次展开时，按数字分档、主线上没有审批的流程会多一条条件分支「X 没填（条件运算 empty）→ 最高档那一步的审批人」；② 对话里改分档时改原分支的比较符和金额（新 op set_branch_condition 只在 ai-service 蓝本里，同步到平台是普通分支条件），不再叠一条新分支；③ 「除了好评，其余…」这类说法按「填了 + 不是好评」建生成规则，话里有条件、建出来没条件的规则不再建。老系统不自动补兜底分支，没有批量改。这些都是客户点「同步到系统」时写进客户自己系统的，回滚代码**不会撤**，也不应批量撤（同 §4）。回滚后如客户不想要兜底分支：在审批流设计器里删掉「X 没填」那条分支再启用（只影响之后新提交的单子），逐个和用户确认，不做批量 SQL。
> 开发服上 F24 没有做数据修正；与正式站无关的开发服数据都不需要带。

> （REL5 原文）**REL5 相对 REL4（基于 F23）**：F23 改了 14 个 ai-service 代码文件（含以前与正式站相同的 ApprovalFlowBuilder.php），**没有新迁移、没有专家种子变化**，所以本文的数据库部分与 REL4 / REL3 / REL2 版相同；只改了标题、备份目录名（$BK = /root/jdy2-preREL5-$TS）和参照路径（REL5）。
> F23 新写进蓝本的 `artifacts_expanded` 只是蓝本 JSON 里的一个键（与 data_flows_seeded 同类），**不用迁移**；回滚到旧代码后旧代码不读它，留着无害，不要去删。
> F23 对平台数据的影响只在**发布后客户新生成 / 新修改并同步的审批流**：按单上人员项 / 指定成员审的新步骤（或这次改过审批人的步骤）写成「审批人为空时：流程暂停」（emptyPolicy = pause），按上级找人的仍是「自动跳过」；老系统里没改过的步骤不动，没有批量改。回滚代码**不会撤**这些已同步的流程（同 §4）。回滚后如有客户的单子停在「暂停」：
> - 单子：管理员在「审批流设置」→「有 N 张单子走不动了」里「退回发起人」，或发起人自己撤回（平台对暂停的单子一律允许撤回），补选审批人后重新提交；平台**没有**「补人后直接继续」的动作。
> - 流程：如客户希望回到「自动跳过」，在设计器里把该步骤「审批人为空时」改回「自动跳过」再启用（只影响之后新提交的单子）；逐个和用户确认，不做批量 SQL。
> 开发服上 F23 没有做数据修正；与正式站无关的开发服数据都不需要带。

> （REL4 原文）**REL4 相对 REL3（基于 F22）**：F22 改了 16 个 ai-service 代码文件（含新文件 ApprovalGuard.php），**没有新迁移、没有专家种子变化**，所以本文的数据库部分与 REL3 / REL2 版相同；只改了标题、备份目录名（$BK = /root/jdy2-preREL4-$TS）和参照路径（REL4）。
> F22 对数据的影响只在**发布后客户新做的修改 / 同步**：新代码同步到平台时，审批人员项会写成「不默认当前登录人、不可选自己」，按金额分档的数字项会设成必填，生成规则里不再有往审批人员项带值的对应。这些都是客户点「同步到系统」时才写、写进的是客户自己的系统，回滚代码不会撤，也不应批量撤（同 §4）。
> 开发服上 F22 为会话 109 做的数据修正（/root/jdy2-preF22-data/）只在开发服，**与正式站无关**，正式站不需要做。

> （REL3 原文）REL3 相对 REL2：F21 只改了 10 个 ai-service 代码文件，**没有新迁移、没有专家种子变化、没有新的数据写入路径**，所以本文的数据库部分与 REL2 版相同；只改了标题、备份目录名（$BK = /root/jdy2-preREL5-$TS）和迁移文件的参照路径。

> 代码、.env、前端的回滚由脚本做（rollback-prod.sh / env-rollback.sh / fe-rollback.sh），见《发布步骤单》§11。本文只讲数据库。
> 本次发布对数据库只做三件事：6 条迁移（只加表 / 加可空列）、专家种子（ai_experts / ai_expert_packs / ai_expert_knowledge 加行）、上线后客户正常使用产生的新数据。**不改任何已有业务数据**（已发布系统里的旧 DATEDIFF 公式不会自动改，只有客户点「同步到系统」时才换）。
> 备份：发布步骤 2.1 在 DB（172.16.0.8）上的 `$BK/ai-tables.sql.gz`（migrations、ai_gen_sessions、ai_gen_messages、ai_gen_import_runs、ai_gen_proposals、ai_gen_blueprints、ai_experts、ai_expert_packs、ai_expert_knowledge）。

## 1. 一般情况：数据不用回

代码回滚后：
- 新表（ai_cube_*、ai_gen_plans、ai_gen_sync_steps、ai_conversation_memories）是空的或只有新代码写的行，旧代码不读，**留着无害**；
- 新列（ai_gen_sessions.attach_scope_json；ai_gen_sessions / ai_gen_messages 的 edit_mode；ai_gen_import_runs 的 sync_mode、phase_reached）都可空，旧代码不读，**留着无害**；
- 发布后新建的会话、消息、蓝本是客户的真实数据，**不删**；旧代码能正常读（结构是旧的超集）。
- 两位新专家留在库里时，旧代码照样能列出来、能用（专家包格式两边相同）；如果不希望旧代码下出现新专家，按 §2 还原。

## 2. 还原专家三张表（撤掉种子）

在 DB 上，只还原这三张表（先把当前状态再备份一份）：

```bash
cd $BK
mysqldump --single-transaction jdy2_newcube_ai ai_experts ai_expert_packs ai_expert_knowledge | gzip > experts-before-restore.sql.gz
gzip -t experts-before-restore.sql.gz
# 从发布前的备份里只取这三张表的建表和数据
zcat ai-tables.sql.gz | awk '/^-- Table structure for table `ai_expert(s|_packs|_knowledge)`/{p=1} /^-- Table structure for table `/ && !/ai_expert(s|_packs|_knowledge)`/{p=0} p' > experts-only.sql
grep -c 'INSERT INTO `ai_expert' experts-only.sql      # 应 > 0
mysql jdy2_newcube_ai < experts-only.sql
```
检查：`SELECT code, status FROM ai_experts` 回到 3 位（safety_production、erp、safety_assessment），safety_production 最新版本回到 v2。
影响：发布后有会话已选了新专家（mfg_quality / project_management）时，这些会话读专家资料会退回通用模式；先只读查 `SELECT s.id FROM ai_gen_sessions s JOIN ai_experts e ON e.id=s.expert_id WHERE e.code IN ('mfg_quality','project_management')`，有的话告诉用户再决定。

## 3. 撤掉迁移（不建议，只在必须时）

`migrate:rollback` 会按批次回，可能连带删别的列，**不要用**。必须撤时手工做（先备份整库 ai 部分）：

```sql
-- 1) 先确认这些表是空的或可丢
SELECT 'cube', (SELECT COUNT(*) FROM ai_cube_bindings) b, (SELECT COUNT(*) FROM ai_cube_runs) r;
SELECT COUNT(*) FROM ai_gen_plans; SELECT COUNT(*) FROM ai_gen_sync_steps; SELECT COUNT(*) FROM ai_conversation_memories;
-- 2) 删表（2026_12_28 建了 8 张 ai_cube_*）
DROP TABLE IF EXISTS ai_conversation_memories, ai_gen_sync_steps, ai_gen_plans,
  ai_cube_tickets, ai_cube_events, ai_cube_steps, ai_cube_objects, ai_cube_batches, ai_cube_runs, ai_cube_bindings, ai_cube_systems;
-- 3) 删列
ALTER TABLE ai_gen_sessions DROP COLUMN attach_scope_json, DROP COLUMN edit_mode;
ALTER TABLE ai_gen_messages DROP COLUMN edit_mode;
ALTER TABLE ai_gen_import_runs DROP COLUMN sync_mode, DROP COLUMN phase_reached;
-- 4) 删 migrations 记录
DELETE FROM migrations WHERE migration IN (
 '2026_12_28_100001_create_ai_cube_tables','2026_12_29_100001_add_attach_scope_to_sessions',
 '2026_12_30_100001_add_edit_mode_to_ai_gen_tables','2026_12_30_100002_create_ai_gen_plans_table',
 '2026_12_30_100003_create_ai_gen_sync_steps_table','2026_12_31_200001_create_ai_conversation_memories_table');
```
执行前先对照开发服 /srv/jdy-work/REL7/rh/ai-service/database/migrations/ 里这 6 个文件的 down() 再核一遍表名列名（有外键时按 down() 的顺序删）。
注意：**代码没回滚之前绝不能删**（新代码的会话列表、发布前检查直接查 ai_cube_bindings 和 edit_mode，删了会报错）。

## 4. 发布后客户用新功能产生的平台数据

- 新代码可能在客户「同步到系统」时往 docgen 写生成规则（草稿模式）、往平台写表单 / 审批 / 报表改动。这些是客户自己的系统数据，**回滚代码不会撤**，也不应该批量撤。
- 如需处理个别系统：用工作台「版本」回到旧蓝本再同步，或在平台上停用对应的生成规则（docgen 软删，上查下查关系保留）。逐个和用户确认，不做批量 SQL。

## 5. 整体回到发布前（最坏情况）

1. 按《发布步骤单》§11 回前端、ai-service、docgen、.env；
2. 按 §2 还原专家三张表；
3. 迁移留着（§1）；
4. **不要**用 ai-tables.sql.gz 整体覆盖 ai_gen_sessions / ai_gen_messages 等表——会丢掉发布后客户的真实会话。这些表的备份只用于查证和个别行恢复。
