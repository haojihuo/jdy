# OB 走查问题修复交接单（2026-12-16）

依据 `product/release/R16/走查-主线.md`、`走查-付款商店.md`。**只改了工作区，没有部署，没有改 git 状态**，等用户同意再发。

## 一、逐条结果

| 条 | 结果 | 说明 |
|---|---|---|
| 1 审批标题是编号 | 已修 | 网关只在「审批接口已经返给本人的单据」上补栏目名；搭建接口对员工仍是 403，没有放开。取不到名字时显示「审批单 #编号」 |
| 2 回单打不开、只有一个单号 | 已修 | 平台管理员且有「财务查看」权限，才能只读打开 `billing-receipt` 类文件，并记日志；改、删和别的文件仍拒绝。列表和入账弹窗同时显示 PY、RC |
| 3 未裁决写「平台裁决」 | 已修 | 没裁决时后端给空值，三端详情都不再出现 |
| 4 通知点开页面不对 | 已修 | 上架审核通过 → 作品与上架；售后通知带单号，三端直接打开该售后单 |
| 5 时间少 8 小时 | 已修 | 走不动的单子、审批流设置的保存和发布时间 |
| 6 搜索框压住按钮 | 已修 | 宽度不够时工具栏换行 |
| 7 生成规则提示未发布 | 已修（读取时兜底） | 发布记录存在但没写表单版本号时，用平台填单页同一个版本。**不改库**；真没发布的仍提示未发布 |
| 8 文案与空字段 | 已修 | 商品名、买家（脱敏编号）、金额都有值；钱包、订单、流程里的英文代码改成中文；「（月付）」只出现一次；菜单名跟着功能开关走。英文按钮（Cancel/OK）靠已有补丁 `80a-element-locale.mjs`，这次要一起发 |
| 9 协议正文为空 | 已修 | 申请人不能勾选，后端也拒绝提交；「上线准备」多一张协议待办卡 |
| 10 同一分钟第二条通知丢 | 已修 | 通知编号按事件区分；同一件事重复投递仍只发一条 |

## 二、要发布的文件

发布前请按 R16 的办法与线上逐个比对，只带下面这些。

**market-service**（`app/Modules/`）：`AfterSale/Http/Controllers/AfterSaleController.php`、`AfterSale/Services/AfterSales.php`、`Discovery/Services/Questions.php`、`Listing/Services/{ReviewPipeline,ListingSweep}.php`、`Pricing/Services/PricingSweep.php`、`Promotion/Services/Promotions.php`、`SiteItems/Services/SiteReview.php`、`Trade/Http/Controllers/PartnerSalesController.php`

**billing-service**：`app/Http/Controllers/WalletController.php`、`app/Billing/Partner/PartnerOrderService.php`

**partner-service**（`app/Modules/`）：新 `Core/Services/NotifyRef.php`、新 `Flow/Support/AgreementText.php`；`Core/Http/Controllers/LaunchController.php`、`Core/Services/{LaunchService,PartnerLifecycle,PartnerOrders}.php`、`Coop/Ports/CoreNotifyPort.php`、`Flow/Runtime/Engine.php`、`Flow/Definition/FlowValidator.php`、`Flow/Ports/CoreAdapter.php`、`Flow/Services/InstancePresenter.php`

**docgen-service**：`app/Docgen/Platform/{CompanyClient,FormsClient}.php`、`app/Providers/AppServiceProvider.php`

**网关 overlay**（`overlay/newcube/backend/`）：新 `app/Http/Middleware/Jdy2ApprovalColumnNames.php`；`app/Providers/Jdy2FormsGuardServiceProvider.php`、`app/Http/Middleware/{Jdy2OssGuard,Jdy2GatewayResponseFilter}.php`、`app/Http/Controllers/Api/V1/Jdy2LaunchController.php`、`config/{jdy2_dataplane,jdy2_guard}.php`

**补丁**（`overlay/patches.d/`）：新 `99z-walk-fe.mjs`、新 `99z-walk-oss.mjs`（改 oss-service 的 `OssFileService.php`）、已有未上线的 `80a-element-locale.mjs`。三个都要加进 `product/release/R16/规则.py` 的 `PATCH_OK`。

**部署脚本**：`server/apply-overlay.sh`（只带 `JDY2_AI_GUIDE_CONFIG_ENABLED` 那段；AI 鼠标那行是别人的）

