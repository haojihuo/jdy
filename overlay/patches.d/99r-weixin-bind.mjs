/**
 * 99r-weixin-bind.mjs —— 公众号绑定向导（契约 product/31，G1 后台）的后端锚点补丁。
 *
 * 由 patch-upstream.mjs 的分文件加载器调用：export default function (ctx)。只动 newcube；marker 一律带 `jdy2-wxbind:` 前缀；
 * 第二遍「已打过」（幂等）；找不到锚点记失败，整次退出码 1。
 *
 * 动了上游哪里：
 *   backend、company-service 的 bootstrap/providers.php        各注册一个 Jdy2WeixinBindServiceProvider
 *   backend AuthEngineController::wechatAuthorizeUrl           多放行一个可选参数 test_ticket（原来会被丢掉）
 *   company-service
 *     WeixinOfficialAccountClient   令牌缓存键改为 AppID + 密钥指纹、取令牌加锁、改用 stable_token；连不上微信时不再抛出带密钥的网址
 *     WeixinConfigService           对外只回 appsecret_set；保存时密钥留空 = 不变
 *     Models/Company                wechat_appsecret / wechat_token 不再随企业资料一起输出
 *   users-service
 *     routes/api.php                authorize-url / oa-login / oa-bindlogin 挂 Jdy2WeixinOaGate
 *     WechatOaLoginService          密码输错时票据放回去，可以接着试
 *     WechatSnsOAuthClient          微信地址可配置；连不上微信时不再抛出带密钥的网址
 *   上游的几个测试                   跟着上面有意的行为变化改断言；测试文件或片段不在了就跳过，不拦发布
 */
