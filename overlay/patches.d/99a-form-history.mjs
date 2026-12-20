/**
 * 分文件补丁 · 第四波 Z3：数据修改留痕（契约 product/26-低代码能力补强第四波研发契约.md §1 Z3）。
 * 由 overlay/patch-upstream.mjs 末尾的加载器按文件名顺序执行（98 → 99 → 99a；加载器的文件名规则已放宽为 NN[a-z]?-）。
 *
 * 动了上游哪里（其余都是 overlay 新增文件，由 apply-overlay.sh 的 rsync 叠进去）：
 *
 *   newcube/services/forms-service/bootstrap/providers.php   +1 行：注册 Jdy2FormHistoryServiceProvider
 *       （留痕中间件按路径挂到 forms/instances、forms/instances/subform-lines、internal/docgen/instances* 的写路由上；
 *         历史查询路由 GET forms/instances/history[/recent]。不改 routes/api.php，也不改 DocgenRecordWriter）
 *   newcube/backend/bootstrap/providers.php                  +1 行：注册 Jdy2FormHistoryServiceProvider（网关历史查询路由）
 *   vueweb/src/views/cube/system-manage/pages/data-manage/dialog.vue
 *       +1 行 import（锚点：systemManagePageKey 的 import 行之后）
 *       +1 行组件 <Jdy2HistoryEntry />（锚点：表单上方提示段落 <p class="cube-form-preview-notice"> 之前）
 *       两个锚点都和主脚本 docgen 的锚点（StandardDialog import、form-shell div）不同。
 *
 * marker 统一带 jdy2-z3: 前缀（插入文本里独有）；锚点全部取自干净上游原文。
 */
export default function form_history(ctx) {
  const { newcube, vueweb, path, patch } = ctx;
  const providerAnchor = 'App\\Providers\\AppServiceProvider::class,';

  if (newcube) {
    patch({
      file: path.join(newcube, 'services/forms-service/bootstrap/providers.php'),
      marker: 'jdy2-z3: form history (forms)',
      anchor: providerAnchor,
      insert: '\n    App\\Providers\\Jdy2FormHistoryServiceProvider::class, // jdy2-z3: form history (forms)',
    });
    patch({
      file: path.join(newcube, 'backend/bootstrap/providers.php'),
      marker: 'jdy2-z3: form history (gateway)',
      anchor: providerAnchor,
      insert: '\n    App\\Providers\\Jdy2FormHistoryServiceProvider::class, // jdy2-z3: form history (gateway)',
    });
  }

  if (vueweb) {
    const dialog = path.join(vueweb, 'src/views/cube/system-manage/pages/data-manage/dialog.vue');
    patch({
      file: dialog,
      marker: "from './jdy2-history/history-entry.vue'; // jdy2-z3",
      anchor: "import { systemManagePageKey } from '../../service/system-manage-page-key';",
      insert: "\nimport Jdy2HistoryEntry from './jdy2-history/history-entry.vue'; // jdy2-z3",
    });
    patch({
      file: dialog,
      marker: '<Jdy2HistoryEntry />',
      anchor: '        <p class="cube-form-preview-notice">\n',
      insert: '        <Jdy2HistoryEntry />\n',
      before: true,
    });
  }
}
