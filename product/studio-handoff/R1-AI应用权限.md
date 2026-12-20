# R1 AI 应用权限（需求 1，2026-12-17，开发服）

## 要做的事

AI 相关的使用权限原来分在两处：
- 「AI 系统设置」页的「权限设置」名单（ai-service 的 `ai_acl_grants`）；
- 页面、问卷各自的写死判断。

现在统一放到 **左侧栏「组织权限 → 管理员权限配置 → 基础设置 → AI 应用权限」**。没有某一项时，下面三层都挡住，企业超管天然全有：
- 入口按钮和菜单不显示；
- 直接输网址进 403 页；
- 直接调接口返回 403。

## 权限项（基础设置 → AI 应用权限，勾「开通」）

| 权限项 key | 名称 | 管什么 |
|---|---|---|
| aiStudio | AI 生成系统 · 查看 | CUBE 基础设置的「AI生成系统」按钮、/ai-system、/ai-studio、/ai-settings（生成规则）；可以看，不能改 |
| aiStudioEdit | AI 生成系统 · 新建/修改/发布 | 在 AI 工作台建系统、改、发布，首页「我的系统」的生成入口；包含「查看」 |
| aiExperts | AI 专家库维护 | 编辑专家库和平台专家内容；同时有「AI 生成系统·新建/修改/发布」才生效 |
| aiCubeBuild | 手动+自动（AI 鼠标搭建） | cube-build 浮窗和接口；正式版没有这个功能，开关 `cube_build.enabled` 关着时界面上不显示这一项 |
| aiInsight | AI 问数 · 提问 | /ai-insight、首页问数入口、AI 系统页的「问数」「报告管理」、手机端问数和报告 |
| aiInsightReport | AI 问数 · 生成报告 | 生成报告、重建语义卡；包含「提问」 |
| aiTools | AI 小工具 | 小工具的搭建面（建、改、发布、试跑、AI 生成）。填表时用工具和语音输入照旧对全员开放 |
| customPage | 自定义页面（含页面助手 AI） | 新建、设计、模板、页面助手；仍要求能发布该栏目（原来的设计权限判断不变）。看页面不受影响 |
| survey | 问卷管理 | /survey 下所有管理页面和接口（列表、详情、统计、答卷、模板、新建、删除）。填写端 /fill 不受影响 |
| aiGuide | 教程问答 | 平台企业的管理员才有意义（平台管理 → 教程问答 / 系统指南） |

补充说明：
- 权限组只能放管理员（company-service 的规则），所以普通员工没有这些 AI 功能。
- 生效时间：改完最多约 2 分钟（ai-service 和网关各缓存 60 秒）。

## 判断链

1. company-service `GET /api/v1/internal/admin-perm/effective` 返回 `permission_level` 和 `perm_keys`，本轮没改它。它接受任意 perm_key（最长 64 字）。
2. ai-service 的 `AclService::resolve()` 返回 `apps`：超管全有，管理员按 perm_keys 算，员工没有。旧名单 `ai_acl_grants` 里还剩的行照旧认（按角色折算后取大）。
   - `AiAccessControl` 中间件按 `apps` 分路由判断。
   - `/acl/me` 多返回 `apps`、`cube_build_enabled`、`legacy_grant`。
3. 旧名单接口 `PUT /acl/grants` 只有企业超管能调，而且只能收回或降级：原来不在名单里的人不加，想升级的保持原角色。
4. page-service `CompanyClient::canUseCustomPage`，用在 AccessGate::canDesign、模板接口、空列表分支。
5. survey-service 新中间件 `RequireSurveyManage`，包住全部管理路由；`/me` 多返回 `can_manage`。
6. 网关新中间件 `Jdy2AiAppMenuFilter`，在 api 组 Jdy2DelegationMenu 紧后面，所以委托裁剪仍最后执行。处理 GET /users/menu：
   - 去掉 ai-system、ai-studio、ai-settings*、ai-insight、ai-tools、教程两页、survey*；
   - 按 customPage 下发或去掉 custom-page-studio。
   - 前端 `requiresServerMenu` 的路由准入认这份菜单。
   - 开关：`JDY2_GW_AI_APP_MENU=false`。
