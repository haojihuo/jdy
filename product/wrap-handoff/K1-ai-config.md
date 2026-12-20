# K1 · 平台 AI 配置助手后台交接（2026-12-16）

状态：代码和测试代码写完，**一个测试都没跑，PHP 语法也没检查过**。开发服务器拒绝登录，Mac 上没有 PHP。只做过括号配对检查和人工通读。契约见 `product/34` 第 7 节。

## 改动文件
**ai-service**
- 新增：`app/Domain/Guide/Config/`（10 个文件）、`app/Domain/Guide/Http/GuideConfigController.php`、`app/Domain/Guide/Models/{GuideCard,GuideCardEvent,GuideAttachment}.php`、`tests/Feature/GuideConfigTest.php`
- 修改：`app/Domain/Guide/{GuideAgent,GuidePrompt,GuideService}.php`、`Http/GuideChatController.php`、`routes/guide.php`、`config/guide.php`、`app/Domain/Attachments/AttachmentService.php`（4 个检查函数改成公开）、`app/Domain/Requirements/TableExtractor.php`（只新增读全部行的入口和「没读全」标记，AI 工作台的结果不变）、`app/Console/Commands/AttachmentsPruneCommand.php`（顺带清配置助手附件）

**其他服务**：下面的前置条件都是可选参数，原页面不传，行为不变。
- billing `CatalogAdminController.php`：`expect`、`expect_absent`，对不上返回 409 `STALE_VALUE`；测试 `CatalogExpectTest.php`
- market `AdminCatalogController.php`：`expect_list_price_cents`；测试加在 `CatalogTest.php`
- 审核人数：billing 佣金规则接口、market 双审列表接口各多返回 `required_approvals`（只加字段），确认卡据此返回；功能开关的接口本来就有。billing、market 没先发时，佣金和强制下架的卡返回 null
- partner `TierAdminController.php`：`expect_version`；测试加在 `TierEngineTest.php`
- ops `Rbac/Catalog.php`：2 个权限点；`StaffApiTest.php`、`InternalApiTest.php` 的权限点总数改为 184（C1 加了 2 个，K1 加了 2 个）；`product/admin-handoff/Y1-权限点.md` 同步

**网关**（`overlay/newcube/backend`）
- `AiBridgeController.php`：提问多传 `mode`、`attachment_ids`；二次验证结果只在网关自己验过时转发；同意、审核、上传用长超时
- `config/jdy2_ops_perm.php`：4 行路由 + 1 个必须二次验证的点
- `Jdy2GatewayResponseFilter.php`：菜单名改为「AI 配置助手」，路由和权限键不变
- 测试：`Jdy2AiMenuGatewayTest.php`、`Jdy2AiBridgeTimeoutTest.php`

**脚本**：`server/08-ai-service.sh` 写两个配置键。

## 迁移
`ai-service/database/migrations/2026_12_26_100001_create_ai_guide_config_tables.php`：新建 `ai_guide_cards`、`ai_guide_card_events`、`ai_guide_attachments`、`ai_guide_attachment_blobs`，不改旧表。

## 配置键（ai-service）
| 键 | 默认 | 说明 |
|---|---|---|
| `AI_GUIDE_CONFIG_ENABLED` | false | 总开关；在 jdy2.conf 写 `JDY2_AI_GUIDE_CONFIG_ENABLED` |
| `AI_GUIDE_GATEWAY_URL` | 脚本自动写 | 网关地址，用操作人自己的身份回调 |
| `AI_GUIDE_CONFIG_TIMEOUT` | 20 | 回调超时（秒） |
| `AI_GUIDE_CARD_TTL_MINUTES` | 30 | 卡片有效期 |
| `AI_GUIDE_REVIEW_TTL_DAYS` | 7 | 审核单有效期 |
| `AI_GUIDE_ATTACH_WAIT_SECONDS` | 60 | 等附件读完的最长时间 |
| `AI_GUIDE_ATTACH_MAX_ROWS` | 5000 | 每张表最多读出多少行 |
| `AI_GUIDE_ATTACH_MAX_CHARS` | 500000 | 整份附件最多读出多少字 |
| `AI_GUIDE_ATTACH_TURN_CHARS` | 200000 | 一轮最多给 AI 看多少字 |
| `AI_GUIDE_ATTACH_UNSENT_HOURS` | 24 | 没发出的附件留多久 |

## 部署步骤
1. 先发 ops、billing、market、partner；再发 ai-service（含迁移，重跑 08 脚本）；最后发网关和前端。**前置条件没发就打开总开关，改价时不会核对原值。**
2. 重启各服务 fpm。总开关保持关，确认教程问答正常。
3. 给角色分配两个新权限点。内置 AI 角色拥有 `ops:ai:` 全部权限，会自动得到。
4. 按下表打开总开关。

