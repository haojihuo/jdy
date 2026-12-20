# XD 附件和在线文档权限交接单（2026-12-16）

管 S06-1、S06-3、S06-4、S06-10、S06-12、S06-13，加上转账回单（接 OB 的 99z-walk-oss）。**只改了工作区，没有部署，没有改 git 状态，没有碰正式站。**

## 一、怎么做的

1. **看附件的权限跟着单据走**。附件地址就存在单据里，单据到用户手里之前，数据权限、栏目权限、审批参与、隐藏字段都已经判过。网关在最外层给「这次响应里还剩下的地址」换成几小时有效的签名地址，并记一笔「这个人看到过这个文件」。按编号取文件时认这一笔。所以不会和单据权限不一致，列表里几十个附件也不用逐个查库。
2. **合同、凭证、回单、证照、签名、合作伙伴和商店材料、AI 附件**：只认对应业务接口给过的编号。在别的单子里填一个合同文件的编号，也打不开那份合同。合同、凭证、回单从不给地址，只能读原文件。
3. **地址**：`?jt=到期时间-签名`，缺省 4 到 5 小时。入库前去掉签名，库里仍是原来的地址，不改老数据。
4. **在线文档**：默认只有创建人和企业超管；创建人可以分享给别人（只能查看 / 可以编辑）；拿得出同一份报告内容指纹的人，说明他本来就看得到那份报告，自动给只读。别人用同一个标识上传，存成他自己的另一份。

## 二、附件入口清单

| 入口 | 写入 / 读取方式 | 处理 |
|---|---|---|
| 电脑端、手机端、小程序填单 | `POST oss/files`、分片上传；地址写进单据的附件、图片、富文本、明细字段 | 上传人能看；保存时去签名并记「已引用」 |
| 单据详情、列表、看板、历史 | 响应里带地址 | 网关签名、记「看到过」 |
| 审批详情、待办、轨迹 | 响应里带地址；签名图给编号 | 隐藏字段先去掉再签；签名图按编号认审批接口 |
| 审批签名提交 | `signature_file_id` | 必须存在、本企业、签名类、图片、本人上传、没删 |
| 打印导出 | 客户端传数据，服务端渲染 | 留着签名给服务端取图；**不替提交内容里的地址签名** |
| 导出 Excel、Word 单据 | 文件里写的是地址文字 | 见第七节第 1 条 |
| 公开表单、问卷 | 问卷服务自己存、自己给地址 | 不经过这里，没有改 |
| 企业官网 | 官网服务直接读表单，写进静态页 | 官网自己签「不过期」的地址，只对那一个文件有效，删了就打不开；合同等四类不签 |
| AI 附件、知识资料 | 编号引用 | 认 AI 接口给过的编号 |
| 消息中心配图 | 自己的 `/crontab/upload/` | 要给微信和站外的人看，不能要求登录；文件名加了 16 位随机串 |
| 合作伙伴、投诉、合同、商店售后 | 编号引用，`partner/files/{id}` | 认对应业务接口；本企业同事不再一律放行 |
| 对公转账回单 | 编号引用，`oss/files/{id}/raw` | 本企业：上传人、超管、账单接口里看到它的人。平台：见第三节 |
| 委托代操作 | 已有自己的名单 | 沿用 |
| 应用安装带的附件、数据工厂 | 服务间直连文件服务 | 不受影响 |
| 图标、头像、公众号封面、商品图 | 永久地址 | 公开素材，不要签名 |
| 老附件 | 没有上传人，或库里没有记录 | 非敏感的照旧放行，只记日志；不能删 |

**S06 只读了代码的两处，已实测**：网关、企业、表单、用户、审批、打印、在线文档 7 个服务自带的签名下载路由，没签名、伪造、过期、换文件都是 404，只有有效签名能下载；oss 的已换成新的出口。其余自研服务用的是同一段框架代码，**没有逐个跑**。消息中心图片不登录就能看（业务需要），网页和脚本强制下载、不执行，目录不能列出。

