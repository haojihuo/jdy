/**
 * 98-forms-import-export.mjs —— 低代码第四波 Z1（Excel 导入导出，契约 product/26 §1 Z1；交接单 product/lowcode-handoff/Z1.md）。
 * 由 overlay/patch-upstream.mjs 的分文件加载器加载。marker 一律带 `jdy2-z1:`；只加行，第二遍全部「已打过」（幂等）。
 *
 * 动了上游哪里：
 *   newcube/backend/bootstrap/providers.php                    +1 行：注册网关 App\Providers\Jdy2FormsIoServiceProvider
 *   newcube/services/forms-service/bootstrap/providers.php     +1 行：注册 forms-service App\Providers\Jdy2FormsIoServiceProvider
 *   vueweb/src/views/cube/system-manage/pages/data-manage/table.vue
 *                                                              +1 行 import、+1 行：工具栏左侧「批量打印」按钮后放 <Jdy2IoToolbar />（导入 / 导出 / 记录）
 *   vueweb/src/views/cube/system-manage/service/use-system-manage-page.ts
 *                                                              +1 行：返回值里多导出 instanceQuerySignature（列表当前的筛选 / 排序 / 关键词，导出复用）
 * 其余全是新文件（overlay 直接复制）：forms-service app/Jdy2Io/**、config/jdy2_forms_io.php；网关 Jdy2FormsIoController；
 *   前端 views/cube/system-manage/pages/data-manage/jdy2-io/**、service/api/jdy2-forms-io.ts。
 * 锚点：providers.php 用和其它包同一行（插在后面）；table.vue 用「批量打印」按钮的收尾（插在后面，
 *   左侧工具栏 div 之内；不用 div 收尾做锚点，因为别的补丁会在那里插东西），不依赖别的补丁插进来的文本；use-system-manage-page.ts 用返回对象末尾（插在前面，和 docgen / AI 批量同锚点、不同 marker）。
 */
export default function formsImportExportPatches({ newcube, vueweb, path, patch }) {
  const providerAnchor = 'App\\Providers\\AppServiceProvider::class,';
  if (newcube) {
    patch({
      file: path.join(newcube, 'backend', 'bootstrap/providers.php'),
      marker: 'jdy2-z1: forms import export (gateway)',
      anchor: providerAnchor,
      insert: '\n    App\\Providers\\Jdy2FormsIoServiceProvider::class, // jdy2-z1: forms import export (gateway)',
    });
    patch({
      file: path.join(newcube, 'services', 'forms-service', 'bootstrap/providers.php'),
      marker: 'jdy2-z1: forms import export (forms)',
      anchor: providerAnchor,
      insert: '\n    App\\Providers\\Jdy2FormsIoServiceProvider::class, // jdy2-z1: forms import export (forms)',
    });
  }

  if (vueweb) {
    const base = path.join(vueweb, 'src', 'views', 'cube', 'system-manage');
    const table = path.join(base, 'pages', 'data-manage', 'table.vue');
    patch({
      file: table,
      marker: "from './jdy2-io/io-toolbar.vue'; // jdy2-z1",
      anchor: "import SystemManageAdvancedSearch from './components/advanced-search.vue';",
      insert: "\nimport Jdy2IoToolbar from './jdy2-io/io-toolbar.vue'; // jdy2-z1",
    });
    patch({
      file: table,
      marker: '<Jdy2IoToolbar />',
      anchor: '          批量打印\n        </ElButton>\n',
      insert: '        <Jdy2IoToolbar />\n',
    });
    patch({
      file: path.join(base, 'service', 'use-system-manage-page.ts'),
      marker: 'jdy2-z1: export query signature',
      anchor: '    createInstance,\n  };\n',
      before: true,
      insert: '    instanceQuerySignature, // jdy2-z1: export query signature\n',
    });
  }
}
