/**
 * MG 包 · 应用市场给上游服务补的内部口（契约 15 §6.2；M3 §3.5 E4、E6）。
 * 由 overlay/patch-upstream.mjs 的分文件加载器加载（契约见 audit/00-修复计划.md 第 1 节）。
 *
 * 原则：功能全在 overlay 新文件里（Provider 自己注册路由、中间件、控制器、Support 类、迁移），这里只加「注册 Provider 的那一行」，
 * 不改上游 routes 文件、不改上游任何行为。marker 统一带 `jdy2-market: MG` 前缀；锚点是干净上游原文里的 AppServiceProvider 那一行
 * （和 20 / 30 / 40 / 50 / 55 号补丁同一个锚点：每个补丁都只在它后面插一行，锚点本身不变，所以先后顺序无关、互不影响）。
 *
 * 改动清单（「MG 包动了上游哪里」的权威答案）：
 *   —— datafactory-service ——
 *   bootstrap/providers.php      +1 行：注册 MarketDataFactoryServiceProvider
 *                                （/api/v1/internal/market/datafactory/*：数据源删除、数据流定时停用 / 还原、按应用列对象）
 *   —— forms-service ——
 *   bootstrap/providers.php      +1 行：注册 MarketFormsServiceProvider
 *                                （/api/v1/internal/market/instances/*：bulk-patch 数据迁移与回滚、demo-seed / demo-purge 示例数据）
 * 其余都是 overlay/newcube/services/{datafactory-service,forms-service} 下的新增文件（文件名都带 Market / market），不需要锚点。
 * 两个服务各有一个新迁移文件（中心库，各建一次，见文件头注释），由部署脚本按 --path 执行。
 * 幂等：marker 已在就跳过（第二次运行全部「已打过」）。
 */
export default function marketServicesPatches({ newcube, path, patch }) {
  if (!newcube) return;
  const svc = (name, p) => path.join(newcube, 'services', `${name}-service`, p);
  const PROVIDER_ANCHOR = 'App\\Providers\\AppServiceProvider::class,';

  patch({
    file: svc('datafactory', 'bootstrap/providers.php'),
    marker: 'jdy2-market: MG datafactory market provider',
    anchor: PROVIDER_ANCHOR,
    insert: '\n    App\\Providers\\MarketDataFactoryServiceProvider::class, // jdy2-market: MG datafactory market provider',
  });

  patch({
    file: svc('forms', 'bootstrap/providers.php'),
    marker: 'jdy2-market: MG forms market provider',
    anchor: PROVIDER_ANCHOR,
    insert: '\n    App\\Providers\\MarketFormsServiceProvider::class, // jdy2-market: MG forms market provider',
  });
}
