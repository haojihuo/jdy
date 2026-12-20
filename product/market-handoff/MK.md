# MK 包交接单：kit 增量（可移植层、jdpkg、指纹、适配器、字段映射、扫描与市场 lint、三方合并）

契约：product/15-应用市场研发契约.md §0、§5.3、§7、§9 MK 行、§10；M3 §3、§6；partner-handoff/G.md。

约束执行情况：
- 没有执行任何改变 git 状态的命令。
- 没有改 G 的任何已有类。Clone / Diff / Lint / Merge / Package / Reader / Refs / Snapshot / Store / Support、tests/Unit、tests/Support、phpunit.xml 都没动。G 的能力只做组合调用。
- 服务器只用过 `/tmp/jdy2-mkt-MK/`，已整体删除。没有建 MySQL 临时库（全部测试都是 SQLite 内存库）。
- 没有写任何密钥值：签名私钥、包加密密钥只按文件路径引用；测试里的密钥临时生成、用完即删。
- vendor 是从 W1 的 installer-service `cp -a` 过来的，没有用软链。

## 1. 做了什么（文件清单）

全部为新建文件：src 47 个，tests 14 个，共 61 个，另加本交接单。
路径前缀：`packages/jdy-tenant-kit/`。

### src/Portable：可移植层（`jdpkg/1`，业务键空间）

**PortablePackage**：包的内存形态。
- 对象为 `{key, type, name, parent, data, meta}`。`data` 参与哈希；`meta` 不参与（code_seq、打印默认模板、看板是否已发布）。
- `objectHash`、`hashes`、`contentHash`、`refsIn`。

**KeyAllocator**：业务键分配。
- 分配规则：拼音 slug，重名加 `_2`。
- 沿用上一版 keys：传 `previous_keys`。

**ExportScope / InstallScope / Report / LocalizeException**：导出和安装的上下文、报告。

**PortableRefs**：引用编解码，组合调用 `Refs\RefRegistry`。
- 引用类：`$ref`；角色 `$role`；mirror 模式下的 `$member`；`$asset`；`$field`；`$dffield`。
- 字符串令牌 `@@biz@@`：用于 cube / dashboard_ / data_factory / dftable / oss 路径。

**Portabilizer**：逻辑包转可移植包。
- 两种模式：publish 严格，mirror 无损。
- 文件收进 assets；运行痕迹移到 meta。
- 模板的字段引用抽象成 `$field`，并生成 requires.fields。
- 生成 manifest（含 roles.used_by、permissions.network、migrations）和 inventory。

**Localizer**：可移植包转逻辑包。
- 临时 id ≥ 1e9；被关联的表单先发号，关联成环的表单合并后再存一版。
- 角色按绑定展开；选项本地化；code_seq 还原（装进已有系统时 ≥ 10000）。
- `rehydrate()` 给升级用。

**LocalizedPlan**：`installedKeys(id_map)` 把临时 id 换成真实逻辑键。

**PostInstaller**：MergeApplier 之后再写的对象。
- 推迟的打印模板、看板、发布范围；灰度挂起。
- `goLive()` 即「全员上线」。

**PackageInstaller**：system / template.form 的安装。
- 流水线：资产 → pre 适配器 → Localizer → MergeApplier → post 适配器 → PostInstaller → final 适配器。
- 补偿日志是统一的一份；`rollback()` 逆序撤销。

**TemplateInstaller**：template.approval / print / dataflow 和 ai_tool，挂到已有表单。
- 审批建新版本，默认不启用。
- 可以补字段，目标表单另存一版定义。

### src/Archive：归档、签名、加密
- **Jdpkg**：确定性 zip，固定 mtime、文件排序、栏目按深度和键排序。
  - `read()` 依次校验：ZipGuard、checksums、可选验签、每个对象的哈希、资产 sha、未登记文件、content_hash。
- **ZipGuard**：
  - 数量和大小上限：最多 5000 个文件；总计 500MB；单个 JSON 20MB；压缩比 200。
  - 拒绝：软链、zip slip、重名、白名单外的扩展名；JSON 解析深度上限 64。
- **Checksums**：sha256 清单；签名字节为 `"jdpkg/1\n"+Canonical(manifest)+"\n"+Canonical(checksums)`。
- **Signer**：Ed25519，用 sodium。私钥只按路径读，支持 key_id 轮换；`generateKeyFiles` 拒绝覆盖已有文件。
- **Envelope**：AES-256-GCM，magic 为 `JDPKGENC1`，AAD 由调用方给（建议 `pkg_id@version`）。
- **ArchiveException**：带 `reason` 和 `entry`，`reason` 码见各类。

