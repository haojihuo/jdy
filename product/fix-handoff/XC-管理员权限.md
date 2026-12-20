# XC · 管理员权限：交接单

> 2026-12-16。**状态：8 条都已改完并测通，代码在工作区 `overlay/`。没有部署，没有动 git，没有连正式站。**
> 测试环境：开发服务器 `/srv/jdy-work/XC`，临时库 `wrap_XC_*`，用完已删。网关、users、company、forms、workflow、print 六个服务真的起来，两家企业、19 个账号，每个请求之后对比数据库。rules（套餐）用假服务；AI、安装、计费、partner 没有起。

## 1. 逐条结果

| # | 修复前（实测） | 修复后 |
|---|---|---|
| 1 改高级别的人的账号 | 只有「内部组织」编辑权的管理员改了代开超管的手机号，再用初始密码登录，**真的拿到超管登录**。同级管理员也能互相冻结、移除；非创建人的超管能降级、移除别的超管 | 手机号、状态、角色、移除、代绑微信都要求对方级别低于自己。企业创建人高于其他超管，否则没人管得了别的超管 |
| 2 改系统成员 | 只管 S1 的管理员把自己加进了 S2 | 除原来的「系统管理」编辑权外，还要对这个系统有搭建范围和维护权。AI、应用安装、复制走的是同一个接口，一处就都管到。自己新建的系统照常能设成员 |
| 3 内部写接口 | 不带口令直连 users，能把员工改成超管、踢掉全企业登录；直连 company 能建企业、绑公众号身份 | 一律 403，不看 `INTERNAL_TOKEN_ENFORCE`。本服务没配口令时也拒绝 |
| 4 降级后改自己建的系统 | 能改名、能删除 | 403。现在还有维护权的人不受影响 |
| 5 旧授权自动恢复 | 降级再升级、移除再加入，权限组和系统成员全部回来 | 不回来。收回了什么写进企业「操作日志」（动作名「收回成员的旧授权」，详情里有权限组和系统的名字） |
| 6 员工看全部系统 | 能看到全企业的系统名和创建人 | 只剩能进入的；别的系统查详情回 404 |
| 7 短信 | 见下 | 见下 |
| 8 部门不对留半条 | 平台账号已经建好才报 404；工号重复、导入失败同样 | 先查部门和工号，再建账号。导入里失败的行，多出来的成员关系会撤掉（平台账号会留下，没有任何企业，不影响以后再邀请） |

第 1 条的入口核对：改手机号、改状态、改级别、移除、重置密码、代绑微信（users 和 company 两条）、新建成员、导入都查过。重置密码和新建、导入原来就拦得住，没改。**系统里没有「重新邀请」和「合并账号」这两个入口。** users-service 还有一组上游的账号增删改（`/users/{id}`），能改任何人的手机号和密码，网关默认回 404，这次直连也要口令了。

第 5 条的取舍：**降级时只收权限组和员工菜单，不收系统成员和发布范围。** 员工本来就靠这两样进系统、填表，一起收掉等于停了他的日常工作。移出企业时四样全收。如果要降级也全收，改 `StaleGrants::register()` 里一个参数。

第 7 条：
- 弱密码：短信找回、短信注册已接上检查，由新配置 `WEAK_PASSWORD_GUARD` 控制，**缺省关，行为不变**。代码里原来没有「现有开关」，修改密码那一处是写死检查、发布时由 `product/release/R16/规则.py` 摘掉。那段文字我没动，规则照样能匹配。以后要启用，两处一起开。
- 老短信入口：`/auth/register`、`/auth/reset-password`，以及 `/auth/sms/send` 的注册、找回两个场景，在 users-service 直接回 410。电脑端和手机端都已不用。手机端「修改密码」页还在用 `/auth/sms/send` 的改密场景，保留。

另外测出并修掉：地址里写编码过的字母（如 `org/%6Dembers/5`）时，company-service 的守卫按原始地址判断，路由却按解码后的匹配，守卫会被绕过。经网关时字母会先还原，二次编码会被网关拒绝，所以外网用不上；组织守卫和两个委托守卫都已改成按解码后的判断。

