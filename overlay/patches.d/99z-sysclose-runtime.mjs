/**
 * 系统关闭与删除（契约 product/60 §4、§5）· 表单、审批、数据工厂：已关闭 / 已删除的系统不再写入、不再办理、不再计算。
 * 判断在 App\Support\Jdy2\SystemState（新文件）。只和第二期自动加减有关的一处单独放在 99z-zz-sysclose-counter.mjs。
 */
export default function sysCloseRuntime({ newcube, path, fs, patch, patchReplaceAll }) {
  if (!newcube) return;
  const at = (...p) => path.join(newcube, 'services', ...p);

  // ---- 关闭前的影响清单：别的系统引用了谁、数据流用了谁 ----
  for (const [svc, provider] of [['forms-service', 'Jdy2SystemCloseFormsServiceProvider'], ['datafactory-service', 'Jdy2SystemCloseDataFactoryServiceProvider']]) {
    patch({
      file: at(svc, 'bootstrap/providers.php'),
      marker: 'jdy2-close: provider',
      anchor: 'App\\Providers\\AppServiceProvider::class,',
      insert: `\n    App\\Providers\\${provider}::class, // jdy2-close: provider`,
    });
  }

  // ---- 表单服务：写入口 ----
  const fis = at('forms-service', 'app/Domain/Forms/FormInstanceService.php');
  patch({
    file: fis,
    marker: 'jdy2-close: store',
    anchor: "            $columnId = (int) ($def->column_id ?? 0);\n            $formKey = $def->form_key ?? null;\n",
    insert: '            \\App\\Support\\Jdy2\\SystemShut::assertWritable($conn, $systemId); // jdy2-close: store\n',
  });
  patch({
    file: fis,
    marker: 'jdy2-close: mutate',
    anchor: "        $idxQuery = DB::connection($conn)->table($indexTable)\n            ->where('system_id', $scopeSystemId)\n            ->where('column_id', $scopeColumnId)\n            ->where('mongo_instance_id', $mongoInstanceId);\n        $this->applyCreatedByAccessFilter($idxQuery, $access);\n",
    before: true,
    insert: "        if ($requireMutate) { // jdy2-close: mutate —— 改、删、动明细都先到这里\n            \\App\\Support\\Jdy2\\SystemShut::assertWritable($conn, $scopeSystemId);\n        }\n",
  });
  // 单据转换的回写、并单更新：按「这条数据不能写」回，不当成服务故障反复重试
  patchReplaceAll({
    file: at('forms-service', 'app/Docgen/DocgenRecordWriter.php'),
    marker: 'jdy2-close: writeback',
    search: "        $dbName = $this->connections->tenantMysqlDatabaseName($companyId);\n\n        try {\n",
    replacement:
      "        $dbName = $this->connections->tenantMysqlDatabaseName($companyId);\n        try {\n            if (($shut = \\App\\Support\\Jdy2\\SystemState::why($conn, $systemId)) !== null) { // jdy2-close: writeback\n                throw new DocgenWriteRejected(DocgenWriteRejected::NOT_FOUND, $shut);\n            }\n",
    expect: 2,
  });
  patch({
    file: at('forms-service', 'app/Http/Controllers/DocgenInternalController.php'),
    marker: 'jdy2-close: docgen store',
    anchor: "            if ($e instanceof \\InvalidArgumentException) {\n",
    before: true,
    insert: "            if ($e instanceof \\App\\Support\\Jdy2\\SystemShut) { // jdy2-close: docgen store\n                return response()->json(['code' => 'DOCGEN_INVALID', 'message' => $e->getMessage()], 422);\n            }\n",
  });
  // 计费：已删除（有留底登记）的系统不占记录数；没有这种系统时数法和原来一样
  const quota = at('forms-service', 'app/Jdy2Billing/FormsQuota.php');
  patch({
    file: quota,
    marker: 'jdy2-close: gone systems',
    anchor: '                $conn = DB::connection(TenantConnectionManager::MYSQL_CONNECTION);\n                foreach ($tables as $t) {\n',
    before: true,
    insert: "                $gone = array_keys(\\App\\Support\\Jdy2\\SystemState::shut(TenantConnectionManager::MYSQL_CONNECTION), 'gone', true); // jdy2-close: gone systems\n",
  });
  patch({
    file: quota,
    marker: "whereNotIn('system_id', $gone)",
    anchor: '                    $total += (int) $conn->table($t)',
    insert: "->when($gone !== [], static fn ($q) => $q->whereNotIn('system_id', $gone))",
  });

  // ---- 审批服务 ----
  patch({
    file: at('workflow-service', 'app/Jdy2/RuntimeGuard.php'),
    marker: 'jdy2-close: runtime',
    anchor: "    public static function assertSystemExists(string $conn, int $systemId): void\n    {\n",
    insert: "        // jdy2-close: runtime —— 已关闭 / 已删除的系统，审批的查看、发起、办理、催办都停\n        if (($shut = \\App\\Support\\Jdy2\\SystemState::why($conn, $systemId)) !== null) {\n            throw new \\InvalidArgumentException($shut);\n        }\n",
  });
  patch({
    file: at('workflow-service', 'app/Domain/Workflow/Runtime/ApprovalRuntimeService.php'),
    marker: 'jdy2-close: across',
    anchor: '                : $this->discoverApprovalSystemIds($conn, $companyId);\n',
    insert: '            $ids = \\App\\Support\\Jdy2\\SystemState::open($conn, $ids); // jdy2-close: across\n',
  });
  patch({
    file: at('workflow-service', 'app/Jdy2/FlowKindRuntime.php'),
    marker: 'jdy2-close: sweep',
    anchor: '            $systemIds = $this->discoverApprovalSystemIds(TenantConnectionManager::MYSQL_CONNECTION, $companyId);\n',
    insert: '            $systemIds = \\App\\Support\\Jdy2\\SystemState::open(TenantConnectionManager::MYSQL_CONNECTION, $systemIds); // jdy2-close: sweep\n',
  });
  patch({
    file: at('workflow-service', 'app/Jdy2/FlowKindEngine.php'),
    marker: 'jdy2-close: deadline',
    anchor: "                $startedAt = Carbon::parse((string) $run->started_at);\n",
    insert: '                $startedAt = $startedAt->addSeconds(\\App\\Support\\Jdy2\\SystemState::closedSeconds($conn, $systemId, $startedAt, $now)); // jdy2-close: deadline —— 系统关着的时间不算进限时\n',
  });
  patch({
    file: at('workflow-service', 'app/Http/Middleware/Jdy2ApprovalKindCount.php'),
    marker: 'jdy2-close: kind count',
    anchor: "            $count = 0;\n            foreach ($systemIds as $sid) {\n",
    before: true,
    insert: '            $systemIds = \\App\\Support\\Jdy2\\SystemState::open($conn, $systemIds); // jdy2-close: kind count\n',
  });

  // ---- 数据工厂：来源关了 / 删了，这次运行记失败，旧结果不动 ----
  const df = 'app/Services/DataFactory/Cube/';
  patch({
    file: at('datafactory-service', df + 'CubeGatewayClient.php'),
    marker: 'jdy2-close: states',
    anchor: "    /**\n     * @return array<string, mixed>|null\n     */\n    public function getApp(",
    before: true,
    insert:
      "    /**\n     * jdy2-close: states —— 这个系统不能再当来源时返回原因；能用返回 null。company-service 还没有这个接口时当作能用。\n     */\n    public function shutReason(int $companyId, int $systemId): ?string\n    {\n        try {\n            $s = $this->getJson($this->companyUrl().'/api/v1/internal/jdy2/system-apps/states', $companyId, [], (int) config('datafactory.company_timeout', 5), 'cube.states');\n        } catch (RuntimeException $e) {\n            if (str_contains($e->getMessage(), '404')) {\n                return null;\n            }\n            throw $e;\n        }\n        $name = (string) ($s['names'][$systemId] ?? '');\n        $name = $name === '' ? \"#{$systemId}\" : \"「{$name}」\";\n\n        return match (true) {\n            in_array($systemId, (array) ($s['gone'] ?? []), true) => \"来源系统{$name}已删除，这次没有更新，仍保留上一次的结果\",\n            in_array($systemId, (array) ($s['closed'] ?? []), true) => \"来源系统{$name}已关闭，这次没有更新，仍保留上一次的结果\",\n            default => null,\n        };\n    }\n\n",
  });
  patch({
    file: at('datafactory-service', df + 'CubeDataSourceAdapter.php'),
    marker: 'jdy2-close: source',
    anchor: "        int $companyId,\n        int $systemId,\n        int $columnId,\n        ?array $fieldCodes,\n        int $maxRows,\n    ): array {\n",
    insert: "        if (($shut = $this->gateway->shutReason($companyId, $systemId)) !== null) { // jdy2-close: source\n            throw new RuntimeException($shut);\n        }\n",
  });
  const draftTest = at('datafactory-service', 'tests/Unit/CubeDraftExclusionTest.php'); // 只在开发、测试环境有
  if (fs.existsSync(draftTest)) {
    patch({
      file: draftTest,
      marker: 'system-apps/states',
      anchor: "        Http::fake([\n",
      insert: "            '*/system-apps/states' => Http::response(['closed' => [], 'gone' => []]),\n",
    });
  }
}
