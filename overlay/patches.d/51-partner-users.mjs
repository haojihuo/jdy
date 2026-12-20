/**
 * 合作伙伴 · I 包：users-service 的内部通知短信接口（契约 product/13 §6.5、Z16）。由 patch-upstream.mjs 末尾的加载器按文件名顺序执行。
 *
 * 逻辑全在 overlay 新文件里（app/Jdy2Notify/NotifySmsService.php、Http/Controllers/Jdy2NotifySmsController.php、
 * Providers/Jdy2NotifySmsServiceProvider.php、config/jdy2_notify_sms.php），上游只插注册 Provider 的一行：
 *
 *   users-service/bootstrap/providers.php   +1 行：注册 Jdy2NotifySmsServiceProvider
 *
 * 锚点和审计 / 计费的 Provider 注册同一行（它们都是「插在锚点后面」，锚点本身始终只出现一次），marker 带 jdy2-partner: 前缀。
 * 幂等：marker 已在就跳过。
 */
export default function partnerUsersPatches({ newcube, path, patch }) {
  if (!newcube) return;
  patch({
    file: path.join(newcube, 'services', 'users-service', 'bootstrap/providers.php'),
    marker: 'jdy2-partner: I notify-sms provider',
    anchor: 'App\\Providers\\AppServiceProvider::class,',
    insert: '\n    App\\Providers\\Jdy2NotifySmsServiceProvider::class, // jdy2-partner: I notify-sms provider',
  });
}