7. 前端：
   - 管理员权限配置页加「AI 应用权限」一组，补丁在 `overlay/patches.d/99z-zz-r1-ai-app-perm.mjs`；`?tab=basic` 直接打开基础设置。
   - 「AI生成系统」按钮和「新建自定义页面」菜单项包一层 `<Jdy2AiAppGate need=...>`。
   - AI 系统页的「权限设置」改成只给超管看，点了跳到管理员权限配置，原名单弹窗不再用。
   - 首页按 studio、insight 分别显示入口；`custom-page-studio` 路由加了 `requiresServerMenu`。

## 迁移（保证原来有权限的人不丢）

脚本是 `server/bin/r1-ai-app-perm-migrate.php`，线上在 `/opt/jdy2/bin/`：
- 默认只看计划，加 `--apply` 才写；
- 每家企业一个事务，做过的记在 `jdy2_newcube_ai.ai_app_perm_migrations`，重跑时跳过；
- 跳过软删除账号。

它做三件事：
1. 旧名单里的管理员按角色建组：
   - 只读 → aiStudio、aiInsight；
   - 编辑 → 再加 aiStudioEdit、aiInsightReport、aiTools、aiCubeBuild；
   - 管理员 → 再加 aiExperts、aiGuide。
   - 搬完的行挪到 `ai_acl_grants_r1_bak` 再删。员工的行留着，ai-service 照旧认。
2. 勾了 formDesignerMaintain=edit 的组补 customPage。
3. 建「问卷管理 + 自定义页面（R1 迁移）」组，放入全部在职管理员，勾 survey、customPage。
   - 原来所有管理员都能管问卷、能做页面；页面仍要过栏目发布检查，所以范围没有变大。

开发服实际结果：
- `ai_acl_grants` 本来是空的，所以只有超管用过 AI，没人丢权限。
- 企业 1、2、3、6、13、22、24 各建了 1 个迁移组：企业 1 有 5 人，企业 2 有 8 人（另有 1 个软删除账号，已清掉），其余各 1 人。
- 企业 1 的组 1 补了 customPage。
- 名下有问卷的普通员工：0 人。

注意：普通员工原来能管自己建的问卷，R1 后不能了。正式站迁移时看报告里的 `survey_employee_owners`，交给企业超管决定是否把这些人升为管理员。

## 没覆盖 / 已知限制

- **AI 产品经理**在 hardsys 里，本轮禁止改动，没纳入。
- **语音输入**和**AI 小工具的使用面**（填表时识别）仍对全员开放，有意为之：用的人是填表的员工。
- `CardService` 的平台配置卡仍要 aiExperts，没改。
- 旧名单里剩下的员工授权只能由超管通过 `PUT /acl/grants` 收回，界面上已经没有入口了。开发服没有这类行。
- **手机端**：`mobile-h5` 的改动只在仓库里，开发服没有构建和部署：
  - 改动内容：store/ai-access.js 认 apps；首页、工作台、我的权限、报告页按 canInsight、canInsightReport、canSurvey 显示入口；
  - 没部署的原因：构建脚本 `/opt/jdy2/bin/29-mobile-h5.sh` 用 jdy2-build 用户跑，和「构建一律走 jdy-safe-run」的规则冲突，要定一种做法；
  - 影响：手机端接口已经由后端挡住 403，只是入口还会显示。
- 授权和收回最多约 2 分钟后生效（两层 60 秒缓存）。

## 测试

已跑并通过：
- ai-service：新增 `R1AiAppPermTest`（8 例），改写 `AiAccessControlTest::test_admin_replaces_the_grant_list`（改为只能收回或降级），16/16 通过。
  - 全套 943 例中失败 23 个，在纯线上代码上重跑同一批时 22 个照样失败（基线）。
  - 唯一新增的是 AiAccessControlTest 那一例，已按新规则改写并通过。
- page-service：全套 42/42，含新增 `R1CustomPagePermTest` 3 例。
- survey-service：全套 49/49。
  - SurveyFlowTest 的成员与管理员一例改成：员工、没勾问卷的管理员一律 403，填写不受影响。
  - 另外 4 个测试的假接口补了 `perm_keys: ['survey']`。
- 网关：新增 `Jdy2AiAppMenuGatewayTest`（6 例）。
  - 全套失败 37 个，和纯线上基线 37 个逐条相同。
  - 中途发现的 Jdy2DelegationGuardTest 顺序问题已修：过滤器放到委托中间件后面。
