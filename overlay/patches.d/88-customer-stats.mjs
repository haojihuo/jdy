/**
 * W3 · 客户中心「各服务客户统计接口」（product/22 §1 W3、admin-plan/A2 §3.5 C2）的锚点补丁。
 * 由 overlay/patch-upstream.mjs 的分文件加载器加载。
 *
 * 只做一件事：在 7 个上游服务的 bootstrap/providers.php 里各加 1 行，注册 overlay 新增的
 * App\Providers\Jdy2CustomerStatsServiceProvider（路由、控制器、统计类全是 overlay 新增文件，不改上游任何类）。
 * 接口：GET api/v1/internal/customer-stats?company_ids=…、/{cid}/inventory、只读定义（各服务 Provider 头注释列全）。
 *
 * 改动清单（「W3 动了上游哪里」的权威答案）：
 *   newcube/services/company-service/bootstrap/providers.php       +1 行
 *   newcube/services/forms-service/bootstrap/providers.php         +1 行
 *   newcube/services/workflow-service/bootstrap/providers.php      +1 行
 *   newcube/services/print-service/bootstrap/providers.php         +1 行
 *   newcube/services/datafactory-service/bootstrap/providers.php   +1 行
 *   newcube/services/oss-service/bootstrap/providers.php           +1 行
 *   newcube/services/users-service/bootstrap/providers.php         +1 行
 */
export default function ({ newcube, path, patch }) {
  if (!newcube) return;

  const PROVIDER_ANCHOR = 'App\\Providers\\AppServiceProvider::class,';
  const services = [
    'company-service',
    'forms-service',
    'workflow-service',
    'print-service',
    'datafactory-service',
    'oss-service',
    'users-service',
  ];

  for (const svc of services) {
    patch({
      file: path.join(newcube, 'services', svc, 'bootstrap/providers.php'),
      marker: 'jdy2-admin: W3 customer stats',
      anchor: PROVIDER_ANCHOR,
      insert: '\n    App\\Providers\\Jdy2CustomerStatsServiceProvider::class, // jdy2-admin: W3 customer stats',
    });
  }
}
