/**
 * 分文件补丁（2026-12-23）
 * 1. 普通表单已提交的单子不能变回草稿：修改时带 submit_mode=draft，内容照常保存、状态不动，返回里带 draft_ignored 和一句说明；
 *    公式、必填、校验规则都按「修改已提交的单」来查，不合规一样 422。本来就是草稿的、流程表单不受影响。
 * 2. 写入那一下单子要还是检查时看到的样子（App\\Jdy2\\GuardedInstanceWrite），中间被别人提交、修改、删除了就回 409，什么都不写。
 * 幂等。
 * 个别条目有第四项：overlay 里的整份文件已经换成新写法（单据回写的自动加减版，同样只往前走），和它一字不差就跳过；两种都对不上照旧报错。
 */
const OPS = [
  [
    "services/forms-service/app/Domain/Forms/FormInstanceService.php",
    "        $main = $ctx['main'];\n\n        $oldRootValues =",
    "        $main = $ctx['main'];\n        // jdy2-auto: draft keep —— 普通表单已经提交过的单子不能变回草稿：内容照常保存，状态不动，返回里说明（流程表单的退回、撤回各有各的路，不在这里管）。\n        // 从这里往下就是一次普通的「修改已提交的单」：公式、必填、不能选自己都照查；校验规则在 FormRulesGuard 里按同一个条件查\n        $draftIgnored = $submitMode === 'draft' && $grant['mode'] === self::EDIT_FREE && (string) ($main['status'] ?? '') === 'submitted';\n        if ($draftIgnored) {\n            $submitMode = null;\n        }\n\n        $oldRootValues ="
  ],
  [
    "services/forms-service/app/Domain/Forms/FormInstanceService.php",
    "            // 放在所有校验之后：校验失败不应刷新版本，否则用户改正后重试会被误判为冲突\n",
    "            // jdy2-auto: guarded write —— 校验规则查的时候看到的，和这里读到的不是一个样子：规则等于没查，不能存\n            if (! \\App\\Jdy2\\GuardedInstanceWrite::unchangedSinceSeen(request(), $mongoInstanceId, $main, $status ?? $previousStatus, $set['root_values'] ?? $oldRootValues)) {\n                throw new \\RuntimeException(self::ERR_INSTANCE_STALE);\n            }\n\n            // jdy2-auto: 连点两下 —— 要回「被他人修改」之前再看一眼：库里的状态和内容已经就是这次要存的，算成功，后面的明细、推送、启流都不再做一遍。\n            // 要启流的、审批里改的、带明细行的不算：那些不能只看主表\n            $settled = fn (): bool => ! $approvalRequired && ! $approverEdit && ! $returnedResubmit && ! $revokedResubmit\n                && array_filter((array) $subformValues, static fn ($rows): bool => is_array($rows)) === []\n                && \\App\\Jdy2\\GuardedInstanceWrite::alreadySaved($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $main, $set);\n            $done = function () use ($companyId, $definitionId, $mongoInstanceId, $systemId, $status, $previousStatus, $draftIgnored): array {\n                $detail = $this->getInstanceDetail($companyId, $definitionId, $mongoInstanceId, $systemId);\n                $detail['status'] = $status ?? $previousStatus;\n\n                return $detail + ($draftIgnored ? \\App\\Jdy2\\GuardedInstanceWrite::DRAFT_IGNORED : []);\n            };\n\n            // 放在所有校验之后，校验失败不应刷新版本，否则用户改正后重试会被误判为冲突\n"
  ],
  [
    "services/forms-service/app/Domain/Forms/FormInstanceService.php",
    "                $this->claimInstanceVersion($conn, $ctx['indexTable'], $ctx['idx'], $expectedUpdatedAt);\n            }\n",
    "                try {\n                    $this->claimInstanceVersion($conn, $ctx['indexTable'], $ctx['idx'], $expectedUpdatedAt);\n                } catch (\\RuntimeException $stale) {\n                    if ($stale->getMessage() === self::ERR_INSTANCE_STALE && $settled()) {\n                        return $done();\n                    }\n                    throw $stale;\n                }\n            } elseif (property_exists($ctx['idx'], 'version')) {\n                // jdy2-auto: guarded write —— 没带打开时间的保存也先占一个版本：正文写了、索引行还没更新的这一下，别人拿旧的打开时间来存才拦得住\n                DB::connection($conn)->table($ctx['indexTable'])->where('id', (int) $ctx['idx']->id)\n                    ->update(['version' => DB::raw('`version` + 1'), 'updated_at' => \\App\\Jdy2\\GuardedInstanceWrite::nextUpdatedAt($conn)]);\n            }\n"
  ],
  [
    "services/forms-service/app/Domain/Forms/FormInstanceService.php",
    "            if ($set !== []) {\n                $this->mongoWriter->updateById($dbName, $ctx['instancesColl'], $mongoInstanceId, $set);\n            }\n",
    "            // jdy2-auto: guarded write —— 状态、内容还是上面检查时的样子才写；明细、索引行、提交记录、审批都在它后面，没写成就都不会发生\n            if (! \\App\\Jdy2\\GuardedInstanceWrite::write($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $main, $set)) {\n                if ($settled()) {\n                    return $done();\n                }\n                throw new \\RuntimeException(self::ERR_INSTANCE_STALE);\n            }\n"
  ],
  [
    "services/forms-service/app/Domain/Forms/FormInstanceService.php",
    "            $mysqlUpdate = ['updated_at' => now()];",
    "            $mysqlUpdate = ['updated_at' => \\App\\Jdy2\\GuardedInstanceWrite::nextUpdatedAt($conn)];"
  ],
  [
    "services/forms-service/app/Domain/Forms/FormInstanceService.php",
    "            if ($status !== null) {\n                $mysqlUpdate['status'] = $status;",
    "            // 索引行本来就是草稿就不再写一遍草稿，免得盖掉别人刚写的「已提交」\n            if ($status !== null && ! ($status === 'draft' && (string) ($ctx['idx']->status ?? '') === 'draft')) {\n                $mysqlUpdate['status'] = $status;"
  ],
  [
    "services/forms-service/app/Domain/Forms/FormInstanceService.php",
    "                ->where('id', (int) $ctx['idx']->id)\n                ->update($mysqlUpdate)",
    "                ->where('id', (int) $ctx['idx']->id)\n                ->where('status', '!=', self::STATUS_DELETED) // 刚被删掉的不能写回「已提交」\n                ->update($mysqlUpdate)"
  ],
  [
    "services/forms-service/app/Domain/Forms/FormInstanceService.php",
    "                $finalStatus === 'submitted' && $previousStatusForPush !== 'submitted',\n                $formKeyForPush,\n                $fieldSchema,\n                [\n                    'created_by' => $detail['created_by'] ?? null,\n                    'created_at' => $detail['created_at'] ?? null,\n                    'updated_at' => $detail['updated_at'] ?? null,\n                ]\n            );\n\n            return $detail;\n        } finally {",
    "                $finalStatus === 'submitted' && $previousStatusForPush !== 'submitted',\n                $formKeyForPush,\n                $fieldSchema,\n                [\n                    'created_by' => $detail['created_by'] ?? null,\n                    'created_at' => $detail['created_at'] ?? null,\n                    'updated_at' => $detail['updated_at'] ?? null,\n                ]\n            );\n\n            if ($draftIgnored) { // jdy2-auto: draft keep\n                $detail += \\App\\Jdy2\\GuardedInstanceWrite::DRAFT_IGNORED;\n            }\n\n            return $detail;\n        } finally {"
  ],
  [
    "services/forms-service/app/Domain/Forms/FormInstanceService.php",
    "            $this->mongoWriter->updateById($dbName, $ctx['instancesColl'], $mongoInstanceId, [\n                'status' => self::STATUS_DELETED,\n            ]);\n",
    "            // jdy2-auto: guarded write —— 能不能删是看着刚才的状态和内容定的，变了就不删\n            $seenRoot = is_array($ctx['main']['root_values'] ?? null) ? $ctx['main']['root_values'] : [];\n            if (! \\App\\Jdy2\\GuardedInstanceWrite::unchangedSinceSeen(request(), $mongoInstanceId, $ctx['main'], self::STATUS_DELETED, $seenRoot)\n                || ! \\App\\Jdy2\\GuardedInstanceWrite::write($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $ctx['main'], ['status' => self::STATUS_DELETED])) {\n                throw new \\RuntimeException(self::ERR_INSTANCE_STALE);\n            }\n"
  ],
  [
    "services/forms-service/app/Domain/Forms/FormInstanceService.php",
    "\n\n            $last = $this->mongoWriter->findPaged($dbName, $linesColl, $filter, ['line_no' => -1], 0, 1);",
    "\n\n            $this->assertUnchangedForLines($ctx, $dbName, $mongoInstanceId); // jdy2-auto: guarded write\n            $last = $this->mongoWriter->findPaged($dbName, $linesColl, $filter, ['line_no' => -1], 0, 1);"
  ],
  [
    "services/forms-service/app/Domain/Forms/FormInstanceService.php",
    "                'values' => $values,\n            ]);\n\n            DB::connection($conn)",
    "                // jdy2-auto: guarded write —— 写之前先确认主单没变\n                'values' => $this->assertUnchangedForLines($ctx, $dbName, $mongoInstanceId) ?? $values,\n            ]);\n\n            DB::connection($conn)"
  ],
  [
    "services/forms-service/app/Domain/Forms/FormInstanceService.php",
    "\n\n            $this->mongoWriter->deleteById($dbName, $mongoLineId, $linesColl);",
    "\n\n            $this->assertUnchangedForLines($ctx, $dbName, $mongoInstanceId); // jdy2-auto: guarded write\n            $this->mongoWriter->deleteById($dbName, $mongoLineId, $linesColl);"
  ],
  [
    "services/forms-service/app/Domain/Forms/FormInstanceService.php",
    "                ->update(['updated_at' => now()]);\n\n            return [\n                'mongo_line_id' => $mongoLineId,\n                'line_no' => $lineNo,",
    "                ->update(['updated_at' => \\App\\Jdy2\\GuardedInstanceWrite::nextUpdatedAt($conn)]);\n\n            return [\n                'mongo_line_id' => $mongoLineId,\n                'line_no' => $lineNo,"
  ],
  [
    "services/forms-service/app/Domain/Forms/FormInstanceService.php",
    "                ->update(['updated_at' => now()]);\n\n            return [\n                'mongo_line_id' => $mongoLineId,\n                'line_no' => (int) ($line['line_no'] ?? 0),",
    "                ->update(['updated_at' => \\App\\Jdy2\\GuardedInstanceWrite::nextUpdatedAt($conn)]);\n\n            return [\n                'mongo_line_id' => $mongoLineId,\n                'line_no' => (int) ($line['line_no'] ?? 0),"
  ],
  [
    "services/forms-service/app/Domain/Forms/FormInstanceService.php",
    "            $this->mongoWriter->deleteById($dbName, $mongoLineId, $linesColl);\n\n            DB::connection($conn)->table($ctx['indexTable'])\n                ->where('id', (int) $ctx['idx']->id)\n                ->update(['updated_at' => now()]);",
    "            $this->mongoWriter->deleteById($dbName, $mongoLineId, $linesColl);\n\n            DB::connection($conn)->table($ctx['indexTable'])\n                ->where('id', (int) $ctx['idx']->id)\n                ->update(['updated_at' => \\App\\Jdy2\\GuardedInstanceWrite::nextUpdatedAt($conn)]);"
  ],
  [
    "services/forms-service/app/Domain/Forms/FormInstanceService.php",
    "            $this->mongoWriter->updateById($dbName, $this->instancesColl($systemId), $formInstanceId, ['status' => 'draft']);\n",
    "            // jdy2-auto: guarded write —— 只改状态，不碰内容。单子还是「已提交」、审批那边确实没有在办的才退；内容刚被别人改过，就重新看一遍两边再退\n            for ($try = 0, $back = false; $try < 5 && ! $back; $try++) {\n                $now = $this->mongoWriter->findOneById($dbName, $this->instancesColl($systemId), $formInstanceId);\n                if ((string) ($now['status'] ?? '') !== 'submitted' || ($try > 0 && ! $this->jdy2NoApprovalRunning($companyId, $systemId, $formInstanceId))) {\n                    return $result;\n                }\n                $back = \\App\\Jdy2\\GuardedInstanceWrite::write($this->connections->buildMongoDsn(), $dbName, $this->instancesColl($systemId), $formInstanceId, $now, ['status' => 'draft']);\n            }\n            if (! $back) {\n                throw new \\RuntimeException('单子一直在被修改，没能退回草稿');\n            }\n"
  ],
  [
    "services/forms-service/app/Domain/Forms/FormInstanceService.php",
    "                ->update(['status' => 'draft', 'updated_at' => now()]);\n\n            $result['reverted_to_draft'] = true;\n",
    "                ->update(['status' => 'draft', 'updated_at' => now()]);\n\n            // jdy2-auto: guarded write —— 退完再问一次：别人的那次提交正好在这中间发起成功了，就改回「已提交」\n            $state = $this->workflowRuntime->instanceState($companyId, $systemId, $formInstanceId);\n            if (($state['ok'] ?? false) === true && ! in_array($state['status'] ?? null, [null, 'revoked'], true)) {\n                $this->jdy2KeepSubmitted($companyId, $systemId, $formInstanceId);\n\n                return $result;\n            }\n\n            $result['reverted_to_draft'] = true;\n"
  ],
  [
    "services/forms-service/app/Domain/Forms/FormInstanceService.php",
    "        if (! $failed) {\n            return $result;\n        }\n\n        $result['reverted_to_draft'] = false;\n",
    "        if (! $failed) {\n            // jdy2-auto: guarded write —— 审批发起成功了，单子却正好被另一次没发起成功的提交退成了草稿：改回来\n            try {\n                $this->jdy2KeepSubmitted($companyId, $systemId, $formInstanceId);\n            } catch (\\Throwable $e) {\n                \\Illuminate\\Support\\Facades\\Log::warning('forms.keep_submitted_failed', ['company_id' => $companyId, 'system_id' => $systemId, 'form_instance_id' => $formInstanceId, 'error' => $e->getMessage()]);\n            }\n\n            return $result;\n        }\n\n        $result['reverted_to_draft'] = false;\n"
  ],
  [
    "services/forms-service/app/Domain/Forms/FormInstanceService.php",
    "    /**\n     * 软删除实例（status=deleted）；列表与详情不再返回。\n     */\n",
    "    /** jdy2-auto: guarded write —— 审批那边确实没有在办的（问不到不算） */\n    private function jdy2NoApprovalRunning(int $companyId, int $systemId, string $formInstanceId): bool\n    {\n        $state = $this->workflowRuntime->instanceState($companyId, $systemId, $formInstanceId);\n\n        return ($state['ok'] ?? false) === true && in_array($state['status'] ?? null, [null, 'revoked'], true);\n    }\n\n    /** jdy2-auto: guarded write —— 审批已经在办，单子就得是「已提交」：被退成草稿的改回来，只改状态；删掉的不动 */\n    private function jdy2KeepSubmitted(int $companyId, int $systemId, string $formInstanceId): void\n    {\n        $dbName = $this->connections->tenantMysqlDatabaseName($companyId);\n        for ($try = 0, $ok = false; $try < 5 && ! $ok; $try++) {\n            $now = $this->mongoWriter->findOneById($dbName, $this->instancesColl($systemId), $formInstanceId);\n            if (! in_array((string) ($now['status'] ?? ''), ['draft', 'submitted'], true)) {\n                return;\n            }\n            $ok = $now['status'] === 'submitted'\n                || \\App\\Jdy2\\GuardedInstanceWrite::write($this->connections->buildMongoDsn(), $dbName, $this->instancesColl($systemId), $formInstanceId, $now, ['status' => 'submitted']);\n        }\n        if (! $ok) {\n            throw new \\RuntimeException('单子一直在被修改，没能改回已提交');\n        }\n        DB::connection(TenantConnectionManager::MYSQL_CONNECTION)->table($this->indexTable($systemId))\n            ->where('mongo_instance_id', $formInstanceId)\n            ->where('status', 'draft')\n            ->update(['status' => 'submitted']);\n    }\n\n    /** jdy2-auto: guarded write —— 改明细前确认主单还是检查时的样子（状态变了、内容变了都不行），顺带记下修改时刻 */\n    private function assertUnchangedForLines(array $ctx, string $dbName, string $mongoInstanceId): null\n    {\n        $root = is_array($ctx['main']['root_values'] ?? null) ? $ctx['main']['root_values'] : [];\n        if (! \\App\\Jdy2\\GuardedInstanceWrite::unchangedSinceSeen(request(), $mongoInstanceId, $ctx['main'], (string) ($ctx['main']['status'] ?? ''), $root)\n            || ! \\App\\Jdy2\\GuardedInstanceWrite::write($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $ctx['main'], [])) {\n            throw new \\RuntimeException(self::ERR_INSTANCE_STALE);\n        }\n\n        return null;\n    }\n\n    /**\n     * 软删除一条实例（status=deleted），列表与详情不再返回。\n     */\n"
  ],
  [
    "services/forms-service/app/Jdy2Rules/Http/FormRulesGuard.php",
    "        $before = is_array($doc['root_values'] ?? null) ? $doc['root_values'] : [];\n\n        if ($isLines) {",
    "        $before = is_array($doc['root_values'] ?? null) ? $doc['root_values'] : [];\n        \\App\\Jdy2\\GuardedInstanceWrite::see($request, $instanceId, (string) ($doc['status'] ?? ''), $before); // jdy2-auto: guarded write —— 真正写的时候要还是这个样子\n\n        if ($isLines) {"
  ],
  [
    "services/forms-service/app/Jdy2Rules/Http/FormRulesGuard.php",
    "        $submitMode = (string) $request->input('submit_mode', '');\n        $finalStatus =",
    "        $submitMode = (string) $request->input('submit_mode', '');\n        // jdy2-auto: draft keep —— 普通表单已提交的单子带 draft 来改，FormInstanceService 会让它保持已提交：规则也要按已提交的查\n        if ($submitMode === 'draft' && (string) ($doc['status'] ?? '') === 'submitted' && ! $this->isFlowForm($companyId, $nameSystemId, $columnId)) {\n            $submitMode = '';\n        }\n        $finalStatus ="
  ],
  [
    "services/forms-service/app/Jdy2Rules/Http/FormRulesGuard.php",
    "\n    /** 读旧记录；不在数据范围内、",
    "\n    /** jdy2-auto: draft keep —— 和 FormInstanceService::isFlowFormColumn 查的是同一处。查不了就抛出去，不猜 */\n    private function isFlowForm(int $companyId, int $systemId, int $columnId): bool\n    {\n        $conn = TenantConnectionManager::MYSQL_CONNECTION;\n        try {\n            $this->connections->configureMysql($companyId);\n            $table = $this->names->columns($systemId);\n\n            return \\Illuminate\\Support\\Facades\\Schema::connection($conn)->hasTable($table)\n                && (string) \\Illuminate\\Support\\Facades\\DB::connection($conn)->table($table)->where('id', $columnId)->value('node_type') === 'flow_form';\n        } finally {\n            \\Illuminate\\Support\\Facades\\DB::purge($conn);\n        }\n    }\n\n    /** 读旧记录：不在数据范围内、"
  ],
  [
    "services/forms-service/app/Docgen/DocgenRecordWriter.php",
    "            $this->mongo->updateById($dbName, $instancesColl, $recordId, $update);\n            DB::connection($conn)->table($indexTable)->where('id', (int) $idx->id)->update(['updated_at' => now()]);",
    "            $this->mongo->updateById($dbName, $instancesColl, $recordId, $update);\n            DB::connection($conn)->table($indexTable)->where('id', (int) $idx->id)->update(['updated_at' => \\App\\Jdy2\\GuardedInstanceWrite::nextUpdatedAt($conn)]); // jdy2-auto: guarded write",
    "            $touch = fn () => DB::connection($conn)->table($indexTable)->where('id', (int) $idx->id)->update(['updated_at' => \\App\\Jdy2\\GuardedInstanceWrite::nextUpdatedAt($conn)]); // jdy2-auto: guarded write\n            $bump = fn () => \\App\\Jdy2\\InstanceWriteState::bump($conn, $indexTable, $idx); // jdy2-rowver\n            // jdy2-counter: 回写可能改到规则用的数量或条件：和页面保存一样补差额\n            if (! \\App\\Jdy2Counter\\CounterWrites::run($companyId, $conn, $dbName, $instancesColl, $recordId, 0, $main, (string) ($main['status'] ?? ''), array_merge($existing, $values),\n                fn (): array => $this->allLines($dbName, $systemId, $recordId), $update, ['table' => $indexTable, 'id' => (int) $idx->id], $touch, bump: $bump)) {\n                $bump();\n                $this->mongo->updateById($dbName, $instancesColl, $recordId, $update);\n                $touch();\n            }\n"
  ],
  [
    "services/forms-service/app/Docgen/DocgenRecordWriter.php",
    "            if ($touched) {\n                DB::connection($conn)->table($indexTable)->where('id', (int) $idx->id)->update(['updated_at' => now()]);",
    "            if ($touched) {\n                DB::connection($conn)->table($indexTable)->where('id', (int) $idx->id)->update(['updated_at' => \\App\\Jdy2\\GuardedInstanceWrite::nextUpdatedAt($conn)]); // jdy2-auto: guarded write",
    "            if ($writes !== []) {\n                $save = function () use ($dbName, $linesColl, $writes): void {\n                    foreach ($writes as $lineId => $update) {\n                        $this->mongo->updateById($dbName, $linesColl, (string) $lineId, $update);\n                    }\n                };\n                $touch = fn () => DB::connection($conn)->table($indexTable)->where('id', (int) $idx->id)->update(['updated_at' => \\App\\Jdy2\\GuardedInstanceWrite::nextUpdatedAt($conn)]); // jdy2-auto: guarded write\n                $bump = fn () => \\App\\Jdy2\\InstanceWriteState::bump($conn, $indexTable, $idx); // jdy2-rowver\n                // jdy2-counter: 改的列可能是规则用的数量：和页面保存一样补差额\n                $after = array_map(static fn (array $l): array => (array) ($l['values'] ?? []), array_values($lines));\n                if (! \\App\\Jdy2Counter\\CounterWrites::run($companyId, $conn, $dbName, $this->names->mongoFormInstances($systemId), $recordId, 0, $main, (string) ($main['status'] ?? ''), (array) ($main['root_values'] ?? []),\n                    fn (): array => [$subformId => $after] + $this->allLines($dbName, $systemId, $recordId), [], ['table' => $indexTable, 'id' => (int) $idx->id], $touch, $save, bump: $bump)) {\n                    $bump();\n                    // jdy2-rowver: 有人正在整张换明细：现在写会落在马上要删掉的旧行上。拦下，调用方稍后重试\n                    [$dsn, $coll, $token] = [$this->connections->buildMongoDsn(), $this->names->mongoFormInstances($systemId), bin2hex(random_bytes(8))];\n                    if (! \\App\\Jdy2\\GuardedInstanceWrite::write($dsn, $dbName, $coll, $recordId, $main, \\App\\Jdy2\\FieldBase::rowMark($token), \\App\\Jdy2\\FieldBase::rowWhere($main))) {\n                        throw new \\RuntimeException('这张单正在被修改，请稍后重试');\n                    }\n                    $save();\n                    \\App\\Jdy2\\FieldBase::linesDone($dsn, $dbName, $coll, $recordId, $token);\n                    $touch();\n                }\n            }\n"
  ],
  [
    "services/forms-service/app/Jdy2Io/ImportService.php",
    "            try {\n                $detail = app(FormInstanceService::class)->updateInstance(",
    "            try {\n                \\App\\Jdy2\\GuardedInstanceWrite::see(request(), $id, null, $before); // jdy2-auto: guarded write —— 规则是按这份内容查的\n                $detail = app(FormInstanceService::class)->updateInstance("
  ],
  [
    "services/forms-service/app/Jdy2/InstanceWriteState.php",
    "                    'version' => DB::raw('`version` + 1'),\n                    'updated_at' => now(),",
    "                    'version' => DB::raw('`version` + 1'),\n                    'updated_at' => GuardedInstanceWrite::nextUpdatedAt($conn), // jdy2-auto: 只往前走，不会拨回到别人手里拿着的那一秒"
  ]
];

export default function draftKeep({ newcube, path, fs, patchReplaceAll }) {
  if (!newcube) return;
  for (const [file, search, replacement, already] of OPS) {
    const full = path.join(newcube, file);
    if (already && fs.existsSync(full)) {
      const text = fs.readFileSync(full, 'utf8');
      if (!text.includes(search) && text.split(already).length === 2) {
        console.log(`  = 已是新写法  ${full}`);
        continue;
      }
    }
    patchReplaceAll({ file: full, marker: replacement, search, replacement, expect: 1 });
  }
}
