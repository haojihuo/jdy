/**
 * 99z-walk-rt3b.mjs —— RT3 在 R18 上第二轮走查（product/fix-handoff/OB-走查问题.md「十」一节）。
 *
 *   views/basic-settings/approval-flow-designer/index.vue   4 处：节点开了「转交」「加签」却没圈人，保存、启用、在「管理已有版本」里启用时拦下，说清是哪个节点
 *   views/approval-app/todo-detail/index.vue                4 处：已经启用的老流程开着却没圈人时，按钮照样显示，点了说明该找谁补
 *                                                                 （可选的人仍只认设计时圈好的，不放宽成任何人）
 *   views/approval-app/{todo,done}/index.vue                各 3 处：标题后面带上单据里的流水号或第一个单行文本
 *   views/basic-settings/approval-flow-designer/components/settings-panel.vue
 *                                                            2 处：转交、加签候选人下面的旧提示「不选人时按钮不会出现」改成现在的规则（RT3 第三轮）
 *
 * 依赖 99z-walk-rt3（审批编号那一行）；可重复执行。
 */
import path from 'node:path';

export default function ({ vueweb, patch, patchReplaceAll }) {
  if (!vueweb) return;
  const src = (p) => path.join(vueweb, 'src', p);

  // ---------- 设计器：开着却没圈人不让保存、启用 ----------
  const designer = src('views/basic-settings/approval-flow-designer/index.vue');
  patch({
    file: designer,
    marker: 'jdy2-rt3b: candidate import',
    anchor: "import { pruneBrokenFlowNodes } from './utils/flow-nodes';\n",
    insert:
      "import { emptyCandidateButtons } from '@/jdy2/approval/candidate-buttons'; // jdy2-rt3b: candidate import\n" +
      '// jdy2-rt3b: candidate check —— 转交、加签的人继承本节点字段权限，只能从圈好的人里选；开着却不圈人，审批人那里就没人可选\n' +
      'function jdy2CandidateProblem(nodes: unknown = ctx.flow.nodes): boolean {\n' +
      '  const bad = emptyCandidateButtons(nodes);\n' +
      '  if (bad.length === 0) return false;\n' +
      "  ElMessage.warning({ message: `${bad.join('、')}开着，但没有选可以交给谁。请在按钮设置里选好人，或者把它关掉`, duration: 6000 });\n" +
      '  return true;\n' +
      '}\n',
  });
  patch({
    file: designer,
    marker: 'jdy2-rt3b: check on save',
    anchor: '  saving.value = true;\n  try {\n    const res = await saveApprovalFlow({\n',
    insert: '  if (jdy2CandidateProblem()) return; // jdy2-rt3b: check on save\n',
    before: true,
  });
  patch({
    file: designer,
    marker: 'jdy2-rt3b: check on enable',
    anchor: "  if (isDirty.value) {\n    ElMessage.warning('流程有未保存的改动，请先保存后再启用');\n    return;\n  }\n",
    insert: '  if (jdy2CandidateProblem()) return; // jdy2-rt3b: check on enable\n',
  });
  // 「管理已有版本」里直接启用：那一版不在画布上，先取它的内容再查
  patch({
    file: designer,
    marker: 'jdy2-rt3b: check on version enable',
    anchor: 'async function enableVersionById(id: number): Promise<void> {\n  if (!systemAppId.value) return;\n',
    insert:
      '  // jdy2-rt3b: check on version enable\n' +
      '  try {\n' +
      '    const detail = await fetchApprovalFlowVersion(id, systemAppId.value);\n' +
      '    if (jdy2CandidateProblem(detail.flow?.nodes)) return;\n' +
      '  } catch (e) {\n' +
      "    fail(e, '启用失败');\n" +
      '    return;\n' +
      '  }\n',
  });

  // ---------- 审批端：老流程的按钮不悄悄消失 ----------
  const todoDetail = src('views/approval-app/todo-detail/index.vue');
  patch({
    file: todoDetail,
    marker: 'jdy2-rt3b: candidate import',
    anchor: "import StatusBadge from '../components/status-badge.vue';\n",
    insert: "import { candidateButtonState, noCandidateMessage } from '@/jdy2/approval/candidate-buttons'; // jdy2-rt3b: candidate import\n",
  });
  patch({
    file: todoDetail,
    marker: 'jdy2-rt3b: candidate hint',
    anchor: 'const canAddSign = computed(\n  () => canAct.value && addSignCandidates.value.length > 0 && addSignModes.value.length > 0,\n);\n',
    insert:
      '// jdy2-rt3b: candidate hint —— 节点开了转交 / 加签却没圈人（老流程）：按钮照样显示，点了说明该找谁补。\n' +
      '// 加签来的任务本来就不能再转交、加签，不显示\n' +
      'function jdy2CandidateHint(key: \'transfer\' | \'addSign\'): boolean {\n' +
      '  if (!canAct.value) return false;\n' +
      '  const task = instance.value?.tasks?.find((t) => t.id === taskId.value);\n' +
      '  if (task?.sign_mode) return false;\n' +
      '  return candidateButtonState(instance.value?.flow_snapshot as { nodes?: unknown } | undefined, activeNodeId.value, key) === \'empty\';\n' +
      '}\n' +
      "const showTransfer = computed(() => canTransfer.value || jdy2CandidateHint('transfer'));\n" +
      "const showAddSign = computed(() => canAddSign.value || jdy2CandidateHint('addSign'));\n" +
      "function jdy2ExplainNoCandidate(key: 'transfer' | 'addSign'): void {\n" +
      "  ElMessageBox.alert(noCandidateMessage(key), key === 'transfer' ? '转交' : '加签', { confirmButtonText: '知道了' }).catch(() => {});\n" +
      '}\n',
  });
  for (const [from, to] of [
    [
      '<ElButton v-if="canTransfer" :loading="acting" @click="openTransfer">转交</ElButton>',
      '<ElButton v-if="showTransfer" :loading="acting" @click="canTransfer ? openTransfer() : jdy2ExplainNoCandidate(\'transfer\')">转交</ElButton>',
    ],
    [
      '<ElButton v-if="canAddSign" :loading="acting" @click="openAddSign">加签</ElButton>',
      '<ElButton v-if="showAddSign" :loading="acting" @click="canAddSign ? openAddSign() : jdy2ExplainNoCandidate(\'addSign\')">加签</ElButton>',
    ],
  ]) {
    patchReplaceAll({ file: todoDetail, marker: to, search: from, replacement: to, expect: 1 });
  }

  // ---------- 按钮设置里候选人下面的提示：按现在的规则说（RT3 第三轮，OB 交接单第十四节） ----------
  const panel = src('views/basic-settings/approval-flow-designer/components/settings-panel.vue');
  for (const [key, label] of [['transfer', '转交'], ['addSign', '加签']]) {
    patchReplaceAll({
      file: panel,
      marker: `jdy2-rt3c: ${key} hint`,
      search: `                    <p class="form-tip">不选人时该节点的${label}按钮不会出现。</p>\n`,
      replacement:
        `                    <!-- jdy2-rt3c: ${key} hint -->\n` +
        `                    <p class="form-tip">开着${label}就必须选人，不选人不能保存、不能启用。以前已经启用、没选人的流程，审批人那里照样有${label}按钮，点了会说明要先请管理员在这里选人。</p>\n`,
      expect: 1,
    });
  }

  // ---------- 待办 / 已办标题带上单据内容 ----------
  for (const page of ['todo', 'done']) {
    const file = src(`views/approval-app/${page}/index.vue`);
    patch({
      file,
      marker: 'jdy2-rt3b: summary import',
      anchor: "} from '../utils/form-display';\n",
      insert: "import { approvalTitleWithSummary, loadApprovalSummaryFields } from '@/jdy2/approval/list-summary'; // jdy2-rt3b: summary import\n",
    });
    patch({
      file,
      marker: 'jdy2-rt3b: summary fields',
      anchor: '  const next: Record<string, { title: string; nodeName: string }> = {};\n',
      insert: '  await loadApprovalSummaryFields(list); // jdy2-rt3b: summary fields\n',
      before: true,
    });
    patchReplaceAll({
      file,
      marker: 'jdy2-rt3b: summary title',
      search: '      columnName: names.get(key),\n',
      replacement: '      columnName: approvalTitleWithSummary(names.get(key), t), // jdy2-rt3b: summary title\n',
      expect: 1,
    });
  }
}
