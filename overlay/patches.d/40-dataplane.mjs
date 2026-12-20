/**
 * D 包 · 文件 / 打印 / 数据工厂（oss-service、print-service、datafactory-service + 网关对应入口）的锚点补丁。
 * 由 overlay/patch-upstream.mjs 的分文件加载器加载（契约见 audit/00-修复计划.md 第 1 节）。
 *
 * 原则：能用 overlay 新增文件（Provider + 中间件 + Support 类）做的都不打锚点；
 * 这里只剩两类——注册 Provider 的那一行，和必须落在上游函数体里的调用点（每处只插一行调用，逻辑都在 Support 类里）。
 * marker 统一带 `jdy2-audit:` 前缀；锚点全部取自干净上游原文。
 *
 * 改动清单（「D 包动了上游哪里」的权威答案）：
 *   newcube/backend/bootstrap/providers.php                              +1 行：注册 Jdy2DataPlaneGuardServiceProvider
 *   newcube/backend/config/oss.php                                       +1 项：raw_token 不再有字面量缺省值（Z-039）
 *   —— oss-service ——
 *   bootstrap/providers.php                                              +1 行：注册 Jdy2OssGuardServiceProvider
 *   config/oss.php                                                       +1 项：raw_token 不再有字面量缺省值（Z-039）
 *   app/Domain/Oss/OssFileService.php                                    3 处：落盘扩展名归一并拒绝危险类型（Z-009）；
 *                                                                              存 finfo 识别的类型（Z-147）；合同附件落私有盘（Z-038）
 *   app/Http/Controllers/OssFilesController.php                          1 处：raw 非图片 / PDF 按附件下载 + nosniff（Z-147）
 *   —— print-service ——
 *   bootstrap/providers.php                                              +1 行：注册 Jdy2PrintGuardServiceProvider
 *   app/Domain/PrintTemplate/TemplateRenderService.php                   4 处：渲染入口、合并区域、多子表联接的规模上限（Z-086）
 *   —— datafactory-service ——
 *   bootstrap/providers.php                                              +1 行：注册 Jdy2DataFactoryGuardServiceProvider
 *   app/Services/Flow/FlowCanvasLoadService.php                          1 处：读画布缓存前先校验数据流归属（Z-020）
 *   app/Services/DataFactory/{FlowRunLogService,ExternalConnectionService,FlowScheduleService,FlowRunnerService}.php
 *   app/Services/Flow/{FlowCanvasSaveService,FlowPublishService}.php     共 8 处：「company_id 为空或等于当前企业」改严格等值（Z-081）
 *   app/Services/DataFactory/FlowRunLogService.php                       2 处：运行日志不再返回 error_stack（Z-004）
 *   app/Services/DataFactory/ExternalConnectionService.php               1 处：改主机 / 端口 / 用户名必须重输密码（Z-042）
 *   app/Services/DataFactory/DynamicMysqlConnection.php                  4 处：主机校验并按 IP 连接、charset 白名单、连接超时（Z-043、Z-149）
 *   app/Http/Controllers/ExternalConnectionController.php                5 处：连接失败文案归一（Z-043）
 *   app/Services/DataFactory/FlowScheduleService.php                     3 处：cron 校验、最小间隔、按表达式算下次时间（Z-085）
 *   app/Services/DataFactory/FlowRunnerService.php                       3 处：僵死运行记录自愈、运行心跳（Z-084）
 *   app/Services/Flow/{FlowCanvasSaveService,FlowPublishService}.php     各 1 处：判断「正在执行」前先自愈（Z-084）
 *   app/Services/Flow/CleanFormulaEvaluator.php                          3 处：公式长度 / 嵌套上限（Z-083）；NOW() 按业务时区（Z-113）
 *   app/Services/Flow/FilterSqlBuilder.php
 *   app/Services/DataFactory/Executors/FilterNodeExecutor.php            各 1 处：没人调用的 SQL 拼接补上反斜杠转义（Z-150）
 */
