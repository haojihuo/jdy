# R1 安全复核：合作伙伴体系（只读）

复核日期：2026-12-07。范围：网关委托 / 伙伴桥接、users / company / forms 的 overlay、partner-service、installer-service 与 kit、billing 增量、部署脚本。

方法：
- 按「路由 → 中间件 → 控制器 → 查询」逐条读代码。
- 对线上做了只读检查：服务器上还没部署 partner-service / installer-service，网关 `.env` 里 `INTERNAL_TOKEN_ENFORCE=false`。下面的问题目前都**不在线上暴露**，属于上线前必须处理的事项。
- 没有改任何代码文件，也没有在服务器上写入。

严重度定义：
- **P0**：可以直接利用。
- **P1**：需要一定条件才能利用。
- **P2**：加固项。

**结论：没有找到 P0。有 5 条 P1，若干 P2。**

---

## P1

### P1-1　数据维护委托能读到客户企业的任意 OSS 文件，「见过才放」名单可以自己往里加

**位置**
- `overlay/newcube/backend/app/Support/Jdy2/Jdy2DelegationFiles.php:66-95`（`harvest`）
- `overlay/newcube/backend/app/Http/Middleware/Jdy2DelegationGuard.php:299-305`

**问题**

网关从「范围内表单实例」的响应里收集文件 id，规则有两条：
- 任意字符串里出现 `/oss/files/{id}`；
- 对象同时带 `id` 和 `name`、`url` 等字段。

可是这份响应里的内容，正是委托人自己写进去的。

**复现**

前提：委托人对任意一个范围内栏目有 `create` 或 `update` 权限。
1. 新建或修改一条实例，在任一文本字段里写入 `/oss/files/123 /oss/files/124 …`（或在附件字段里写 `{id:123,name:"x"}`）。
2. 调 `GET forms/instances/detail` 读回这条实例。网关把 123、124… 记进本委托的文件名单。
3. 调 `GET /api/v1/oss/files/123/raw`，放行。

`Jdy2OssGuard` 只核对「文件属于本企业」，所以客户企业的全部文件都可以按 id 逐个遍历读取，包括范围外系统的合同、证照等附件。

另外，`harvest` 在打码之前就执行了。被设为敏感字段的附件，其文件 id 照样会进名单。

单测 `Jdy2DelegationGuardTest.php:564` 本身就验证了「字符串里出现 `/oss/files/9` 就算见过」。

**修复建议**
- 只从**附件 / 图片类型字段**的值里收集文件 id，按表单定义的字段类型判断，不扫自由文本。
- 收集对象只限 forms 的读响应，即 `detail`、`query`、`list`；写操作的响应不收。
- 文件 id 还应与 oss-service 核对 `biz_domain` / 关联的 `definition_id`，或者在上传时登记 `instance_id`。
- 敏感字段里的附件不进名单。

### P1-2　企业里任何普通成员都能撤回或和解本企业对服务商的投诉，也能追加评价

**位置**
- `partner-service/app/Modules/Score/Http/Controllers/CompanyController.php:135-148`（`complaintAct`）
- `Services/Complaints.php:210`（`mediationAccept`）、`:220`（`supplement`）、`:234`（`withdraw`）
- `CompanyController.php:103` → `Reviews::append`

**问题**

这几处只核对了 `client_company_id`，没有核对角色。`create` / `update` 都要求 `super_admin`、`admin` 或合作对接人，这几个动作却没有。

**复现**

客户企业里一个 `member` 角色的成员（可能与服务商串通）调用：
- `POST /api/v1/partner/score/complaints/CPxxxx/withdraw`，投诉被关为 `WITHDRAWN`；
- 或者在调解中调用 `mediation-accept`，投诉被关为 `SETTLED`。

两种结果都不计成立，罚分和违约金都不会触发。

**修复建议**

这三个动作和 `appendReview` 都套用 `Reviews::canAct(role, uid, link)`，与 `create` 同一口径。

### P1-3　匿名评价能被服务商反查出是哪家企业写的

