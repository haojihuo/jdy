/**
 * 99z-zzzzzzzzzzzzz-xcg.mjs —— 管理员权限其余部分 + 登录和公众号（XC、XG，2026-12-23 按线上源码重合）。可重复执行。
 * 取代没有上过线的 99z-xc-admin-rights.mjs、99z-xg-login-guard.mjs。逻辑都在 overlay 的类里，这里只接线；末尾几条只改测试。
 * 三个开关缺省都关，见 users-service、company-service 的 config/jdy2.php。
 */
import path from 'node:path';

const EDITS = [
  [
    "backend/bootstrap/providers.php",
    "jdy2-xc: admin rights",
    "App\\Providers\\AppServiceProvider::class,",
    "App\\Providers\\AppServiceProvider::class,\n    App\\Providers\\Jdy2AdminRightsServiceProvider::class, // jdy2-xc: admin rights",
    1
  ],
  [
    "services/users-service/app/Domain/Auth/WechatOaLoginService.php",
    "jdy2-xg: confirmed bind only",
    "        if ($bind !== null) {",
    "        if (\\App\\Support\\Jdy2\\OaLogin::allows($companyId, $bind, $openid)) { // jdy2-xg: confirmed bind only",
    1
  ],
  [
    "services/users-service/app/Domain/Auth/WechatOaLoginService.php",
    "jdy2-xg: confirm after bind",
    "            ApiError::field('WECHAT_BIND_FAILED', 'openid', 'auth.wechat_bind_failed');\n        }\n",
    "            ApiError::field('WECHAT_BIND_FAILED', 'openid', 'auth.wechat_bind_failed'); // jdy2-xg: confirm after bind\n        }\n        \\App\\Support\\Jdy2\\OaLogin::confirm($companyId, $user, $openid);\n",
    1
  ],
  [
    "services/users-service/app/Domain/Auth/WechatOaLoginService.php",
    "jdy2-xg: ticket once",
    "        $cached = Cache::pull($cacheKey);",
    "        $cached = \\App\\Support\\Jdy2\\OaBindTicket::take($cacheKey); // jdy2-xg: ticket once",
    1
  ],
  [
    "services/users-service/app/Domain/Auth/WechatOaLoginService.php",
    "jdy2-xg: stale initial password",
    "        $this->auth->assertUserAccountLoginable($user);\n\n        return $user;",
    "        $this->auth->assertUserAccountLoginable($user); // jdy2-xg: stale initial password\n        \\App\\Support\\Jdy2\\StaleInitialPassword::check($user, $password, 'mobile');\n\n        return $user;",
    1
  ],
  [
    "services/users-service/app/Domain/Auth/AuthService.php",
    "jdy2-xg: token abilities",
    "$newToken = $user->createToken($name, ['*'], $expiresAt);",
    "$newToken = $user->createToken($name, \\App\\Support\\Jdy2\\OaLogin::abilitiesFor($name), $expiresAt); // jdy2-xg: token abilities",
    1
  ],
  [
    "services/users-service/app/Domain/Auth/AuthService.php",
    "jdy2-xg: stale initial password",
    "            ApiError::field('AUTH_ACCOUNT_PENDING', 'username', 'auth.account_pending');\n        }\n",
    "            ApiError::field('AUTH_ACCOUNT_PENDING', 'username', 'auth.account_pending'); // jdy2-xg: stale initial password\n        }\n        \\App\\Support\\Jdy2\\StaleInitialPassword::check($user, $password, 'username');\n",
    1
  ],
  [
    "backend/app/Http/Controllers/Api/V1/AuthEngineController.php",
    "jdy2-xg: login source",
    "        $pending = Http::acceptJson()->timeout($timeout);",
    "        $pending = Http::acceptJson()->timeout($timeout)->withHeaders(\\App\\Support\\Jdy2\\LoginSource::headers(request())); // jdy2-xg: login source",
    1
  ],
  [
    "services/company-service/app/Domain/Weixin/WeixinMemberBindService.php",
    "jdy2-xg: ticket checks",
    "        $redirectUri = trim($redirectUri);\n        if ($redirectUri === ''",
    "        \\App\\Jdy2Weixin\\MemberBindGuard::assertAdminMayBind($operatorUserId, $targetUserId); // jdy2-xg: ticket checks\n        $redirectUri = trim($redirectUri);\n        \\App\\Jdy2Weixin\\MemberBindGuard::assertOwnRedirect($redirectUri);\n        if ($redirectUri === ''",
    1
  ],
  [
    "services/company-service/app/Domain/Weixin/WeixinMemberBindService.php",
    "jdy2-xg: state once",
    "        $ticket = Cache::pull(self::TICKET_CACHE_PREFIX.$state);",
    "        \\App\\Jdy2Weixin\\MemberBindGuard::claimState($state); // jdy2-xg: state once\n        $ticket = Cache::get(self::TICKET_CACHE_PREFIX.$state);\n        Cache::forget(self::TICKET_CACHE_PREFIX.$state);",
    1
  ],
  [
    "services/company-service/app/Domain/Weixin/WeixinMemberBindService.php",
    "jdy2-xg: before bind",
    "        $conflictOpenid = WeixinMemberBind::query()",
    "        \\App\\Jdy2Weixin\\MemberBindGuard::beforeBind($companyId, $userId, $openid, $bindSource, $boundByUserId); // jdy2-xg: before bind\n\n        $conflictOpenid = WeixinMemberBind::query()",
    1
  ],
  [
    "services/company-service/app/Domain/Weixin/WeixinMemberBindService.php",
    "jdy2-xg: before unbind",
    "        WeixinMemberBind::query()->where('user_id', $targetUserId)->delete();",
    "        \\App\\Jdy2Weixin\\MemberBindGuard::beforeUnbind($companyId, $operatorUserId, $targetUserId); // jdy2-xg: before unbind\n        WeixinMemberBind::query()->where('user_id', $targetUserId)->delete();",
    1
  ],
  [
    "services/users-service/phpunit.xml",
    "INTERNAL_WRITE_GUARD",
    "<env name=\"APP_ENV\" value=\"testing\"/>",
    "<env name=\"APP_ENV\" value=\"testing\"/>\n        <env name=\"INTERNAL_WRITE_GUARD\" value=\"off\"/>\n        <env name=\"LEGACY_SMS_FLOWS\" value=\"true\"/>",
    1
  ],
  [
    "services/company-service/phpunit.xml",
    "INTERNAL_WRITE_GUARD",
    "<env name=\"APP_ENV\" value=\"testing\"/>",
    "<env name=\"APP_ENV\" value=\"testing\"/>\n        <env name=\"INTERNAL_WRITE_GUARD\" value=\"off\"/>",
    1
  ],
  [
    "services/users-service/tests/Feature/AuthConcurrentSessionTest.php",
    "jdy2-xg: confirmed first",
    "        $this->fakeOaLoginHttp($user->id);\n",
    "        $this->fakeOaLoginHttp((int) $user->id); // jdy2-xg: confirmed first\n        \\App\\Support\\Jdy2\\OaLogin::confirm(self::COMPANY_ID, $user, 'o-concurrent-openid');\n",
    2
  ],
  [
    "services/company-service/tests/Feature/WeixinMemberBindTest.php",
    "jdy2-xg: own site",
    "    private function prepareTenantSqlite(): void\n    {\n",
    "    private function prepareTenantSqlite(): void\n    {\n        config(['weixin.domain_verify_base_url' => 'https://app.example.com']); // jdy2-xg: own site\n",
    1
  ],
  [
    "backend/tests/Feature/SystemAppsGatewayTest.php",
    "jdy2-xc: enterable list",
    "            if (str_contains($url, 'company.stub')\n                && $request->method() === 'GET'\n                && preg_match('#^/api/v1/system-apps$#', $path)) {\n",
    "            if (preg_match('#/system-apps/(accessible|designable)$#', $path)) { // jdy2-xc: enterable list\n                return Http::response([['id' => 1], ['id' => 3]], 200);\n            }\n            if (str_contains($url, 'company.stub')\n                && $request->method() === 'GET'\n                && preg_match('#^/api/v1/system-apps$#', $path)) {\n",
    2
  ],
  [
    "backend/tests/Feature/SystemAppsGatewayTest.php",
    "jdy2-xc: enterable show",
    "            if (str_contains($url, 'company.stub')\n                && $request->method() === 'GET'\n                && preg_match('#^/api/v1/system-apps/3$#', $path)) {\n",
    "            if (preg_match('#/system-apps/(accessible|designable)$#', $path)) { // jdy2-xc: enterable show\n                return Http::response([['id' => 1], ['id' => 3]], 200);\n            }\n            if (str_contains($url, 'company.stub')\n                && $request->method() === 'GET'\n                && preg_match('#^/api/v1/system-apps/3$#', $path)) {\n",
    1
  ]
];

// 新内容里包含旧内容，主脚本数旧内容分不出打没打过：新内容已经有 expect 处就跳过，免得重铺时再插一遍
const applied = (fs, { file, replacement, expect }) =>
  fs.existsSync(file) && fs.readFileSync(file, 'utf8').split(replacement).length - 1 === expect;

export default function ({ newcube, fs, patchReplaceAll }) {
  if (!newcube) return;
  for (const [rel, marker, search, replacement, expect] of EDITS) {
    const file = path.join(newcube, rel);
    if (/(\/tests\/|phpunit\.xml$)/.test(rel) && !fs.existsSync(file)) continue;
    const op = { file, marker, search, replacement, expect };
    if (!applied(fs, op)) patchReplaceAll(op);
  }
}
