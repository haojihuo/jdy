/**
 * 分文件补丁 · XI 公式服务端核对（product/fix-handoff/XI-公式核对.md，对应 S05-02）。幂等；排在 99z-xb-forms 之后。
 *
 *   forms-service    FormInstanceService：新增、编辑、子表单行写入前核对公式；启流、重新提交、审批同步时附上条件该用的值
 *   workflow-service ApprovalFormValues / ConditionEvaluator：条件用核对过的值，核对不了的不放行；同步接口收下新值
 *
 * 开关在 forms-service 的 JDY2_FORMULA_CHECK（off / log / enforce），不是 enforce 时审批那边完全不变。
 */
export default function xiFormulaCheck({ newcube, path, patch, patchReplaceAll }) {
  if (!newcube) return;
  const swap = (file, marker, search, replacement) => patchReplaceAll({ file, marker, search, replacement, expect: 1 });
  const G = '\\App\\Jdy2Formula\\FormulaGate';
  const svc = path.join(newcube, 'services/forms-service/app/Domain/Forms/FormInstanceService.php');

  // 新增：在剔除流水号之后、生成流水号之前（页面上算的时候流水号也是空的）
  patch({
    file: svc,
    marker: 'jdy2-xi: formula check (store)',
    anchor: '            // 正式提交时服务端生成流水号（草稿不占号，避免空号）；客户端传值一律被覆盖。\n',
    before: true,
    insert: `            // jdy2-xi: formula check (store)\n            [$rootValues, $subformValues] = ${G}::create($companyId, $definitionFieldSchema, $rootValues, $subformValues,\n                ['system' => $systemId, 'column' => $columnId, 'user' => $createdBy, 'trusted' => $readonlyMode === 'none', 'submit' => $status === 'submitted'],\n                fn (): array => $this->loadDefinitionFieldSchema($dbName, $systemId, (string) ($def->mongo_object_id ?? '')));\n\n`,
  });
  swap(
    svc,
    'jdy2-xi: formula values (start)',
    '                        array_replace_recursive($this->buildFieldMap($fieldSchema), $this->buildFieldMap($definitionFieldSchema)), // jdy2-xb: field map (store)\n',
    `                        $readonlyMode === 'none' ? array_replace_recursive($this->buildFieldMap($fieldSchema), $this->buildFieldMap($definitionFieldSchema)) // jdy2-xi: formula values (start)\n                            : ${G}::fieldMap($companyId, array_replace_recursive($this->buildFieldMap($fieldSchema), $this->buildFieldMap($definitionFieldSchema)), $definitionFieldSchema, $rootValues, $subformValues), // jdy2-xb: field map (store)\n`,
  );

  // 编辑：在剔除流水号之后、审批人的规则检查之前
  patch({
    file: svc,
    marker: 'jdy2-xi: formula check (update)',
    anchor: '            // jdy2-xb: rules for approval grants',
    before: true,
    insert: `            // jdy2-xi: formula check (update)\n            [$rootValues, $subformValues] = ${G}::update($companyId, $jdy2Schema, $oldRootValues,\n                fn (): array => $this->loadSubformValuesForInstances($dbName, $ctx['linesColl'], [$ctx['instanceOid']])[strtolower($mongoInstanceId)] ?? [],\n                $rootValues, $subformValues,\n                ['system' => (int) ($main['system_id'] ?? 0), 'column' => (int) ($main['column_id'] ?? 0), 'user' => $actorId, 'instance' => $mongoInstanceId,\n                    'approver' => $approverEdit, 'submit' => $submitMode === 'submit',\n                    'draft' => $submitMode === 'draft' || (($submitMode === null || $submitMode === '') && $previousStatusForPush === 'draft')],\n                $approverEdit ? $grant['hidden_field_ids'] : [],\n                fn (): array => $this->loadDefinitionFieldSchema($dbName, $systemId, $guardObjectId));\n`,
  });
  patch({
    file: svc,
    marker: 'jdy2-xi: formula values (update)',
    anchor: '                $approvalFieldMap = array_replace_recursive($this->buildFieldMap($fieldSchema), $this->buildFieldMap($jdy2Schema)); // jdy2-xb: field map\n',
    insert: `                // jdy2-xi: formula values (update)\n                if ($approverEdit) {\n                    $approvalFormData = ${G}::syncData($companyId, $approvalFormData, $jdy2Schema, $finalRoot, $finalSubforms);\n                } else {\n                    $approvalFieldMap = ${G}::fieldMap($companyId, $approvalFieldMap, $jdy2Schema, $finalRoot, $finalSubforms);\n                }\n`,
  });

  // 单独新增 / 修改一行子表
  const line = (kind, anchor, sub, stored, user) =>
    patch({
      file: svc,
      marker: `jdy2-xi: formula check (line ${kind})`,
      anchor,
      insert: `            $values = ${G}::line($companyId, $jdy2Schema, is_array($ctx['main']['root_values'] ?? null) ? $ctx['main']['root_values'] : [], ${sub}, $values, ${stored}, // jdy2-xi: formula check (line ${kind})\n                ['system' => (int) ($ctx['main']['system_id'] ?? 0), 'column' => (int) ($ctx['main']['column_id'] ?? 0), 'user' => ${user}, 'instance' => $mongoInstanceId]);\n`,
    });
  line('add', '            $values = $this->prepareSubformLineValues($conn, $dbName, $systemId, $definitionId, $subformFieldId, $values); // 长度、数字\n', '$subformFieldId', 'null', '$createdBy');
  line(
    'update',
    "                $definitionId,\n                (string) ($line['subform_field_id'] ?? ''),\n                $values\n            );\n",
    "(string) ($line['subform_field_id'] ?? '')",
    "is_array($line['values'] ?? null) ? $line['values'] : []",
    '$actorId',
  );

  // 网关的公开启流入口
  swap(
    svc,
    'jdy2-xi: formula values (payload)',
    "            'field_map' => $this->buildFieldMap($fieldSchema),\n",
    `            // jdy2-xi: formula values (payload)\n            'field_map' => ${G}::fieldMap($companyId, $this->buildFieldMap($fieldSchema), \\App\\Jdy2\\InstanceWritePolicy::schema($companyId, $systemId, $columnId, $fieldSchema),\n                is_array($detail['root_values'] ?? null) ? $detail['root_values'] : [], is_array($detail['subform_values'] ?? null) ? $detail['subform_values'] : []),\n`,
  );

  // ---------- workflow-service ----------
  const wf = (p) => path.join(newcube, 'services/workflow-service/app/Domain/Workflow/Runtime', p);
  patch({
    file: wf('ApprovalFormValues.php'),
    marker: 'jdy2-xi: verified values',
    anchor: "        $map = json_decode($fieldMapJson, true);\n        $map = is_array($map) ? $map : [];\n",
    insert: '        $formData = \\App\\Jdy2\\FormulaValues::overlay($formData, $map); // jdy2-xi: verified values\n',
  });
  patch({
    file: wf('ConditionEvaluator.php'),
    marker: 'jdy2-xi: no unverified',
    anchor: "        array $rule = [],\n    ): bool {\n",
    insert: '        \\App\\Jdy2\\FormulaValues::assertVerified($actual); // jdy2-xi: no unverified\n',
  });
  patch({
    file: wf('ApprovalRuntimeService.php'),
    marker: 'jdy2-xi: sync values',
    anchor: "                $map = json_decode((string) ($instance->field_map ?? ''), true);\n                $map = is_array($map) ? $map : [];\n",
    insert: `                // jdy2-xi: sync values\n                $jdy2Map = \\App\\Jdy2\\FormulaValues::fromSync($map, $formData);\n                if ($jdy2Map !== $map) {\n                    $map = $jdy2Map;\n                    DB::connection($conn)->table($table)->where('id', (int) $instance->id)->update(['field_map' => json_encode($map, JSON_UNESCAPED_UNICODE)]);\n                }\n`,
  });
}
