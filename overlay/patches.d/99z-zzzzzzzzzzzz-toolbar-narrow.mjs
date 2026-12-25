/**
 * 分文件补丁 · 平板宽度下「高级搜索」那组也能换行，不再被挡住；排在 toolbar-wrap 之后（2026-12-23）
 *   src/views/cube/system-manage/pages/data-manage/table.vue
 * 跑几遍结果一样。
 */
const OPS = [
  {
    "file": "src/views/cube/system-manage/pages/data-manage/table.vue",
    "search": ".dynamic-table-toolbar__actions {\n  display: flex;\n  flex-shrink: 0;\n  flex-wrap: nowrap;\n  align-items: center;\n",
    "replacement": ".dynamic-table-toolbar__actions {\n  display: flex;\n  flex-shrink: 1;\n  flex-wrap: wrap;\n  align-items: center;\n  justify-content: flex-end;\n  min-width: 0;\n"
  }
];

export default function toolbarNarrow({ vueweb, path, fs, patchReplaceAll }) {
  if (!vueweb) return;
  for (const op of OPS) {
    const file = path.join(vueweb, op.file);
    // 替换后的文字里仍可能含原片段，先看打过没有
    if (fs.existsSync(file) && fs.readFileSync(file, 'utf8').includes(op.replacement)) continue;
    patchReplaceAll({ ...op, file, marker: op.replacement, expect: 1 });
  }
}