## 开关建议
| 开关 | 现在 | 建议 | 打开前提 | 怎么关回去 |
|---|---|---|---|---|
| `JDY2_AI_GUIDE_CONFIG_ENABLED` | 关（新增） | 补跑检查全过后，先开发服、再正式站 | 网关和 ai-service 都配了二次验证密钥；至少 2 位不同员工开了二次验证；K2 前端已上线 | 改为 false，重跑 08 脚本并重启 ai fpm。问答不受影响；等审核的单子不能再通过，仍可撤回 |

没有改动任何现有开关。

## 附件存在哪
- 查到的现状：AI 工作台的附件存在 ai-service 本机磁盘。多机时不配共享盘，ai 的请求全部由任务机提供（`server/lib.sh` 的 `svc_role`），所以能读到；配了 `JDY2_SHARED_DIR` 才会每台应用机各跑一份。共享盘脚本 39 写明没在任何机器上跑过。
- 这是从脚本看出来的，没有上正式站核对。
- 因为没有现成可用的共享存储，配置助手的附件改成加密存库，不依赖在哪台机器上识别。AI 工作台的附件没有改。

## 需要 K2 配合
- 卡片状态加终态 `withdrawn`（已撤回）：类型、文案、「不能再点」的判断都要加。写这份交接单时，guide-chat 目录和接口类型里还没有。
- `review_rejected` 显示 `review.note` 作为驳回原因。
- `required_approvals` 已按契约 7.4 返回；L3 为 null 时显示「要审核人通过」。
- 附件多了 `rows`，卡片多了 `unread` 和提醒 `PARTIAL_FILE`（契约 7.4）。有没读的行时，附件和卡片上都要显示「还有 N 行没读」；`exact=false` 时写「至少」。

## 需要 M1 / M2 配合
没有。

## 与契约不同
- 改价、额度、功能、佣金是 L3，比契约第 4 节的默认严（沿用 `product/07` 的现有定义）。原页面上一个人就能改，经助手要两个人。
- AI 点数与限流全部按 L3：对所有企业生效，查不到家数。
- 没做：公告（没有后台接口）、删除（用停用代替）。
- 佣金、强制下架、开关走现有审核；其余 L3 走本功能审核单，用平台通用双审的接口形状。开关要两位审核人。

## 遗留风险
- 商品上下架、AI 设置的原接口不支持带原值核对，只在执行前比对一次；这一瞬间别人同时改，可能被覆盖。
- 附件靠 `APP_KEY` 加密。多台机器都跑 ai-service 时，各机必须一样（`cluster-secrets.sh` 会同步）；换了 `APP_KEY`，旧附件读不出来，会提示没读到。
- 特别长的表一轮读不完，会写明还剩几行；重新问一次会接着算，但不保证自动从断点续读。
- 合并单元格只有第一格有值，AI 可能要问用户。
- 图片和 PDF 识别漏掉的内容，程序发现不了；图片输出被截断时会标「可能更多」。
- 执行时 ai-service 回调网关，会同时占两个进程，并发高时要看进程数。
- 没配二次验证密钥时，L2、L3 都不能同意（故意不放行）。

## 等服务器恢复后要补跑的检查
1. 所有改动的 PHP 文件做语法检查。
2. ai-service：`GuideConfigTest`、`GuideTest`、`RouteCoverageTest`、附件测试，再跑全量。
3. billing、market、partner、ops 全量（ops 含权限点文档核对）。partner 原有约 3 个失败，以改动前基线为准。
4. 网关：`Jdy2AiMenuGatewayTest`、`Jdy2AiBridgeTimeoutTest`，再跑全量。原有约 18 个失败，以基线为准。
5. 迁移在 MySQL 上升级、回退各一次。
6. 附件：用两台机器（或两份代码、同一个库）一台上传、另一台识别；10 MB 文件入库；真实 xlsx（多张表、5000 行以上、隐藏表、合并单元格）；清理命令各跑一遍。
7. 真实 MySQL 上并发：两个页面同时同意、两位审核人同时通过、撤回和通过同时发生、同一对象两张卡。测试代码里是先后模拟，不是真并发。
8. 测试环境真实走一遍网关：二次验证、权限收回、没配密钥、超时。
9. 教程问答评测与改动前对比，不能退步（假模型）。
10. 用假模型和 K2 前端联调，重点看撤回、驳回、多步骤、识别中附件。

## 服务器残留
K1 没有：一次都没登录成功，没建目录、没建库、没起进程、没占端口。
