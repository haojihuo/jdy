/**
 * 分文件补丁 · 待办页：存完显示真正存下的值；公式没有重新计算时说清楚（2026-12-23）
 *   src/views/approval-app/todo-detail/index.vue
 * 排在 approval-save-tip 后面。跑几遍结果一样。
 */
const OPS = [
  {
    "file": "src/views/approval-app/todo-detail/index.vue",
    "search": "\n/** 说得清的失败用弹窗，免得一闪就没",
    "replacement": "\n/** 存完重新取一次：公式由服务端算，页面上显示的不一定是真正存下的。取的时候又改了的不动，免得冲掉 */\nasync function refreshSaved(): Promise<void> {\n  try {\n    const inst = await fetchApprovalInstance(\n      instanceId.value,\n      systemId.value > 0 ? systemId.value : undefined,\n      taskId.value,\n    );\n    if (!formView.value?.dirty) instance.value = inst;\n  } catch {\n    ElMessage.warning('已保存，但页面没有刷新成功，请重新打开查看');\n  }\n}\n\n/** 说得清的失败用弹窗，免得一闪就没"
  },
  {
    "file": "src/views/approval-app/todo-detail/index.vue",
    "search": "    await formView.value.saveEdits();\n    ElMessage.success('已保存');\n",
    "replacement": "    await formView.value.saveEdits();\n    const kept = formView.value.keptTip;\n    await refreshSaved();\n    if (kept) await ElMessageBox.alert(`${kept}。`, '已保存', { confirmButtonText: '知道了' }).catch(() => {});\n    else ElMessage.success('已保存');\n"
  },
  {
    "file": "src/views/approval-app/todo-detail/index.vue",
    "search": "      ElMessage.error(extractFormSaveError(e));\n      return;\n    }\n    const res",
    "replacement": "      ElMessage.error(extractFormSaveError(e));\n      return;\n    }\n    // 有公式没重算：别让人以为批的是新值，先问一声\n    const kept = saved ? formView.value?.keptTip : '';\n    if (kept && !(await confirmKept(kept, action))) {\n      decisionVisible.value = false;\n      await refreshSaved();\n      return;\n    }\n    const res"
  },
  {
    "file": "src/views/approval-app/todo-detail/index.vue",
    "search": "async function commitDecision(",
    "replacement": "async function confirmKept(kept: string, action: 'approve' | 'reject'): Promise<boolean> {\n  const text = `内容已保存，但${kept}。要继续${action === 'reject' ? '拒绝' : '办理'}吗？`;\n  return ElMessageBox.confirm(text, '请确认', { confirmButtonText: '继续', cancelButtonText: '先不办' }).then(\n    () => true,\n    () => false,\n  );\n}\n\nasync function commitDecision("
  }
];

export default function approvalKeptTip({ vueweb, path, fs, patchReplaceAll }) {
  if (!vueweb) return;
  for (const op of OPS) {
    const file = path.join(vueweb, op.file);
    // 替换后的文字里仍可能含原片段，先看打过没有
    if (fs.existsSync(file) && fs.readFileSync(file, 'utf8').includes(op.replacement)) continue;
    patchReplaceAll({ ...op, file, marker: op.replacement, expect: 1 });
  }
}
