/**
 * 审计修复 2026-12 · A 包（网关守卫）对上游网关的锚点补丁。由 patch-upstream.mjs 末尾的加载器按文件名顺序执行。
 *
 * 动了上游哪里（全部在 newcube/backend）：
 *   bootstrap/providers.php                              +1 行：注册 Jdy2GatewayGuardServiceProvider（守卫、鉴权缓存、出站口令都从它挂）
 *   bootstrap/app.php                                    +5 行：trustProxies（只信任本机反代，$request->ip() 才是真实来源，Z-053）
 *   app/Http/Controllers/Api/V1/AuthEngineController.php 1 处替换：建企业时网关 → users 的超时 60 秒改读配置，默认 90（Z-121）
 *                                                        +6 行：me() 在鉴权中间件刚取过 /auth/me 时直接用那份结果，不再打第二次（Z-067）
 *   app/Http/Middleware/AuthenticateWithUsersServiceToken.php
 *                                                        +2 行注释（绊线）：这个类的 handle() 被 overlay 子类
 *                                                        Jdy2AuthenticateWithUsersServiceToken 整体重写；上游改了这两段，
 *                                                        补丁会在这里失败，提醒人把子类对一遍。不改任何行为。
 * 其余都是 overlay/newcube/backend 下的新增文件，不需要锚点。
 */
export default function gatewayPatches({ newcube, path, patch, patchReplaceAll }) {
  if (!newcube) return;
  const backend = path.join(newcube, 'backend');

  // 1) 注册守卫 Provider。和主脚本注册 AiBridgeServiceProvider 用同一个锚点（各插各的一行，顺序无关：
  //    Provider 里对 middlewarePriority 的处理不依赖谁先 boot）。
  patch({
    file: path.join(backend, 'bootstrap/providers.php'),
    marker: 'jdy2-audit: A gateway guard',
    anchor: 'App\\Providers\\AppServiceProvider::class,',
    insert: '\n    App\\Providers\\Jdy2GatewayGuardServiceProvider::class, // jdy2-audit: A gateway guard',
  });

  // 2) 可信代理（Z-053）。nginx 以 127.0.0.1 反代到网关，不设的话所有人的 IP 都是 127.0.0.1，
  //    按 IP 的限流、问卷限填全平台落在同一个桶里。只信任本机，X-Forwarded-For 里最右边一个非本机地址才是来源，客户端伪造不了。
  //    bootstrap 阶段还没有 config()，这里只能用 env()；config:cache 之后 env() 取不到值会落到默认的本机地址，行为不变。
  patch({
    file: path.join(backend, 'bootstrap/app.php'),
    marker: 'jdy2-audit: Z-053 trust proxies',
    anchor: '        $middleware->append(\\App\\Http\\Middleware\\SetLocaleFromAcceptLanguage::class);\n',
    insert:
      '        // jdy2-audit: Z-053 trust proxies —— 只信任本机反代（nginx → 127.0.0.1:8081），否则 $request->ip() 恒为 127.0.0.1\n' +
      "        $middleware->trustProxies(at: array_values(array_filter(array_map(\n" +
      "            'trim',\n" +
      "            explode(',', (string) env('JDY2_GW_TRUSTED_PROXIES', '127.0.0.1,::1'))\n" +
      '        ))));\n',
  });

  const authController = path.join(backend, 'app/Http/Controllers/Api/V1/AuthEngineController.php');

  // 3) 建企业超时（Z-121）：外层要比 users → company 的开通超时长，否则网关先放弃、企业却在后台建出来了
  patchReplaceAll({
    file: authController,
    marker: 'jdy2-audit: Z-121',
    search: '$this->usersHttp(60)',
    replacement: "$this->usersHttp((int) config('jdy2_guard.create_enterprise_timeout', 90)) /* jdy2-audit: Z-121 */",
    expect: 1,
  });

  // 4) /auth/me（Z-067）：鉴权中间件刚向 users-service 取过一次（本次请求内、不是缓存命中），控制器直接用那份，
  //    一个 /auth/me 请求不再打两次 users-service。缓存命中时仍然现取，保证这个接口返回的资料（头像、微信绑定状态）是新的。
  patch({
    file: authController,
    marker: 'jdy2-audit: Z-067 reuse me',
    anchor: '    public function me(Request $request): JsonResponse\n    {\n',
    insert:
      '        // jdy2-audit: Z-067 reuse me —— 鉴权中间件本次请求刚取到的 /auth/me 结果，原样返回，不再重复请求 users-service\n' +
      "        $jdy2FreshMe = $request->attributes->get('jdy2_me_fresh');\n" +
      '        if (is_array($jdy2FreshMe)) {\n' +
      '            return response()->json($jdy2FreshMe);\n' +
      '        }\n' +
      '\n',
  });

  // 5) 绊线：鉴权中间件的两段主干。只加注释，不改行为。
  const authMw = path.join(backend, 'app/Http/Middleware/AuthenticateWithUsersServiceToken.php');
  patch({
    file: authMw,
    marker: 'jdy2-audit: Z-034 tripwire fetch',
    anchor:
      "            $r = Http::timeout(15)\n" +
      "                ->withHeaders(['Authorization' => $authorization])\n" +
      "                ->get($usersUrl.'/api/v1/auth/me');\n",
    insert:
      '            // jdy2-audit: Z-034 tripwire fetch —— 线上实际执行的是 overlay 子类 Jdy2AuthenticateWithUsersServiceToken::handle()；上游改了这一段要同步过去\n',
  });
  patch({
    file: authMw,
    marker: 'jdy2-audit: Z-034 tripwire attributes',
    anchor:
      "        $request->attributes->set('company_id', $companyId);\n" +
      "        $request->attributes->set('user_id', $userId);\n" +
      "        $request->attributes->set('company_status', isset($body['company_status']) ? (string) $body['company_status'] : 'active');\n" +
      "        $username = isset($body['username']) ? trim((string) $body['username']) : '';\n" +
      "        if ($username !== '') {\n" +
      "            $request->attributes->set('username', $username);\n" +
      '        }\n',
    insert:
      '        // jdy2-audit: Z-034 tripwire attributes —— 同上：这里写入的 attributes 在 overlay 子类里有一份一样的，增减要同步\n',
  });
}
