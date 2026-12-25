/**
 * 分文件补丁（2026-12-23）· 审批人改数后服务端重算合计 + 提示不说出看不到的字段（表单、审批服务）
 * 叠在 u1-field-base、xb-workflow 之上。用到的类在 overlay：app/Jdy2Formula/FormulaRefresh.php 等。幂等。
 */
const OPS = [
 [
  "services/workflow-service/app/Http/Controllers/ApprovalRuntimeController.php",
  "            'resync' => 'sometimes|boolean',\n        ]);\n",
  "            'resync' => 'sometimes|boolean',\n            'server_field_ids' => 'sometimes|array|max:2000', // jdy2-auto: server fields\n            'server_field_ids.*' => 'string|max:128',\n        ]);\n"
 ],
 [
  "services/workflow-service/app/Http/Controllers/ApprovalRuntimeController.php",
  "            (bool) ($validated['resync'] ?? false), // jdy2-xb: resync\n        )));\n",
  "            (bool) ($validated['resync'] ?? false), // jdy2-xb: resync\n            array_values((array) ($validated['server_field_ids'] ?? [])), // jdy2-auto: server fields\n        )));\n"
 ],
 [
  "services/workflow-service/app/Domain/Workflow/Runtime/ApprovalRuntimeService.php",
  "        bool $resync = false, // jdy2-xb: resync —— 不是这个人改的，只是把审批里的旧值补成单子上的\n    ): array {\n",
  "        bool $resync = false, // jdy2-xb: resync —— 不是这个人改的，只是把审批里的旧值补成单子上的\n        array $serverFields = [], // jdy2-auto: server fields —— 由表单服务算出来的公式字段，他没有权限也要跟着单子更新\n    ): array {\n"
 ],
 [
  "services/workflow-service/app/Domain/Workflow/Runtime/ApprovalRuntimeService.php",
  "            $formData,\n            $resync\n        ): array {\n",
  "            $formData,\n            $resync,\n            $serverFields\n        ): array {\n"
 ],
 [
  "services/workflow-service/app/Domain/Workflow/Runtime/ApprovalRuntimeService.php",
  "                $formData,\n                $resync\n            ): array {\n",
  "                $formData,\n                $resync,\n                $serverFields\n            ): array {\n"
 ],
 [
  "services/workflow-service/app/Domain/Workflow/Runtime/ApprovalRuntimeService.php",
  "                $granted = $editable;\n                if ($resync) {\n",
  "                $granted = $editable;\n                $editable = array_values(array_unique(array_map('strval', [...$editable, ...$serverFields]))); // jdy2-auto: server fields\n                if ($resync) {\n"
 ],
 [
  "services/workflow-service/app/Domain/Workflow/Runtime/ApprovalRuntimeService.php",
  "                ]);\n                if ($resync) { // 他没有权限的字段（还有整张明细，里面可能有隐藏列）只记改了哪个，不记值\n                    $sheets = array_map('strval', array_values(is_array($map['subforms'] ?? null) ? $map['subforms'] : []));\n                    $patched['changes'] = array_map(static fn (array $c): array => in_array($c['field_id'], $granted, true) && ! in_array($c['field_id'], $sheets, true)\n",
  "                ]);\n                if ($resync || $serverFields !== []) { // 他没有权限的字段（补旧值时还有整张明细，里面可能有隐藏列）只记改了哪个，不记值\n                    $sheets = $resync ? array_map('strval', array_values(is_array($map['subforms'] ?? null) ? $map['subforms'] : [])) : [];\n                    $patched['changes'] = array_map(static fn (array $c): array => in_array($c['field_id'], $granted, true) && ! in_array($c['field_id'], $sheets, true)\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "                    $this->loadDefinitionFieldSchema($dbName, $systemId, (string) ($this->resolveDefinitionMongoObjectId($conn, $systemId, $definitionId) ?? '')));\n                $subformValues = \\App\\Jdy2\\SubformRows::keyed($jdy2Schema, $subformValues);\n",
  "                    $this->loadDefinitionFieldSchema($dbName, $systemId, (string) ($this->resolveDefinitionMongoObjectId($conn, $systemId, $definitionId) ?? '')));\n                $base?->assertCodes($jdy2Schema, $rootValues, (array) ($grant['hidden_field_ids'] ?? [])); // jdy2-base: field base\n                $subformValues = \\App\\Jdy2\\SubformRows::keyed($jdy2Schema, $subformValues);\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "                    // jdy2-base: 行数和他打开时一样、和现在不一样：是别人加删过行，不是他加的\n                    $moved = $base?->given() ? $base->rowsMoved($jdy2Schema, $sentRows, $jdy2Lines()) : [];\n                    $base?->given() && $jdy2Quiet();\n",
  "                    // jdy2-base: 行数和他打开时一样、和现在不一样：是别人加删过行，不是他加的\n                    $moved = $base?->given() ? $base->rowsMoved($jdy2Schema, $sentRows, $jdy2Lines(), (array) ($grant['hidden_field_ids'] ?? [])) : [];\n                    $base?->given() && $jdy2Quiet();\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "            $jdy2Schema = \\App\\Jdy2\\InstanceWritePolicy::schema($companyId, (int) ($main['system_id'] ?? 0), (int) ($main['column_id'] ?? 0), $this->loadDefinitionFieldSchema($dbName, $systemId, $guardObjectId)); // jdy2-xi: schema (update) jdy2-xb: latest schema (update)\n            [$rootValues, $subformValues] = \\App\\Jdy2\\SubformRows::update($companyId, $actorId, $jdy2Schema, $oldRootValues, // 子表行：和主表同一套规矩\n",
  "            $jdy2Schema = \\App\\Jdy2\\InstanceWritePolicy::schema($companyId, (int) ($main['system_id'] ?? 0), (int) ($main['column_id'] ?? 0), $this->loadDefinitionFieldSchema($dbName, $systemId, $guardObjectId)); // jdy2-xi: schema (update) jdy2-xb: latest schema (update)\n            $approverEdit || $base?->assertCodes($jdy2Schema, $rootValues);\n            [$rootValues, $subformValues] = \\App\\Jdy2\\SubformRows::update($companyId, $actorId, $jdy2Schema, $oldRootValues, // 子表行：和主表同一套规矩\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "            $rootValues = \\App\\Jdy2\\InstanceWritePolicy::dropSerials($jdy2Schema, $rootValues);\n            // jdy2-base: field base —— 页面带了「改之前看到的值」：这次要改的字段打开以后被别人改过就不存。比完到写之间又变了，由下面的条件写拦住\n",
  "            $rootValues = \\App\\Jdy2\\InstanceWritePolicy::dropSerials($jdy2Schema, $rootValues);\n            // jdy2-auto: formula refresh —— 审批人改了数量，合计由服务端按新数量重算，一起存；页面交来的合计不采信。放在比对前面：两个人各改一个数都会带动合计，合计不能算冲突\n            $linesRead = false;\n            [$computed, $kept] = [[], []];\n            if ($approverEdit) {\n                [$rootValues, $subformValues, $linesRead, $computed, $kept] = \\App\\Jdy2Formula\\FormulaRefresh::run($companyId, $jdy2Schema, $oldRootValues,\n                    fn (): array => $this->loadSubformValuesForInstances($dbName, $ctx['linesColl'], [$ctx['instanceOid']])[strtolower($mongoInstanceId)] ?? [],\n                    $rootValues, $subformValues,\n                    ['system' => (int) ($main['system_id'] ?? 0), 'column' => (int) ($main['column_id'] ?? 0), 'user' => $actorId, 'instance' => $mongoInstanceId, 'editable' => (array) $grant['editable_field_ids']]);\n                if ($linesRead && \\App\\Jdy2\\FieldBase::linesBusy($main)) { // 别人明细正写到一半，读到的不全\n                    throw new \\RuntimeException(self::ERR_INSTANCE_STALE);\n                }\n            }\n            // jdy2-base: field base —— 页面带了「改之前看到的值」：这次要改的字段打开以后被别人改过就不存。比完到写之间又变了，由下面的条件写拦住\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "            try {\n                $base?->check($jdy2Schema, $main, $jdy2Lines, $rootValues, $subformValues, $approverEdit ? (array) ($grant['hidden_field_ids'] ?? []) : [], self::ERR_INSTANCE_STALE);\n            } catch (\\App\\Jdy2\\FieldConflict $conflict) {\n",
  "            try {\n                $base?->check($jdy2Schema, $main, $jdy2Lines, $rootValues, $subformValues, $approverEdit ? array_merge((array) ($grant['hidden_field_ids'] ?? []), $computed) : [], self::ERR_INSTANCE_STALE);\n            } catch (\\App\\Jdy2\\FieldConflict $conflict) {\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "            if ($grant['mode'] !== self::EDIT_FREE) {\n                \\App\\Jdy2Rules\\ApproverEditRules::assertAllowed($companyId, $main, $rootValues, $subformValues, $mongoInstanceId, $actorId, $access, $approverEdit, $submitMode === 'draft');\n            }\n",
  "            if ($grant['mode'] !== self::EDIT_FREE) {\n                \\App\\Jdy2Rules\\ApproverEditRules::assertAllowed($companyId, $main, $rootValues, $subformValues, $mongoInstanceId, $actorId, $access, $approverEdit, $submitMode === 'draft', (array) ($grant['hidden_field_ids'] ?? []));\n            }\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "            // jdy2-auto: guarded write —— 状态、内容还是上面检查时的样子才写；明细、索引行、提交记录、审批都在它后面，没写成就都不会发生\n            if (! \\App\\Jdy2\\GuardedInstanceWrite::write($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $main, $set + \\App\\Jdy2\\FieldBase::linesMark($linesToken), $base?->where($main) ?? [])) {\n                if ($settled()) {\n",
  "            // jdy2-auto: guarded write —— 状态、内容还是上面检查时的样子才写；明细、索引行、提交记录、审批都在它后面，没写成就都不会发生\n            if (! \\App\\Jdy2\\GuardedInstanceWrite::write($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $main, $set + \\App\\Jdy2\\FieldBase::linesMark($linesToken), ($base?->where($main) ?? []) + ($linesRead ? \\App\\Jdy2\\FieldBase::linesWhere($main) : []))) {\n                if ($settled()) {\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "                        $mongoInstanceId,\n                        $approvalFormData\n                    );\n",
  "                        $mongoInstanceId,\n                        $approvalFormData,\n                        false,\n                        \\App\\Jdy2Formula\\FormulaRefresh::fields($jdy2Schema) // jdy2-auto: formula refresh\n                    );\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "            if ($approverEdit) { // jdy2-xb: slim result —— 整单里有对审批人隐藏的字段\n                return \\App\\Jdy2\\InstanceWritePolicy::approverResult($detail) + $saved;\n            }\n",
  "            if ($approverEdit) { // jdy2-xb: slim result —— 整单里有对审批人隐藏的字段\n                return \\App\\Jdy2\\InstanceWritePolicy::approverResult($detail) + $saved + ($base?->given() ? \\App\\Jdy2\\FieldBase::kept($jdy2Schema, $kept, (array) ($grant['hidden_field_ids'] ?? [])) : []);\n            }\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/WorkflowRuntimeClient.php",
  "        bool $resync = false, // jdy2-base: 不是这个人改的，只是把审批里的旧值补成单子上的\n    ): array {\n",
  "        bool $resync = false, // jdy2-base: 不是这个人改的，只是把审批里的旧值补成单子上的\n        array $serverFields = [], // jdy2-auto: 由服务端算出来的公式字段，审批人没有权限也要同步\n    ): array {\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/WorkflowRuntimeClient.php",
  "                    'form_data' => $formData,\n                ] + ($resync ? ['resync' => true] : []));\n\n",
  "                    'form_data' => $formData,\n                ] + ($resync ? ['resync' => true] : []) + ($serverFields !== [] ? ['server_field_ids' => $serverFields] : []));\n\n"
 ]
];

export default function ({ newcube, path, patchReplaceAll }) {
  if (!newcube) return;
  for (const [rel, search, replacement] of OPS) patchReplaceAll({ file: path.join(newcube, rel), marker: replacement, search, replacement, expect: 1 });
}

// 重铺时先还原这一层：前面的补丁靠自己写进去的原文认「已打过」，这里改了其中几处，不还原它们就认不出来
export function undo({ newcube, path, fs, read, write }) {
  if (!newcube) return;
  for (const [rel, search, replacement] of [...OPS].reverse()) {
    const file = path.join(newcube, rel);
    if (!fs.existsSync(file)) continue;
    const text = read(file);
    if (text.split(replacement).length === 2) write(file, text.split(replacement).join(search));
  }
}
