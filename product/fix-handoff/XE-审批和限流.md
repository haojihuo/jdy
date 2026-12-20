# XE 审批保存、单据生成权限、限流（S06-5 / S06-6 / S06-7）

状态：代码在工作区，已测通，**没有部署**。没有数据库迁移，没有新增配置项。

## 1. 改了什么

### S06-5 启用中的审批流不能被改坏
- 查明的现状：电脑端设计器只能编辑「草稿」版本，启用中和历史版本都是只读；正常做法是「新增版本 → 保存 → 启用」。所以这次的拦截不影响正常编辑。
- 往**启用中**的版本保存时，跑一遍和「启用」相同的检查，不合格就拒绝，并提示点「新增版本」。草稿、历史版本照旧可以存半成品。
- 顺带修好：以前可以冒用另一个栏目的名义改到别的栏目的流程版本，现在会拒绝。
- 节点没人审批、又**没有设置**「空审批人」时，从「自动通过」改为「暂停」。暂停的单子在 P4 的「走不动的单子」里能看到、能处理。设计器里没设置的节点也显示为「暂停」。
- 已经设置了「自动通过」「转给指定人」等的，照原设置执行。
- AI 发布、应用安装、沙箱合并和回退沿用 P4 的口径：分支没有兜底只记日志，不拦。

### S06-6 单据生成规则和作废关联
- 新建、修改、启用、停用、删除规则，以及作废关联，除了要是管理员，还要有「表单设计器维护/发布」权限，并且涉及的**每一个**系统都在可搭建范围内：来源、目标、取数来源、回写目标。修改时新旧两份规则涉及的系统都要查。
- 超级管理员不受系统范围限制，这样能清理已删除系统留下的规则。
- 查不到权限时（企业服务不通）一律拒绝，回 503，不放行。
- 没有权限的人，关联面板上不再出现「作废」按钮。

### S06-7 限流
- 原因：框架会把限流排到身份识别之前，限流时还不知道是谁，全平台就共用一个计数。
- 有问题、已修：docgen、page、billing、market、partner、custops、log，以及 survey 的登录后填写、site 的「刷新市场数据」。现在按「企业 + 人」计数。market、partner 的内部接口按「服务 + 企业」。
- 网关里几组公开接口（小程序通知、分销落地、问卷公开页、市场截图）原来共用同一个 IP 计数，现在各算各的；生成小程序码改为每人每分钟 30 次。
- 查过、不用改：ops、weboffice、site-api、ai、datafactory、bridge、jianji、customer-stats、billing 的内部接口和支付通知、installer（没有限流）。其中只有 weboffice 有两企业测试，其余是读代码得出的。
- 没登录的公开接口按真实来源 IP。服务只信任本机转发，网关只信任配置里的代理，入口机用真实来源覆盖请求头。

## 2. 要发布的文件

**网关和审批（改 overlay 后重打补丁、重建）**
- `overlay/patches.d/99z-xe-approval.mjs`（新增；同时改后端和前端）
- `overlay/newcube/services/workflow-service/app/Jdy2/ActiveFlowSaveCheck.php`（新增）
- `overlay/newcube/backend/app/Http/Controllers/Api/V1/MpBridgeController.php`
- `overlay/newcube/backend/app/Providers/` 下：`MpBridgeServiceProvider.php`、`Jdy2SiteMarketMenuServiceProvider.php`、`SurveyBridgeServiceProvider.php`、`MarketBridgeServiceProvider.php`（最后一个**含别人的改动**）

**电脑端前端（要重新构建）**
- `overlay/vueweb/src/views/basic-settings/approval-flow-designer/utils/normalize-flow.ts`（**含 P4 的改动**）
- `overlay/vueweb/src/views/ai-studio/modules/flow-inspector.vue`（**含别人的改动**，本包只改 1 行：没设置时显示「暂停」）

**单据生成**（`docgen-service/`）
- `app/Docgen/Platform/BuildGate.php`（新增）
- `app/Docgen/Platform/CompanyClient.php`（**含别人的改动**）
- `app/Http/Controllers/RulesController.php`、`LinksController.php`
- `bootstrap/app.php`

**限流**
- `bootstrap/app.php`：page、billing、market、partner、custops、log、survey 七个服务
- `app/Providers/AppServiceProvider.php`：market、partner、custops、survey、site 五个服务
- `site-service/routes/site-market.php`

