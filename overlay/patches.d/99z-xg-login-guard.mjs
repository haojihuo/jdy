/**
 * 99z-xg-login-guard.mjs —— 登录和公众号（XG，S02-1）的后端锚点补丁。只动 newcube 的网关、users-service、company-service。
 *
 * 要排在 99r（公众号）、99z-xc（管理员权限）之后。marker 一律带 `jdy2-xg:`，重复执行不会再改。逻辑都在 overlay 的类里：
 *   users-service   App\Support\Jdy2\{OaLogin,StaleInitialPassword}
 *   company-service App\Jdy2Weixin\MemberBindGuard
 */
export default function loginGuardPatches(ctx) {
  const { newcube, path, fs, patchReplaceAll } = ctx;
  if (!newcube) return;
  const L = (...lines) => lines.join('\n');
  const us = (...p) => path.join(newcube, 'services', 'users-service', 'app', 'Domain', 'Auth', ...p);
  const bind = path.join(newcube, 'services', 'company-service', 'app', 'Domain', 'Weixin', 'WeixinMemberBindService.php');
  const guard = '\\App\\Jdy2Weixin\\MemberBindGuard';
  const one = (file, marker, search, replacement) => patchReplaceAll({ file, marker: `jdy2-xg: ${marker}`, search, replacement, expect: 1 });

  // ---------- 自动登录只认本人确认过的绑定 ----------
  one(
    us('WechatOaLoginService.php'),
    'confirmed bind only',
    '        if ($bind !== null) {',
    '        if (\\App\\Support\\Jdy2\\OaLogin::allows($companyId, $bind, $openid)) { // jdy2-xg: confirmed bind only',
  );
  one(
    us('WechatOaLoginService.php'),
    'confirm after bind',
    L("            ApiError::field('WECHAT_BIND_FAILED', 'openid', 'auth.wechat_bind_failed');", '        }', ''),
    L(
      "            ApiError::field('WECHAT_BIND_FAILED', 'openid', 'auth.wechat_bind_failed'); // jdy2-xg: confirm after bind",
      '        }',
      '        \\App\\Support\\Jdy2\\OaLogin::confirm($companyId, $user, $openid);',
      '',
    ),
  );
  one(
    us('WechatOaLoginService.php'),
    'ticket once',
    '        $cached = Cache::pull($cacheKey);',
    '        $cached = \\App\\Support\\Jdy2\\OaBindTicket::take($cacheKey); // jdy2-xg: ticket once',
  );
  // ---------- 令牌限定在本企业 ----------
  one(
    us('AuthService.php'),
    'token abilities',
    "$newToken = $user->createToken($name, ['*'], $expiresAt);",
    '$newToken = $user->createToken($name, \\App\\Support\\Jdy2\\OaLogin::abilitiesFor($name), $expiresAt); // jdy2-xg: token abilities',
  );
  // ---------- 网关把登录请求的来源（IP、设备号）带给 users-service 的 LoginGuard ----------
  one(
    path.join(newcube, 'backend', 'app', 'Http', 'Controllers', 'Api', 'V1', 'AuthEngineController.php'),
    'login source',
    '        $pending = Http::acceptJson()->timeout($timeout);',
    '        $pending = Http::acceptJson()->timeout($timeout)->withHeaders(\\App\\Support\\Jdy2\\LoginSource::headers(request())); // jdy2-xg: login source',
  );
  // ---------- 长期没人用的初始密码（开关，缺省关） ----------
  one(
    us('AuthService.php'),
    'stale initial password',
    L("            ApiError::field('AUTH_ACCOUNT_PENDING', 'username', 'auth.account_pending');", '        }', ''),
    L(
      "            ApiError::field('AUTH_ACCOUNT_PENDING', 'username', 'auth.account_pending'); // jdy2-xg: stale initial password",
      '        }',
      "        \\App\\Support\\Jdy2\\StaleInitialPassword::check($user, $password, 'username');",
      '',
    ),
  );
  one(
    us('WechatOaLoginService.php'),
    'stale initial password',
    L('        $this->auth->assertUserAccountLoginable($user);', '', '        return $user;'),
    L(
      '        $this->auth->assertUserAccountLoginable($user); // jdy2-xg: stale initial password',
      "        \\App\\Support\\Jdy2\\StaleInitialPassword::check($user, $password, 'mobile');",
      '',
      '        return $user;',
    ),
  );

  // ---------- company-service：谁能绑、绑给谁、绑完旧登录怎么办 ----------
  one(
    bind,
    'ticket checks',
    L("        $redirectUri = trim($redirectUri);", "        if ($redirectUri === ''"),
    L(
      `        ${guard}::assertAdminMayBind($operatorUserId, $targetUserId); // jdy2-xg: ticket checks`,
      '        $redirectUri = trim($redirectUri);',
      `        ${guard}::assertOwnRedirect($redirectUri);`,
      "        if ($redirectUri === ''",
    ),
  );
  one(
    bind,
    'state once',
    '        $ticket = Cache::pull(self::TICKET_CACHE_PREFIX.$state);',
    L(
      `        ${guard}::claimState($state); // jdy2-xg: state once`,
      '        $ticket = Cache::get(self::TICKET_CACHE_PREFIX.$state);',
      '        Cache::forget(self::TICKET_CACHE_PREFIX.$state);',
    ),
  );
  one(
    bind,
    'before bind',
    '        $conflictOpenid = WeixinMemberBind::query()',
    L(
      `        ${guard}::beforeBind($companyId, $userId, $openid, $bindSource, $boundByUserId); // jdy2-xg: before bind`,
      '',
      '        $openidTaken = WeixinMemberBind::query()',
    ),
  );
  one(bind, 'conflict check', '        if ($conflictOpenid) {', '        if ($openidTaken) { // jdy2-xg: conflict check');
  one(
    bind,
    'before unbind',
    "        WeixinMemberBind::query()->where('user_id', $targetUserId)->delete();",
    L(
      `        ${guard}::beforeUnbind($companyId, $operatorUserId, $targetUserId); // jdy2-xg: before unbind`,
      "        WeixinMemberBind::query()->whereIn('user_id', [$targetUserId])->delete();",
    ),
  );

  // ---------- 上游测试跟着有意的行为变化走（测试文件不在就跳过，不拦发布） ----------
  const adapt = (file, marker, search, replacement) => {
    if (!fs.existsSync(file)) return;
    const n = fs.readFileSync(file, 'utf8').split(search).length - 1;
    if (n > 0) patchReplaceAll({ file, marker: `jdy2-xg: ${marker}`, search, replacement, expect: n });
  };
  // 原来断言「企业库里有绑定就能免密登录」，现在还要本人输过密码
  adapt(
    path.join(newcube, 'services', 'users-service', 'tests', 'Feature', 'AuthConcurrentSessionTest.php'),
    'confirmed first',
    '        $this->fakeOaLoginHttp($user->id);\n',
    "        $this->fakeOaLoginHttp((int) $user->id); // jdy2-xg: confirmed first\n        \\App\\Support\\Jdy2\\OaLogin::confirm(self::COMPANY_ID, $user, 'o-concurrent-openid');\n",
  );
  // 原来不看回调地址是哪个网站，测试里用的不是本站
  adapt(
    path.join(newcube, 'services', 'company-service', 'tests', 'Feature', 'WeixinMemberBindTest.php'),
    'own site',
    "    private function prepareTenantSqlite(): void\n    {\n",
    "    private function prepareTenantSqlite(): void\n    { // jdy2-xg: own site\n        config(['weixin.domain_verify_base_url' => 'https://app.example.com']);\n",
  );
}
