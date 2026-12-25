/**
 * 分文件补丁 · 自动化第一期（2026-12-23）：普通表单首次提交时，在写索引行的同一个事务里记一条提交记录，docgen-service 来取。
 * 记录的代码在 overlay 新文件 app/Jdy2Automation/RecordEvents.php；开关 JDY2_AUTOMATION_ENABLED 关着时行为和原来一样。幂等。
 */
const REL = "services/forms-service/app/Domain/Forms/FormInstanceService.php";
const OPS = [
 {
  "a": "                // jdy2-audit: Z-088 finalize index row —— 索引行在写 Mongo 之前已经以 writing 占好，这里把它转正\n                DB::connection($conn)->table($indexTable)\n                    ->where('mongo_instance_id', $mongoInstanceId)\n                    ->where('status', \\App\\Jdy2\\InstanceWriteState::WRITING)\n                    ->update([\n                        'status' => $status,\n                        'created_at' => $savedAt,\n                        'updated_at' => $savedAt,\n                    ]);\n",
  "b": "                // jdy2-audit: Z-088 finalize index row —— 索引行在写 Mongo 之前已经以 writing 占好，这里把它转正\n                // jdy2-auto: record event (store) —— 普通表单首次提交的记录和索引行转正在同一个事务里；总开关关着时只做 update\n                \\App\\Jdy2Automation\\RecordEvents::commit($conn, $companyId, $systemId, $columnId, $mongoInstanceId, $createdBy,\n                    $status === 'submitted', \\App\\Jdy2Automation\\RecordEvents::sourceOf($readonlyMode),\n                    fn () => DB::connection($conn)->table($indexTable)\n                    ->where('mongo_instance_id', $mongoInstanceId)\n                    ->where('status', \\App\\Jdy2\\InstanceWriteState::WRITING)\n                    ->update([\n                        'status' => $status,\n                        'created_at' => $savedAt,\n                        'updated_at' => $savedAt,\n                    ]));\n"
 },
 {
  "a": "            DB::connection($conn)->table($ctx['indexTable'])\n                ->where('id', (int) $ctx['idx']->id)\n                ->update($mysqlUpdate);\n",
  "b": "            // jdy2-auto: record event (update) —— 草稿第一次转提交；看的是索引行的状态：上回正文写完、索引行没写就断了的，重试时照样补得上\n            \\App\\Jdy2Automation\\RecordEvents::commit($conn, $companyId, (int) ($main['system_id'] ?? $systemId), (int) ($main['column_id'] ?? 0), $mongoInstanceId, $actorId,\n                $status === 'submitted' && (string) ($ctx['idx']->status ?? '') !== 'submitted', \\App\\Jdy2Automation\\RecordEvents::sourceOf(),\n                fn () => DB::connection($conn)->table($ctx['indexTable'])\n                ->where('id', (int) $ctx['idx']->id)\n                ->update($mysqlUpdate));\n"
 }
];

export default function autoSubmitEvents({ newcube, path, patchReplaceAll }) {
  if (!newcube) return;
  for (const op of OPS) {
    // 认自己加的那句注释，不认整段：后面的补丁（draft-keep）会在这段中间插一行，认整段就会重铺失败
    patchReplaceAll({ file: path.join(newcube, REL), marker: op.b.match(/\/\/ jdy2-auto: record event \((?:store|update)\) ——/)[0], search: op.a, replacement: op.b, expect: 1 });
  }
}
