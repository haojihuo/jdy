/**
 * 分文件补丁 · P4 系统搭建权限（product/fix-handoff/P4-系统搭建权限.md）。幂等。
 *
 *   newcube/backend/bootstrap/providers.php                   +1 行：注册 Jdy2DesignScopeServiceProvider
 *   newcube/services/company-service/bootstrap/providers.php  +1 行：注册 Jdy2ColumnOwnerServiceProvider
 *   newcube/backend/tests/Feature 下 3 个上游测试：假的 company-service 补上「可搭建列表」「是不是超管」两个回答
 *     （守卫会问，原来的假服务对没写到的地址一律回 500）。只补回答，不改任何断言。
 */
export default function designScope({ newcube, path, patchReplaceAll, patch }) {
  if (!newcube) return;
  const register = (dir, cls) =>
    patch({
      file: path.join(newcube, dir, 'bootstrap/providers.php'),
      marker: `${cls}::class`,
      anchor: 'App\\Providers\\AppServiceProvider::class,',
      insert: `\n    App\\Providers\\${cls}::class, // jdy2-p4: design scope`,
    });
  register('backend', 'Jdy2DesignScopeServiceProvider');
  register('services/company-service', 'Jdy2ColumnOwnerServiceProvider');

  const answers = (tag, ids) =>
    `            // jdy2-p4: ${tag}\n` +
    "            if (str_contains($request->url(), '/system-apps/designable')) {\n" +
    `                return Http::response([${ids.map((id) => `['id' => ${id}]`).join(', ')}], 200);\n` +
    '            }\n' +
    "            if (str_contains($request->url(), '/admin-perm/effective')) {\n" +
    "                return Http::response(['permission_level' => 'super_admin', 'perm_keys' => []], 200);\n" +
    '            }\n' +
    "            if (str_contains($request->url(), '/form-designer/maintain-access')) {\n" +
    "                return Http::response(['access' => 'edit'], 200);\n" +
    '            }\n';
  // 接在已有的假回答后面；结尾的 "}" 加了注释，打过以后 search 不再匹配，所以可以重复跑
  const extend = (name, tag, head, ids, expect) =>
    patchReplaceAll({
      file: path.join(newcube, 'backend/tests/Feature', name),
      marker: `jdy2-p4: ${tag}`,
      search: `${head}            }\n`,
      replacement: `${head}            } // jdy2-p4\n${answers(tag, ids)}`,
      expect,
    });
  const me5 = "                return Http::response(['user_id' => 5, 'company_id' => 1, 'username' => 't'], 200);\n";
  extend('SystemColumnsGatewayTest.php', 'columns scope', me5, [1, 2, 3], 7);
  extend('SystemColumnsGatewayTest.php', 'columns auth', "                    'username' => 'tester',\n                ], 200);\n", [3], 1);
  extend('FormDesignerMaintainGatewayTest.php', 'maintain scope', "                return Http::response(['access' => $maintainAccess], 200);\n", [9], 1);
  extend(
    'SystemAppsGatewayTest.php',
    'apps delete scope',
    "                return Http::response(['user_id' => 5, 'company_id' => 1, 'username' => 'testuser']);\n",
    [3],
    1,
  );
  patchReplaceAll({
    file: path.join(newcube, 'backend/tests/Feature/SystemAppsGatewayTest.php'),
    marker: 'jdy2-p4: apps update scope',
    search:
      "            if (str_contains($url, 'company.stub')\n                && $request->method() === 'PUT'\n                && preg_match('#^/api/v1/system-apps/7$#', $path)) {\n",
    replacement:
      answers('apps update scope', [7]) +
      "            if (str_contains($url, 'company.stub') && $request->method() === 'PUT'\n                && preg_match('#^/api/v1/system-apps/7$#', $path)) {\n",
    expect: 1,
  });
  patchReplaceAll({
    file: path.join(newcube, 'backend/tests/Feature/SystemAppsGatewayTest.php'),
    marker: 'jdy2-p4: apps create',
    search:
      "            if (str_contains($url, 'company.stub')\n                && $request->method() === 'POST'\n                && preg_match('#^/api/v1/system-apps$#', $path)) {\n",
    replacement:
      answers('apps create', []) +
      "            if (str_contains($url, 'company.stub') && $request->method() === 'POST'\n                && preg_match('#^/api/v1/system-apps$#', $path)) {\n",
    expect: 1,
  });
  patchReplaceAll({
    file: path.join(newcube, 'backend/tests/Feature/SystemAppsGatewayTest.php'),
    marker: 'jdy2-p4: apps code field',
    search: "            return Http::response(['message' => 'company-service should not be called when validation fails'], 500);\n",
    replacement: `${answers('apps code field', [])}\n            return Http::response(['message' => 'company-service must not be called when validation fails'], 500);\n`,
    expect: 1,
  });
}