## 三、平台财务看客户回单

| 谁 | 结果 |
|---|---|
| 平台企业管理员，且有「财务审核：查看」 | 只能读原文件，每次记日志 `jdy2.oss_guard.platform_receipt_read` |
| 平台普通员工、别的企业、客户企业里无关的同事 | 404 |
| 平台财务换临时地址、看详情、删除 | 404 |

**注意**：「财务审核：查看」这一条要 `JDY2_OPS_RBAC_ENFORCE=on` 才真的拦。现在缺省是 shadow（只记日志），这时平台企业的管理员都能看，和转账列表一致。**要严格到「只有财务」，得先把这个开关打开。** 关掉平台读取：`JDY2_OSS_PLATFORM_RECEIPT_READ=false`。

### 以前上传的回单
还在公开目录，知道旧地址就能打开。两步处理：
1. 部署新的 nginx 配置后，旧地址立刻回 403（不看签名开关）。CDN 缓存最长还会留 7 天，**要在 CDN 上清掉 `/storage/*/billing-receipt/*`**。
2. 再跑 `server/xd-receipt-private.php`，把文件搬到不对外的目录并换新的随机文件名。文件编号不变，财务和客户照常能看。**这个脚本只在我自己的假数据上试过，没有在开发或正式环境跑。**

在 oss-service 目录下，用它的运行账号（不要用 root）：

| 命令 | 作用 |
|---|---|
| `php …/xd-receipt-private.php count` | 只读统计：公开目录里还有几张、磁盘上缺几张、已经私有几张 |
| `php …/xd-receipt-private.php apply <清单文件>` | 搬。先备份 oss 库。中途断了再跑一次会接着做 |
| `php …/xd-receipt-private.php rollback <清单文件>` | 按清单原样搬回去 |

只有地址、没有文件编号的老充值单，搬完平台上会打不开。先在计费库查有几张：`SELECT COUNT(*) FROM recharges WHERE receipt_url LIKE '%/billing-receipt/%' AND receipt_file_id IS NULL;` 不为 0 就先补编号再搬。

## 四、开关

| 开关（jdy2.conf） | 现在（正式站） | 缺省 | 什么时候切 | 退回 |
|---|---|---|---|---|
| `JDY2_GW_FILE_ACCESS` 按编号看附件 | 没有 | **enforce** | 上线就拦 | 改 `log`，跑 `apply-overlay.sh backend` |
| `JDY2_OSS_LINK_MODE` 地址没签名或过期 | 没有 | **log**（照给，记日志） | 观察 24 到 48 小时，日志里没有正常业务再切 enforce | 改 `log` |
| `JDY2_GW_FILE_REFS` 提交了没见过的地址 | 没有 | **log** | 和上面一起切 | 改 `log` |
| `JDY2_GW_FILE_LINK_TTL` 地址有效秒数 | 没有 | 14400 | 不用改 | — |
| `WEBOFFICE_ACCESS_MODE`（在线文档自己的 .env） | 没有 | **enforce** | 上线就拦 | 改 `log`，回到同企业都能看能改 |

删除、恢复、回收站、审批签名核对没有开关。合同、凭证、回单、签名的地址不看开关，没有有效签名一律 403。

## 五、上线步骤

