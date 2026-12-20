/**
 * 分文件补丁 · C 包：表单与审批（forms-service / workflow-service + 网关的三个表单 / 审批控制器）。
 * 由 overlay/patch-upstream.mjs 末尾的加载器按文件名顺序执行，契约见 audit/00-修复计划.md 第 1 节。
 *
 * 动了上游哪里（其余都是 overlay 新增文件，由 apply-overlay.sh 的 rsync 叠进去）：
 *
 *   —— 网关 newcube/backend ——
 *   bootstrap/providers.php                                  +1 行：注册 Jdy2FormsGuardServiceProvider
 *                                                            （Z-018 / Z-021 / Z-022 / Z-080 的网关守卫都由它按路径挂到已有路由上，不改 routes/api.php）
 *   app/Http/Controllers/Api/V1/FormsEngineController.php    2 处：定义保存接受并转发可选的 base_definition_id（Z-117）
 *                                                            （Idempotency-Key 头和服务间口令由 A 包的 Jdy2GatewayGuardServiceProvider 统一带给下游，这里不管）
 *   app/Http/Controllers/Api/V1/ApprovalFlowEngineController.php
 *                                                            1 处：模板保存接受可选的 expected_updated_at（Z-186）
 *   app/Http/Controllers/Api/V1/ApprovalRuntimeEngineController.php
 *                                                            2 处：tasks/mine、instances/mine 接受可选的 page / per_page / omit_form_data（Z-130）
 *
 *   —— forms-service ——
 *   bootstrap/providers.php                                  +1 行：注册 Jdy2FormsGuardServiceProvider
 *   app/Domain/Forms/FormSerialNumberGenerator.php           3 处：日期段和重置周期按业务时区（Z-069）；计数表改成一条语句连唯一键一起建、
 *                                                                  取号改成一条 INSERT … ON DUPLICATE KEY UPDATE（Z-185）
 *   app/Infrastructure/Mongo/TenantMongoWriter.php           1 处：insertDocument 认调用方给的 _id（Z-088，先占索引行再写 Mongo 要用）
 *   app/Domain/Forms/FormInstanceService.php                 7 处：
 *       store()：主单改由 jdy2InsertMainDocument 写（先占 writing 索引行）；原来的索引行 insert 改成「转正」update；
 *                失败补偿多清子表行和占位索引行（Z-088，3 处，要么全打要么全不打）
 *       listInstances()：列表不显示 writing 的行（Z-088）
 *       claimInstanceVersion()：先用整型 version 做条件更新抢版本（Z-115）
 *       updateInstance()：每次保存 version + 1（Z-115）
 *       tryStartApproval() + 类末尾：启流确实没成时把单据退回草稿；追加 4 个 jdy2* 方法（Z-088、Z-022）
 *     这个文件上原有 docgen 的两处锚点（store 的参数表、prepareWriteValues 调用，在主脚本里），本文件的锚点都不落在那两段上。
 *
 *   —— workflow-service ——
 *   bootstrap/providers.php                                  +1 行：注册 Jdy2WorkflowGuardServiceProvider
 *   app/Domain/Workflow/ApprovalFlowService.php              1 处：启用版本时，被降为历史的那一版不再刷新 updated_at（第二轮 R3-06）
 *   app/Domain/Workflow/Runtime/ApprovalRuntimeService.php   3 处：建运行时表之前核对应用存在（Z-087）；启流按表单实例加命名锁、
 *                                                                  withTenant 结束时释放（Z-087 / Z-114）
 *     这个文件上原有「发起人可改字段」一处锚点（scopeToViewer，在主脚本里），本文件的锚点在 start() 和 withTenant()，不相干。
 *
 * marker 统一带 jdy2-audit: 前缀；锚点全部取自干净上游的原文。
 */

/** 文件里是否含有某段文本（按文件实际换行符比较，和主脚本 patch() 的做法一致） */
function has(fs, file, needle) {
  if (!fs.existsSync(file)) return false;
  const text = fs.readFileSync(file, 'utf8');
  return text.includes(text.includes('\r\n') ? needle.replace(/\n/g, '\r\n') : needle);
}

