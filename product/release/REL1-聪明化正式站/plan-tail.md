## 4. 发布步骤（正式站）

> 角色：一个「发布执行者」照本节做，主会话每步后自己 curl 复核。全程 ssh 经 `-J root@110.42.0.134`；连接要稀疏（今天连续多次连接时 edge 出现过一次 connection reset），每台机器一次连上做完一段再断。不经公网域名扫资源（只 curl 几个页面）。php/artisan 一律 `sudo -u nginx`。
> 发布包**全部从开发服取**（/opt/jdy2/ai-service、/opt/jdy2/docgen-service 现版 + /root/jdy2-pre* 里的换回版本），不从本机 git 工作区取。

### 4.0 前置条件（任何一条不满足就不开始）
1. F5（H1–H9）独立复测通过，且开发服在复测之后没有新的 ai-service / docgen 部署（比对 §5 演练时记下的开发服文件指纹）。
2. §5 演练通过（后端全套 + 关开关跑同步测试 + 前端合并构建）。
3. 用户对 §6 第 1、2 条有答复（计划模式原子同步是否关、XA 是否一起上）。
4. 选在正式站 AI 空闲时：只读查 `jobs` 表没有被占用的任务、`ai_gen_import_runs` 没有 running、最近 10 分钟 ai_gen_messages 没有新消息。今天正式站共 44 个会话，最新一个 12-18 14:42 创建，说明有人在用。
5. 正式站各机磁盘 ≥ 5G（.9 现有 21G 可用）。
6. 从 .6 只读探 `curl -s -o /dev/null -w '%{http_code}' http://172.16.0.9:9223/`（docgen 可达，任意非 000 即可）。

### 4.1 备份（每台机器，备份目录 /root/jdy2-preREL1-<时间>/，700）
| 机器 | 备份内容 |
|---|---|
| .6 / .7 / .9 | ai-service：发布清单里**已存在**的 109+12 个文件 tar（保留属主权限）、清单里新文件路径表 new-files.txt（回滚删除用）、ai-service/.env（600）；docgen-service 6 个文件 tar；/opt/jdy2/src/ai-service、src/docgen-service 同名文件（如一并更新） |
| .8（库） | `jdy2_newcube_ai` 的 migrations、ai_gen_sessions、ai_gen_messages、ai_gen_import_runs、ai_gen_proposals、ai_gen_blueprints、ai_experts、ai_expert_packs、ai_expert_knowledge 的 mysqldump（--single-transaction，gzip，gzip -t 校验） |
| .5 / .6 / .7 | 当前 vueweb/dist 不动，新包另放 dist.new-rel1，切换时旧的改名 dist.prev-rel1-<时间>（已有的 dist.prev 不删） |
| .9 | 前端构建用的副本 /opt/jdy2/vueweb-rel1（从 vueweb 复制 src + 配置，node_modules 用软链或复制） |
每份备份旁放 rollback.sh（§4.4），先跑一遍 `bash -n` 检查语法。

### 4.2 发布清单（文件）
- ai-service：**附录 A 第 4 列不是「不发」的那 254 个**（取自开发服 /srv/jdy-work/REL1/ship.tsv：第 4 列「dev」= 开发服 /opt/jdy2/ai-service 现版；其余列名 = 换回版本来源；ModifyService 用 /srv/jdy-work/REL1/overrides/ 里拼好的那份，发布前再用开发服现版重拼一次，确保只差 historyText 一个方法）。不发附录 A 里标「不发」的 38 个。
- docgen-service：§3.1 的 6 个（取自开发服 /opt/jdy2/docgen-service）。
- 前端：.9 上合并后构建的整个新 dist（§3.2）。
- 打包前用 md5 再比一遍：开发服现版与演练时记下的指纹一致；正式站要被替换的文件与本方案记录的正式站指纹（/srv/jdy-work/REL1/prod-ai.md5）一致，不一致就停（说明期间有人动过）。

