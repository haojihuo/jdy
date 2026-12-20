# P-A 计划模式第一期 · A 块：后端引用索引 + 原型数据 + 动作接口

依据：`product/43-计划模式研发契约.md`（有冲突以契约为准），参考 42 方案、`cube-ai-design/计划模式原型.html`。
状态：代码与测试已写完，在开发服隔离目录 `/srv/jdy-work/PLAN-A` 跑过；**没部署、没动 git、没动 /opt/jdy2**。

## 1. 文件清单

### 新建

| 文件 | 作用 |
|---|---|
| `ai-service/tests/Fixtures/plan/preview.sample.json`、`impact.sample.json` | 契约 4.2 / 4.5 的样例，给前端联调（最先写好的） |
| `database/migrations/2026_12_30_100001_add_edit_mode_to_ai_gen_tables.php` | `ai_gen_sessions.edit_mode`、`ai_gen_messages.edit_mode`（varchar(8) null），有 hasColumn 保护 |
| `database/migrations/2026_12_30_100002_create_ai_gen_plans_table.php` | `ai_gen_plans`（契约 2.2 全字段；proposal_id 唯一，company_id 索引，(session_id,status) 索引） |
| `app/Models/AiGenPlan.php` | 状态 / 过期原因常量；candidate_json 隐藏 |
| `app/Domain/Generation/Plan/EditMode.php` | direct / plan：默认（发布了 = plan）、记住、是否适用、给消息打标 |
| `app/Domain/Generation/Plan/ReferenceIndex.php` | 引用索引：select_data / carry / display / subform / formula / approval_field_perm / approval_member / approval_condition（递归） / data_flow_source / data_flow_field / print_field / dashboard；换不出的进 unresolved |
| `app/Domain/Generation/Plan/PlanDiff.php` | 改前 / 改后逐单据、逐项对比；跟着变 / 会失效判定；「挪」启发式；报表伪单据 `df:`；连线；卡片角标 |
| `app/Domain/Generation/Plan/PlanInvalids.php`、`ResolveSentences.php` | 会失效项的选项和处理后交给改进的固定句子 |
| `app/Domain/Generation/Plan/PlanPreview.php` | 拼成 4.2 的原型数据；hash；第 2 版只标变化（since_previous）；重算标 changed_since_view；`plan` 段 |
| `app/Domain/Generation/Plan/PlainFieldType.php` | 字段类型说人话（42 §3.4 的表） |
| `app/Domain/Generation/Plan/PlanGuard.php` | 点「就这样做」前拦：plan.expired / plan.invalid_pending / plan.stale |
| `app/Domain/Generation/Plan/PlanReconciler.php` | 执行后和原型对账（文字 + audit.plan） |
| `app/Domain/Generation/Plan/DataImpact.php` | /impact 的已有数据条数（只用请求人本人权限、只查本会话映射的栏目、8 秒预算、60 秒缓存） |
| `app/Domain/Generation/Plan/PlatformRefs.php` | 读回平台上客户手工加的选择数据 / 带入；读不到 = unavailable 并提示 |
| `app/Domain/Generation/Plan/PlanService.php` | capture / ensure（懒建）/ preview / rebase / blockAccept / reconcile / confirm / abandon / resolve / impact / summary / referenceText |
| `app/Http/Controllers/PlanController.php`、`routes/studio_plan.php` | GET preview、GET impact、PUT edit-mode、POST resolve |
| `tests/Fixtures/plan/InspectionFixture.php` | 原型例子（门店档案 / 巡检单 / 整改单 / 巡检统计 / 复查单） |
| `tests/Unit/Plan/ReferenceIndexTest.php`、`PlanDiffTest.php`、`PlanReconcilerTest.php` | T-A4/5/6/7/9/11/12/15/16 |
| `tests/Feature/Plan/PlanWorld.php`、`PlanAccessTest.php`、`PlanFlowTest.php` | 越权 S1–S13、S17–S19；T-A1/2/7/8/10/13/14/18；样例 JSON 校验 |

