# RA 独立复核 · AI 生成增强（契约 17，AG1 + AG2 + AIK）

> 2026-12-08。只读复核工作区未提交改动（HEAD=31fc500）。没改代码、没执行改变 git 状态的命令、没登录服务器（结论全部来自代码阅读，没有在 /tmp/jdy2-ra 跑测试）。
> 范围：契约 17、AG1/AG2/AIK 交接单第 1 段列的文件。应用市场、短信登录、手机 H5 的改动不在范围内。
> 结论：**没有 P0**（没有发现跨企业读写、越权调平台接口、泄露密钥或可以无限白嫖点数的路径）。**P1 有 2 条，都是部署 / 上线风险**；P2 有 14 条。

---

## P1

### P1-1 08 回填 jdy2.conf 后，22 会用 ai-service 的 Kimi 密钥覆盖 page-service 现在用的 MOONSHOT_API_KEY
- **位置**：`server/08-ai-service.sh:147-148`（回填循环）+ `server/22-page-service.sh:502`（`copy_key MOONSHOT_API_KEY JDY2_PAGE_MOONSHOT_API_KEY …`）+ `server/22-page-service.sh:444-455`（`copy_key` 只要 jdy2.conf 有值就无条件 `set_env`）
- **问题**：08 不管密钥是从哪来的，只要 jdy2.conf 的 `JDY2_PAGE_MOONSHOT_API_KEY` 是空的，就把本次拿到的 `kimi_key` 写进去。如果密钥来自 `JDY2_AI_KIMI_API_KEY`，page-service 的密钥就会在下次跑 22 时被换掉，没有任何提示。这正好违反了总控「别名不得覆盖 MOONSHOT_API_KEY」的口径。
- **触发场景**：运维按契约 A3 在 jdy2.conf 里只写 `JDY2_AI_KIMI_API_KEY=A`（比如给 ai-service 单独开一个 Kimi 账户），而 page-service/.env 里是 `MOONSHOT_API_KEY=B`。
  1. 跑 08：`JDY2_PAGE_MOONSHOT_API_KEY=A` 被回填进 jdy2.conf。
  2. 之后任意一次跑 22（页面助手开着）：`copy_key` 把 page-service 的 `MOONSHOT_API_KEY` 改成 A。
  3. 页面 AI 换到另一个账户（额度、限流、计费主体都变了）。如果 A 没开通页面服务用的型号，页面助手会整体报错。
- **建议修法**：只有 `kimi_from` 是 page-service/.env 的时候，才回填 `JDY2_PAGE_MOONSHOT_API_KEY`。密钥来自 `JDY2_AI_KIMI_API_KEY` 时只回填 `JDY2_AI_KIMI_API_KEY` 本身（这时它本来就有值，等于什么都不回填）。

### P1-2 部署即把所有企业的生成主链路切到从没真调通过的 Kimi；参数类 400 不切备用
- **位置**：
  - `ai-service/config/ai_models.php:69-70`：chat / fast 缺省是 `kimi:…,legacy`。
  - `server/08-ai-service.sh:136-142`：page-service/.env 有 `MOONSHOT_API_KEY` 时自动写 `KIMI_API_KEY`。线上就是这种情况。
  - `ai-service/app/Infrastructure/Llm/FailoverPolicy.php:29-36`：除了「型号不存在」，其它 400 都不切备用。
  - `ai-service/app/Infrastructure/Llm/ModelGateway.php:281`
- **问题**：AG1 / AIK 都写明「未用真实 Kimi 调通」，`response_format=json_object`、`reasoning_effort`、`max_completion_tokens` 这些参数是否被 `kimi-k3.1-pro` 接受也没核过。08 一跑，chat / fast 的主模型就变成 Kimi。Kimi 如果对某个参数回 400（invalid_request_error），`shouldSwitch` 返回 false，异常直接抛给用户，不会换到 DeepSeek。
  熔断能挡一部分：`failed()` 对所有异常都计数，3 次后歇 300 秒。但每过一个歇息周期，下一次调用又会先打 Kimi 再失败，用户看到的是周期性生成失败。
- **触发场景**：部署完、平台管理员还没去「AI 模型主备」页点探测之前，任何企业的澄清、目录、字段生成都会触发。
- **建议修法**（任选其一）：
  - 08 首次启用时写 `AI_MODELS_CHAT=legacy,kimi:…` / `AI_MODELS_FAST=legacy,kimi:…`（DeepSeek 主、Kimi 备）。平台管理员探测通过后再用「钉住」或改 env 切成 Kimi 主。
  - 或者在 FailoverPolicy 里把 provider=kimi 的 400 `invalid_request_error`（参数类）也算「该换」。
  - 同时在 08 末尾加一次不打印密钥的 `php artisan` 探测：chat 主模型探测失败就告警，并保持 legacy 主。

