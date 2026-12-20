# XL · 按编号越权：交接单

> 2026-12-16。**状态：第 1～4 条都已改完并测通，代码在工作区。** 第 4 条（排查同类）和 R18 扫描转来的两条见第 8 节。
> 没有部署，没有动 git，没有连正式站。测试在开发服务器 `/srv/jdy-work/XL`，临时库 `wrap_XL_*`。

## 1. 结论

| 编号 | 修复前（真 HTTP 重现） | 修复后 |
|---|---|---|
| RG-1 二维码 | 只管 S1 的管理员、连普通员工，都能按编号看、启停、删 S2 的码 | 按码所属的系统核对，不在范围内 403，不写库 |
| RG-2 数据工厂 | 只管 S1 的管理员能看、改、发布、复制、运行、删 S2 的数据流和数据源 | 每个来源系统都在范围内才行 |
| RG-3 消息中心 | 普通员工能建、停、删企业任务，能冒充通知直接群发 | 员工一律 403；管理员要有「消息推送」权限，且任务涉及的系统都在范围内 |

**员工建的任务真的能发出去吗：能。** 旧代码上，员工建任务 200、启用 200、定时表里有行、cron 里有命令；把那条命令照原样执行，两个人的收件箱都收到了员工写的正文。另外员工直接调「立即推送」也会马上送达，任务编号填一个不存在的也行。所以 RG-3 是可以被任何员工用来发假通知的，建议优先上线。

## 2. 规则

**范围**沿用表单设计器：可搭建范围 = `system-apps/designable`，维护权 = `form-designer/maintain-access`。企业超管不受限。查不到范围（企业服务不通）一律拒绝，不放行。

二维码
- 看（详情、短码、日志、预览）：能进那个系统，或在可搭建范围内。
- 新建、修改、启停、删、改跳转地址：在可搭建范围内，并且有维护权。改到别的系统时，新旧两个系统都要满足。
- 系统已删除的码：只有企业超管能看、能处理，别人的列表里也不出现。
- **扫码的人、已经贴出去的码不受影响**；表单里给单条记录发码、打印取码仍按原来的记录权限。

数据工厂
- 用到系统表单的流：所有来源系统都要在范围内；存在某个系统下的，那个系统也要在。只有流编号的先查所属，查不到就拒绝。
- 编号 1 是「公共空间」，不是系统 1。公共空间里没有用到系统表单的东西（空白流、上传的文件、外部连接），只有**建的人和企业超管**能动。
- **外部数据源连接归谁管**：挂在某个系统下的，归能搭建那个系统的管理员；在公共空间的，归建它的人和企业超管。
- 改流时，流里原来就有的数据源可以保留，新加的必须在范围内。

消息中心
- 收件箱（我的消息、已读、确认、角标）不变，每个人都能用。
- 企业任务的建、改、启停、删、预览收件人、立即推送、看发送记录：超管，或有「消息推送」权限的管理员；后者要求任务涉及的系统都在可搭建范围内。没写系统的普通通知，有「消息推送」权限就能管。
- 「任务涉及的系统」= 任务上写的系统，加上筛选规则里和 `sendtype` 尾巴（前端存的系统、栏目快照）里写的系统，全部都要在范围内。
- 表单类任务看不出是哪个系统的，只有超管能动。
- 员工的任务列表只剩自己收到过的，字段也只剩显示要用的。
- 平台任务：平台员工按运营权限 `ops:content:push:view` 看，写还要平台超管。普通企业的超管不能碰平台任务。
- 三个只给服务用的动作（数据工厂定时、表单改动后排作业、删表单时停任务）只认内部口令。

## 3. 改了哪些文件

网关 `overlay/newcube/backend/`
- 新：`app/Http/Controllers/Api/V1/Jdy2ManageScopeController.php`（`GET /api/v1/auth/manage-scope?for=qr|push`，二维码和消息中心靠它问范围，只回答登录人自己的）
- 改：`app/Providers/Jdy2DataPlaneGuardServiceProvider.php`、`app/Providers/Jdy2GatewayGuardServiceProvider.php`、`app/Http/Middleware/Jdy2DataFactoryGuard.php`、`app/Http/Middleware/Jdy2FormsGuardSupport.php`（和 XC 共用）、`config/jdy2_dataplane.php`

forms-service：改 `app/Providers/Jdy2FormsGuardServiceProvider.php`（调消息中心时带内部口令）

datafactory-service
- 新：`app/Support/Jdy2DesignScope.php`、`app/Http/Middleware/Jdy2DesignScopeGuard.php`
- 改：`app/Providers/Jdy2DataFactoryGuardServiceProvider.php`、`config/jdy2_df.php`

消息中心
- 新：`server/crontab-patches/files/configs/jdy2_scope.php`
- 改：`server/crontab-patches/apply-patches.php`、`server/crontab-patches/files/configs/jdy2_guard.php`、`server/14-crontab.sh`