export default function forms_workflow(ctx) {
  const { newcube, path, fs, patch, patchReplaceAll } = ctx;
  if (!newcube) return;

  const providerAnchor = 'App\\Providers\\AppServiceProvider::class,';

  // ======================================================================
  // 网关
  // ======================================================================
  const gw = (p) => path.join(newcube, 'backend', p);

  patch({
    file: gw('bootstrap/providers.php'),
    marker: 'jdy2-audit: C forms guard (gateway)',
    anchor: providerAnchor,
    insert: '\n    App\\Providers\\Jdy2FormsGuardServiceProvider::class, // jdy2-audit: C forms guard (gateway)',
  });

  // Z-117：表单定义保存可以带 base_definition_id（打开设计器时读到的定义 id）。网关只负责放行并转发，
  // 比较在 forms-service（Jdy2DefinitionBaseGuard）；不带就和原来一样。
  const formsEngine = gw('app/Http/Controllers/Api/V1/FormsEngineController.php');
  patch({
    file: formsEngine,
    marker: 'jdy2-audit: Z-117 base definition (rule)',
    anchor: "            'schema' => 'required',\n            'form_key' => 'sometimes|nullable|string|max:64',\n",
    insert:
      "            'base_definition_id' => 'sometimes|nullable|integer|min:1', // jdy2-audit: Z-117 base definition (rule)\n",
  });
  patch({
    file: formsEngine,
    marker: 'jdy2-audit: Z-117 base definition (forward)',
    anchor:
      "        if (array_key_exists('form_key', $validated)) {\n" +
      "            $payload['form_key'] = $validated['form_key'];\n" +
      '        }\n',
    insert:
      '        // jdy2-audit: Z-117 base definition (forward)\n' +
      "        if (! empty($validated['base_definition_id'])) {\n" +
      "            $payload['base_definition_id'] = (int) $validated['base_definition_id'];\n" +
      '        }\n',
  });
  // Z-186：审批流模板保存可以带 expected_updated_at；比较在 workflow-service（Jdy2ApprovalFlowSaveGuard）。
  patch({
    file: gw('app/Http/Controllers/Api/V1/ApprovalFlowEngineController.php'),
    marker: 'jdy2-audit: Z-186 expected_updated_at (rule)',
    anchor: "            'id' => 'sometimes|nullable|integer|min:1',\n            'flow' => 'required|array',\n",
    insert:
      "            'expected_updated_at' => 'sometimes|nullable|string|max:64', // jdy2-audit: Z-186 expected_updated_at (rule)\n",
  });

  // Z-130：两个审批列表接口放行可选的分页参数和 omit_form_data；切页在 workflow-service（Jdy2ApprovalListGuard）。
  const approvalRuntime = gw('app/Http/Controllers/Api/V1/ApprovalRuntimeEngineController.php');
  const listRules = (tag) =>
    `            // jdy2-audit: Z-130 list paging (${tag})\n` +
    "            'page' => 'sometimes|integer|min:1',\n" +
    "            'per_page' => 'sometimes|integer|min:1|max:200',\n" +
    "            'omit_form_data' => 'sometimes|boolean',\n";
  patch({
    file: approvalRuntime,
    marker: 'jdy2-audit: Z-130 list paging (tasks)',
    anchor: "            'task_type' => 'sometimes|string|in:approve,cc,resubmit',\n",
    insert: listRules('tasks'),
  });
  patch({
    file: approvalRuntime,
    marker: 'jdy2-audit: Z-130 list paging (initiated)',
    anchor: "            'status' => 'sometimes|string|max:32',\n",
    insert: listRules('initiated'),
  });

  // ======================================================================
  // forms-service
  // ======================================================================
  const fs_ = (p) => path.join(newcube, 'services/forms-service', p);

  patch({
    file: fs_('bootstrap/providers.php'),
    marker: 'jdy2-audit: C forms guard (forms-service)',
    anchor: providerAnchor,
    insert: '\n    App\\Providers\\Jdy2FormsGuardServiceProvider::class, // jdy2-audit: C forms guard (forms-service)',
  });

  // ---- 流水号（Z-069、Z-185）----
  const serial = fs_('app/Domain/Forms/FormSerialNumberGenerator.php');
  // 日期段和重置周期原来用 now()，forms-service 的时区是 UTC：北京时间 0~8 点提交的单据编号里是前一天，
  // 「按日重置」到北京时间 8 点才归 1。改成显式用业务时区；不动 APP_TIMEZONE（那会改变已有 created_at 的含义）。
  patchReplaceAll({
    file: serial,
    marker: 'jdy2-audit: Z-069 business timezone',
    search: '        $now ??= now();\n',
    replacement: '        $now ??= now(\\App\\Jdy2\\SerialCounter::timezone()); // jdy2-audit: Z-069 business timezone\n',
    expect: 1,
  });
  // 建计数表原来是「hasTable → Schema::create」，而 Schema::create 是先 CREATE TABLE 再 ALTER 加唯一索引两条语句：
  // 并发时后到的请求要么因「表已存在」500，要么在唯一索引加上之前就取了号（之后唯一索引永远加不上、号永远重复）。
  // 改成一条 CREATE TABLE IF NOT EXISTS 连唯一键一起建（App\Jdy2\SerialCounter::ensureTable），上游那个方法不再被调用。
  patchReplaceAll({
    file: serial,
    marker: 'jdy2-audit: Z-185 sequence table race',
    search: '        $this->ensureSequenceTable($conn, $seqTable);\n',
    replacement:
      '        \\App\\Jdy2\\SerialCounter::ensureTable($conn, $seqTable); // jdy2-audit: Z-185 sequence table race\n',
    expect: 1,
  });
  // 取号改成一条语句（原因见 App\Jdy2\SerialCounter 的类注释）。插在方法体最前面直接返回，
  // 上游原来的事务写法留在后面不再执行——这样只需要一个插入点，上游改了那段写法也不影响这里。
  patch({
    file: serial,
    marker: 'jdy2-audit: Z-185 atomic counter',
    anchor:
      '        return DB::connection($conn)->transaction(function () use (\n' +
      '            $conn,\n' +
      '            $seqTable,\n',
    before: true,
    insert:
      '        // jdy2-audit: Z-185 atomic counter —— 一条 INSERT … ON DUPLICATE KEY UPDATE 取号；下面上游原来的写法不再执行\n' +
      '        return \\App\\Jdy2\\SerialCounter::next($conn, $seqTable, $systemId, $columnId, $fieldCode, $ruleId, $periodKey, $initialValue);\n' +
      '\n',
  });

  // ---- 双写顺序（Z-088）----
  // insertDocument 原来总是自己新建 _id。「先在 MySQL 占索引行、再写 Mongo」需要事先知道 _id，所以让它认调用方给的。
  patchReplaceAll({
    file: fs_('app/Infrastructure/Mongo/TenantMongoWriter.php'),
    marker: 'jdy2-audit: Z-088 caller-supplied id',
    search: "        $oid = new ObjectId;\n        $document['_id'] = $oid;\n",
    replacement:
      '        // jdy2-audit: Z-088 caller-supplied id —— 调用方可以事先定好 _id（先占 MySQL 索引行再写 Mongo 时要用）\n' +
      "        $oid = ($document['_id'] ?? null) instanceof ObjectId ? $document['_id'] : new ObjectId;\n" +
      "        $document['_id'] = $oid;\n",
    expect: 1,
  });

  const instanceService = fs_('app/Domain/Forms/FormInstanceService.php');

  // store() 的三处是一组：主单改由 jdy2InsertMainDocument 写（它先占一条 writing 的索引行），
  // 原来的索引行 insert 相应改成把那一行转正，失败补偿多清两样。只打上一部分会出现两条索引行或者永远 writing，
  // 所以先看三处锚点（或三处 marker）是不是都在，不齐就只报错、一处都不动。
  const storeGroup = [
    {
      marker: 'jdy2-audit: Z-088 index row first',
      search: '$mongoInstanceId = $this->mongoWriter->insertDocument($dbName, $instancesColl, [\n',
      replacement:
        '$mongoInstanceId = $this->jdy2InsertMainDocument($conn, $indexTable, $dbName, $instancesColl, [ // jdy2-audit: Z-088 index row first\n',
    },
    {
      marker: 'jdy2-audit: Z-088 finalize index row',
      search:
        '                DB::connection($conn)->table($indexTable)->insert([\n' +
        "                    'definition_id' => $definitionId,\n" +
        "                    'mongo_instance_id' => $mongoInstanceId,\n" +
        "                    'system_id' => $systemId,\n" +
        "                    'column_id' => $columnId,\n" +
        "                    'status' => $status,\n" +
        "                    'created_by' => $createdBy,\n" +
        "                    'created_at' => $savedAt,\n" +
        "                    'updated_at' => $savedAt,\n" +
        '                ]);\n',
      replacement:
        '                // jdy2-audit: Z-088 finalize index row —— 索引行在写 Mongo 之前已经以 writing 占好，这里把它转正\n' +
        '                DB::connection($conn)->table($indexTable)\n' +
        "                    ->where('mongo_instance_id', $mongoInstanceId)\n" +
        "                    ->where('status', \\App\\Jdy2\\InstanceWriteState::WRITING)\n" +
        '                    ->update([\n' +
        "                        'status' => $status,\n" +
        "                        'created_at' => $savedAt,\n" +
        "                        'updated_at' => $savedAt,\n" +
        '                    ]);\n',
    },
    {
      marker: 'jdy2-audit: Z-088 cleanup failed store',
      search: '                $this->mongoWriter->deleteById($dbName, $mongoInstanceId, $instancesColl);\n',
      replacement:
        '                $this->mongoWriter->deleteById($dbName, $mongoInstanceId, $instancesColl);\n' +
        '                $this->jdy2CleanupFailedStore($conn, $indexTable, $dbName, $linesColl, $mongoInstanceId); // jdy2-audit: Z-088 cleanup failed store\n',
    },
  ];
  const storeApplied = storeGroup.every((p) => has(fs, instanceService, p.marker));
  // 第三处的 replacement 里保留了原句，所以「原句还在」不能说明没打过，要结合 marker 看
  const storeClean = storeGroup.every((p) => !has(fs, instanceService, p.marker) && has(fs, instanceService, p.search));
  if (storeApplied) {
    // 已打过：三处各交给 patch() 记一次「已打过」（marker 在，不会改文件）。
    // 要记三次而不是一次：第一遍这一组算 3 处「新打」，第二遍也得是 3 处「已打过」，两遍的总数才对得上。
    for (const p of storeGroup) {
      patch({ file: instanceService, marker: p.marker, anchor: p.search, insert: '' });
    }
  } else if (storeClean) {
    for (const p of storeGroup.slice(0, 2)) {
      patchReplaceAll({ file: instanceService, marker: p.marker, search: p.search, replacement: p.replacement, expect: 1 });
    }
    // 第三处用「在原句后面插入」来打，原句本身不动
    patch({
      file: instanceService,
      marker: storeGroup[2].marker,
      anchor: storeGroup[2].search,
      insert: storeGroup[2].replacement.slice(storeGroup[2].search.length),
    });
  } else {
    // 不齐：点名第一处缺的锚点，让主脚本按「找不到锚点」记失败；其余两处不动
    const missing = storeGroup.find((p) => !has(fs, instanceService, p.marker) && !has(fs, instanceService, p.search)) || storeGroup[0];
    patch({
      file: instanceService,
      marker: 'jdy2-audit: Z-088 store group (all three or none)',
      anchor: missing.search + '/* jdy2-audit: store() 的三处补丁锚点不齐（上游改了这一段，或只打上了一部分），需要人工看一眼 */',
      insert: '',
    });
  }

  // 列表（按索引表分页的那个）不显示 writing 的行：它们要么马上转正，要么是写到一半的残留，等对账命令收拾。
  patch({
    file: instanceService,
    marker: 'jdy2-audit: Z-088 hide half-written rows',
    anchor:
      "                ->where('status', '!=', self::STATUS_DELETED);\n" +
      '            $this->applyCreatedByAccessFilter($base, $access);\n',
    insert:
      "            $base->where('status', '!=', \\App\\Jdy2\\InstanceWriteState::WRITING); // jdy2-audit: Z-088 hide half-written rows\n",
  });

  // ---- 乐观锁（Z-115）----
  // 原来只比 updated_at（到秒），两个请求同一秒内都能通过。先用整型 version 做条件更新；
  // 版本列不可用（加不上）时返回 null，落回下面上游原来的做法。
  patch({
    file: instanceService,
    marker: 'jdy2-audit: Z-115 version claim',
    anchor:
      '        $affected = DB::connection($conn)->table($indexTable)\n' +
      "            ->where('id', (int) $idx->id)\n" +
      "            ->where('updated_at', $current)\n",
    before: true,
    insert:
      '        // jdy2-audit: Z-115 version claim —— 用整型 version 抢版本（updated_at 只到秒，同一秒内分不出先后）\n' +
      '        $jdy2Claim = \\App\\Jdy2\\InstanceWriteState::claimVersion($conn, $indexTable, $idx);\n' +
      '        if ($jdy2Claim === true) {\n' +
      '            return;\n' +
      '        }\n' +
      '        if ($jdy2Claim === false) {\n' +
      '            throw new \\RuntimeException(self::ERR_INSTANCE_STALE);\n' +
      '        }\n' +
      '\n',
  });
  // 不带 expected_updated_at 的保存也要让 version 前进，否则带了的那个请求看不出数据被它改过。
  patch({
    file: instanceService,
    marker: 'jdy2-audit: Z-115 version bump',
    anchor: "            $mysqlUpdate = ['updated_at' => now()];\n",
    insert:
      '            // jdy2-audit: Z-115 version bump —— 版本列存在时每次保存 + 1（列是抢版本时按需加的）\n' +
      "            if (property_exists($ctx['idx'], 'version')) {\n" +
      "                $mysqlUpdate['version'] = DB::raw('`version` + 1');\n" +
      '            }\n',
  });

  // ---- 启流失败退回草稿（Z-088）+ 类末尾追加方法（Z-088、Z-022）----
  // tryStartApproval 是类的最后一个方法：把它的 return 包一层，并在类结束前追加四个 jdy2* 方法。
  // 整段作为一次替换，不会出现「包了一半」。
  patchReplaceAll({
    file: instanceService,
    marker: 'jdy2-audit: Z-088 revert on start failure',
    search:
      '        return $this->workflowRuntime->startApproval(\n' +
      '            $companyId,\n' +
      '            $userId > 0 ? $userId : 0,\n' +
      '            $systemId,\n' +
      '            $columnId,\n' +
      '            $formInstanceId,\n' +
      '            $formData,\n' +
      '            $fieldMap,\n' +
      '            $formDefinitionId\n' +
      '        );\n' +
      '    }\n' +
      '}\n',
    replacement:
      '        // jdy2-audit: Z-088 revert on start failure —— 启流确实没成时把单据退回草稿，见 jdy2AfterApprovalStart\n' +
      '        return $this->jdy2AfterApprovalStart($companyId, $systemId, $formInstanceId, $this->workflowRuntime->startApproval(\n' +
      '            $companyId,\n' +
      '            $userId > 0 ? $userId : 0,\n' +
      '            $systemId,\n' +
      '            $columnId,\n' +
      '            $formInstanceId,\n' +
      '            $formData,\n' +
      '            $fieldMap,\n' +
      '            $formDefinitionId\n' +
      '        ));\n' +
      '    }\n' +
      APPENDED_METHODS +
      '}\n',
    expect: 1,
  });

  // ======================================================================
  // workflow-service
  // ======================================================================
  const wf = (p) => path.join(newcube, 'services/workflow-service', p);

  patch({
    file: wf('bootstrap/providers.php'),
    marker: 'jdy2-audit: C workflow guard',
    anchor: providerAnchor,
    insert: '\n    App\\Providers\\Jdy2WorkflowGuardServiceProvider::class, // jdy2-audit: C workflow guard',
  });

  // 第二轮复核 R3-06：启用某个版本时，上游把「原启用版本降为历史」那一行的 updated_at 也刷新了。
  // Z-186 的保存校验比的正是 updated_at：用户正在编辑的原启用版本只是状态变了、内容没人动过，
  // 随后保存却被判成「已被他人修改」409。降级只改状态，不再碰 updated_at（它在别处只用于展示）。
  patchReplaceAll({
    file: wf('app/Domain/Workflow/ApprovalFlowService.php'),
    marker: 'jdy2-audit: R3-06 demote keeps updated_at',
    search: "                    ->update(['status' => self::STATUS_HISTORY, 'updated_at' => now()]);\n",
    replacement:
      "                    ->update(['status' => self::STATUS_HISTORY]); // jdy2-audit: R3-06 demote keeps updated_at\n",
    expect: 1,
  });

  const runtime = wf('app/Domain/Workflow/Runtime/ApprovalRuntimeService.php');
  // Z-087：运行时每个接口都会「表不存在就建四张 system_<id>_approval_* 表」，system_id 来自请求。建表之前先核对应用存在。
  patch({
    file: runtime,
    marker: 'jdy2-audit: Z-087 system exists',
    anchor: '            ApprovalRuntimeSchema::ensureAll($conn, $systemId);\n\n            return $fn($conn);\n',
    before: true,
    insert: '            \\App\\Jdy2\\RuntimeGuard::assertSystemExists($conn, $systemId); // jdy2-audit: Z-087 system exists\n',
  });
  // Z-087 / Z-114：启流是「先查有没有在办的 → 没有就插入」，中间没有锁。按表单实例加 MySQL 命名锁，
  // 第二个请求等第一个结束后会查到已有实例并直接返回它。
  patch({
    file: runtime,
    marker: 'jdy2-audit: Z-087 start lock',
    anchor:
      '            $existing = DB::connection($conn)->table(ApprovalRuntimeSchema::instancesTable($systemId))\n' +
      "                ->where('form_instance_id', $formInstanceId)\n" +
      "                ->where('status', 'running')\n",
    before: true,
    insert: '            \\App\\Jdy2\\RuntimeGuard::lockStart($conn, $systemId, $formInstanceId); // jdy2-audit: Z-087 start lock\n',
  });
  // 锁加在租户连接上；withTenant 收尾时显式释放（没拿过锁时这一行什么都不做）。
  patch({
    file: runtime,
    marker: 'jdy2-audit: Z-087 release start lock',
    anchor: '            return $fn($conn);\n        } finally {\n',
    insert: '            \\App\\Jdy2\\RuntimeGuard::releaseLocks($conn); // jdy2-audit: Z-087 release start lock\n',
  });
}