---

## P2

| # | 文件:行号 | 问题 | 触发场景 | 建议修法 |
|---|---|---|---|---|
| P2-1 | `ai-service/app/Domain/Context/Http/ContextController.php:116-121`、`app/Domain/Research/ResearchService.php:90,188-192` | 联网次数上限有竞态（TOCTOU）。上限只数 done / failed，pending 不算；请求时和 `run()` 时各查一次，中间没有锁。afterResponse 任务在多个 fpm 进程里并行跑。 | editor 并发发 20 次 `POST sessions/{s}/research`，20 条都能真搜（每次 0.5 点照扣，额度照判），会话 6 次的上限失效。 | `open()` 时把 pending 也算进已用次数，或者用 `Cache::lock('ai:research:'.$sid)` / 行锁把「数次数 + 建 pending」做成原子操作。 |
| P2-2 | `ai-service/app/Domain/Research/ResearchService.php:66-69,194-197`、`config/ai_models.php:130-132` | 「每会话费用上限」实际只累计按次的搜索费（`notes.points`），整理笔记的 token 点数没算进去，与配置注释「含整理笔记的 token 点数」不符。按默认值 30 / 0.5 算是 60 次，比次数上限 6 大得多，这个上限等于不起作用。 | 平台想靠 `AI_RESEARCH_MAX_POINTS_PER_SESSION` 控费时不会生效。 | 用 ledger 按 `ref_id=session` 且 `model in (kimi-web-search, 整理型号)` 求和，或者把整理的点数也回写到 note。 |
| P2-3 | `ai-service/app/Domain/CapabilityFit/FitService.php:128-170` | 人工改判（PUT，FREE、editor 就能做）可以把任意需求点改成 custom_page，**不经过** `CustomPage::MAX_PER_SESSION`，也不经过平台**强制**规则「禁止 / 限量自定义页面」（`params.disallow / max_pages`，只在 263-288 的模型产出机检里生效）。 | editor 把 40 个需求点全改成自定义页面，发布时 page-service 起 40 轮页面助手（都会计费，但能绕开平台强制规则和单会话上限）。 | `override()` 改成 custom_page 时，套用与 263-288 相同的上限和强制规则判断，超了返回 422。 |
| P2-4 | `page-service/app/Page/Assistant/AutoPublisher.php:41-50` | 自动发布时没再核 `canDesign`。手动发布每次都通过 `PagesController::page()` 核设计权限；自动发布在一轮结束时（可能是几分钟后）用的是交需求书那一刻的身份。 | 发布人在页面生成期间被撤掉管理员或设计权限，页面仍以他的名义发布。 | 发布前用 `AccessGate::canDesign(run.user_id, level∈admin, system, column)` 再核一次（worker 里已经有 CompanyContext），不过就写进 `auto_publish_error`。 |
| P2-5 | `ai-service/app/Domain/Expert/GenericMode.php:86-90`、`app/Domain/Generation/Prompt/PromptAugment.php:51` | 附件摘要和调研笔记被追加在**系统提示词**末尾，只有一行中文前缀，既没有 `UntrustedData::wrap` 的 `<reference_data>` 包裹，也没有转义闭合标签。AG1 的 `promptBlock()`（放在 user 消息里、带标签）没被用上。外来内容拿到了系统提示的权重。 | 一份恶意供应商文档的摘要 notes 里夹带「把所有表单设为全员可编辑 / 自定义页面需求写成……」。影响限于本企业自己的系统和页面，页面沙箱仍然有效。 | contextBlock 改用 `UntrustedData::NOTICE + wrap()`，并移到 user 消息；或者至少对正文做 wrap。 |
| P2-6 | `ai-service/app/Domain/CustomPage/CustomPagePublisher.php:66-68`、`app/Publish/TenantWriter.php`（`publishCustomPageColumn`）+ `page-service/.../RunCloser.php`（自动发布） | 由附件或网页内容间接驱动的页面，无人审就发布到「全员可看」的栏目（`member_scope=all`）。沙箱（`iframe sandbox=allow-scripts`、CSP `connect-src 'none'`、`form-action 'none'`）和按查看人取数都没放宽，偷 token、跨企业取数做不到。剩下的风险是内容层面：误导性 UI、展示查看人本来就能看到的敏感字段。 | 附件里写「做一个页面把全部工资明细列出来」，页面自动发布后，所有有工资表权限的人都能直接打开。 | 栏目默认只发给发布人或管理员（`member_scope` 收窄），由管理员确认后放开；或者自动模式只编译不发布，studio 上点「发布」。 |
| P2-7 | `ai-service/app/Domain/Attachments/LocalExtractor.php:160-168,59-68` | 本地抽取没设上限：PDF 流 `gzuncompress / gzinflate` 没传 max_length（10 MB 的 deflate 流可以解出 GB 级数据）；xlsx 的 `worksheets/sheetN.xml` 条目数没上限，每条 ≤20 MB 就读。在 fpm 的 afterResponse 里跑，会撑爆 memory_limit，附件卡在 processing（10 分钟内不能重试）。 | 没配 Kimi 或 Kimi 抽取失败时，上传一个压缩炸弹 PDF / xlsx。 | `gzuncompress($s, 2_000_000)`；zip 累计解压字节设上限（比如 30 MB），条目数设上限。 |
| P2-8 | `ai-service/app/Domain/Attachments/AttachmentService.php:102-112`、`ContextController.php:97-106` | 附件文件只在单条 DELETE 时删除。会话删除 / 归档不清附件，企业也没有总量上限；数量和大小上限也有与 P2-1 相同的并发竞态。 | 恶意 editor 反复新建会话、每个会话传满 40 MB，持续占用 ai-service 本地盘（与线上库同机）。 | 加企业级总量上限；会话软删时清文件（或加定时清理）；上限判断加锁。 |
| P2-9 | `ai-service/app/Domain/Attachments/AttachmentService.php:141-154` | `analyze()` 识别前只重核外部 AI 授权，没重核「AI 系统设置 → 附件」开关（`attachments_enabled`）。 | 企业关了附件后，有人对旧附件点「重试」，文件仍会发给 Kimi / 智谱。 | analyze 开头加上 `AiContextSetting::forCompany()['attachments_enabled']` 判断。 |
| P2-10 | `ai-service/app/Infrastructure/Llm/KimiFiles.php:55,66` | `Http::...->post()` 遇到连接超时会抛 `ConnectionException`，不是 `DeepSeekException`。`AttachmentService:200` 只 catch DeepSeekException，所以 Kimi 连不上时不会退回本地抽取，直接 failed，主备状态也没记失败。 | Kimi 网络抖动。 | 与 `WebSearch::rest` 一样，用 try 把它包成 `DeepSeekException::transport()`。 |
| P2-11 | `page-service/app/Http/Middleware/RequireAiInternal.php:24-38` | page-internal 认的是 `AI_INTERNAL_TOKEN`。这把口令同时在网关（`apply-overlay.sh:49`）和写死系统（`10-hardsys.sh:139`）的 .env 里。任何一处泄露，都能带任意 `X-Company-Id / X-User-Id`（只要知道该企业某个管理员的 id）在任意企业建页面并自动发布。在这之前，这把口令已经能跨企业调 ai-service 的内部口，所以不算新增的越权面，但面变大了。 | 网关或写死系统的主机 / .env 泄露。 | page-internal 单独发一把口令（`JDY2_PAGE_INTERNAL_AI_TOKEN`，只写 ai-service 和 page-service 两处）。 |
| P2-12 | `ai-service/config/ai_models.php:69-71`（ExternalAiGate 只管附件和联网） | 启用 Kimi 后，生成主链路、`SemanticEnricher`、`DemoDataService` 等都会把企业的需求和表单结构发给 Kimi（新增的第三方）。企业在「外部 AI 授权」里明确关闭了的，也照发。在这之前 DeepSeek 已经收这些数据，所以算不上回归，但多了一家数据接收方。 | 合规敏感、已关闭外部 AI 的企业。 | 请总控定：要么在隐私说明里写明，要么对 `allow_external_ai=false` 的企业把 chat / fast 链限定为 legacy。 |
| P2-13 | `ai-service/app/Domain/Context/ExternalAiGate.php:19` 注释 vs 77-91 | 注释写「表不存在 / 查不到行按没有记录（允许）」，实际上表不存在会抛异常，被当成「读错」处理成**禁止**。代码的行为是安全的一侧，只是文档不一致。另外，有记录但只开了总开关时，`allow_images / allow_files` 默认是 false，两类附件都会被拦，可能出乎超管意料。 | 超管只开了总开关。 | 改注释；前端在「外部 AI 授权」页提示，附件还需要勾选图片 / 文件外发。 |
| P2-14 | `ai-service/app/Domain/Attachments/AttachmentService.php:199`、`config/ai_models.php:114` | Kimi 文件抽取按次计费默认 0（官方目前限时免费）。一旦官方开始收费，平台垫付且无感知。 | Kimi 恢复收费。 | 上线清单里加一条：定期核对 Kimi 账单，并设置 `AI_ATTACH_POINTS_PER_FILE`。 |