- 前端补丁在线上源码上跑：全部打上，第二次全部 skip。
- 迁移：先干跑，再执行。

开发服实测（服务直连，带网关口令，账号为企业 2 的超管 u1、管理员 u8、员工 u6）：
- **超管**：AI 各接口、页面模板、问卷都是 200。
- **管理员 u8**（只有迁移组：问卷 + 页面）：
  - AI 会话、问数、小工具、cube-build、额度、生成规则、改名单都是 403；
  - 语音是 200，页面模板是 200，问卷是 200。
- **员工 u6**：AI 各项、页面、问卷管理都是 403；问卷 `/me` 返回 200 且 can_manage=false；语音是 200。
- **u8 临时加「AI 问数·提问」「AI 生成系统·查看」**（测完已删）：
  - 会话列表、问数、额度、生成规则 200；
  - 新建会话 403（只读）；小工具、cube-build 仍 403；改名单 403。
- **网关菜单**（真实服务）：
  - u8：没有 ai-system、ai-studio、ai-insight、ai-tools，有 survey 和 custom-page-studio；
  - u6：只剩 home、基础设置、weboffice；
  - u1：全有。

## 部署（开发服）

- 后端部署于 10:39:45：
  - ai-service 9 个文件，page-service 5 个，survey-service 9 个；
  - 网关 6 个，在 newcube/backend 和 overlay 各放一份；
  - patches.d 1 个，迁移脚本 1 个。
- 备份：`/root/jdy2-preR1-20261217-103942/`，包括：
  - 原文件；
  - ai_acl_grants 和 29 家企业权限组四张表的 SQL；
  - 回退脚本 `rollback.sh`。
- 部署包：`/root/jdy2-R1-stage-20261217/`，含 deploy.sh、越权探针 probe.php。
- **前端：没构建，也没部署（按冲突规则停下）。**
  - 10:43–10:55 有 5 个别的工作区同时在跑前端构建或 vue-tsc：COSTFE、PTFE、R2DOC、R3T、R4FE。另外还有人在排队等构建后部署。
  - 这时候再起一个构建，违反「一次只跑一个重任务」；单独出一份 dist 也会和他们的部署互相覆盖。
  - 构建树已备好：`/srv/jdy-work/R1F/live`，是 10:30 的线上源码，加上 R1 的 6 个 overlay 文件，并已打好补丁（第二遍全部 skip）。
  - R1 的前端文件和 R3 在 10:40 上线的文件没有重叠：R1 的 8 个源文件，线上和我打包时看到的一致。
  - 等空下来以后按以下步骤上：
    1. 用最新线上 src 重新同步 `R1F/live/src`，再放 R1 的文件、跑补丁；
    2. 用命名管道传 VITE_ 键，在 `jdy-safe-run R1F` 里以 JDY_MEM=8G、node 堆 6G 构建；
    3. 设权限 755/644，两次改名切换；
    4. 把 src 和 overlay 对应文件装回 `/opt/jdy2/vueweb/src` 和 `/opt/jdy2/overlay/vueweb/src`；
    5. curl `/`、`/ai-studio`、`/login` 确认 200。
  - 前端没上线期间的现状：
    - 后端已经按新权限挡住，菜单也已裁掉；
    - 旧界面上「AI生成系统」按钮还在，点进去是 403 页；
    - 管理员权限配置页还没有「AI 应用权限」这一组，超管暂时没法在界面上给管理员开 AI 项（开发服原来也只有超管在用 AI）。
- 上线后检查：`/`、`/ai-studio`、`/login`、`/ai-system` 都是 200。

## 当前进度（最后更新 11:29：R1 全部完成，锁已释放）

- 后端：已上线，状态完整（见上）。
- S11Test 回归：协调员报 `tests/Feature/CubeBuild/S11Test::test_s11_3_a_viewer_is_stopped_too_and_others_are_not_touched` 期望 200 实际 403。
  - 结论：按新规则本就该拒，不是误拦。旧名单「只读」折算后没有「手动+自动」，所以连只读的轮询也 403，并当场停掉执行。
  - 已改测试：先在有权限（旧名单「编辑」）时断言轮询 200、执行不停，再降成只读后断言 403 AI_FORBIDDEN、执行已停、claim 也 403。
  - CubeBuild 全目录在本地全量树（/srv/jdy-work/R1L）里跑 138/138 通过。
  - 这个测试文件只在本地仓库，没上开发服。
