/**
 * 分文件补丁 · P4 审批兜底（product/fix-handoff/P4-审批兜底.md）。幂等；排在 30 和 99x 之后，99x 打没打过都能匹配。
 *
 *   newcube/backend
 *     bootstrap/providers.php                         +1 行注册
 *     Api/V1/ApprovalFlowEngineController.php         启用时带 X-Jdy2-Flow-Check，只有人点的启用才拦
 *   newcube/services/workflow-service
 *     bootstrap/providers.php                         +1 行注册
 *     ApprovalFlowService.php                         启用检查：条件分支要照顾到所有情况
 *     Runtime/ConditionEvaluator.php                  走不通时抛 NoBranchMatched（仍是 InvalidArgumentException）
 *     Runtime/ApprovalRuntimeEngine.php               走不通转「暂停」
 *     Runtime/ApprovalRuntimeService.php              启流包进事务；提交 / 重新提交走不通整个回滚并给中文原因
 *   newcube/services/forms-service
 *     FormInstanceService.php                         退回草稿的提示带上具体原因（改的是 30 号补丁追加的那一行）
 *   vueweb/src
 *     approval-flow-designer/{use-flow-designer.ts,components/condition-node.vue,components/settings-panel.vue}
 *     approval-flow/index.vue                         「走不动的单子」入口
 *     approval-app/components/readonly-detail.vue、approval-app/todo-detail/index.vue、service/api/approval-runtime.ts   提示
 */
