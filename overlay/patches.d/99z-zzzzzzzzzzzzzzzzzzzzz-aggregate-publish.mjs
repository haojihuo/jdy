/**
 * 分文件补丁（2026-12-25）· 在页面上发布汇总表（聚合页）后，员工一直看到「聚合页尚未发布」（企业服务 1 个上游文件、4 处）
 *   services/company-service/app/Domain/Forms/FormPublishService.php
 * 发布弹窗发布聚合页时不带 definition_id，原来存成空。现在没带就钉住此刻最新保存的一版；明着传 null 照旧清空；
 * 表单的空编号表示跟着最新版走，看板自己会带编号，都不动。用例 tests/Feature/Jdy2AggregatePublishPinTest.php。
 */
const FILE = 'services/company-service/app/Domain/Forms/FormPublishService.php';
const OPS = [
 [
  "        $definitionId = $this->resolveDefinitionId($payload);\n",
  "        $definitionId = $this->resolveDefinitionId($payload);\n        $definitionSent = array_key_exists('definition_id', $payload); // jdy2-aggpub\n"
 ],
 [
  "use ($companyId, $systemAppId, $columnId, $scopes, $definitionId, $formKey, $publishedBy) {",
  "use ($companyId, $systemAppId, $columnId, $scopes, $definitionId, $definitionSent, $formKey, $publishedBy) {"
 ],
 [
  "                        $this->columnNodeType($systemAppId, $columnId)\n                    );\n                }\n\n",
  "                        $this->columnNodeType($systemAppId, $columnId)\n                    );\n                } elseif (! $definitionSent && $this->columnNodeType($systemAppId, $columnId) === SystemColumn::TYPE_AGGREGATE) {\n                    // jdy2-aggpub：发布弹窗发布聚合页时不带编号，以前存成空，员工一直看到「尚未发布」。这里钉住此刻最新保存的一版。\n                    // 明着传 null 照旧清空；表单的空编号表示跟着最新版走，不动；看板自己会带编号，不动。\n                    $definitionId = $this->latestAggregateDefinitionId($systemAppId, $columnId);\n                }\n\n"
 ],
 [
  "    private function formDefinitionExists(",
  "    /** jdy2-aggpub：聚合页最新保存的一版（口径同 AggregateDefinitionService::getLatest）；一版都没存过返回 null */\n    private function latestAggregateDefinitionId(int $systemAppId, int $columnId): ?int\n    {\n        $id = AggregateDefinition::query()\n            ->where('system_app_id', $systemAppId)\n            ->where('column_id', $columnId)\n            ->orderByDesc('version')\n            ->orderByDesc('id')\n            ->value('id');\n\n        return $id !== null ? (int) $id : null;\n    }\n\n    private function formDefinitionExists("
 ]
];

export default function ({ newcube, path, fs, patchReplaceAll }) {
  if (!newcube) return;
  const file = path.join(newcube, FILE);
  // 有两处替换后仍含原文，所以先看是不是整套已经打过
  if (fs.existsSync(file) && OPS.every(([, replacement]) => fs.readFileSync(file, 'utf8').includes(replacement))) return;
  for (const [search, replacement] of OPS) patchReplaceAll({ file, marker: replacement, search, replacement, expect: 1 });
}

export function undo({ newcube, path, fs, read, write }) {
  if (!newcube) return;
  const file = path.join(newcube, FILE);
  if (!fs.existsSync(file)) return;
  let text = read(file);
  for (const [search, replacement] of [...OPS].reverse()) if (text.split(replacement).length === 2) text = text.split(replacement).join(search);
  write(file, text);
}
