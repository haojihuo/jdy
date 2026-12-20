/**
 * K1 · 数据工厂：分组汇总节点在「上游还没有数据」时推不出输出列（上架「安全隐患随手拍」时发现）。
 * 由 overlay/patch-upstream.mjs 的分文件加载器加载。
 *
 * 动了上游哪里（都在 datafactory-service）：
 *   app/Services/Flow/OutputPreviewShapeBuilder.php  shapeFromAggregate() 1 处条件替换：
 *     原来「上游没有行 → 返回空列」，于是新企业（表单还没数据）里保存「输入 → 字段 → 分组汇总 → 输出（指定可见列）」的流
 *     一律报「输出字段无法从上游推导」，市场安装 / 复制系统都装不上这类流（以及挂在它上面的看板）。
 *     改成和 join / union / multi_join 节点一样：上游列和行都为空才返回空；只有列没有行时按分组字段 + 指标别名推出列
 *     （AggregateResultBuilder 对空行本来就返回这些列）。有数据时的行为不变。
 *   app/Services/Flow/FlowDeleteService.php  2 处替换：删流时结果表的归属在删流之前已经核过（tablesAllowedToDrop），
 *     删完流再 dropOwnedPhysicalTables 又核一遍——此时流已不在，必报「flow mismatch」→ 500，物理结果表留成孤表
 *     （市场卸载 / 安装回滚 / 试装撤装删流全进残留队列，并刷 ERROR 日志）。改成：delete() 里传「已核过」，不再重核；
 *     dropOwnedPhysicalTables 其他调用方（默认参数）行为不变。
 * 幂等：marker 已在就跳过。
 */
export default function k1DatafactoryAggregatePatches({ newcube, path, patchReplaceAll }) {
  if (!newcube) return;
  patchReplaceAll({
    file: path.join(newcube, 'services/datafactory-service/app/Services/Flow/OutputPreviewShapeBuilder.php'),
    marker: 'jdy2-k1: aggregate shape without rows',
    search:
      "        $up = $this->buildPreviewShapeForNodeId($appId, $flowId, (int) $incoming->from_node_id, null, $stack);\n" +
      "        if ($up['rows'] === []) {\n",
    replacement:
      "        $up = $this->buildPreviewShapeForNodeId($appId, $flowId, (int) $incoming->from_node_id, null, $stack);\n" +
      "        if ($up['columns'] === [] && $up['rows'] === []) { // jdy2-k1: aggregate shape without rows\n",
    expect: 1,
  });

  const del = path.join(newcube, 'services/datafactory-service/app/Services/Flow/FlowDeleteService.php');
  patchReplaceAll({
    file: del,
    marker: 'jdy2-k1: tables verified before flow delete',
    search: '            $dropped = $this->dropOwnedPhysicalTables((int) $resolvedCompanyId, $appId, $flowId, $tablesToDrop);\n',
    replacement:
      '            $dropped = $this->dropOwnedPhysicalTables((int) $resolvedCompanyId, $appId, $flowId, $tablesToDrop, true); // jdy2-k1: tables verified before flow delete\n',
    expect: 1,
  });
  patchReplaceAll({
    file: del,
    marker: 'jdy2-k1: verified drop',
    search:
      '    public function dropOwnedPhysicalTables(int $companyId, int $appId, int $flowId, array $tables): array\n' +
      '    {\n' +
      '        $allowed = $this->tablesAllowedToDrop($companyId, $appId, $flowId, $tables);\n',
    replacement:
      '    public function dropOwnedPhysicalTables(int $companyId, int $appId, int $flowId, array $tables, bool $verified = false): array\n' +
      '    {\n' +
      '        // jdy2-k1: verified drop —— delete() 在删流之前已核过归属，删流后再核必报 flow mismatch\n' +
      '        $allowed = $verified ? array_values($tables) : $this->tablesAllowedToDrop($companyId, $appId, $flowId, $tables);\n',
    expect: 1,
  });
}
