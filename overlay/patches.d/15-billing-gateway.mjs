/**
 * 套餐 · 钱包 · 支付 · D 包（网关）对上游网关的锚点补丁。由 patch-upstream.mjs 末尾的加载器按文件名顺序执行。
 *
 * D 包的功能全在 overlay 新文件里（BillingBridgeServiceProvider 由 AiBridgeServiceProvider 顺带注册，不加 providers.php 锚点），
 * 不改上游任何行为。这里只放两条「绊线」注释：D 包的代码依赖上游这两处的形状，上游一改，补丁在这里失败，提醒人把 D 包对一遍。
 *
 *   bootstrap/app.php                        +1 行注释：billing 转发路由用的是 users.service.token.auth 别名
 *                                            （并且故意不挂 subscription.write.guard），别名改名 / 删除时这里会断
 *   app/Domain/Menus/MenuAssemblyService.php +1 行注释：InjectBillingPlatformMenu / InjectPlanCenterMenu 按
 *                                            { routeKey, icon, children } 的菜单形状注入，形状变了这里会断
 * 幂等：marker 已在就跳过（第二次运行全部「已打过」）。
 */
export default function billingGatewayPatches({ newcube, path, patch }) {
  if (!newcube) return;
  const backend = path.join(newcube, 'backend');

  patch({
    file: path.join(backend, 'bootstrap/app.php'),
    marker: 'jdy2-billing: D alias tripwire',
    anchor: "            'users.service.token.auth' => AuthenticateWithUsersServiceToken::class,\n",
    insert:
      '            // jdy2-billing: D alias tripwire —— BillingBridgeServiceProvider 的 /api/v1/billing/* 用这个别名鉴权；改名要同步 overlay\n',
  });

  patch({
    file: path.join(backend, 'app/Domain/Menus/MenuAssemblyService.php'),
    marker: 'jdy2-billing: D menu shape tripwire',
    anchor: "                    'routeKey' => (string) $tpl->route_key,\n",
    insert:
      '                    // jdy2-billing: D menu shape tripwire —— InjectBillingPlatformMenu / InjectPlanCenterMenu 按 routeKey / children 注入\n',
  });
}
