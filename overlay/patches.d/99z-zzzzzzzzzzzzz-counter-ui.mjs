/**
 * 分文件补丁 · 自动加减（第二期）前端：只管没有 overlay 副本的三个上游文件，其余在 overlay/vueweb/src 里
 *   system-manage/service/use-system-manage-api-data.ts   系统算的数在表单里只读
 *   system-manage/service/use-system-manage-page.ts        数量不够时说清哪一行、哪一项
 *   system-manage/pages/create-only/index.vue              同上
 * 排在最后（审批页、工具栏那几个之后）；跑几遍结果一样。
 */
const OPS = [
  {
    "file": "src/views/cube/system-manage/service/use-system-manage-api-data.ts",
    "search": "import { defaultFormSchema } from '@/views/form-designer/types/schema';\nimport { ROW_MONGO_INSTANCE_ID, mapInstanceItemToRow } from '../runtime/instance';\n",
    "replacement": "import { defaultFormSchema } from '@/views/form-designer/types/schema';\nimport { lockCounterFields } from '@/views/docgen/counter-fields';\nimport { ROW_MONGO_INSTANCE_ID, mapInstanceItemToRow } from '../runtime/instance';\n"
  },
  {
    "file": "src/views/cube/system-manage/service/use-system-manage-api-data.ts",
    "search": "\n      const schema = (res.schema || defaultFormSchema) as FormSchema;\n      const columnName = node.name?.trim();\n",
    "replacement": "\n      const saved = (res.schema || defaultFormSchema) as FormSchema;\n      const counterFields = (res as { counter_fields?: unknown }).counter_fields;\n      const schema: FormSchema = { ...saved, fieldSchema: lockCounterFields(saved.fieldSchema ?? [], counterFields) };\n      const columnName = node.name?.trim();\n"
  },
  {
    "file": "src/views/cube/system-manage/service/use-system-manage-page.ts",
    "search": "import { confirmDelete } from '@/hooks/common/confirm-delete';\nimport type { PersistedFieldSchema } from '@/views/form-designer/types/schema';\n",
    "replacement": "import { confirmDelete } from '@/hooks/common/confirm-delete';\nimport { showBatchDeleteResult, showCounterWarnings, showSaveError } from '@/views/docgen/counter-errors';\nimport type { PersistedFieldSchema } from '@/views/form-designer/types/schema';\n"
  },
  {
    "file": "src/views/cube/system-manage/service/use-system-manage-page.ts",
    "search": "        ElMessage.success(input.createMsg);\n        debugLogApprovalResponse({\n",
    "replacement": "        ElMessage.success(input.createMsg);\n        showCounterWarnings(created);\n        debugLogApprovalResponse({\n"
  },
  {
    "file": "src/views/cube/system-manage/service/use-system-manage-page.ts",
    "search": "        ElMessage.success(input.updateMsg);\n        debugLogApprovalResponse({\n",
    "replacement": "        ElMessage.success(input.updateMsg);\n        showCounterWarnings(patched);\n        debugLogApprovalResponse({\n"
  },
  {
    "file": "src/views/cube/system-manage/service/use-system-manage-page.ts",
    "search": "      if (jdy2ShowRuleViolations(error, { systemId: currentSystemId.value, columnId: currentColumnId.value })) return;\n      ElMessage.error(extractSystemAppErrorMessage(error));\n    }\n",
    "replacement": "      if (jdy2ShowRuleViolations(error, { systemId: currentSystemId.value, columnId: currentColumnId.value })) return;\n      // 已经存好、只是数稍后才算完：照保存成功收尾，留着弹窗会让人再交一次\n      if (!showSaveError(error)) return;\n      if (rowDialogMode.value === 'create') tablePage.value = 1;\n      rowDialogVisible.value = false;\n      await reloadInstanceList();\n    }\n"
  },
  {
    "file": "src/views/cube/system-manage/service/use-system-manage-page.ts",
    "search": "      ElMessage.success('已删除数据');\n    } catch (error) {\n      if (handleApiAuthError(error)) return;\n      ElMessage.error(extractSystemAppErrorMessage(error));\n    }\n  }\n\n",
    "replacement": "      ElMessage.success('已删除数据');\n    } catch (error) {\n      if (handleApiAuthError(error)) return;\n      if (showSaveError(error, 'delete')) await reloadInstanceList();\n    }\n  }\n\n"
  },
  {
    "file": "src/views/cube/system-manage/service/use-system-manage-page.ts",
    "search": "      ElMessage.success('已删除草稿');\n    } catch (error) {\n      if (handleApiAuthError(error)) return;\n      ElMessage.error(extractSystemAppErrorMessage(error));\n    }\n  }\n\n",
    "replacement": "      ElMessage.success('已删除草稿');\n    } catch (error) {\n      if (handleApiAuthError(error)) return;\n      if (showSaveError(error, 'delete')) await reloadInstanceList();\n    }\n  }\n\n"
  },
  {
    "file": "src/views/cube/system-manage/service/use-system-manage-page.ts",
    "search": "        const mongoIds = deletable\n          .map((row) => getRowMongoId(row))\n          .filter((id): id is string => Boolean(id));\n        await Promise.all(mongoIds.map((mongoId) => removeInstance(mongoId)));\n        selectedRowIds.value = [];\n        await reloadInstanceList();\n        ElMessage.success('已删除选中数据');\n        return;\n",
    "replacement": "        // 每条各记各的结果：有一条不让删时，别的已经删掉了，列表要刷新，也要说清是哪几条\n        const titleKey = dynamicTableColumns.value.find((col) => ['input_text', 'serial_number', 'textarea'].includes(col.type))?.key;\n        const results = await Promise.all(\n          deletable.flatMap((row) => {\n            const mongoId = getRowMongoId(row);\n            if (!mongoId) return [];\n            const title = titleKey ? String(row[titleKey] ?? '').trim().slice(0, 30) : '';\n            const name = title ? `「${title}」` : `第 ${dynamicTableData.value.indexOf(row) + 1} 行`;\n            return [removeInstance(mongoId).then(() => ({ name, error: undefined as unknown }), (error: unknown) => ({ name, error }))];\n          }),\n        );\n        const expired = results.find((x) => x.error && isSystemAppAuthError(x.error));\n        if (expired && handleApiAuthError(expired.error)) return;\n        selectedRowIds.value = [];\n        await reloadInstanceList();\n        showBatchDeleteResult(results);\n        return;\n"
  },
  {
    "file": "src/views/cube/system-manage/pages/create-only/index.vue",
    "search": "import { ElMessage } from 'element-plus';\nimport { extractSystemAppErrorMessage, isSystemAppAuthError } from '@/service/api/system-app';\nimport FormRuntime from '@/views/form-designer/modules/runtime/form-runtime.vue';\n",
    "replacement": "import { ElMessage } from 'element-plus';\nimport { isSystemAppAuthError } from '@/service/api/system-app';\nimport { showCounterWarnings, showSaveError } from '@/views/docgen/counter-errors';\nimport FormRuntime from '@/views/form-designer/modules/runtime/form-runtime.vue';\n"
  },
  {
    "file": "src/views/cube/system-manage/pages/create-only/index.vue",
    "search": "  try {\n    await createInstance({\n      submit_mode: 'submit',\n",
    "replacement": "  try {\n    const created = await createInstance({\n      submit_mode: 'submit',\n"
  },
  {
    "file": "src/views/cube/system-manage/pages/create-only/index.vue",
    "search": "    ElMessage.success('提交成功');\n    initCreateOnlyRuntimeModel();\n",
    "replacement": "    ElMessage.success('提交成功');\n    showCounterWarnings(created);\n    initCreateOnlyRuntimeModel();\n"
  },
  {
    "file": "src/views/cube/system-manage/pages/create-only/index.vue",
    "search": "    if (handleApiAuthError(error)) return;\n    ElMessage.error(extractSystemAppErrorMessage(error));\n  } finally {\n",
    "replacement": "    if (handleApiAuthError(error)) return;\n    if (showSaveError(error)) initCreateOnlyRuntimeModel();\n  } finally {\n"
  }
];

export default function counterFrontend({ vueweb, path, fs, patchReplaceAll }) {
  if (!vueweb) return;
  for (const op of OPS) {
    const file = path.join(vueweb, op.file);
    // 替换后的文字里仍可能含原片段，先看打过没有
    if (fs.existsSync(file) && fs.readFileSync(file, 'utf8').includes(op.replacement)) continue;
    patchReplaceAll({ ...op, file, marker: op.replacement, expect: 1 });
  }
}
