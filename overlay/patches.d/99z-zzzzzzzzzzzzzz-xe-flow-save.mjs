/**
 * 99z-zzzzzzzzzzzzzz-xe-flow-save.mjs —— XE（2026-12-23 按线上源码重合）：启用中的审批流程不能被存坏。可重复执行。
 * 取代没有上过线的 99z-xe-approval.mjs；原包里「没设置审批人为空时怎么办 → 改成暂停」没有放进来，要另外定。
 *   workflow-service ApprovalFlowService.php        往启用中的版本保存，按「启用」那一套检查（ActiveFlowSaveCheck）
 *   backend ApprovalFlowEngineController.php        保存时也带 X-Jdy2-Flow-Check，条件分支检查和启用同一个口径
 */
import path from 'node:path';

// 新内容里包含旧内容，主脚本数旧内容分不出打没打过：新内容已经有 expect 处就跳过，免得重铺时再插一遍
const applied = (fs, { file, replacement, expect }) =>
  fs.existsSync(file) && fs.readFileSync(file, 'utf8').split(replacement).length - 1 === expect;

export default function ({ newcube, fs, patch, patchReplaceAll }) {
  if (!newcube) return;
  const swap = (rel, marker, search, replacement) => {
    const op = { file: path.join(newcube, rel), marker, search, replacement, expect: 1 };
    if (!applied(fs, op)) patchReplaceAll(op);
  };
  swap('backend/app/Http/Controllers/Api/V1/ApprovalFlowEngineController.php', 'jdy2-xe: flow check on save',
    '$r = $this->client($request)->post($this->url(), $validated);',
    "$r = $this->client($request)->withHeaders(['X-Jdy2-Flow-Check' => '1'])->post($this->url(), $validated); // jdy2-xe: flow check on save");
  const service = 'services/workflow-service/app/Domain/Workflow/ApprovalFlowService.php';
  swap(service, 'use \\App\\Jdy2\\ActiveFlowSaveCheck;', 'class ApprovalFlowService\n{\n',
    'class ApprovalFlowService\n{\n    use \\App\\Jdy2\\ActiveFlowSaveCheck; // jdy2-xe: an active version is checked like enabling\n\n');
  swap(service, 'jdy2-xe: save into version', "DB::connection($conn)->table($table)->where('id', $target->id)->update($payload);",
    '$this->jdy2SaveInto($conn, $table, $systemId, $columnId, (int) $target->id, $payload); // jdy2-xe: save into version');
  swap(service, 'jdy2-xe: flow shape', '        $errors = $this->collectNodeErrors($nodes);\n        if ($errors !== []) {\n            throw new \\InvalidArgumentException(\'无法启用：\'',
    '        $this->jdy2AssertFlowShape($nodes); // jdy2-xe: flow shape\n        $errors = $this->collectNodeErrors($nodes);\n        if ($errors !== []) {\n            throw new \\InvalidArgumentException(\'无法启用：\'');
}
