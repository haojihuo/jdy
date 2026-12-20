/**
 * 94-customer-ops.mjs —— 平台后台第三波 Y2（客户运维动作，product/24 Y2；交接单 product/admin-handoff/Y2.md）的锚点补丁。
 * 由 overlay/patch-upstream.mjs 的分文件加载器加载。
 *
 * 只做一件事：在 company-service 的 bootstrap/providers.php 加 1 行，注册 overlay 新增的
 * App\Providers\Jdy2CustomerOpsServiceProvider（路由、中间件、控制器全是 overlay 新增文件，不改上游任何类）：
 *   POST api/v1/internal/customer-ops/companies/{cid}/suspend|restore（口令 X-Custops-Ops-Token，只有 custops-service 调）。
 *
 * 改动清单：
 *   newcube/services/company-service/bootstrap/providers.php   +1 行
 * 前端不需要补丁：客户中心「运维」页签是 views/platform-manage/customer-center/** 内的新文件 + 详情页的页签行（overlay 直接复制）。
 */
export default function ({ newcube, path, patch }) {
  if (!newcube) return;

  patch({
    file: path.join(newcube, 'services', 'company-service', 'bootstrap/providers.php'),
    marker: 'jdy2-admin: Y2 customer ops',
    anchor: 'App\\Providers\\AppServiceProvider::class,',
    insert: '\n    App\\Providers\\Jdy2CustomerOpsServiceProvider::class, // jdy2-admin: Y2 customer ops',
  });
}