### 4.3 顺序
| 步 | 在哪 | 做什么 | 做完马上查 |
|---|---|---|---|
| 1 | .8 | §4.1 库备份 | gzip -t 过 |
| 2 | .6/.7/.9 | 文件与 .env 备份 | tar 可列出、文件数对得上 |
| 3 | .6/.7/.9 | 改 ai-service .env：加 AI_PLAN_MODE、AI_PLAN_ATOMIC_SYNC（false）、DOCGEN_GATEWAY_TOKEN（从 .9 docgen .env 取，经管道不落盘不打印）、.6/.7 加 ATOMIC_DOCGEN_URL；属主权限还原 root:nginx 640。**此时还是老代码，老代码不读这些键，无影响** | `grep -c` 键名存在；开关值可以打印（false 不是秘密） |
| 4 | .9 | `sudo -u nginx php artisan migrate --force`（老代码 + 新表 / 新列，无影响） | migrations 表多 6 行；`SHOW TABLES LIKE 'ai_cube%'` 等存在 |
| 5 | .9 → .6/.7 | docgen 6 个文件：先放临时名、install root 644（照原属主权限）、再 mv 改名；reload php8.3-fpm | docgen 进程 / cron 正常；`php -l`（sudo -u nginx）；curl 首页 200 |
| 6 | .9（worker 机）→ .6 → .7 | ai-service 254 个文件：同 docgen 做法（新目录 755、文件 644 root）；`php -l` 全过后 reload php8.3-fpm；**.9 上 `sudo -u nginx php artisan queue:restart`**（只在 .9，worker 在 .9）。三台尽量在 2 分钟内做完，避免 .6/.7 新旧代码混跑（数据库结构两边都兼容，混跑几分钟不致命） | `find storage bootstrap/cache -user root` 为空；`sudo -u nginx php artisan route:list | wc -l` 有数；`tinker` 只读打印 config('points.enabled')、config('ai_models.plan.enabled')、config('ai_models.plan.atomic_sync')、config('cube_build.enabled') 全为 false，config('atomic.docgen_token') 非空（只打印长度） |
| 7 | .9 | `sudo -u nginx php artisan db:seed --class=AiExpertSeeder --force` | `SELECT code,status,max(version)`：5 位专家，mfg_quality / project_management 为 active |
| 8 | .9 → .5/.6/.7 | 前端：新 dist（权限 755/644 root）复制到各机 dist.new-rel1，**以当前 dist 为底叠加新文件，不删旧 chunk**（用户正开着的旧页面还要能按需加载旧 chunk）；两次 mv 切换；把合并后的源码同步回 .9 /opt/jdy2/vueweb/src（只同步本次文件） | 见 4.5 |
| 9 | .6/.7/.9 | （建议）把 ai-service、docgen 本次文件同步到 /opt/jdy2/src/ 下同名目录，保持与运行目录一致（目前两者逐字节相同） | md5 一致 |

### 4.4 回滚（逐步，按做过的步骤倒序）
| 回滚哪步 | 做法 | 影响 |
|---|---|---|
| 8 前端 | 各机 `mv dist dist.bad-rel1 && mv dist.prev-rel1-<时间> dist`；.9 源码从备份还原 | 立即生效，用户刷新即回旧界面 |
| 7 专家 | 用 4.1 的三表 dump 还原（只这三张表） | 还原后两位新专家消失；用过新专家的会话（如有）读专家资料会退回通用 |
| 6 ai-service | 每台：解开备份 tar 覆盖、`xargs rm -f < new-files.txt`（删新文件，脚本里路径必须在 /opt/jdy2/ai-service 内、变量非空才删）、删新建的空目录、reload php8.3-fpm、.9 queue:restart | 新列 / 新表留着，老代码不读 |
| 5 docgen | 6 个文件从 tar 还原，reload | R2 草稿模式、DG1 失效（与今天相同） |
| 4 迁移 | **不回滚**（只加表加可空列，老代码不读；migrate:rollback 会删列）。如必须：按 dump 还原 migrations 表并手工 drop 这 5 张空表 / 2 个列 | — |
| 3 .env | 用备份 .env 覆盖（root:nginx 640），reload | — |
| 全部 | 依次跑 .5/.6/.7 前端、.9/.6/.7 后端的 rollback.sh | 发布后新建的会话 / 消息保留；如有人用新功能建过系统，那部分数据不会自动撤（不回滚业务库） |
触发回滚的条件：任一页面 curl 非 200、ai-service 日志出现新的 ERROR 且与本次文件有关、AI 工作台打不开会话、发布 / 同步失败率明显上升。