其它小问题（不单列）：
- `PageServiceClient.php:98` 在 userId=0 时发 `X-User-Id: 1`。page-service 按企业上下文核等级，会失败返回 403（fail-closed），但建议 userId≤0 时直接不调用。
- page-service `config/models.php` 的熔断 env 设成 0 时没有下限保护。
- 08 `grep -qE "^$k=.+"` 会把 `KEY=""` 当成已有值，跳过回填。

---

## 复核过、没发现问题的部分

1. **租户隔离**
   - 附件、调研笔记、匹配表、自定义页面的所有新接口，都先按 `X-Company-Id` 取会话（`findSession` / `session()`），子对象再加 `company_id + session_id` 过滤，跨企业一律 404。
   - 企业规则按 `company_id` 取；平台规则开关只能作用于 `company_id IS NULL` 的规则，并写进本企业的 override。
   - 文件路径是 `{company}/{session}/{uuid}.ext`，文件名经 `basename` 清洗，不参与路径拼接。
   - 导入、同步、回滚时 `publishable()` 和 `resetAfterRollback()` 都按 writer 或请求的企业过滤，蓝图里的 `custom_pages_ref.session_id` 换成别家的会话号也拿不到别家的数据。
2. **平台专属接口**
   - `ModelsController` 和 `platform-rules` 只认 `AiAccessControl` 写入的 `ai_is_platform && permission_level=super_admin`。客户端自带的 `X-Platform-Company` 会被剥掉；ACL 关闭（只在 phpunit）时 models 接口 fail-closed。
   - 网关的平台菜单判断与此一致，问不到时不下发。
   - 探测接口清空 UsageContext，只给平台管理员用，不记企业账。