**电脑端**（`overlay/vueweb/src/`）：
- 新 `jdy2/approval/column-names.ts`；`jdy2/approval/stuck-instances.vue`
- `service/api/{launch,market,partner-flow}.ts`，`typings/{billing-admin,partner-flow,market-partner}.d.ts`
- `components/billing/{billing-format.ts,billing-checkout.vue}`、`components/market-seller/seller-dict.ts`
- `views/plan-center/modules/{orders-tab,wallet-tab}.vue`、`views/app-market/after-sales/index.vue`
- `views/partner-center/market-sales/index.vue` 及 `modules/{after-sales,sales-orders}.vue`
- `views/partner-join/components/nodes/node-self-check.vue`
- `views/platform-manage/`：`billing-finance/index.vue`、`market-after-sales/index.vue`、`sys-launch/index.vue`、`sys-launch/components/launch-cards.ts`、`guide-chat/modules/use-config-reviews.ts`、`sys-guide/guide-routes.ts`

**发布注意**
1. 没有数据库迁移。
2. 「上线准备」：旧页面遇到不认识的卡片会出错，所以**先发电脑端，再发 partner-service 和网关**，或同一窗口一起发。
3. `JDY2_AI_GUIDE_CONFIG_ENABLED` 要和 ai-service 的实际开关一致；不设就是「教程问答」。
4. 发布后平台要马上填协议正文：《合作伙伴协议》和加身份流程的《伙伴合作协议》。**不填，新申请人会停在签协议这一步**（这是要求的行为）。正在办的申请，补好并发布后刷新即可继续。

## 三、检查结果

**先在旧代码上跑新测试，都按预期失败**：billing 2、docgen 1、网关 5、market 3、oss 1、partner 9。

| 服务（全量，新代码） | 结果 | 与基线比 |
|---|---|---|
| billing | 197 通过 | 基线 195 |
| docgen | 78 通过 | 基线 77 |
| partner | 494，0 失败，26 跳过 | 基线 484 |
| market | 298，0 失败，20 跳过 | 基线 296 |
| 网关 | 622，**18 失败**，4 跳过 | 18 个与基线逐个相同 |
| oss | 35，**1 错误** | 基线就有（示例测试缺 APP_KEY） |

- 电脑端：构建通过；类型检查 130 个原有错误，与 R16 基线逐条相同，没有新增；上线准备卡片测试 6 个通过。
- 补丁：工作区树和正式站等效树各打两遍，第二遍没有新改动。
- 浏览器：隔离环境跑真实服务，1280 和 1440 各走一遍，截图人工看过。覆盖审批列表与详情、回单、入账弹窗、上线准备、协议、走不动的单子、审批流设置、表格工具栏、钱包与订单、销售订单、三端售后。
- 市场订单和售后单是直接写进隔离库的，伙伴身份也是改库激活的，没有走完整的购买、入驻流程。

**没跑**：真实支付、短信；消息铃铛里真的点一下（只测了通知里的地址能打开正确页面，地址本身由后端测试保证）；AI 配置助手开关打开后的浏览器画面（网关测试覆盖了菜单名）。

## 四、误伤风险

- 栏目名：每次审批接口多一次内部查询（缓存 60 秒）；查询失败时原样返回。栏目改名最多晚 1 分钟生效。
- 回单：新上传的回单改为私有存储；**以前上传的仍在原来的公开位置**，没有搬。`OSS_PLATFORM_RECEIPT_READ=false` 可以关掉平台读取。
- 生成规则兜底：如果栏目的最新表单版本和发布时不同，取最新，与填单页一致。
- 通知：以前被误丢的第二条现在会发出来，数量会比以前多。

## 五、遗留

- `/partner-center/market-joint` 页面不存在，联合协议通知的链接仍打不开，需要先定页面。
- 栏目页发布仍不写表单版本号，这次只在读取时兜底。
- 收款说明里写「附言填写充值单号」，但页面给的附言是 PY 付款单号；建议统一成「填写上面的附言单号」，可用 `BILLING_BANK_REMARK_HINT` 改。
- 走查-付款商店的第 7、8 条和安装提示、付款期限不一致不在本次范围。
- 工作区里同时有别人未上线的改动（富文本清洗、表单规则、身份校验、AI 鼠标等），不在本清单内。

---

# 二期：RT3 真浏览器走查问题（进 R18，2026-12-16）

依据 `product/security-round/RT3-报告.md`。**只改了工作区，没有部署，没有碰正式站，没有改 git 状态。**

## 六、逐条结果