export default function weixinBindPatches(ctx) {
  const { newcube, path, fs, patch, patchReplaceAll } = ctx;
  if (!newcube) return;
  const L = (...lines) => lines.join('\n');
  const be = (...p) => path.join(newcube, 'backend', ...p);
  const cs = (...p) => path.join(newcube, 'services', 'company-service', ...p);
  const us = (...p) => path.join(newcube, 'services', 'users-service', ...p);

  // ---------- 注册 provider ----------
  for (const file of [be('bootstrap', 'providers.php'), cs('bootstrap', 'providers.php')]) {
    patch({
      file,
      marker: 'jdy2-wxbind: provider',
      anchor: 'App\\Providers\\AppServiceProvider::class,',
      insert: '\n    App\\Providers\\Jdy2WeixinBindServiceProvider::class, // jdy2-wxbind: provider',
    });
  }

  // ---------- 网关 ----------
  patchReplaceAll({
    file: be('app', 'Http', 'Controllers', 'Api', 'V1', 'AuthEngineController.php'),
    marker: 'jdy2-wxbind: test ticket',
    search: L(
      "            'redirect_uri' => 'required|string|url|max:2048',",
      "            'state' => 'sometimes|nullable|string|max:128',",
    ),
    replacement: L(
      "            'redirect_uri' => 'required|string|url|max:2048',",
      "            'test_ticket' => 'sometimes|nullable|string|max:200', // jdy2-wxbind: test ticket",
      "            'state' => 'sometimes|nullable|string|max:128',",
    ),
    expect: 1,
  });

  // ---------- company-service：微信客户端 ----------
  const client = cs('app', 'Domain', 'Weixin', 'WeixinOfficialAccountClient.php');
  const store = '\\App\\Jdy2Weixin\\TokenStore';
  patchReplaceAll({
    file: client,
    marker: 'jdy2-wxbind: token key',
    search: "$cacheKey = 'weixin:access_token:'.$appid;",
    replacement: `$cacheKey = ${store}::key($appid, $secret); // jdy2-wxbind: token key`,
    expect: 1,
  });
  patchReplaceAll({
    file: client,
    marker: 'jdy2-wxbind: token forget',
    search: "Cache::forget('weixin:access_token:'.$appid);",
    replacement: `Cache::forget(${store}::key($appid, (string) ($credentials['appsecret'] ?? ''))); // jdy2-wxbind: token forget`,
    expect: 1,
  });
  patchReplaceAll({
    file: client,
    marker: 'jdy2-wxbind: token lock',
    search: 'return $this->fetchAndCacheToken($appid, $secret, $cacheKey);',
    replacement: `return ${store}::once($cacheKey, fn (): string => $this->fetchAndCacheToken($appid, $secret, $cacheKey)); // jdy2-wxbind: token lock`,
    expect: 1,
  });
  patchReplaceAll({
    file: client,
    marker: 'jdy2-wxbind: stable token',
    search: L(
      "->acceptJson()->get($base.'/cgi-bin/token', [",
      "            'grant_type' => 'client_credential',",
      "            'appid' => $appid,",
      "            'secret' => $secret,",
      '        ]);',
    ),
    replacement: L(
      "->acceptJson()->asJson()->post($base.'/cgi-bin/stable_token', [ // jdy2-wxbind: stable token",
      "            'grant_type' => 'client_credential',",
      "            'appid' => $appid,",
      "            'secret' => $secret,",
      "            'force_refresh' => false,",
      '        ]);',
    ),
    expect: 1,
  });
  // 个数不写死：以后上游多一处调用也一起换。漏掉一处就会在连不上微信时把密钥带进日志
  const httpCalls = count(client, '$response = Http::timeout(');
  patchReplaceAll({
    file: client,
    marker: '\\App\\Support\\Jdy2\\WeixinHttp::timeout(',
    search: '$response = Http::timeout(',
    replacement: '$response = \\App\\Support\\Jdy2\\WeixinHttp::timeout(',
    expect: httpCalls || 1,
  });

  // ---------- company-service：密钥不出去，留空不变 ----------
  const config = cs('app', 'Domain', 'Weixin', 'WeixinConfigService.php');
  patchReplaceAll({
    file: config,
    marker: 'jdy2-wxbind: secret hidden',
    search:
      "            'appsecret' => $config ? $this->nullableString($config->appsecret) : $this->nullableString($company->wechat_appsecret ?? null),",
    replacement:
      "            'appsecret_set' => $this->nullableString($config ? $config->appsecret : ($company->wechat_appsecret ?? null)) !== null, // jdy2-wxbind: secret hidden",
    expect: 1,
  });
  patchReplaceAll({
    file: config,
    marker: 'jdy2-wxbind: blank keeps secret',
    search: L(
      '    public function updateForCompany(int $companyId, array $input): array',
      '    {',
      '        $company = $this->requireCompany($companyId);',
    ),
    replacement: L(
      '    public function updateForCompany(int $companyId, array $input): array',
      '    {',
      '        $input = \\App\\Jdy2Weixin\\SecretInput::apply($companyId, $input, $this->credentialsForCompany($companyId)); // jdy2-wxbind: blank keeps secret',
      '        $company = $this->requireCompany($companyId);',
    ),
    expect: 1,
  });
  patch({
    file: cs('app', 'Models', 'Company.php'),
    marker: 'jdy2-wxbind: hidden secrets',
    anchor: "    public const STATUS_CANCELLED = 'cancelled';\n",
    insert: L(
      '',
      '    /** jdy2-wxbind: hidden secrets 企业资料接口直接输出整个对象，这两项不能跟着出去；程序内部按属性读不受影响 */',
      "    protected $hidden = ['wechat_appsecret', 'wechat_token'];",
      '',
    ),
  });

  // ---------- users-service ----------
  const gate = '\\App\\Http\\Middleware\\Jdy2WeixinOaGate::class';
  for (const method of ['authorizeUrl', 'oaLogin', 'oaBindLogin']) {
    patchReplaceAll({
      file: us('routes', 'api.php'),
      marker: `jdy2-wxbind: gate ${method}`,
      search: `[WechatAuthController::class, '${method}']);`,
      replacement: `[WechatAuthController::class, '${method}'])->middleware(${gate}); // jdy2-wxbind: gate ${method}`,
      expect: 1,
    });
  }
  const oa = us('app', 'Domain', 'Auth', 'WechatOaLoginService.php');
  patchReplaceAll({
    file: oa,
    marker: 'jdy2-wxbind: ticket expiry',
    search: L("                'company_id' => $companyId,", '            ],', '            now()->addSeconds('),
    replacement: L(
      "                'company_id' => $companyId,",
      "                'expires_at' => time() + self::BIND_TICKET_TTL_SECONDS, // jdy2-wxbind: ticket expiry",
      '            ],',
      '            now()->addSeconds(',
    ),
    expect: 1,
  });
  patchReplaceAll({
    file: oa,
    marker: 'jdy2-wxbind: keep ticket',
    search: '$user = $this->authenticateByMobilePassword($mobile, $password);',
    replacement:
      '$user = \\App\\Support\\Jdy2\\OaBindTicket::keepOnWrongPassword($cacheKey, $cached, fn (): User => $this->authenticateByMobilePassword($mobile, $password)); // jdy2-wxbind: keep ticket',
    expect: 1,
  });
  const sns = us('app', 'Domain', 'Auth', 'WechatSnsOAuthClient.php');
  patchReplaceAll({
    file: sns,
    marker: 'jdy2-wxbind: safe http',
    search: L('        $response = Http::timeout(max(1, $timeoutSeconds))', '            ->get(self::OAUTH_ACCESS_TOKEN_URL, ['),
    replacement: L(
      '        // jdy2-wxbind: safe http',
      '        $response = \\App\\Support\\Jdy2\\WeixinHttp::timeout(max(1, $timeoutSeconds))',
      "            ->get(config('jdy2_weixin.api_base_url', 'https://api.weixin.qq.com').'/sns/oauth2/access_token', [",
    ),
    expect: 1,
  });

  // ---------- 上游测试跟着有意的行为变化走（没有就跳过） ----------
  function text(file) {
    try {
      return fs.readFileSync(file, 'utf8');
    } catch {
      return '';
    }
  }
  function count(file, s) {
    return text(file).split(s).length - 1;
  }
  function adaptTest(file, marker, search, replacement) {
    const n = count(file, search);
    if (n > 0) patchReplaceAll({ file, marker, search, replacement, expect: n });
  }
  for (const t of ['WeixinMenuTest', 'WeixinArticleTest', 'WeixinPushTest']) {
    adaptTest(cs('tests', 'Feature', `${t}.php`), 'cgi-bin/stable_token', 'cgi-bin/token', 'cgi-bin/stable_token');
  }
  const gateFake =
    "            'http://company.test/api/v1/internal/weixin-bind/gate' => Http::response(['login_enabled' => true, 'ticket_ok' => false, 'site' => 'https://app.example.com']), // jdy2-wxbind: gate fake\n";
  const credFake = "            'http://company.test/api/v1/internal/weixin-credentials' =>";
  for (const t of ['AuthConcurrentSessionTest', 'WechatOpenidTest']) {
    adaptTest(us('tests', 'Feature', `${t}.php`), 'jdy2-wxbind: gate fake', `Http::fake([\n${credFake}`, `Http::fake([\n${gateFake}${credFake}`);
  }
  adaptTest(us('tests', 'Feature', 'WechatOpenidTest.php'), 'app.example.com/m/', 'https://app.example.com/wechat/callback', 'https://app.example.com/m/?cid=7');
}