### 修改（都是增量，文件里别人未发布的改动没动）

| 文件 | 改了什么 |
|---|---|
| `routes/api.php` | 末尾 require `studio_plan.php` |
| `app/Http/Middleware/PlanGate.php` | COSTLY 的 chat 一行加 `resolve`；FREE 加 `sessions/*/edit-mode` |
| `config/ai_models.php` | `plan.ttl_days`（`AI_PLAN_TTL_DAYS`，默认 7） |
| `app/Models/AiGenSession.php`、`AiGenMessage.php` | fillable 加 `edit_mode` |
| `app/Domain/Generation/SessionService.php` | `recordMessage` 给非用户消息打 `edit_mode`（取当前回合 meta） |
| `app/Http/Controllers/ChatController.php` | chat 收 `edit_mode`；refine 收 `form_key`（不在计划里 422，服务端拼「（说的是『单据名』）」）；accept 收 `preview_hash` + 过渡拦截 + confirm；reject 后 abandon；跨会话方案统一 404 `PLAN_NOT_FOUND` |
| `app/Domain/Generation/Turn/StudioSender.php` | 见第 4 节 |
| `app/Domain/Generation/StudioCaps.php` | 输出加 `edit_mode` |
| `app/Http/Presenters/GenerationPresenter.php` | session 加 `edit_mode`（describe）；message 加 `edit_mode`；proposal 在 PlainReply 之后追加 `plan_summary` |
| `app/Domain/Generation/Prompt/ProposalPrompt.php` | 有 `plan_reference_text` 时加一段「单据之间谁用了谁」，并说明会失效项也算在「最多问 2 个问题」里 |

## 2. 迁移

- `2026_12_30_100001_add_edit_mode_to_ai_gen_tables`、`2026_12_30_100002_create_ai_gen_plans_table`。
- 在隔离目录用 sqlite 文件做过 `migrate` → `migrate:rollback --step=3`（连同 C 块的 100003）→ 再 `migrate`，三步都成功，临时库已删。**MySQL 上没跑**（没建 `wrap_plan_a_*` 库）；字段都是常规类型，部署前建议在开发库备份后跑一次。

## 3. 和契约不一样的地方（请评审）

1. **提示词键名**：契约写 `$context['reference_text']`，但 `ModifyService::context()` 已经用这个键放附件 / 硬要求段，会被覆盖。改用 `plan_reference_text`。
2. **方案卡上的计划摘要键名**：契约写 `proposal.plan`，但方案上本来就有 `plan = {summary, items}`，覆盖会让老卡片崩。放在 `proposal.plan_summary`；前端 `planSummaryOf()` 两个键都认。
3. **懒建时的基准**：过渡期（D3-2 没接）如果蓝图在方案之后又变过、还没人看过原型，直接拿当前蓝图当基准，不标 `base_changed` 过期，免得老入口（说「行」）被意外拦住。看过原型之后再变，照契约走 rebase / plan.stale。
4. **会失效项一律拦**：draft 计划里只要还有会失效项就拦（不只看 `resolved == null`）——选过但这一版模型没做到的，仍算没处理。
5. **问题不拦**：`blocked_by` 只有 `expired` / `invalid`。方案里的开放问题不拦「就这样做」，保持现有行为（按推荐答案执行，ProposalServiceTest 依赖这一点）。
6. **S4 脏数据**：计划行存在但企业 / 会话对不上时当不存在（404），也不另建一份。
7. **id_map 混入别的系统**：两个 key 认同一个平台栏目时都当没映射（not_mapped），不查。

## 4. StudioSender 改了哪几段（在 D3 改完后的当前版本上做的增量）

1. 文件头加了一行 `use App\Domain\Generation\Plan\EditMode;`。
2. `open()` 里拼 `$json['meta']` 的那一句（约 176–179 行）末尾追加 `+ (($mode = EditMode::tag($session)) !== null ? ['edit_mode' => $mode] : [])`，让这一回合的回复消息能打上模式。
3. 其它没动：`prefs_json` 的重写逻辑、D3 的 typed_answers / 澄清卡接受等都原样保留。edit_mode 单独存在 `ai_gen_sessions.edit_mode` 列，就是因为 `open()` 每次都会重写 `prefs_json`。

