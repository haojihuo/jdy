/** 系统关闭与删除（契约 product/60）· company-service：注册 Provider，三个系统列表去掉已关闭的。新类都在 overlay。 */
export default function sysCloseCompany({ newcube, path, patch, patchReplaceAll }) {
  if (!newcube) return;
  const s = path.join(newcube, 'services/company-service');
  patch({
    file: path.join(s, 'bootstrap/providers.php'),
    marker: 'jdy2-close: provider',
    anchor: 'App\\Providers\\AppServiceProvider::class,',
    insert: '\n    App\\Providers\\Jdy2SystemCloseServiceProvider::class, // jdy2-close: provider',
  });
  patch({
    file: path.join(s, 'app/Http/Controllers/SystemAppsController.php'),
    marker: 'jdy2-close: state filter',
    anchor: "        $items = $this->systemApps->list(is_string($keyword) ? $keyword : null);\n",
    insert: "        $items = collect(\\App\\Domain\\SystemApps\\Jdy2Close\\SystemLifecycle::pick($items, $request->query('state'))); // jdy2-close: state filter\n",
  });
  // 新开的企业、发布时漏掉的，在这里顺带补上本功能的列和表；补不上只记日志，不影响原有功能
  patch({
    file: path.join(s, 'app/Services/Tenant/TenantMysqlMigrationService.php'),
    marker: 'jdy2-close: schema',
    anchor: "            '--force' => true,\n        ]);\n",
    insert: '        \\App\\Domain\\SystemApps\\Jdy2Close\\CloseSchema::tryEnsure(TenantConnectionManager::MYSQL_CONNECTION); // jdy2-close: schema\n',
  });
  const access = path.join(s, 'app/Domain/SystemApps/SysAppAccessService.php');
  patchReplaceAll({
    file: access,
    marker: 'jdy2-close: hide closed',
    search: '            return $this->systemApps->list(null)->values()->all();\n',
    replacement: "            return \\App\\Domain\\SystemApps\\Jdy2Close\\SystemLifecycle::pick($this->systemApps->list(null), \\App\\Domain\\SystemApps\\Jdy2Close\\SystemLifecycle::designableState()); // jdy2-close: hide closed\n",
    expect: 2,
  });
  patchReplaceAll({
    file: access,
    marker: 'jdy2-close: hide closed ids',
    search: "            ->orderBy('id')\n            ->get()\n            ->values()\n            ->all();\n",
    replacement: "            ->orderBy('id')\n            ->get()\n            ->pipe(static fn ($apps) => \\App\\Domain\\SystemApps\\Jdy2Close\\SystemLifecycle::pick($apps, \\App\\Domain\\SystemApps\\Jdy2Close\\SystemLifecycle::designableState())); // jdy2-close: hide closed ids\n",
    expect: 2,
  });
}
