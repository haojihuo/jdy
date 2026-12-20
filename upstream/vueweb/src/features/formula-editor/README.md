# formula-editor（公式设置弹框）

公共的「公式设置」弹框与编辑逻辑，**不依赖** `form-designer`、不依赖 `FieldSchema` / `property-registry`。业务侧自行适配数据源与写回。

## 目录

- `components/formula-settings-dialog.vue` — UI（Element Plus `ElDialog`）
- `composables/use-formula-editor.ts` — 状态、插入 token、高亮、打开/确定/取消
- `utils/formula-utils.ts` — 高亮与光标辅助
- `types.ts` — 打开入参、确定出参类型
- `runtime/` — 公式依赖解析、白名单求值、`isFormulaField`、`computeFormulaUpdatesForFlatModel`（不含业务 UI）

## 运行时（MVP）

- `isFormulaField(specialSettings)`：`formulaText` 非空即公式字段。
- `parseFormulaDependencyLabels(text)`：解析 `{字段名}` 依赖。
- `evaluateFormula(formulaText, model, labelToModelKey)`：占位符替换为数字后白名单校验 + `Function` 求值（不对原始含 `{` 的串直接 `eval`）。
- `computeFormulaUpdatesForFlatModel(model, fields, options?)`：对平面字段列表多轮合并补丁；`numberEmptyValue` 常用 `''`（Cube 数字框）或 `undefined`（预览 `ElInputNumber`）。

业务侧保证公式里的 `{label}` 与 `fields[].label`、model 的 `fields[].key` 对齐即可；本包不写业务页面 UI。

## 如何打开

在页面中 `useFormulaEditor({ supportsFormula?, onApply })`，解构出 `open`（以及绑定弹框所需的 ref / 方法），调用：

```ts
open({
  target: { id: string; label: string; type?: string },
  initialFormulaText?: string,
  initialFormulaMode?: string,
  getColumnSources: () => [{ id: 'x', name: '栏目名' }],
  getFieldsForSource: (sourceId, targetId) => [
    { id: 'f1', label: '字段A', type?: 'input_text' },
  ],
});
```

- `getColumnSources`：左侧「切换栏目」列表。
- `getFieldsForSource`：当前栏目下可插入 `{字段名}` 的候选；`targetId` 为当前编辑目标字段 id，可自行过滤。

可选：`supportsFormula(type)` — 返回 `false` 时 `open` 会直接 return（不打开）。

## 确定后得到什么

用户点击「确定」后，`onApply` 会收到：

```ts
{
  targetFieldId: string;
  formulaText: string; // 已 trim
  formulaMode: string; // 默认来自 initialFormulaMode 或 'auto'
}
```

由调用方写回自己的 model（例如设计器里写 `specialSettings.formulaText`）。

## 与弹框的绑定

`FormulaSettingsDialog` 仍通过大量 props / emit 与 `useFormulaEditor` 配合，与原先 `form-designer/index.vue` 用法一致。可参考：

- `src/views/form-designer/index.vue`
- `src/views/basic-settings/approval-flow/index.vue`（最小 mock 复用示例）

## 未来可演进方向（本包不负责）

- 公式计算引擎 / AST
- Monaco 等重型编辑器
- 与后端保存协议绑定