二维码
- 新：`server/market-patches/qrstudio/files/main/com/qrstudio/managescope/` 三个类
- 改：`server/market-patches/qrstudio/apply.sh`（在发布负责人的自愈改动之上加的，没有动他的部分）

测试（不上线）：`Jdy2ManageScopeTest.php`（网关）、`Jdy2DesignScopeTest.php`（数据工厂）、`QrManageScopeGuardTest.java`、`server/crontab-patches/repeat-tests/CrontabScopeTest.php`。

没有数据库迁移，没有前端改动。

## 4. 上线顺序（顺序错了提醒会静默停发）

1. 先核对每台机器：网关、forms、datafactory 的 `INTERNAL_SERVICE_TOKEN` 非空且相同（比哈希，不要打印）；forms 的 `CRONTAB_API_BASE_URL`、网关的 `ATOMIC_CRONTAB_URL` 是 127.0.0.1 或内网 IP。**写成域名的话不会带口令，提交单据后的提醒会停。**
2. 网关、forms-service、datafactory-service，先后都行。数据工厂只有收到网关带的范围才收紧，所以只上其中一边时还是旧行为，两边都上了才生效。
3. 等 2 在**所有**应用机上生效后，再重跑 `server/14-crontab.sh`。它会把网关地址和口令写进 `jdy2_guard_config.php`（权限 640），缺口令会直接停下。
4. 二维码：重跑 `server/27-market-installer.sh`，会重新编译 jar。依赖网关的新接口，所以也要在 2 之后。

上线后看：
- 随便提交一张配了「新数据提交时提醒」的单据，收件箱能收到；
- forms 日志里没有 `form_message_push.pushmessage_failed`、`acceptfieldeditor_failed`；
- 只管一个系统的管理员打开二维码、数据工厂、消息推送三个页面都能正常列出。

## 5. 回退

| 部分 | 办法 |
|---|---|
| 数据工厂 | 网关 `.env` 设 `DATAFACTORY_SCOPE_GUARD=off`，重载配置：网关不再带范围，数据工厂回到旧行为 |
| 消息中心 | `JDY2_CRONTAB_GUARD_MODE=log` 后重跑 14：只记日志不拦。**这会连消息中心原来的守卫一起放开**，只作应急 |
| 二维码 | 换回上一版 jar |
| 网关、forms | 换回旧文件即可；先退消息中心和二维码，再退这两个 |

## 6. 误伤风险（哪些人会失去原来的操作）

1. **只管部分系统的管理员**：看不到、动不了其他系统的数据流、二维码、消息任务。这是本次目的，但客户会问。
2. **公共空间里的老数据**：以前没有记录是谁建的外部连接和空白流，只有超管能动。上传的文件能从操作日志找回上传人。
3. 一条流用了 A、B 两个系统的表单：只管 A 的人不能再动它，也不能运行。
4. 有搭建范围但没有维护权的管理员：二维码只能看，不能改。
5. 没有「消息推送」权限的管理员和所有员工：不能再管企业消息任务。
6. 委托、代看登录：不能管二维码和消息任务（网关对这两类登录是白名单，没有放开新接口）。
7. 权限改动后最多 15 秒才在二维码和消息中心生效。
8. 没有改、但客户可能会遇到：上游的二维码列表和新建看的是「系统成员」，有搭建范围却不是系统成员的管理员，列表里看不到那个系统的码，也不能新建。给他加成系统成员即可。

## 7. 开关建议表

| 配置 | 在哪 | 缺省 | 建议 |
|---|---|---|---|
| `DATAFACTORY_SCOPE_GUARD` | 网关 | enforce | 不用配；出问题时设 off |
| `DF_SHARED_APP_ID` | datafactory | 1 | 不用配 |
| `JDY2_CRONTAB_GUARD_MODE` | 14 脚本 | 拦截 | 保持；出问题时 log |

## 测试结果

跑过并通过
- 真 HTTP 攻击和正常用法（`xl1.php`，网关、users、company、forms、workflow、print、datafactory、消息中心、二维码都真的起来，两家企业，每个请求之后对比数据库）：**新代码 250 项全过；旧代码 188 项不过**，就是 RG-1～3 的重现。改完 sendtype 那一处后，消息中心部分又跑一遍：85 项全过。
- 提交单据后的提醒（`push.php`，走真实的 forms-service 推送代码）：新消息中心 + 新 forms 送达 1 条。旧消息中心上，带不带口令都送达。
- 新测试：网关 `Jdy2ManageScopeTest` 5 项、数据工厂 `Jdy2DesignScopeTest` 4 项、`CrontabScopeTest` 13 项（1 项需要上游源码，跳过）、`QrManageScopeGuardTest`，全过。
- 消息中心原有的四组测试（重复规则、合作伙伴通知、计费、应用市场）全过。补丁第二次打都是 0 处。
- 全量对比：网关 805 项、数据工厂 368 项、forms 531 项，失败的用例和不含本包的同一份代码**完全一样**（网关 18、数据工厂 78 错误 + 18 失败、forms 2，都是原来就有的）。company 443 项 14 失败，和 XC 时的基线一样，本包没改 company。
- 二维码 309 项，1 项不过：`QrConfigCreateIdempotencyTest.sameKeyDifferentContentConcurrentUniqueConstraintReturnsConflict`。它让两个线程抢着建，不排先后；单独在新旧两版各跑 6 次全过，判断是全量跑时机器忙导致的偶发失败，不是本包引起的。