### 4.5 发布后核查（主会话亲自复核前 3 项）
1. `curl -s -o /dev/null -w '%{http_code}'` https://jdy.jdyclouds.com/ 、/ai-studio 、/login = 200（只这几个，不扫资源）；新入口 js 200。
2. 各机 dist 755/644 root；index.html 指向新入口；旧入口 index-ByQ0fu2w.js 仍在（叠加）。
3. ai-service：.6/.7/.9 三台 254 个文件 md5 与发布包一致；未发的 38 个仍是正式站原 md5（特别是 AclService 不含「AI 应用权限」字样、没有 SessionOwner.php、没有 Context/Conversation 目录）。
4. 只读接口（用平台超管已有会话，经浏览器正常访问，不新建 token）：AI 工作台会话列表能看到本企业以前的会话（R1 没生效的标志：超管仍能看到别人建的会话——如果企业里只有一个超管就看自己的）；`/api/v1/ai-generator/acl/me`（ai-service 路由 acl/me）返回里**没有 `apps` 字段**；专家库能看到 5 位专家；没有「先看方案」开关、没有点数页、没有成本核算菜单、没有「AI 应用权限」分组、没有 AI 鼠标浮窗、没有「对话记忆」面板。
5. 开关值（tinker 只读）全为 false（见 4.3 第 6 步）。
6. ai-service、docgen 日志：发布后 30 分钟内无新 ERROR；队列 failed_jobs 无新增。
7. 一次真实冒烟（需用户同意花正式站点数，或用平台测试企业）：新建一个小会话「门店巡检，五六张表」走到出目录 → 确认目录 → 生成 → 发布；看驾驶舱是 AI 设计的、有生成规则（草稿模式）。不做就在报告里写「没做端到端」。
8. 正式站既有已发布系统里的 DATEDIFF 预警公式**不会自动改**（W2 修复只在「同步到系统」时生效），本次不动客户数据。

---

## 5. 演练建议（开发服，省资源做法）

**需要演练**：R1/R3 换回后的组合、关着开关的老同步路径、前端三方合并，在开发服上都没有整体跑过。演练全部只读开发服线上目录，在 /srv/jdy-work/REL1/ 下做，用 jdy-safe-run，持 /root/jdy2-heavy.lock，**等当前复测员的重型任务结束后再跑，同时只跑一个**。不调真实模型，0 点。