**位置**：`partner-service/app/Modules/Score/Services/Reviews.php:286-294`

**问题**

匿名评价对非管理员视角会抹掉 `client_company_id` 和企业名，但 `trigger_type` / `trigger_ref` 照样返回。这两个字段的值是合作 id 或委托 id，周期评价是 `coopId:k`。

**复现**
1. 服务商员工调 `GET /api/v1/partner/score/me/reviews`，拿到 `trigger_ref=123`。
2. 再调 `GET /api/v1/partner/coop/partner/cooperations/123`，返回里的 `company_name` 就是评价方。

公开的 `partners/{sid}/reviews` 也返回同样的字段。

**修复建议**

匿名且非管理员视角时，把 `trigger_type`、`trigger_ref`、`membership_id` 都置为 null。

### P1-4　一把 billing 内部口令被 12 个服务共用，所有伙伴资金操作都只靠它；「双人审核」的两个人由调用方自己填

**位置**
- `billing-service/routes/api.php:32-56`
- `app/Http/Middleware/RequireInternalToken.php:18-25`
- `PartnerInternalController.php:58-61`（`operator()` 取自请求体）
- `Billing/Partner/PenaltyService.php:43`，`TypedWalletService.php:215`：唯一的校验是 `operator_id != approver_id`
- `Billing/Partner/SandboxService.php:23-50`

**问题**

`JDY2_BILLING_INTERNAL_TOKEN` 会写进以下服务的 `.env`，这些 `.env` 都是 `root:nginx 640`，所有 PHP 池都以 nginx 用户运行：
- 公网网关；
- ai、page、docgen、survey、weboffice；
- users、company、forms、oss、datafactory；
- partner、installer。

写入位置：`23-billing-service.sh:421-433`、`apply-overlay.sh:545-551`、`24:211`、`25:226`。

`X-Service-Name` 是调用方自报的，没有校验。

**复现**

条件：任意一个上述服务出现能自定义请求头的 SSRF，或 `.env` 泄露，或以 nginx 身份执行代码。之后可以：
- 调 `POST /api/v1/internal/billing/penalties`，带 `{operator_id:1, approver_id:2}`，再调 `/execute`，从任意企业扣款。
- 调 `/gifts`、`/coupons`、`PUT /grants`，给任意企业发白送权益。
- 调 `PUT /sandbox-companies`，带 `{sandbox_company_id:<真实客户>, payer_company_id:<受害者>}`。这会把真实客户的订阅强制改成 `SANDBOX` 版本，并把它之后的用量记到受害企业头上（`AttributionService.php:62-68`）。`put()` 不核对这家企业是不是 company-service 登记的沙箱。

**修复建议**
- 伙伴 H1–H10 路由改用只有 partner-service 持有的独立口令；或者给口令绑定服务名，再加一份「哪个服务能调哪些路由」的白名单。
- 罚金、权益类接口的 `approver` 必须来自 partner-service 侧已经落库的审核记录，由 billing 回查确认，而不是请求体里的两个数字。
- `putSandbox` 要拒绝两类企业：没有在 company-service 的 `jdy2_sandbox_companies` 里登记的，以及已经有非 `SANDBOX` 订阅的。

### P1-5　partner-service 收到 billing 回调就直接履约，不向 billing 核单

**位置**
- `partner-service/app/Modules/Core/Services/PartnerOrders.php:97-130`
- 路由 `routes/modules/core.php:118`

**问题**

回调体里写 `status=PAID`，就会把 `pt_billing_orders` 标为已付，并执行履约：会员续期、改套餐、充值。

`JDY2_PARTNER_INTERNAL_TOKEN` 有以下几方持有：
- 公网网关（`apply-overlay.sh:595`，`24-partner-service.sh:204`）；
- users-service；
- billing-service（`24:413`）；
- installer-service（`24:425`、`25:219`）。installer 并不使用这把口令。

这把口令还能打开 forms-service 的 `internal/jdy2/instances/restore|revert|soft-delete`。这三个接口的 `company_id` 来自请求体，所以可以改写任意企业的表单实例。

