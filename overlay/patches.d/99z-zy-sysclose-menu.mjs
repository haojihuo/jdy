/** 系统关闭与删除（契约 product/60）· 平台后台菜单「已删除系统留底」。页面上线时才带这个文件，免得菜单点开是空的。 */
export default function sysCloseMenu({ newcube, path, fs, patch, patchReplaceAll }) {
  if (!newcube) return;
  const b = (...p) => path.join(newcube, 'backend', ...p);
  patch({
    file: b('app/Http/Middleware/InjectCustomerCenterMenu.php'),
    marker: 'platform-manage_system-trash',
    anchor: "        ['routeKey' => 'platform-manage_customer-center', 'title' => '客户中心', 'localIcon' => 'menu-customer-manage'],\n",
    insert: "        ['routeKey' => 'platform-manage_system-trash', 'title' => '已删除系统留底', 'localIcon' => 'menu-cube-system'],\n",
  });
  patch({
    file: b('config/jdy2_platform_menu.php'),
    marker: 'platform-manage_system-trash',
    anchor: "                'platform-manage_customer-manage',\n",
    insert: "                'platform-manage_system-trash',\n",
  });

  // 原有测试里写死了菜单清单
  const test = b('tests/Feature/Jdy2CustopsGatewayTest.php');
  if (!fs.existsSync(test)) return;
  const swap = (marker, search, replacement) => patchReplaceAll({ file: test, marker, search, replacement, expect: 1 });
  swap("'platform-manage_customer-center', 'platform-manage_system-trash'], array_column($out", "$this->assertSame(['platform-manage_customer-manage', 'platform-manage_customer-center'], array_column($out[1]", "$this->assertSame(['platform-manage_customer-manage', 'platform-manage_customer-center', 'platform-manage_system-trash'], array_column($out[1]");
  swap('assertCount(3, $again', '$this->assertCount(2, $again[1]', '$this->assertCount(3, $again[1]');
  swap("'platform-manage_system-trash', 'platform-manage_contract-list'", "'platform-manage_customer-manage', 'platform-manage_contract-list'], array_column($g", "'platform-manage_customer-manage', 'platform-manage_system-trash', 'platform-manage_contract-list'], array_column($g");
}