| 条 | 结果 | 说明 |
|---|---|---|
| O4 电脑端附件点不开 | 已修 | 查看页、编辑页、明细行、待办、已办、我发起的都能点开。只用单据接口已经给的带签名地址，页面不另外取地址，**权限没有放宽** |
| O3 公开表单一直「上传中…」 | 工作区早已修好，但没进发布 | `FileControl.vue` 在 R18 的 `旧改动清单.tsv` 第 137 行标了 `fd8-drop`，所以 R17 仍有问题。**这次要带上并重新构建问卷页面** |
| N1 退款确认框写反 | 已修 | 订单退款：写明退到企业余额、不退银行卡和微信，以及会收回什么。余额退款：写明从余额扣、怎么退给客户、不影响已开通的套餐 |
| N2 坏链接一点就刷新 | 已修 | 没有可用地址的链接变成普通文字，字和格式保留。电脑端、手机端、4 份服务端清理规则一起改 |
| O6 能选到已停用的人 | 已修 | 停用的人在选人框里标「冻结」且不能勾；保存失败改成中文并写出人名 |
| O7 没有表单维护权限仍看到「新建版本」 | 已修 | 只能查看，并说明原因。服务端原来就拦着写操作，没有动 |
| O10 时间是原始格式 | 已修 | 草稿箱、资源包有效期 |
| O11 对公转账「实际到账」 | 已修 | 改叫「入账金额」，写明不能改、对不上就驳回 |
| O12 待办分不清、角标对不上 | 已修 | 列表加「审批编号 #」；手机待办把退回要重提的也列出来，和角标一致 |
| O13 已同意显示红色、设计提示、「生成到」显示 0 | 已修 | 设计提示电脑和手机都改成「暂无数据」一类的话 |
| O13 1280 宽出界；打印页的设计提示 | **没有重现** | 1280 下量了工具栏、日期框（四列布局、明细行）、高级搜索、列表设置，都没有出界。打印页代码里没有这句话，走查企业没有打印模板，**打印预览没有实测**。请 RT3 给出具体页面 |
| O14 手机审批列表的 403 | 已修 | 是查栏目名的接口，员工没权限。审批接口已带栏目名，改用它，不再请求 |

**只列出、没有改的**

- O1「改数量后总额不重算」、O2「审批人为空自动跳过」：等用户定。
- O5：在线文档组件由发布负责人处理。
- O8：员工侧没有接口能告诉页面记录是否锁定，要先加后端接口。
- O9：涉及规则，没有动。
- O12 想在待办里直接显示单据标题：要先定哪些字段能给审批人看，所以这次只加编号。

## 七、要发布的文件

**补丁**：新 `overlay/patches.d/99z-walk-rt3.mjs`，要加进 R18 `规则.py` 的 `PATCH_OK`。它改 vueweb 的附件控件、运行时容器、审批待办 / 已办 / 只读详情、草稿箱、审批流设计器、选人接口，和 company-service 的 `SysAppAccessService.php`。

**富文本规则（XA 的文件，必须同一批发，否则各端结果不一样）**
- `overlay/vueweb/src/utils/jdy2-rich-html.ts`
- `mobile-h5/utils/core/{rich-html,safe-url}.js`
- `app/Support/RichHtmlSanitizer.php` 四份内容相同：market-service、partner-service、overlay 的 company-service 和 forms-service

**电脑端**（`overlay/vueweb/src/`）：新 `utils/jdy2-attachment-link.ts`（补丁要用，必须一起带）、新 `views/platform-manage/billing-finance/refund-text.ts`；`views/platform-manage/billing-finance/index.vue`、`views/docgen/rules-dialog.vue`

**手机端**（`mobile-h5/`）：`pages/approval/{list,detail}.vue`、`pages/search/index.vue`、`utils/approval/list-display.js`、`utils/form-runtime/schema/subform-field.js`

**后端**：`billing-service/app/Billing/OrderService.php`

**问卷**：`survey-service/h5/src/components/controls/FileControl.vue`（从 `fd8-drop` 改成要发），重新构建 `survey-service/h5`

没有数据库迁移，没有新开关。电脑端、手机端、问卷页面都要重新构建。

## 八、检查结果

**浏览器**（靶场 RG，自建企业 107，后端是 R17；旧页面先重现，再换成新页面）

| 范围 | 旧页面 | 新页面 |
|---|---|---|
| 电脑端 1280、1440：附件、坏链接、草稿、待办、已办、我发起的 | 34 项，26 项不过 | 34 项全过 |
| 编辑页附件实际打开的内容 | — | 4 项全过 |
| 退款、入账、审批流权限、公开表单（1280、1440、手机） | 都能重现 | 全过；订单退款真的通过了一笔，钱到了余额 |
| 手机 375 待办、详情 | 6 项不过 | 10 项全过 |
| 「生成到」 | 显示 0 | 通过 |