- 第 4 条（docgen、forms、网关的新改动都上之后，再整体跑一遍）：xl1 261 项全过（多了 R18 维护权的 11 项，旧代码这 11 项里 8 项不过），xl4 32 项全过（单据生成重试 21 项、自定义页面 11 项；旧 docgen 上 9 项不过），imp 导入两种场景全部符合预期。
- docgen-service 全量 93 项全过；旧代码只有新加的 `RetryScopeTest` 不过。网关新测 6 项、forms 新测 3 项全过。
- 第 4 条之后再跑全量：网关 807 项 19 失败，forms 535 项 2 失败。和不含本包的同一份代码相比，多出来的只有 `Jdy2CubeActorGuardTest::test_gateway_switch_off_closes_the_cube_build_api`。这是 DX 今天 18:20 刚更新的测试，拿新版测试在不含本包的代码上跑，同样不过，不是本包引起的。

跑过但失败
- `push.php` 里新消息中心 + 旧 forms（不带口令）：没有送达，也不报错。这就是第 4 节要求按顺序上线的原因。

没跑
- 多台机器的真实部署；微信服务号推送；数据工厂接真实系统表单后保存流（测试数据里的表单是假的，新旧代码都回 500，和本包无关）。

## 8. 第 4 条：排查同类，和 R18 转来的两条

### 8.1 R18 转来的两条

**没勾「维护」的管理员能重跑数据工厂流程（会扣算力）：已修。** 数据工厂里除了「读」和「预览表单数据」以外的操作，都要表单设计器的维护权限：保存、改名、发布、复制、草稿、定时、运行、重跑、删除、导入、连接、建数据集。这条规则和表单设计器保存、打印模板一致，判在网关（`Jdy2DataFactoryGuard`），企业超管不受限，结果缓存 15 秒。真 HTTP：旧代码上，在 S1 范围内但没有维护权的管理员运行流程回 200、写了运行记录，复制、定时、删除也都成功。新代码这 8 种操作都回 403，库不变；他仍能看流程和列表；有维护权的管理员照常能运行。

**收回权限的人和普通员工能建导入任务：经网关本来就拦得住，扫描打的是直连端口；直连这条已修。**
- 经网关实测：只有在表单「新增数据」范围里的人能建导入任务。只是系统成员、刚被移出发布范围、刚被移出系统的人，建任务这一步就回 403，不留任务。导入没有单独的权限，用的就是「能新增数据」。
- R18 那几行是**直连 forms-service 端口**打出来的：扫描器带着超管请求里网关算好的「能新增」权限头，只换了登录身份。口令开关关着时，forms-service 照单全收。「完成导入」回 404，是因为任务编号是别人的，不是权限拦下的。
- 修法：导入导出的 8 个接口（设置、记录、开始、预览、提交、完成、导出）在 forms-service 一律要内部口令，**不看 `INTERNAL_TOKEN_ENFORCE`**，口令没配也拒绝（`Jdy2IoGatewayOnly`）。它们只有网关调，网关本来就带口令。
- 真 HTTP：直连不带口令、口令不对都回 401，不建任务，导出也是 401；带网关的口令照常。经网关的正常导入不受影响。

### 8.2 排查结果

方法：先读 R18 只记录档扫描里各服务「能写」的可疑行（扫描器用的是 A 系统的对象，测不出「越到 B」），再逐个读代码，看按编号的接口拿到对象后核对的是什么。改动过或拿不准的，用真 HTTP 按「只管 S1 的管理员打 S2 的对象」「没维护权的管理员」「普通员工」各打一遍。

