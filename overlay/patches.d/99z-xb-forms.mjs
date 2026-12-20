/**
 * 分文件补丁 · XB 表单数据安全（product/fix-handoff/XB-表单数据.md，对应 S05 / S06 报告）。幂等；排在 30、99y、99z-rich-text-safe 之后。
 *
 *   newcube/services/forms-service
 *     FormInstanceService.php               只读和流水号按最新定义判断；审批人改字段也过校验规则；审批人保存不回整单；
 *                                           审批快照按单据真实所属的系统同步；子表行和主表同一套规矩；回包不带库名
 *     FormDesignerDefinitionService.php     回包不带库名
 *     FormInstancesController.php           500 时不把内部错误原文带给浏览器
 *   newcube/services/workflow-service
 *     Runtime/ApprovalRuntimeService.php    任务列表按节点剪隐藏字段；还没轮到的加签人不在列表里；同步接口不回表单数据；
 *                                           查状态带参与关系；死锁重试
 *     Runtime/ApprovalFieldVisibility.php   没有字段对照表的老单子，按字段编号也剪
 *     ApprovalRuntimeController.php         查状态带上查看人；500 不带数据库语句
 */
export default function xbForms({ newcube, path, patch, patchReplaceAll }) {
  if (!newcube) return;
  const swap = (file, marker, search, replacement, expect = 1) =>
    patchReplaceAll({ file, marker, search, replacement, expect });
  const P = '\\App\\Jdy2\\InstanceWritePolicy';
  const R = '\\App\\Jdy2\\SubformRows';

  // ---------- forms-service ----------
  const fx = (p) => path.join(newcube, 'services/forms-service/app', p);
  const svc = fx('Domain/Forms/FormInstanceService.php');

  patch({
    file: svc,
    marker: 'jdy2-xb: shape',
    anchor: "    private function prepareWriteValues(array $fieldSchema, ?array $rootValues, ?array $subformValues, string $readonlyMode): array\n    {\n",
    insert: `        ${P}::assertShape($fieldSchema, $rootValues, $subformValues); // jdy2-xb: shape\n`,
  });
  // 新增
  swap(
    svc,
    'jdy2-xb: latest schema (store)',
    "            $definitionFieldSchema = $this->loadDefinitionFieldSchema($dbName, $systemId, (string) ($def->mongo_object_id ?? ''));\n",
    `            $definitionFieldSchema = ${P}::schema($companyId, $systemId, $columnId, $this->loadDefinitionFieldSchema($dbName, $systemId, (string) ($def->mongo_object_id ?? ''))); // jdy2-xb: latest schema (store)\n`,
  );
  patch({
    file: svc,
    marker: 'jdy2-xb: no client serial (store)',
    anchor: '            // 正式提交时服务端生成流水号（草稿不占号，避免空号）；客户端传值一律被覆盖。\n',
    before: true,
    insert: `            if ($readonlyMode !== 'none') { // jdy2-xb: no client serial (store)\n                $rootValues = ${P}::dropSerials($definitionFieldSchema, $rootValues);\n            }\n\n`,
  });
  swap(
    svc,
    'jdy2-xb: no database name (store)',
    "                'tenant_mysql' => $dbName,\n                'tenant_mongodb' => $dbName,\n",
    '                // jdy2-xb: no database name (store)\n',
  );
  swap(
    svc,
    'jdy2-xb: no flow data (store)',
    "                'approval' => $approvalRequired\n                    ? $this->tryStartApproval(\n",
    `                'approval' => ! $approvalRequired ? null : ${P}::withoutFlowData( // jdy2-xb: no flow data (store)\n                    $this->tryStartApproval(\n`,
  );
  swap(
    svc,
    'jdy2-xb: field map (store)',
    '                        $this->buildFieldMap($fieldSchema),\n                        $definitionId\n                    )\n                    : null,\n',
    '                        array_replace_recursive($this->buildFieldMap($fieldSchema), $this->buildFieldMap($definitionFieldSchema)), // jdy2-xb: field map (store)\n                        $definitionId\n                    )\n                ),\n',
  );
  // 子表行：和主表同一套规矩（RT2-N4）
  patch({
    file: svc,
    marker: 'jdy2-xb: subform rows (store)',
    anchor: "// jdy2-xb: latest schema (store)\n",
    insert: `            [$rootValues, $subformValues] = ${R}::create($companyId, $createdBy, $definitionFieldSchema, $rootValues, $subformValues, $readonlyMode === 'none'); // jdy2-xb: subform rows (store)\n`,
  });
  // 编辑
  swap(
    svc,
    'jdy2-xb: latest schema (update)',
    '            [$rootValues, $subformValues] = $this->prepareWriteValues(\n                $this->loadDefinitionFieldSchema($dbName, $systemId, $guardObjectId),\n',
    `            $jdy2Schema = ${P}::schema($companyId, (int) ($main['system_id'] ?? 0), (int) ($main['column_id'] ?? 0), $this->loadDefinitionFieldSchema($dbName, $systemId, $guardObjectId)); // jdy2-xb: latest schema (update)\n` +
      `            [$rootValues, $subformValues] = ${R}::update($companyId, $actorId, $jdy2Schema, $oldRootValues, // 子表行：和主表同一套规矩
                fn (): array => $this->loadSubformValuesForInstances($dbName, $ctx['linesColl'], [$ctx['instanceOid']])[strtolower($mongoInstanceId)] ?? [],
                $rootValues, $subformValues, $approverEdit ? array_values(array_map('strval', $grant['editable_field_ids'])) : null);\n` +
      '            [$rootValues, $subformValues] = $this->prepareWriteValues(\n                $jdy2Schema,\n',
  );
  swap(
    svc,
    'jdy2-xb: rules for approval grants',
    "                $approverEdit ? 'none' : 'update'\n            );\n",
    `                $approverEdit ? 'none' : 'update' // 审批人按授权裁，不按只读裁
            );
            $rootValues = ${P}::dropSerials($jdy2Schema, $rootValues);
            // jdy2-xb: rules for approval grants —— 凭审批任务或退回 / 撤回拿到写入权的人，多半不在数据范围里，规则中间件管不到
            if ($grant['mode'] !== self::EDIT_FREE) {
                \\App\\Jdy2Rules\\ApproverEditRules::assertAllowed($companyId, $main, $rootValues, $subformValues, $mongoInstanceId, $actorId, $access, $approverEdit);
            }
`,
  );
  // 审批人：子表用标识、名称当键时，上游按字段编号裁剪会把改动悄悄丢掉。先统一成编号，认不出的子表 422
  swap(
    svc,
    'jdy2-xb: approver subform keys',
    '            if ($approverEdit) {\n                [$rootValues, $subformValues] = $this->restrictToEditable(\n',
    `            if ($approverEdit) { // jdy2-xb: approver subform keys
                $subformValues = ${R}::keyed(${P}::schema($companyId, (int) ($main['system_id'] ?? 0), (int) ($main['column_id'] ?? 0),
                    $this->loadDefinitionFieldSchema($dbName, $systemId, (string) ($this->resolveDefinitionMongoObjectId($conn, $systemId, $definitionId) ?? ''))), $subformValues);
                [$rootValues, $subformValues] = $this->restrictToEditable(\n`,
  );
  // 只授权了子表某几列的审批人（页面上这种子表不能增删行）：行数和库里不同，原来悄悄按库里的行数存，现在 422
  swap(
    svc,
    'jdy2-xb: approver row count',
    '            if ($allowed === [] || $base === []) {\n                continue;\n            }\n',
    `            if ($allowed !== [] && count($rows) !== count($base)) { // jdy2-xb: approver row count
                throw new \\InvalidArgumentException('这张子表只授权了部分列，不能增加或删除行');
            }
            if ($allowed === [] || $base === []) { // 没授权的子表照旧不动
                continue;
            }
`,
  );
  // 表名按请求头里的系统号解析，审批侧一律认单据自己的系统号：请求头缺了或填错，原来会「数据改了、审批快照没改」
  swap(
    svc,
    'jdy2-xb: own system (sync)',
    `                    $sync = $this->workflowRuntime->syncFormData(
                        $companyId,
                        $actorId,
                        $systemId,
`,
    `                    $sync = $this->workflowRuntime->syncFormData(
                        $companyId,
                        $actorId,
                        (int) ($main['system_id'] ?? $systemId), // jdy2-xb: own system (sync)
`,
  );
  swap(
    svc,
    'jdy2-xb: own system (resubmit)',
    `                        ? $this->workflowRuntime->resubmitApproval(
                            $companyId,
                            (int) ($main['created_by'] ?? 0),
                            $systemId,
`,
    `                        ? $this->workflowRuntime->resubmitApproval(
                            $companyId,
                            (int) ($main['created_by'] ?? 0),
                            (int) ($main['system_id'] ?? $systemId), // jdy2-xb: own system (resubmit)
`,
  );
  swap(
    svc,
    'jdy2-xb: own system (start)',
    `                        : $this->tryStartApproval(
                            $companyId,
                            (int) ($main['created_by'] ?? 0),
                            $systemId,
`,
    `                        : $this->tryStartApproval(
                            $companyId,
                            (int) ($main['created_by'] ?? 0),
                            (int) ($main['system_id'] ?? $systemId), // jdy2-xb: own system (start)
`,
  );
  swap(
    svc,
    'jdy2-xb: own system (required)',
    `                $approvalRequired = $this->resolveApprovalRequired(
                    $conn,
                    $companyId,
                    $systemId,
`,
    `                $approvalRequired = $this->resolveApprovalRequired(
                    $conn,
                    $companyId,
                    (int) ($main['system_id'] ?? $systemId), // jdy2-xb: own system (required)
`,
  );
  // 字段对照表：审批配置用的是最新版的字段编号，页面却可能停在旧版；两版合起来，隐藏字段才都对得上
  swap(
    svc,
    'jdy2-xb: field map',
    '                $approvalFieldMap = $this->buildFieldMap($fieldSchema);\n',
    '                $approvalFieldMap = array_replace_recursive($this->buildFieldMap($fieldSchema), $this->buildFieldMap($jdy2Schema)); // jdy2-xb: field map\n',
  );
  swap(
    svc,
    'jdy2-xb: slim result',
    `                    'updated_at' => $detail['updated_at'] ?? null,
                ]
            );

            return $detail;
`,
    `                    'updated_at' => $detail['updated_at'] ?? null,
                ]
            );

            if ($approverEdit) { // jdy2-xb: slim result
                return ${P}::approverResult($detail);
            }
            if (array_key_exists('approval', $detail)) {
                $detail['approval'] = ${P}::withoutFlowData($detail['approval']);
            }

            return $detail;
`,
  );
  // 子表单行
  swap(
    svc,
    'jdy2-xb: line checks (add)',
    '            $values = $this->prepareSubformLineValues($conn, $dbName, $systemId, $definitionId, $subformFieldId, $values);\n',
    `            $jdy2Schema = ${P}::schema($companyId, (int) ($ctx['main']['system_id'] ?? 0), (int) ($ctx['main']['column_id'] ?? 0), $this->loadDefinitionFieldSchema($dbName, $systemId, (string) ($this->resolveDefinitionMongoObjectId($conn, $systemId, $definitionId) ?? ''))); // jdy2-xb: line checks (add)
            $filter['subform_field_id'] = $subformFieldId = ${P}::lineTarget($jdy2Schema, $subformFieldId, true);
            $values = ${R}::line($companyId, $createdBy, $jdy2Schema, is_array($ctx['main']['root_values'] ?? null) ? $ctx['main']['root_values'] : [], $subformFieldId, $values, null);
            $values = $this->prepareSubformLineValues($conn, $dbName, $systemId, $definitionId, $subformFieldId, $values); // 长度、数字\n`,
  );
  swap(
    svc,
    'jdy2-xb: line checks (update)',
    `                throw new \\RuntimeException('subform line not found');
            }

            $values = $this->prepareSubformLineValues(
`,
    `                throw new \\RuntimeException('subform line not found');
            }

            $jdy2Schema = ${P}::schema($companyId, (int) ($ctx['main']['system_id'] ?? 0), (int) ($ctx['main']['column_id'] ?? 0), $this->loadDefinitionFieldSchema($dbName, $systemId, (string) ($this->resolveDefinitionMongoObjectId($conn, $systemId, $definitionId) ?? ''))); // jdy2-xb: line checks (update)
            ${P}::lineTarget($jdy2Schema, (string) ($line['subform_field_id'] ?? ''), false);
            $values = ${R}::line($companyId, $actorId, $jdy2Schema, is_array($ctx['main']['root_values'] ?? null) ? $ctx['main']['root_values'] : [],
                (string) ($line['subform_field_id'] ?? ''), $values, is_array($line['values'] ?? null) ? $line['values'] : []);
            $values = $this->prepareSubformLineValues(
`,
  );
  swap(
    fx('Domain/Forms/FormDesignerDefinitionService.php'),
    'jdy2-xb: no database name (definition)',
    "                'tenant_mysql' => $dbName,\n                'tenant_mongodb' => $dbName,\n",
    '                // jdy2-xb: no database name (definition)\n',
  );
  const ctl = fx('Http/Controllers/FormInstancesController.php');
  for (const [m, n] of [['query failed', 3], ['update failed', 1], ['delete failed', 1], ['save subform line failed', 1], ['update subform line failed', 1], ['delete subform line failed', 1]]) {
    swap(
      ctl,
      `jdy2-xb: no internals (${m})`,
      `return response()->json(['message' => '${m}', 'error' => $e->getMessage()], 500);`,
      `report($e); return response()->json(['message' => '${m}'], 500); // jdy2-xb: no internals (${m})`,
      n,
    );
  }
  swap(
    ctl,
    'jdy2-xb: no internals (store)',
    "return response()->json(['code' => 'SAVE_FAILED', 'message' => __('common.save_failed'), 'error' => $e->getMessage()], 500);",
    "report($e); return response()->json(['code' => 'SAVE_FAILED', 'message' => __('common.save_failed')], 500); // jdy2-xb: no internals (store)",
  );

  // ---------- workflow-service ----------
  const wf = (p) => path.join(newcube, 'services/workflow-service/app', p);
  const rt = wf('Domain/Workflow/Runtime/ApprovalRuntimeService.php');
  patch({
    file: rt,
    marker: 'use \\App\\Jdy2\\ViewerScope;',
    anchor: '    private const LIST_LIMIT = 200;\n',
    insert: '\n    use \\App\\Jdy2\\ViewerScope; // jdy2-xb: viewer scope\n',
  });
  swap(
    rt,
    'jdy2-xb: task list columns',
    "                'i.form_data',\n                'i.flow_version_id',\n            ]);\n",
    `                'i.form_data',
                'i.flow_snapshot', // jdy2-xb: task list columns
                'i.field_map',
                'i.flow_version_id',
            ])
            ->where('t.status', '!=', 'queued'); // 还没轮到的加签人：详情打不开，列表里也不该有
`,
  );
  swap(
    rt,
    'jdy2-xb: task list values',
    "        return $q->limit(self::LIST_LIMIT)->get()->map(static function ($r) use ($systemId) {\n            $formData = json_decode((string) ($r->form_data ?? ''), true);\n",
    '        return $q->limit(self::LIST_LIMIT)->get()->map(function ($r) use ($systemId, $userId) {\n            $formData = $this->jdy2TaskFormData($r, $userId); // jdy2-xb: task list values\n',
  );
  swap(rt, 'jdy2-xb: sync without data (none)', "return ['changed' => 0, 'form_data' => $patched['data']];", "return ['changed' => 0]; // jdy2-xb: sync without data (none)");
  swap(
    rt,
    'jdy2-xb: sync without data (some)',
    "return ['changed' => count($patched['changes']), 'form_data' => $patched['data']];",
    "return ['changed' => count($patched['changes'])]; // jdy2-xb: sync without data (some)",
  );
  swap(
    rt,
    '$this->jdy2Transaction($conn, function () use (',
    'return DB::connection($conn)->transaction(function () use (',
    'return $this->jdy2Transaction($conn, function () use (',
    4,
  );
  swap(
    rt,
    'jdy2-xb: states viewer',
    'public function listStatesByForms(int $companyId, int $systemId, array $formInstanceIds): array',
    'public function listStatesByForms(int $companyId, int $systemId, array $formInstanceIds, int $viewerId = 0): array // jdy2-xb: states viewer',
  );
  swap(
    rt,
    'jdy2-xb: states closure',
    'function (string $conn) use ($systemId, $formInstanceIds): array {\n            $rows =',
    'function (string $conn) use ($systemId, $formInstanceIds, $viewerId): array { // jdy2-xb: states closure\n            $rows =',
  );
  swap(
    rt,
    'jdy2-xb: states participant',
    'return array_map(static function (object $r) use ($assigneesByInstance, $nodeNameByInstance): array {',
    'return $this->jdy2WithViewer($conn, $systemId, array_map(static function (object $r) use ($assigneesByInstance, $nodeNameByInstance): array { // jdy2-xb: states participant',
  );
  swap(
    rt,
    'jdy2-xb: states participant end',
    "                    'pending_assignee_ids' => $assigneesByInstance[$id] ?? [],\n                ];\n            }, $latest);\n",
    "                    'pending_assignee_ids' => $assigneesByInstance[$id] ?? [],\n                ];\n            }, $latest), $viewerId); // jdy2-xb: states participant end\n",
  );
  patch({
    file: wf('Domain/Workflow/Runtime/ApprovalFieldVisibility.php'),
    marker: 'jdy2-xb: strip by id',
    anchor: '            unset($subforms[$fieldId]);\n',
    insert: '            unset($formData[$fieldId]); // jdy2-xb: strip by id\n            $hiddenCodes[] = $fieldId;\n',
  });
  const rc = wf('Http/Controllers/ApprovalRuntimeController.php');
  swap(
    rc,
    'jdy2-xb: states viewer id',
    "$this->runtime->listStatesByForms($companyId, (int) $validated['system_id'], $ids),",
    "$this->runtime->listStatesByForms($companyId, (int) $validated['system_id'], $ids, (int) $request->headers->get('X-User-Id', 0)), // jdy2-xb: states viewer id",
  );
  swap(
    rc,
    'jdy2-xb: no internals (approval)',
    `            return response()->json([
                'message' => 'approval runtime operation failed',
                'error' => $msg,
            ], 500);`,
    `            // jdy2-xb: no internals (approval) —— 原文里有数据库语句，只进日志
            if ($e instanceof \\PDOException && preg_match('/deadlock|lock wait timeout/i', $msg) === 1) {
                return response()->json(['message' => '有人正在处理同一张单子，请刷新后再试'], 409);
            }

            return response()->json(['message' => 'approval runtime operation failed'], 500);`,
  );
}
