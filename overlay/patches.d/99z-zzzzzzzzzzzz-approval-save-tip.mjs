/**
 * 分文件补丁 · 待办页：先保存再办审批，哪一步没成说清楚（2026-12-23）
 *   src/views/approval-app/todo-detail/index.vue
 * 跑几遍结果一样。
 */
const OPS = [
  {
    "file": "src/views/approval-app/todo-detail/index.vue",
    "search": "import StatusBadge from '../components/status-badge.vue';\nimport {\n",
    "replacement": "import StatusBadge from '../components/status-badge.vue';\nimport { type Failure, describeActionFailure, describeSaveFailure } from '../utils/save-failure';\nimport {\n"
  },
  {
    "file": "src/views/approval-app/todo-detail/index.vue",
    "search": "\n/** 单独保存表单改动，不推进流程：审批人可以改一半先存着 */\n",
    "replacement": "\n/** 说得清的失败用弹窗，免得一闪就没；返回 false 表示没有专门的说法，照原来的提示 */\nasync function showFailure(failure: Failure | null): Promise<boolean> {\n  if (!failure) return false;\n  await ElMessageBox.alert(failure.text, failure.title, { confirmButtonText: '知道了' }).catch(() => {});\n  if (failure.gone) await load();\n  return true;\n}\n\n/** 单独保存表单改动，不推进流程：审批人可以改一半先存着 */\n"
  },
  {
    "file": "src/views/approval-app/todo-detail/index.vue",
    "search": "  } catch (e) {\n    ElMessage.error(extractFormSaveError(e));\n",
    "replacement": "  } catch (e) {\n    if (await showFailure(describeSaveFailure(e, false))) return;\n    ElMessage.error(extractFormSaveError(e));\n"
  },
  {
    "file": "src/views/approval-app/todo-detail/index.vue",
    "search": "): Promise<void> {\n  acting.value = true;\n  try {\n",
    "replacement": "): Promise<void> {\n  acting.value = true;\n  let saved = false;\n  try {\n"
  },
  {
    "file": "src/views/approval-app/todo-detail/index.vue",
    "search": "    try {\n      await formView.value?.saveEdits();\n    } catch (e) {\n",
    "replacement": "    try {\n      saved = (await formView.value?.saveEdits()) === true;\n    } catch (e) {\n"
  },
  {
    "file": "src/views/approval-app/todo-detail/index.vue",
    "search": "    } catch (e) {\n      ElMessage.error(extractFormSaveError(e));\n",
    "replacement": "    } catch (e) {\n      if (await showFailure(describeSaveFailure(e, true))) return;\n      ElMessage.error(extractFormSaveError(e));\n"
  },
  {
    "file": "src/views/approval-app/todo-detail/index.vue",
    "search": "    }\n  } catch (e) {\n    ElMessage.error(extractApprovalRuntimeError(e));\n",
    "replacement": "    }\n  } catch (e) {\n    const failure = describeActionFailure(e, saved);\n    if (failure?.gone) decisionVisible.value = false;\n    if (await showFailure(failure)) return;\n    ElMessage.error(extractApprovalRuntimeError(e));\n"
  }
];

export default function approvalSaveTip({ vueweb, path, fs, patchReplaceAll }) {
  if (!vueweb) return;
  for (const op of OPS) {
    const file = path.join(vueweb, op.file);
    // 替换后的文字里仍可能含原片段，先看打过没有
    if (fs.existsSync(file) && fs.readFileSync(file, 'utf8').includes(op.replacement)) continue;
    patchReplaceAll({ ...op, file, marker: op.replacement, expect: 1 });
  }
}
