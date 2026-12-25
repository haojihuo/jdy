/**
 * 分文件补丁 · 到期停用（契约 product/67 §8）：停用的企业不再写单据、不再办审批、不再定时计算。数据和开关都不动，续费后照常。
 * 判断在各服务 app/Release/CompanyFrozen.php（新文件）。和第 2 条（关闭系统）的补丁谁先谁后都能打上：不占它的锚点。
 */
export default function releaseFreeze({ newcube, path, patch, patchReplaceAll }) {
  if (!newcube) return;
  const at = (...p) => path.join(newcube, 'services', ...p);
  const F = '\\App\\Release\\CompanyFrozen';

  // ---- 表单：所有写入最后都到这几处 ----
  const fis = at('forms-service', 'app/Domain/Forms/FormInstanceService.php');
  patch({
    file: fis,
    marker: 'jdy2-freeze: store',
    anchor: "\n        $rootValues = $this->uploadSanitizer->stripUploadingFiles($rootValues);\n        $subformValues = $this->uploadSanitizer->stripUploadingFilesInSubforms($subformValues);\n\n        $this->connections->configureMysql($companyId);\n",
    before: true,
    insert: `        ${F}::check($companyId); // jdy2-freeze: store\n`,
  });
  patch({
    file: fis,
    marker: 'jdy2-freeze: mutate',
    anchor: "        if ($access !== null) {\n            if (! ($access['can_read'] ?? false)) {\n                throw new \\RuntimeException('instance access denied');\n            }\n            if ($requireMutate && ! ($access['can_mutate'] ?? false)) {\n",
    before: true,
    insert: `        if ($requireMutate) { // jdy2-freeze: mutate —— 改、删、动明细都先到这里\n            ${F}::check($companyId);\n        }\n`,
  });
  const writer = at('forms-service', 'app/Docgen/DocgenRecordWriter.php');
  patchReplaceAll({
    file: writer,
    marker: 'jdy2-freeze: writeback',
    search: "        }\n\n        $this->connections->configureMysql($companyId);\n        $conn = TenantConnectionManager::MYSQL_CONNECTION;\n",
    replacement: `        }\n        if (($frozen = ${F}::why($companyId)) !== null) { // jdy2-freeze: writeback\n            throw new DocgenWriteRejected(DocgenWriteRejected::NOT_FOUND, $frozen);\n        }\n        $this->connections->configureMysql($companyId);\n        $conn = TenantConnectionManager::MYSQL_CONNECTION;\n`,
    expect: 2,
  });
  patch({
    file: at('forms-service', 'app/Http/Controllers/DocgenInternalController.php'),
    marker: 'jdy2-freeze: docgen store',
    anchor: "            if ($e instanceof \\InvalidArgumentException) {\n",
    before: true,
    insert: `            if ($e instanceof ${F}) { // jdy2-freeze: docgen store\n                return response()->json(['code' => 'DOCGEN_INVALID', 'message' => $e->getMessage()], 422);\n            }\n`,
  });

  // ---- 审批：停住；限时扫描跳过；恢复以后扣掉停用的时长 ----
  patchReplaceAll({
    file: at('workflow-service', 'app/Domain/Workflow/Runtime/ApprovalRuntimeService.php'),
    marker: 'jdy2-freeze: runtime',
    search: "            throw new \\InvalidArgumentException('system_id is required');\n        }\n\n        $this->connections->configureMysql($companyId);\n",
    replacement: `            throw new \\InvalidArgumentException('system_id is required');\n        }\n        ${F}::check($companyId); // jdy2-freeze: runtime —— 查看、发起、办理、催办都走这里\n        $this->connections->configureMysql($companyId);\n`,
    expect: 1,
  });
  const kind = at('workflow-service', 'app/Jdy2/FlowKindRuntime.php');
  patch({
    file: kind,
    marker: 'jdy2-freeze: sweep',
    anchor: "        $total = ['systems' => 0, 'checked' => 0, 'due' => 0, 'reminded' => 0, 'auto_passed' => 0, 'escalated' => 0];\n",
    insert: `        if (${F}::why($companyId) !== null) { // jdy2-freeze: sweep —— 停用期间不催办、不自动通过、不升级\n            return $total;\n        }\n        $frozen = ${F}::periods($companyId);\n`,
  });
  patchReplaceAll({
    file: kind,
    marker: 'jdy2SweepDeadlines($conn, $systemId, null, $frozen)',
    search: '$this->engine->jdy2SweepDeadlines($conn, $systemId))',
    replacement: '$this->engine->jdy2SweepDeadlines($conn, $systemId, null, $frozen))',
    expect: 1,
  });
  const engine = at('workflow-service', 'app/Jdy2/FlowKindEngine.php');
  patchReplaceAll({
    file: engine,
    marker: 'array $frozen = []',
    search: 'public function jdy2SweepDeadlines(string $conn, int $systemId, ?Carbon $now = null): array',
    replacement: 'public function jdy2SweepDeadlines(string $conn, int $systemId, ?Carbon $now = null, array $frozen = []): array',
    expect: 1,
  });
  patchReplaceAll({
    file: engine,
    marker: 'use ($conn, $systemId, $candidate, $now, $frozen)',
    search: 'use ($conn, $systemId, $candidate, $now): ?string {',
    replacement: 'use ($conn, $systemId, $candidate, $now, $frozen): ?string {',
    expect: 1,
  });
  patch({
    file: engine,
    marker: 'jdy2-freeze: deadline',
    anchor: "                if ($startedAt->copy()->addMinutes((int) round($deadline['hours'] * 60))->gt($now)) {\n",
    before: true,
    insert: `                $startedAt = $startedAt->copy()->addSeconds(${F}::seconds($frozen, $startedAt->getTimestamp(), $now->getTimestamp())); // jdy2-freeze: deadline —— 停用的时间不算进限时\n`,
  });

  // ---- 数据工厂：定时跳过、往后排，不补跑；手动运行 409 ----
  const df = 'datafactory-service';
  patch({
    file: at(df, 'app/Http/Controllers/FlowScheduledRunController.php'),
    marker: 'jdy2-freeze: scheduled',
    anchor: "        $tx = DB::transaction(function () use ($appId, $flowId, $companyId, $runner) {\n",
    before: true,
    insert: `        if (($frozen = ${F}::why((int) $companyId)) !== null) { // jdy2-freeze: scheduled —— 跳过这次，不补跑\n            $scheduleService->markScheduledRun($schedule, Carbon::now(), $scheduleService->computeNextRunAt(true, $schedule->preset_key, $schedule->cron_expression, Carbon::now()));\n\n            return response()->json(['ok' => true, 'skipped' => true, 'message' => '企业已冻结，本次没有运行：'.$frozen]);\n        }\n\n`,
  });
  patch({
    file: at(df, 'app/Console/Commands/DataFactoryRunSchedulesCommand.php'),
    marker: 'jdy2-freeze: schedules',
    anchor: "                $dataPlane->configureForCompany($companyId);\n                $flow = $flowFinder !== null\n",
    before: true,
    insert: `                ${F}::check($companyId); // jdy2-freeze: schedules —— 下面记一条日志、排到下一次\n`,
  });
  patchReplaceAll({
    file: at(df, 'app/Console/Commands/DataFactoryRunSchedulesCommand.php'),
    marker: "? 'COMPANY_FROZEN'",
    search: "$code = $e instanceof RunCompanyContextException ? $e->errorCode : 'RUN_FAILED';",
    replacement: `$code = $e instanceof RunCompanyContextException ? $e->errorCode : ($e instanceof ${F} ? 'COMPANY_FROZEN' : 'RUN_FAILED');`,
    expect: 1,
  });
  patch({
    file: at(df, 'app/Jdy2Billing/DataFactoryQuota.php'),
    marker: 'jdy2-freeze: run',
    anchor: "        $userId = (int) ($operatorUserId ?? 0);\n        try {\n            BillingGate::flow(",
    before: true,
    insert: `        ${F}::check($companyId); // jdy2-freeze: run\n`,
  });
}