- 前端：脚本 `/root/jdy2-R1-stage-20261217/fe.sh` 已在锁队列里排队，命令是 `flock /root/jdy2-fe.lock ./fe.sh > fe-run.log`。排在 PT、COST、R4 后面。
  - 拿到锁后：
    1. 核对 R1 的 8 个文件在线上没被改（对 fe/base.md5）；
    2. 以线上 vueweb/src 为基础，叠 R1 的 6 个文件，打补丁；
    3. 构建；检查新包里有 R3 的「较早对话的要点」和 R1 的「AI 应用权限」；
    4. 备份到 `/root/jdy2-preR1FE-<时间>/`，回退用其中的 `rollback-fe.sh`；
    5. 设 755/644，改名切换，把 src 和 overlay 装回去；
    6. curl 4 个页面。
  - 任何一步不过就退出，不切换。
  - 看结果：`cat /root/jdy2-R1-stage-20261217/fe-run.log`，末行是 `exit N`。
  - 11:09 第一次拿到锁时报 `./fe.sh: Permission denied`，没做任何改动就退出了（exit 69）。改用 `flock /root/jdy2-fe.lock bash ./fe.sh` 重排，11:12:41 拿到锁。
  - **前端已上线，11:17:42 切换完成。**
    - 入口文件 `index-yjBTY0jH.js`，VITE_ 键传了 45 个；
    - 新包里有 R3 的「较早对话的要点」和 R1 的「AI 应用权限」；
    - `/`、`/ai-studio`、`/login`、`/ai-system` 和入口文件都是 200；文件权限全部是 755/644。
    - 备份在 `/root/jdy2-preR1FE-20261217-111241/`，回退用其中的 `rollback-fe.sh`；原地还留着 `dist.prev-r1-20261217-111241`。
  - 如果被叫停：锁在 fe.sh 进程上，进程结束锁就释放。脚本在切换前任一步失败都不会动线上；切换是两次 mv，中间不会停在半截。
- 手机端：脚本 `/root/jdy2-R1-stage-20261217/mobile.sh` 已备好，还没跑，等前端完成后执行 `flock /root/jdy2-fe.lock ./mobile.sh`。
  - 脚本先核对 6 个源文件的指纹，再备份 dist 和源文件，备份目录 `/root/jdy2-preR1M-<时间>/`，回退用其中的 `rollback-mobile.sh`。
  - 然后装入 R1 改动，在 MemoryMax=8G 下以 root 跑 `29-mobile-h5.sh build`（脚本内部用 jdy2-build 身份 npm ci 和构建），最后检查 /m/ 是否 200。
  - 首页文件 pages/home/index.vue 已改为在 R4 10:45 的新版上重新打补丁。
  - 和协调员要求的差别：29 脚本开头强制要 root（`[[ id -u == 0 ]] || die`），所以没法按「jdy-safe-run 包 sudo -u jdy2-build」的写法跑。现在的做法是 root 只做拷贝，依赖安装和构建由脚本自己切到 jdy2-build 执行，再用 systemd-run 限 8G 内存。
- 超管视角验证（11:20，开发服；不能用密码登录，所以用新包内容加上界面保存走的同一个接口来验证）：
  - 新包的管理员权限配置页里有 10 项（aiStudioEdit、aiInsightReport、aiCubeBuild、customPage、aiGuide、「AI 专家库维护」等）。
  - CUBE「AI生成系统」按钮包着 `need:"studio"` 的门，没有「AI 生成系统」权限的人看不到。
  - 以企业 2 超管 u1 的身份，调用 company-service `POST /admin-perm/groups`、`PUT items`、`PUT members`，给管理员 u8 勾了 aiInsight 和 aiTools（aiStudioEdit 设为 none）。
    - effective 当即返回 `[aiInsight, aiTools, customPage, survey]`；
    - ai-service 随即对 u8 放行问数、小工具和额度，AI 生成系统、生成规则、手动+自动仍是 403。
  - 测试组已用 `DELETE` 删掉，三张表都没有残留。