附件权限：没有单据权限的同事、只管别的系统的管理员、被收回权限的人直接要附件都是 404，停用的人是 401。

**后端全量**（旧代码和新代码各跑一遍，按失败名字比对）

| 服务 | 新代码 | 与旧代码比 |
|---|---|---|
| billing | 227 通过 | 相同 |
| market | 308，0 失败，20 跳过 | 相同 |
| partner | 504，3 失败，26 跳过 | 3 个相同，原来就有 |
| forms | 531，2 失败，47 跳过 | 2 个相同，原来就有 |
| company | 443，10 失败 | 10 个原来就有 |

- 新加的清理测试在旧代码上按预期失败。
- 富文本：134 种绕过写法，电脑端、手机端、服务端清理后都没有执行脚本；37 种正常内容不变；电脑端和手机端结果完全一致。
- 构建：电脑端、手机端、问卷都通过。类型检查 130 个原有错误，与 R17 逐条相同。
- 前端单测：项目没装 vitest，在自己目录临时装了跑。532 个用例新旧都是 472 过、60 败，失败的是同一批；退款文案 3 个通过。
- 补丁：在 R18 树上第一遍打 22 处，第二遍 0 处。

**没跑**：survey-service 后端测试（后端没改）；手机端 `form-data.test.mjs`（缺路径别名，跑不起来）；资源包日期和「停用人员」中文提示在浏览器里的样子（靶场后端是旧代码，日期只单独验了格式，中文提示没有实测）；小程序。

## 九、误伤风险和提醒

- 审批流设计器查不到权限时按「只能查看」处理，刷新即可恢复。
- 单据下次保存时，原来的 `weixin://` 链接会在库里变成文字，**地址不再保留**。
- **附件地址去掉签名仍能打开**，新旧都一样：`JDY2_OSS_LINK_MODE` 现在是「只记录」档，是 XD 定的观察期。切到拦截前，拿到完整地址的人都能打开。
- 服务端对 `javascript&colon;` 这类写法留下一个打不开的相对链接，电脑端和手机端会变成文字。不会执行脚本，原来就有，没有改。
- 靶场里留下了自建企业 107 和它的单据、问卷、一笔待审退款（10 元）和一笔待审转账（123 元）。

---

# 二期第二轮：RT3 在 R18 上的走查（并进 R18 第二包，2026-12-16）

依据 `product/security-round/RT3-报告.md` 的 R18 一节。**只改了工作区，没有部署，没有碰正式站，没有改 git 状态。** O1（审批人改数量总额不变）、O2（新节点默认自动跳过）等用户定，没有动。

## 十、逐条结果

| 条 | 结果 | 说明 |
|---|---|---|
| R1 自定义页面用不了界面上发布的表单 | 已修 | 栏目页「发布表单」不写表单版本号（只有仪表盘钉版本），page-service 却要它。现在没钉版本时取该栏目最新保存的版本，和单据生成、官网同一个口径；只读，不回写发布记录。权限检查不变：问发布记录仍用当前操作人身份，没有设计权限照样拒绝。提示分开说：没有设计权限、还没发布、发布了但表单没保存过字段、暂时问不到 |
| R2 开了转交 / 加签却没圈人，按钮不见了 | 已修 | 见下面「R2 的取舍」 |
| O12 电脑待办标题只有表单名 | 已修 | 待办、已办标题改成「表单名 · 单据内容」：先取流水号，没有就取第一个有值的单行文本，只看主表，超长截断。值只来自列表接口已经按节点剪掉隐藏字段的 `form_data`，不会比点进详情看到的多 |
| O12 手机首页角标要点「确认更新」 | 已修 | 首页先显示列表带回来的数，服务端的数一到直接换上，不再弹框 |
| 低：售后、退款里的英文代码 | 已修 | 新记录服务端直接写中文（售后处理记录「提交售后：未安装退款」、退款原因「售后 AS…：未安装退款」）；已存下的老记录在买家、服务商、平台三处页面显示时换成中文。平台退款列表的渠道显示「对公转账」等中文 |
| 低：「发起」列显示 0 | 已修 | 系统自动发起的退款显示「系统自动发起」 |
| 低：「充值单号」「付款单号」叫法 | 已修 | 附言里填的是 PY 开头的付款单号：付款页写「转账附言（付款单号）」，默认提示改成「附言里填写付款单号」，已存下的旧提示在页面上也换掉；平台列表表头改「付款单号（附言）/ 充值单号」；订单页「转账单号」改「充值单号」 |
| 低：市场退款审批框写「原路退回」 | 已修 | 改成按付款时的组成退回企业账户（现金、赠送金、钱包各回各的），写明不会退到银行卡、微信或支付宝 |
| 低：买断商品的售后弹窗列了不适用的类型 | 已修 | 订单接口每行多给两项：订阅月数、安装模式。弹窗只列这张单可能适用的：组合部分退要有组合商品，订阅退订要年付订阅，托管无理由退要托管模式。时限、是否安装等仍由服务端判。旧接口没这两项时不过滤 |
| 低：两人审核「没登记为平台员工」 | 已修 | 改成「……请联系平台超管在员工管理里登记」。服务端两处（`SameStaff`、网关 `OpsStaff`）和三处测试一起改 |
| 低：二维码扫码失败没说是平台配置问题 | 已修（补丁） | 用 qrstudio 的补丁脚本 `server/market-patches/qrstudio/apply.sh` 改，不动 `upstream/`。新加第 6 步（标记 `jdy2-qr-h5origin`），放在 XL 的第 5 步之后，没动前面的段落。只在「移动 H5 地址未配置」这一种情况下，落地页说明「平台还没有配置手机端页面地址，这是平台的配置问题，不是这张二维码或入口码配错了」，并请联系平台管理员在「二维码与移动 H5」里配置；其他缺信息的情况、跳转逻辑、状态码都不变。根本原因仍是靶场的 `QR_MOBILE_H5_ORIGIN` 为空（正式站按域名自动推导） |

