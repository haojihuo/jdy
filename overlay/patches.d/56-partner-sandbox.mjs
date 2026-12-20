/**
 * 56-partner-sandbox.mjs —— 合作伙伴 G 包（安装器与沙箱）对上游的锚点补丁。
 * 由 patch-upstream.mjs 末尾的加载器按文件名顺序执行（在 20-identity 之后，锚在它插入的那一行上）。
 *
 * 只有一处：company-service/bootstrap/providers.php +1 行注册 Jdy2SandboxServiceProvider
 *   （沙箱企业建 / 销毁内部口、沙箱企业组织写接口关闭、平台客户列表排除沙箱）。
 * 其余全部是 overlay 新文件（迁移 jdy2_sandbox_companies、控制器、中间件、判定类）。marker 带 `jdy2-partner-G:` 前缀，幂等。
 */
export default function partnerSandboxPatches(ctx) {
  const { newcube, path, patch } = ctx;
  if (!newcube) return;
  const svc = (name, rel) => path.join(newcube, 'services', `${name}-service`, rel);

  patch({
    file: svc('company', 'bootstrap/providers.php'),
    marker: 'jdy2-partner-G: company sandbox provider',
    anchor: 'App\\Providers\\Jdy2IdentityServiceProvider::class, // jdy2-audit: identity provider',
    insert: '\n    App\\Providers\\Jdy2SandboxServiceProvider::class, // jdy2-partner-G: company sandbox provider',
  });
}
