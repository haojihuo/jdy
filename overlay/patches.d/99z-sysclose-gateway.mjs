/** 系统关闭与删除（契约 product/60 §3.1、§4.1）· 网关：闸门、关闭 / 恢复 / 删除接口、谁能做、日志、平台留底权限。 */
export default function sysCloseGateway({ newcube, path, fs, patch, patchReplaceAll }) {
  if (!newcube) return;
  const b = (...p) => path.join(newcube, 'backend', ...p);
  // 放在最后：要等市场闸门的位置先定下来
  patch({
    file: b('bootstrap/providers.php'),
    marker: 'jdy2-close: gateway',
    anchor: '\n];',
    before: true,
    insert: '\n    App\\Providers\\Jdy2SystemCloseGatewayServiceProvider::class, // jdy2-close: gateway',
  });

  const apps = b('app/Http/Controllers/Api/V1/SystemAppsEngineController.php');
  patch({
    file: apps,
    marker: 'jdy2-close: list state',
    anchor: "            $query['keyword'] = $keyword;\n        }\n",
    insert: "        $query['state'] = in_array($request->query('state'), ['closed', 'all'], true) ? $request->query('state') : 'active'; // jdy2-close: list state\n",
  });
  // 系统配置页用的是「能搭建的系统」这份清单，筛选「已关闭」也走它
  patchReplaceAll({
    file: apps,
    marker: 'jdy2-close: designable state',
    search: "            ->get(rtrim((string) config('atomic.company_url'), '/').'/api/v1/system-apps/designable');\n",
    replacement: "            ->get(rtrim((string) config('atomic.company_url'), '/').'/api/v1/system-apps/designable', in_array($request->query('state'), ['closed', 'all'], true) ? ['state' => $request->query('state')] : []); // jdy2-close: designable state\n",
    expect: 1,
  });
  // 直接删的口子对页面关掉；company-service 的 DELETE 还在，给安装失败回滚用
  patchReplaceAll({
    file: apps,
    marker: 'jdy2-close: no direct delete',
    search: "        $url = rtrim((string) config('atomic.company_url'), '/').'/api/v1/system-apps/'.$id;\n\n        $r = Http::timeout(20)\n            ->withHeaders([\n                'X-Company-Id' => (string) $companyId,\n                'X-User-Id' => (string) $userId,\n            ])\n            ->delete($url);\n\n        $deleted = $r->json();\n        if ($r->successful() && is_array($deleted)) {\n            $formColumnIds = array_map('intval', (array) ($deleted['deleted_form_column_ids'] ?? []));\n            if ($formColumnIds !== []) {\n                $deleted['push_task_stop'] = $this->pushTaskStopper->stop(\n                    $companyId,\n                    $id,\n                    $formColumnIds,\n                    (string) $request->bearerToken()\n                );\n            }\n        }\n\n        return response()->json($deleted, $r->status());\n",
    replacement: "        // jdy2-close: no direct delete —— 真正的删除在 Jdy2SystemCloseController::destroy\n        return response()->json(['code' => 'SYSTEM_DELETE_NEEDS_CLOSE', 'message' => '请先关闭系统，再到「已关闭」里删除'], 409);\n",
    expect: 1,
  });

  // ---- 谁能关闭、恢复：和改名一样（可搭建范围 + 维护权限） ----
  const guard = b('app/Http/Middleware/Jdy2DesignScopeGuard.php');
  const sub = "#^system-apps/(\\d+)/(close|reopen|destroy|close-impact)$#";
  patchReplaceAll({
    file: guard,
    marker: 'jdy2-close: impact read',
    search: "        if (config('atomic.mode') !== 'remote' || $request->isMethodSafe()) {\n",
    replacement: "        $closing = preg_match('" + sub + "', (string) GatewayIdentity::apiPath($request), $m) === 1 ? (int) $m[1] : 0; // jdy2-close: impact read\n        if (config('atomic.mode') !== 'remote' || ($request->isMethodSafe() && $closing === 0)) {\n",
    expect: 1,
  });
  patchReplaceAll({
    file: guard,
    marker: 'jdy2-close: covers',
    search: "|| $path === null || ! self::covers($path)) {\n",
    replacement: "|| $path === null || ! ($closing > 0 || self::covers($path))) { // jdy2-close: covers\n",
    expect: 1,
  });
  patchReplaceAll({
    file: guard,
    marker: 'jdy2-close: target',
    search: "        $systemId = SystemTargetResolver::designTarget($request, strtoupper($request->getRealMethod()), $path);\n",
    replacement: "        $systemId = $closing ?: SystemTargetResolver::designTarget($request, strtoupper($request->getRealMethod()), $path); // jdy2-close: target\n",
    expect: 1,
  });
  patchReplaceAll({
    file: guard,
    marker: 'jdy2-close: any state',
    search: "        $allowed = Jdy2FormsGuardSupport::canDesignApp($request, $systemId);\n",
    replacement: "        $allowed = Jdy2FormsGuardSupport::canDesignApp($request, $systemId, $closing > 0); // jdy2-close: any state\n",
    expect: 1,
  });
  patchReplaceAll({
    file: guard,
    marker: 'jdy2-close: maintain',
    search: "        if (preg_match('#^system-apps/\\d+$#', $path) === 1) {\n",
    replacement: "        if ($closing > 0 || preg_match('#^system-apps/\\d+$#', $path) === 1) { // jdy2-close: maintain\n",
    expect: 1,
  });
  patchReplaceAll({
    file: b('app/Http/Middleware/Jdy2FormsGuardSupport.php'),
    marker: 'jdy2-close: with closed',
    search: "    public static function canDesignApp(Request $request, int $systemId): bool|JsonResponse\n    {\n        if ($systemId <= 0) {\n            return false;\n        }\n        $ids = self::appIds($request, 'designable');\n",
    replacement: "    public static function canDesignApp(Request $request, int $systemId, bool $withClosed = false): bool|JsonResponse\n    {\n        if ($systemId <= 0) {\n            return false;\n        }\n        $ids = self::appIds($request, $withClosed ? 'designable?state=all' : 'designable'); // jdy2-close: with closed\n",
    expect: 1,
  });

  // ---- 委托：原来就不能删系统，关闭、恢复一并不给；系统正被委托修改时，企业这边也不能关 ----
  patchReplaceAll({
    file: b('app/Support/Jdy2/Jdy2DelegationRoutes.php'),
    marker: 'jdy2-close: delegate',
    search: "        if ($method === 'DELETE' && preg_match('#^system-apps/\\d+$#', $path) === 1) {\n            return self::deny(self::ROUTE_FORBIDDEN, '删除系统不可委托');\n        }\n",
    replacement: "        if (($method === 'DELETE' && preg_match('#^system-apps/\\d+$#', $path) === 1) || preg_match('" + sub + "', $path) === 1) { // jdy2-close: delegate\n            return self::deny(self::ROUTE_FORBIDDEN, '关闭、删除系统不可委托');\n        }\n",
    expect: 1,
  });
  patch({
    file: b('app/Http/Middleware/Jdy2DelegationDesignLock.php'),
    marker: 'jdy2-close: lock',
    anchor: "        if (preg_match('#^system-apps/(\\d+)$#', $path, $m) === 1 && in_array($method, ['PUT', 'PATCH', 'DELETE'], true)) {\n",
    before: true,
    insert: "        if (preg_match('#^system-apps/(\\d+)/(close|destroy)$#', $path, $m) === 1) { // jdy2-close: lock\n            return (int) $m[1];\n        }\n",
  });

  // ---- 应用市场：安装、升级时告诉市场服务哪些系统关了、删了（口令和地址都不用另配） ----
  patchReplaceAll({
    file: b('app/Http/Controllers/Api/V1/MarketBridgeController.php'),
    marker: 'jdy2-close: market',
    search: "            'X-Forwarded-For' => (string) $request->ip(),\n        ])->connectTimeout(",
    replacement: "            'X-Forwarded-For' => (string) $request->ip(),\n        ] + ($request->isMethodSafe() ? [] : ['X-Jdy2-Shut-Systems' => \\App\\Support\\Jdy2\\ClosedSystems::header($companyId)] /* jdy2-close: market */))->connectTimeout(",
    expect: 1,
  });

  // ---- 日志 ----
  patch({
    file: b('config/jdy2_log.php'),
    marker: 'jdy2-close: log',
    anchor: "        ['DELETE', 'system-apps/{id}', 'system', 'system.delete', 'system_app', 'id', 3],\n",
    before: true,
    insert:
      "        ['POST', 'system-apps/{id}/close', 'system', 'system.close', 'system_app', 'id', 2], // jdy2-close: log\n        ['POST', 'system-apps/{id}/reopen', 'system', 'system.reopen', 'system_app', 'id', 2],\n        ['POST', 'system-apps/{id}/destroy', 'system', 'system.delete', 'system_app', 'id', 3],\n",
  });

  // ---- 平台后台：已删除系统留底（菜单在 99z-zy-sysclose-menu.mjs，和页面一起上） ----
  const perm = b('config/jdy2_ops_perm.php');
  if (fs.existsSync(perm)) {
    patch({
      file: perm,
      marker: 'jdy2-close: trash perm',
      anchor: "        ['m' => $R, 'p' => 'platform/customer-center/ops-requests(/|$)', 'perm' => 'ops:customer:ops-request:view'],\n",
      before: true,
      insert:
        "        ['m' => $W, 'p' => 'platform/customer-center/ops-requests/(recover-system|extend-system-trash)$', 'perm' => 'ops:customer:system-trash:edit', 'stepup' => 'always'], // jdy2-close: trash perm\n        ['m' => $R, 'p' => 'platform/customer-center/system-trash(/|$)', 'perm' => 'ops:customer:system-trash:view'],\n        ['m' => $W, 'p' => 'platform/customer-center/system-trash(/|$)', 'perm' => 'ops:customer:system-trash:edit', 'stepup' => 'always'],\n",
    });
  }

  // ---- 原有测试：删除换了入口 ----
  const test = b('tests/Feature/SystemAppsGatewayTest.php');
  if (fs.existsSync(test)) {
    patchReplaceAll({
      file: test,
      marker: 'jdy2-close: test stub',
      search: "            if ($request->method() === 'DELETE' && $request->url() === 'http://company.stub/api/v1/system-apps/3') {\n",
      replacement: "            if ($request->method() === 'POST' && $request->url() === 'http://company.stub/api/v1/system-apps/3/destroy') { // jdy2-close: test stub\n",
      expect: 1,
    });
    patchReplaceAll({
      file: test,
      marker: 'jdy2-close: test list',
      search: "                && $request->url() === 'http://company.stub/api/v1/system-apps'\n",
      replacement: "                && $request->url() === 'http://company.stub/api/v1/system-apps?state=active' // jdy2-close: test list\n",
      expect: 1,
    });
    patchReplaceAll({
      file: test,
      marker: 'jdy2-close: test call',
      search: "        $this->deleteJson('/api/v1/system-apps/3', [], ['Authorization' => 'Bearer fake-token'])\n",
      replacement: "        $this->postJson('/api/v1/system-apps/3/destroy', ['confirm_text' => 'x'], ['Authorization' => 'Bearer fake-token']) // jdy2-close: test call\n",
      expect: 1,
    });
  }
}