- **手机端已上线，11:28:06 切换完成。**
  - 11:27:35 拿到锁，用 29 脚本的 build 模式构建，构建用户是 jdy2-build，产物口令检查通过；
  - /m/、回落页、入口脚本和域名下的 /m/ 都是 200；文件权限 755/644，属主 root；
  - 新包里能找到 R1 的标记（canInsightReport）；
  - 备份在 `/root/jdy2-preR1M-20261217-112735/`，回退用其中的 `rollback-mobile.sh`；29 脚本自己另留了 `dist.old`。
  - 首页文件以 R4 在 10:45 的版本为基础，叠了 R1 的 4 处改动。
- 11:28 复查：线上前端仍是 R1 这一版（index-yjBTY0jH.js）；新包里同时有 R1 和 R3 的内容；`/`、`/ai-studio`、`/login`、`/ai-system`、`/m/` 都是 200。
- 11:35 核对网关 `Jdy2GatewayResponseFilter.php`（协调员转述：成本核算同事看到本地 overlay 里没有 R1 那段）。
  - 本地仓库 `overlay/newcube/backend/app/Http/Middleware/Jdy2GatewayResponseFilter.php` 第 194–197 行本来就有 R1 那段（平台管理员勾了「教程问答」只下发两页），和线上一致，所以没改。
  - 本地和线上剩下的差别是别人还没上线的 `platformAiTitle()`（「教程问答 / AI 配置助手」改名），不是 R1 的内容。
  - 开发服 `/opt/jdy2/overlay/newcube/backend/` 那份有 R1 那段，但没有成本核算的 2 行（线上 `/opt/jdy2/newcube/backend` 那份两者都有）。按要求没动，留给成本核算同事同步。

## 复测修复轮（依据 product/security-round/AI应用权限复测-20261217.md）

### F2 上正式站前必须开（11:45 只读核对，只看开关值）

| 服务 | 开关 | 开发服 | 正式站 .6 / .7 / .9 |
|---|---|---|---|
| ai-service | GATEWAY_TOKEN_ENFORCE | false | false / false / false |
| survey-service | GATEWAY_TOKEN_ENFORCE | false | false / false / false |
| company-service | INTERNAL_TOKEN_ENFORCE | false | false / false / false |
| page-service | 不用开关，一直强制 | 强制 | 强制 |

- **正式站这些服务端口不只监听本机：** 9207、9213、9215 还监听内网地址 172.16.0.6、.7、.9；.9 上 9224 也监听内网地址。
- 所以内网任何一台机器都能伪造 X-Company-Id / X-User-Id 绕过 R1 的全部判断（公网经网关是 401 / 404，不受影响）。
- **R1 上正式站前必须先把这三个开关打开**，前提是先确认所有调用方（网关、ai-service 调 company-service、各 worker、cron）都带了口令。
- 开发服没改，以免影响别人联调。

### 进度 12:10：F1 / F3 / F5 / F6 / F4 代码已改，未部署；正在跑全量测试
- **F1**：补丁 `overlay/patches.d/99z-zz-r1-ai-app-perm.mjs` 改 `store/modules/route/index.ts`：原始菜单里 ai-insight 和 weboffice **都没有**才算旧网关。
  - 依据：两者都靠网关 `jdy2_guard.menu_grant_all` 对全员下发（默认 `ai-insight,weboffice`，开发服和正式站 .7 都是默认值，.env 没覆盖）；R1 只裁 ai-insight，从不裁 weboffice。
  - 真旧网关两个都没有，兜底照旧。
- **F3**：选了更严的一边。生成规则、联网与附件开关继续要「专家库」这一项，这一项改名为「AI 专家库与生成规则维护」并改了说明；「新建/修改/发布」的说明里去掉了「生成规则」。
  - 理由：规则和联网、附件开关对全企业的生成都生效，和专家库同一级别。
- **F5**：
  - 应用市场零结果卡片的「让 AI 生成」整块包了 `need="studio_edit"` 的权限门（`overlay/vueweb/src/views/app-market/modules/zero-paths.vue`）。
  - 手机端 `store/ai-access.js` 的缓存加 5 分钟有效期，没有时间戳的老缓存不用；明确 403 时问卷入口也收起（原来兜底是 true）。