**复现**

拿到这把口令后调 `POST /api/v1/internal/partner/billing-callback`，带 `{"order_no":"<自己的 PENDING 单>","status":"PAID"}`，不付款就能开通或续期。

**修复建议**
- 回调处理改为先调 `BillingClient::getOrder` 回查，按 billing 返回的状态和金额决定是否履约（5 分钟兜底查单已有这段逻辑，复用即可）；或者让 billing 用一把只有它持有的密钥给回调签名。
- 从 installer 的 `.env` 去掉 `PARTNER_INTERNAL_TOKEN` 和 `BILLING_INTERNAL_TOKEN`。
- forms 的回滚接口改用 partner→forms 专用口令，不要与网关共用。

---

## P2（加固）

1. **沙箱委托里「只读引用」系统实际可写。**
   - 位置：`partner-service/app/Modules/Delegation/Services/DelegateContext.php:105-108`。
   - `build.systems` 只放 `new` / `modify`，`reference_only` 永远不会下发，所以网关的 `Jdy2DelegationRoutes::isReferenceOnly()`（`:211`）恒为 false，`Jdy2DelegationGuard.php:217` 这一闸形同虚设。
   - 影响限于沙箱，但如果发布时会把沙箱里所有系统的差异都合并回生产，就会升级为 P1。需要 G / J 确认发布只带 `system_ids`。
   - 修复：下发 `reference_only` 条目，并在 installer 发布时排除它们。

2. **生产委托有两个接口只核了系统、没核栏目。**
   - `GET approval-runtime/instances/by-forms`（`Jdy2DelegationRoutes.php:118`）完全不核 `system_id`。
   - `GET forms/designer/definitions`（`:113`）只核系统，会返回同一系统下范围外栏目的表单结构。
   - 修复：`by-forms` 按 `system_id` 在范围内判定；`definitions` 按栏目裁剪响应。

3. **委托身份只靠 users-service 在 `/auth/me` 返回体里加 `delegate` 块来标识**（`Jdy2DelegationHooks.php:58-95`）。
   - 这个钩子一旦没生效（patch 没打上、类型判断早退），委托 token 在网关眼里就是客户企业的普通员工：委托白名单、栏目裁剪、company 侧的 ScopeGuard 全部失效（fail-open）。
   - 修复：
     - 网关在 `/auth/me` 返回体里看到 `token_name` 以 `delegate:` 开头、或 `abilities` 含 `jdy2:delegate`，却没有 `delegate` 块时，一律拒绝；
     - 或者由 users-service 在 me 里固定返回 `is_delegate` 字段。
     - 再补一条端到端测试。

4. **平台管理员默认可以按 id 读任意企业的 OSS 文件。**
   - 位置：`partner-service/config/partner.php:58`（`PARTNER_FILES_ADMIN_ANY` 默认 true）。
   - 修复：默认改为 false，只放行 `pt_files` 里登记过的文件，或要求附带业务单号。

5. **合作前对话的打码可以绕过。**
   - 位置：`partner-service/app/Modules/Coop/Services/ChatService.php:196,274`。
   - 文件消息的 `file_name` 不打码，可以把联系方式写在文件名里；外联的 `direction` 字段（`OutreachService.php:154`）不过 `Sensitive::assertClean`。

6. **Coop 路由没有限流。**
   - 位置：`partner-service/routes/modules/coop.php:21,89,132`。只挂了 `gateway.token` / `internal.token`，没有 `throttle:partner-api`。

7. **installer 的 Mongo 写入没有隔离。**
   - Mongo 没开认证（`installer-service/.env.example:26`），installer 能写任意租户的 Mongo（表单定义就存在这里）。MySQL 侧的「只写沙箱」不能覆盖到 Mongo。
   - `jdy2_installer_rw` 能读所有租户库，它的密码存放在 nginx 组可读的文件里。

