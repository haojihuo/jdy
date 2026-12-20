/**
 * 合作伙伴 · I 包（网关）对上游网关的锚点补丁。由 patch-upstream.mjs 末尾的加载器按文件名顺序执行。
 *
 * I 包的功能全在 overlay 新文件里（PartnerBridgeServiceProvider 由 AiBridgeServiceProvider 顺带注册，不加 providers.php 锚点；
 * 菜单注入、活跃打点都是它挂到 api 组的中间件），不改上游任何行为。这里只放「绊线」注释：I 包依赖上游这些地方的形状，
 * 上游一改，补丁在这里失败，提醒人把 I 包对一遍。
 *
 *   bootstrap/app.php   +1 行注释：/api/v1/partner/* 转发挂的是 ensure.company.active 别名（被平台暂停的企业不能对外合作）
 *   public/index.php    +1 行注释：活跃打点在 terminate 阶段发（依赖 handleRequest 先 send 响应再 terminate），入口改写了要复核
 *
 * 菜单形状（routeKey / children）与 users.service.token.auth 别名的绊线已在 15-billing-gateway.mjs 里，不重复。
 * 幂等：marker 已在就跳过（第二次运行全部「已打过」）。
 */
export default function partnerGatewayPatches({ newcube, path, patch }) {
  if (!newcube) return;
  const backend = path.join(newcube, 'backend');

  patch({
    file: path.join(backend, 'bootstrap/app.php'),
    marker: 'jdy2-partner: I alias tripwire',
    anchor: "            'ensure.company.active' => EnsureCompanyActive::class,\n",
    insert:
      '            // jdy2-partner: I alias tripwire —— PartnerBridgeServiceProvider 的 /api/v1/partner/* 挂这个别名；改名要同步 overlay\n',
  });

  patch({
    file: path.join(backend, 'public/index.php'),
    marker: 'jdy2-partner: I terminate tripwire',
    anchor: '    ->handleRequest(Request::capture());\n',
    before: true,
    insert:
      '// jdy2-partner: I terminate tripwire —— Jdy2ActivityPing 在 terminate 阶段打点，依赖 handleRequest 先 send 响应再 terminate\n',
  });
}
