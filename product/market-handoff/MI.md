# MI 包交接单：installer 市场增量（13 种任务、市场口、部门占位、试装沙箱）

契约：product/15-应用市场研发契约.md §0（含总控补充）、§5.3、§7、§9 MI 行、§10；MK.md §4/§6、MG.md §4/§6、MA.md §4、partner-handoff/W1.md、G.md；00-总控联调清单。

约束执行情况：
- 没有执行任何改变 git 状态的命令。
- 只改 MI 白名单：`installer-service/app/Market/**` 和 `installer-service/routes/market.php`，全部为新建文件。W1 的调度核心（app/Tasks、bootstrap、AppServiceProvider、phpunit.xml）、kit、其他包的文件都没动。
- 服务器只用了 `/tmp/jdy2-mkt-MI/` 和临时库 `jdy2_tmp_mkt_mi`，两者都已删除。没有改 /opt/jdy2、/etc，没有重启服务，没有写线上库，没有运行 server/*.sh。
- 没有写任何密钥值：签名私钥、包加密密钥只按文件路径读；口令只写 env 键名；测试密钥临时生成、用完即删。
- 测试 vendor 由 `/opt/jdy2/installer-service/vendor` `cp -a` 而来，再 `composer install` 补 dev 依赖；kit 用本地 packages/jdy-tenant-kit `cp -a` 覆盖，没有软链。

## 1. 做了什么（文件清单）

新建 51 个文件（约 5600 行），路径前缀 `installer-service/`。

**接入（W1 自动发现）**
- `app/Market/MarketServiceProvider.php`：合并配置 `installer_market`；加载迁移；注册 13 个处理器（`registerKind`）与两条通道（`LaneRegistry::register`：market 8 种、review 5 种，名额取 W1 的 `config('installer.lanes')`）；中间件别名 `installer.market_token`；命令 `installer:market-events`。
- `routes/market.php`：`/api/v1/internal/installer/market/*` 共 15 条路由（见 §4 MA）。
- `app/Market/config/market.php`：env 键见 §4 MD。
- `app/Market/Database/Migrations/2026_12_10_500001_create_market_installer_tables.php`：pkg_blobs / pkg_builds / pkg_signatures / ins_task_ext / ins_task_steps / ins_task_events / ins_installations / ins_objects / ins_suspend_log / ins_snapshots / ins_migration_log / ins_residuals（企业锁用 W1 的 installer_company_locks）。

**HTTP**
- `Http/RequireMarketToken.php`：`X-Installer-Internal-Token` 必须等于 `INSTALLER_MARKET_TOKEN`（与 W1 的口令分开，未配置一律 403）。
- `Http/MarketController.php`：建任务、任务列表、树形进度、重试、预检 + 安装向导、托管系统、实例列表 / 详情、数据量、包清单、构建报告、残留列表 / 重试 / 忽略、导出下载。

**Port（MK 的 8 个 Port，MG 的口）**
- `Ports/PortContext.php`：幂等键 `mk<任务>:<类型>:<内容哈希16>:<序号>`；bulk-patch 的 `migration_id`；示例数据 tag。
- `Ports/HttpAiToolPort / HttpDataFactoryPort / HttpMessagePort / HttpDocgenPort / HttpQrCodePort / HttpFormsPorts（MigrationPort + DemoDataPort）/ OssAssetPort`，以及各自的停用 / 还原口。
- `Ports/PortFactory.php`：按企业 + 操作人 + 任务组装 AdapterRegistry（二批关时 `withoutBatch2()`）与 license_enforce 的停用 / 还原口。

**支撑**
- `Support/ServiceHttp.php`：统一 HTTP（连不上 / 5xx → 503 UPSTREAM_UNAVAILABLE）。
- `Support/PackageRepository.php`：包仓库（本机盘 0600，按 sha256 寻址，托管包 AES-GCM 加密，每次读都重算 sha256；`read` 必要时验签；`inspect` 读包并尽量验签）。
- `Support/MarketClient.php`：安装令牌核验、事件外发箱（ins_task_events，event_uid 幂等，失败退避重投）、网关 platform-info。
- `Support/DeptPlaceholders.php`：部门占位（见 §3-①）。
- `Support/SandboxRegistry.php`：沙箱企业登记表只读查询（fail-closed）；审核沙箱的建 / 销毁调用 company-service 的 G 内部口。

**服务**
- `Services/MarketTasks.php`：建任务（令牌核验、试装改走 review 通道、实例归属检查、`mkt:` 幂等前缀、令牌不落任务表）、树形进度、重试（部分成功的安装重试 = repair）。
- `Services/InstallService.php`：单包安装（四种形态、字段映射、角色默认绑安装人、部门回填、补偿日志逐条落库）。
- `Services/Installations.php`：实例 / 对象 / 残留读写。
- `Services/Lifecycle.php`：读现状、镜像导出、只补装缺失的适配器对象、字段 id 解析、实例表单栏目。
- `Services/Precheck.php`：包侧预检 + 安装向导数据（MF1）。
- `Services/ReviewGates.php`：G1–G4 + 版本 lint + G8 指纹。
- `Services/ReviewSandbox.php`：审核沙箱获取 / 销毁、G5 回环比对、G6 冒烟（部分）。
- `Services/DataExporter.php`：数据导出 zip、数据量统计。

**任务处理器（`app/Market/Tasks/`）**
- 公共底座 `MarketHandler`：企业写锁、步骤表、事件；拒绝不经市场口创建的任务；异常时按任务类型回失败事件。
- market 通道：`InstallHandler`、`BundleInstallHandler`、`UpgradeHandler`、`UpgradeRollbackHandler`、`RepairHandler`、`UninstallHandler`、`LicenseEnforceHandler`、`DataExportHandler`。
- review 通道：`PackageExportHandler`、`PackageVerifyHandler`、`SmokeInstallHandler`、`UpgradeDrillHandler`、`PackageSignHandler`。

**命令**
- `Console/MarketEvents.php`：`installer:market-events`，冲刷外发箱，清理过期的导出文件和快照。

**测试（`app/Market/Tests/`）**
- `MarketTestBase`。替身：`Support/FakePorts`（kit 内存服务）、`FakeMarket`、`FakeSandboxes`、`ScriptedWriters`（按第 n 次 make 注入故障）。
- `LoopbackTest`、`LifecycleTest`、`GuardsTest`，共 12 个用例、255 条断言。

## 2. 怎么验证的（命令和结果）

在服务器 `/tmp/jdy2-mkt-MI/installer-service` 下执行（PHP 8.3.37，PHPUnit 11.5.55）：

| 命令 | 结果 |
|---|---|
| `find app/Market routes/market.php -name '*.php' -exec php -l {} \;` | 全部无语法错误 |
| `php vendor/bin/phpunit app/Market/Tests`（SQLite 内存库） | OK，12 个用例、255 条断言 |
| `DB_CONNECTION=mysql DB_DATABASE=jdy2_tmp_mkt_mi … php vendor/bin/phpunit app/Market/Tests` | OK，12 个用例、255 条断言 |
| `php vendor/bin/phpunit`（W1 的 Unit + Feature，SQLite 和 MySQL 各跑一次） | 两次都是 39 个用例通过、4 个跳过（W1 原有的跳过），没有回归 |
| `php artisan route:list --path=market` / `php artisan list` | 15 条路由和 `installer:market-events` 都已注册 |

MySQL 那一轮抓到一个问题：`content_hash` 是 `sha256:` 加 64 位，共 71 个字符，原列宽不够。已把相关列放宽到 80（pkg_blobs、pkg_builds、ins_objects.base_hash、ins_snapshots.hash）。

**总控要求的回环（都在临时库上跑通）**

① 系统整包「导出 → 签名 → 安装到新企业 → 再导出」（`LoopbackTest::test_export_sign_install_reexport_round_trip_with_department_binding`）

源企业 11 用 kit 的 Fixture，另加数据流、数据源、消息、单据转换、看板，以及一条按部门发送的消息。整个流程：
- `package_export`：构建 OK，部门占位只有 `dept:d1`，事件里不带源部门 id。
- `package_verify`：通过。
- `package_sign`：生成新的 sha，key_id 正确。
- 预检：向导返回待绑定部门 `dept:d1`、本企业部门 501 和 502、可选形态 new_system 和 into_system。
- `install`（带令牌）：`dept:d1` 绑定 501 和 999。安装成功；消息的发送对象变成 `m:8`（角色展开）和 `d:501`；外企业部门 999 被丢弃。
- 再导出：与上架包逐对象哈希一致，`contentHash` 相同，比对的对象超过 10 个。

审核沙箱和试装（`test_smoke_install_in_review_sandbox_and_trial_install_uses_review_lane`）：
- 冒烟：G5 通过，撤回后沙箱里没有残留对象；自建的沙箱用完就销毁。
- MS2 试装：`install` + `sandbox=true` 走 review 通道，企业锁锁在沙箱企业上；不需要令牌；消息只装不启用。
- 指向非沙箱企业 → 403。

② 组合安装部分失败只补偿失败子项（`LifecycleTest::test_bundle_partial_failure_compensates_only_the_failed_child`）

三个子项：子项 1 正常；子项 2 在建表单定义时注入故障，此时系统和栏目已经建好；子项 3 依赖子项 2。结果：
- 子项 1 状态 ACTIVE，系统、消息、数据流都保留。
- 子项 2 的半截被撤回（ROLLED_BACK），企业里只多了 1 个系统。
- 子项 3 被跳过。
- 事件为 `installation.partial`，children 依次为 succeeded / failed / failed。
- 残留队列为空。

`atomic=true` 时，已成功的子项逆序回滚，事件为 rolled_back（另一用例）。

③ 升级 → 回滚（`LifecycleTest::test_upgrade_then_rollback`）

先装 1.0.0，然后在源企业执行 `Fixture::partnerEdits`，出 2.0.0（沿用上一版业务键）。2.0.0 删了字段又没带迁移，版本 lint 判为 BLOCKED，符合预期；这里照样签名，用来演练。
- G7 `upgrade_drill`：通过，演完撤干净。
- `upgrade preview`：不写库，`lock_company_id=0`。
- `upgrade`：事件 `installation.upgraded`，version_id 为 10；新字段 deadline 进来，新栏目已登记。
- `upgrade_rollback`：version_id 回到 9，package_sha256 和版本都还原，deadline 和新栏目都撤掉；再撤一次 → FAILED。

**其他用例**
- license_enforce：`enforce_mode=shadow` 时只记录、不调用；`on` 时停用数据流、消息、单据转换，ins_suspend_log 记下服务端返回的清单，restore 时原样传回。
- 卸载 delete_now：系统、消息全部删除。
- data_export：只读、不占企业锁；导出 zip 可下载，跨企业 404；数据量口可用。
- 口令：没有口令 / 用 W1 的口令 / 口令未配置 → 403。
- 幂等重放返回同一任务；令牌是别家企业的 → 403；没有令牌 → 422；令牌不落任务表。
- 跨企业查任务、对实例下任务、查数据量 → 404。
- 经 W1 的 `/api/v1/internal/installer/tasks` 建 `install` → 任务失败，不执行安装。
- 未签名的包不能装（PACKAGE_SIGNATURE_INVALID），并回 `installation.failed`。

## 3. 与契约不一致的地方及理由

**① 部门占位放在 MI 做，不改 kit。** MK 在 publish 模式会清空部门（DEPARTMENT_CLEARED），而 Portable 层归 MK。所以 MI 在 `app/Market` 里这样补：
- 打包时，同一逻辑包再按 mirror 模式导出一次，按（对象，路径）取回原部门 id，每个源部门对应一个占位 `dept:dN`。
- 占位写入 `manifest.departments` 和 `manifest.department_slots`。这两项在签名范围内，但不进 contentHash，所以不影响回环比对。
- 源部门名不进包（G2 会把它当泄漏），只留在平台侧 `pkg_builds.departments_json`。
- 安装前按绑定把本企业部门 id 按原形状写回；外企业的部门一律丢弃；没绑定的列进 todo。
- 想让 MK 原生支持的改法见 §4 MK。

**② bundle_install 不派生子任务行。** 子包在父任务里按拓扑顺序依次安装。原因：父任务持有企业锁时，同一企业的子任务永远领不到锁。树形进度用 `ins_task_steps`（`child:<license_id>`）和 `result.children` 表示。默认非原子（总控：只补偿失败子项）；`payload.atomic=true` 时全有或全无。

**③ 签名会改变 sha。** 签名往 zip 里加 signature.json，字节变了。`sign.done` 同时带 `unsigned_sha256` 和 `package_sha256`（签名包），market 要换成后者。

**④ data_export 用 CSV。** M3 写的是 xlsx，但平台没有 xlsx 库。现在是每张表单一个 CSV（UTF-8 BOM，表头为字段名）+ `config.jdpkg` 配置快照，不含附件文件本身。

**⑤ G6 冒烟只做了一部分。** 只检查装好的对象都能在沙箱里读回来。提交样例数据、走审批、渲染打印、跑数据流、AI 用例集都记为 `not_run`，因为各服务还没有执行口。

**⑥ 升级的适配器对象。** 新版本新加的数据流、消息等会补装。已安装的适配器对象，厂商改了也不覆盖，保留客户现有的（MK 已知项：双改由 MI 处理，这里选择不动）。模板类包（审批、打印、数据流模板、AI 工具）不支持就地升级，返回 UPGRADE_UNSUPPORTED。

**⑦ upgrade_rollback 的事件。** 契约没有专门的事件类型，沿用 `installation.upgraded`：`data.rolled_back=true`，`version_id` 为回到的旧版本。

**⑧ 安装令牌在建任务时核。** 不在执行时核，因为令牌是一次性的，重试时不能再核。核过的结果存在 `ins_task_ext.token_json`；令牌里的包、版本、授权、模式覆盖 payload 里的值。

**⑨ 示例数据 tag 是 `market-demo-<installation_id>`。** MG 写的是 `market-demo:<id>`，但 forms 的 tag 规则不允许冒号。

**⑩ license_enforce 支持三个动作：suspend / restore / unmanage。** 这与 MA 代码实际发出的一致。readonly、trial_frozen 等是 reason，不是独立动作。MA.md §4 提到的 convert_copy 就是 unmanage。

**⑪ 审核沙箱自建。** 用合成委托号（`MARKET_REVIEW_DELEGATION_FLOOR` + 任务号）调 company-service 建 / 销毁。沙箱企业在 billing / users 侧的标记没有做。

## 4. 需要别的包配合（含 W 包）

**MD（部署）**
- installer `.env` 需要配置的键（只列键名）：
  - 口令：`INSTALLER_MARKET_TOKEN`（= market 的 `INSTALLER_MARKET_TOKEN` / `config('market.installer.token')`）、`MARKET_INTERNAL_TOKEN`（installer → market，以及网关 platform-info）。
  - 地址：`MARKET_URL`、`GATEWAY_INTERNAL_URL`。
  - 签名与加密：`MARKET_SIGN_KEY_ID`、`MARKET_SIGN_KEY_PATH`、`MARKET_SIGN_EXTRA_PUBLIC_KEYS`（轮换期旧公钥，格式 `kid=b64,…`）、`MARKET_PKG_ENC_KEY_PATH`。
  - 存储：`MARKET_PACKAGE_DIR`、`MARKET_EXPORT_DIR`、`MARKET_SNAPSHOT_DIR`、`MARKET_EXPORT_KEEP_DAYS`、`MARKET_UPGRADE_ROLLBACK_DAYS`。
  - 开关与限额：`MARKET_OBJECTS_BATCH2_ENABLED`、`MARKET_PLATFORM_DOMAINS`、`MARKET_DF_MIN_SCHEDULE_MINUTES`、`MARKET_AI_RUN_MAX_POINTS`。
  - 各服务：`AI_SERVICE_URL`/`AI_MARKET_TOKEN`、`DATAFACTORY_SERVICE_URL`/`DATAFACTORY_MARKET_TOKEN`、`FORMS_MARKET_TOKEN`、`DOCGEN_SERVICE_URL`/`DOCGEN_MARKET_TOKEN`、`CRONTAB_MARKET_URL`/`CRONTAB_MARKET_TOKEN`、`QRSTUDIO_MARKET_URL`/`QRSTUDIO_MARKET_TOKEN`、`MARKET_UPSTREAM_TIMEOUT`、`DATA_FACTORY_APP_ID`。
  - 审核沙箱：`MARKET_REVIEW_ORIGIN_COMPANY_ID`、`MARKET_REVIEW_DELEGATION_FLOOR`。
- 签名密钥：用 kit 的 `Signer::generateKeyFiles(私钥, 公钥)` 生成，私钥 0600、属主为 installer 运行用户。包加密密钥同样只按路径给。
- `php artisan migrate --force` 会自动带上 `app/Market/Database/Migrations`。
- cron：`* * * * * php artisan installer:market-events`（installer-service 目录）。
- 授权：installer 的租户连接账号（`installer.tenant`）需要对中心库 `installer.center_company_db` 的 `jdy2_sandbox_companies` 有 SELECT 权限。没有这个权限时，所有 sandbox 安装都会 403（fail-closed）。
- 本机盘目录 `storage/app/packages`、`market-exports`、`market-snapshots` 归运行用户所有，权限 0700。

**MA（market-service）**
- 部门绑定：向导里的部门占位以 `"dept:d1": [部门 id…]` 形式和角色放在同一个 `bindings` 里，MA 原样透传即可（install / bundle_install / repair 都认）。
- `sign.done` 之后，版本的 `package_sha256` 要换成 `data.package_sha256`（签名包）；未签名包的 sha 在 `data.unsigned_sha256`。
- 新口（InstallerClient 需要补的方法）：
  - `GET installations/{id}/data-volume?company_id&limit` → `{total_rows, capped, forms[]}`，MANAGED 无理由退款判断「≤20 行」用。
  - `GET installations?company_id[&license_id]`、`GET installations/{id}?company_id`。
  - `GET exports/{task_id}?company_id`：下载导出 zip；过期返回 410。
  - `POST residuals/{id}/retry|dismiss`。
- 事件：
  - 组合安装的 `data.children[]` 每项为 `{license_id, installation_id|null, status: succeeded|partial|failed|rolled_back|rollback_incomplete, skipped, system_ids, tool_ids, version_id, error, todo}`。失败的子项可能没有 installation_id，`applyResult` 要能处理空值。
  - 升级回滚的 `installation.upgraded` 带 `rolled_back=true` 和旧 version_id。
  - 失败一律回 `installation.failed`，或回对应的 `*.done`（`passed=false`、`status=FAILED`），不会让 market 一直停在「安装中」。
- 升级预览：`task_type=upgrade` + `payload.preview=true`，不需要令牌，结果在任务 `result` 里：`buckets{auto, kept, decide}`、`undecided`、`customer_changes`（托管模式下客户改过的对象）、`migrations`。正式升级带 `decisions{id: ours|theirs}`；`require_decisions=true` 时，有未决项就不升级（`outcome=needs_decision`）。
- 审核类任务（verify、sign、smoke、drill）的 `company_id` 可以为 0。

**MB（partner 上架编排）**

payload 形状：
- `package_export`：`{system_id, kind, anchor?, package{id, name, version, publisher, summary?}, roles[{key, name, members[]}], dept_names{源部门id: {name, hint}}, requires?, migrations?, source_kind, source_ref, extra_needles{numbers, strings, partner_floor}, operator_id}`，`company_id` = 源企业（沙箱作品时为沙箱企业）。托管安装来的系统不能导出，返回 403 MANAGED_EXPORT_FORBIDDEN。
- `package_verify`：`{package_sha256, build_id?, previous_sha256?, extra_needles?}`。
- `smoke_install`：`{package_sha256, sandbox_company_id? | origin_company_id?, target?, keep_sandbox?, review_id?}`。
- `upgrade_drill`：`{previous_sha256, package_sha256, sandbox_company_id?, keep_sandbox?, review_id?}`。
- `package_sign`：`{package_sha256, review_id?, encrypt?（托管商品）}`。

事件：
- `build.done {build_id, status OK|BLOCKED, package_sha256, content_hash, gates{G1..G4: {status, count}}, fingerprint, departments, roles}`
- `verify.done {passed, gates, fingerprint, version}`
- `smoke.done {passed, g5{status, compared, diffs}, g6{status}, sandbox_company_id, sandbox_destroyed}`
- `drill.done {passed, upgrade_status, undecided, migrations, diffs}`
- `sign.done`（见 MA 一节）

明细从 `GET builds/{id}/report` 取。G8 的比对由 MB / market 用 `fingerprint` 做。

**MS2（Trial 试装）**
- 建任务：`task_type=install`，`company_id` = 沙箱企业，`payload {sandbox: true, package_sha256, allow_unsigned?: true, target?, bindings?, operator_id}`，带幂等键。
- 自动走 review 通道，不需要令牌。只能指向 `jdy2_sandbox_companies` 里登记、且未销毁的企业，否则 403。
- 装好的对象：消息不启用、数据流不开定时。只读由网关 / 沙箱机制保证，MI 不另做。
- 收回：`task_type=uninstall` + `uninstall_mode=delete_now`。

**MF1（安装向导）**
- 调 MA 的预检拿 `data.wizard`，字段如下：
  - `kind`、`target_kinds[]`。
  - `roles[{key, name, hint, required, min, used_by}]`。
  - `departments[{key, name, hint, used_by[{object, name, path}]}]`：待绑定的部门清单。
  - `company_departments[{id, name, parent_id, path}]`。
  - `field_match{requires, map, missing_required, missing_optional, target_fields}`：仅模板挂表单时有。
  - `requires{plan_features, quotas, services}`、`managed_targets[]`、`children[]`。
- 向导加一步「绑定部门」：每个占位可多选本企业部门，也可以不绑。不绑时，安装结果的 `todo` 里会有 `kind=department` 的待办。

**MK（kit，可选）：原生 `$dept` 占位，让 MI 的 DeptPlaceholders 退役**
- `Portable/PortableRefs.php` 约第 93 行：strict 模式下不再 `return []`，改成 `return $s->deptPlaceholders($v, $obj, $path);`。即按源部门 id 分配 `dept:dN`，返回原形状里每个 id 换成 `['$dept' => 'dept:dN']`，并记 `report->info('DEPARTMENT_PLACEHOLDER', …)`。
- `Portable/ExportScope.php` 加 `public array $deptKeys = []`，以及 `deptPlaceholders()`。
- `Portabilizer::manifest()` 加 `'departments' => $scope->departments()`（结构同 MI 现在的 `manifest.departments`：key、name、hint、used_by）。
- `fromPortable` 遇到 `$dept`：按 `InstallScope` 的新字段 `deptBindings`（`dept:dN → [id…]`）展开；没绑定就去掉该项。
- MK 做完后，MI 删掉 PackageExportHandler 里的 mirror 二次导出和 `DeptPlaceholders::apply`，改为直接把 `dept:*` 绑定传进 `InstallScope`。

**W1（可选，建议）**
- `app/Http/Controllers/TaskController.php` 的 `store()` 里，`Rule::in($this->registry->kinds())` 改成排除 `\App\Market\MarketServiceProvider::MARKET_KINDS + REVIEW_KINDS` 的键。这样旧口在入表时就拒绝市场类型。现在是执行时拒绝（`MarketHandler::guardOrigin`），任务会留下一条 FAILED 记录。

**MG / 各服务**
- 停用接口统一返回 `{suspended: [{id|flow_id, prev_state, …}]}`，MI 原样存、原样传回 resume。ai-service 已是这个形状；datafactory、docgen、qrstudio、crontab 请按同一形状返回（字段名不同也行，MI 不解析，只要是数组元素）。

## 5. 已知问题

- **HTTP Port 没有接真实服务跑过。** 全部回环用的是 kit 内存替身（数据工厂、消息、单据转换、文件）。AiTool / QrCode / DemoData 适配器在 MI 层没有回环用例。真实服务的联调由 MD 在 E2E 里做。
- **repair 的重新绑定只更新实例上的绑定。** 已装对象里的成员 / 部门不会回写。另外补装时没有传资产映射，需要包内文件的适配器对象在 repair 时可能装不上。
- **G6 冒烟未完整实现**（§3-⑤）；模板类包的冒烟没有 G5（没有独立系统可以回环），需要人审在沙箱里看。
- **COPY 升级要对客户现状做一次镜像导出**（会调各服务的导出口），大系统会慢一些。
- **数据迁移日志的 column_id 记的是 0**（kit 的日志行不带表单）。回滚时逐张表单试，字段 code 对不上的会被跳过。
- **兼容检查读网关 platform-info 的 `version` 字段。** 拿不到时不检查，只在 `compat.platform` 形如 `>=x.y` 时比较。
- **导出文件和包仓库都在 installer 本机盘。** 多机部署需要共享盘。

返回总控（≤15 行）见 SubagentHandback。

## 6. 追加（总控，对齐 MS2.md §4 MI）

**试装 install（demo / readonly / lane=review）**
- `MarketTasks::create`：`install` 任务的 payload 只要带 `demo`、`readonly`、`lane:'review'` 三者之一，就按沙箱安装处理：
  - 置 `sandbox=true`，走 review 通道；
  - `company_id` 必须是登记在册的沙箱企业，否则返回 403；
  - `lane` 键不写进任务表。
- 安装令牌：带了就照核。MS2 发的 DEMO 授权令牌以令牌为准，`license_id`、`version_id`、`package_sha256`、`mode` 都取令牌里的值。不带令牌也放行（只限沙箱企业）。
- 只读演示具体做了这些：
  - 沿用 kit 的 sandbox 选项：消息只装不启用、数据流不开定时、AI 只连平台模型。
  - 演示沙箱里没有真实成员，没绑定的角色补成占位成员。
  - `ins_installations` 新增 `demo`、`readonly`、`trial_no` 三列（MI 自己的迁移 500001）。
  - 只读实例只能卸载；`upgrade`、`upgrade_rollback`、`repair`、`data_export` 一律返回 409 `READONLY_DEMO`。`license_enforce` 不受影响，收回授权照常执行。
  - 事件的 data 里带 `demo` 和 `readonly`；实例 brief 也带这两项。
- 管不到的部分：installer 只管装进去的对象，进沙箱的人能做什么要靠 users-service 的委托身份来限制，见 MS2 §4。

**installation.\* 事件一律带 license_id**
- 统一在 `MarketClient::emit` 里补字段，所有发 `installation.*` 的处理器都会经过这里。
- `license_id` 为空时按顺序取：任务 payload → `ins_task_ext` → 安装实例。都没有时显式带 `license_id: null`。
- 任务或实例带 `trial_no` 时，事件顶层同时带 `trial_no`（就是 MS2 payload 里那个 `trial_no`）。MS2 现在按 `license_id` 找试装记录，试装都有 DEMO 授权，所以够用；`trial_no` 是兜底的关联键。

**W1 旧口排除市场任务**（总控批准，只改 `app/Http/Controllers/TaskController.php` 一处，加 3 行）
- `store` 在幂等查询之后判断：处理器是 `App\Market\Tasks\MarketHandler` 的就返回 422「市场任务请走 market/tasks」，不再落成 FAILED 记录。
- 判断的依据是处理器类，不是任务类型名。原因是 W1 自己的用例用假处理器注册了 `install`，按类型名排除会误伤。

**测试**
- GuardsTest 新增 `test_ms2_demo_trial_install_is_readonly_review_lane_and_events_carry_license`，W1 旁路用例改成断言 422。
- MI：13 个用例、278 条断言；W1：39 个用例（4 个跳过，原本就跳过）。SQLite 和 MySQL 临时库都通过。
- 临时目录和临时库都已删除。