- **F6**：`GET/PUT tools/consent` 要「AI 小工具」；`GET acl/grants` 只给企业超管（`AiAccessControl.php`）。
- **F4（用户定：只看自己的）**：
  - 新增 `app/Http/Support/SessionOwner.php`。
  - 在 `app/Domain/CubeBuild/Http/BoundSessionGuard.php` 里统一判：它挂在所有带 {session} 的业务路由组上，非创建人一律 404 SESSION_NOT_FOUND，企业超管也一样。
  - 列表：`SessionController::index`、`SystemsController::index` 只列自己的。
  - `CubeBuildController`：status 里不给别人那段搭建对话的编号；open 碰到别人已绑定时回 409「正由同事用 AI 搭建」，不带会话编号。
  - `QuotaController`：用量明细里别人的会话不给标题和编号。
  - 数据：开发服 33 个未删会话都有 user_id，归属人都在职，所以不用迁移，也没有归给超管的老会话。
  - 待用户定：超管能不能接管离职员工的会话（现在不能）。另外同一个系统只能有一段 AI 鼠标搭建对话，发起人以外的有搭建权限的人现在用不了这个系统的 AI 搭建对话（会提示「正由同事用 AI 搭建」）。
- 改到的共享文件（给合并负责人）：
  - ai-service：
    - `app/Http/Middleware/AiAccessControl.php`
    - `app/Domain/CubeBuild/Http/BoundSessionGuard.php`
    - `app/Domain/CubeBuild/Http/CubeBuildController.php`（2 处）
    - `app/Http/Controllers/SessionController.php`（1 行）
    - `app/Http/Controllers/SystemsController.php`（1 行）
    - `app/Http/Controllers/QuotaController.php`（线上版本加 1 段）
    - 新增 `app/Http/Support/SessionOwner.php`
    - 测试：新增 `tests/Feature/R1SessionOwnerTest.php`，改了 `AiAccessControlTest`
  - 没碰 Generation/。
- 12:15 已排进锁队列（都在 R4 后面）：
  - 前端：`fe.sh`，日志 `fe-run2.log`。这一轮多了 zero-paths.vue 和 route/index.ts 的补丁，包里要能查到「AI 专家库与生成规则维护」。
  - 手机端：`mobile.sh`，日志 `mobile-run2.log`。这一轮只换 `store/ai-access.js`。
  - 后端：ai-service 的改动等全量测试结果出来后再部署，部署包放 `/root/jdy2-R1b-stage-20261217/`。
- 12:05 **后端（F4 + F6）已上开发服**。
  - 备份：`/root/jdy2-preR1b-20261217-120525/rollback.sh`。
  - 部署：脚本 `/root/jdy2-R1b-stage-20261217/deploy.sh`，部署前比对了线上指纹；QuotaController 用的是线上版本加我这一段。
  - 四个页面都回 200。
  - 测试：
    - 线上树（77 个测试文件）加改动跑全量：967 个，失败 22 个。同一棵树不加改动也是 22 个，失败项完全相同（Expert/AiRules 等，跟这次无关），新增的失败是 0。
    - 本地全量树里跟会话相关的套件（AiActions/CubeBuild/Plan/Publish/StudioModelScope/R1SessionOwner/AiAccessControl）共 272 个：改完期望后只剩 S11 round3 一个，原因是本地树的 ConversationContext 比线上旧，线上没这个问题。
  - 被改了期望的测试（会话只给创建人以后，原来「超管/同事能看」的断言改成 404），都在本地仓库，没部署：AiActionsTest、StudioModelScopeTest、Plan/PlanAccessTest、Plan/PlanSecurityFixTest、CubeBuild/S11Test、CubeBuild/AccessTest。
- 12:20 **线上自测（开发服，ai 服务直连）**：拿 tinker 建了一个测试会话，属于 c2/u8，标题「R1F4自测-可删」。
  - 同企业超管 c2/u1 和别的企业超管 c24/u53 访问它：详情、消息、studio、对话上下文、清空上下文、改名、删除、发布、同步、聊天全部 404，列表和 systems 里都看不到。
  - 本人的会话 1 照常 200。
  - F6：超管读 acl/grants 和 tools/consent 是 200；管理员 u8、员工 u6 都是 403。
  - 自测时发现一个漏洞：同企业别人的会话回 SESSION_NOT_FOUND，不存在的会话在 conversation 接口回 NOT_FOUND，靠错误码能分辨会话有没有。
    - 已改：关口对「不存在 / 别的企业 / 别人的」一律回 SESSION_NOT_FOUND（`SessionOwner::mine`）。
    - 正在跑全量测试，跑完再补部署。