| 服务 | 按编号的接口 | 核对的是什么 | 结论 | 怎么验的 |
|---|---|---|---|---|
| 二维码 | 详情、短码、日志、预览、启停、删、改 | 本包第 1 条 | 已修 | 真 HTTP（xl1） |
| 数据工厂 | 全部 | 本包第 2 条 + 维护权 | 已修 | 真 HTTP（xl1） |
| 消息中心 | 全部任务动作 | 本包第 3 条 | 已修 | 真 HTTP（xl1、push） |
| **单据生成** | `triggers|writebacks|follows/{id}/retry` | **只看是不是企业管理员** | **新问题，已修**：和改规则同一个口径（`BuildGate`：维护权 + 规则牵涉的系统都在范围内） | 真 HTTP（xl4），旧代码 9 项不过 |
| 单据生成 | 规则、关联的改动；`rules/{id}`、`rules/{id}/triggers` 等查看 | 改动已有 BuildGate（S06-6）；查看只要企业管理员 | 改动没问题。查看按 S06 的设计给所有管理员，会看到别的系统单据的标题，**低，待定** | 读代码 + 单元测试 |
| 单据生成 | `jobs/{id}`、`jobs/{id}/items/{itemId}/retry` | 只能动自己发起的任务 | 没问题 | 读代码 |
| 打印 | `print-templates/{id}` 全部 | 网关按系统核对：写要维护权 + 范围；模板存在各系统自己的表里，编号跨不到别的系统 | 没问题 | 读代码；R18 扫描 |
| 自定义页面 | `pages/{id}` 改名、发布、撤下、删、版本、助手、套模板 | 是管理员 + 可搭建范围 + 维护权 | 没问题 | 真 HTTP（xl4）11 项 |
| 问卷 | `surveys/{id}` 等 | 企业级对象，不属于任何系统：建的人自己管，企业管理员管全部 | 按两种打法都没问题（员工只能管自己的，S09 实测）。另见下面「另外看到的」 | 读代码；S09 |
| 官网 | 页面、素材、设置 | 企业级对象；员工 403 | 两种打法都没问题。XK 正在改，没动 | 读代码；S09 |
| 看板、汇总表 | — | XJ 已改 | 没重复改 | — |
| 在线文档、附件 | — | XD 已改 | 没重复改 | — |
| 审批流程 | — | XE 已改 | 没重复改 | — |
| 帧印（简记） | `editor/:tpl/*`、`renders/:id` | 编辑会话绑定模板，成片按模板查；对外 API 只有平台一把钥匙；合作伙伴的推广视频按本人查 | 没问题 | 读代码 |
| 应用市场 | `installations/{iid}/{op}`（卸载等）、`licenses/{id}/*` | 卸载、升级只给企业超管，付费动作给财务，都只限本企业 | 没问题 | 读代码 |
| 表单导入导出 | 见 8.1 | — | 直连已修 | 真 HTTP（imp） |

**新发现的问题：只有单据生成「重试」这一条。** 定级为中：只能重做规则里本来就配好的生成、回写、跟随更新，但会往别的系统写单据，而且没有任何权限组的管理员也能做。**没有新的高危，所以高危.md 没有追加。**

**另外看到的，不在这次两种打法里，没改，请统筹定：**
1. 问卷、官网只看「是不是企业管理员」，不看管理员权限组里有没有对应菜单。一个什么权限组都没有的管理员，也能管全企业的问卷（含删除答卷）和官网。要收紧的话，得先定由哪个菜单权限管，再在网关加一道。
2. 单据生成的查看（规则列表、自动生成记录）对所有企业管理员开放（S06 的设计），会看到别的系统来源单据的标题。

### 8.3 第 4 条新增的改动

- 网关 `overlay/newcube/backend/app/Http/Middleware/Jdy2DataFactoryGuard.php`：加了维护权判断，和第 2 条是同一个文件。
- forms-service：新文件 `app/Http/Middleware/Jdy2IoGatewayOnly.php`；改 `app/Providers/Jdy2FormsIoServiceProvider.php`（只多挂一个中间件）；测试 `tests/Feature/Jdy2IoGatewayOnlyTest.php`（新）、`tests/Feature/Jdy2FormsIoE2ETest.php`（请求头里补上口令）。
- docgen-service（直接在 `docgen-service/` 下，不走 overlay）：`app/Http/Controllers/TriggersController.php`、`WritebacksController.php`、`FollowsController.php`；测试 `tests/Feature/RetryScopeTest.php`（新）。
- 发布：docgen-service 单独上，和别的先后无关。forms 的导入导出改动和网关同批即可；**上线前核对 forms 的 `INTERNAL_SERVICE_TOKEN` 和网关相同，否则导入导出全部 401。**
- 回退：docgen 换回三个旧文件；forms 去掉 Provider 里那个中间件；网关维护权判断和数据工厂范围共用 `DATAFACTORY_SCOPE_GUARD=off`。

### 8.4 第 4 条新增的误伤

1. 没有维护权的管理员：数据工厂只能看，不能保存、发布、运行、删除等。
2. 没有维护权、或者规则牵涉的系统不全在自己范围里的管理员：不能再点单据生成的「重试」，交给超管或管这些系统的管理员。
3. 有人直接调 forms-service 的导入导出接口（脚本、内部工具）而不经网关：会 401。代码里没找到这样的调用方。

## 9. 统筹 12-16 两条决定的处理

### 9.1 问卷、官网按菜单收紧：查清后没有改代码，等统筹再定

统筹要求「以界面上实际显示这两个菜单的权限为准」。查下来，这两个菜单**都不在管理员权限组里**，界面显示也不看权限组：

