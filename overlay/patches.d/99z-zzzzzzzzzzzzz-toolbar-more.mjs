/**
 * 分文件补丁 · 列表工具栏：窄屏（900 像素以下）不常用的按钮先收进「更多」（2026-12-23）
 *   src/views/cube/system-manage/pages/data-manage/table.vue
 * 排在 toolbar-narrow 后面。跑几遍结果一样。
 */
const OPS = [
  {
    "file": "src/views/cube/system-manage/pages/data-manage/table.vue",
    "search": "const draftDrawerVisible = ref(false);\nconst docgenVisible = ref(false);\n",
    "replacement": "const draftDrawerVisible = ref(false);\n/** 窄屏时不常用的按钮先收起来，点「更多」再展开 */\nconst toolbarMoreOpen = ref(false);\nconst docgenVisible = ref(false);\n"
  },
  {
    "file": "src/views/cube/system-manage/pages/data-manage/table.vue",
    "search": "\n    <div class=\"dynamic-table-toolbar\">\n      <div class=\"dynamic-table-toolbar__left\">\n",
    "replacement": "\n    <div class=\"dynamic-table-toolbar\" :class=\"{ 'is-more-open': toolbarMoreOpen }\">\n      <div class=\"dynamic-table-toolbar__left\">\n"
  },
  {
    "file": "src/views/cube/system-manage/pages/data-manage/table.vue",
    "search": "        </ElButton>\n        <ElButton\n          class=\"runtime-btn runtime-btn--ghost\"\n          :disabled=\"!selectedRowIds.length\"\n          @click=\"openBatchPrint\"\n",
    "replacement": "        </ElButton>\n        <ElButton\n          class=\"runtime-btn runtime-btn--ghost dynamic-table-toolbar__extra\"\n          :disabled=\"!selectedRowIds.length\"\n          @click=\"openBatchPrint\"\n"
  },
  {
    "file": "src/views/cube/system-manage/pages/data-manage/table.vue",
    "search": "        </ElButton>\n        <Jdy2IoToolbar />\n        <ElButton\n",
    "replacement": "        </ElButton>\n        <span class=\"dynamic-table-toolbar__extra dynamic-table-toolbar__group\"><Jdy2IoToolbar /></span>\n        <ElButton\n"
  },
  {
    "file": "src/views/cube/system-manage/pages/data-manage/table.vue",
    "search": "          v-if=\"docgenRules.length\"\n          class=\"runtime-btn runtime-btn--ghost\"\n          :disabled=\"!selectedRowIds.length\"\n",
    "replacement": "          v-if=\"docgenRules.length\"\n          class=\"runtime-btn runtime-btn--ghost dynamic-table-toolbar__extra\"\n          :disabled=\"!selectedRowIds.length\"\n"
  },
  {
    "file": "src/views/cube/system-manage/pages/data-manage/table.vue",
    "search": "      </div>\n        <ElButton\n          class=\"runtime-btn runtime-btn--ghost\"\n          :disabled=\"!selectedRowIds.length\"\n          @click=\"openAiBatch\"\n",
    "replacement": "      </div>\n        <ElButton\n          class=\"runtime-btn runtime-btn--ghost dynamic-table-toolbar__extra\"\n          :disabled=\"!selectedRowIds.length\"\n          @click=\"openAiBatch\"\n"
  },
  {
    "file": "src/views/cube/system-manage/pages/data-manage/table.vue",
    "search": "              <ElButton\n                class=\"runtime-btn runtime-btn--ghost\"\n                :icon=\"Setting\"\n",
    "replacement": "              <ElButton\n                class=\"runtime-btn runtime-btn--ghost dynamic-table-toolbar__extra\"\n                :icon=\"Setting\"\n"
  },
  {
    "file": "src/views/cube/system-manage/pages/data-manage/table.vue",
    "search": "          />\n        </div>\n",
    "replacement": "          />\n          <ElButton\n            class=\"runtime-btn runtime-btn--ghost dynamic-table-toolbar__more\"\n            :aria-expanded=\"toolbarMoreOpen\"\n            @click=\"toolbarMoreOpen = !toolbarMoreOpen\"\n          >\n            {{ toolbarMoreOpen ? '收起' : '更多' }}\n          </ElButton>\n        </div>\n"
  },
  {
    "file": "src/views/cube/system-manage/pages/data-manage/table.vue",
    "search": "\n.dynamic-table-toolbar__search {\n",
    "replacement": "\n/* 窄屏收起不常用的按钮；「自动化」那个按钮在它自己的组件里 */\n.dynamic-table-toolbar__group {\n  display: contents;\n}\n\n.dynamic-table-toolbar .dynamic-table-toolbar__more {\n  display: none;\n}\n\n@media (max-width: 900px) {\n  .dynamic-table-toolbar .dynamic-table-toolbar__more {\n    display: inline-flex;\n  }\n\n  .dynamic-table-toolbar:not(.is-more-open) :deep(.dynamic-table-toolbar__extra) {\n    display: none;\n  }\n}\n\n.dynamic-table-toolbar__search {\n"
  }
];

export default function toolbarMore({ vueweb, path, fs, patchReplaceAll }) {
  if (!vueweb) return;
  for (const op of OPS) {
    const file = path.join(vueweb, op.file);
    // 替换后的文字里仍可能含原片段，先看打过没有
    if (fs.existsSync(file) && fs.readFileSync(file, 'utf8').includes(op.replacement)) continue;
    patchReplaceAll({ ...op, file, marker: op.replacement, expect: 1 });
  }
}