1. **后端组装（几分钟）**：`/srv/jdy-work/REL1/ai-service` = 复制 /srv/jdy-work/F5/ai-service（含 vendor 和最新 tests）→ 把 app/config/database/routes/resources/bootstrap 换成「正式站 .6 代码 + 发布清单 254 个」（本机已拼好的目标树可直接 rsync 上去；正式站代码从 .6 读一份，只读）→ 删掉不在目标树里的 dev 独有文件。记下开发服 /opt/jdy2/ai-service 与 docgen 的指纹（防止演练后又有人部署）。
2. **静态检查**：对 254 个文件 `php -l`；`php artisan route:list`（AI_PLAN_MODE=false 等写进隔离 .env.testing，只放开关，不放任何真实口令）。
3. **全套 phpunit（约 4 分钟，JDY_MEM=6G）**：与 F5 基线（2390 个 / 43 失败，/srv/jdy-work/F5/junit.xml）用 `fails.py` 逐条比。**预期新增失败只能是测 R1 / R3 / PT 已换回功能的用例**（R1AiAppPermTest、AiAccessControlTest 新期望、PlanAccess/CubeBuild Access/S11 里会话只给创建人的用例、MemoryTest、ConversationContextTest、PointsGateTest、Rt4、Session 相关…）。逐条确认原因，其余一条都不能多。
4. **关开关再跑同步相关组**：`AI_PLAN_MODE=false AI_PLAN_ATOMIC_SYNC=false` 下跑 `--filter 'Sync|Publish|DocRule|Import|Plan|EditMode|W2|Session'`，确认老同步路径 + R2 生成规则 + W2 精确公式都过；对照同组在开关打开时的结果。
5. **前端合并 + 构建（一次，JDY_MEM=8G，约 4 分钟）**：先把正式站 .9 的 src（只源码，不含 .env）读一份到 /srv/jdy-work/REL1FE/base；先**不加任何改动构建一次**，比较产物入口哈希是否等于 index-ByQ0fu2w.js（相同说明 .9 src 就是线上包源码；不同就要查清 04:40 那次改了什么，再定基底）——这一步需要 VITE 变量与正式站一致，若不便，改为对比 .9 src 与 /root/studio-20261215（各机）里的源码备份；再叠 §3.2 的聪明化改动、跑 ai-studio 的 vitest、构建一次只为验证能编译（用开发服 VITE 变量也行，产物不部署）。正式包在 .9 上用正式站 .env 重新构建。
6. **不建议**在开发服搭一个「正式站版本」实例做浏览器走查：开发服只有一套线上目录，替换会影响复测员和用户的开发环境。如果主会话坚持要做界面走查，只能把合并后的前端包挂在开发服一个临时路径下、连开发服后端看样子（开发服后端带 R1/PT，界面行为会不同，只能看 ai-studio 的渲染）。

预计：后端演练 30–40 分钟（多数在比对失败名单），前端合并 2–4 小时（人工解冲突），构建两次各约 4 分钟。

---

## 6. 待主会话 / 用户决定的问题

1. **计划模式也是「只留开发服」**（老板原话「做完在开发环境，不要上传到正式服务器」），代码拆不掉，本方案按「带代码、`AI_PLAN_MODE=false`」处理，界面上不出现。另外它的「同步到在用系统要么全改要么不改」（原子同步，`AI_PLAN_ATOMIC_SYNC`）算不算计划模式？本方案默认**也关**（正式站保持今天的同步方式）；开着更稳但属于老板没放行的那期。请定。
2. **XA 附件按消息**（12-16 修的「别的对话 / 别的消息也能读到附件」）不在用户点名的单子里，但和聪明化代码缠死、拆不动。建议**一起上**（它是隐私修复，正式站会话 29 出过这个问题）；不同意的话需要另派人从 ChatService/StudioSender/RequirementService/SessionContext/AttachmentTables 里逐段剥离并重测，工期至少半天。
3. **R3 对话上下文**本方案**不上**（已做干净换回）。如果用户这次也同意上，改为：带上 R3 的 13 个后端文件和迁移、前端 dock-context 等 7 个文件，教程问答降本也一起生效。
4. **S 大系统规模**会随聪明化一起生效：正式站以后建系统默认按行业完整体系（标准档 40–60 张，安全生产专家升版），每套花的算力点比以前多（F4 校准：17 张约 152 点）。这是聪明化的一部分，确认即可。
5. 资料库（教程问答）本次不更新：①R4 措辞不能上；②W1「对话里改看板」条目要不要按「审批流」措辞单独补一条；③正式站 .9 与 .6/.7 的 kb/ai.json、scenario.json 本来就不一致（.9 新），要不要顺手对齐。
6. 「回车换行、Ctrl+回车发送」（12-17 的输入框改版）不是聪明化，默认不带，要不要一起上？
7. 发布窗口：正式站今天有人在用 AI 工作台（44 个会话，最新 14:42 建）。建议选晚间无人在跑任务时，预计停顿不到 5 分钟（php reload + 队列重启 + 前端切换）。
8. **代码回收**：聪明化最新代码只在开发服上（本机 git 有 35 个文件内容不同、3 个缺失）。正式站发完后如果有人从本机用 cluster.sh 整体发布，会把正式站打回旧代码。建议发布后把发布清单同步回本机工作区（提交 git 需用户同意）。
9. 正式站 GATEWAY_TOKEN_ENFORCE / INTERNAL_TOKEN_ENFORCE 仍关（R1 交接 F2 的安全隐患），本次不动，仍待用户定何时开。
10. 冒烟测试要不要在正式站真跑一次生成（花正式站点数），还是只做页面与只读检查。