export default function ({ newcube, path, patch, patchReplaceAll }) {
  if (!newcube) return;

  const gw = (p) => path.join(newcube, 'backend', p);
  const oss = (p) => path.join(newcube, 'services/oss-service', p);
  const prt = (p) => path.join(newcube, 'services/print-service', p);
  const df = (p) => path.join(newcube, 'services/datafactory-service', p);

  const PROVIDER_ANCHOR = 'App\\Providers\\AppServiceProvider::class,';

  // ---------------------------------------------------------------- 网关 ----------------------------------------------------------------
  // 三个守卫中间件（Jdy2OssGuard / Jdy2DataFactoryGuard / Jdy2PrintGuard）都由这个 Provider 挂到 api 组，不改上游路由和控制器。
  patch({
    file: gw('bootstrap/providers.php'),
    marker: 'jdy2-audit: D dataplane guard',
    anchor: PROVIDER_ANCHOR,
    insert: '\n    App\\Providers\\Jdy2DataPlaneGuardServiceProvider::class, // jdy2-audit: D dataplane guard',
  });
  // Z-039：上游给 OSS_RAW_TOKEN 写了一个公开的字面量缺省值，服务器两边都没配，线上用的就是那个值。
  // 在数组末尾再写一次同名键（PHP 数组字面量里后写的生效），缺省改成空串；oss-service 侧「为空即拒绝」的判断上游已有。
  // 不用整行替换：那样要把上游的缺省值抄进本文件。
  patch({
    file: gw('config/oss.php'),
    marker: 'jdy2-audit: Z-039 no default raw token',
    anchor: '\n];',
    before: true,
    insert: "\n    // jdy2-audit: Z-039 no default raw token —— 覆盖上一行的字面量缺省值；没配 OSS_RAW_TOKEN 时取原文件一律被 oss-service 拒绝\n    'raw_token' => (string) env('OSS_RAW_TOKEN', ''),",
  });

  // ---------------------------------------------------------------- oss-service ----------------------------------------------------------------
  patch({
    file: oss('bootstrap/providers.php'),
    marker: 'jdy2-audit: D oss guard',
    anchor: PROVIDER_ANCHOR,
    insert: '\n    App\\Providers\\Jdy2OssGuardServiceProvider::class, // jdy2-audit: D oss guard',
  });
  patch({
    file: oss('config/oss.php'),
    marker: 'jdy2-audit: Z-039 no default raw token',
    anchor: "    'domain_driver_mapping' => [],",
    insert: "\n    // jdy2-audit: Z-039 no default raw token —— 覆盖上面的字面量缺省值；没配 OSS_RAW_TOKEN 时 raw 接口一律 403\n    'raw_token' => (string) env('OSS_RAW_TOKEN', ''),",
  });
  // Z-009：落盘文件名的扩展名原来直接取客户端文件名。改成归一后的（小写、只留字母数字），危险扩展名在这里再拒一次——
  // 中间件没挂上时这是最后一道。
  patchReplaceAll({
    file: oss('app/Domain/Oss/OssFileService.php'),
    marker: 'jdy2-audit: Z-009 safe extension',
    search: '$ext = $file->getClientOriginalExtension();',
    replacement: '$ext = \\App\\Support\\Jdy2OssUploadPolicy::safeExtension($file); // jdy2-audit: Z-009 safe extension',
    expect: 1,
  });
  // Z-147：存库的类型原来是客户端自报的，改存 finfo 按内容识别的。
  patchReplaceAll({
    file: oss('app/Domain/Oss/OssFileService.php'),
    marker: 'jdy2-audit: Z-147 detected mime',
    search: "'mime_type' => $file->getClientMimeType() ?? 'application/octet-stream',",
    replacement: "'mime_type' => \\App\\Support\\Jdy2OssUploadPolicy::detectMime($file), // jdy2-audit: Z-147 detected mime",
    expect: 1,
  });
  // Z-038（缓解）：合同附件、付款凭证和审批签名一样落不对外的 local 盘（上游只对签名这么做）。
  // 这两类本来就不返回永久地址，只能经 raw 接口读；已有的老文件按库里记的 bucket 读，不受影响。
  patchReplaceAll({
    file: oss('app/Domain/Oss/OssFileService.php'),
    marker: 'jdy2-audit: Z-038 private disk for contracts',
    search: "if ($driver !== 'object' && $this->isApprovalSignature($bizDomain)) {",
    replacement: "if ($driver !== 'object' && $this->hidesPermanentAccessUrl($bizDomain)) { // jdy2-audit: Z-038 private disk for contracts",
    expect: 1,
  });
  // Z-147：raw 接口原来一律 inline，类型又是客户端自报的。改成只有图片和 PDF 内联，其余按附件下载，并加 nosniff。
  patchReplaceAll({
    file: oss('app/Http/Controllers/OssFilesController.php'),
    marker: 'jdy2-audit: Z-147 raw disposition',
    search: "'Content-Disposition' => 'inline; filename=\"'.$filename.'\"',",
    replacement:
      "'Content-Disposition' => \\App\\Support\\Jdy2OssUploadPolicy::disposition($file['mime']).'; filename=\"'.$filename.'\"', // jdy2-audit: Z-147 raw disposition\n            'X-Content-Type-Options' => 'nosniff',",
    expect: 1,
  });

  // ---------------------------------------------------------------- print-service ----------------------------------------------------------------
  patch({
    file: prt('bootstrap/providers.php'),
    marker: 'jdy2-audit: D print guard',
    anchor: PROVIDER_ANCHOR,
    insert: '\n    App\\Providers\\Jdy2PrintGuardServiceProvider::class, // jdy2-audit: D print guard',
  });
  // Z-086：渲染入口——模板行列数、合并数量、每个子表的行数。导出接口接受请求体里的临时模板，所以必须在渲染时判。
  const render = prt('app/Domain/PrintTemplate/TemplateRenderService.php');
  patch({
    file: render,
    marker: 'jdy2-audit: Z-086 render limits',
    anchor: '$this->fieldMap = $this->buildFieldDefMap($fieldDefinitions);',
    insert: '\n        \\App\\Support\\Jdy2PrintLimits::assertTemplateAndInstance($templateData, $instanceData); // jdy2-audit: Z-086 render limits',
  });
  // Z-086：合并区域按「行跨度 × 列跨度」逐格循环，跨度和总面积要有上限。
  patch({
    file: render,
    marker: 'jdy2-audit: Z-086 merge span',
    anchor: 'foreach ($this->normalizeMerges($merges) as $m) {',
    insert: '\n            \\App\\Support\\Jdy2PrintLimits::assertMergeSpan($m); // jdy2-audit: Z-086 merge span',
  });
  // Z-086：多子表联接是笛卡尔积，每联接一张子表后、每产出一行后各判一次。
  patch({
    file: render,
    marker: 'jdy2-audit: Z-086 join combos',
    anchor: '$combinations = $next;',
    insert: '\n                \\App\\Support\\Jdy2PrintLimits::assertJoinSize(count($combinations)); // jdy2-audit: Z-086 join combos',
  });
  patch({
    file: render,
    marker: 'jdy2-audit: Z-086 join rows',
    anchor: '$result[] = $merged;',
    insert: '\n                \\App\\Support\\Jdy2PrintLimits::assertJoinSize(count($result)); // jdy2-audit: Z-086 join rows',
  });

  // ---------------------------------------------------------------- datafactory-service ----------------------------------------------------------------
  patch({
    file: df('bootstrap/providers.php'),
    marker: 'jdy2-audit: D datafactory guard',
    anchor: PROVIDER_ANCHOR,
    insert: '\n    App\\Providers\\Jdy2DataFactoryGuardServiceProvider::class, // jdy2-audit: D datafactory guard',
  });

  // Z-020：画布缓存键只有 flowId，企业和应用的校验写在缓存回调里，缓存命中时不执行——
  // A 企业的人打开过某个数据流后 5 分钟内，B 企业的人请求同一个 flowId 就拿到 A 的画布。先校验归属再读缓存。
  patch({
    file: df('app/Services/Flow/FlowCanvasLoadService.php'),
    marker: 'jdy2-audit: Z-020 check owner before cache',
    anchor: '        return $this->cache->rememberFlowCanvas($flowId, function () use ($appId, $flowId, $companyId) {',
    before: true,
    insert:
      '        // jdy2-audit: Z-020 check owner before cache —— 缓存键不含企业，命中缓存时回调里的归属校验不会执行\n' +
      '        if (CompanyScope::findFlow($appId, $flowId, $companyId) === null) {\n' +
      '            throw (new ModelNotFoundException)->setModel(DfFlow::class, [$flowId]);\n' +
      '        }\n\n',
  });

  // Z-081：company_id 是后加的列，上游多处用「为空或等于当前企业」的宽松条件，空值行对 app_id 相同的任何企业可见可改。
  // 服务器上这几张表的空值行都是 0（审计时已核对），统一改成严格等值。
  const LOOSE = "$w->whereNull('company_id')->orWhere('company_id', $companyId);";
  const STRICT = "$w->where('company_id', $companyId); // jdy2-audit: Z-081 strict company";
  for (const [file, expect] of [
    ['app/Services/DataFactory/FlowRunLogService.php', 2],
    ['app/Services/DataFactory/ExternalConnectionService.php', 2],
    ['app/Services/DataFactory/FlowScheduleService.php', 1],
    ['app/Services/DataFactory/FlowRunnerService.php', 1],
    ['app/Services/Flow/FlowCanvasSaveService.php', 1],
    ['app/Services/Flow/FlowPublishService.php', 1],
  ]) {
    patchReplaceAll({ file: df(file), marker: 'jdy2-audit: Z-081 strict company', search: LOOSE, replacement: STRICT, expect });
  }

  // Z-004：运行日志接口把异常堆栈（含服务端文件路径）回给租户。堆栈仍然落库，只是不再出接口。
  patchReplaceAll({
    file: df('app/Services/DataFactory/FlowRunLogService.php'),
    marker: 'jdy2-audit: Z-004 no stack (mongo)',
    search: "$base['error_stack'] = $mongoDetail['error_stack'] ?? null;",
    replacement: "$base['error_stack'] = null; // jdy2-audit: Z-004 no stack (mongo)",
    expect: 1,
  });
  patchReplaceAll({
    file: df('app/Services/DataFactory/FlowRunLogService.php'),
    marker: 'jdy2-audit: Z-004 no stack (mysql)',
    search: "$base['error_stack'] = $r->error_stack;",
    replacement: "$base['error_stack'] = null; // jdy2-audit: Z-004 no stack (mysql)",
    expect: 1,
  });

  // Z-042：改主机 / 端口 / 用户名时，上游会用库里存的旧密码去连新地址（把别人存的口令引到自己的服务器上）。
  patch({
    file: df('app/Services/DataFactory/ExternalConnectionService.php'),
    marker: 'jdy2-audit: Z-042 resubmit password',
    anchor: '        $probe = clone $row;',
    before: true,
    insert:
      '        \\App\\Support\\Jdy2ExternalDbGuard::assertPasswordResubmitted($row, $host, $port > 0 ? $port : 3306, $user, $passwordPlain); // jdy2-audit: Z-042 resubmit password\n\n',
  });

  // Z-043 / Z-149：所有动态连接都经过 configFromModel，在这里校验主机端口、清洗 charset / collation、加连接超时。
  const dyn = df('app/Services/DataFactory/DynamicMysqlConnection.php');
  patch({
    file: dyn,
    marker: 'jdy2-audit: Z-043 host guard',
    anchor: '$extra = is_array($conn->extra_json) ? $conn->extra_json : [];',
    insert:
      '\n        $extra = \\App\\Support\\Jdy2ExternalDbGuard::sanitizeExtra($extra); // jdy2-audit: Z-149 charset whitelist' +
      '\n        $jdy2Host = \\App\\Support\\Jdy2ExternalDbGuard::resolveAllowedHost((string) $conn->host, (int) ($conn->port ?: 3306)); // jdy2-audit: Z-043 host guard',
  });
  patchReplaceAll({
    file: dyn,
    marker: 'jdy2-audit: Z-043 pinned host',
    search: "'host' => (string) $conn->host,",
    replacement: "'host' => $jdy2Host, // jdy2-audit: Z-043 pinned host（校验过的地址，防 DNS 重绑定）",
    expect: 1,
  });
  patch({
    file: dyn,
    marker: 'jdy2-audit: Z-043 connect timeout',
    anchor: "'collation' => (string) ($extra['collation'] ?? 'utf8mb4_unicode_ci'),",
    insert: "\n            'options' => \\App\\Support\\Jdy2ExternalDbGuard::pdoOptions(), // jdy2-audit: Z-043 connect timeout",
  });
  patch({
    file: dyn,
    marker: 'jdy2-audit: Z-043 pdo timeout',
    anchor: "PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci',",
    insert: '\n                PDO::ATTR_TIMEOUT => \\App\\Support\\Jdy2ExternalDbGuard::connectTimeout(), // jdy2-audit: Z-043 pdo timeout',
  });
  // Z-043：PDO 报错原文（端口不通 / 口令错 / 库不存在各不相同）原样回前端，等于内网探测的回显。归一成一句，原文进日志。
  const connCtl = df('app/Http/Controllers/ExternalConnectionController.php');
  for (const [label, expect, tag] of [
    ['连接测试失败：', 3, 'test'],
    ['读取表列表失败：', 1, 'tables'],
    ['读取字段失败：', 1, 'fields'],
  ]) {
    patchReplaceAll({
      file: connCtl,
      marker: `jdy2-audit: Z-043 generic error (${tag})`,
      search: `'message' => '${label}'.$e->getMessage(),`,
      replacement: `'message' => '${label}'.\\App\\Support\\Jdy2ExternalDbGuard::publicError($e), // jdy2-audit: Z-043 generic error (${tag})`,
      expect,
    });
  }

  // Z-085：自定义 cron 上游不校验（只认「*/N 开头」，其它一律当每小时），也没有最小间隔。
  const sched = df('app/Services/DataFactory/FlowScheduleService.php');
  patch({
    file: sched,
    marker: 'jdy2-audit: Z-085 validate cron',
    anchor: "$cron = isset($validated['cron_expression']) ? trim((string) $validated['cron_expression']) : '';",
    insert: '\n        \\App\\Support\\Jdy2DataFactoryLimits::assertCronAllowed($preset, $cron); // jdy2-audit: Z-085 validate cron',
  });
  patchReplaceAll({
    file: sched,
    marker: 'jdy2-audit: Z-085 min interval',
    search: '$min = max(1, min(1440, (int) $m[1]));',
    replacement: '$min = max(\\App\\Support\\Jdy2DataFactoryLimits::minScheduleMinutes(), min(1440, (int) $m[1])); // jdy2-audit: Z-085 min interval',
    expect: 1,
  });
  patchReplaceAll({
    file: sched,
    marker: 'jdy2-audit: Z-085 real cron',
    search: '? $from->copy()->addHour()',
    replacement: '? \\App\\Support\\Jdy2DataFactoryLimits::nextCronRun($cron, $from) /* jdy2-audit: Z-085 real cron */',
    expect: 1,
  });

  // Z-084（缓解）：进程被杀后运行记录永远停在 running，这个数据流再也不能跑 / 保存 / 发布。
  // 三处「是否正在执行」的判断之前，先把心跳超时的记录置为失败；物化期间由 Provider 挂的监听喂心跳。
  const runner = df('app/Services/DataFactory/FlowRunnerService.php');
  patch({
    file: runner,
    marker: 'jdy2-audit: Z-084 heal stale runs',
    anchor: '    public function hasActiveRunForFlow(int $appId, int $flowId, ?int $companyId): bool\n    {',
    insert: '\n        \\App\\Support\\Jdy2FlowRunHealer::failStaleRuns($appId, $flowId); // jdy2-audit: Z-084 heal stale runs\n',
  });
  const MATERIALIZE = '            $mat = $this->materialize->materialize($appId, $flowId, $companyId);';
  patch({
    file: runner,
    marker: 'jdy2-audit: Z-084 heartbeat begin',
    anchor: MATERIALIZE,
    before: true,
    insert: '            \\App\\Support\\Jdy2FlowRunHealer::begin($run); // jdy2-audit: Z-084 heartbeat begin\n',
  });
  patch({
    file: runner,
    marker: 'jdy2-audit: Z-084 heartbeat end',
    anchor: MATERIALIZE,
    insert: '\n            \\App\\Support\\Jdy2FlowRunHealer::end(); // jdy2-audit: Z-084 heartbeat end',
  });
  patch({
    file: df('app/Services/Flow/FlowPublishService.php'),
    marker: 'jdy2-audit: Z-084 heal stale runs',
    anchor: '    private function hasActiveRun(int $appId, int $flowId, ?int $companyId): bool\n    {',
    insert: '\n        \\App\\Support\\Jdy2FlowRunHealer::failStaleRuns($appId, $flowId); // jdy2-audit: Z-084 heal stale runs\n',
  });
  patch({
    file: df('app/Services/Flow/FlowCanvasSaveService.php'),
    marker: 'jdy2-audit: Z-084 heal stale runs',
    anchor: '                $activeRun = DfFlowRun::query()',
    before: true,
    insert: '                \\App\\Support\\Jdy2FlowRunHealer::failStaleRuns($appId, $flowId); // jdy2-audit: Z-084 heal stale runs\n',
  });

  // Z-083：公式求值是手写递归下降，不限长度和嵌套深度。求值入口先判一次（同一个公式只判一次，不是每行都扫）。
  const formula = df('app/Services/Flow/CleanFormulaEvaluator.php');
  patch({
    file: formula,
    marker: 'jdy2-audit: Z-083 formula limits',
    anchor: '        $rt = strtolower(trim($resultType));',
    before: true,
    insert: '        \\App\\Support\\Jdy2DataFactoryLimits::assertFormulaWithinLimits($expr); // jdy2-audit: Z-083 formula limits\n',
  });
  // Z-113（缓解）：NOW() 原来取的是服务进程时区（UTC），比北京时间慢 8 小时；改按业务时区。
  patchReplaceAll({
    file: formula,
    marker: 'jdy2-audit: Z-113 business timezone',
    search: "return date('Y-m-d H:i:s');",
    replacement: 'return \\App\\Support\\Jdy2DataFactoryLimits::businessNow(); // jdy2-audit: Z-113 business timezone',
    expect: 2,
  });

  // Z-150：这两处按字符串拼 SQL 的代码目前没人调用（执行走内存实现），但只翻倍单引号、不处理反斜杠，
  // 哪天被启用就是注入。整段删除要动上百行上游代码，这里把转义补对；启用前仍应改绑定参数（见交接单）。
  for (const file of ['app/Services/Flow/FilterSqlBuilder.php', 'app/Services/DataFactory/Executors/FilterNodeExecutor.php']) {
    patchReplaceAll({
      file: df(file),
      marker: 'jdy2-audit: Z-150 escape backslash',
      search: 'return "\'".str_replace("\'", "\'\'", $s)."\'";',
      replacement: 'return "\'".str_replace([\'\\\\\', "\'"], [\'\\\\\\\\\', "\'\'"], $s)."\'"; // jdy2-audit: Z-150 escape backslash',
      expect: 1,
    });
  }
}