- 12:20 **手机端已上开发服**（mobile-run2.log：exit 0，/m/ 200）。
- 12:20 前端第一次进锁后**安全中止**，没部署（exit 9）：11:57 合并负责人改了线上 `views/ai-system/index.vue`（「条审批流」改成「条流转」）和 PermissionContent.vue。
  - 已把线上的 ai-system/index.vue 收进 overlay（本地和 stage 都收了），重算了 base.md5，重新排队，日志 `fe-run3.log`。
- 12:16 **后端第二版已上开发服**。
  - 备份：`/root/jdy2-preR1c-20261217-121603/rollback.sh`，只含 SessionOwner.php 和 BoundSessionGuard.php 两个文件。
  - 做法变了：关口碰到「本企业里别人的会话」，不再自己回 404，而是把路由参数 session 换成一个永远不存在的编号（PHP_INT_MAX），再交给后面的中间件和控制器。这样别人的会话和乱填的编号，回来的状态码、错误码完全一样，靠枚举分辨不出哪些会话存在。
  - 线上复测：用 c2/u1 和 c24/u53 分别访问会话 52 和不存在的 999999，conversation、详情、publish 三个接口的结果两两一致（404 NOT_FOUND / SESSION_NOT_FOUND）。本人访问自己的会话 1，详情和 conversation 都是 200。测试会话 52 已删（只删了我自己建的那一行和它的消息）。
  - 测试：
    - 本地全量 2310 个，失败 19 个，全部是改动前就有的（ProjectManagement*、RequirementsTest、S11 round3），跟这次无关。
    - 相关的 17 个套件 230 个，只剩 S11 round3 失败：本地树的 ConversationContext 比线上旧，跟这次无关。
  - 被改期望的测试：别人访问时，断言从「固定 404」改成「跟不存在的编号结果一致，并且 ≥400」。
- AI 鼠标搭建（cube-build）的影响：同一个系统只绑一段对话。
  - 别人打开悬浮窗会看到「这个系统正由同事用 AI 搭建，搭建对话只有发起的人能看」（open 回 409，前端走现有的报错显示，前端不用改）。
  - 发起人离职或长期不用时，企业超管可以「解除绑定」（现有的 systems/{id}/unbind），之后谁再打开就新开一段对话。这是目前唯一的「接管」办法；接管原来那段对话的内容仍然不开放，等用户定。
- 12:17 **前端已上开发服**。
  - 经 flock 锁上线，入口 `index-C4QK_jvX.js`，备份 `/root/jdy2-preR1FE-20261217-121221/rollback-fe.sh`。
  - 包内核对都在：
    - R3 的「较早对话的要点」；
    - 合并负责人的「条流转」「流转设置」；
    - F3 的「AI 专家库与生成规则维护」；
    - F1：route 里旧网关判定变成 `!has("ai-insight") && !has("weboffice")`；
    - F5：zero-paths 里有 `studio_edit` 门。
  - 页面四个回 200，入口文件 200，权限没有不对的。锁已释放。
- 手机端包里核对到 `ai-access` 有 savedAt 和 3e5（5 分钟有效期）；备份 `/root/jdy2-preR1M-20261217-115714`。

#### 本轮收尾状态（复测修复 + F4）
- 开发服全部上线：后端、前端、手机端；正式站没动。
- **上正式站前必须先做（F2）**：ai-service 和 survey-service 的 GATEWAY_TOKEN_ENFORCE、company-service 的 INTERNAL_TOKEN_ENFORCE，在正式站 .6/.7/.9 全部要打开。开发服和正式站现在都是 false，而且服务监听在内网 IP 上，内网任何一台机器都能伪造请求头。开发服没改，因为还没逐个确认调用方都带了口令。
- 待用户定：
  - 企业超管要不要能接管离职员工的 AI 工作台会话（现在不能；cube-build 只能解绑后重开）。
  - 需要迁移的会话：开发服 0 个。没有创建人为空的老会话（user_id 列非空），归属人都在职。
- 给合并负责人：ai-service 这次改的文件见上面「改到的共享文件」。SessionOwner.php 和 BoundSessionGuard.php 以第二版为准，线上和本地一致。QuotaController 线上 = 线上旧版 + R1 一段，本地还另有计费工作流没部署的改动。