**R2 的取舍：选「设计器保存时拦下」，不选「没圈人就任何人可选」。**

- 转交和加签的人会完整继承本节点的字段权限（含隐藏字段）。后端只认设计时圈好的人，这是有意的。改成「任何人可选」等于让每个审批人都能把敏感字段甩给任意同事，权限放宽了，而且是悄悄放宽：老流程升级后自动生效，没人察觉。
- 所以：设计器「保存」「启用流程」时检查所有节点（含条件分支里的），开着却没圈人就不让保存，提示写明哪个节点的哪个按钮，请选人或关掉。
- 已经启用的老流程不会被改：审批人那里**按钮照样显示**（电脑端和手机端），点了说明「这个节点开了『转交』，但流程里没有设可以转交给谁。请联系流程管理员在审批流设计里补上人选」。加签来的任务本来就不能再转交加签，不显示。
- 对老流程影响最小：不改数据、不改后端、不放宽权限，按钮不会消失。
- 「管理已有版本」里直接启用某个版本时，也先取出那一版的内容做同样的检查（第二次补上）。取不到内容就提示启用失败，不启用。

## 十一、要发布的文件

**补丁**：新 `overlay/patches.d/99z-walk-rt3b.mjs`，要加进 R18 `规则.py` 的 `PATCH_OK`。改 vueweb 的审批流设计器（4 处）、待办详情、待办列表、已办列表，依赖 99z-walk-rt3。

**二维码**：`server/market-patches/qrstudio/apply.sh`（新第 6 步），新测试 `server/market-patches/qrstudio/files/test/com/qrstudio/scan/service/ScanMobilePagePlatformConfigTest.java`。发布时照原流程跑 apply.sh 再构建 qrstudio jar。这个文件里同时有 XL 未提交的改动（managescope、建表自愈），要一起发。

**电脑端**（`overlay/vueweb/src/`）
- 新文件（补丁要用，必须一起带）：`jdy2/approval/candidate-buttons.ts`、`jdy2/approval/list-summary.ts`，以及测试 `jdy2/approval/{candidate-buttons,list-summary}.test.ts`
- `typings/market.d.ts`、`components/market/market-dict.ts`、`components/billing/billing-bank-transfer.vue`
- `views/app-market/after-sales/index.vue`、`views/platform-manage/market-after-sales/index.vue`、`views/partner-center/market-sales/modules/after-sales.vue`
- `views/platform-manage/billing-settlements/modules/refunds-tab.vue`、`views/platform-manage/billing-finance/index.vue`、`views/plan-center/modules/orders-tab.vue`

**手机端**（`mobile-h5/`）：`pages/home/index.vue`、`pages/approval/detail.vue`、`utils/approval/detail-form.js`

