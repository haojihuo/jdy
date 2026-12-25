/**
 * 99z-zzzzzzzzzzzzzz-xb-workflow.mjs —— XB 的审批部分（2026-12-23 按线上源码重合）。可重复执行。
 * 取代没有上过线的 99z-xb-forms.mjs 里 workflow-service 那几段；表单部分在 U1 的包里。
 *   ApprovalRuntimeService.php      任务列表按节点剪掉隐藏字段；没轮到的加签人看不到；同步接口不回表单数据；查状态带参与关系；死锁重试
 *   ApprovalFieldVisibility.php     没有字段对照表的老单子，按字段编号也剪
 *   ApprovalRuntimeController.php   查状态带上查看人；500 不带数据库语句
 * 每条是 [文件, 原文, 新文]，原文必须正好出现一次；已经是新文就跳过。
 */
import path from 'node:path';

const EDITS = [
  [
    "Domain/Workflow/Runtime/ApprovalRuntimeService.php",
    "    private const LIST_LIMIT = 200;\n",
    "    private const LIST_LIMIT = 200;\n\n    use \\App\\Jdy2\\ViewerScope; // jdy2-xb: viewer scope\n"
  ],
  [
    "Domain/Workflow/Runtime/ApprovalRuntimeService.php",
    "     */\n    public function listStatesByForms(int $companyId, int $systemId, array $formInstanceIds): array\n    {",
    "     */\n    public function listStatesByForms(int $companyId, int $systemId, array $formInstanceIds, int $viewerId = 0): array // jdy2-xb: states viewer\n    {"
  ],
  [
    "Domain/Workflow/Runtime/ApprovalRuntimeService.php",
    "\n        return $this->withTenant($companyId, $systemId, function (string $conn) use ($systemId, $formInstanceIds): array {\n            $rows = DB::connection($conn)->table(ApprovalRuntimeSchema::instancesTable($systemId))",
    "\n        return $this->withTenant($companyId, $systemId, function (string $conn) use ($systemId, $formInstanceIds, $viewerId): array { // jdy2-xb: states closure\n            $rows = DB::connection($conn)->table(ApprovalRuntimeSchema::instancesTable($systemId))"
  ],
  [
    "Domain/Workflow/Runtime/ApprovalRuntimeService.php",
    "\n            return array_map(static function (object $r) use ($assigneesByInstance, $nodeNameByInstance): array {\n                $id = (int) $r->id;",
    "\n            return $this->jdy2WithViewer($conn, $systemId, array_map(static function (object $r) use ($assigneesByInstance, $nodeNameByInstance): array { // jdy2-xb: states participant\n                $id = (int) $r->id;"
  ],
  [
    "Domain/Workflow/Runtime/ApprovalRuntimeService.php",
    "                ];\n            }, $latest);\n        });",
    "                ];\n            }, $latest), $viewerId); // jdy2-xb: states participant end\n        });"
  ],
  [
    "Domain/Workflow/Runtime/ApprovalRuntimeService.php",
    "            $formDefinitionId\n        ): array {\n            return DB::connection($conn)->transaction(function () use (\n                $conn,\n                $userId,",
    "            $formDefinitionId\n        ): array {\n            return $this->jdy2Transaction($conn, function () use (\n                $conn,\n                $userId,"
  ],
  [
    "Domain/Workflow/Runtime/ApprovalRuntimeService.php",
    "        array $formData,\n    ): array {",
    "        array $formData,\n        bool $resync = false, // jdy2-xb: resync —— 不是这个人改的，只是把审批里的旧值补成单子上的\n    ): array {"
  ],
  [
    "Domain/Workflow/Runtime/ApprovalRuntimeService.php",
    "            $formInstanceId,\n            $formData\n        ): array {\n            return DB::connection($conn)->transaction(function () use (\n                $conn,\n                $actorId,",
    "            $formInstanceId,\n            $formData,\n            $resync\n        ): array {\n            return $this->jdy2Transaction($conn, function () use (\n                $conn,\n                $actorId,"
  ],
  [
    "Domain/Workflow/Runtime/ApprovalRuntimeService.php",
    "                $formInstanceId,\n                $formData\n            ): array {",
    "                $formInstanceId,\n                $formData,\n                $resync\n            ): array {"
  ],
  [
    "Domain/Workflow/Runtime/ApprovalRuntimeService.php",
    "                $stored = json_decode((string) $instance->form_data, true);\n",
    "                $stored = json_decode((string) $instance->form_data, true);\n                // jdy2-xb: resync whole —— 补旧值时照单子整份补：没授权的字段、明细的行数也要一致，不然只授权一列的人会一直对不上。\n                // 只有表单服务会带 resync，内容是它刚从库里读的\n                $granted = $editable;\n                if ($resync) {\n                    $columns = is_array($map['subforms'] ?? null) ? $map['subforms'] : [];\n                    $editable = array_values(array_unique(array_map('strval', [\n                        ...array_keys(array_diff_key(is_array($map['codes'] ?? null) ? $map['codes'] : [], $columns)),\n                        ...array_values($columns),\n                        ...array_filter($granted, static fn ($id): bool => ! isset($columns[$id])),\n                    ])));\n                }\n"
  ],
  [
    "Domain/Workflow/Runtime/ApprovalRuntimeService.php",
    "                if ($patched['changes'] === []) {\n                    return ['changed' => 0, 'form_data' => $patched['data']];\n                }",
    "                if ($patched['changes'] === []) {\n                    return ['changed' => 0]; // jdy2-xb: sync without data (none)\n                }"
  ],
  [
    "Domain/Workflow/Runtime/ApprovalRuntimeService.php",
    "                    'updated_at' => now(),\n                ]);\n\n                DB::connection($conn)->table(ApprovalRuntimeSchema::actionsTable($systemId))->insert([",
    "                    'updated_at' => now(),\n                ]);\n                if ($resync) { // 他没有权限的字段（还有整张明细，里面可能有隐藏列）只记改了哪个，不记值\n                    $sheets = array_map('strval', array_values(is_array($map['subforms'] ?? null) ? $map['subforms'] : []));\n                    $patched['changes'] = array_map(static fn (array $c): array => in_array($c['field_id'], $granted, true) && ! in_array($c['field_id'], $sheets, true)\n                        ? $c : array_diff_key($c, ['before' => 1, 'after' => 1]), $patched['changes']);\n                }\n\n                DB::connection($conn)->table(ApprovalRuntimeSchema::actionsTable($systemId))->insert(["
  ],
  [
    "Domain/Workflow/Runtime/ApprovalRuntimeService.php",
    "                    'to_node_id' => null,\n                    'payload' => json_encode(['changes' => $patched['changes']], JSON_UNESCAPED_UNICODE),\n                    'created_at' => now(),",
    "                    'to_node_id' => null,\n                    'payload' => json_encode(['changes' => $patched['changes']] + ($resync ? ['resync' => true] : []), JSON_UNESCAPED_UNICODE),\n                    'created_at' => now(),"
  ],
  [
    "Domain/Workflow/Runtime/ApprovalRuntimeService.php",
    "\n                return ['changed' => count($patched['changes']), 'form_data' => $patched['data']];\n            });",
    "\n                return ['changed' => count($patched['changes'])]; // jdy2-xb: sync without data (some)\n            });"
  ],
  [
    "Domain/Workflow/Runtime/ApprovalRuntimeService.php",
    "                'i.form_data',\n                'i.flow_version_id',\n            ]);\n",
    "                'i.form_data',\n                'i.flow_snapshot', // jdy2-xb: task list columns\n                'i.field_map',\n                'i.flow_version_id',\n            ])\n            ->where('t.status', '!=', 'queued'); // 还没轮到的加签人：详情打不开，列表里也不该有\n"
  ],
  [
    "Domain/Workflow/Runtime/ApprovalRuntimeService.php",
    "\n        return $q->limit(self::LIST_LIMIT)->get()->map(static function ($r) use ($systemId) {\n            $formData = json_decode((string) ($r->form_data ?? ''), true);\n",
    "\n        return $q->limit(self::LIST_LIMIT)->get()->map(function ($r) use ($systemId, $userId) {\n            $formData = $this->jdy2TaskFormData($r, $userId); // jdy2-xb: task list values\n"
  ],
  [
    "Domain/Workflow/Runtime/ApprovalRuntimeService.php",
    "            $comment\n        ): array {\n            return DB::connection($conn)->transaction(function () use (\n                $conn,\n                $systemId,",
    "            $comment\n        ): array {\n            return $this->jdy2Transaction($conn, function () use (\n                $conn,\n                $systemId,"
  ],
  [
    "Domain/Workflow/Runtime/ApprovalRuntimeService.php",
    "            $signatureFileId\n        ): array {\n            return DB::connection($conn)->transaction(function () use (\n                $conn,\n                $systemId,",
    "            $signatureFileId\n        ): array {\n            return $this->jdy2Transaction($conn, function () use (\n                $conn,\n                $systemId,"
  ],
  [
    "Domain/Workflow/Runtime/ApprovalFieldVisibility.php",
    "            unset($subforms[$fieldId]);\n            $code = trim((string) ($fieldCodes[$fieldId] ?? ''));",
    "            unset($subforms[$fieldId]);\n            unset($formData[$fieldId]); // jdy2-xb: strip by id\n            $hiddenCodes[] = $fieldId;\n            $code = trim((string) ($fieldCodes[$fieldId] ?? ''));"
  ],
  [
    "Http/Controllers/ApprovalRuntimeController.php",
    "        return $this->guard(fn () => response()->json([\n            'items' => $this->runtime->listStatesByForms($companyId, (int) $validated['system_id'], $ids),\n        ]));",
    "        return $this->guard(fn () => response()->json([\n            'items' => $this->runtime->listStatesByForms($companyId, (int) $validated['system_id'], $ids, (int) $request->headers->get('X-User-Id', 0)), // jdy2-xb: states viewer id\n        ]));"
  ],
  [
    "Http/Controllers/ApprovalRuntimeController.php",
    "            'form_data' => 'required|array',\n        ]);",
    "            'form_data' => 'required|array',\n            'resync' => 'sometimes|boolean',\n        ]);"
  ],
  [
    "Http/Controllers/ApprovalRuntimeController.php",
    "            $validated['form_data'],\n        )));",
    "            $validated['form_data'],\n            (bool) ($validated['resync'] ?? false), // jdy2-xb: resync\n        )));"
  ],
  [
    "Http/Controllers/ApprovalRuntimeController.php",
    "\n            return response()->json([\n                'message' => 'approval runtime operation failed',\n                'error' => $msg,\n            ], 500);\n        }",
    "\n            // jdy2-xb: no internals (approval) —— 原文里有数据库语句，只进日志\n            if ($e instanceof \\PDOException && preg_match('/deadlock|lock wait timeout/i', $msg) === 1) {\n                return response()->json(['message' => '有人正在处理同一张单子，请刷新后再试'], 409);\n            }\n\n            return response()->json(['message' => 'approval runtime operation failed'], 500);\n        }"
  ]
];

export default function ({ newcube, fs }) {
  if (!newcube) return;
  const root = path.join(newcube, 'services/workflow-service/app');
  if (fs.existsSync(path.join(root, 'Domain/Workflow/Runtime/ApprovalRuntimeService.php'))
    && fs.readFileSync(path.join(root, 'Domain/Workflow/Runtime/ApprovalRuntimeService.php'), 'utf8').includes('$this->jdy2WithViewer(')) return;
  const files = new Map();
  for (const [rel, search, replacement] of EDITS) {
    const file = path.join(root, rel);
    const text = files.get(file) ?? fs.readFileSync(file, 'utf8');
    const n = text.split(search).length - 1;
    if (n !== 1) throw new Error(`xb-workflow: ${rel} 的原文出现 ${n} 次，应为 1 次`);
    files.set(file, text.split(search).join(replacement));
  }
  // 最后写 ApprovalRuntimeService.php（它是「已打过」的标记），中途停了可以重来
  for (const [file, text] of [...files].reverse()) fs.writeFileSync(file, text);
}