---

## 7. 关键风险（汇总）

| 风险 | 程度 | 应对 |
|---|---|---|
| `AI_PLAN_MODE` / `AI_PLAN_ATOMIC_SYNC` 默认是 **true**，漏写 .env 计划模式就在后端生效（「直接改」会变成先出方案） | 高 | .env 在换代码前写好；发布后 tinker 核对；写进 rollback 前置检查 |
| R1/R3 换回后的组合没整体跑过 | 中 | §5 全套 phpunit + 逐条解释新增失败 |
| 老同步路径 + 新 W2/R2 代码只有单元测试 | 中 | §5 第 4 步；发布后第一次「同步到系统」由我们自己在测试企业上做 |
| 前端三方合并冲突（use-studio / chat-panel / ai-message） | 中 | 专人合并 + vitest + 构建；后端先不动，前端合不好就整体延后 |
| 必须跑的迁移（cube 绑定表、edit_mode 列）漏跑 → 会话列表报错 | 高 | 迁移放在换代码之前；第 4 步后查表存在 |
| docgen 在 .6/.7 不可达 | 低 | 配 ATOMIC_DOCGEN_URL + 发布前探测；docgen 调用目前都在 .9 的队列里 |
| 队列重启打断正在跑的生成 | 低 | 选空闲时段；queue:restart 是做完当前任务再退 |
| 休眠代码（AI 鼠标搭建、计划模式、PT）随包进正式站 | 低 | 都有总开关且已核对；用户要求「不能出现或生效」——界面不出现、接口 404 / 走老路 |
| 本机仓库不含最新代码 | 中 | §6-8 |
| 聪明化每次建系统用的模型调用更多（看板设计、报表推断、生成规则推断） | 提示 | 正式站客户算力点消耗会上升，§6-4 |

---

## 附件（都在开发服 /srv/jdy-work/REL1/）
- `ship.tsv`：发布清单 254 行（路径、新/改、归类、版本来源）
- `skip.tsv`：不发的 38 行
- `class.tsv`：292 个差异文件的归类与经手批次
- `prod-ai.md5`、`dev-ai.md5`：写方案时正式站 .6 / 开发服 ai-service 指纹（发布前比对用）
- `dg-prod.md5`、`dg-dev.md5`：docgen 指纹
- `fe-new.txt`、`fe-mod.txt`、`fe-gone.txt`、`fe-index.tsv`：前端差异与按批次归属
- `overrides/`：R1/R3 换回用的 11 个文件 + 拼好的 ModifyService（只供演练比对，不是发布包）
- `idx.sh`、`idx2.sh`、`idxfe.sh`：生成归属索引的只读脚本

---

## 附录 A：ai-service 292 个差异文件逐个归类
（第 3 列是开发服部署备份里记录的经手批次；第 4 列是本次怎么发）