**后端**
- page-service：`app/Page/Platform/CompanyClient.php`、`app/Page/Platform/FormsClient.php`、`app/Page/Manifest/ManifestValidator.php`，新测试 `tests/Feature/PublishStateTest.php`
- market-service：`app/Modules/AfterSale/Services/AfterSales.php`、`app/Modules/Trade/Services/Orders.php`
- billing-service：`app/Billing/Payments/BankTransferChannel.php`、`config/billing.php`、`tests/Feature/RT1StaffReviewTest.php`（只改一句期望文字）
- `packages/jdy-ops-client/src/SameStaff.php` 和 `tests/SameStaffTest.php`；`overlay/newcube/backend/app/Support/Jdy2/OpsStaff.php` 和 `tests/Feature/Jdy2ConfigChangeGatewayTest.php`

**注意**：`SameStaff.php`、`OpsStaff.php`、`RT1StaffReviewTest.php` 里有 XF 的「登记证件」改动。按协调人决定，我这一句提示**跟 XF 那批一起发，两批都在第二包里**。

没有数据库迁移，没有新开关。电脑端、手机端要重新构建。如果正式站的 `BILLING_BANK_REMARK_HINT` 填过旧文字，会继续显示旧文字（页面会把「充值单号」换成「付款单号」）。

## 十二、检查结果

**浏览器**（靶场 RG，后端是 R18；自建企业换成了 **120**（原来的 107 已随靶场还原失效），旧页面用 R18 的构建，新页面用本次构建）

| 场景 | 旧页面 | 新页面 |
|---|---|---|
| 电脑待办列表（1440、1280） | 两条都只写「采购申请单A」 | 「采购申请单A · OB走查领料 2 号」「…1 号」 |
| 电脑待办详情：节点开了转交、加签但没圈人 | 只有同意、拒绝 | 有转交、加签；点了弹出说明 |
| 设计器（设计中版本）点保存、启用流程 | — | 两次都提示「「主管审批」的转交、「主管审批」的加签开着，但没有选可以交给谁…」，**没有发出任何保存或启用请求** |
| 「管理已有版本」里启用 V3（开着没圈人） | — | 同样提示，没有发出启用请求 |
| 「管理已有版本」里启用 V1（没开转交加签） | — | 正常启用（接口 200，提示「已启用」），没有误拦；测完已用接口把 V2 恢复为启用中 |
| 手机待办详情 | 底部没有转交、加签 | 有；点了弹出说明 |
| 手机首页角标（列表看完后接口批掉一条再回首页） | 弹「审批数量有更新」，角标停在 3 | 不弹框，角标直接是 2，与待办数一致 |
| 平台退款列表 | 「现金退款 · BANK_TRANSFER」 | 「现金退款 · 对公转账」，页面上没有英文渠道代码 |
| 平台市场退款审批 | 原因「售后 AS…：UNUSED_REFUND」，发起 0 | 「售后 AS…：未安装退款」，「系统自动发起」 |
| 平台对公转账表头 | 附言单号 / 充值单号 | 付款单号（附言）/ 充值单号 |
| 企业对公转账付款信息 | 「转账附言」、提示写「充值单号」 | 「转账附言（付款单号）」、提示写「付款单号」 |

R1 在靶场上**真接口重现**：自建企业 120 新建表单栏目，按界面方式发布（不带版本号）→ 发布记录 `definition_id` 为空；同一栏目最新表单版本查得到；靶场现在的 page-service 检查页面报「还没有发布，或者你没有它的设计权限」。**新的 page-service 没有在靶场上跑**（要换靶场版本或复制它的配置，都不允许），新逻辑由下面 6 个测试覆盖；测试里的接口返回格式按靶场真实返回写（包括没发布时 `id` 为空、没权限 403）。

**后端全量**（旧代码和新代码各跑一遍；两边都带着工作区里别人的改动，只差本次修改）

| 服务 | 新代码 | 与旧代码比 |
|---|---|---|
| page-service | 60 个，0 失败，1 跳过 | 旧 54 个；多出的 6 个是新测试，全过 |
| market | 309 个，0 失败，22 跳过 | 相同 |
| billing | 227 个通过（含 RT1StaffReviewTest 9 个） | 相同 |
| 网关 Jdy2ConfigChangeGatewayTest | 20 个通过 | 相同 |
| jdy-ops-client | 5 个通过 | 相同 |