| 菜单 | 界面上靠什么显示 | 出处 |
|---|---|---|
| 问卷管理（`survey`） | 网关在菜单接口结果后面硬加，**企业所有成员都能看到**（员工也能看到，只管自己的问卷） | `overlay/newcube/backend/app/Http/Middleware/InjectSurveyMenu.php` |
| 官网（`website`） | 网关硬加，条件是角色为企业超管或管理员（`jdy2_website_menu.roles`）且套餐没关 `f_website`，**不看权限组** | `overlay/newcube/backend/app/Http/Middleware/InjectWebsiteMenu.php` |

核对过的事实（只读）：
- 开发机 `jdy2_newcube.platform_menu_template` 共 22 行，没有 `survey`、`website`，也没有标题含「问卷」「官网」的行；各个 `wrap_*` 测试库一样。
- 「管理员权限」编辑页（`upstream/vueweb/src/views/org-permission/admin-permission/`）可勾的权限键只有 `formDesignerMaintain`、`dataFactory`、`messagePush`、`approvalFlow`、`qrCodeSettings`、`internalOrg`、`systemConfig`、`productCenter`、`wechatService` 等，**没有问卷、官网这两项**。company-service 的 `AdminPermService` 也没有对应的权限键。

结论：**不存在「界面上没有这个菜单的管理员」。** 每个企业管理员，不管有没有权限组，界面上都能看到「问卷管理」和「官网」入口。所以现在后端只看「是不是管理员」，和界面是一致的。

如果照「权限组里要有对应菜单」去拦，因为没有任何权限组能给出这两项，结果是**所有非超管的管理员**都会：
1. 问卷：只能管自己建的问卷。别人建的问卷看不到，不能改、不能删，也不能删别人的答卷（等于降成员工）。
2. 官网：整个官网都打不开，包括概览、页面编辑、风格、内容、站点设置、发布与版本，开通向导也打不开，而且界面上照样有入口。正在维护官网的非超管管理员会马上不能用。
3. 超管、员工（自己的问卷）、服务商和平台代建（走 `site.admin_resolvers`，不看企业权限组）不受影响。

这是全体管理员的权限收回，不是个别误伤，所以没有动手。要收紧，可选做法（请统筹定一种）：
- A. 在权限目录里新增两个权限键（例如 `surveyManage`、`websiteManage`，只有「编辑」一项）：菜单模板加两行（`by_admin_perm`），权限编辑页加两个复选框；网关菜单注入和后端拦截都改成看这两个键。上线时要先给现有管理员所在的权限组**补勾**，否则就是上面那种全体收回。这需要动菜单模板数据、company-service 权限目录、前端权限页，超出 XL 的范围，建议单开一包；XK 的官网逻辑不用动，只在网关或 site-service 的 `RequireSiteAdmin` 加一层判断。
- B. 维持现状，记为残留风险（见 9.2 第 2 条）。

**统筹决定（12-16）：按 B 处理。** 先保持现状，记进 9.2 残留风险；以后另开一包加 `surveyManage`、`websiteManage` 两个权限键。XL 不改代码。

本节没有新代码，没有跑测试；第 1～8 节的测试结果不变。

### 9.2 残留风险（统筹已接受）

| # | 内容 | 定级 | 说明 |
|---|---|---|---|
| 1 | 单据生成的规则列表、自动生成记录对所有企业管理员可见，会看到别的系统来源单据的标题 | 低 | S06 的设计；只读，不能改动或重试（重试已按第 4 条收紧）。统筹 12-16 决定先接受 |
| 2 | 问卷、官网只看是不是企业管理员，不看权限组：没有任何权限组的管理员也能管全企业问卷（含删答卷）和官网 | 低 | 统筹 12-16 定按 B：保持现状。以后另开一包加 `surveyManage`、`websiteManage` 两个权限键（做法见 9.1 的 A，上线前先给现有管理员的权限组补勾） |

## 10. RT2 复测新发现：员工的发送记录带出整条任务（低到中，已修，第二包补丁）

### 10.1 问题

`Api.companymessagesendrecordlist` 不带 `adminid` 时按本人放行（第 3 节规则不变），但上游把每条记录所属的任务**整行**并进记录。员工查自己的记录就能看到：全部收件人 `sendmanids`、`sendman`，`sendmanopenids`（配了服务号时是同事的微信 openid），筛选规则 `filter_rules`，提醒条件 `condition`，系统号、栏目号 `systemid`、`projectid`，以及已读、已确认名单 `readend`、`confirmendids`。

### 10.2 规则（参照 `companymessagelist` 的裁剪）

| 谁 | 并进记录的任务字段 |
|---|---|
| 企业超管、能管这个任务的管理员（有消息推送权，任务的系统都在可搭建范围里）、平台服务（带口令）、平台查看别家企业（判定已要求平台查看权） | 原样 |
| 普通员工；有推送权但这个任务的系统不在范围里的管理员 | 只给 `id title types autotypes sendgrade level content contenttype image imageposition confirm status sendstyle sendurl sendtime`。记录本身的字段（记录号、是否已看、已确认、时间等，都是本人的）不动 |

