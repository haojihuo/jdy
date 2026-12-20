# K 包交接单：合作伙伴集成修复（2026-12-07）

范围白名单：partner-service、installer-service、packages/jdy-tenant-kit（未改）、billing-service（未改代码）、overlay、server、部署文档.md。未碰 git，未改 /opt 或 /etc，未写线上库，未运行 server/*.sh。服务器上的检查只在 /tmp/jdy2-partner-K 里做，做完已删。

## 1. 做了什么

### A：退出义务要等监听都跑完再判定
- `partner-service/app/Modules/Core/Events/PartnerEvents.php`
  - 新增 `afterAll()` 和 `settled()`。
  - markDispatched 没有错误时，发 `PartnerEventSettled`（新文件 `Core/Events/PartnerEventSettled.php`）。
- `Core/Services/PartnerLifecycle.php`
  - tryCompleteExit 先检查 `exitRequestSettled()`：本成员最近一条 membership.exit_requested 事件必须已是 DISPATCHED。
  - 如果事件失败满 10 次，挂待办 EXIT_EVENT_FAILED，不放行。
- `CoreServiceProvider` 用 afterAll('membership.exit_requested') 触发判定；`OutboxCommand` 新增 exits 任务，每分钟兜底扫 EXITING。
- 根因：B 的 EndEffects 在事务里调 startExit，事件要等提交后才分发。原来立即执行的 tryCompleteExit 在 D、E、F、G 登记义务之前，就把成员推到了 EXITED。

### A：身份字段与违约账单
- `PartnerDirectory::withOpenRefs`：/me、memberships 列表和详情都带 `pending_order_no`、`current_flow_instance_no`。
- 新增 `Core/Services/PenaltyBillsView`：
  - 以 E 的 ps_penalty_bills 为主，bill_no 以 PB 开头；按 order_no 合并 billing 应收里的 PENALTY 条目。
  - `WalletController::penalties` 和平台伙伴详情（`penalties` 字段）共用这个视图。
- 前端（overlay/vueweb）
  - `partner-core.ts` 新增 normalizePenalty，`Penalty.bill_no` 进入类型定义。
  - wallets/index.vue 的申诉入口按 bill_no 跳转；EXECUTED 状态但仍有欠款的账单也显示；partner-dict 补 CANCEL_PENDING。

### C：附件登记
- `partner-flow.ts` 的 registerPartnerFile 带 `ref_type=flow_instance` 和 `ref_id=实例号`。
- form-fields、node-form、node-upload 都会传入实例号。

### A：.env.example
- 新增 SANDBOX_COMPANY_TIMEOUT、SANDBOX_INSTALLER_TIMEOUT、SANDBOX_SNAPSHOT_TIMEOUT。
- 新增 PARTNER_SIGNAL_SALT、PARTNER_FILES_ADMIN_ANY=false、PARTNER_RO_USERS_DB。
- 新增 JDY2_USERS_URL、JDY2_COMPANY_URL、JDY2_FORMS_URL，以及 DELEGATION_*、INSTALLER_*。

### E 与 F 对齐
`Score/Listeners/EventIngest.php` 按 F 实际发出的事件计分：
- delegation.confirmed：读 `response_seconds`，换算成分钟。
- delegation.published：每个 form_id 记一条 BUILD_PUBLISHED，同一委托重放不重复记。
- delegation.overdue：没有 overdue_days 时按 deadline_at 折算天数。

### 关联信号
- 网关 `Jdy2ActivityPing`：发送 `sha256(盐|IP|ip)` 和 `sha256(盐|DEVICE|ua)`；盐为空时不发。
- `PartnerClient::activity` 透传这两个哈希；网关配置项 `jdy2_bridge.partner_signal_salt`。
- A 的 `InternalController::activity`：只收 64 位十六进制，在进程内转给 `Relations::signal`，种类为 IP 和 DEVICE。
- 新增 `Score/Services/RelationSignals`：ScoreRun 每天在 detect 之前经 central_ro 读认证资料，计算三类信号：
  - CREDIT_CODE：统一社会信用代码。
  - LEGAL_PERSON：法人姓名加手机号。
  - PHONE：法人手机号和企业联系方式里的手机号。

### 沙箱收回授权
- installer 新增 `SandboxGrantController` 和路由 `POST /api/v1/internal/installer/sandbox-grants/{companyId}/revoke`，调用授权助手的 revoke。
- partner 侧 `Upstreams::revokeSandboxGrant`；`SandboxService::destroy` 的清理步骤里加了这一项。

### 部署脚本
- 24-partner-service.sh
  - 生成盐 JDY2_PARTNER_SIGNAL_SALT。
  - SYSTEM_OPERATOR_ID 默认 1，FILES_ADMIN_ANY 默认 false，两项都有校验。
  - 检查 SANDBOX 超时值必须是整数。
  - 用只读账号对中心库做 SELECT 校验。
  - 写入 USERS、COMPANY、FORMS 的地址。
  - billing 段先 migrate，再 config:cache。
  - 两个开关默认仍为 false。
- 25-installer-service.sh：写入 MONGODB_URI、TENANT_FORMS_PER_APP=false、TENANT_PRINT_PER_APP=true。
- apply-overlay.sh
  - 给网关写盐；给 users 写 PARTNER_SERVICE_URL 和口令；给 forms 写口令。
  - 新增 partner_migrate，跑 users 500001、company 500001、company 600001 三个迁移。
  - 自检 55、56 补丁标记；前端自检 77、78 标记和 delegationReviewRoutePatches。
- 07-cron.sh：每分钟跑 `jdy2:delegation-audit-flush`，带 flock 锁。
- jdy2.conf.example、部署文档.md（11d 行）同步更新。
- 前端 partner-routes.ts 把 delegationReviewRoutePatches 并进 moduleRoutePatches。

### 测试
- 新增 partner-service 的 `tests/Modules/Core/ExitObligationWaitTest.php`（4 个）、`KIntegrationTest.php`（4 个）、`tests/Modules/Score/FDelegationEventAlignmentTest.php`。
- SandboxGatewayTest 补 revoke 断言。
- 新增 installer-service 的 `tests/Feature/SandboxRevokeTest.php`。
- 新增网关用例 `test_activity_ping_carries_salted_ip_and_ua_hashes_only`。

## 2. 怎么验证的
全部在服务器的 /tmp/jdy2-partner-K 副本里做。

| 项目 | 结果 |
|---|---|
| partner-service 全量 phpunit（连跑 3 次） | 220 个全过，7 个 skip。Score 偶发失败没有复现 |
| billing-service 全量 | 89 个，1133 个断言，全过 |
| installer-service 全量 | 17 个全过 |
| 网关所有 Jdy2* 用例（Partner、Delegation、Billing） | 91 个全过，1 个 skip |
| patch-upstream.mjs | 对上游 git archive 副本连跑两次：第一次新打 391 处，第二次 0 处；`--check` 也是 0 处，说明幂等 |
| `bash -n server/*.sh` | 全部通过 |

前端检查：
- 在叠了全部 overlay 和补丁的副本里跑 vue-tsc：共 170 个错误，其中 src 下 169 个，不超过基线 170；partner、delegation、sandbox、wallets 相关文件里没有错误。
- vite build 的结果见文末。

ExitObligationWaitTest 去掉等待门槛后会失败 2 个，说明测试确实能抓到这个竞态。

## 3. 与契约的偏差
- 违约账单原来以 billing 应收为主，现在改以 E 的 ps_penalty_bills 为主。billing 有、E 没有的条目照样列出，但 bill_no 为 null，也没有申诉入口。
- revoke 是新增的 installer 内部接口，契约里没有。它沿用 installer 的口令中间件；sudoers 原本就放行了 revoke。
- 盐为空时退回 APP_KEY，这只作用于 partner 侧；网关盐为空时直接不发哈希。

## 4. 需要协调的
- 上线前确认平台系统账号的 user id，确实是 1 再保留默认值。
- 平台要给 PARTNER_REVIEW 审核岗配成员（B 的事项，需告知用户）。
- 网关全量原有 18 个失败（I 报的存量问题）：K 只跑了 Jdy2* 用例，没有复核全量。
- 打开沙箱开关前，要用测试企业真实发布一次再回滚（G 的风险项）；F 第 5 节的 26 条残余风险也还要逐条过。

## 5. 已知问题
- DEVICE 信号直接用 UA 哈希，噪声大（同型号浏览器会撞），只作为弱信号用。
- 如果 exit_requested 事件失败满 10 次，退出会一直卡住；只挂 EXIT_EVENT_FAILED 待办，要人工处理。
- F 的 overdue 只发一次，E 按发出那一刻折算天数，之后不会再累加。
- LEGAL_PERSON 必须有法人手机号；只有姓名不算这个信号，避免同名误判。

vite build：exit 0，"Build successful"，dist 正常产出。服务器副本 /tmp/jdy2-partner-K 已删除；未建临时 MySQL 库（测试均用 sqlite 内存库）。