### src/Inventory：结构清单与指纹
- **InventoryBuilder**：生成 inventory.json，供详情页、搜索、字段词表使用；另有 `summary()`。
- **Fingerprint**：MinHash，128 个哈希、32 个 band，算法标识 `minhash/128/crc32-m31/v1`。
  - 方法：`of(inventory)`、`similarity`，以及精确的 `jaccard`。G8 查重时用。

### src/Adapters：kit 之外的对象
- **Adapter** 接口：`type / phase(pre|post|final) / batch / prepare / export / install / undo`。
- **AdapterRegistry**：`withoutBatch2()` 用于二批开关。
- **ExportContext / InstallContext**：导出和安装时传给适配器的上下文。
- 各适配器：
  - **DataFactory**：数据源加数据流；拒绝 SQL 节点；定时按套餐收紧；看板里的数据流字段 id 按名称回查。
  - **AiTool**：pre 阶段。
  - **Message**：sendtype 和 sendmanids 编解码。
  - **Docgen**。
  - **QrCode**：二批。
  - **DemoData**：final 阶段，二批；上限 500 条、50MB；成员和部门值清空；文件进 assets。
- **Ports/**：
  - `AssetPort`、`DataFactoryPort`、`AiToolPort`、`MessagePort`、`DocgenPort`、`QrCodePort`、`DemoDataPort`。
  - `MigrationPort`：E6 bulk-patch。

### src/Mapping
- **FieldMapper**：
  - `abstractRefs`：导出方向。
  - `map`：匹配顺序为标题相同 1.0 → 同义词 0.95 → Dice ≥ 0.8；类型必须兼容；`overrides` 同样校验类型。
  - 另有 `addFields`、`scopeMap`。

### src/Security
- **LeakScanner**：G2，整包文本精确匹配。
  - 数字匹配三种：整数、纯数字串、夹在字符串里的数字。
  - 字符串匹配：子串，忽略大小写。
  - 另扫伙伴号段（≥ 90 亿）；支持放行表。
  - `needlesFromTenant()` 只读源企业库。
- **PiiScanner**：G3，warning 级，报告里的值打码。
  - 身份证要过校验位，银行卡要过 Luhn。
- **ContentScanner**：G4。
  - HTML 白名单、CSS 外链、公式、外链声明、图片外链。
  - AI 小工具：提示词注入和外泄、IO 声明、联网、点数上限。
  - 数据流 SQL；定时频率；发布范围过宽；SVG。
- **MarketLinter**：G1，组合调用 `Lint\Linter` 后再加市场增项。
  - 升级为 error 的：EXTERNAL_SYSTEM_REF、FLOW_FORM_WITHOUT_FLOW。
  - 不适用、去掉的：PUBLISH_SCOPE_CHANGED、DATAFACTORY_REF。
  - 新增规则：ext 引用、未声明角色、残留 `$member`、requires 未覆盖、code 非法或重复、多个流水号、审批人 role 模式、条件字段缺失、部门条件、打印越界（50 行 × 20 列 / 合并单元格）、数据流公式字段没选、组件缺 style、单据转换无条件成环。
  - `versionLint()`：有删除或类型变更时，必须升 major、带 migration、`compat.breaking=true`。

### src/Merge3
- **ThreeWayMerger**：在可移植空间做三方合并，base = 已装版本包，theirs = 新版本包，ours = 客户现状（mirror 导出）。
  - 表单按字段 code 对齐，规则如下：
    - 新增字段：插在它在新版里前一个字段之后；id 撞了客户字段就换成 `fld_uN`。
    - 厂商删的字段：隐藏，数据保留。
    - 客户删的字段：不复活。
    - 类型：兼容的自动改；不兼容的进 decide。
    - 选项：两边都改时按 label 取并集。
    - 展示属性：冲突时取客户的。
    - 其他属性：冲突进 decide。
  - 其他对象：
    - 审批流两边都改：保留客户的，旁路动作 `flow_draft` 把新版存成未启用的草稿。
    - 打印模板、数据流两边都改：保留客户的，另存副本（键加 `_v2_0_0`，名字加「（2.0.0）」）。
    - 看板两边都改：新版放进一个新栏目。
    - 发布范围：永不覆盖。
    - 栏目和表单：永不删除。
  - 输出三个桶 auto / kept / decide，外加 `undecided`、`changed`、`side`；`managed()` 给出「客户改过的对象」报告。
- **Upgrader**：落库流程为 merge → `Localizer::rehydrate` → MergeApplier（目标 = prodNow ⊕ merged，`hidden_fields_mode=hide`）→ PostInstaller（只处理变了的对象）→ 审批草稿。
  - 补偿日志与 PackageInstaller 同格式，可以直接 rollback。
- **MigrationExecutor**：`plan()` 是纯函数，`execute()` 通过 MigrationPort 落库并产出 ins_migration_log 行，`rollbackRows()` 按日志还原。
  - 支持的操作：backfill、map_values、transform（白名单函数）。

### tests/Market（14 个）
- `bootstrap.php`
- `Support/`：MarketTestCase、MemoryAssets、MemoryDataFactory、MemoryRules、MemoryMigrationPort
- 测试类：PortableLoopbackTest、AdapterLoopbackTest、ArchiveTest、SecurityScannersTest、ThreeWayMergerTest、InstallAndUpgradeTest、MappingFingerprintMigrationTest、MarketLinterTest

## 2. 怎么验证的（命令和结果）

在服务器（PHP 8.3，sodium / zip / intl / pdo_sqlite）上执行：
```
rsync kit → /tmp/jdy2-mkt-MK/kit；cp -a /tmp/jdy2-b2-W1/repo/installer-service/vendor kit/vendor
find src tests -name '*.php' | xargs -n1 php -l              → 全部通过
vendor/bin/phpunit --bootstrap tests/Market/bootstrap.php tests/Market   → OK (42 tests, 293 assertions)
vendor/bin/phpunit --bootstrap tests/Market/bootstrap.php tests/Unit     → OK (24 tests, 162 assertions)（G / W1 的单测不受影响）
rm -rf /tmp/jdy2-mkt-MK
```

三道质量闸门：

**1. 回环**
- `PortableLoopbackTest` 的流程：Fixture 企业 → TenantReader → Portabilizer → Jdpkg 写包 → Ed25519 签名 → 读包验签 → 装进全新企业 → 再导出。
- 结果：
  - 逐对象哈希相等，contentHash 相等。
  - 同一份包写两次，字节完全一致。
  - 回滚完整。
  - 换公钥或不签名都会被拒。
- `AdapterLoopbackTest` 把同样的回环扩展到数据源、数据流、绑定了数据流的看板、消息推送、单据转换。
  - 目标企业的数据流字段 id 与源企业不同，靠按名回查。
  - 定时按套餐收紧，比对时还原这一项。
  - 回滚后，各服务里的对象全部清空。

**2. 泄漏扫描样本集**
- `SecurityScannersTest` 有 13 个埋点样本，全部检出，并报出文件和 JSON 路径。
  - 整数 id、纯数字串、pageId、URL 里夹带的 id。
  - 审批成员 id、成员姓名、手机、邮箱（大小写不同）。
  - 部门名、oss 域名、客户企业名、企业 id、伙伴号段。
- 干净包零命中；误报样本（哈希里的数字、≤ 100 的小整数）不报。
- 放行表生效。
- 另有 PII 样本（5 类命中，3 类误报样本不报）和内容安全样本（15 种 code）。

**3. 三方合并的字段级冲突**
- `ThreeWayMergerTest` 覆盖：
  - 只有一方改；两边都改 label；兼容和不兼容的类型变更；决策取 theirs。
  - 选项并集；厂商删字段即隐藏；客户删字段不复活；新字段的插入位置；字段 id 冲突换 id；code_seq 取最大。
  - formSchema 冲突；审批草稿；打印副本；发布范围不覆盖；栏目不删；打印跟随删除；managed 报告。
- `InstallAndUpgradeTest` 端到端：装 1.0.0 → 客户改字段名、加字段 → 厂商出 2.0.0 → 升级 → 断言结果 → 升级可回滚。
  - 断言的内容：客户的修改保留，厂商新字段进来，选项按新版，删掉的字段隐藏，新栏目装上。

**其他**
- 装进已有系统：灰度挂起后全员上线，发布范围按角色展开；code 水位 ≥ 10000；客户原有栏目不动。
- 打印模板挂到已有表单：字段映射后绑定改写正确。
- ArchiveTest 拒绝：zip slip、绝对路径、php 文件、软链、未登记文件、篡改、checksums 重算后的对象哈希不符、zip 炸弹、信封篡改和 AAD 不符。
- 另测了 FieldMapper、指纹、迁移（plan 白名单、分页执行、日志、还原）、MarketLinter（13 条规则、版本 lint）。

## 3. 与契约不一致的地方及理由

1. **多了一个类 `Merge3/Upgrader`。** 契约 §5.3 只列了 ThreeWayMerger 和 MigrationExecutor。把「合并 → 落库 → 草稿」放进 kit，MI 就不必自己拼 rehydrate 和 MergeApplier，P5 二期也能复用。
2. **多了一个接口 `Adapters/Ports/MigrationPort`。** E6 bulk-patch 需要一个抽象，放在白名单目录里。
3. **多出的类和接口不止这两个。** 下列也都在白名单目录内，是实现需要：`Portable/{ExportScope, InstallScope, LocalizedPlan, PostInstaller, PackageInstaller, TemplateInstaller, Report, LocalizeException, PortablePackage}`、`Archive/Envelope`、`Adapters/{Adapter, AdapterRegistry, ExportContext, InstallContext, Ports/*}`。
4. **客户端节点 id 不是 `mk{inst}:{col_key}`。** MergeApplier（G 的类）固定用 `tag:Ids::of(key)` 生成，所以实际是 `<tag>:<临时 id>`；tag 由 MI 传，建议用 `mk<installation_id>`。不改 G 的类就做不到逐字一致。
5. **模板的锚点键用 `col:target` / `form:target`。** M3 写的是 `form:<virtual>`。TemplateInstaller 把它映射到目标栏目，效果相同。
6. **manifest.roles 的 key 带前缀**，例如 `role:safety`，和包内 `$role` 的写法一致。
7. **AI 绑定里的 toolVersion 在导出时去掉。** 装到哪个版本由目标工具库决定，固定版本号跨企业没有意义。
8. **打印默认模板、看板是否已发布放在 meta，不进哈希。** 写口 ProductionWriter 没有「设默认模板」的方法，回环时必须靠 meta 才能一致；安装时打印模板一律不设默认。
9. **发布范围由 PostInstaller 写，不走 MergeApplier。** G 的 MergeApplier 会忽略新增的 publish_scope 对象。
10. **二批对象（qrcode / demo / migration）的开关由 MI 判断。** kit 不读环境变量；开关关闭时，MI 用 `AdapterRegistry::withoutBatch2()`，并且不调 MigrationExecutor。
11. **选项合并口径细化了。** 只有一方改时取改的那一方，可能删掉选项；两边都改才取并集。M3 只写了「并集」，但如果客户没动过、厂商删掉了某个选项还强行保留，会违背厂商的意图。
12. **ArchiveException 的属性叫 `entry`，不叫 `file`。** `file` 与 `\Exception::$file` 冲突，PHP 8.3 会报致命错误。

## 4. 需要别的包配合（含 W 包）

### MI（installer-service/app/Market）：公开 API 一览

**导出**（package_export）
- 调用：`(new Portabilizer(AssetPort))->export(TenantReader->read([$sys]), $opt, $registry->all())`，返回 `{package, report}`。
- `$opt` 包括：kind、mode、package{id, name, version, summary, publisher}、previous_keys（来自上一版 pkg_builds.keys_json）、roles、anchor、requires、localizable、compat、policy、permissions、migrations、adapter_options。
- 写包与签名：`Jdpkg::write($pkg)` → `Jdpkg::sign($zip, new Signer($keyId, $secretKeyPath))`。
  - `$pkg->keys` 存进 pkg_builds.keys_json，不随包下发。
  - 需要加密时：`Envelope::seal($zip, $keyPath, "$pkgId@$ver")`。

**校验**（package_verify，G1–G4）
- 读包：`Jdpkg::read($zip, [$keyId => $pubB64])`，ArchiveException 带 `reason` 和 `entry`。
- G1 市场 lint：`(new MarketLinter)->lint($pkg, $logical?, $report?)`；版本 ≥ 2 时再跑 `versionLint($prev, $pkg)`。
- G2 泄漏扫描：`(new LeakScanner)->scan($pkg, $needles)`。
  - `$needles` 来自 `LeakScanner::needlesFromTenant($db, $systemIds, $companyId)`，再由 MI 补：oss 域名、客户企业名。
  - 沙箱作品要传 `partner_floor => true`。
- G3 个人信息：`(new PiiScanner)->scan($pkg)`。
- G4 内容安全：`(new ContentScanner($platformDomains, ['df_min_schedule_minutes' => .., 'ai_run_max_points' => ..]))->scan($pkg)`。
- G8 指纹：`Fingerprint::of($pkg->inventory)`，用 `similarity()` 比较，交给 MB。

**安装**
- 新系统 / 装进已有系统：`(new PackageInstaller($registry, AssetPort))->install($pkg, $writer, $opt, $log)`。
  - `$opt` 包括：target、system_id、existing、parent_column_id、as_group、bindings{role:x: [{id, name}]}、option_overrides、tag、installer_iam_user_id、gray_release、license_id、sandbox、min_schedule_minutes。
  - 返回：status、installed_keys（写 ins_objects）、journal（在 `$log` 回调里逐条落库）、pending_publish、errors。
  - 失败时自动回滚；`rollback($journal, $writer)` 用于卸载「立即删」和 upgrade_rollback。
  - 灰度转全员：`(new PostInstaller)->goLive($pkg, $pending, $installedKeys, $writer, InstallScope)`。
- 挂到已有表单：
  - 先算映射：`(new FieldMapper)->map($pkg->manifest['requires']['fields'], $targetFieldSchema, $overrides, $synonyms)`。
  - 缺字段时：`addFields(...)`，结果传给 `opt.add_fields` 和 `opt.target_schema`。
  - 再安装：`(new TemplateInstaller($registry, AssetPort))->install($pkg, $writer, ['system_id', 'column_id', 'field_map' => FieldMapper::scopeMap($map), 'enable'?, ...])`。

**升级**
- 准备：ours = 用 `Portabilizer` 以 mirror 模式导出客户现状，`previous_keys = installedKeys`，roles 用本实例的绑定反推。
- 托管覆盖还是保留客户修改，MI 自己决定：
  - 托管覆盖：等价于 decisions 全部取 theirs，或者直接重装。
  - 保留客户修改：`(new Upgrader)->upgrade($old, $new, $ours, $installedKeys, $prodNow, $writer, ['decisions', 'require_decisions', 'bindings', 'tag'], $log)`。
- 升级前可调 `ThreeWayMerger::merge(...)` 和 `managed()`，把三个桶展示给客户。
- 适配器对象（数据流、消息等）的升级：对 `merge.changed` 里属于适配器类型的键，用 PackageInstaller 的同一套适配器补装；一期允许只新增、不改旧的，见已知问题。
- 数据迁移（二批）：`(new MigrationExecutor)->plan($new, $fromVer, $toVer)` → `execute($steps, $installedKeys, $fieldIdsOf, MigrationPort, $installationId)`，每条 log 写进 ins_migration_log。

**适配器注册**
```
new AdapterRegistry([new AiTool($aiPort), new DataFactory($dfPort), new Message($msgPort), new Docgen($dgPort), new QrCode($qrPort), new DemoData($demoPort)])
```
- 开关关闭时用 `->withoutBatch2()`。

**MI 要实现的 Port**
- 接口定义在 `src/Adapters/Ports/*.php`，方法签名和返回形状写在注释里。
- 对应的服务口：
  - AssetPort：oss 抓取、上传、删除。
  - DataFactoryPort：E1。
  - MessagePort：E2。
  - AiToolPort：E3。
  - DocgenPort / QrCodePort：E4 / E5。
  - DemoDataPort / MigrationPort：E6。
- 测试里的内存实现（`tests/Market/Support/Memory*.php`）可以当作语义参考。

### MG
- E1–E6 的返回字段要和 Port 注释对齐，重点是这几处：
  - `listDataSources` 里的 `source_code` 和 `fields[].field_code`。
  - `flowFields` 的 `{fieldId, fieldName}`。
  - `listMessages` 原样返回 crontab 字段，包括 `sendtype` 和 `sendmanids` 原串。
  - E6 bulk-patch 按字段 id 改 root_values。

### W1
- 不需要改 W1 的东西。kit 依赖 `Snapshot\Rollbacker::undoEntry` 是 public 的，并且认 W1 加的 op。
- 测试 vendor 从 W1 的 installer-service `cp -a`。那份 vendor 可能是 classmap-authoritative，所以 `tests/Market/bootstrap.php` 自己注册了前置 autoloader。

### MB / 总控
- G8 指纹查重的阈值，建议：similarity ≥ 0.85 转人工；≥ 0.95 视为疑似重复上架。
- 算法标识 `algo` 不同时不能直接比较。

## 5. 已知问题

1. **有几个适配器没有专门测试**：AiTool、QrCode、DemoData 只过了语法检查和整体流水线，没有对应的回环用例。MG 的 E3 / E5 / E6 定下来后，MI 联调时要补。
2. **升级时适配器对象只覆盖新增**：Upgrader 只处理 kit 对象（系统、栏目、表单、审批、打印、看板、发布范围）。数据流、消息、单据转换两边都改的情况，ThreeWayMerger 会另存副本（数据流）或进 decide（消息、单据转换），但落库要 MI 按 `changed` 调适配器，一期建议只补新增的。
3. **看板副本没有发布范围**：两边都改的看板会另存一个新栏目，名字带版本号。这个新栏目没有发布范围，需要客户自己发布。
4. **字段 id 冲突换 id 后的引用**：新版字段 id 和客户字段撞了，会换成 `fld_uN`；但新版里其他按 id 引用它的配置（审批字段权限、关联映射）不会跟着改，条目里有提示，需人工复核。
5. **数据流定时可能不回环**：安装时定时按套餐收紧了的话，再导出的定时会不同。这是有意的，回环比对时要排除。
6. **小整数不扫**：LeakScanner 对 ≤ 100 的整数不扫，沿用 G 的口径。源企业的系统 id 和栏目 id 一般远大于 100，线上影响不大。
7. **线上服务形态未核对**：全部测试都用 SQLite 加 EmulatedWriter，没有用真实服务的写口（HttpProductionWriter）。线上服务形态差异（例如打印模板的 is_default、crontab 不回 id）要在 MI 的审核沙箱冒烟里核对。

## 6. MG 对齐追加修复（2026-12-07，按 MG.md §6）

**做了什么**
- `src/Adapters/Message.php`：`splitSendmen` / `joinSendmen` 重写，三种现网 sendmanids 格式都能正确解析。
  - 纯成员号 `11,12`（format=plain）。
  - 分号分组 `m:11,12;d:3;f:x`（grouped）：组内前缀对后面不带前缀的项都生效。
  - 逐项前缀 `m:11,m:12,d:3,f:x`（kit）。
  - 拆出来是 `{format, members, dept_ids, fields}`。
    - `members`：转角色占位。
    - `dept_ids`：`d:` 按部门处理，不再被当成字段。部门走 PortableRefs 的 `DEPT_KEYS` 口径（`dept_ids` 本来就在里面）：上架包清空，并报 warning `DEPARTMENT_CLEARED`；mirror 原样保留。
    - `fields`：`f:x` 等其余项原样保留。
  - 安装时按原格式拼回。plain 格式如果带了部门或字段，退回 kit 格式。
- `src/Adapters/QrCode.php`：导出时 `purpose=view_single`（查看单条）的配置整条跳过，报 warning `QR_VIEW_SINGLE_SKIPPED`。
- 新增 `tests/Market/MessageQrCodeTest.php`，4 个测试：
  - 三种格式的拆分和拼回。
  - grouped 格式带部门：导出清空、mirror 保留、安装后拼回 `m:7,8;f:rectifier`。
  - plain 格式回环。
  - 二维码只导出、只安装非 view_single 的配置。

**验证**
- 服务器 `/tmp/jdy2-mkt-MK/`，用完已删。
- W1 的 vendor 已经被清掉了，这次 `cp -a` 的是 `/tmp/jdy2-mkt-MA/market-service/vendor`（只读复制，同样是 PHPUnit 11.5）。
- php -l 通过。
- `tests/Market`：46 个测试、316 条断言，全部通过（原 42 个 + 新 4 个）。
- `tests/Unit`：24 个测试，全部通过。

**与要求的差异**
- 总控要求「部门转逻辑占位，与成员同样处理」。kit 没有部门的绑定机制（向导只绑角色），所以这次 `d:` 部门和 kit 里其他部门引用用同一口径：上架包清空并提示企业补上，mirror 无损保留。如果以后要做「部门占位 + 安装时绑定」，要和 MI 的安装向导一起加，需要的话由总控再排。

**需要 MI / MG 注意**
- MI 调 crontab list 时，带不带 `sendmanids_format=kit` 都能解析。
- addMessage 写回的是原格式串（plain / grouped / kit），MG 的写口三种都要认。
- 被跳过的 view_single 二维码，如果有打印模板通过 qrConfigId 引用它，那张打印模板导出时会报包外引用（error）。这时需要伙伴去掉那张打印模板里的引用。
