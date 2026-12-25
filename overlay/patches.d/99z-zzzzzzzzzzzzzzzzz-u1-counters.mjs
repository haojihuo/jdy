/**
 * 分文件补丁（2026-12-23）· 自动化第二期：跨表加减（表单服务 4 个上游文件、网关注册 1 行）
 * 叠在 u1-totals 之上，必须最后打。用到的类在 overlay：表单服务 app/Jdy2Counter/、网关 Jdy2CountersController 等。
 * 开关 config/jdy2_counter.php 默认 off：不多查库，保存行为不变。重铺时先 undo 再打，不会重复插入。
 */
const OPS = [
 [
  "services/forms-service/app/Domain/Forms/FormDesignerDefinitionService.php",
  "        try {\n            $this->ensureMysqlTable($conn, $mysqlTable, $systemId);\n\n            $title = null;\n",
  "        try {\n            $this->ensureMysqlTable($conn, $mysqlTable, $systemId);\n            \\App\\Jdy2Counter\\CounterGuard::design($companyId, $conn, $systemId, $columnId, $schema); // jdy2-counter: 规则在用的字段不能删\n\n            $title = null;\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "            [$rootValues, $subformValues] = $this->prepareWriteValues($definitionFieldSchema, $rootValues, $subformValues, in_array($readonlyMode, ['create', 'none'], true) ? $readonlyMode : 'create'); // jdy2-overlay: docgen readonly mode (use)\n",
  "            [$rootValues, $subformValues] = $this->prepareWriteValues($definitionFieldSchema, $rootValues, $subformValues, in_array($readonlyMode, ['create', 'none'], true) ? $readonlyMode : 'create'); // jdy2-overlay: docgen readonly mode (use)\n            $counterGuard = \\App\\Jdy2Counter\\CounterGuard::of($companyId, $conn, $systemId, $columnId); // jdy2-counter: controlled —— 由系统加减的数从 0 起，不收填的\n            $rootValues = $counterGuard->create($rootValues);\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "                fn (): array => $this->loadDefinitionFieldSchema($dbName, $systemId, (string) ($def->mongo_object_id ?? '')));\n",
  "                fn (): array => $this->loadDefinitionFieldSchema($dbName, $systemId, (string) ($def->mongo_object_id ?? '')));\n            if ($status === 'submitted') { // jdy2-counter: formula —— 加减的数量是公式的，由服务端算\n                [$rootValues, $subformValues] = $counterGuard->formulas($definitionFieldSchema, true, '', [], static fn (): array => [], $rootValues, $subformValues);\n            }\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "                }\n            }\n\n            // 1) Mongo: 主单\n",
  "                }\n            }\n\n            // jdy2-counter: create —— 先照规则算好要加减多少：没填数量、选错记录、暂停中的在这里就拦下，什么都不写\n            $counter = \\App\\Jdy2Counter\\CounterOp::forCreate($companyId, $conn, $systemId, $columnId, $createdBy, $status, is_array($rootValues) ? $rootValues : [], $subformValues, $counterGuard->rules());\n            $counter->assertNoApproval($approvalRequired);\n\n            // 1) Mongo: 主单\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "                \\App\\Jdy2Automation\\RecordEvents::commit($conn, $companyId, $systemId, $columnId, $mongoInstanceId, $createdBy,\n",
  "                // jdy2-counter: create —— 扣数和索引行转正在同一个事务里，不够就一起回滚，走下面原来的补偿\n                $counter->create($mongoInstanceId, fn () => \\App\\Jdy2Automation\\RecordEvents::commit($conn, $companyId, $systemId, $columnId, $mongoInstanceId, $createdBy,\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "                    ]));\n",
  "                    ])));\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "\n            return [\n                'instance_id' => $mongoInstanceId,\n",
  "\n            return $counter->warnings() + $counterGuard->notice() + [\n                'instance_id' => $mongoInstanceId,\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "            $rootValues = \\App\\Jdy2\\InstanceWritePolicy::dropSerials($jdy2Schema, $rootValues);\n",
  "            $rootValues = \\App\\Jdy2\\InstanceWritePolicy::dropSerials($jdy2Schema, $rootValues);\n            $counterGuard = \\App\\Jdy2Counter\\CounterGuard::of($companyId, $conn, (int) ($main['system_id'] ?? 0), (int) ($main['column_id'] ?? 0)); // jdy2-counter: controlled —— 由系统加减的数保持原样\n            $rootValues = $counterGuard->update($rootValues, $oldRootValues);\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "                fn (): array => $this->loadDefinitionFieldSchema($dbName, $systemId, $guardObjectId));\n",
  "                fn (): array => $this->loadDefinitionFieldSchema($dbName, $systemId, $guardObjectId));\n            // jdy2-counter: formula —— 加减的数量是公式的，由服务端算\n            if ($submitMode === 'submit' || (($submitMode === null || $submitMode === '') && $previousStatusForPush === 'submitted')) {\n                [$rootValues, $subformValues] = $counterGuard->formulas($jdy2Schema, $previousStatusForPush !== 'submitted', $mongoInstanceId, $oldRootValues,\n                    fn (): array => $this->loadSubformValuesForInstances($dbName, $ctx['linesColl'], [$ctx['instanceOid']])[strtolower($mongoInstanceId)] ?? [], $rootValues, $subformValues);\n            }\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "                        true\n                    );\n                }\n",
  "                        true\n                    );\n                    $newSerials = array_keys(array_filter($set['root_values'], static fn ($v, $k): bool => $v !== ($mergedRootValues[$k] ?? null), ARRAY_FILTER_USE_BOTH)); // jdy2-auto: 这次刚领的流水号\n                }\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "\n            // jdy2-auto: 连点两下 —— 要回「被他人修改」之前再看一眼：库里的状态和内容已经就是这次要存的，算成功，后面的明细、推送、启流都不再做一遍。\n",
  "\n            // jdy2-rowver: 带着打开时间来换整张明细，而别人正在改其中一行：现在读到的版本号可能还是旧的，等他写完再存\n            $rowSafe = $expectedUpdatedAt !== null && $expectedUpdatedAt !== '' && array_filter((array) $subformValues, 'is_array') !== [];\n            if ($rowSafe && \\App\\Jdy2\\FieldBase::linesBusy($main)) {\n                throw new \\RuntimeException(self::ERR_INSTANCE_STALE);\n            }\n\n            // jdy2-counter: update —— 存完以后应该算多少；没有规则的表单是空操作\n            $counter = \\App\\Jdy2Counter\\CounterOp::forChange($companyId, $conn, $main, $mongoInstanceId, $actorId, $status ?? $previousStatus, $set['root_values'] ?? $oldRootValues,\n                fn (): array => array_replace($this->loadSubformValuesForInstances($dbName, $ctx['linesColl'], [$ctx['instanceOid']])[strtolower($mongoInstanceId)] ?? [], array_filter((array) $subformValues, 'is_array')), 'edit', $counterGuard->rules());\n            $counter->assertNoApproval($approvalRequired);\n\n            // jdy2-auto: 连点两下 —— 要回「被他人修改」之前再看一眼：库里的状态和内容已经就是这次要存的，算成功，后面的明细、推送、启流都不再做一遍。\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "                && \\App\\Jdy2\\GuardedInstanceWrite::alreadySaved($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $main, $set);\n",
  "                && \\App\\Jdy2\\GuardedInstanceWrite::alreadySaved($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $main, $set, $newSerials ?? []);\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "            // 放在所有校验之后，校验失败不应刷新版本，否则用户改正后重试会被误判为冲突\n            if ($expectedUpdatedAt !== null && $expectedUpdatedAt !== '') {\n                try {\n                    $this->claimInstanceVersion($conn, $ctx['indexTable'], $ctx['idx'], $expectedUpdatedAt);\n                } catch (\\RuntimeException $stale) {\n                    if ($stale->getMessage() === self::ERR_INSTANCE_STALE && $settled()) {\n                        return $done();\n                    }\n                    throw $stale;\n                }\n            } elseif (property_exists($ctx['idx'], 'version')) {\n                // jdy2-auto: guarded write —— 没带打开时间的保存也先占一个版本：正文写了、索引行还没更新的这一下，别人拿旧的打开时间来存才拦得住\n                DB::connection($conn)->table($ctx['indexTable'])->where('id', (int) $ctx['idx']->id)\n                    ->update(['version' => DB::raw('`version` + 1'), 'updated_at' => \\App\\Jdy2\\GuardedInstanceWrite::nextUpdatedAt($conn)]);\n            }\n\n            // jdy2-base: field base —— 要写明细的，先在主单上留记号，写完归零\n            $linesToken = array_filter((array) $subformValues, 'is_array') === [] ? '' : bin2hex(random_bytes(8));\n\n            // jdy2-auto: guarded write —— 状态、内容还是上面检查时的样子才写；明细、索引行、提交记录、审批都在它后面，没写成就都不会发生\n            if (! \\App\\Jdy2\\GuardedInstanceWrite::write($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $main, $set + \\App\\Jdy2\\FieldBase::linesMark($linesToken), ($base?->where($main) ?? []) + ($linesRead ? \\App\\Jdy2\\FieldBase::linesWhere($main) : []))) {\n                if ($settled()) {\n                    return $done();\n                }\n                throw new \\RuntimeException(self::ERR_INSTANCE_STALE);\n            }\n\n            if (is_array($subformValues)) {\n                $createdBy = (int) ($main['created_by'] ?? 0);\n                foreach ($subformValues as $subformFieldId => $rows) {\n                    if (! is_string($subformFieldId) && ! is_int($subformFieldId)) {\n                        continue;\n                    }\n                    $fieldId = trim((string) $subformFieldId);\n                    if ($fieldId === '' || ! is_array($rows)) {\n                        continue;\n                    }\n                    $this->replaceSubformValuesForInstance(\n                        $dbName,\n                        $ctx['linesColl'],\n                        $ctx['instanceOid'],\n                        $fieldId,\n                        $rows,\n                        $createdBy\n                    );\n                }\n                \\App\\Jdy2\\FieldBase::linesDone($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $linesToken); // jdy2-base: field base\n            }\n\n",
  "            // 放在所有校验之后，校验失败不应刷新版本，否则用户改正后重试会被误判为冲突\n            // jdy2-counter: claim —— 「够不够」也是校验：先只比打开时间（不写库），占到数以后再抢版本；抢不到就把占的放开\n            $claim = function (bool $only) use ($conn, $ctx, $expectedUpdatedAt, $settled, $done): ?array {\n                if ($expectedUpdatedAt !== null && $expectedUpdatedAt !== '') {\n                    try {\n                        $this->claimInstanceVersion($conn, $ctx['indexTable'], $ctx['idx'], $expectedUpdatedAt, $only);\n                    } catch (\\RuntimeException $stale) {\n                        if ($stale->getMessage() === self::ERR_INSTANCE_STALE && $settled()) {\n                            return $done();\n                        }\n                        throw $stale;\n                    }\n                } elseif (! $only && property_exists($ctx['idx'], 'version')) {\n                    // jdy2-auto: guarded write —— 没带打开时间的保存也先占一个版本：正文写了、索引行还没更新的这一下，别人拿旧的打开时间来存才拦得住\n                    DB::connection($conn)->table($ctx['indexTable'])->where('id', (int) $ctx['idx']->id)\n                        ->update(['version' => DB::raw('`version` + 1'), 'updated_at' => \\App\\Jdy2\\GuardedInstanceWrite::nextUpdatedAt($conn)]);\n                }\n\n                return null;\n            };\n            if (($same = $claim(true)) !== null) {\n                return $same;\n            }\n\n            // jdy2-base: field base —— 要写明细的，先在主单上留记号，写完归零\n            $linesToken = array_filter((array) $subformValues, 'is_array') === [] ? '' : bin2hex(random_bytes(8));\n\n            // jdy2-counter: update —— 先占住，再写正文；没占到就不存\n            $firstSubmit = $status === 'submitted' && (string) ($ctx['idx']->status ?? '') !== 'submitted';\n            try {\n                $counter->hold(['table' => $ctx['indexTable'], 'id' => (int) $ctx['idx']->id, 'version' => property_exists($ctx['idx'], 'version'),\n                    'status' => $status !== null && ! ($status === 'draft' && (string) ($ctx['idx']->status ?? '') === 'draft') ? $status : null,\n                    'event' => $firstSubmit && \\App\\Jdy2Automation\\RecordEvents::sourceOf() !== null]);\n            } catch (\\App\\Jdy2Counter\\CounterRejected $busy) {\n                if ($busy->reason === \\App\\Jdy2Counter\\CounterRejected::BUSY && $settled()) {\n                    return $done();\n                }\n                throw $busy;\n            }\n            try {\n                $same = $claim(false);\n            } catch (\\Throwable $e) {\n                $counter->cancel();\n                throw $e;\n            }\n            if ($same !== null) {\n                $counter->cancel();\n\n                return $same;\n            }\n\n            // jdy2-lines: queue —— 整张明细是先删后插，两个人同时存会互相插进对方的行：从写主单到明细写完排队，后存的整张盖掉先存的\n            $linesQueue = \\App\\Jdy2\\FieldBase::queue($linesToken, $dbName, $mongoInstanceId);\n            try {\n                // jdy2-auto: guarded write —— 状态、内容还是上面检查时的样子才写；明细、索引行、提交记录、审批都在它后面，没写成就都不会发生\n                if (! \\App\\Jdy2\\GuardedInstanceWrite::write($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $main, $set + \\App\\Jdy2\\FieldBase::linesMark($linesToken) + $counter->marks(), ($base?->where($main) ?? []) + ($linesRead || $rowSafe ? \\App\\Jdy2\\FieldBase::linesWhere($main) : []) + $counter->where())) {\n                    $counter->cancel(); // jdy2-counter\n                    if ($settled()) {\n                        return $done();\n                    }\n                    throw new \\RuntimeException(self::ERR_INSTANCE_STALE);\n                }\n\n                if (is_array($subformValues)) {\n                    $createdBy = (int) ($main['created_by'] ?? 0);\n                    foreach ($subformValues as $subformFieldId => $rows) {\n                        if (! is_string($subformFieldId) && ! is_int($subformFieldId)) {\n                            continue;\n                        }\n                        $fieldId = trim((string) $subformFieldId);\n                        if ($fieldId === '' || ! is_array($rows)) {\n                            continue;\n                        }\n                        $this->replaceSubformValuesForInstance(\n                            $dbName,\n                            $ctx['linesColl'],\n                            $ctx['instanceOid'],\n                            $fieldId,\n                            $rows,\n                            $createdBy\n                        );\n                    }\n                    \\App\\Jdy2\\FieldBase::linesDone($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $linesToken); // jdy2-base: field base\n                }\n            } finally {\n                $linesQueue();\n            }\n\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "            \\App\\Jdy2Automation\\RecordEvents::commit($conn, $companyId, (int) ($main['system_id'] ?? $systemId), (int) ($main['column_id'] ?? 0), $mongoInstanceId, $actorId,\n                $status === 'submitted' && (string) ($ctx['idx']->status ?? '') !== 'submitted', \\App\\Jdy2Automation\\RecordEvents::sourceOf(),\n",
  "            // jdy2-counter: update —— 落账和更新索引行在同一个事务里\n            $counter->settle(fn () => \\App\\Jdy2Automation\\RecordEvents::commit($conn, $companyId, (int) ($main['system_id'] ?? $systemId), (int) ($main['column_id'] ?? 0), $mongoInstanceId, $actorId,\n                $firstSubmit, \\App\\Jdy2Automation\\RecordEvents::sourceOf(),\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "                ->update($mysqlUpdate));\n",
  "                ->update($mysqlUpdate)));\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "\n            if ($draftIgnored) { // jdy2-auto: draft keep\n",
  "\n            $detail += $counter->warnings() + $counterGuard->notice(); // jdy2-counter\n            if ($draftIgnored) { // jdy2-auto: draft keep\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "\n    /** jdy2-auto: guarded write —— 改明细前确认主单还是检查时的样子（状态变了、内容变了都不行），顺带记下修改时刻 */\n    private function assertUnchangedForLines(array $ctx, string $dbName, string $mongoInstanceId): null\n    {\n        $root = is_array($ctx['main']['root_values'] ?? null) ? $ctx['main']['root_values'] : [];\n",
  "\n    /** jdy2-counter: lines —— 单独改明细：$edit 拿到现有的明细行，返回改完以后的 */\n    private function jdy2LineCounter(int $companyId, array $ctx, string $mongoInstanceId, int $actorId, \\Closure $edit): \\App\\Jdy2Counter\\CounterOp\n    {\n        $counter = \\App\\Jdy2Counter\\CounterOp::forChange($companyId, $ctx['conn'], $ctx['main'], $mongoInstanceId, $actorId, (string) ($ctx['main']['status'] ?? ''),\n            is_array($ctx['main']['root_values'] ?? null) ? $ctx['main']['root_values'] : [],\n            function () use ($ctx, $edit): array {\n                $out = [];\n                foreach ($edit($this->mongoWriter->findLimitedSorted($ctx['dbName'], $ctx['linesColl'], ['instance_id' => $ctx['instanceOid']], ['subform_field_id' => 1, 'line_no' => 1],\n                    max(1, (int) config('forms.instance_list_max_lines', 20000)))) as $l) {\n                    $out[(string) ($l['subform_field_id'] ?? '')][] = (array) ($l['values'] ?? []);\n                }\n\n                return $out;\n            });\n        $counter->assertNoFormula(static fn (): array => \\App\\Jdy2\\InstanceWritePolicy::schema($companyId, (int) ($ctx['main']['system_id'] ?? 0), (int) ($ctx['main']['column_id'] ?? 0), []));\n\n        return $counter;\n    }\n\n    /** jdy2-auto: guarded write —— 改明细前确认主单还是检查时的样子（状态变了、内容变了都不行），顺带记下修改时刻 */\n    private function assertUnchangedForLines(array $ctx, string $dbName, string $mongoInstanceId, \\App\\Jdy2Counter\\CounterOp $counter): null\n    {\n        $counter->hold(['table' => $ctx['indexTable'], 'id' => (int) $ctx['idx']->id, 'version' => false, 'status' => null, 'event' => false]); // jdy2-counter: lines\n        $root = is_array($ctx['main']['root_values'] ?? null) ? $ctx['main']['root_values'] : [];\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "            || ! \\App\\Jdy2\\GuardedInstanceWrite::write($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $ctx['main'], \\App\\Jdy2\\FieldBase::linesMark($this->jdy2LinesToken = bin2hex(random_bytes(8))))) {\n            throw new \\RuntimeException(self::ERR_INSTANCE_STALE);\n        }\n\n        return null;\n",
  "            || ! \\App\\Jdy2\\GuardedInstanceWrite::write($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $ctx['main'], \\App\\Jdy2\\FieldBase::rowMark($this->jdy2LinesToken = bin2hex(random_bytes(8))) + $counter->marks(), \\App\\Jdy2\\FieldBase::rowWhere($ctx['main']) + $counter->where())) {\n            $counter->cancel(); // jdy2-counter: lines\n            throw new \\RuntimeException(self::ERR_INSTANCE_STALE);\n        }\n        \\App\\Jdy2\\InstanceWriteState::bump($ctx['conn'], $ctx['indexTable'], $ctx['idx']); // jdy2-rowver: 正在整单保存的人抢不到版本，不会用旧明细盖掉这一行\n\n        return null;\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "            if (! \\App\\Jdy2\\GuardedInstanceWrite::unchangedSinceSeen(request(), $mongoInstanceId, $ctx['main'], self::STATUS_DELETED, $seenRoot)\n                || ! \\App\\Jdy2\\GuardedInstanceWrite::write($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $ctx['main'], ['status' => self::STATUS_DELETED])) {\n",
  "            \\App\\Jdy2Counter\\CounterGuard::assertDeletable($companyId, $conn, (int) ($ctx['main']['system_id'] ?? 0), (int) ($ctx['main']['column_id'] ?? 0), $mongoInstanceId); // jdy2-counter: delete\n            // jdy2-counter: delete —— 删掉就全退；退完会超上限的在这里拦下\n            $counter = \\App\\Jdy2Counter\\CounterOp::forChange($companyId, $conn, $ctx['main'], $mongoInstanceId, (int) request()->headers->get('X-User-Id', 0), self::STATUS_DELETED, $seenRoot, static fn (): array => [], 'delete');\n            if (! \\App\\Jdy2\\GuardedInstanceWrite::unchangedSinceSeen(request(), $mongoInstanceId, $ctx['main'], self::STATUS_DELETED, $seenRoot)) {\n                throw new \\RuntimeException(self::ERR_INSTANCE_STALE);\n            }\n            $counter->hold(['table' => $ctx['indexTable'], 'id' => (int) $ctx['idx']->id, 'version' => false, 'status' => self::STATUS_DELETED, 'event' => false]);\n            if (! \\App\\Jdy2\\GuardedInstanceWrite::write($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $ctx['main'], ['status' => self::STATUS_DELETED] + $counter->marks(), $counter->where())) {\n                $counter->cancel();\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "            }\n\n            DB::connection($conn)->table($ctx['indexTable'])\n                ->where('id', (int) $ctx['idx']->id)\n",
  "            }\n\n            $counter->settle(fn () => DB::connection($conn)->table($ctx['indexTable'])\n                ->where('id', (int) $ctx['idx']->id)\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "                    'updated_at' => now(),\n                ]);\n",
  "                    'updated_at' => now(),\n                ]));\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "\n            $this->assertUnchangedForLines($ctx, $dbName, $mongoInstanceId); // jdy2-auto: guarded write\n            $last = $this->mongoWriter->findPaged($dbName, $linesColl, $filter, ['line_no' => -1], 0, 1);\n",
  "\n            $counter = $this->jdy2LineCounter($companyId, $ctx, $mongoInstanceId, $createdBy, static fn (array $l): array => [...$l, ['subform_field_id' => $subformFieldId, 'values' => $values]]); // jdy2-counter: lines\n            $this->assertUnchangedForLines($ctx, $dbName, $mongoInstanceId, $counter); // jdy2-auto: guarded write\n            $last = $this->mongoWriter->findPaged($dbName, $linesColl, $filter, ['line_no' => -1], 0, 1);\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "                'created_by' => $createdBy,\n            ]);\n\n            \\App\\Jdy2\\FieldBase::linesDone($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $this->jdy2LinesToken); // jdy2-base: field base\n            DB::connection($conn)->table($ctx['indexTable'])\n                ->where('id', (int) $ctx['idx']->id)\n                ->update(['updated_at' => \\App\\Jdy2\\GuardedInstanceWrite::nextUpdatedAt($conn)]);\n",
  "                'created_by' => $createdBy,\n            ]);\n\n            \\App\\Jdy2\\FieldBase::linesDone($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $this->jdy2LinesToken); // jdy2-base: field base\n            $counter->settle(fn () => DB::connection($conn)->table($ctx['indexTable']) // jdy2-counter: lines\n                ->where('id', (int) $ctx['idx']->id)\n                ->update(['updated_at' => \\App\\Jdy2\\GuardedInstanceWrite::nextUpdatedAt($conn)]));\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "\n            $this->mongoWriter->updateById($dbName, $linesColl, $mongoLineId, [\n",
  "\n            $counter = $this->jdy2LineCounter($companyId, $ctx, $mongoInstanceId, $actorId, static fn (array $l): array => array_map( // jdy2-counter: lines\n                static fn (array $x): array => (string) ($x['_id'] ?? '') === strtolower($mongoLineId) ? ['values' => $values] + $x : $x, $l));\n            $this->mongoWriter->updateById($dbName, $linesColl, $mongoLineId, [\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "                'values' => $this->assertUnchangedForLines($ctx, $dbName, $mongoInstanceId) ?? $values,\n            ]);\n\n            \\App\\Jdy2\\FieldBase::linesDone($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $this->jdy2LinesToken); // jdy2-base: field base\n            DB::connection($conn)->table($ctx['indexTable'])\n                ->where('id', (int) $ctx['idx']->id)\n                ->update(['updated_at' => \\App\\Jdy2\\GuardedInstanceWrite::nextUpdatedAt($conn)]);\n",
  "                'values' => $this->assertUnchangedForLines($ctx, $dbName, $mongoInstanceId, $counter) ?? $values,\n            ]);\n\n            \\App\\Jdy2\\FieldBase::linesDone($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $this->jdy2LinesToken); // jdy2-base: field base\n            $counter->settle(fn () => DB::connection($conn)->table($ctx['indexTable']) // jdy2-counter: lines\n                ->where('id', (int) $ctx['idx']->id)\n                ->update(['updated_at' => \\App\\Jdy2\\GuardedInstanceWrite::nextUpdatedAt($conn)]));\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "\n            $this->assertUnchangedForLines($ctx, $dbName, $mongoInstanceId); // jdy2-auto: guarded write\n            $this->mongoWriter->deleteById($dbName, $mongoLineId, $linesColl);\n\n            \\App\\Jdy2\\FieldBase::linesDone($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $this->jdy2LinesToken); // jdy2-base: field base\n            DB::connection($conn)->table($ctx['indexTable'])\n                ->where('id', (int) $ctx['idx']->id)\n                ->update(['updated_at' => \\App\\Jdy2\\GuardedInstanceWrite::nextUpdatedAt($conn)]);\n",
  "\n            $counter = $this->jdy2LineCounter($companyId, $ctx, $mongoInstanceId, $actorId, static fn (array $l): array => array_values(array_filter( // jdy2-counter: lines\n                $l, static fn (array $x): bool => (string) ($x['_id'] ?? '') !== strtolower($mongoLineId))));\n            $this->assertUnchangedForLines($ctx, $dbName, $mongoInstanceId, $counter); // jdy2-auto: guarded write\n            $this->mongoWriter->deleteById($dbName, $mongoLineId, $linesColl);\n\n            \\App\\Jdy2\\FieldBase::linesDone($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $this->jdy2LinesToken); // jdy2-base: field base\n            $counter->settle(fn () => DB::connection($conn)->table($ctx['indexTable']) // jdy2-counter: lines\n                ->where('id', (int) $ctx['idx']->id)\n                ->update(['updated_at' => \\App\\Jdy2\\GuardedInstanceWrite::nextUpdatedAt($conn)]));\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "        if ($grant['mode'] === self::EDIT_FREE) {\n            throw new \\RuntimeException($denied->getMessage());\n",
  "        if ($grant['mode'] === self::EDIT_FREE) {\n            if (! $this->isOwnRevokedDraft($ctx, $companyId, $mongoInstanceId, $actorId)) { // jdy2-revoked: own draft\n                throw new \\RuntimeException($denied->getMessage());\n            }\n            $grant['mode'] = self::EDIT_REVOKED;\n"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "        return [$ctx, $grant];\n",
  "        return [$ctx, $grant];\n    }\n\n    /**\n     * jdy2-revoked: own draft —— 自己撤回的审批单，先存了一次草稿，还是自己的单。\n     *\n     * 存过草稿，状态就从「已提交」变成「草稿」，不再去问审批；只能新增、看不到数据的人就再也提交不了。\n     * 只在按数据范围查不到时才多问这一次；从没进过审批的草稿、别人撤回的、问不到结论的，一律不放行。\n     *\n     * @param  array{main: array<string, mixed>, conn: string}  $ctx\n     */\n    private function isOwnRevokedDraft(array $ctx, int $companyId, string $mongoInstanceId, int $actorId): bool\n    {\n        $main = $ctx['main'];\n        $systemId = (int) ($main['system_id'] ?? 0);\n        $columnId = (int) ($main['column_id'] ?? 0);\n        if ($actorId <= 0 || $columnId <= 0 || (string) ($main['status'] ?? '') !== 'draft' || ! $this->isFlowFormColumn($ctx['conn'], $systemId, $columnId)) {\n            return false;\n        }\n        $state = $this->workflowRuntime->instanceState($companyId, $systemId, $mongoInstanceId, $actorId);\n\n        return ($state['ok'] ?? false) === true && ($state['status'] ?? null) === 'revoked' && (int) ($state['initiator_id'] ?? 0) === $actorId;\n"
 ],
 [
  "services/forms-service/app/Http/Controllers/FormDesignerDefinitionsController.php",
  "        return response()->json($result);\n",
  "        // jdy2-counter: 由系统加减的数，页面上只读；没有就不带这一项\n        $computed = \\App\\Jdy2Counter\\CounterGuard::fieldIds($companyId, (int) ($result['definition']['system_id'] ?? 0), (int) ($result['definition']['column_id'] ?? 0));\n\n        return response()->json($result + ($computed === [] ? [] : ['counter_fields' => $computed]));\n"
 ],
 [
  "services/forms-service/app/Http/Controllers/FormInstancesController.php",
  "                (int) $request->headers->get('X-System-Id', 0)\n            );\n        } catch (\\RuntimeException $e) {\n",
  "                (int) $request->headers->get('X-System-Id', 0)\n            );\n        } catch (\\App\\Jdy2Counter\\CounterRejected $e) { // jdy2-counter\n            return $e->toResponse();\n        } catch (\\RuntimeException $e) {\n"
 ],
 [
  "services/forms-service/app/Http/Controllers/FormInstancesController.php",
  "        }\n        $msg = $e->getMessage();\n",
  "        }\n        if ($e instanceof \\App\\Jdy2Counter\\CounterRejected) { // jdy2-counter\n            return $e->toResponse();\n        }\n        $msg = $e->getMessage();\n"
 ],
 [
  "backend/bootstrap/providers.php",
  "\n];",
  "\n    App\\Providers\\Jdy2CountersServiceProvider::class, // jdy2-counter: gateway\n];"
 ],
 [
  "services/forms-service/app/Domain/Forms/FormInstanceService.php",
  "    private function claimInstanceVersion(string $conn, string $indexTable, object $idx, string $expectedUpdatedAt): void\n    {\n        try {\n            $expected = Carbon::parse($expectedUpdatedAt)->getTimestamp();\n        } catch (\\Throwable) {\n            throw new \\InvalidArgumentException('expected_updated_at is not a valid datetime');\n        }\n\n        $current = $idx->updated_at ?? null;\n        if ($current === null) {\n            return;\n        }\n        if (Carbon::parse((string) $current)->getTimestamp() !== $expected) {\n            throw new \\RuntimeException(self::ERR_INSTANCE_STALE);\n        }\n\n",
  "    private function claimInstanceVersion(string $conn, string $indexTable, object $idx, string $expectedUpdatedAt, bool $onlyCompare = false): void\n    {\n        try {\n            $expected = Carbon::parse($expectedUpdatedAt)->getTimestamp();\n        } catch (\\Throwable) {\n            throw new \\InvalidArgumentException('expected_updated_at is not a valid datetime');\n        }\n\n        $current = $idx->updated_at ?? null;\n        if ($current === null) {\n            return;\n        }\n        if (Carbon::parse((string) $current)->getTimestamp() !== $expected) {\n            throw new \\RuntimeException(self::ERR_INSTANCE_STALE);\n        }\n        if ($onlyCompare) { // jdy2-counter: claim —— 只比，不抢\n            return;\n        }\n\n"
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