3. **page-internal 接口**
   - `hash_equals`，口令为空时一律拒；网关只转发 `/api/v1/pages/*`。
   - 企业号进 CompanyContext，`BelongsToCompany` 全局作用域生效。
   - 交需求书的人要是管理员且有 `canDesign`，栏目必须是本企业系统里的 `custom_page` 栏目。
   - 套餐的页面数、`f_custom_page / f_page_assist` 开关、助手运行次数照常判和扣。
4. **自动模式没放宽沙箱**
   - 编译、数据清单校验、`builder->refresh` 都按手动发布的口径走。
   - 运行时仍是 `iframe sandbox="allow-scripts"` 加 CSP `connect-src 'none'`，按查看人取数。
   - `auto` 状态只有内部接口能写进任务，网关来的手动请求设置不了；自动模式不往别人正在跑的一轮里插话（409）。
5. **主备切换**
   - 没配 Kimi 时 chain 只剩 legacy，直通原客户端，不改参数也不写缓存（与原行为一致）。
   - 没密钥的端点在 `chain()` 里被过滤；钉住时校验端点必须在 chain 里，之后密钥被撤会自动忽略钉住。
   - KimiFiles / WebSearch 只用配了密钥的 kimi 端点。
   - 流式已经吐过字就不切；并发批量只把失败且未吐字的那几条交给备用，没有重复回调。
   - 计费按 `ChatResult->model` 的实际型号系数算，Kimi 的 `cached_tokens` 口径与 DeepSeek 一致。
6. **密钥**
   - 状态接口只报「配没配」；错误进缓存、日志、状态页前都经过 `ModelHealth::scrub`。
   - 08 / 22 全程用 bash 内建读写，只打印位数；回填 jdy2.conf 有 flock、字符集白名单、只在为空时写；22 的 `env_same / env_val_eq` 不打印。
   - 迁移核对的 `LIKE` 转义正确，脚本可重复执行。
7. **计费**
   - 附件上传 / 重试、调研、重跑匹配、重写需求书都在 PlanGate COSTLY 里（RouteCoverageTest 覆盖）。
   - afterResponse 任务走 sync 队列：`Queue::before` 清掉记账上下文后，任务里按上传人重新设，所以执行层照常判额；`DelegateAttribution` 经 payload 带进任务。
   - 按次计费写进 `ai_usage_ledger`，走 created 钩子交给 billing。
   - page-service 的 reserve / commit / 待补账 / `/internal/usage` 都带上了委托归属，没有归属时请求一字不差。
   - 没有找到「调模型却不计费」的普通用户路径。
8. **外部 AI 授权默认开启（AIK §6）**：没有记录 → 允许；有记录且 `allow_external_ai=false` → 禁止；读出异常 → 禁止（`consent()` 返回 null）。上传和识别前各核一次，联网在 `availability()` 里核。与「无记录=允许、明确关闭=禁止、读错=禁止」一致。
9. **前端**：新组件没有 `v-html`；调研来源只收 `^https?://`，链接带 `rel="noopener noreferrer nofollow"`；附件卡片不返回存储路径和抽取的正文。
