/**
 * 分文件补丁 · 数据列表工具栏放不下就换行，按钮不再被搜索框盖住（2026-12-23）
 *   system-manage/pages/data-manage/table.vue     只改工具栏样式
 * 排在 auto-ui2 之后（要先有「自动化」入口）；跑几遍结果一样。
 */
const OPS = [
  {
    "file": "src/views/cube/system-manage/pages/data-manage/table.vue",
    "search": ".dynamic-table-toolbar {\n  display: flex;\n  flex-shrink: 0;\n  flex-wrap: nowrap;\n  align-items: center;\n  justify-content: space-between;\n  gap: 12px;\n  padding: 12px 0;\n  border-top: 0;\n  background: transparent;\n  min-width: 0;\n  overflow-x: auto;\n  overflow-y: hidden;\n}\n\n.dynamic-table-toolbar__left {\n  display: flex;\n  flex: 0 0 auto;\n  flex-wrap: nowrap;\n  align-items: center;\n  gap: 10px;\n  min-width: 0;\n}\n\n.dynamic-table-toolbar__right {\n  display: flex;\n  flex: 1 1 auto;\n  flex-wrap: nowrap;\n  align-items: center;\n  gap: 8px;\n  min-width: 0;\n  justify-content: flex-end;\n}\n",
    "replacement": "/* 一行放不下就换行，不能互相盖住：左边的按钮和「批量 AI」逐个往下排，搜索那组整组跟在后面、靠右 */\n.dynamic-table-toolbar {\n  display: flex;\n  flex-shrink: 0;\n  flex-wrap: wrap;\n  align-items: center;\n  gap: 8px 10px;\n  padding: 12px 0;\n  border-top: 0;\n  background: transparent;\n  min-width: 0;\n}\n\n.dynamic-table-toolbar__left {\n  display: contents;\n\n  :deep(.el-button + .el-button) {\n    margin-left: 0;\n  }\n}\n\n.dynamic-table-toolbar__right {\n  display: flex;\n  flex: 0 1 auto;\n  flex-wrap: wrap;\n  align-items: center;\n  gap: 8px;\n  min-width: 0;\n  margin-left: auto;\n  justify-content: flex-end;\n}\n"
  }
];

export default function toolbarWrap({ vueweb, path, fs, patchReplaceAll }) {
  if (!vueweb) return;
  for (const op of OPS) {
    const file = path.join(vueweb, op.file);
    // 替换后的文字里仍可能含原片段，先看打过没有
    if (fs.existsSync(file) && fs.readFileSync(file, 'utf8').includes(op.replacement)) continue;
    patchReplaceAll({ ...op, file, marker: op.replacement, expect: 1 });
  }
}