1. 备份 oss 库，以及网关、oss、print 的代码和 nginx 配置。
2. 跑只读统计：`cd oss-service 目录 && nice -n 19 php …/server/xd-file-owner-stats.php --disk`。**写好了，没有在正式站执行。** 看 `no_uploader`（没有上传人）、`not_in_db`（库里没记录）、`odd_name`（命名不是本系统的）。`odd_name` 不为 0 时先别切 enforce。
3. **CDN 先改**：`/storage/` 的缓存键要带问号后面的参数，或者不缓存。否则签名不起作用，图片还会错乱。
4. 发 oss-service 代码和迁移（`2026_12_16_200001`：加一列、一个索引，老附件全部标成「已引用」，不会被误删），再发网关和 print-service。`apply-overlay.sh` 会自动跑迁移并自检。
5. 发官网：代码，再跑 `40-site-service.sh` 写钥匙。官网定时任务 5 分钟内会重出有内容变化的页面；**直接把附件地址写在页面配置里的，要手动重新发布一次**。
6. 跑 `04-fpm-nginx.sh`。从这一步起，移进回收站的附件和旧回单才真正打不开。
7. 清 CDN 上 `/storage/` 的缓存；用 `xd-receipt-private.php` 搬旧回单。
8. 观察日志：`jdy2.file_guard.read_denied`（挡了谁）、`jdy2.oss_link.unsigned`（谁还在用没签名的地址）、`jdy2.file_guard.unknown_path`、`jdy2.file_access.unknown_owner`。没有正常业务了，再把两个 log 切成 enforce。
9. 消息中心单独发：重跑 `14-crontab.sh`。

**在线文档单独发**（不在本次发布包里）：先发网关的 `WebOfficeBridgeController.php`，再推 weboffice-service 代码，跑 `09-weboffice-service.sh`（会跑迁移），最后发电脑端页面。顺序反了，超管会暂时看不到别人的文档，不会丢数据。

### 回退
- 先切开关（第四节），大多数情况够用。
- 代码：还原备份。新增的列和表不用删，老代码不认识也不影响。nginx 要和 oss 代码一起回：新 nginx 配老 oss 代码，附件会全部打不开。
- 库里没有存过签名，回退后老地址照常能用。

## 六、要发布的文件

**网关**（`overlay/newcube/backend/`）：新 `config/jdy2_files.php`、`app/Support/Jdy2/{Jdy2FileLink,Jdy2FileAccess}.php`、`app/Http/Middleware/{Jdy2FileLinkFilter,Jdy2FileGuard}.php`、`app/Providers/Jdy2FileAccessServiceProvider.php`；改 `app/Http/Middleware/Jdy2OssGuard.php`（里面也有 OB 的改动，一起发）

**oss-service**（`overlay/newcube/services/oss-service/`）：新 `app/Support/Jdy2FileLink.php`、`app/Http/Controllers/Jdy2StorageController.php`、`database/migrations/2026_12_16_200001_add_jdy2_file_access_columns.php`；改 `app/Http/Controllers/{Jdy2OssOwnerController,Jdy2ChunkUploadController}.php`、`app/Http/Middleware/Jdy2OssServiceGuard.php`、`app/Providers/Jdy2OssGuardServiceProvider.php`、`app/Support/Jdy2OssUploadPolicy.php`、`config/jdy2_oss.php`

**print-service**：改 `app/Providers/Jdy2PrintGuardServiceProvider.php`

**补丁**：新 `overlay/patches.d/99z-xd-file-access.mjs`，要加进 `product/release/R16/规则.py` 的 `PATCH_OK`。回单功能依赖 OB 的 `99z-walk-oss.mjs`，两个一起发。

**官网**（`site-service/`）：新 `app/Support/FileLink.php`；改 `app/Site/Content/ContentReader.php`、`app/Site/Publish/StaticBuilder.php`、`config/site.php`

**部署脚本**（`server/`）：`04-fpm-nginx.sh`、`17-oss-service.sh`、`40-site-service.sh`、`apply-overlay.sh`、`jdy2.conf.example`、`config-registry.json`、`crontab-patches/apply-patches.php`，新 `xd-file-owner-stats.php`、`xd-receipt-private.php`。前面几个里有别人没发布的改动，按段核对。

**在线文档（单独发）**：`weboffice-service/` 的新 `app/WebOffice/DocumentAccess.php`、`app/Models/WebOfficeGrant.php`、`database/migrations/2026_12_16_200001_create_weboffice_grants_table.php`；改 `app/Http/Controllers/DocumentController.php`、`app/Http/Middleware/RequireGatewayContext.php`、`config/weboffice.php`、`routes/api.php`。网关 `app/Http/Controllers/Api/V1/WebOfficeBridgeController.php`。电脑端新 `views/weboffice/share-dialog.vue`，改 `views/weboffice/index.vue`、`service/api/weboffice.ts`。