### 修复复测轮（G1 / G2 / L1 / L2，12-17 下午）
- 代码已改完，本地相关套件 245 个，只剩改动前就有的 S11 round3 失败；正在跑全量，之后部署。
- **G1**：`app/Domain/Memory/Http/MemoriesController.php`。
  - 会话级记忆跟着会话走：别人会话里的记忆，改、删跟不存在的编号回的 404 一模一样（body 也相同）。
  - 列表（?session=别人的会话）和往别人会话里挂记忆，回的也跟不存在一样（SESSION_NOT_FOUND）。
  - 企业级记忆的归属规则不变：全企业共用，谁都能看到（会进每段对话）；改、删要「AI 专家库与生成规则维护」，企业超管默认有。不按「创建人」锁，理由是它是企业共用的配置，跟生成规则同一级。
- **G2**：`CubeBuildController`。
  - `runs/{run}` 下所有接口（详情、summary、events、pause、resume、stop、speed、claim、ticket、receipts、replan、retract、retry、verify）：run 所属会话不是本人的，回的跟「没有这次搭建」一模一样（404 CUBE_NOT_FOUND），而且排在系统权限检查之前，403 和 404 分辨不出存在。
  - runs 列表只列自己会话上的。系统页 resume 不给别人的 run。preview、start 拿别人的会话编号，当没有这段对话。
  - 影响：企业超管不能再停别人发起的搭建。停的办法是收回那人的 AI 搭建权限，原来的「收权自动停」照旧有效。
- **L1**：`QuotaController`，用量明细里别人会话的行，ref_type 和 user_id 也置空，只留点数、模型、时间。
- **L2**：`app/Domain/CubeBuild/CubeAudit.php`，超管解绑后写进会话的提醒改为「这段对话仍然只有你自己能看；这个系统可以再用 AI 搭建（会另开一段新对话）」。
- 测试：
  - 新增 `MemoryTest::test_session_memories_belong_to_the_session_creator` 和 `S11Test::test_runs_follow_the_session_creator`；S11 的 ledger 和解绑两条补了 L1、L2 断言。
  - 改了期望：MemoryTest 只读用户看别人会话的记忆变 404；AccessTest 的 runs/* 对非发起人是 404、超管停别人的搭建是 404、同事带令牌 claim 是 404；S11 调速度那条超管也是 404。
- 12:39 **G1/G2/L1/L2 已上开发服**。
  - 备份：`/root/jdy2-preR1d-20261217-123924/rollback.sh`；部署前比对了 4 个文件的线上指纹。四个页面都回 200。
  - 测试：
    - 本地全量 2312 个，只剩改动前就有的 16 个失败（PM*、Requirements、S11 round3）。
    - 线上代码加我全部 9 个测试文件（含 tests/Support、Fixtures），跑 Plan/CubeBuild/Memory 等 129 个，全过。
  - 线上自测：建了测试会话 58（c2/u8）和会话记忆 5。超管 u1 对记忆 5 的 PUT、DELETE，跟对 999999 的回应完全相同（body 的 md5 一致），记忆没被改动。测试数据已删。
- 合并负责人报的 3 条失败（PlanAccessTest s7、AccessTest old_doors、S11 s11_1）：用现在的线上代码加我最新的测试文件跑，都过。
  - 原因：他拿的是 12:16 以前的测试版本。那时断言「别人访问 = 固定 404 SESSION_NOT_FOUND」；12:16 后端改成「别人的会话 = 换成不存在的编号」以后，断言改为「跟乱填编号的结果一样」（demo-data 这类接口对不存在的会话先回 DEMO_DATA_DISABLED）。PlanAccessTest 也改为本人先 preview 建计划行。
  - 请用本地仓库里的最新版本。
- **本轮上线的 ai-service 文件（提醒合并负责人）**：
  - `app/Domain/Memory/Http/MemoriesController.php`
  - `app/Domain/CubeBuild/Http/CubeBuildController.php`
  - `app/Domain/CubeBuild/CubeAudit.php`
  - `app/Http/Controllers/QuotaController.php`（线上版本加 L1 一段）
  - 测试：`tests/Feature/MemoryTest.php`、`tests/Feature/CubeBuild/S11Test.php`、`tests/Feature/CubeBuild/AccessTest.php`