export default function approvalOtherwise({ newcube, vueweb, path, patch, patchReplaceAll }) {
  /** 把一段原文换掉；marker 写在新文字里，重复跑时跳过 */
  const swap = (file, marker, search, replacement) =>
    patchReplaceAll({ file, marker, search, replacement, expect: 1 });

  if (newcube) {
    const register = (dir) =>
      patch({
        file: path.join(newcube, dir, 'bootstrap/providers.php'),
        marker: 'Jdy2ApprovalStuckServiceProvider::class',
        anchor: 'App\\Providers\\AppServiceProvider::class,',
        insert: '\n    App\\Providers\\Jdy2ApprovalStuckServiceProvider::class, // jdy2-p4: approval otherwise',
      });
    register('backend');
    register('services/workflow-service');
    swap(
      path.join(newcube, 'backend/app/Http/Controllers/Api/V1/ApprovalFlowEngineController.php'),
      'jdy2-p4: flow check',
      "$r = $this->client($request)->post($this->url('/'.$id.'/enable'), $validated);",
      "$r = $this->client($request)->withHeaders(['X-Jdy2-Flow-Check' => '1'])->post($this->url('/'.$id.'/enable'), $validated); // jdy2-p4: flow check",
    );

    const wf = (p) => path.join(newcube, 'services/workflow-service/app/Domain/Workflow', p);
    patch({
      file: wf('ApprovalFlowService.php'),
      marker: 'jdy2-p4: branch coverage',
      anchor: "            if ($type === 'condition' && is_array($node['branches'] ?? null)) {\n",
      insert: '                array_push($errors, ...\\App\\Jdy2\\BranchCoverage::enableErrors($node)); // jdy2-p4: branch coverage\n',
    });
    swap(
      wf('Runtime/ConditionEvaluator.php'),
      'App\\Jdy2\\NoBranchMatched',
      "throw new \\InvalidArgumentException('condition node has no matching branch and no default');",
      "throw new \\App\\Jdy2\\NoBranchMatched('条件分支里没有一条符合，也没有「其他情况」');",
    );
    const engine = wf('Runtime/ApprovalRuntimeEngine.php');
    patch({
      file: engine,
      marker: 'use \\App\\Jdy2\\NoBranchHandling;',
      anchor: "    private const OPEN_STATUSES = ['pending', 'queued'];\n",
      insert: '\n    use \\App\\Jdy2\\NoBranchHandling; // jdy2-p4: pause when no branch matches\n',
    });
    swap(
      engine,
      'jdy2-p4: no branch',
      `                $matched = $this->conditions->matchBranch(
                    $this->deptScope->expandConditionNode($conn, $node),
                    $values
                );
`,
      `                try { // jdy2-p4: no branch
                    $matched = $this->conditions->matchBranch($this->deptScope->expandConditionNode($conn, $node), $values);
                } catch (\\App\\Jdy2\\NoBranchMatched) {
                    return $this->jdy2PauseNoBranch($conn, $systemId, $instance, $node, $parentNodeId, $branchId);
                }
`,
    );

    const runtime = wf('Runtime/ApprovalRuntimeService.php');
    patch({
      file: runtime,
      marker: 'use \\App\\Jdy2\\StuckInstances;',
      anchor: '    private const LIST_LIMIT = 200;\n',
      insert: '\n    use \\App\\Jdy2\\StuckInstances; // jdy2-p4: stuck instances\n',
    });
    // 启流：插实例和推进放进同一个事务，走不通就什么都不留
    patch({
      file: runtime,
      marker: 'jdy2-p4: start in transaction',
      anchor: "            $instanceId = (int) DB::connection($conn)->table(ApprovalRuntimeSchema::instancesTable($systemId))->insertGetId([\n                'system_id' => $systemId,\n",
      before: true,
      insert:
        '            // jdy2-p4: start in transaction\n' +
        '            $instanceId = (int) DB::connection($conn)->transaction(function () use ($conn, $systemId, $columnId, $formInstanceId, $formDefinitionId, $template, $flow, $formData, $fieldMap, $userId): int {\n',
    });
    swap(
      runtime,
      'jdy2-p4: start no branch',
      '            $this->engine->advanceMain($conn, $systemId, $instance, 0);\n',
      '            $this->engine->advanceMain($conn, $systemId, $instance, 0); // jdy2-p4: start no branch\n            $this->engine->jdy2FailIfNoBranch($conn, $systemId, $instanceId);\n\n            return $instanceId;\n            });\n',
    );
    patch({
      file: runtime,
      marker: 'jdy2-p4: resubmit no branch',
      anchor: `                $this->engine->resubmit(
                    $conn,
                    $systemId,
                    DB::connection($conn)->table($table)->where('id', (int) $instance->id)->first(),
                    $userId
                );
`,
      insert: '                $this->engine->jdy2FailIfNoBranch($conn, $systemId, (int) $instance->id); // jdy2-p4: resubmit no branch\n',
    });

    swap(
      path.join(newcube, 'services/forms-service/app/Domain/Forms/FormInstanceService.php'),
      'jdy2-p4: start reason',
      "$result['message'] = '审批没有发起成功，单据已退回草稿，请稍后重新提交';",
      "$result['message'] = \\App\\Jdy2\\ApprovalStartReason::draftMessage($result); // jdy2-p4: start reason",
    );
  }

  if (!vueweb) return;
  const src = (p) => path.join(vueweb, 'src', p);
  const dir = 'views/basic-settings/approval-flow-designer/';

  // ---------- 设计器 ----------
  const use = src(`${dir}use-flow-designer.ts`);
  patch({
    file: use,
    marker: 'jdy2-p4: otherwise import',
    anchor: "import { pruneBrokenFlowNodes } from './utils/flow-nodes';\n",
    insert: "import { OTHERWISE_NAME, insertBeforeOtherwise } from './utils/otherwise'; // jdy2-p4: otherwise import\n",
  });
  swap(use, 'isDefault ? OTHERWISE_NAME', "isDefault ? '其它情况'", 'isDefault ? OTHERWISE_NAME');
  swap(use, 'createBranch(2, true)', 'branches: [createBranch(1), createBranch(2)],', 'branches: [createBranch(1), createBranch(2, true)],');
  patch({
    file: use,
    marker: '  addDefaultBranch: (node: ConditionNode) => void;',
    anchor: '  addBranch: (node: ConditionNode) => void;\n',
    insert: '  /** 给没有兜底的老流程补一条「其他情况」，由人点 */\n  addDefaultBranch: (node: ConditionNode) => void;\n',
  });
  swap(
    use,
    'insertBeforeOtherwise(node.branches',
    `    const nextIndex = node.branches.length + 1;
    node.branches.push(createBranch(nextIndex));
  }
`,
    `    insertBeforeOtherwise(node.branches, createBranch(node.branches.length + 1));
  }

  function addDefaultBranch(node: ConditionNode): void {
    if (readonly.value || node.branches.some((b) => b.isDefault)) return;
    const branch = createBranch(Math.max(0, ...node.branches.map((b) => b.priority ?? 0)) + 1, true);
    node.branches.push(branch);
    selectBranch(node.branches[node.branches.length - 1]);
  }
`,
  );
  swap(
    use,
    'branch.isDefault || node.branches.length <= 2',
    'if (node.branches.length <= 2) return; // 条件分支至少保留 2 条',
    'if (branch.isDefault || node.branches.length <= 2) return; // 「其他情况」不能删；条件分支至少保留 2 条',
  );
  patch({ file: use, marker: '    addDefaultBranch,\n', anchor: '    addBranch,\n', insert: '    addDefaultBranch,\n' });

  const cond = src(`${dir}components/condition-node.vue`);
  swap(cond, '以上都不符合时走这里', "return '其它情况进入此分支';", "return '以上都不符合时走这里';");
  swap(
    cond,
    "branch.isDefault ? '最后'",
    '优先级{{ branch.priority }}',
    "{{ branch.isDefault ? '最后' : `优先级${branch.priority}` }}",
  );
  swap(
    cond,
    '!branch.isDefault && node.branches.length > 2',
    'v-if="!ctx.readonly.value && node.branches.length > 2"',
    'v-if="!ctx.readonly.value && !branch.isDefault && node.branches.length > 2"',
  );
  patch({
    file: cond,
    marker: 'approval.branch-default-add',
    anchor: '        添加条件\n      </button>\n',
    insert: `      <button
        v-if="!node.branches.some((b) => b.isDefault)"
        type="button"
        class="cond__add cond__add--otherwise"
        data-ai="approval.branch-default-add"
        title="哪一条都不符合的单据走这里"
        @click="ctx.addDefaultBranch(node)"
      >
        <ElIcon><Plus /></ElIcon>
        补上其他情况
      </button>
`,
  });
  patch({
    file: cond,
    marker: '.cond__add--otherwise {',
    anchor: '.cond__del {\n',
    before: true,
    insert: `.cond__add--otherwise {
  border-color: var(--el-color-warning);
  background: var(--el-color-warning-light-9);
  color: var(--el-color-warning);
}

`,
  });
  swap(
    src(`${dir}components/settings-panel.vue`),
    '上面的条件都不符合时',
    '默认分支：当以上条件均不满足时进入此分支，无需配置条件。',
    '上面的条件都不符合时，单据走这里。不用设条件，往下加审批节点就能决定交给谁审；不加就直接往下走。',
  );

  // ---------- 审批流设置：走不动的单子 ----------
  const list = src('views/basic-settings/approval-flow/index.vue');
  patch({
    file: list,
    marker: 'jdy2-p4: stuck import',
    anchor: "defineOptions({ name: 'BasicSettingsApprovalFlow' });\n",
    before: true,
    insert: "import StuckInstances from '@/jdy2/approval/stuck-instances.vue'; // jdy2-p4: stuck import\n\n",
  });
  patch({
    file: list,
    marker: '<StuckInstances',
    anchor: '          <div class="approval-flow-page__rows flex flex-col gap-12px">\n',
    before: true,
    insert: `          <StuckInstances
            :key="selected.key"
            :system-id="selected.systemAppId"
            :column-id="selected.columnId ?? 0"
            :user-names="userNameMap"
          />

`,
  });

  // ---------- 提示 ----------
  patch({
    file: src('service/api/approval-runtime.ts'),
    marker: 'jdy2-p4: reverted to draft',
    anchor: '  if (a.ok === false) {\n',
    insert: "    if (a.reverted_to_draft === true && typeof a.message === 'string') return a.message; // jdy2-p4: reverted to draft\n",
  });
  const form = src('views/approval-app/components/approval-form-view.vue');
  patch({
    file: form,
    marker: 'jdy2-p4: start result import',
    anchor: '<script setup lang="ts">\n',
    insert: "import { describeApprovalStartResult } from '@/service/api/approval-runtime'; // jdy2-p4: start result import\n",
  });
  swap(form, 'const saved = await updateFormInstance({', '\n  await updateFormInstance({\n', '\n  const saved = await updateFormInstance({\n');
  // 数据存上了、审批却没推进（条件都不符合等）时要说出来，不能照样提示「已重新提交」
  swap(
    form,
    'jdy2-p4: start result',
    '  loadedModel.value = JSON.stringify(runtimeModel);\n}\n\ndefineExpose(',
    `  loadedModel.value = JSON.stringify(runtimeModel);
  // jdy2-p4: start result
  const problem = submitMode === 'submit' ? describeApprovalStartResult(saved?.approval) : null;
  if (problem) throw new Error(problem);
}

defineExpose(`,
  );
  const detail = src('views/approval-app/components/readonly-detail.vue');
  patch({
    file: detail,
    marker: 'const pausedHint = computed',
    anchor: "const isPaused = computed(() => instance.value?.status === 'paused');\n",
    insert: `
/** jdy2-p4：停在条件分支上和找不到审批人是两回事，说清楚该怎么办 */
const pausedHint = computed(() =>
  instance.value?.node_runs?.some(
    (run) => run.node_type === 'condition' && run.node_id === instance.value?.current_node_id,
  )
    ? '单据内容不符合条件分支里的任何一种情况，流程停在这一步。管理员可以在「审批流设置」里给它选一条路，或者退回给发起人；发起人也可以撤回后修改内容重新提交。'
    : '当前节点没有解析出可用的审批人，流程停在这一步。可撤回后重新提交，或联系管理员调整审批流配置。',
);
`,
  });
  swap(
    detail,
    ':description="pausedHint"',
    'description="当前节点没有解析出可用的审批人，流程停在这一步。可撤回后重新提交，或联系管理员调整审批流配置。"',
    ':description="pausedHint"',
  );
  swap(
    src('views/approval-app/todo-detail/index.vue'),
    'jdy2-p4: paused after approve',
    "    ElMessage.success(action === 'approve' ? '已同意' : '已拒绝');\n",
    `    // jdy2-p4: paused after approve
    if (action === 'approve' && res.instance_status === 'paused') {
      ElMessage.warning('已同意，但流程停在了下一步，没有人能接着审。请联系管理员处理');
    } else {
      ElMessage.success(action === 'reject' ? '已拒绝' : '已同意');
    }
`,
  );
}