顺手做了同类的一处：`companymessagelist` 给员工的收件箱字段里，`sendtype` 去掉 `::__meta=` 尾巴（尾巴里是系统号、栏目号）。实测企业库的 `taskmessage` 没有 `sendtype` 列，这一处现在只是防御，由单测覆盖。

### 10.3 改动

- `server/crontab-patches/files/configs/jdy2_scope.php`：新增函数 `jdy2_scope_filter_sendrecord_task()`；`jdy2_scope_inbox_fields()` 去掉 `sendtype` 的 meta 尾巴。
- `server/crontab-patches/apply-patches.php`：`Api.php` 新增 1 处，标记 `XL send record task fields`。插在 `actCompanymessagesendrecordlist` 取到任务那一行之后、并进记录之前；锚点包含前面 5 行，只命中这一个函数（平台的 `actMessagesendrecordlist` 和按任务查的 detail 不受影响）。文件头的说明改成「+5 处」。
- `server/crontab-patches/repeat-tests/CrontabScopeTest.php`：新增 2 个测试。
- 发布：和第 1～8 节的消息中心补丁同批，重新跑一次 `apply-patches.php`。已打过的 29 处会跳过，只打新的 1 处；`--check` 已验证。没有迁移，也没有新配置。
- 回退：从 `Api.php` 删掉带 `XL send record task fields` 标记的那一行（或换回旧 `Api.php`），`jdy2_scope.php` 不用换。
- 开关：没有新开关。`jdy2_guard_config.php` 的 `mode=log` 只影响拒绝判定，不影响这里的裁剪。要临时回退，按上一条删掉那一行。

### 10.4 误伤

- 普通员工，以及管不了这个任务的管理员，用这个接口查自己的记录时，不再拿到收件人名单、openid、规则、提醒周期等字段。前端没有调用这个接口的页面（`fetchCompanySendRecordList` 只被导出，没有使用处）；收件箱走 `mymessagelist`，不受影响。`SendRecordItem` 用到的显示字段都还在。
- 能管任务的管理员和超管不变。

### 10.5 测试（在 `/srv/jdy-work/XL` 里用 `jdy-safe-run` 跑，跑完已清理）

做法：复制了一份消息中心（上游 crontab，`vendor` 在隔离里用 composer 装），旧 / 新各一份，分别打改动前和改动后的补丁，用 `php -S` 起服务；库为 `wrap_XL_ct`、`wrap_XL_c_11`。**网关是替身**：只回 `/auth/me` 和 `/auth/manage-scope?for=push`，按令牌给 员工 / 推送管理员（范围外）/ 推送管理员（范围内）/ 超管 四种身份。真实网关的 `manage-scope` 第 1～8 节已经用真 HTTP 验过，这次没有改动。

- 真 HTTP，新：**11/11 通过**。
  - 员工查自己的：2 条，12 类敏感字段都没有，标题、正文、确认、图片位置、记录号都在；分页写法同样裁剪。
  - 员工查别人的：403（不变）。
  - 范围外的推送管理员查自己的：已裁剪。
  - 范围内的推送管理员、超管（自己的，以及 `adminid=50` 的）：原样，含 openid 和规则。
  - `companymessagelist`：员工 2 条；能管的管理员原样。
- 真 HTTP，旧（改动前的 XL 补丁）：**3 条失败**，即复现了问题。员工的记录带出 `sendmanids, sendmanopenids, sendman, sendmantype, sendmandeptid, systemid, projectid, filter_rules, condition, readend, confirmendids`；分页写法和范围外的管理员也一样。
- 单测：`CrontabScopeTest` 新补丁 15/15 通过（放在 upstream 旁边跑，「控制器动作都已登记」这条也跑了）；旧补丁加新测试，2 个失败。`CrontabRepeatTest` 9/9 通过。
- 补丁连打两次幂等：第二次「新打 0 处，已打过 30 处」。
- 清理：两个 `wrap_XL_*` 库、`wrap_XL` 账号、`/srv/jdy-work/XL` 都已删除；服务随 `jdy-safe-run` 结束，已确认没有残留进程。

## 11. RT2 复测新发现：删表单 / 删系统后推送任务停不掉（中低，已修，第二包补丁）

### 11.1 只读查清的情况

- **谁在调**：
  - 网关 `upstream/newcube/backend/app/Services/SystemApps/DeletedFormPushTaskStopper.php`：删表单时由 `SystemColumnsEngineController` 调，删系统时由 `SystemAppsEngineController` 调（按被删的表单逐个调）。请求体 `{cid, systemId, columnId, formDeleted: true}`。
  - forms-service `app/Domain/Forms/MessagePush/InvalidFormPushTaskStopper.php`：表单删字段时调，请求体 `{cid, systemId, columnId, deletedFieldKeys: [...]}`。
  - 两处都是上游 newcube 的 3987749（2026-11-05「表单字段及应用删除时批量停用关联推送任务」）开始调用的，期望返回 `{ok: true, disabled: 数字}`。
  - 网关和 forms 发往消息中心（内网地址）时都会带服务间口令，这是第 3 节的改动。
