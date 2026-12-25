/**
 * 分文件补丁（2026-12-23）· 逐字段比对 + 不外露内部信息（表单服务）
 * 1. 修改单子时带了 base_values / base_subform_values（打开时看到的值），服务端只拦「我改的这一项被别人改过」；不带时和原来一样。
 * 2. 保存、查询失败不再把内部报错和数据库名带给页面，只记日志。
 * 用到的新类在 overlay：app/Jdy2/FieldBase.php、FieldConflict.php、app/Http/Middleware/Jdy2FieldBaseRetry.php。幂等。
 */
const OPS = [
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "     */\n    private function buildApprovalFormData(array $rootValues, array $subformValues, array $fieldSchema): array\n    {\n",
  "     */\n    private function buildApprovalFormData(array $rootValues, array $subformValues, array $fieldSchema, bool $withEmpty = false): array\n    {\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "            $subformCodeById[$id] = $code !== '' ? $code : $id;\n        }\n",
  "            $subformCodeById[$id] = $code !== '' ? $code : $id;\n            if ($withEmpty) { // jdy2-base: 明细删光了也要带过去，不然审批里还是原来的行\n                $subformValues += [$id => []];\n            }\n        }\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "    {\n        if ($readonlyMode === 'create') {\n",
  "    {\n        \\App\\Jdy2\\InstanceWritePolicy::assertShape($fieldSchema, $rootValues, $subformValues); // jdy2-xb: shape\n        if ($readonlyMode === 'create') {\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "\n            $definitionFieldSchema = $this->loadDefinitionFieldSchema($dbName, $systemId, (string) ($def->mongo_object_id ?? ''));\n            [$rootValues, $subformValues] = $this->prepareWriteValues($definitionFieldSchema, $rootValues, $subformValues, in_array($readonlyMode, ['create', 'none'], true) ? $readonlyMode : 'create'); // jdy2-overlay: docgen readonly mode (use)\n",
  "\n            $definitionFieldSchema = \\App\\Jdy2\\InstanceWritePolicy::schema($companyId, $systemId, $columnId, $this->loadDefinitionFieldSchema($dbName, $systemId, (string) ($def->mongo_object_id ?? ''))); // jdy2-xb: latest schema (store)\n            [$rootValues, $subformValues] = \\App\\Jdy2\\SubformRows::create($companyId, $createdBy, $definitionFieldSchema, $rootValues, $subformValues, $readonlyMode === 'none'); // jdy2-xb: subform rows (store)\n            [$rootValues, $subformValues] = $this->prepareWriteValues($definitionFieldSchema, $rootValues, $subformValues, in_array($readonlyMode, ['create', 'none'], true) ? $readonlyMode : 'create'); // jdy2-overlay: docgen readonly mode (use)\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "            if ($status === 'submitted' && $readonlyMode !== 'none') {\n                \\App\\Jdy2\\SubmitGuard::check($createdBy, $definitionFieldSchema, is_array($rootValues) ? $rootValues : [], is_array($subformValues) ? $subformValues : [],\n                    ['required' => \\App\\Jdy2\\SubmitGuard::pageSubmit(), 'conn' => $conn]);\n            }\n\n            // 正式提交时服务端生成流水号（草稿不占号，避免空号）；客户端传值一律被覆盖。\n",
  "            if ($status === 'submitted' && $readonlyMode !== 'none') {\n                \\App\\Jdy2\\SubmitGuard::check($createdBy, $definitionFieldSchema, is_array($rootValues) ? $rootValues : [], is_array($subformValues) ? $subformValues : [],\n                    ['required' => \\App\\Jdy2\\SubmitGuard::pageSubmit(), 'conn' => $conn]);\n            }\n\n            if ($readonlyMode !== 'none') { // jdy2-xb: no client serial (store)\n                $rootValues = \\App\\Jdy2\\InstanceWritePolicy::dropSerials($definitionFieldSchema, $rootValues);\n            }\n\n            // 正式提交时服务端生成流水号（草稿不占号，避免空号）；客户端传值一律被覆盖。\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "                'lines_inserted' => $linesInserted,\n                'tenant_mysql' => $dbName,\n                'tenant_mongodb' => $dbName,\n                'approval' => $approvalRequired\n                    ? $this->tryStartApproval(\n                        $companyId,\n",
  "                'lines_inserted' => $linesInserted,\n                // jdy2-xb: no database name (store)\n                'approval' => ! $approvalRequired ? null : \\App\\Jdy2\\InstanceWritePolicy::withoutFlowData( // jdy2-xb: no flow data (store)\n                    $this->tryStartApproval(\n                        $companyId,\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "                    )\n                    : null,\n            ];\n",
  "                    )\n                ),\n            ];\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "        int $actorId = 0,\n        ?string $expectedUpdatedAt = null\n    ): array {\n",
  "        int $actorId = 0,\n        ?string $expectedUpdatedAt = null,\n        ?\\App\\Jdy2\\FieldBase $base = null // jdy2-base: field base\n    ): array {\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "\n        try {\n            if ($approverEdit) {\n                [$rootValues, $subformValues] = $this->restrictToEditable(\n                    $conn,\n                    $dbName,\n                    $companyId,\n                    $definitionId,\n                    $mongoInstanceId,\n                    $systemId,\n                    $rootValues,\n                    $subformValues,\n                    $grant\n                );\n            }\n",
  "\n        // jdy2-base: field base\n        $jdy2Lines = fn (): array => $this->loadSubformValuesForInstances($dbName, $ctx['linesColl'], [$ctx['instanceOid']])[strtolower($mongoInstanceId)] ?? [];\n        // 明细是分开读的：读的时候别人正在写，读到的是半截，不能拿来比、也不能拿来合，稍后整个重来\n        $jdy2Quiet = function () use ($dbName, $ctx, $mongoInstanceId, $main): void {\n            if (! \\App\\Jdy2\\FieldBase::linesQuiet($main, $this->mongoWriter->findOneById($dbName, $ctx['instancesColl'], $mongoInstanceId) ?? [])) {\n                throw new \\RuntimeException(self::ERR_INSTANCE_STALE);\n            }\n        };\n        // 审批页看到的值来自审批快照。上回同步没成的话快照一直是旧的，重新打开还是旧值、还是被拦：先把快照补成单子上的\n        $jdy2Conflict = function (\\App\\Jdy2\\FieldConflict $conflict) use ($approverEdit, $main, $base, $companyId, $definitionId, $mongoInstanceId, $systemId, $actorId, $conn, $dbName): never {\n            if ($approverEdit) {\n                try {\n                    $raw = $this->loadDefinitionFieldSchema($dbName, $systemId, (string) ($this->resolveDefinitionMongoObjectId($conn, $systemId, $definitionId) ?? ''));\n                    $this->jdy2ResyncIfChanged($main, $base, [], [], $companyId, $definitionId, $mongoInstanceId, $systemId, $actorId,\n                        \\App\\Jdy2\\InstanceWritePolicy::schema($companyId, (int) ($main['system_id'] ?? 0), (int) ($main['column_id'] ?? 0), $raw), $raw);\n                } catch (\\Throwable $e) {\n                    \\Illuminate\\Support\\Facades\\Log::warning('jdy2.field_base.resync_failed', ['company_id' => $companyId, 'instance_id' => $mongoInstanceId, 'error' => $e->getMessage()]);\n                }\n            }\n            throw $conflict;\n        };\n\n        try {\n            if ($approverEdit) { // jdy2-xb: approver subform keys\n                $jdy2Schema = \\App\\Jdy2\\InstanceWritePolicy::schema($companyId, (int) ($main['system_id'] ?? 0), (int) ($main['column_id'] ?? 0),\n                    $this->loadDefinitionFieldSchema($dbName, $systemId, (string) ($this->resolveDefinitionMongoObjectId($conn, $systemId, $definitionId) ?? '')));\n                $subformValues = \\App\\Jdy2\\SubformRows::keyed($jdy2Schema, $subformValues);\n                $sentRows = $subformValues ?? [];\n                try {\n                    [$rootValues, $subformValues] = $this->restrictToEditable(\n                        $conn,\n                        $dbName,\n                        $companyId,\n                        $definitionId,\n                        $mongoInstanceId,\n                        $systemId,\n                        $rootValues,\n                        $subformValues,\n                        $grant,\n                        (int) ($main['system_id'] ?? 0),\n                        (int) ($main['column_id'] ?? 0)\n                    );\n                } catch (\\InvalidArgumentException $e) {\n                    // jdy2-base: 行数和他打开时一样、和现在不一样：是别人加删过行，不是他加的\n                    $moved = $base?->given() ? $base->rowsMoved($jdy2Schema, $sentRows, $jdy2Lines()) : [];\n                    $base?->given() && $jdy2Quiet();\n                    if ($moved === []) {\n                        throw $e;\n                    }\n                    $jdy2Conflict(new \\App\\Jdy2\\FieldConflict($moved));\n                }\n            }\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "            // 审批人按节点授权编辑，授权可放开设计器只读，那条路径已在上面裁剪，这里不再剔除\n            $jdy2Schema = $this->loadDefinitionFieldSchema($dbName, $systemId, $guardObjectId); // jdy2-xi: schema (update)\n            [$rootValues, $subformValues] = $this->prepareWriteValues(\n",
  "            // 审批人按节点授权编辑，授权可放开设计器只读，那条路径已在上面裁剪，这里不再剔除\n            $jdy2Schema = \\App\\Jdy2\\InstanceWritePolicy::schema($companyId, (int) ($main['system_id'] ?? 0), (int) ($main['column_id'] ?? 0), $this->loadDefinitionFieldSchema($dbName, $systemId, $guardObjectId)); // jdy2-xi: schema (update) jdy2-xb: latest schema (update)\n            [$rootValues, $subformValues] = \\App\\Jdy2\\SubformRows::update($companyId, $actorId, $jdy2Schema, $oldRootValues, // 子表行：和主表同一套规矩\n                fn (): array => $this->loadSubformValuesForInstances($dbName, $ctx['linesColl'], [$ctx['instanceOid']])[strtolower($mongoInstanceId)] ?? [],\n                $rootValues, $subformValues, $approverEdit ? array_values(array_map('strval', $grant['editable_field_ids'])) : null);\n            [$rootValues, $subformValues] = $this->prepareWriteValues(\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "                $subformValues,\n                $approverEdit ? 'none' : 'update'\n            );\n            // jdy2-xi: formula check (update)\n",
  "                $subformValues,\n                $approverEdit ? 'none' : 'update' // 审批人按授权裁，不按只读裁\n            );\n            $rootValues = \\App\\Jdy2\\InstanceWritePolicy::dropSerials($jdy2Schema, $rootValues);\n            // jdy2-base: field base —— 页面带了「改之前看到的值」：这次要改的字段打开以后被别人改过就不存。比完到写之间又变了，由下面的条件写拦住\n            $base?->given() && is_array($subformValues) && $jdy2Quiet();\n            try {\n                $base?->check($jdy2Schema, $main, $jdy2Lines, $rootValues, $subformValues, $approverEdit ? (array) ($grant['hidden_field_ids'] ?? []) : [], self::ERR_INSTANCE_STALE);\n            } catch (\\App\\Jdy2\\FieldConflict $conflict) {\n                $jdy2Quiet();\n                $jdy2Conflict($conflict);\n            }\n            // jdy2-xi: formula check (update)\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "                fn (): array => $this->loadDefinitionFieldSchema($dbName, $systemId, $guardObjectId));\n            // jdy2-g1: submit guard (update) —— 正式提交（含退回 / 撤回后重交、编辑已提交的单子）时服务端把关；存草稿不拦。\n",
  "                fn (): array => $this->loadDefinitionFieldSchema($dbName, $systemId, $guardObjectId));\n            // jdy2-xb: rules for approval grants —— 凭审批任务或退回 / 撤回拿到写入权的人，多半不在数据范围里，规则中间件管不到。\n            // 放在公式核对后面：按真正要存下的值查；存草稿和中间件一样只查锁定\n            if ($grant['mode'] !== self::EDIT_FREE) {\n                \\App\\Jdy2Rules\\ApproverEditRules::assertAllowed($companyId, $main, $rootValues, $subformValues, $mongoInstanceId, $actorId, $access, $approverEdit, $submitMode === 'draft');\n            }\n            // jdy2-g1: submit guard (update) —— 正式提交（含退回 / 撤回后重交、编辑已提交的单子）时服务端把关；存草稿不拦。\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "                    $companyId,\n                    $systemId,\n                    (int) ($main['column_id'] ?? 0)\n",
  "                    $companyId,\n                    (int) ($main['system_id'] ?? $systemId), // jdy2-xb: own system (required)\n                    (int) ($main['column_id'] ?? 0)\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "\n            // jdy2-auto: guarded write —— 状态、内容还是上面检查时的样子才写；明细、索引行、提交记录、审批都在它后面，没写成就都不会发生\n            if (! \\App\\Jdy2\\GuardedInstanceWrite::write($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $main, $set)) {\n                if ($settled()) {\n",
  "\n            // jdy2-base: field base —— 要写明细的，先在主单上留记号，写完归零\n            $linesToken = array_filter((array) $subformValues, 'is_array') === [] ? '' : bin2hex(random_bytes(8));\n\n            // jdy2-auto: guarded write —— 状态、内容还是上面检查时的样子才写；明细、索引行、提交记录、审批都在它后面，没写成就都不会发生\n            if (! \\App\\Jdy2\\GuardedInstanceWrite::write($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $main, $set + \\App\\Jdy2\\FieldBase::linesMark($linesToken), $base?->where($main) ?? [])) {\n                if ($settled()) {\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "                        $createdBy\n                    );\n                }\n            }\n\n            $mysqlUpdate = ['updated_at' => \\App\\Jdy2\\GuardedInstanceWrite::nextUpdatedAt($conn)];\n",
  "                        $createdBy\n                    );\n                }\n                \\App\\Jdy2\\FieldBase::linesDone($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $linesToken); // jdy2-base: field base\n            }\n\n            $mysqlUpdate = ['updated_at' => \\App\\Jdy2\\GuardedInstanceWrite::nextUpdatedAt($conn)];\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "                $fieldSchema = $this->loadDefinitionFieldSchema($dbName, $systemId, $mongoObjectId);\n                $approvalFormData = $this->buildApprovalFormData($finalRoot, $finalSubforms, $fieldSchema);\n                $approvalFieldMap = $this->buildFieldMap($fieldSchema);\n                // jdy2-xi: formula values (update)\n",
  "                $fieldSchema = $this->loadDefinitionFieldSchema($dbName, $systemId, $mongoObjectId);\n                $approvalFormData = $this->buildApprovalFormData($finalRoot, $finalSubforms, $fieldSchema, $approverEdit);\n                $approvalFieldMap = array_replace_recursive($this->buildFieldMap($fieldSchema), $this->buildFieldMap($jdy2Schema)); // jdy2-xb: field map\n                // jdy2-xi: formula values (update)\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "                        $actorId,\n                        $systemId,\n                        $mongoInstanceId,\n",
  "                        $actorId,\n                        (int) ($main['system_id'] ?? $systemId), // jdy2-xb: own system (sync)\n                        $mongoInstanceId,\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "                        );\n                    }\n\n                    $detail['approval'] = $sync;\n",
  "                        );\n                    }\n                    $sync = $this->jdy2ResyncIfChanged($main, $base, $sync, $detail, $companyId, $definitionId, $mongoInstanceId, $systemId, $actorId, $jdy2Schema, $fieldSchema); // jdy2-base: field base\n\n                    $detail['approval'] = $sync;\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "                            (int) ($main['created_by'] ?? 0),\n                            $systemId,\n                            $mongoInstanceId,\n",
  "                            (int) ($main['created_by'] ?? 0),\n                            (int) ($main['system_id'] ?? $systemId), // jdy2-xb: own system (resubmit)\n                            $mongoInstanceId,\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "                            (int) ($main['created_by'] ?? 0),\n                            $systemId,\n                            (int) ($main['column_id'] ?? 0),\n",
  "                            (int) ($main['created_by'] ?? 0),\n                            (int) ($main['system_id'] ?? $systemId), // jdy2-xb: own system (start)\n                            (int) ($main['column_id'] ?? 0),\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "                $detail += \\App\\Jdy2\\GuardedInstanceWrite::DRAFT_IGNORED;\n            }\n\n            return $detail;\n        } finally {\n            DB::purge($conn);\n",
  "                $detail += \\App\\Jdy2\\GuardedInstanceWrite::DRAFT_IGNORED;\n            }\n\n            // jdy2-base: field base —— 带了旧值的，把「这次存进去的样子」还给页面当下一次的旧值（服务端可能整理过）。\n            // 用自己写的，不用刚读回来的：读之前别人可能又改了，页面拿去当旧值就拦不住了\n            $saved = $base?->saved($jdy2Schema, $rootValues, $subformValues, $approverEdit ? (array) ($grant['hidden_field_ids'] ?? []) : []) ?? [];\n            if ($approverEdit) { // jdy2-xb: slim result —— 整单里有对审批人隐藏的字段\n                return \\App\\Jdy2\\InstanceWritePolicy::approverResult($detail) + $saved;\n            }\n            if (array_key_exists('approval', $detail)) {\n                $detail['approval'] = \\App\\Jdy2\\InstanceWritePolicy::withoutFlowData($detail['approval']);\n            }\n            foreach ($saved as $part => $values) {\n                $detail[$part] = array_replace((array) ($detail[$part] ?? []), $values);\n            }\n\n            return $detail;\n        } finally {\n            DB::purge($conn);\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "            ->update(['status' => 'submitted']);\n    }\n\n    /** jdy2-auto: guarded write —— 改明细前确认主单还是检查时的样子（状态变了、内容变了都不行），顺带记下修改时刻 */\n    private function assertUnchangedForLines(array $ctx, string $dbName, string $mongoInstanceId): null\n    {\n        $root = is_array($ctx['main']['root_values'] ?? null) ? $ctx['main']['root_values'] : [];\n        if (! \\App\\Jdy2\\GuardedInstanceWrite::unchangedSinceSeen(request(), $mongoInstanceId, $ctx['main'], (string) ($ctx['main']['status'] ?? ''), $root)\n            || ! \\App\\Jdy2\\GuardedInstanceWrite::write($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $ctx['main'], [])) {\n            throw new \\RuntimeException(self::ERR_INSTANCE_STALE);\n        }\n\n",
  "            ->update(['status' => 'submitted']);\n    }\n\n    /** jdy2-base: field base —— 单独改明细时，主单上那个记号的编号 */\n    private string $jdy2LinesToken = '';\n\n    /**\n     * jdy2-base: field base —— 两个审批人同时改不同字段，两边都会存下来；先存的人可能后同步，把审批快照里别人刚改的又同步回旧值。\n     * 同步完再看一眼单子，变过就按最新的再同步一次。谁最后同步，谁负责看到最新的。\n     */\n    private function jdy2ResyncIfChanged(array $main, ?\\App\\Jdy2\\FieldBase $base, array $sync, array $sent, int $companyId, int $definitionId, string $id, int $systemId, int $actorId, array $jdy2Schema, array $fieldSchema): array\n    {\n        for ($i = 0; $base !== null && $base->given() && $i < 5; $i++) {\n            $now = $this->getInstanceDetail($companyId, $definitionId, $id, $systemId);\n            if (($now['root_values'] ?? []) == ($sent['root_values'] ?? []) && ($now['subform_values'] ?? []) == ($sent['subform_values'] ?? [])) {\n                break;\n            }\n            [$root, $subforms] = [(array) ($now['root_values'] ?? []), (array) ($now['subform_values'] ?? [])];\n            $again = $this->workflowRuntime->syncFormData($companyId, $actorId, (int) ($main['system_id'] ?? $systemId), $id,\n                \\App\\Jdy2Formula\\FormulaGate::syncData($companyId, $this->buildApprovalFormData($root, $subforms, $fieldSchema, true), $jdy2Schema, $root, $subforms), true);\n            if (($again['ok'] ?? false) !== true) {\n                throw new \\RuntimeException(self::ERR_APPROVAL_SYNC_FAILED.'：'.(string) ($again['error'] ?? '未知原因'));\n            }\n            [$sync, $sent] = [$again, $now];\n        }\n\n        return $sync;\n    }\n\n    /** jdy2-auto: guarded write —— 改明细前确认主单还是检查时的样子（状态变了、内容变了都不行），顺带记下修改时刻 */\n    private function assertUnchangedForLines(array $ctx, string $dbName, string $mongoInstanceId): null\n    {\n        $root = is_array($ctx['main']['root_values'] ?? null) ? $ctx['main']['root_values'] : [];\n        if (! \\App\\Jdy2\\GuardedInstanceWrite::unchangedSinceSeen(request(), $mongoInstanceId, $ctx['main'], (string) ($ctx['main']['status'] ?? ''), $root)\n            || ! \\App\\Jdy2\\GuardedInstanceWrite::write($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $ctx['main'], \\App\\Jdy2\\FieldBase::linesMark($this->jdy2LinesToken = bin2hex(random_bytes(8))))) {\n            throw new \\RuntimeException(self::ERR_INSTANCE_STALE);\n        }\n\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "            ];\n            $values = $this->prepareSubformLineValues($conn, $dbName, $systemId, $definitionId, $subformFieldId, $values);\n            $jdy2Schema = $this->loadDefinitionFieldSchema($dbName, $systemId, (string) ($this->resolveDefinitionMongoObjectId($conn, $systemId, $definitionId) ?? '')); // jdy2-xi: schema (line add)\n            $values = \\App\\Jdy2Formula\\FormulaGate::line($companyId, $jdy2Schema, is_array($ctx['main']['root_values'] ?? null) ? $ctx['main']['root_values'] : [], $subformFieldId, $values, null, // jdy2-xi: formula check (line add)\n",
  "            ];\n            $jdy2Schema = \\App\\Jdy2\\InstanceWritePolicy::schema($companyId, (int) ($ctx['main']['system_id'] ?? 0), (int) ($ctx['main']['column_id'] ?? 0), $this->loadDefinitionFieldSchema($dbName, $systemId, (string) ($this->resolveDefinitionMongoObjectId($conn, $systemId, $definitionId) ?? ''))); // jdy2-xb: line checks (add)\n            $filter['subform_field_id'] = $subformFieldId = \\App\\Jdy2\\InstanceWritePolicy::lineTarget($jdy2Schema, $subformFieldId, true);\n            $values = \\App\\Jdy2\\SubformRows::line($companyId, $createdBy, $jdy2Schema, is_array($ctx['main']['root_values'] ?? null) ? $ctx['main']['root_values'] : [], $subformFieldId, $values, null);\n            $values = $this->prepareSubformLineValues($conn, $dbName, $systemId, $definitionId, $subformFieldId, $values); // 长度、数字\n            $values = \\App\\Jdy2Formula\\FormulaGate::line($companyId, $jdy2Schema, is_array($ctx['main']['root_values'] ?? null) ? $ctx['main']['root_values'] : [], $subformFieldId, $values, null, // jdy2-xi: formula check (line add)\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "                'created_by' => $createdBy,\n            ]);\n\n            DB::connection($conn)->table($ctx['indexTable'])\n                ->where('id', (int) $ctx['idx']->id)\n                ->update(['updated_at' => \\App\\Jdy2\\GuardedInstanceWrite::nextUpdatedAt($conn)]);\n",
  "                'created_by' => $createdBy,\n            ]);\n\n            \\App\\Jdy2\\FieldBase::linesDone($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $this->jdy2LinesToken); // jdy2-base: field base\n            DB::connection($conn)->table($ctx['indexTable'])\n                ->where('id', (int) $ctx['idx']->id)\n                ->update(['updated_at' => \\App\\Jdy2\\GuardedInstanceWrite::nextUpdatedAt($conn)]);\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "            }\n\n            $values = $this->prepareSubformLineValues(\n                $conn,\n",
  "            }\n\n            $jdy2Schema = \\App\\Jdy2\\InstanceWritePolicy::schema($companyId, (int) ($ctx['main']['system_id'] ?? 0), (int) ($ctx['main']['column_id'] ?? 0), $this->loadDefinitionFieldSchema($dbName, $systemId, (string) ($this->resolveDefinitionMongoObjectId($conn, $systemId, $definitionId) ?? ''))); // jdy2-xb: line checks (update)\n            \\App\\Jdy2\\InstanceWritePolicy::lineTarget($jdy2Schema, (string) ($line['subform_field_id'] ?? ''), false);\n            $values = \\App\\Jdy2\\SubformRows::line($companyId, $actorId, $jdy2Schema, is_array($ctx['main']['root_values'] ?? null) ? $ctx['main']['root_values'] : [],\n                (string) ($line['subform_field_id'] ?? ''), $values, is_array($line['values'] ?? null) ? $line['values'] : []);\n            $values = $this->prepareSubformLineValues(\n                $conn,\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "            );\n            $jdy2Schema = $this->loadDefinitionFieldSchema($dbName, $systemId, (string) ($this->resolveDefinitionMongoObjectId($conn, $systemId, $definitionId) ?? '')); // jdy2-xi: schema (line update)\n            $values = \\App\\Jdy2Formula\\FormulaGate::line($companyId, $jdy2Schema, is_array($ctx['main']['root_values'] ?? null) ? $ctx['main']['root_values'] : [], (string) ($line['subform_field_id'] ?? ''), $values, is_array($line['values'] ?? null) ? $line['values'] : [], // jdy2-xi: formula check (line update)\n",
  "            );\n            $values = \\App\\Jdy2Formula\\FormulaGate::line($companyId, $jdy2Schema, is_array($ctx['main']['root_values'] ?? null) ? $ctx['main']['root_values'] : [], (string) ($line['subform_field_id'] ?? ''), $values, is_array($line['values'] ?? null) ? $line['values'] : [], // jdy2-xi: formula check (line update)\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "                'values' => $this->assertUnchangedForLines($ctx, $dbName, $mongoInstanceId) ?? $values,\n            ]);\n\n            DB::connection($conn)->table($ctx['indexTable'])\n                ->where('id', (int) $ctx['idx']->id)\n                ->update(['updated_at' => \\App\\Jdy2\\GuardedInstanceWrite::nextUpdatedAt($conn)]);\n",
  "                'values' => $this->assertUnchangedForLines($ctx, $dbName, $mongoInstanceId) ?? $values,\n            ]);\n\n            \\App\\Jdy2\\FieldBase::linesDone($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $this->jdy2LinesToken); // jdy2-base: field base\n            DB::connection($conn)->table($ctx['indexTable'])\n                ->where('id', (int) $ctx['idx']->id)\n                ->update(['updated_at' => \\App\\Jdy2\\GuardedInstanceWrite::nextUpdatedAt($conn)]);\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "            $this->mongoWriter->deleteById($dbName, $mongoLineId, $linesColl);\n\n            DB::connection($conn)->table($ctx['indexTable'])\n                ->where('id', (int) $ctx['idx']->id)\n",
  "            $this->mongoWriter->deleteById($dbName, $mongoLineId, $linesColl);\n\n            \\App\\Jdy2\\FieldBase::linesDone($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $this->jdy2LinesToken); // jdy2-base: field base\n            DB::connection($conn)->table($ctx['indexTable'])\n                ->where('id', (int) $ctx['idx']->id)\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "        array $grant,\n    ): array {\n        $mongoObjectId = (string) ($this->resolveDefinitionMongoObjectId($conn, $systemId, $definitionId) ?? '');\n        $map = $this->buildFieldMap($this->loadDefinitionFieldSchema($dbName, $systemId, $mongoObjectId));\n        $codes = $map['codes'];\n",
  "        array $grant,\n        int $formSystemId = 0,\n        int $columnId = 0,\n    ): array {\n        $mongoObjectId = (string) ($this->resolveDefinitionMongoObjectId($conn, $systemId, $definitionId) ?? '');\n        // jdy2-xb: 授权按最新版表单对应到字段，拿旧版表单来改不会对到别的字段上\n        $map = $this->buildFieldMap(\\App\\Jdy2\\InstanceWritePolicy::schema($companyId, $formSystemId, $columnId, $this->loadDefinitionFieldSchema($dbName, $systemId, $mongoObjectId)));\n        $codes = $map['codes'];\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "            } else {\n                $rootCodes[$code] = true;\n                // 子表整体可编辑时，行的增删改都在授权内\n                if (! isset($subformsWithHidden[$fieldId])) {\n                    $wholeSubforms[$fieldId] = true;\n                }\n            }\n        }\n\n        if (is_array($rootValues)) {\n",
  "            } else {\n                $rootCodes[$code] = true;\n                // 子表整体可编辑时，行的增删改都在授权内\n                if (! isset($subformsWithHidden[$fieldId])) {\n                    $wholeSubforms[$fieldId] = true;\n                }\n            }\n        }\n\n        // jdy2-xb: 整张明细可编辑、里面又有隐藏列：看得见的列都能改（行不能增删），不能回成功却什么都没存\n        foreach (array_keys($subformsWithHidden) as $subformId) {\n            if (in_array((string) $subformId, array_map('strval', $grant['editable_field_ids']), true) && ! isset($columnCodes[$subformId])) {\n                foreach (array_keys($subforms, $subformId) as $columnId) {\n                    if (! in_array((string) $columnId, array_map('strval', $grant['hidden_field_ids']), true)) {\n                        $columnCodes[$subformId][] = trim((string) ($codes[$columnId] ?? '')) ?: (string) $columnId;\n                    }\n                }\n            }\n        }\n\n        if (is_array($rootValues)) {\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "            $base = is_array($stored[$subformFieldId] ?? null) ? array_values($stored[$subformFieldId]) : [];\n            if ($allowed === [] || $base === []) {\n                continue;\n",
  "            $base = is_array($stored[$subformFieldId] ?? null) ? array_values($stored[$subformFieldId]) : [];\n            if ($allowed !== [] && count($rows) !== count($base)) { // jdy2-xb: approver row count\n                throw new \\InvalidArgumentException('这张明细只能改已有的行，不能增加或删除行');\n            }\n            if ($allowed === [] || $base === []) { // 没授权的子表照旧不动\n                continue;\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormDesignerDefinitionService.php",
  "                'version' => 1,\n                'tenant_mysql' => $dbName,\n                'tenant_mongodb' => $dbName,\n            ];\n",
  "                'version' => 1,\n                // jdy2-xb: no database name (definition)\n            ];\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/WorkflowRuntimeClient.php",
  "        array $formData,\n    ): array {\n",
  "        array $formData,\n        bool $resync = false, // jdy2-base: 不是这个人改的，只是把审批里的旧值补成单子上的\n    ): array {\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/WorkflowRuntimeClient.php",
  "                    'form_data' => $formData,\n                ]);\n\n",
  "                    'form_data' => $formData,\n                ] + ($resync ? ['resync' => true] : []));\n\n"
 ],
 [
  "services/forms-service/app/Http/Controllers/FormInstancesController.php",
  "        } catch (\\Throwable $e) {\n            return response()->json(['code' => 'SAVE_FAILED', 'message' => __('common.save_failed'), 'error' => $e->getMessage()], 500);\n        }\n",
  "        } catch (\\Throwable $e) {\n            report($e); return response()->json(['code' => 'SAVE_FAILED', 'message' => __('common.save_failed')], 500); // jdy2-xb: no internals (store)\n        }\n"
 ],
 [
  "services/forms-service/app/Http/Controllers/FormInstancesController.php",
  "                return response()->json(['message' => $msg], 503);\n            }\n\n            throw $e;\n        } catch (\\InvalidArgumentException $e) {\n            return response()->json(['message' => $e->getMessage()], 422);\n        } catch (\\Throwable $e) {\n            return response()->json(['message' => 'query failed', 'error' => $e->getMessage()], 500);\n        }\n\n        return response()->json($result);\n    }\n\n    /**\n     * 按表单字段查询实例（筛选 / 关键词 / 排序 / 分页均在 Mongo 侧完成）。\n",
  "                return response()->json(['message' => $msg], 503);\n            }\n\n            throw $e;\n        } catch (\\InvalidArgumentException $e) {\n            return response()->json(['message' => $e->getMessage()], 422);\n        } catch (\\Throwable $e) {\n            report($e); return response()->json(['message' => 'query failed'], 500); // jdy2-xb: no internals (query failed)\n        }\n\n        return response()->json($result);\n    }\n\n    /**\n     * 按表单字段查询实例（筛选 / 关键词 / 排序 / 分页均在 Mongo 侧完成）。\n"
 ],
 [
  "services/forms-service/app/Http/Controllers/FormInstancesController.php",
  "                return response()->json(['message' => $msg], 503);\n            }\n\n            throw $e;\n        } catch (\\InvalidArgumentException $e) {\n            return response()->json(['message' => $e->getMessage()], 422);\n        } catch (\\Throwable $e) {\n            return response()->json(['message' => 'query failed', 'error' => $e->getMessage()], 500);\n        }\n\n        return response()->json($result);\n    }\n\n    /**\n     * 数据管理：单个子表字段的行分页（弹窗列表）。\n",
  "                return response()->json(['message' => $msg], 503);\n            }\n\n            throw $e;\n        } catch (\\InvalidArgumentException $e) {\n            return response()->json(['message' => $e->getMessage()], 422);\n        } catch (\\Throwable $e) {\n            report($e); return response()->json(['message' => 'query failed'], 500); // jdy2-xb: no internals (query failed)\n        }\n\n        return response()->json($result);\n    }\n\n    /**\n     * 数据管理：单个子表字段的行分页（弹窗列表）。\n"
 ],
 [
  "services/forms-service/app/Http/Controllers/FormInstancesController.php",
  "            }\n\n            throw $e;\n        } catch (\\InvalidArgumentException $e) {\n            return response()->json(['message' => $e->getMessage()], 422);\n        } catch (\\Throwable $e) {\n            return response()->json(['message' => 'query failed', 'error' => $e->getMessage()], 500);\n        }\n\n        return response()->json($result);\n    }\n\n    public function update(Request $request): JsonResponse\n",
  "            }\n\n            throw $e;\n        } catch (\\InvalidArgumentException $e) {\n            return response()->json(['message' => $e->getMessage()], 422);\n        } catch (\\Throwable $e) {\n            report($e); return response()->json(['message' => 'query failed'], 500); // jdy2-xb: no internals (query failed)\n        }\n\n        return response()->json($result);\n    }\n\n    public function update(Request $request): JsonResponse\n"
 ],
 [
  "services/forms-service/app/Http/Controllers/FormInstancesController.php",
  "            'expected_updated_at' => 'sometimes|nullable|string|max:64',\n        ]);\n",
  "            'expected_updated_at' => 'sometimes|nullable|string|max:64',\n            'base_values' => 'sometimes|nullable|array', // jdy2-base: field base\n            'base_subform_values' => 'sometimes|nullable|array',\n        ]);\n"
 ],
 [
  "services/forms-service/app/Http/Controllers/FormInstancesController.php",
  "                (int) $request->headers->get('X-User-Id', 0),\n                isset($validated['expected_updated_at']) ? (string) $validated['expected_updated_at'] : null\n            );\n",
  "                (int) $request->headers->get('X-User-Id', 0),\n                isset($validated['expected_updated_at']) ? (string) $validated['expected_updated_at'] : null,\n                ...(isset($validated['base_values']) || isset($validated['base_subform_values']) ? [new \\App\\Jdy2\\FieldBase($validated['base_values'] ?? null, $validated['base_subform_values'] ?? null)] : []) // jdy2-base: field base，没带旧值就和原来一模一样\n            );\n"
 ],
 [
  "services/forms-service/app/Http/Controllers/FormInstancesController.php",
  "        } catch (\\Throwable $e) {\n            return response()->json(['message' => 'update failed', 'error' => $e->getMessage()], 500);\n        }\n",
  "        } catch (\\Throwable $e) {\n            report($e); return response()->json(['message' => 'update failed'], 500); // jdy2-xb: no internals (update failed)\n        }\n"
 ],
 [
  "services/forms-service/app/Http/Controllers/FormInstancesController.php",
  "        } catch (\\Throwable $e) {\n            return response()->json(['message' => 'delete failed', 'error' => $e->getMessage()], 500);\n        }\n",
  "        } catch (\\Throwable $e) {\n            report($e); return response()->json(['message' => 'delete failed'], 500); // jdy2-xb: no internals (delete failed)\n        }\n"
 ],
 [
  "services/forms-service/app/Http/Controllers/FormInstancesController.php",
  "        } catch (\\Throwable $e) {\n            return response()->json(['message' => 'save subform line failed', 'error' => $e->getMessage()], 500);\n        }\n",
  "        } catch (\\Throwable $e) {\n            report($e); return response()->json(['message' => 'save subform line failed'], 500); // jdy2-xb: no internals (save subform line failed)\n        }\n"
 ],
 [
  "services/forms-service/app/Http/Controllers/FormInstancesController.php",
  "        } catch (\\Throwable $e) {\n            return response()->json(['message' => 'update subform line failed', 'error' => $e->getMessage()], 500);\n        }\n",
  "        } catch (\\Throwable $e) {\n            report($e); return response()->json(['message' => 'update subform line failed'], 500); // jdy2-xb: no internals (update subform line failed)\n        }\n"
 ],
 [
  "services/forms-service/app/Http/Controllers/FormInstancesController.php",
  "        } catch (\\Throwable $e) {\n            return response()->json(['message' => 'delete subform line failed', 'error' => $e->getMessage()], 500);\n        }\n",
  "        } catch (\\Throwable $e) {\n            report($e); return response()->json(['message' => 'delete subform line failed'], 500); // jdy2-xb: no internals (delete subform line failed)\n        }\n"
 ],
 [
  "services/forms-service/app/Http/Controllers/FormInstancesController.php",
  "    {\n        $msg = $e->getMessage();\n",
  "    {\n        if ($e instanceof \\App\\Jdy2\\FieldConflict) { // jdy2-base: field base\n            return $e->toResponse();\n        }\n        $msg = $e->getMessage();\n"
 ],
 [
  "services/forms-service/app/Http/Controllers/FormInstancesController.php",
  "        if (str_starts_with($msg, FormInstanceService::ERR_APPROVAL_SYNC_FAILED)) {\n            return response()->json(['message' => $msg], 502);\n        }\n",
  "        if (str_starts_with($msg, FormInstanceService::ERR_APPROVAL_SYNC_FAILED)) {\n            return response()->json(['message' => $msg, 'code' => 'APPROVAL_SYNC_FAILED', 'saved' => true], 502); // jdy2-base: field base\n        }\n"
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
