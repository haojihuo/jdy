/**
 * 分文件补丁 · AI 换角色试用（契约 product/88）：给数据流登记一个 provider。企业服务那边由 Jdy2SandboxServiceProvider 自己挂，不用补丁。
 * 配套的新增文件在 overlay/newcube/services/{company-service,datafactory-service}。跑几遍结果一样。
 */
export default function tryrunSupport({ newcube, path, patch }) {
  if (!newcube) return;
  patch({
    file: path.join(newcube, 'services/datafactory-service/bootstrap/providers.php'),
    marker: 'TryRunServiceProvider',
    anchor: '    App\\Providers\\AppServiceProvider::class,\n',
    insert: '    App\\Providers\\TryRunServiceProvider::class, // jdy2-tryrun: 拆试用间时清公共表（开关默认关）\n',
  });
}