- **消息中心有没有这个方法**：没有。上游 crontab 停在 d1c0c7d，从来没有 `actDisablecompanyformtasks`。B 包交接单（`audit/fix-handoff/B.md`）当时已经记过。正式站 worker `/opt/jdy2/crontab` 也是 d1c0c7d，`grep` 计数为 0。
- **正式站调过几次**：nginx 日志里只有 1 次（2026-12-10，来自 apps 172.16.0.6），返回 500。
- **正式站有没有残留**（只读计数）：
  - 企业库里「已删表单或已删系统、但任务仍启用」的推送任务：**0 条**。只有 `jdy2_company_1` 有任务，共 5 条启用任务，都挂了系统，挂的系统和表单都还在。其它 7 个企业库没有任务。
  - 平台库 `jdy2_crontab.timingtask` 里任务已停用或已删、跑批行却仍启用的：**0 条**。
  - 核对时有一处要说明：查询脚本先放到 db 主机的 `/tmp/xl11_prodcount.sh`，跑完立即删了；没有动任何库或业务文件。

### 11.2 改法

**新文件 `server/crontab-patches/files/configs/jdy2_formtask.php`**
- 判断任务挂在哪个系统、哪个表单。先看 `systemid`、`projectid` 两列，没有再从 `filter_rules`、`condition`、`sendtype` 的 meta 里取。
- 判断任务有没有用到被删的字段。只认三处：日期字段、提醒条件和筛选规则里的字段编号（整值相等）、按表单控件选的接收人。正文里的占位符不算，字段删了只是显示为空。
- 停用：
  - 本次从启用改成停用的任务计入 `disabled`。
  - 所有命中的任务（包括已经停用的）在 `timingtask` 里的跑批行都删掉，待发的表单提醒作业 `taskmessagejob` 改成 `skip`。所以可以重复调：第二次 `disabled=0`，结果一样。
- 判断系统或表单是否已删：看企业库的 `system_apps`、`system_columns`（`deleted_at`），按应用分表时看 `system_{系统}_columns`。查不清（表不存在）就当作没删，照常发。

**`apply-patches.php` 新加 2 处补丁**
- `Api.php` 新增方法 `actDisablecompanyformtasks`（标记 `XL disable form tasks`）：
  - 必须带服务间口令。`jdy2_scope.php` 本来就把它登记为平台服务动作，方法里再核一次，所以 `mode=log` 时也不会放开。
  - 参数必须是这三种之一：带 `columnId` 加 `formDeleted`；带 `columnId` 加 `deletedFieldKeys`；带 `systemDeleted`（停整个系统，网关目前不这么调）。其它组合回 400，不去猜。
  - 停用成功后记一条操作日志，再刷新 cron 文件。刷新失败只记日志：任务已经停用，cron 下一轮执行时也不会发。
- `sendcompanymessage.php` 发送前检查（标记 `XL deleted form skip`）：任务挂的系统或表单已删，就把这一轮的作业标成 `skip`，返回 `skipped_source_deleted`，不发也不扣条数。这道检查在计费和发送之前。
- 文件头的清单已同步更新。

**改动清单**
- 新：`files/configs/jdy2_formtask.php`、`repeat-tests/CrontabFormTaskTest.php`。
- 改：`apply-patches.php`（加上第 10 节，现在一共 32 处）。

### 11.3 发布、回退、开关

- 发布：和第 1～10 节的消息中心补丁同批，重跑 `apply-patches.php` 会自动复制新文件。没有迁移，没有新配置。
  - 前提是网关、forms 的 `INTERNAL_SERVICE_TOKEN` 和消息中心 `jdy2_guard_config.php` 的 `internal_token` 一致，否则删除时仍回 403，前端照样提示「停用未确认」。这和第 3 节是同一个前提。
- 回退：去掉 `Api.php` 里的 `actDisablecompanyformtasks` 方法（回到 500，即原状），去掉 `sendcompanymessage.php` 里带 `XL deleted form skip` 的那一段。
- 开关：没有新开关。

### 11.4 误伤

- 删表单、删系统后，这张表单或这个系统下的推送任务会被停用，跑批行会被删掉。把表单从回收站恢复后，任务不会自动重新启用，要手动启用。启用时上游会重建跑批行。
- 删字段只停实际用到这个字段的任务，同一张表单上的其它任务不受影响。
- 系统和表单都还在的任务，发送不受影响（每次发送前多两条按主键的查询）。

### 11.5 测试（`/srv/jdy-work/XL`，`jdy-safe-run`，跑完已清理）

做法和第 10 节一样：复制一份消息中心，旧（改动前的 XL 补丁）/ 新各一份，用替身网关，库为 `wrap_XL_ct`、`wrap_XL_c_11`。企业库里手工建了最小的 `system_apps`、`system_columns`。