- 前端单测：在自己目录临时装 vitest，`candidate-buttons`、`list-summary` 6 个用例全过。
- 构建：电脑端、手机端通过。类型检查 130 个错误，与 R18 逐条相同（中途多出的 1 个是售后弹窗的类型写法，已改掉再跑）。
- 补丁：在 R18 树上第一遍打上（补上版本启用检查后共 14 处），第二遍 0 处。补上之后电脑端重新构建通过，类型检查 130 个错误，与 R18 逐条相同。
- 二维码（在自己的隔离目录里，用和 XL 相同的 Maven 缓存）：上游源码分别打「改前」和「改后」的 apply.sh，两边都是第一遍打上、第二遍全部「已是最新 / 已打过」，`--check` 都是「已完整安装」；两边都编译通过。全量测试：改前 309 个 0 失败；改后 311 个（多出的 2 个是新测试，都过），有 1 个失败 `QrConfigCreateIdempotencyTest.sameKeyDifferentContentConcurrentUniqueConstraintReturnsConflict`。这是上游的并发测试，时过时不过：单独把它和扫码相关的测试各跑 5 遍，改前 3 遍失败、改后 2 遍失败，每次都是这一个；扫码落地页和扫码跳转的测试（含上游「地址为空停在错误页」那条）每次都通过。

**没跑**：二维码在靶场上的实际扫码页（靶场跑的是旧 jar，没有换）；完整的 vitest 全量（这次没跑）；售后弹窗只列适用类型的浏览器验证（企业 120 没有市场订单，市场接口的新字段靶场后端也没有）；「没登记为平台员工」的新提示在浏览器里的样子（只跑了服务端测试）；二维码；小程序。

## 十三、误伤风险和提醒

- 自定义页面现在会读「最新保存」的表单版本：如果有人保存了表单但还没重新发布，页面看到的是新字段。这和单据生成、官网、填单页一致。
- 待办标题会多出单据里的一个值（流水号或第一个单行文本），值来自已按节点剪过的数据；如果某张表单第一个单行文本放的是不想在列表里露出的内容，审批人在详情里本来也能看到。
- 售后弹窗依赖市场订单接口的新字段，电脑端和 market-service 要同批发；只发前端时不过滤，和原来一样。
- 靶场里留下了自建企业 120：审批流 V2（开着转交加签没圈人，故意的）和设计中的 V3、4 张审批单（2 张已批）、新栏目「OB界面建的领料单」「OB走查页面」、改过一版的采购申请单A表单、一笔待转账充值 123 元。

## 十四、RT3 第三轮新发现的 4 个小问题（2026-12-17，跟第二包一起发）

### 逐条结果

| 问题 | 结果 | 怎么改的 |
|---|---|---|
| 1 手机端看板没有统计范围说明 | 已修 | 手机看板顶上（标题和「最近更新」下面）加了一行说明，文字和电脑端查看页那行一字不差：老看板「这个看板没有设置过统计范围：……」，按全部数据「图表和指标按全部数据统计：……」，按查看人「按你的数据权限统计」。文字口径照 XJ 交接单第十一节（第四轮）现在的电脑端写法核对过。网关按规则不给数时（不能筛选、只给总合计、记录太少、没有来源表单权限），图表卡片上显示服务端返回的原因，不再出「点击重试」；网关忙、超时、核对不了权限仍可点重试。网关带回的「有些分组没显示」这类附加说明也显示在图表下面。原因文字全部取服务端返回，不写死 |
| 2 设计器候选人下面的旧提示 | 已修 | 转交、加签候选人下面改成：「开着转交（加签）就必须选人，不选人不能保存、不能启用。以前已经启用、没选人的流程，审批人那里照样有转交（加签）按钮，点了会说明要先请管理员在这里选人。」 |
| 3 发布前检查显示英文 `required` | 已修 | 服务端问题本来就带中文说明（放在标题里），英文代码不再显示 |
| 4 「改证件」弹窗标题 | 已修 | 已登记过证件的人，标题改为「更换证件：某某」，并多一段黄色说明：现在登记的是哪张证件（只显示末四位）；换证件也要另一位登记过证件的超管复核；复核通过前仍按旧证件算，照常参加两人审核；通过后旧证件作废，只认新证件（约 1 分钟后各服务生效）；复核被拒绝就还是旧证件；和现在登记的相同的不用提交。没登记过的人仍是「登记证件：某某」。规则按 ops-service 现在的代码写（提交时只建复核单不改员工档，复核通过才覆盖摘要；相同证件会被拒绝「和已登记的证件相同」） |

### 要发布的文件

- 手机端（要重新构建手机端）：
  - `mobile-h5/pages/single/dashboard/DashboardPageDisplay.vue`、`DashboardWidget.vue`、`dashboard-display.js`（只多带一个统计范围字段，用来显示说明）
  - 新文件 `mobile-h5/utils/dashboard/data-scope.js`