## 2. 客户会感觉到的变化

1. 管理员不能再冻结、移除其他管理员；超管不能再降级、冻结、移除其他超管，要由企业创建人来做。**创建人已离职的企业，没有人能动其他超管**，需要平台处理。
2. 只勾了「系统管理」、没有搭建范围和维护权的管理员，不能再改系统成员，会看到中文提示。需要的企业请超管给他补上这两项。
3. 降级再升级、移除再加入的人，要重新授权。重新加入前可以到操作日志看他原来有什么。
4. 委托人员结束委托后，客户另外给他开的系统也会收回。
5. 员工端的侧栏、首页不变，它们本来就只取能进入的系统。

## 3. 要发布的文件（都在 `overlay/` 下）

**必须一起上线**：网关、users-service、company-service 三个服务。前端一个文件可以晚上。

**要和 XG 的包一起发**：`users-service` 的 `Jdy2IdentityServiceProvider.php`、`config/jdy2.php`、`Jdy2InternalWriteGuard.php` 里有 XG 的改动，依赖他的 `GatewayAuthCache.php`。单发本包会让登录校验报错（隔离测试里实际出现过）。XG 的 `MemberBindGuard.php` 反过来用到本包的 `MemberRank.php`。

网关 `newcube/backend/app/`
- `Http/Middleware/Jdy2SystemListScope.php`（新）、`Http/Middleware/Jdy2RevokedGrantsAudit.php`（新）、`Providers/Jdy2AdminRightsServiceProvider.php`（新）
- `Http/Middleware/Jdy2DesignScopeGuard.php`（P4 的文件）、`Http/Middleware/Jdy2FormsGuardSupport.php`（共享，加一个方法）

company-service `newcube/services/company-service/`
- `app/Http/Middleware/Jdy2InternalWriteGuard.php`（新）、`app/Support/Jdy2/MemberRank.php`（新）、`app/Support/Jdy2/StaleGrants.php`（新）
- `app/Http/Middleware/Jdy2OrgGuard.php`、`app/Http/Middleware/Jdy2DelegationScopeGuard.php`、`app/Http/Middleware/Jdy2DelegationShadowMemberGuard.php`、`app/Support/Jdy2/MemberCreateGuard.php`、`app/Providers/Jdy2IdentityServiceProvider.php`、`config/jdy2.php`

users-service `newcube/services/users-service/`
- `app/Http/Middleware/Jdy2InternalWriteGuard.php`（新）
- `app/Http/Middleware/Jdy2IdentityGuard.php`、`app/Jdy2SmsAuth/SmsAuthService.php`、`app/Support/Jdy2/DelegateBindGuard.php`、`app/Providers/Jdy2IdentityServiceProvider.php`、`config/jdy2.php`

补丁 `patches.d/99z-xc-admin-rights.mjs`（新）：注册网关 Provider；`WechatMemberBindService` 两处核对级别；其余只改测试。

前端 `vueweb/src/views/platform-manage/log-center/components/log-center-dict.ts`：加一个动作中文名。不发的话操作日志里显示英文动作名。

测试（不上线）：网关 `Jdy2AdminRightsGatewayTest`、`Jdy2DesignScopeGatewayTest`，company `Jdy2AdminRightsCompanyTest`、`Jdy2DelegationShadowMembersTest`，users `Jdy2AdminRightsUsersTest`、`Jdy2SmsAuthTest`。

没有数据库迁移。

## 4. 上线前必须核对

**第 3 条会让口令没配好的服务立刻失败**，所以先查每台机器：网关、users、company、billing、identity-bridge（启用时）的 `.env` 里 `INTERNAL_SERVICE_TOKEN` 都非空，而且是同一个值（比对哈希，不要打印）。billing 缺口令时，以前只是提醒，现在改套餐、延期会 403。

调用方清单（读代码逐个核对，都会带口令）：