**跑过并通过：新代码真 HTTP 16/16**
1. 企业超管或员工自己调、不带服务口令：403，任务都不动。
2. 删字段：表单 41 删掉 `f_amount`，只停用到它的任务 3；同一张表单上的任务 6 不动。
3. 删表单 40：任务 1、2 停用；跑批行 1、2 删掉，4、5 还在；待发作业变成 `skip`，已发的作业不动。
4. 重复调：200，`disabled=0`。
5. 参数不全：400。
6. 删系统 5（硬删系统和栏目后按表单回调）：任务 4 停用，跑批行删掉。
7. 跑批：把任务 2、4 改回「启用」模拟漏停，`sendcompanymessage.php` 两次都返回 `skipped_source_deleted`，没有写收件箱。没挂表单的任务 5、表单还在的任务 6 照常进入发送：任务 5 写了 1 条收件箱，推送因为测试环境没有 MQTT 而失败；任务 6 因为筛选条件没命中单据，按原逻辑不发。

**跑过但失败：旧代码 11 条（这是预期，即复现了问题）**
- 每次调用都 500，日志是「no method:actDisablecompanyformtasks」，任务和跑批行都不动。
- 已删系统的任务 4 跑批时照样去发，写了收件箱。

**其它跑过并通过**
- 单测 `CrontabFormTaskTest` 2/2、`CrontabScopeTest` 15/15、`CrontabRepeatTest` 9/9。
- 第 10 节真 HTTP 回归 11/11。
- 补丁 `--check`：可打 0 处，已打过 32 处。

**没跑**
- cron 文件刷新：测试环境没有 `serverip` 行，`updatecrontab` 返回 `serverip_empty`，只记了日志，按设计不影响停用结果。正式站有 `serverip`，这一步走的是上游原来停用任务时的同一个函数。
- 真实网关和 forms 发起删除的全链路：两边调用方没改，请求体按上游代码核对过。

### 11.6 正式站核对和清理 SQL（只读核对已做，结果为 0；清理**没有执行**）

在 db 主机上运行，每个企业库替换一次 `jdy2_company_1` 和 `'1'`。平台库是 `jdy2_crontab`。

```sql
-- 只读核对：已删表单 / 已删系统、但仍启用的推送任务，以及它们还在启用的跑批行
SELECT t.id, t.title, t.types, t.systemid, t.projectid, t.status,
       (SELECT COUNT(*) FROM jdy2_crontab.timingtask tt
         WHERE tt.t_cid = '1' AND tt.t_platform = 'crontab' AND tt.t_taskid = t.id AND tt.t_status = '启用') AS active_timing_rows
FROM jdy2_company_1.taskmessage t
WHERE (t.isdel = '0' OR t.isdel IS NULL) AND t.status = '启用'
  AND ( (t.systemid REGEXP '^[1-9][0-9]*$' AND NOT EXISTS (SELECT 1 FROM jdy2_company_1.system_apps a WHERE a.id = t.systemid))
     OR (t.projectid REGEXP '^[1-9][0-9]*$' AND NOT EXISTS (SELECT 1 FROM jdy2_company_1.system_columns c WHERE c.id = t.projectid AND c.deleted_at IS NULL)) );

-- 清理（先备份，确认上一条的结果后再执行；本次没有执行）
-- 1) 停用这些任务
UPDATE jdy2_company_1.taskmessage t SET t.status = '停用'
WHERE (t.isdel = '0' OR t.isdel IS NULL) AND t.status = '启用'
  AND ( (t.systemid REGEXP '^[1-9][0-9]*$' AND NOT EXISTS (SELECT 1 FROM jdy2_company_1.system_apps a WHERE a.id = t.systemid))
     OR (t.projectid REGEXP '^[1-9][0-9]*$' AND NOT EXISTS (SELECT 1 FROM jdy2_company_1.system_columns c WHERE c.id = t.projectid AND c.deleted_at IS NULL)) );
-- 2) 删掉这些任务（系统或表单已删）的跑批行。只针对来源已删的任务：
--    普通「暂停」的任务的跑批行不要删，表单提醒重新启用时要靠它们（正式站现有 14 行这样的）。
--    执行后要刷新 cron：在消息中心随便启停一次任务，或者跑部署脚本里的 cron 刷新。
DELETE tt FROM jdy2_crontab.timingtask tt
JOIN jdy2_company_1.taskmessage t ON t.id = tt.t_taskid
WHERE tt.t_cid = '1' AND tt.t_platform = 'crontab'
  AND ( (t.systemid REGEXP '^[1-9][0-9]*$' AND NOT EXISTS (SELECT 1 FROM jdy2_company_1.system_apps a WHERE a.id = t.systemid))
     OR (t.projectid REGEXP '^[1-9][0-9]*$' AND NOT EXISTS (SELECT 1 FROM jdy2_company_1.system_columns c WHERE c.id = t.projectid AND c.deleted_at IS NULL)) );
```
