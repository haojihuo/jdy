/**
 * W1 · 日志中心（product/22 §1 W1、admin-plan/A3 LG2 / LG3）的锚点补丁。
 * 由 overlay/patch-upstream.mjs 的分文件加载器加载。
 *
 * 改动清单（「W1 动了上游哪里」的权威答案）：
 *   newcube/backend/bootstrap/providers.php                   +1 行：Jdy2AuditTapServiceProvider（网关审计采集、X-Request-Id、jdy2:log-flush）
 * 其余全是 overlay 新增 / 整文件覆盖（users-service app/Domain/Auth/LogSmsSender.php：日志不再写验证码和完整手机号）。
 * users-service 的「Route [login] not defined」500 已由审计修复 B 包 Jdy2IdentityGuard（Z-128）解决，本包只加回归测试，不再改。
 */
export default function ({ newcube, path, patch }) {
  if (!newcube) return;
  const PROVIDER_ANCHOR = 'App\\Providers\\AppServiceProvider::class,';

  patch({
    file: path.join(newcube, 'backend', 'bootstrap/providers.php'),
    marker: 'jdy2-admin: W1 audit tap',
    anchor: PROVIDER_ANCHOR,
    insert: '\n    App\\Providers\\Jdy2AuditTapServiceProvider::class, // jdy2-admin: W1 audit tap',
  });
}