8. **沙箱库授权不回收。**
   - 位置：`installer-service/app/Tenant/SandboxGrant.php`。`revoke()` 没有任何地方调用。
   - 沙箱销毁后，`mysql.db` 里的授权还在；同名库以后再建（例如从备份恢复）时，installer 可以直接写入。

9. **sudoers 规则授给了公用的 `nginx` 用户**（`25-installer-service.sh:177-181`）。
   - 任何一个 PHP 池被拿下都能调用 `jdy2-sandbox-grant`。助手本身的参数校验没有问题，见下文，影响仅限「已登记、未销毁的沙箱」。
   - 修复：installer 改用独立的系统用户运行。

10. **设计锁有已知的放行窗口。**
    - partner-service 不可用且网关缓存被清空时，普通企业的设计写操作放行（F.md 第 14 条已知）。
    - `POST forms/designer/definitions` 的系统号取自请求体，与定义的实际归属不一致时可以绕过锁（`Jdy2DelegationDesignLock.php:114`）。
    - 这只影响企业内员工改结构的完整性，不构成越权。
    - 修复：按 `definition_id` 反查系统。

---

## 已核对、没有发现问题的部分

**网关**
- 入站的 `X-Delegate-*` 头会被剥掉。出站的委托头只发给内部服务（`isInternal`），伙伴桥接会重新拼装全部身份头。
- `partner/internal/*` 和 `partner/admin` 的各种路径变体都无法绕过。
- 委托 token 的企业与委托单的目标企业必须一致，`delegate-context` 拿不到时回 503（fail-closed）。
- 路由白名单默认拒绝。导出、账号、成员、`billing`、`partner` 这些前缀都在黑名单里。
- 用 `_method` 改写请求方法会被 `Jdy2RequestHygiene` 拦下，返回 400；线上没有关闭这个开关。
- 表单实例接口按定义的真实栏目判定。forms-service 按 `system_id`、`column_id`、`mongo_instance_id` 三者一起取实例，没法借 A 表单的 id 去改 B 表单。

**users-service**
- 内部接口的口令校验不受开关影响：口令为空就拒绝，比较用 `hash_equals`。
- 进入码只存 sha256，绑定 `user_id`，60 秒有效，用条件更新实现一次性。
- 委托 token 不能用来再换委托 token，也不能调账号类接口。
- 授权变化时会删除 token 并通知网关清缓存。
- 普通登录要求 `user_companies` 里有这条成员关系。影子成员只写 company-service 的 `iam_user`，不写 `user_companies`，所以伙伴员工无法用密码或微信登录进客户企业或沙箱。沙箱企业的 `ensure` 请求返回 409。

**company-service**
- `ScopeGuard` 要求「企业 + 用户 + 委托单」能对上一条有效的影子成员登记，光有请求头不能提权。
- 生产里的影子成员是 `employee` 级别。只有在沙箱里，并且目标企业确实是沙箱时，才给 `super_admin`。
- 沙箱销毁会做双重确认：登记行存在，且库名等于「前缀 + 这个 id」。

**partner-service**
- 所有企业端接口都按 `company_id` 或 `subject_id` 过滤。
- 双人审核的审核人一律取网关传来的 `user_id`。
- 文件代理按 OSS 的真实归属判定。
- 没有发现 SQL 拼接，只读库的查询都用参数绑定。
- 服务只监听 `127.0.0.1:9229`。

**installer 与 kit**
- 口令为空就拒绝。
- `jdy2-sandbox-grant` 的 id 参数用正则限定为 `^[1-9][0-9]{0,9}$`，库名由脚本内部拼接并转义，授权前会确认目标是「已登记、未销毁的沙箱，且库存在」，并设置了 `env_reset`。
- 写生产只通过服务接口（`HttpProductionWriter`），MySQL 账号对生产租户库只读，部署时有校验。

**部署脚本**
- 密钥以 `umask 077` 写进头文件，或通过 stdin 传给 mysql，不会出现在命令行里。
- `jdy2.conf` 权限是 600。
- cron 以 nginx 用户运行。
- 助手脚本和 sudoers 文件归 root 所有，并经过 `visudo` 校验。
