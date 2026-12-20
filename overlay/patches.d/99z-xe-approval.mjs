/**
 * 分文件补丁 · XE 审批保存检查与空审批人（product/fix-handoff/XE-审批和限流.md，S06-5）。幂等；排在 99y 之后。
 *
 *   newcube/backend
 *     Api/V1/ApprovalFlowEngineController.php         保存时也带 X-Jdy2-Flow-Check（条件分支检查和「启用」同一个口径）
 *   newcube/services/workflow-service
 *     ApprovalFlowService.php                         往启用中的版本保存，按启用的检查来
 *     Runtime/ApprovalEmptyApproverPolicy.php         没写过「审批人为空时」的节点：跳过 → 暂停
 *     tests/Feature/ApprovalEmptyApproverPolicyTest.php   上面这条的上游测试跟着改
 *   vueweb/src
 *     approval-flow-designer/{types.ts,index.vue}     没写过的显示成「流程暂停」，和运行时一致
 */
export default function approvalSaveGuard({ newcube, vueweb, path, patch, patchReplaceAll }) {
  const swap = (file, marker, search, replacement) =>
    patchReplaceAll({ file, marker, search, replacement, expect: 1 });

  if (newcube) {
    swap(
      path.join(newcube, 'backend/app/Http/Controllers/Api/V1/ApprovalFlowEngineController.php'),
      'jdy2-xe: flow check on save',
      '$r = $this->client($request)->post($this->url(), $validated);',
      "$r = $this->client($request)->withHeaders(['X-Jdy2-Flow-Check' => '1'])->post($this->url(), $validated); // jdy2-xe: flow check on save",
    );

    const wf = path.join(newcube, 'services/workflow-service');
    const service = path.join(wf, 'app/Domain/Workflow/ApprovalFlowService.php');
    patch({
      file: service,
      marker: 'use \\App\\Jdy2\\ActiveFlowSaveCheck;',
      anchor: 'class ApprovalFlowService\n{\n',
      insert: '    use \\App\\Jdy2\\ActiveFlowSaveCheck; // jdy2-xe: an active version is checked like enabling\n\n',
    });
    swap(
      service,
      'jdy2-xe: save into version',
      "DB::connection($conn)->table($table)->where('id', $target->id)->update($payload);",
      '$this->jdy2SaveInto($conn, $table, $systemId, $columnId, (int) $target->id, $payload); // jdy2-xe: save into version',
    );

    const policy = path.join(wf, 'app/Domain/Workflow/Runtime/ApprovalEmptyApproverPolicy.php');
    swap(
      policy,
      'jdy2-xe: unset means pause',
      "if ($raw === null || $raw === '') {\n            return self::SKIP;",
      "if ($raw === null || $raw === '') { // jdy2-xe: unset means pause\n            return self::PAUSE;",
    );
    swap(
      policy,
      '没写过这一项的按 pause',
      '没写过这一项的老快照按 skip，那是建节点时的默认值，不能借归一化改掉既有行为。',
      '没写过这一项的按 pause：没人说过可以跳过，就不能替他把审批放行（S06-5）。',
    );
    swap(
      path.join(wf, 'tests/Feature/ApprovalEmptyApproverPolicyTest.php'),
      'test_missing_value_pauses',
      `    public function test_missing_value_keeps_the_old_default(): void
    {
        // 老快照没写过这一项，归一化不能借机改掉既有行为
        $this->assertSame('skip', $this->policy->normalize(null));
        $this->assertSame('skip', $this->policy->normalize(''));`,
      `    public function test_missing_value_pauses(): void
    {
        // 没写过这一项：没人说过可以跳过，停下来等人处理（S06-5）
        $this->assertSame('pause', $this->policy->normalize(null));
        $this->assertSame('pause', $this->policy->normalize(''));`,
    );
  }

  if (vueweb) {
    const dir = path.join(vueweb, 'src/views/basic-settings/approval-flow-designer');
    swap(
      path.join(dir, 'types.ts'),
      'jdy2-xe: unset means pause',
      "if (raw === undefined || raw === null || raw === '') return 'skip';",
      "if (raw === undefined || raw === null || raw === '') return 'pause'; // jdy2-xe: unset means pause, same as the runtime",
    );
    swap(
      path.join(dir, 'index.vue'),
      'jdy2-xe: unset means pause',
      "node.advanced ??= { autoApprove: [], emptyPolicy: 'skip', emptyPolicyMembers: [] };",
      "node.advanced ??= { autoApprove: [], emptyPolicy: 'pause', emptyPolicyMembers: [] }; // jdy2-xe: unset means pause",
    );
  }
}