测试文件（不上线）：各服务的 `RateLimitIsolationTest.php`、`docgen-service/tests/Feature/BuildScopeTest.php`、`docgen-service/tests/FakePlatform.php`、`Jdy2ActiveFlowSaveTest.php`、`Jdy2RateLimitIsolationTest.php`。

发布顺序：
1. 审批补丁和 `ActiveFlowSaveCheck.php` 必须一起上，缺一个审批服务会报错。审批检查依赖 P4 的审批兜底，P4 要先上或一起上。
2. docgen 的五个文件一起上。
3. 各服务替换文件后，重建配置和路由缓存，并重载 PHP。
4. 前端可以晚于后端，晚的这段时间只是显示不一致。

## 3. 回退
- 没有数据要改，恢复发布前的文件、重建缓存、重载即可。网关和审批要用发布前的整份构建恢复，不能只删补丁文件（补丁不会自己撤销）。
- 各项可以分开回退。回退审批后，已经暂停的单子仍是暂停，管理员照样能处理。

## 4. 会影响客户现有用法的变化
1. **没设置「空审批人」的老流程**：遇到没人审批时，以前自动通过，现在暂停等管理员处理。
2. **没有表单设计器维护权限的管理员**：不能再建、改、启停、删单据生成规则，也不能作废关联。跨系统规则要对每个系统都有权限。要用的人，请超级管理员补权限。
3. **限流按人算**：一个人刷满只影响自己。全平台合计的请求量上限因此变大，服务器压力只能靠机器和入口防护来兜。
4. 生成小程序码从按 IP 改为按人，同一办公室不再互相影响。

## 5. 还没解决、要负责人定的
- **「自动通过」仍然是新建节点的默认值**（设计器和 AI 生成的流程都会写上）。管理员在新版本里留空审批人会被启用检查拦住；但审批人是「部门主管」这类、运行时找不到人的，仍会自动通过。要不要把默认改成「暂停」，请负责人定。
- **上线前已经被改坏的启用中版本不会自动修好**。如果节点上写着「自动通过」，仍会没人审批就过。上线前建议查一遍「启用中、审批人为空」的流程；P4 的核查脚本只查分支和走不动的单子，不查这一项。
- 单据生成的「重试」类操作和查看规则，仍然只要求是管理员，本次没改。

## 6. 测试

### 跑过并通过
- 先在旧代码上重现，再在新代码上通过：审批 15 个测试，旧 5 失败、新全过；单据生成权限 8 个，旧 6 失败、新全过；网关限流 3 个，旧全失败、新全过；九个有问题的服务的两企业隔离测试，旧全失败、新全过。weboffice 新旧都通过，说明它原本没问题。
- 服务全量（新代码）：page 40、weboffice 80、ops 37、survey 51、log 58、custops 69、docgen 87、site 296、market 301、billing 198、partner 497、workflow 203，0 失败（ops、log、market、partner 各有跳过，数量 2、2、22、34）。
- 真 HTTP 整链路（新代码，0 失败）：审批设计、启用、提交、处理，加内部发布走法；单据生成从建规则到生成、审批、作废、重新生成；伪造来源地址（单机和「入口机 → 应用机」两种转发）。
- 限流（真 HTTP，测试环境把每人上限调到 60 次/分钟，其余代码不变）：4 个人同一分钟各 40 次，新代码 6 个服务 0 次误拦，旧代码 6 个服务都误拦；一个人刷满后，新代码只有本人被限，旧代码连别的企业一起被限。page 和 market 用的接口回的是 422、403，只能说明没被限流误拦，不代表业务成功。log、survey、site 没有跑这一项，靠服务测试覆盖。
- 前端：补丁连打两遍，第二遍 0 处；类型检查改动前后都是 215 个错误，没有新增。

### 跑过但有失败（改动前后失败的用例完全相同，不是本次引起）
- 网关 725 个测试 29 失败；企业 432 个 7 失败 1 错误；用户 276 个 33 失败；表单 500 个 2 失败；打印 37 个 2 失败。

### 没跑
- 电脑端没有正式构建，也没有在浏览器里走查。
- AI 发布、应用安装、沙箱合并没有从头跑，只按它们的调用方式直接调了审批服务。
- 真实的多台机器环境没有测，是在一台机器上模拟的两层转发。正式站没有碰，正式站的代理配置需要发布负责人核对。
- 测试期间和之后，billing、market、partner、site 和网关、表单仍有同事在改。发布前请用最终合并的代码再跑一遍全量。

## 7. 清理
测试服务器的 `/srv/jdy-work/XE`、`wrap_XE_*` 库和账号都已删除，没有留下进程。