| 被调 | 调用方 |
|---|---|
| users 的写接口 | company-service（全局自动带）、网关、identity-bridge |
| company 的写接口 | 网关、users-service（建企业、开通、绑公众号，全局自动带）、billing（改套餐、延期） |

委托、沙箱、客户运维、文档锁这几组内部接口原来就有自己的强制口令，没动。

上线后看 `jdy2.internal_write_guard.denied` 日志，正常应为 0 条。

## 5. 开关建议

| 配置 | 在哪 | 缺省 | 建议 |
|---|---|---|---|
| `INTERNAL_WRITE_GUARD` | users、company | `enforce` | 不用写。出问题时临时改 `log`，查清后改回 |
| `WEAK_PASSWORD_GUARD` | users | 关 | 用户同意后和修改密码一起开 |
| `LEGACY_SMS_FLOWS` | users | 关 | 保持关，只给上游测试用 |

## 6. 回退

- 只退内部写接口：两个服务 `.env` 写 `INTERNAL_WRITE_GUARD=log`，重载配置。
- 整体退：还原第 3 节的文件，删掉新文件，从 `backend/bootstrap/providers.php` 去掉 `Jdy2AdminRightsServiceProvider` 一行，还原 `WechatMemberBindService.php`，清配置和路由缓存，重载。
- 已经收回的授权不会自己回来，要照操作日志重新授。

## 7. 测试

**真 HTTP 链路，84 项**（8 条问题加登录、邀请、代开账号、首次改密、切换企业、离职、建系统、授权、委托、开通企业）

| 代码 | 通过 | 失败 |
|---|---|---|
| 改动前 | 40 | 44（就是上面 8 条，另有几项是期望的状态码不同） |
| 改动前 + 只加本包（users-service 用当前工作区整份） | 84 | 0 |
| 当前工作区（含其他同事未完成的改动） | 83 | 1 |

最后那 1 项不是放行：地址里带编码字母的请求，同事新加的网关路径检查先回了 400，我的脚本等的是 403。

**单元测试全量**（总数 / 失败；改动前本来就有失败）

| 服务 | 改动前 | 只加本包 | 当前工作区 |
|---|---|---|---|
| 网关 | 622 / 18 | 626 / 18 | 724 / 30 |
| company | 415 / 14 | 431 / 14 | 432 / 14，另 1 个错误 |
| users | 254 / 30 | 276 / 31 | 276 / 32 |
| forms | 320 / 2 | 320 / 2 | 497 / 2 |
| workflow | 196 / 0 | 196 / 0 | 203 / 0 |
| print | 35 / 2，另 1 个错误 | 35 / 2，另 1 个错误 | 37 / 2 |

本包没有新增失败。多出来的都逐条看过报错，属于其他同事：
- 网关 12 条：11 条是新的路径检查把 403 / 404 变成 400；1 条是表单导入审计用例回 403，只加本包时不出现，原因没有查。
- company 1 条、users 2 条（只加本包那一列的 1 条也在内）：XG 收紧公众号绑定和自动登录，上游测试没跟着改。

为了让上游测试能跑，补丁在两个服务的 `phpunit.xml` 里关掉了内部写接口校验、打开了老短信入口；本包自己的测试里是开着校验跑的。改了两处别人的断言：P4 测试里「降级的创建者仍能改名」改成不能；委托测试里「结束委托后客户另给的系统仍留着」改成收回。

## 8. 没测、没做

- 没有开浏览器走页面，只测接口。
- 微信代绑用假的微信接口测，没有真扫码。公众号自动登录那条（S02-1）不在本包，没有碰。
- AI、应用安装、计费、identity-bridge 没有真的起来调一遍，只核对了代码里会带口令、会走同一个系统成员接口。应用安装给「已有系统」设成员时，操作人没有该系统的搭建范围和维护权会被拒。
- 上线之前已经降级、但没有移除的人，旧权限组还在表里，不生效；下次改他的角色时会清掉，所以升回管理员也不会恢复。不需要清理脚本。
- 收回记录只有经网关的操作才进操作日志；委托人员的收回不记。
