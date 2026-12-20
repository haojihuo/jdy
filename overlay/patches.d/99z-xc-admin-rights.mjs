/**
 * 分文件补丁 · XC 管理员权限（product/fix-handoff/XC-管理员权限.md）。可重复执行。
 *
 *   newcube/backend/bootstrap/providers.php                                  +1 行：注册 Jdy2AdminRightsServiceProvider
 *   newcube/services/users-service/app/Domain/Auth/WechatMemberBindService.php  2 处：发票据、确认绑定前核对级别
 * 只影响测试，不上线：
 *   users-service、company-service 的 phpunit.xml   上游测试直接调内部接口和老短信入口，关掉对应校验；XC 自己的测试里再打开
 *   backend/tests/Feature/SystemAppsGatewayTest.php 列表 2 条、详情 1 条的假 company-service 补上「能进入的系统」两个回答
 */
export default function adminRights({ newcube, path, patch, patchReplaceAll }) {
  if (!newcube) return;
  patch({
    file: path.join(newcube, 'backend/bootstrap/providers.php'),
    marker: 'Jdy2AdminRightsServiceProvider::class',
    anchor: 'App\\Providers\\AppServiceProvider::class,',
    insert: '\n    App\\Providers\\Jdy2AdminRightsServiceProvider::class, // jdy2-xc: admin rights',
  });
  patchReplaceAll({
    file: path.join(newcube, 'services/users-service/app/Domain/Auth/WechatMemberBindService.php'),
    marker: 'jdy2-xc: bind rank',
    search: '        $this->assertTargetBindable($targetUser, $companyId);\n\n',
    replacement:
      '        $this->assertTargetBindable($targetUser, $companyId);\n' +
      '        \\App\\Support\\Jdy2\\DelegateBindGuard::assertOutranks($this->companyService, $companyId, (int) $operator->id, $targetUserId, $targetProfile); // jdy2-xc: bind rank\n\n',
    expect: 2,
  });
  for (const [svc, extra] of [['company', ''], ['users', '\n        <env name="LEGACY_SMS_FLOWS" value="true"/>']]) {
    patch({
      file: path.join(newcube, `services/${svc}-service/phpunit.xml`),
      marker: 'INTERNAL_WRITE_GUARD',
      anchor: '<env name="APP_ENV" value="testing"/>',
      insert: `\n        <env name="INTERNAL_WRITE_GUARD" value="off"/>${extra}`,
    });
  }
  const file = path.join(newcube, 'backend/tests/Feature/SystemAppsGatewayTest.php');
  // 列表 2 条、详情 1 条：登录人没有管理员身份，会先问「能进入哪些系统」
  const head = "            if (str_contains($url, 'company.stub')\n                && $request->method() === 'GET'\n                && preg_match('#^/api/v1/system-apps";
  const answer =
    "            if (preg_match('#/system-apps/(accessible|designable)$#', $path)) { // jdy2-xc: enterable\n" +
    "                return Http::response([['id' => 1], ['id' => 3]], 200);\n            }\n" +
    "            if (str_contains($url, 'company.stub') && $request->method() === 'GET'\n                && preg_match('#^/api/v1/system-apps";
  for (const [tail, tag, expect] of [["$#', $path)) {\n", 'list', 2], ["/3$#', $path)) {\n", 'show', 1]]) {
    patchReplaceAll({ file, marker: `jdy2-xc: enterable ${tag}`, search: head + tail, replacement: answer.replace('enterable', `enterable ${tag}`) + tail, expect });
  }
}
