# XA 交接单 · AI 生成增强复核修复（对应 RA-review.md）

> 2026-12-08。只改本地工作区，没有执行任何改变 git 状态的命令。服务器只用了 `/tmp/jdy2-xa/`（用完已删），没建临时库（这次没有新迁移，不需要），没动 /opt/jdy2、/etc、线上库，没重启服务，没跑 server/*.sh；全程没有读出、打印任何密钥值，模型调用全部 mock。
> 没碰：market-service、installer、网关 Market*、billing、ai-service/app/Market 与 app/Tools、`bootstrap/providers.php`（W3、AG1 的行原样保留，本包不需要改它）。

## 1. 做了什么（逐条对应 RA 编号）

### P1-1 08 回填 jdy2.conf 会让 22 换掉 page-service 的 MOONSHOT_API_KEY —— 已修
- `server/08-ai-service.sh` 第 2b 节：记下密钥来源 `kimi_src`。**只有取自 page-service/.env 的 MOONSHOT_API_KEY 时**才回填 jdy2.conf 的 `JDY2_PAGE_MOONSHOT_API_KEY`（就是页面服务现用的那一把，22 写回去值不变）；来自 `JDY2_AI_KIMI_API_KEY` / `JDY2_PAGE_MOONSHOT_API_KEY` 时一概不回填。`JDY2_AI_KIMI_API_KEY` 不再回填。
- 「有没有值」改用 `conf_has_val`（bash 内读，`KEY=""` / `KEY=''` 算空），顺手修了 RA「其它小问题」第 3 条（`grep "^$k=.+"` 把 `KEY=""` 当有值）。
- `server/22-page-service.sh` 的 `copy_key`：页面服务 .env 里**已有非空值时不覆盖**（三把密钥 MOONSHOT / DASHSCOPE / ZHIPU 都适用）；与 jdy2.conf 的值不同时只告警（`env_eq_val` 只在 bash 里比，不打印）。确需轮换：jdy2.conf 临时写 `JDY2_PAGE_AI_KEYS_OVERWRITE=1` 跑 22，换完删掉。
- 本地 bash 桩测过：A（conf 有 AI 键、page .env 是 B）→ ai-service 用 A，jdy2.conf 不新增 PAGE 键；B（只有 page .env，conf 里 `JDY2_PAGE_MOONSHOT_API_KEY=""`）→ 回填；copy_key 已有值 + conf 不同 → 保留原值并告警；`OVERWRITE=1` → 换；原值为空 → 写。

### P1-2 部署即把主链路切到没调通过的 Kimi；参数类 400 不切备用 —— 已修（按总控定的两条）
- **①FailoverPolicy**（`app/Infrastructure/Llm/FailoverPolicy.php`）：新增 `classify($e, $provider)` → `{code, text, switch}`；**provider=kimi 的 400 / 422 一律算「该换」**（code `param_rejected`：型号 / json_mode / reasoning_effort / max_completion_tokens 等参数不被接受），内容审核仍不换；其它供应商的 400 仍不换。`shouldSwitch($e, $provider)` 兼容旧签名。
  - `ModelGateway` 单次与并发批量都按端点 provider 判；`ai.llm.failover` 日志带 `reason / reason_text`；`ModelHealth::failed(..., $reason)` 把原因写进 last_fail（状态页显示），`ai.llm.primary_resting` 熔断日志写 `reason / reason_text / failures / last_error`（scrub 过）。`KimiFiles`、`WebSearch` 记失败也带原因。
- **②首次部署安全阀**：
  - `config/ai_models.php` 新增 `AI_MODELS_PRIMARY`（deepseek | kimi，**缺省 deepseek**）：deepseek = chat / fast 为 `legacy,kimi:…`、vision 为 `zhipu:…,kimi:…`；kimi = 反过来。显式写了 `AI_MODELS_CHAT/FAST/VISION` 的以显式为准。状态接口多回 `primary`。
  - jdy2.conf 新键 **`JDY2_AI_PRIMARY`**（缺省 deepseek，08 没有就追加），08 校验只能是 deepseek / kimi，写 ai-service .env 的 `AI_MODELS_PRIMARY`；.env 里显式写了 AI_MODELS_CHAT 等会告警。
  - 「探测」：新接口 `POST /api/v1/ai/models/probe-providers`（只给平台企业超管；PlanGate FREE 名单已加）——把 chat / fast / vision / agent 里配了密钥的端点按「提供方 + 型号」去重，各发一次极小的真实 `chatJson`（与生成链路同样的参数：JSON 模式、思考力度、`max_tokens` 上限 `AI_MODELS_PROBE_MAX_TOKENS` 默认 512），回每个的成功 / 失败、原因码与中文原因、HTTP 码、耗时、回复是不是 JSON，以及 `kimi_ready`。**点数记到平台企业**（UsageContext 设成请求的平台企业、`ref_type=ai_model_probe`、`admit()` 不判额，调完 clear）。原来按用途的单个「探测」也改成同一套（也记平台企业账、返回原因）。探测失败按备用记，不触发熔断。
  - 前端 `platform-manage/ai-models/index.vue`：头部加「探测全部提供方」按钮（先确认会消耗少量点数）、结果表；顶部提示当前缺省主模型并写明切换步骤；最近失败显示原因。`service/api/ai-context.ts` 加 `probeProviders()` 与类型。
  - 切换步骤见第 5 节。

### P2-1 联网次数上限并发绕过 —— 已修
- `ResearchService::open()`：事务里先 `lockForUpdate` 锁会话行，再数「已占名额」=done + failed + 15 分钟内的 pending，满了就直接建 `skipped` 行（不搜、不扣点）。`run()` 对非 pending 的笔记直接返回。`ContextController::research` 发现 open 出来的是 skipped → 409 `RESEARCH_UNAVAILABLE`（reason=session_limit），不派任务。自主调研同走 open，同样受限。

### P2-3 人工改判绕过自定义页面上限与平台强制规则 —— 已修
- `FitService::override()`：改成 custom_page 且个数变多时，用与模型产出同一套上限（`customPageLimit()`：单会话 `CustomPage::MAX_PER_SESSION` 与生成规则 disallow / max_pages 取最严）判，超了抛 InvalidArgumentException → 控制器 422 `AI_FIT_INVALID`（文案带规则名）。已是 custom_page 的改名不算新增；改走不受限。规则现读（先 `forget` 进程内缓存），匹配表行 `lockForUpdate`。`interpret()` 改用同一个 helper，行为不变。

### P2-4 自动发布前没复核设计权限 —— 已修
- page-service `AutoPublisher::publish()`：发布前按发布人重新取等级（CompanyClient::permissionLevel）并过 `AccessGate::canDesign(user, isAdmin, system, column)`，不过就不发，原因写进 `auto_publish_error`（「发布人已经不是企业管理员或没有这个系统的设计权限…」）。

### P2-5 附件摘要、调研笔记以系统提示权重注入 —— 已修
- `GenericMode::contextBlock()` 只剩通用模式质量门槛（可信）；新增 `dataBlock()`：`UntrustedData::NOTICE` + `<reference_data kind="research_notes">` / `<reference_data kind="attachments">`（`UntrustedData::wrap` 已转义闭合标签）。
- `PromptAugment::apply()` 把数据块放到 **user 消息开头**（「以上是参考数据；下面是本次任务」分隔，任务在后）；新增 `data()` / `withData()`，能力匹配（FitService）与需求书（SpecWriter）也改成放 user 消息。系统提示里不再有外来内容。

### P2-7 本地抽取无上限（压缩炸弹）—— 已修
- `LocalExtractor`：zip 最多读 200 个匹配条目、单条目 ≤20 MB、累计 ≤30 MB；读取长度取「自报大小」与剩余额度的小者（`getFromIndex` 会按长度预分配，不能直接给上限——第一次全量测试就因此 2G 内存爆掉，已改）；自报为 0 或超限的跳过。PDF 每个流 `gzuncompress / gzinflate` 带 4 MB 上限，最多 2000 个流、累计 30 MB。

### P2-8 附件不清理、无企业总量上限、上限有竞态 —— 已修
- 上传：按企业 `Cache::lock('ai:attach:company:{id}')` 把「数个数 / 算总量 + 落盘 + 建记录」做成原子；新增每企业总量上限 `AI_ATTACH_MAX_COMPANY_MB`（缺省 2048，0 = 不限）；建记录失败删掉已落盘文件。
- 清理：`AttachmentService::prune()` + 命令 `php artisan ai:attachments-prune [--days=] [--limit=2000]`，删超过保留期（`AI_ATTACH_RETENTION_DAYS`，缺省 90 天）的、所属会话已删（含软删）的附件，文件与记录一起删。08 写 `/etc/cron.d/jdy2-ai-attachments-prune`（每天 03:20，运行用户，flock），日志 `$JDY2_LOG/ai-attachments-prune.log`；jdy2.conf 可设 `JDY2_AI_ATTACH_RETENTION_DAYS` / `JDY2_AI_ATTACH_MAX_COMPANY_MB`。

### P2-11 page-internal 与网关 / 写死系统共用 AI_INTERNAL_TOKEN —— 已修
- 新口令 jdy2.conf `JDY2_PAGE_INTERNAL_AI_TOKEN`（08、22 都 `ensure_conf_secret … 32`，谁先跑谁生成），两边 .env 都写 `PAGE_INTERNAL_AI_TOKEN`，各自跑完用 `env_same` 与对方比对，只报一致 / 不一致，不打印。
- page-service `RequireAiInternal` 只认 `assistant.page_internal_ai_token`（不再认 AI_INTERNAL_TOKEN；空 = 一律 403）。ai-service `PageServiceClient` 改带 `ai_models.page_service.internal_token`；没配 / 发布人 userId≤0 时不调用（顺手修 RA「其它小问题」第 1 条，不再冒充 1 号用户）。
- page-service 的 `AI_INTERNAL_TOKEN` 仍保留，用于它调 ai-service 记点数、查额度（方向相反，不变）。

### P2-12 主链路发给 Kimi 不受外部 AI 授权约束 —— 按总控定：维持现状，写明
- `views/ai-system/components/context-settings-dialog.vue`（AI 系统设置 →「附件与联网」）加授权说明：AI 生成主链路（澄清、目录、字段、能力匹配、需求书、演示数据等）一直使用第三方大模型（DeepSeek、Kimi 等），需求描述与表单结构会发给这些模型；这部分不受两个开关与「外部 AI 授权」约束，外部 AI 授权只约束附件与联网。

### 顺手修的（不在必修清单里，改动都很小）
- **P2-9**：`AttachmentService::analyze()` 识别前也核「AI 系统设置 → 附件」开关，关了直接 failed、不外发。
- **P2-10**：`KimiFiles` 上传 / 取正文的 `ConnectionException` 包成 `DeepSeekException::transport`，附件会退回本地抽取，主备状态也记得上。
- **P2-13**：`ExternalAiGate` 注释与代码对齐（表不存在 = 读异常 = 禁止），并注明只开总开关时图片 / 文件仍需另勾。

## 2. 验证（服务器 /tmp/jdy2-xa，用完已删）

| 项 | 结果 |
|---|---|
| ai-service 全量 | sqlite 内存库，composer dev：**897 个全过**（原 886 + 本次新增 / 拆分 11） |
| page-service 全量 | **25 个全过**（原 24 + 本次 1） |
| 网关全量 | /opt/jdy2/newcube 副本叠当前 overlay + 补丁、`.env.example`、sqlite 内存库：280 个，**失败 18 个**，与存量清单逐类相同（Dashboard×5、FormDesigner×1、Forms×5、MemberMenuGrant×2、SystemApps×4、SystemColumns×1）；本包没改网关文件 |
| 前端 | /opt/jdy2/vueweb 副本（软链 node_modules）叠当前全部 overlay：patch-upstream 连跑两次，第二次**新打 0 处**；`vite build --mode prod` **成功**；`vue-tsc --noEmit --skipLibCheck` 里本包改的 3 个前端文件（ai-models/index.vue、ai-context.ts、context-settings-dialog.vue）**0 条** |
| 脚本 | `bash -n` 08 / 22 通过；08 回填与 22 copy_key 用本地 bash 桩跑过四种情形（见第 1 节 P1-1）；没有在服务器上执行 |

新增 / 改的用例：
- `AiModelsGatewayTest`：Kimi 参数类 400 换备用 + 熔断 + 日志原因；DeepSeek 主时 400 不换；缺省 deepseek 主 / 写 kimi 时 Kimi 主（重新载入配置文件核）；`probe-providers` 只给平台超管、不泄密钥、记平台企业（9）`ai_model_probe`、不判额、调完清上下文、失败原因码、不触发熔断。
- `AiResearchTest`：pending 占名额（第 3 条 skipped、不扣点）、接口 409、卡死 15 分钟的 pending 让位。
- `AiFitTest`：改判受规则限量 / 禁止与单会话上限，改名不算新增，改走不受限。
- `AiFitGenericModeTest`：外来内容不在系统提示、在 user 消息的 `<reference_data>` 里且在任务之前；外来内容里的 `</reference_data>` 被转义。
- `AiAttachmentsTest`：PDF 炸弹流 / 超多 zip 条目被截住；企业总量上限、跨企业不受影响；prune 删过期与会话已删的、留其它；关附件后重试不外发；Kimi 连不上退回本地抽取。
- `AiCustomPageTest`：带的是专用口令。page-service `SpecRunsTest`：AI_INTERNAL_TOKEN 进不了 page-internal；自动发布前权限被收（降级 / 撤设计权限）不发布。
- `ai-service/phpunit.xml` 加 `AI_MODELS_PRIMARY=kimi`（AG1 的主备用例按 Kimi 主写）；`page-service/phpunit.xml` 加 `PAGE_INTERNAL_AI_TOKEN`。

## 3. 部署要加的

- **jdy2.conf**：都可不手写——08 自动追加 `JDY2_AI_PRIMARY=deepseek`；08 / 22 自动生成 `JDY2_PAGE_INTERNAL_AI_TOKEN`。可选：`JDY2_AI_ATTACH_RETENTION_DAYS`（90）、`JDY2_AI_ATTACH_MAX_COMPANY_MB`（2048）、`JDY2_PAGE_AI_KEYS_OVERWRITE`（只在轮换页面服务密钥时临时写 1）。`server/jdy2.conf.example` 已补说明。
- **顺序**：同步代码 → `08-ai-service.sh` → `22-page-service.sh` → 前端（apply-overlay frontend / 05）。08 与 22 都要跑：专用口令要两边都写上，否则 page-internal 403，自定义页面停在「待生成」（可重试，不丢需求书）；08 末尾与 22 都会报「专用内部口令一致 / 不一致」。
- **cron**：08 新写 `/etc/cron.d/jdy2-ai-attachments-prune`（每天 03:20）。无新迁移。
- 线上现状（jdy2.conf 无 Kimi 键、page .env 有 MOONSHOT_API_KEY）跑 08 后：ai-service 有 KIMI_API_KEY、jdy2.conf 回填 `JDY2_PAGE_MOONSHOT_API_KEY`（同一把），**生成主链路仍是 DeepSeek 主、Kimi 备**，直到按第 5 节切换。

## 4. 其余 P2 与小问题：接受 / 后续

| 编号 | 结论 | 理由 |
|---|---|---|
| P2-2 每会话费用上限没算整理笔记的 token | **后续** | 次数上限（默认 6）现已原子生效，是主闸；费用上限是第二道。要算准需按会话 ref 汇总 ledger 的整理型号点数（整理走 fast 用途、型号随主备变），放到下一轮计费口径统一时做；在此之前把 `AI_RESEARCH_MAX_POINTS_PER_SESSION` 理解为「只含按次搜索费」 |
| P2-6 自动发布到全员可看的栏目 | **接受（后续可收窄）** | 沙箱与按查看人取数没放宽，看到的只是查看人本来就有权限的数据；本包已补「发布前复核设计权限」（P2-4）。收窄 member_scope 会改变 A9 已定的「自动发布可用」口径，需产品定；建议后续加企业开关「自动生成的页面只发给发布人，管理员确认后放开」 |
| P2-9 / P2-10 / P2-13 | **已修**（见第 1 节「顺手修的」） | 改动小、风险低 |
| P2-14 Kimi 文件抽取恢复收费后平台垫付 | **接受，列上线清单** | 官方目前限时免费；上线清单加「每月核对 Kimi 账单，收费后设 `AI_ATTACH_POINTS_PER_FILE`」。「探测」的点数已记到平台企业，可在平台账本里按 `ai_model_probe` 看 |
| 小问题：page-service `config/models.php` 熔断 env 为 0 时无下限 | **后续** | 只有运维手工写 0 才触发；不在本包必修清单，避免动页面服务模型层 |
| 小问题：PageServiceClient userId=0 发 X-User-Id: 1 | **已修**（见 P2-11） | |
| 小问题：08 `KEY=""` 当有值 | **已修**（见 P1-1） | |
| 探测只发文本 | **接受** | 看图端点也只发一句文本（验证密钥、型号与参数）；没带图片，避免对 1×1 图的拒收误报。看图真实效果在 studio 上传一张图核 |

## 5. 首次部署后切到 Kimi 主的步骤（总控照做）与体检

1. 跑完 08 / 22 后，平台超管登录 → 平台管理 →「AI 模型主备」，顶部应显示「当前缺省主模型：原模型（DeepSeek）主、Kimi 备」。
2. 点「探测全部提供方」（会消耗少量点数，记平台企业）。看结果表：Kimi 每一行「通过」且「回复是 JSON」→ 表头标签「Kimi 全部通过，可以切为主模型」。失败行会写原因：`param_rejected`（参数不被接受，多半是 json_mode → jdy2.conf 无对应键，需在 ai-service/.env 设 `KIMI_JSON_MODE=false` 后重跑 08 再探）、`model_not_found`（型号名不对 → `JDY2_AI_KIMI_CHAT_MODEL`）、`auth`（密钥）、`quota`（余额 / 限流）。
3. 切换，二选一：
   - 长期：jdy2.conf 把 `JDY2_AI_PRIMARY=deepseek` 改为 `JDY2_AI_PRIMARY=kimi`，重跑 `bash /opt/jdy2/bin/08-ai-service.sh`（日志里「主模型：kimi（Kimi 主、原模型备）」）；
   - 立即：在该页「生成主链路」「轻量判断」「看图」三张卡的切换下拉里选「固定用 Kimi · …」（存在 `ai_model_pins`，立即生效；Kimi 失败仍自动换备用）。
4. 观察：`grep -h 'ai.llm.failover\|ai.llm.primary_resting' /opt/jdy2/ai-service/storage/logs/laravel-*.log | tail`，看 `reason` / `reason_text`；Kimi 参数类报错会自动换 DeepSeek 并在连续 3 次后熔断 300 秒。
5. 切回：jdy2.conf 改回 `deepseek` 重跑 08，或在页面切换里选「自动（主模型优先）」（若钉过 Kimi，要先选回自动）。

体检（都不打印密钥）：
```bash
grep -E '^(JDY2_AI_PRIMARY|JDY2_AI_KIMI_API_KEY|JDY2_PAGE_MOONSHOT_API_KEY|JDY2_PAGE_INTERNAL_AI_TOKEN)=' /opt/jdy2/jdy2.conf | awk -F= '{print $1": "(length($2)>0?"有":"空")}'
grep -E '^AI_MODELS_PRIMARY=' /opt/jdy2/ai-service/.env
bash -c 'source /opt/jdy2/bin/lib.sh; env_same PAGE_INTERNAL_AI_TOKEN /opt/jdy2/ai-service/.env /opt/jdy2/page-service/.env && echo 专用口令一致 || echo 不一致'
# page-internal 不认 AI_INTERNAL_TOKEN（应 403；值在 bash 变量里，不回显）
bash -c 'source /opt/jdy2/jdy2.conf; curl -s -o /dev/null -w "%{http_code}\n" -H "X-Ai-Internal-Token: $JDY2_AI_INTERNAL_TOKEN" -H "X-Company-Id: 1" -H "X-User-Id: 1" http://127.0.0.1:${JDY2_PAGE_PORT:-9224}/api/v1/page-internal/spec-capability'
cat /etc/cron.d/jdy2-ai-attachments-prune; tail -3 /opt/jdy2/logs/ai-attachments-prune.log 2>/dev/null   # 日志目录按实际 $JDY2_LOG；第二天 03:20 后才有记录
```