- 电脑端（要重新构建电脑端）：
  - `overlay/patches.d/99z-walk-rt3b.mjs`（新增 2 处，标记 `jdy2-rt3c`，改上游 `approval-flow-designer/components/settings-panel.vue`）
  - `overlay/vueweb/src/views/website/publish/index.vue`
  - `overlay/vueweb/src/views/platform-manage/sys-staff/components/staff-panel.vue`

**请 R18 注意两处挑选**：
1. `website/publish/index.vue` 在 R18 的旧改动清单里是「挑选」（fd8-pick），第二包里这一行用的还是显示英文代码的旧写法，所以 RT3 才看到 `required`。工作区这一行现在加了 OB 的注释，挑选时请把这一行带上。
2. `staff-panel.vue` 工作区里还有别人的一处改动（添加员工时「必须是平台企业的在职成员……重置密码」两行提示），不是 OB 改的，第二包里没有。要不要一起发请 R18 和那位负责人定；OB 的改动只有证件弹窗标题、黄色说明和一个 `idChanging`。

手机端的说明文字和电脑端 `jdy2-data-scope.ts` 的 `dataScopeNote` 是两份：XJ 以后改电脑端文字，请同时改 `mobile-h5/utils/dashboard/data-scope.js`（文件头写了）。

### 检查结果

隔离目录 `/srv/jdy-work/OB`，靶场 RG 自建企业 127（`range.sh newco`，原来的 120 已随靶场数据还原没了）。没有建 `wrap_OB_*` 库。

**跑过并通过**
- 补丁：R18 树上第一遍新打 2 处，第二遍 0 处（共 522 处已打过）。
- 构建：电脑端、手机端都通过。类型检查 130 个错误，与 R18 逐条相同。
- 浏览器，手机 375 宽（企业 127：员工 12705 只能看本人数据，超管 12701；新、旧两版手机端都跑了）：
  - 「按全部数据」看板：旧版顶上没有说明；新版员工、超管都显示「图表和指标按全部数据统计：……」。员工在筛选组件里选一个名字后，旧版卡片只有一句原因加「点击重试」；新版卡片标题下显示服务端原因「符合条件的记录太少，为避免看出个别人的数据，这里不显示。请放宽筛选条件」，没有「点击重试」。页面没有横向滚动。
  - 老看板（没设置过统计范围）：旧版没有说明；新版员工看到「这个看板没有设置过统计范围：……」，合计 30（只算自己的），超管 1530。说明：产品现在保存看板一定写入统计范围，界面和接口都做不出老看板；RT3 是改靶场库，我没有改库，而是只在自己的浏览器里把这张看板已发布定义里的统计范围去掉再显示。超管走的是草稿定义（能搭建的人看草稿），所以超管看到的是「按你的数据权限统计」。
- 浏览器，电脑 1280 宽：
  - 设计器：新建一个开着转交加签、没选人的设计中版本，点审批节点，旧版两处是「不选人时该节点的……按钮不会出现」，新版是新规则文字；全程没有保存请求。
  - 官网发布前检查（企业 127 新开官网，靶场网关不下发官网菜单，和 RT3 一样只在自己浏览器里补了菜单）：旧版「ICP 备案号必填」一行多出灰色 `required`；新版没有，只有中文说明、「必须处理」和「去处理」。
  - 员工管理（平台超管，只打开弹窗、点取消，没有提交，全程没有写请求）：已登记的人点「改证件」标题是「更换证件：平台超管二号」，有黄色说明且显示「身份证 ****0026」；未登记的人点「登记证件」标题仍是「登记证件：平台已停用员工」，没有黄色说明。旧版构建的员工管理页上没有证件按钮，所以没做新旧对比。

**没跑**：网关「有些分组没显示」附加说明在手机上的样子（靶场网关是第三轮代码，这个看板不分组时不返回这句话，代码路径只在构建里）；XJ 第四轮的「不能筛选」「只给总合计」在手机上的样子（靶场网关还是第二包，没有这两个代码；手机端按服务端原因显示，不依赖具体文字）；手机端没有单元测试；小程序。

### 误伤风险和提醒

- 手机看板多一行说明，卡片里被规则挡下的不再出「点击重试」。如果网关以后对别的原因也回 403 或 422，手机上同样显示原因、不给重试。
- 靶场企业 127 里留下：表单「客户台账A」改成全员只看本人数据、7 条记录；看板「看板A」（老看板）、新栏目「OB全部数据看板」；审批流 V2（开着转交加签没选人，故意的）；新开的官网 site127（未发布）。