测试文件不上线。

## 七、可能误伤和没解决的

1. **导出的 Excel、Word 里写的附件地址**没有签名，切 enforce 后点开是 403。记录档下不受影响。切之前先告诉客户，或另做「导出时带登录跳转」。
2. 页面开着超过 4 到 5 小时，图片可能打不开，刷新就好。提示文字写了「请回到原来的页面刷新」。
3. 上线那一刻已经打开的页面，里面的合同、凭证、回单按编号看可能 404，刷新就好。「看到过」的记录存在缓存里，12 小时有效，清缓存后也是刷新页面即可。
4. 看到过附件的人，权限被收回后，手里的地址最多还能用 5 小时。
5. 员工以前能帮同事删附件，现在只有上传人和超管能删，用进单据的谁都不能从文件接口删。
6. 在线文档：同一份报告重新生成后，别人在创建人打开之前先打开，会得到自己的一份，不是共享的那份。
7. `.docm` 仍能上传，只能下载、不在页面里运行。要不要禁，业务定。
8. 打开一个附件从直接发静态文件变成先过一次程序：测试环境从不到 1 毫秒变成约 15 到 28 毫秒。
9. 打印接口只有真正保存模板才建表；已经建出来的空表没有清理。

## 八、测试结果

全部在隔离环境、假数据、假外部服务上跑。

| 内容 | 结果 |
|---|---|
| 旧代码上先跑新测试（重现问题） | 网关 13 条失败 11 条，oss 7 条全部不过 |
| 真库真 HTTP（真 nginx 配置、真 php-fpm），**旧代码** | 76 项里 34 项不符合目标规则 |
| 同一套，新代码，两个签名开关都是 enforce | **79 项全过** |
| 同一套，新代码，缺省档（log） | **79 项全过** |
| 回单搬迁脚本：统计、搬、再跑一次、回退 | 通过（假数据 3 张，其中 1 张故意缺文件，脚本报出并跳过） |
| 平台财务权限开关打开时：有权限 / 没权限 / 停用 / 权限服务不可用 | 200 / 403 / 403 / 503，通过 |
| oss 全量 | 42 通过 |
| workflow 全量 | 203 通过 |
| 官网全量 | 298 通过 |
| 网关全量 | 735 条，18 条失败，旧代码上同样这 18 条失败 |
| forms 全量 | 500 条，2 条失败、46 条跳过，失败的旧代码上也失败 |
| company 全量 | 439 条，14 条失败，旧代码上同样失败 |
| print 全量 | 37 条，2 条失败，旧代码上也失败（旧代码 3 条） |
| 在线文档全量 | 80 条，1 条失败（`test_exempt_company_short_circuits`），旧代码上也失败 |
| 电脑端类型检查 | 在线文档的 3 个文件没有报错；整个工程有 136 处报错，都在别的文件，没有和旧代码逐条比 |
| 性能 | 列表（1200 多个附件）中位 107 到 115 ms，旧代码约 100 ms；打开一个附件 13 到 14 ms，机器忙时到 28 ms，旧代码不到 1 ms |

网关全量之后只加了 1 条测试，没改功能代码；相关的 19 条重跑通过。有一轮 E2E 把新旧两套放在同一条命令里，旧进程没退出，新的一套实际测到的是旧代码，那一轮的新代码数字作废，上表是分开重跑的。

**没有跑**：真实浏览器、真手机和小程序（手机端只是按它的接口和请求头走 HTTP）；委托代操作、合作伙伴文件的真服务（只有网关测试和假服务）；官网整页发布；公开表单（问卷服务自己存文件，只读了代码）；消息中心真实上传；电脑端打包；CDN；两个统计和搬迁脚本在开发、正式环境的真实数据。
