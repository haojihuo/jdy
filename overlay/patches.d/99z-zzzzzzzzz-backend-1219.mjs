/**
 * 分文件补丁 · 补齐 12-19 已上线、但一直没进 overlay 的后端改动（2026-12-23 按线上源码差异生成）。
 * 来历：XI 公式核对 + G1 正式提交把关（forms、workflow）、G5 看板共享（gateway）、G6 草稿不进统计（forms、datafactory）、G7 审批通知（workflow）。
 * 配套的新增文件在 overlay/newcube 里。幂等；必须排在所有后端补丁最后。上游改了这些地方会报错，请人工看，不要跳过。
 */
const OPS = [
 {
  "rel": "backend/bootstrap/providers.php",
  "a": "    App\\Providers\\Jdy2ReferralServiceProvider::class, // jdy2-pr2: referral provider\n    App\\Providers\\Jdy2DataPlaneGuardServiceProvider::class, // jdy2-audit: D dataplane guard\n    App\\Providers\\Jdy2FormsGuardServiceProvider::class, // jdy2-audit: C forms guard (gateway)\n    App\\Providers\\Jdy2SmsAuthServiceProvider::class, // jdy2-sl: sms auth provider\n    App\\Providers\\Jdy2GatewayGuardServiceProvider::class, // jdy2-audit: A gateway guard\n    App\\Providers\\Jdy2DelegationServiceProvider::class, // jdy2-partner-F: delegation gateway provider\n    App\\Providers\\MarketBridgeServiceProvider::class, // jdy2-market: MG gateway provider\n    App\\Providers\\HardsysBridgeServiceProvider::class,\n",
  "b": "    App\\Providers\\Jdy2ReferralServiceProvider::class, // jdy2-pr2: referral provider\n    App\\Providers\\Jdy2SmsAuthServiceProvider::class, // jdy2-sl: sms auth provider\n    App\\Providers\\Jdy2DataPlaneGuardServiceProvider::class, // jdy2-audit: D dataplane guard\n    App\\Providers\\Jdy2FormsGuardServiceProvider::class, // jdy2-audit: C forms guard (gateway)\n    App\\Providers\\Jdy2GatewayGuardServiceProvider::class, // jdy2-audit: A gateway guard\n    App\\Providers\\MarketBridgeServiceProvider::class, // jdy2-market: MG gateway provider\n    App\\Providers\\Jdy2DelegationServiceProvider::class, // jdy2-partner-F: delegation gateway provider\n    App\\Providers\\HardsysBridgeServiceProvider::class,\n"
 },
 {
  "rel": "services/datafactory-service/app/Services/DataFactory/Cube/CubeDataSourceAdapter.php",
  "a": "        $needSub = $expandSubformId !== null;\n        while (count($rows) < $maxRows && $page <= $lastPage) {\n",
  "b": "        $needSub = $expandSubformId !== null;\n        // jdy2-g6：数据工厂从表单取数只取已提交的，草稿默认跳过；要算草稿设 datafactory.cube_include_drafts = true\n        $includeDrafts = (bool) config('datafactory.cube_include_drafts', false);\n        while (count($rows) < $maxRows && $page <= $lastPage) {\n"
 },
 {
  "rel": "services/datafactory-service/app/Services/DataFactory/Cube/CubeDataSourceAdapter.php",
  "a": "                    break;\n                }\n",
  "b": "                    break;\n                }\n                if (! $includeDrafts && (string) ($item['status'] ?? '') === 'draft') {\n                    continue;\n                }\n"
 },
 {
  "rel": "services/forms-service/app/Domain/Forms/FormDashboardQueryService.php",
  "a": "    private const STATUS_DELETED = 'deleted';\n\n",
  "b": "    private const STATUS_DELETED = 'deleted';\n\n    private const STATUS_DRAFT = 'draft';\n\n"
 },
 {
  "rel": "services/forms-service/app/Domain/Forms/FormDashboardQueryService.php",
  "a": "    private function buildBaseMatch(int $systemId, int $columnId): array\n    {\n        return [\n            'system_id' => $systemId,\n",
  "b": "    private function buildBaseMatch(int $systemId, int $columnId): array\n    {\n        // jdy2-g6：看板只算已提交的数据，草稿（没交上来的单子）默认不进合计 / 条数 / 排行；\n        // 真要把草稿也算进去，设 forms.dashboard_include_drafts = true（默认 false）。\n        $excluded = config('forms.dashboard_include_drafts', false)\n            ? [self::STATUS_DELETED]\n            : [self::STATUS_DELETED, self::STATUS_DRAFT];\n\n        return [\n            'system_id' => $systemId,\n"
 },
 {
  "rel": "services/forms-service/app/Domain/Forms/FormDashboardQueryService.php",
  "a": "            ...($this->creators !== null ? ['created_by' => ['$in' => $this->creators]] : []), // jdy2-xj\n            'status' => ['$ne' => self::STATUS_DELETED],\n        ];\n",
  "b": "            ...($this->creators !== null ? ['created_by' => ['$in' => $this->creators]] : []), // jdy2-xj\n            'status' => ['$nin' => $excluded],\n        ];\n"
 },
 {
  "rel": "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "a": "\n            // 正式提交时服务端生成流水号（草稿不占号，避免空号）；客户端传值一律被覆盖。\n",
  "b": "\n            // jdy2-xi: formula check (store)\n            [$rootValues, $subformValues] = \\App\\Jdy2Formula\\FormulaGate::create($companyId, $definitionFieldSchema, $rootValues, $subformValues,\n                ['system' => $systemId, 'column' => $columnId, 'user' => $createdBy, 'trusted' => $readonlyMode === 'none', 'submit' => $status === 'submitted'],\n                fn (): array => $this->loadDefinitionFieldSchema($dbName, $systemId, (string) ($def->mongo_object_id ?? '')));\n\n            // jdy2-g1: submit guard (store) —— 正式提交时服务端把关：必填（表单页面提交）、成员字段不能选自己；草稿、单据生成等内部写入不拦\n            if ($status === 'submitted' && $readonlyMode !== 'none') {\n                \\App\\Jdy2\\SubmitGuard::check($createdBy, $definitionFieldSchema, is_array($rootValues) ? $rootValues : [], is_array($subformValues) ? $subformValues : [],\n                    ['required' => \\App\\Jdy2\\SubmitGuard::pageSubmit(), 'conn' => $conn]);\n            }\n\n            // 正式提交时服务端生成流水号（草稿不占号，避免空号）；客户端传值一律被覆盖。\n"
 },
 {
  "rel": "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "a": "                        ),\n                        $this->buildFieldMap($fieldSchema),\n                        $definitionId\n",
  "b": "                        ),\n                        $readonlyMode === 'none' ? $this->buildFieldMap($fieldSchema) // jdy2-xi: formula values (start)\n                            : \\App\\Jdy2Formula\\FormulaGate::fieldMap($companyId, $this->buildFieldMap($fieldSchema), $definitionFieldSchema, is_array($rootValues) ? $rootValues : [], $subformValues),\n                        $definitionId\n"
 },
 {
  "rel": "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "a": "            // 审批人按节点授权编辑，授权可放开设计器只读，那条路径已在上面裁剪，这里不再剔除\n            [$rootValues, $subformValues] = $this->prepareWriteValues(\n                $this->loadDefinitionFieldSchema($dbName, $systemId, $guardObjectId),\n                $rootValues,\n",
  "b": "            // 审批人按节点授权编辑，授权可放开设计器只读，那条路径已在上面裁剪，这里不再剔除\n            $jdy2Schema = $this->loadDefinitionFieldSchema($dbName, $systemId, $guardObjectId); // jdy2-xi: schema (update)\n            [$rootValues, $subformValues] = $this->prepareWriteValues(\n                $jdy2Schema,\n                $rootValues,\n"
 },
 {
  "rel": "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "a": "                $approverEdit ? 'none' : 'update'\n            );\n\n            $set = [];\n",
  "b": "                $approverEdit ? 'none' : 'update'\n            );\n            // jdy2-xi: formula check (update)\n            [$rootValues, $subformValues] = \\App\\Jdy2Formula\\FormulaGate::update($companyId, $jdy2Schema, $oldRootValues,\n                fn (): array => $this->loadSubformValuesForInstances($dbName, $ctx['linesColl'], [$ctx['instanceOid']])[strtolower($mongoInstanceId)] ?? [],\n                $rootValues, $subformValues,\n                ['system' => (int) ($main['system_id'] ?? 0), 'column' => (int) ($main['column_id'] ?? 0), 'user' => $actorId, 'instance' => $mongoInstanceId,\n                    'approver' => $approverEdit, 'submit' => $submitMode === 'submit',\n                    'draft' => $submitMode === 'draft' || (($submitMode === null || $submitMode === '') && $previousStatusForPush === 'draft')],\n                $approverEdit ? (array) ($grant['hidden_field_ids'] ?? []) : [],\n                fn (): array => $this->loadDefinitionFieldSchema($dbName, $systemId, $guardObjectId));\n            // jdy2-g1: submit guard (update) —— 正式提交（含退回 / 撤回后重交、编辑已提交的单子）时服务端把关；存草稿不拦。\n            // 必填只在表单页面提交、且不是审批人改授权字段时查（审批人改不了别的字段）；不能选自己只看这次新交上来的值\n            if ($submitMode === 'submit' || (($submitMode === null || $submitMode === '') && $previousStatusForPush === 'submitted')) {\n                \\App\\Jdy2\\SubmitGuard::check($actorId, $jdy2Schema, array_merge($oldRootValues, is_array($rootValues) ? $rootValues : []), $subformValues, [\n                    'required' => ! $approverEdit && \\App\\Jdy2\\SubmitGuard::pageSubmit(), 'conn' => $conn,\n                    'incoming_root' => is_array($rootValues) ? $rootValues : [], 'stored_root' => $oldRootValues,\n                    'stored_subforms' => fn (): array => $this->loadSubformValuesForInstances($dbName, $ctx['linesColl'], [$ctx['instanceOid']])[strtolower($mongoInstanceId)] ?? [],\n                ]);\n            }\n\n            $set = [];\n"
 },
 {
  "rel": "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "a": "                $approvalFieldMap = $this->buildFieldMap($fieldSchema);\n\n",
  "b": "                $approvalFieldMap = $this->buildFieldMap($fieldSchema);\n                // jdy2-xi: formula values (update)\n                if ($approverEdit) {\n                    $approvalFormData = \\App\\Jdy2Formula\\FormulaGate::syncData($companyId, $approvalFormData, $jdy2Schema, $finalRoot, $finalSubforms);\n                } else {\n                    $approvalFieldMap = \\App\\Jdy2Formula\\FormulaGate::fieldMap($companyId, $approvalFieldMap, $jdy2Schema, $finalRoot, $finalSubforms);\n                }\n\n"
 },
 {
  "rel": "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "a": "            $values = $this->prepareSubformLineValues($conn, $dbName, $systemId, $definitionId, $subformFieldId, $values);\n\n",
  "b": "            $values = $this->prepareSubformLineValues($conn, $dbName, $systemId, $definitionId, $subformFieldId, $values);\n            $jdy2Schema = $this->loadDefinitionFieldSchema($dbName, $systemId, (string) ($this->resolveDefinitionMongoObjectId($conn, $systemId, $definitionId) ?? '')); // jdy2-xi: schema (line add)\n            $values = \\App\\Jdy2Formula\\FormulaGate::line($companyId, $jdy2Schema, is_array($ctx['main']['root_values'] ?? null) ? $ctx['main']['root_values'] : [], $subformFieldId, $values, null, // jdy2-xi: formula check (line add)\n                ['system' => (int) ($ctx['main']['system_id'] ?? 0), 'column' => (int) ($ctx['main']['column_id'] ?? 0), 'user' => $createdBy, 'instance' => $mongoInstanceId]);\n            if ((string) ($ctx['main']['status'] ?? '') !== 'draft') { // jdy2-g1: submit guard (line add)\n                \\App\\Jdy2\\SubmitGuard::check($createdBy, $jdy2Schema, [], [$subformFieldId => [$values]], ['conn' => $conn, 'incoming_root' => []]);\n            }\n\n"
 },
 {
  "rel": "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "a": "                $values\n            );\n\n            $this->mongoWriter->updateById($dbName, $linesColl, $mongoLineId, [\n",
  "b": "                $values\n            );\n            $jdy2Schema = $this->loadDefinitionFieldSchema($dbName, $systemId, (string) ($this->resolveDefinitionMongoObjectId($conn, $systemId, $definitionId) ?? '')); // jdy2-xi: schema (line update)\n            $values = \\App\\Jdy2Formula\\FormulaGate::line($companyId, $jdy2Schema, is_array($ctx['main']['root_values'] ?? null) ? $ctx['main']['root_values'] : [], (string) ($line['subform_field_id'] ?? ''), $values, is_array($line['values'] ?? null) ? $line['values'] : [], // jdy2-xi: formula check (line update)\n                ['system' => (int) ($ctx['main']['system_id'] ?? 0), 'column' => (int) ($ctx['main']['column_id'] ?? 0), 'user' => $actorId, 'instance' => $mongoInstanceId]);\n            if ((string) ($ctx['main']['status'] ?? '') !== 'draft') { // jdy2-g1: submit guard (line update)\n                \\App\\Jdy2\\SubmitGuard::check($actorId, $jdy2Schema, [], [(string) ($line['subform_field_id'] ?? '') => [$values]], ['conn' => $conn, 'incoming_root' => [],\n                    'stored_subforms' => static fn (): array => [(string) ($line['subform_field_id'] ?? '') => [is_array($line['values'] ?? null) ? $line['values'] : []]]]);\n            }\n\n            $this->mongoWriter->updateById($dbName, $linesColl, $mongoLineId, [\n"
 },
 {
  "rel": "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "a": "            ),\n            'field_map' => $this->buildFieldMap($fieldSchema),\n        ];\n",
  "b": "            ),\n            // jdy2-xi: formula values (payload)\n            'field_map' => \\App\\Jdy2Formula\\FormulaGate::fieldMap($companyId, $this->buildFieldMap($fieldSchema), $fieldSchema,\n                is_array($detail['root_values'] ?? null) ? $detail['root_values'] : [], is_array($detail['subform_values'] ?? null) ? $detail['subform_values'] : []),\n        ];\n"
 },
 {
  "rel": "services/forms-service/app/Domain/Forms/FormReadonlyValueGuard.php",
  "a": "            if (! $isSubform && $this->isFormulaField($field)) {\n                continue;\n",
  "b": "            if (! $isSubform && $this->isFormulaField($field)) {\n                continue;\n            }\n            // jdy2-g1: 只读的默认值公式字段（如 AI 生成的合计）编辑时也放行，否则依赖字段改了合计不更新。\n            // 放行的值由 XI 公式核对兜底（FormulaGate::update：只认库里原值或按当前数据新算的值）；XI 关掉时照旧剔除。\n            if (! $isSubform && ! $creating && $this->isCheckedDefaultFormula($field)) {\n                continue;\n"
 },
 {
  "rel": "services/forms-service/app/Domain/Forms/FormReadonlyValueGuard.php",
  "a": "    /**\n     * 与前端 isFormulaField 一致：formulaText 非空即公式字段。\n",
  "b": "    /**\n     * jdy2-g1: 默认值按公式生效（与前端 readDefaultMode 一致）且 XI 公式核对没有关掉。\n     *\n     * @param  array<string, mixed>  $field\n     */\n    private function isCheckedDefaultFormula(array $field): bool\n    {\n        $settings = is_array($field['specialSettings'] ?? null) ? $field['specialSettings'] : [];\n        if ($this->resolveDefaultMode($settings) !== 'formula') {\n            return false;\n        }\n        try {\n            $mode = strtolower(trim((string) config('jdy2_formula.mode', 'log')));\n        } catch (\\Throwable) {\n            $mode = 'log'; // 没有容器（纯单元测试）时按默认值\n        }\n\n        return $mode !== 'off';\n    }\n\n    /**\n     * 与前端 isFormulaField 一致：formulaText 非空即公式字段。\n"
 },
 {
  "rel": "services/forms-service/app/Http/Controllers/FormInstancesController.php",
  "a": "            }\n            $result = $this->instances->store(\n",
  "b": "            }\n            $request->attributes->set(\\App\\Jdy2\\SubmitGuard::REQUEST_FLAG, true); // jdy2-g1: page submit (store)\n            $result = $this->instances->store(\n"
 },
 {
  "rel": "services/forms-service/app/Http/Controllers/FormInstancesController.php",
  "a": "                return response()->json(['message' => $msg], 503);\n            }\n\n            throw $e;\n        } catch (\\InvalidArgumentException $e) {\n            return response()->json(['message' => $e->getMessage()], 422);\n        } catch (\\Throwable $e) {\n            return response()->json(['code' => 'SAVE_FAILED', 'message' => __('common.save_failed'), 'error' => $e->getMessage()], 500);\n",
  "b": "                return response()->json(['message' => $msg], 503);\n            }\n\n            throw $e;\n        } catch (\\App\\Jdy2\\SubmitGuardFailed $e) { // jdy2-g1: submit guard response\n            return $e->toResponse();\n        } catch (\\InvalidArgumentException $e) {\n            return response()->json(['message' => $e->getMessage()], 422);\n        } catch (\\Throwable $e) {\n            return response()->json(['code' => 'SAVE_FAILED', 'message' => __('common.save_failed'), 'error' => $e->getMessage()], 500);\n"
 },
 {
  "rel": "services/forms-service/app/Http/Controllers/FormInstancesController.php",
  "a": "        try {\n            $result = $this->instances->updateInstance(\n",
  "b": "        try {\n            $request->attributes->set(\\App\\Jdy2\\SubmitGuard::REQUEST_FLAG, true); // jdy2-g1: page submit (update)\n            $result = $this->instances->updateInstance(\n"
 },
 {
  "rel": "services/forms-service/app/Http/Controllers/FormInstancesController.php",
  "a": "                isset($validated['expected_updated_at']) ? (string) $validated['expected_updated_at'] : null\n            );\n        } catch (\\RuntimeException $e) {\n            return $this->mapInstanceException($e);\n        } catch (\\InvalidArgumentException $e) {\n            return response()->json(['message' => $e->getMessage()], 422);\n        } catch (\\Throwable $e) {\n            return response()->json(['message' => 'update failed', 'error' => $e->getMessage()], 500);\n",
  "b": "                isset($validated['expected_updated_at']) ? (string) $validated['expected_updated_at'] : null\n            );\n        } catch (\\RuntimeException $e) {\n            return $this->mapInstanceException($e);\n        } catch (\\App\\Jdy2\\SubmitGuardFailed $e) { // jdy2-g1: submit guard response\n            return $e->toResponse();\n        } catch (\\InvalidArgumentException $e) {\n            return response()->json(['message' => $e->getMessage()], 422);\n        } catch (\\Throwable $e) {\n            return response()->json(['message' => 'update failed', 'error' => $e->getMessage()], 500);\n"
 },
 {
  "rel": "services/users-service/bootstrap/providers.php",
  "a": "    App\\Providers\\Jdy2CustomerStatsServiceProvider::class, // jdy2-admin: W3 customer stats\n    App\\Providers\\Jdy2NotifySmsServiceProvider::class, // jdy2-partner: I notify-sms provider\n    App\\Providers\\Jdy2BillingServiceProvider::class, // jdy2-billing: C provider\n    App\\Providers\\Jdy2SmsAuthServiceProvider::class, // jdy2-sl: sms auth provider\n    App\\Providers\\Jdy2IdentityServiceProvider::class, // jdy2-audit: identity provider\n",
  "b": "    App\\Providers\\Jdy2CustomerStatsServiceProvider::class, // jdy2-admin: W3 customer stats\n    App\\Providers\\Jdy2SmsAuthServiceProvider::class, // jdy2-sl: sms auth provider\n    App\\Providers\\Jdy2NotifySmsServiceProvider::class, // jdy2-partner: I notify-sms provider\n    App\\Providers\\Jdy2BillingServiceProvider::class, // jdy2-billing: C provider\n    App\\Providers\\Jdy2IdentityServiceProvider::class, // jdy2-audit: identity provider\n"
 },
 {
  "rel": "services/workflow-service/app/Domain/Workflow/Runtime/ApprovalFormValues.php",
  "a": "        $map = is_array($map) ? $map : [];\n\n",
  "b": "        $map = is_array($map) ? $map : [];\n        $formData = \\App\\Jdy2\\FormulaValues::overlay($formData, $map); // jdy2-xi: verified values\n\n"
 },
 {
  "rel": "services/workflow-service/app/Domain/Workflow/Runtime/ApprovalRuntimeService.php",
  "a": "                $map = is_array($map) ? $map : [];\n                $stored = json_decode((string) $instance->form_data, true);\n",
  "b": "                $map = is_array($map) ? $map : [];\n                // jdy2-xi: sync values\n                $jdy2Map = \\App\\Jdy2\\FormulaValues::fromSync($map, $formData);\n                if ($jdy2Map !== $map) {\n                    $map = $jdy2Map;\n                    DB::connection($conn)->table($table)->where('id', (int) $instance->id)->update(['field_map' => json_encode($map, JSON_UNESCAPED_UNICODE)]);\n                }\n                $stored = json_decode((string) $instance->form_data, true);\n"
 },
 {
  "rel": "services/workflow-service/app/Domain/Workflow/Runtime/ConditionEvaluator.php",
  "a": "    ): bool {\n        if ($operator === 'empty') {\n",
  "b": "    ): bool {\n        \\App\\Jdy2\\FormulaValues::assertVerified($actual); // jdy2-xi: no unverified\n        if ($operator === 'empty') {\n"
 },
 {
  "rel": "services/workflow-service/bootstrap/providers.php",
  "a": "    App\\Providers\\Jdy2FlowKindsServiceProvider::class, // jdy2-r4: flow kinds\n    App\\Providers\\DocgenWorkflowServiceProvider::class,\n",
  "b": "    App\\Providers\\Jdy2FlowKindsServiceProvider::class, // jdy2-r4: flow kinds\n    App\\Providers\\Jdy2FlowNotifyServiceProvider::class, // jdy2-g7: notify\n    App\\Providers\\DocgenWorkflowServiceProvider::class,\n"
 }
];

export default function backend1219({ newcube, path, fs, patchReplaceAll }) {
  if (!newcube) return;
  for (const { rel, a, b } of OPS) {
    const file = path.join(newcube, rel);
    if (fs.existsSync(file) && fs.readFileSync(file, 'utf8').includes(b)) continue;
    patchReplaceAll({ file, marker: b, search: a, replacement: b, expect: 1 });
  }
}