/**
 * 追加到 FormInstanceService 类末尾的方法（PHP 源码）。放在类里是因为要用它的私有方法和注入的依赖；
 * 逻辑尽量薄，能放到 App\Jdy2\* 新文件里的都放过去了。
 */
const APPENDED_METHODS = String.raw`
    // ------------------------------------------------------------------
    // 以下方法由 jdy2 overlay 追加（patches.d/30-forms-workflow.mjs，审计 Z-088、Z-022），不是上游代码
    // ------------------------------------------------------------------

    /**
     * 写主单：先在 MySQL 索引表占一行 status=writing，再写 Mongo。
     *
     * 原来的顺序是 Mongo 主单 → 子表行 → MySQL 索引行。进程在中间被杀，就留下「Mongo 里有、索引里没有」的单子，
     * 按字段查询的列表里看得见、点开却报不存在，也没有地方能把它找出来。先占索引行之后，中途断了留下的是一条
     * writing 的索引行，对账命令（jdy2:forms-reconcile）按它就能找到并收拾。store() 里原来的索引行 insert 相应改成了转正。
     *
     * @param  array<string, mixed>  $document
     */
    private function jdy2InsertMainDocument(string $conn, string $indexTable, string $dbName, string $instancesColl, array $document): string
    {
        $oid = new ObjectId;
        $hex = (string) $oid;
        $now = now();

        DB::connection($conn)->table($indexTable)->insert([
            'definition_id' => (int) ($document['definition_id'] ?? 0),
            'mongo_instance_id' => $hex,
            'system_id' => (int) ($document['system_id'] ?? 0),
            'column_id' => (int) ($document['column_id'] ?? 0),
            'status' => \App\Jdy2\InstanceWriteState::WRITING,
            'created_by' => (int) ($document['created_by'] ?? 0),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        try {
            $written = $this->mongoWriter->insertDocument($dbName, $instancesColl, ['_id' => $oid] + $document);
        } catch (\Throwable $e) {
            // 主单没写进去：把刚占的索引行撤掉，不留残留
            try {
                DB::connection($conn)->table($indexTable)
                    ->where('mongo_instance_id', $hex)
                    ->where('status', \App\Jdy2\InstanceWriteState::WRITING)
                    ->delete();
            } catch (\Throwable) {
                // 撤不掉就留给对账命令
            }

            throw $e;
        }

        if ($written !== $hex) {
            // TenantMongoWriter 上「认调用方给的 _id」那处补丁没打上时会走到这里：以实际写入的 id 为准，把占位行改过去
            DB::connection($conn)->table($indexTable)
                ->where('mongo_instance_id', $hex)
                ->where('status', \App\Jdy2\InstanceWriteState::WRITING)
                ->update(['mongo_instance_id' => $written]);
        }

        return $written;
    }

    /**
     * 建单中途失败时的补偿：上游只删主单，这里再清掉已经写进去的子表行和占位的索引行。
     * 每一步都各自吞掉异常——补偿失败不能盖住原来的错误，清不掉的留给对账命令。
     */
    private function jdy2CleanupFailedStore(string $conn, string $indexTable, string $dbName, string $linesColl, string $mongoInstanceId): void
    {
        try {
            $this->mongoWriter->deleteManyByFilter($dbName, $linesColl, ['instance_id' => new ObjectId($mongoInstanceId)]);
        } catch (\Throwable) {
        }

        try {
            DB::connection($conn)->table($indexTable)
                ->where('mongo_instance_id', $mongoInstanceId)
                ->where('status', \App\Jdy2\InstanceWriteState::WRITING)
                ->delete();
        } catch (\Throwable) {
        }
    }

    /**
     * 启流没成时把单据退回草稿。
     *
     * 原来启流失败不回滚表单：单据是「已提交」，却没有审批实例，不在任何人的待办里，也没有补发起的入口。
     * 退回草稿后提交人可以再点一次提交，重新启流。
     *
     * 只在「确认审批那边确实没有在办实例」时才退：启流请求超时的时候，审批实例可能其实已经建好了，
     * 这时把单据退回草稿会变成「草稿却在审批中」，比原来更糟。问不到审批服务就保持原状，
     * 由对账命令事后报告。
     *
     * @param  array<string, mixed>  $result  WorkflowRuntimeClient::startApproval 的返回
     * @return array<string, mixed>
     */
    private function jdy2AfterApprovalStart(int $companyId, int $systemId, string $formInstanceId, array $result): array
    {
        $failed = ($result['ok'] ?? true) === false || ! empty($result['skipped']);
        if (! $failed) {
            return $result;
        }

        $result['reverted_to_draft'] = false;
        try {
            $state = $this->workflowRuntime->instanceState($companyId, $systemId, $formInstanceId);
            // status 为 null：这张单从来没有审批实例；revoked：最近一条已撤回（撤回后重新提交又没启成）
            $noneRunning = ($state['ok'] ?? false) === true
                && (($state['status'] ?? null) === null || ($state['status'] ?? null) === 'revoked');
            if (! $noneRunning) {
                return $result;
            }

            $conn = TenantConnectionManager::MYSQL_CONNECTION;
            $dbName = $this->connections->tenantMysqlDatabaseName($companyId);
            $this->mongoWriter->updateById($dbName, $this->instancesColl($systemId), $formInstanceId, ['status' => 'draft']);
            DB::connection($conn)->table($this->indexTable($systemId))
                ->where('mongo_instance_id', $formInstanceId)
                ->where('status', 'submitted')
                ->update(['status' => 'draft', 'updated_at' => now()]);

            $result['reverted_to_draft'] = true;
            $result['message'] = '审批没有发起成功，单据已退回草稿，请稍后重新提交';
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('forms.revert_to_draft_failed', [
                'company_id' => $companyId,
                'system_id' => $systemId,
                'form_instance_id' => $formInstanceId,
                'error' => $e->getMessage(),
            ]);
        }

        return $result;
    }

    /**
     * 这张单据交给审批流的真实数据（网关的公开启流入口用，见 Jdy2InternalFormsController）。
     *
     * 公开启流入口原来让调用方自己说「发起人是谁、表单填了什么」。现在由这里按库里的数据组装，
     * 组装办法和 updateInstance() 重新提交时完全一样（buildApprovalFormData + buildFieldMap）。
     *
     * @return array{definition_id: int, status: string, created_by: int, form_data: array<string, mixed>, field_map: array<string, mixed>}
     */
    public function jdy2ApprovalStartPayload(int $companyId, int $systemId, int $columnId, string $mongoInstanceId): array
    {
        if (! config('tenant.enabled')) {
            throw new \RuntimeException('tenant mode disabled for this service');
        }
        if ($companyId <= 0 || $systemId <= 0 || $columnId <= 0) {
            throw new \InvalidArgumentException('company_id, system_id and column_id are required');
        }
        if (strlen($mongoInstanceId) !== 24 || ! ctype_xdigit($mongoInstanceId)) {
            throw new \InvalidArgumentException('mongo_instance_id must be a 24-char hex ObjectId');
        }

        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $dbName = $this->connections->tenantMysqlDatabaseName($companyId);

        $this->connections->configureMysql($companyId);
        try {
            $idx = DB::connection($conn)->table($this->indexTable($systemId))
                ->where('system_id', $systemId)
                ->where('column_id', $columnId)
                ->where('mongo_instance_id', $mongoInstanceId)
                ->first();
        } finally {
            DB::purge($conn);
        }
        if ($idx === null
            || in_array((string) ($idx->status ?? ''), [self::STATUS_DELETED, \App\Jdy2\InstanceWriteState::WRITING], true)) {
            throw new \RuntimeException('instance not found');
        }
        $definitionId = (int) ($idx->definition_id ?? 0);

        // getInstanceDetail 自己会配置并释放租户连接
        $detail = $this->getInstanceDetail($companyId, $definitionId, $mongoInstanceId, $systemId);

        $this->connections->configureMysql($companyId);
        try {
            $mongoObjectId = (string) ($this->resolveDefinitionMongoObjectId($conn, $systemId, $definitionId) ?? '');
            $fieldSchema = $this->loadDefinitionFieldSchema($dbName, $systemId, $mongoObjectId);
        } finally {
            DB::purge($conn);
        }

        return [
            'definition_id' => $definitionId,
            'status' => (string) ($detail['status'] ?? ''),
            'created_by' => (int) ($detail['created_by'] ?? 0),
            'form_data' => $this->buildApprovalFormData(
                is_array($detail['root_values'] ?? null) ? $detail['root_values'] : [],
                is_array($detail['subform_values'] ?? null) ? $detail['subform_values'] : [],
                $fieldSchema
            ),
            'field_map' => $this->buildFieldMap($fieldSchema),
        ];
    }
`;
