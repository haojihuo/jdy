/**
 * 55-partner-delegation.mjs —— 合作伙伴 F 包（委托身份与委托单）对上游的锚点补丁。
 * 由 patch-upstream.mjs 末尾的加载器按文件名顺序执行（在 10 / 20 / 30 之后，所以可以锚在它们插入的行上）。
 *
 * 原则同 20-identity.mjs：能用 overlay 新文件（Provider、全局中间件、Sanctum 回调、响应中间件）做到的都不放这里；
 * 这里只有「注册 Provider」这类必须落在上游文件里的一行。每处 marker 带 `jdy2-partner-F:` 前缀，幂等。
 *
 * 清单见各段落开头。
 */
export default function partnerDelegationPatches(ctx) {
  const { newcube, path, patch } = ctx;
  if (!newcube) return;
  const svc = (name, rel) => path.join(newcube, 'services', `${name}-service`, rel);
  const backend = path.join(newcube, 'backend');

  // ==== F-SVC ====
  // users-service/bootstrap/providers.php   +1 行：Jdy2DelegationServiceProvider（委托授权表、DelegateTokenPolicy、exchange/exit、/auth/me 的 delegate 块）
  //   必须排在 Jdy2IdentityServiceProvider「之后」boot（要覆盖它设的 Sanctum 复查回调），所以锚在 20-identity 插入的那一行上。
  // company-service/bootstrap/providers.php +1 行：Jdy2DelegationCompanyServiceProvider（影子成员、委托范围裁剪、内部口）
  // forms-service/bootstrap/providers.php   +1 行：Jdy2DelegationFormsServiceProvider（回滚内部口：restore / revert / soft-delete）
  patch({
    file: svc('users', 'bootstrap/providers.php'),
    marker: 'jdy2-partner-F: users delegation provider',
    anchor: 'App\\Providers\\Jdy2IdentityServiceProvider::class, // jdy2-audit: identity provider',
    insert: '\n    App\\Providers\\Jdy2DelegationServiceProvider::class, // jdy2-partner-F: users delegation provider',
  });
  patch({
    file: svc('company', 'bootstrap/providers.php'),
    marker: 'jdy2-partner-F: company delegation provider',
    anchor: 'App\\Providers\\Jdy2IdentityServiceProvider::class, // jdy2-audit: identity provider',
    insert: '\n    App\\Providers\\Jdy2DelegationCompanyServiceProvider::class, // jdy2-partner-F: company delegation provider',
  });
  patch({
    file: svc('forms', 'bootstrap/providers.php'),
    marker: 'jdy2-partner-F: forms delegation provider',
    anchor: 'App\\Providers\\AppServiceProvider::class,',
    insert: '\n    App\\Providers\\Jdy2DelegationFormsServiceProvider::class, // jdy2-partner-F: forms delegation provider',
  });
  // ==== /F-SVC ====

  // ==== F-GW ====
  // 网关 bootstrap/providers.php +1 行：注册 Jdy2DelegationServiceProvider（委托闸门、设计锁、exchange/exit 转发、出站委托头）。
  // 锚在 10-gateway.mjs 插入的 A 包守卫 Provider 那一行「之后」：本 Provider 要在它之后 boot，
  // 才能把自己的守卫排进它已经写好的 middlewarePriority（鉴权子类 → A 包守卫 → 委托守卫）。
  patch({
    file: path.join(backend, 'bootstrap/providers.php'),
    marker: 'jdy2-partner-F: delegation gateway provider',
    anchor: 'App\\Providers\\Jdy2GatewayGuardServiceProvider::class, // jdy2-audit: A gateway guard',
    insert: '\n    App\\Providers\\Jdy2DelegationServiceProvider::class, // jdy2-partner-F: delegation gateway provider',
  });
  // ==== /F-GW ====

  void svc;
  void backend;
  void patch;
}