## 5. 测试结果（开发服 `jdy-safe-run PLAN-A`，nobody 身份，sqlite 内存库，模型全部 FakeDeepSeekClient）

**跑过并通过**
- `tests/Unit/Plan` + `tests/Feature/Plan`：53 个用例、834 个断言全过。
- ai-service 全套：2047 个用例，其中 2041 个通过。原有的 RouteCoverageTest、CubeBuild/S11Test（遍历所有 sessions/* 路由，含本块 4 条新路由，即 S8）、ProposalServiceTest、StudioChatTest、AiAccessControlTest、ExecutionTruthTest 全过。
- 迁移 up / down / up（sqlite）。

**跑过但失败**
- 全套里有 6 个失败，都是 `RequirementsTest`（options_from / 附件表格 / 硬要求相关）：`test_modify_with_options_from_passes_in_one_go`、`test_too_many_options_in_chat_create_the_base_table_in_the_same_turn`、`test_modify_is_sent_back_then_fixed_and_the_reply_says_so`、`test_accepting_a_proposal_applies_the_same_requirements`、`test_attachment_text_stays_data_and_personal_samples_stay_out_of_the_prompt`、`test_tables_are_parsed_once_and_respect_the_company_switch`。和 A-执行真实性、D3 交接里记的「RequirementsTest 那 6 个」是同一批，栈都在 ModifyService / 附件，不经过 Plan 代码。属于已知失败集（29 个），**没有新增失败**。

**没跑**
- T-A3（计划模式下 QUICK_EDIT 也出方案卡）：要 D3-1 接上后才能测。
- T-A13 里「known（查到条数）」和「不支持筛选」两种：要打桩表单服务的定义和查询接口，这次只测了 none / not_mapped / no_full_scope / 60 秒缓存。
- T-A14 里「读到蓝图外的带入 → 多出会失效项并阻断」：同上，要打桩平台定义接口；只测了读不到 → unavailable + 提示语。
- MySQL 上的迁移。
- S14–S16（C 块的）。

## 6. 没做完 / 需要别人配合

1. **D3-1～D3-5 接入点**：补丁写在 `product/studio-handoff/P-A-接入点补丁.md`，由合并的人接。D3-3、D3-4、D3-5 接上后要删掉 ChatController 里的过渡代码（文档里写了删哪几行）。
2. **RequirementParser 和「（说的是『…』）」前缀**：PlanFlowTest 里看到，refine 带 `form_key` 拼出的「（说的是『整改单』）负责人改成必填」，被硬要求解析成字段「)负责人」。测试没因此失败（模型是假的），但真实使用会多出一条对不上的硬要求。前缀格式是契约 5.2 定的；建议 RequirementParser 的负责人跳过开头这段括号（不是我的文件）。
3. **`ExecutionReport::recheckText`** 若要提示「新单据是预计的」，读 `audit.plan.estimated_forms`（不是我的文件，没改）。
4. **`TurnStream::say()`** 自己落的消息不经过 `SessionService::recordMessage`，不会打 `edit_mode`（不是我的文件）。
5. **网关**：`AiBridgeController` 是通用转发，新路由不用登记就能走。但 `?sync=1` 走 resolve 会同步调模型，超过 60 秒会被网关断开。工作台默认走回合（202），一般碰不到；如需要，把 `resolve` 加进 `SLOW_WRITE_PATTERNS` 里 proposals 那一行（overlay 文件，不是我的）。
6. **id_map**：没用 `ImportRunService::latestIdMap`，DataImpact 自己查 `ai_gen_import_runs`（按 company_id + STRUCTURAL_KINDS 过滤）；C 块如果改了 id_map 存法，这里要跟着改。
7. **部署**：上线前需要跑两个迁移。`AI_PLAN_TTL_DAYS` 不配就是 7 天。
