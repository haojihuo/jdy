/**
 * 20-identity.mjs —— 工作包 B（身份服务：users / company / rules）的上游锚点补丁。
 *
 * 由 patch-upstream.mjs 的分文件加载器调用（契约见 audit/00-修复计划.md 第 1 节）：
 *   export default function (ctx) { … }，ctx = { newcube, vueweb, path, fs, patch, patchReplaceAll, checkOnly }
 * 只动 newcube/services/{users,company,rules}-service；失败由 patch / patchReplaceAll 记进主脚本的 failures，这里不 exit。
 *
 * 写法约定：
 * - 能用 overlay 新文件（全局中间件、Provider、Sanctum 回调）解决的都没有放在这里；
 *   这里只留「必须改到上游某个方法内部」的最小改动，而且每处都只是把一行换成 / 加上一次对 overlay 新类的调用，
 *   真正的逻辑和「为什么」都写在 App\Support\Jdy2\* 里。
 * - 每处 marker 都带 `jdy2-audit:` 前缀；patchReplaceAll 的 replacement 里不原样包含 search（否则第二遍会再打一次）。
 *
 * 清单：
 *   users-service/bootstrap/providers.php                         +1 行：注册 Jdy2IdentityServiceProvider
 *   company-service/bootstrap/providers.php                       +1 行：同上
 *   rules-service/bootstrap/providers.php                         +1 行：同上
 *   users-service/app/Domain/Auth/AuthService.php                 2 处：buildMePayload 取企业摘要 / 成员档案走短缓存（Z-067）
 *   users-service/app/Domain/Auth/WechatMemberBindService.php     +1 处：代绑微信的目标限制（Z-031）
 *   users-service/config/auth.php                                 1 处：去掉默认开户密码的字面量回退值（Z-070）
 *   users-service/app/Domain/Users/UserPlatformProvisionService.php  2 处：默认开户密码没配置就拒绝代开（Z-070）
 *   users-service/app/Models/User.php                             +1 处：$hidden 补微信 openid / unionid（Z-079）
 *   users-service/app/Domain/Auth/CreateEnterpriseService.php     1 处：开通超时按「开通中」返回（Z-121）
 *   company-service/app/Services/Tenant/TenantMysqlMigrationService.php  +2 处：已迁移标记，不再每个请求跑 migrate（Z-126）
 *   company-service/app/Domain/Plans/RulesPlanClient.php          +2 处：套餐详情短缓存（Z-118）
 */

export default function identityPatches(ctx) {
  const { newcube, path, patch, patchReplaceAll } = ctx;
  if (!newcube) return;

  const svc = (name, rel) => path.join(newcube, 'services', `${name}-service`, rel);

  // ---------- 三个服务各注册一个 overlay Provider ----------
  // 全局中间件（服务间口令、调用者检查）、Sanctum 复查、出站带口令都从这个 Provider 挂上。
  // 锚点和身份桥 / 单据生成用的是同一行，各自 marker 不同，谁先谁后都行。
  for (const name of ['users', 'company', 'rules']) {
    patch({
      file: svc(name, 'bootstrap/providers.php'),
      marker: 'jdy2-audit: identity provider',
      anchor: 'App\\Providers\\AppServiceProvider::class,',
      insert: '\n    App\\Providers\\Jdy2IdentityServiceProvider::class, // jdy2-audit: identity provider',
    });
  }

  // ---------- users-service ----------

  // Z-067：网关每个请求都调 /auth/me，上游 buildMePayload 每次再串行调 company-service 两次。
  // 两处调用换成带 30 秒缓存的包装（MeContextCache），入参和返回值的形状都不变。
  patchReplaceAll({
    file: svc('users', 'app/Domain/Auth/AuthService.php'),
    marker: 'jdy2-audit: Z-067 company info cache',
    search: '$info = $this->companyService->infoByIds([$companyId]);',
    replacement:
      '$info = \\App\\Support\\Jdy2\\MeContextCache::companyInfo($this->companyService, $companyId); // jdy2-audit: Z-067 company info cache',
    expect: 1,
  });
  patchReplaceAll({
    file: svc('users', 'app/Domain/Auth/AuthService.php'),
    marker: 'jdy2-audit: Z-067 org profile cache',
    search: '$orgProfile = $this->companyService->orgPlatformUserProfile($companyId, (int) $user->id);',
    replacement:
      '$orgProfile = \\App\\Support\\Jdy2\\MeContextCache::orgProfile($this->companyService, $companyId, (int) $user->id); // jdy2-audit: Z-067 org profile cache',
    expect: 1,
  });

  // Z-031：管理员代绑微信只允许给「本企业代开且本人从没登录过」的账号。
  // assertTargetBindable 是发票据和确认绑定两步共用的检查，在它开头加一次调用，两步都拦得到。
  patch({
    file: svc('users', 'app/Domain/Auth/WechatMemberBindService.php'),
    marker: 'jdy2-audit: Z-031 delegate bind target',
    anchor: '    private function assertTargetBindable(User $targetUser, int $companyId): void\n    {',
    insert:
      '\n        \\App\\Support\\Jdy2\\DelegateBindGuard::assertTarget($targetUser, $companyId); // jdy2-audit: Z-031 delegate bind target\n',
  });

  // Z-070：默认开户密码。上游没配置时回退到一个公开的弱口令字面量。
  // 先把 config 里的回退值改成空串，再把两处取值换成「没配置就抛校验错误」的 ProvisionPassword::require()。
  patchReplaceAll({
    file: svc('users', 'config/auth.php'),
    marker: 'jdy2-audit: Z-070 no literal fallback',
    search: "env('DEFAULT_PROVISION_PASSWORD', '123456')",
    replacement: "env('DEFAULT_PROVISION_PASSWORD', '') /* jdy2-audit: Z-070 no literal fallback */",
    expect: 1,
  });
  patchReplaceAll({
    file: svc('users', 'app/Domain/Users/UserPlatformProvisionService.php'),
    marker: 'jdy2-audit: Z-070 require configured password',
    search: "(string) config('auth.default_provision_password', '123456')",
    replacement:
      '\\App\\Support\\Jdy2\\ProvisionPassword::require() /* jdy2-audit: Z-070 require configured password */',
    expect: 2,
  });

  // Z-079：用户模型序列化时不带微信 openid / unionid（上游多处直接 response()->json($user)）。
  // 手机号、邮箱没有隐藏：成员列表等页面要显示，隐藏会改掉现有接口的返回。
  patch({
    file: svc('users', 'app/Models/User.php'),
    marker: 'jdy2-audit: Z-079 hide wechat ids',
    anchor: "    protected $hidden = [\n        'password',\n        'remember_token',",
    insert: "\n        'wechat_openid', 'wechat_unionid', // jdy2-audit: Z-079 hide wechat ids",
  });

  // Z-121：建企业最后一步开通超时，上游直接抛异常（用户以为失败、重试又建一家）。
  // 换成 ProvisionCall::run()：超时按「开通中」返回，token 照常签发。
  patchReplaceAll({
    file: svc('users', 'app/Domain/Auth/CreateEnterpriseService.php'),
    marker: 'jdy2-audit: Z-121 provision pending',
    search: '$provision = $this->companyService->provisionCompany($companyId);',
    replacement:
      '$provision = \\App\\Support\\Jdy2\\ProvisionCall::run($this->companyService, $companyId); // jdy2-audit: Z-121 provision pending',
    expect: 1,
  });

  // ---------- company-service ----------

  // Z-126：ensureSchema 每个请求都 Artisan::call('migrate')。
  // 入口：标记还新鲜就直接返回；出口：真跑完一次之后打标记。标记的细节见 TenantSchemaMarker。
  patch({
    file: svc('company', 'app/Services/Tenant/TenantMysqlMigrationService.php'),
    marker: 'jdy2-audit: Z-126 schema marker (check)',
    anchor: '        $this->tenantConnectionManager->configureMysql($companyId);\n',
    insert:
      '        if (\\App\\Support\\Jdy2\\TenantSchemaMarker::isFresh($companyId)) { // jdy2-audit: Z-126 schema marker (check)\n' +
      '            return;\n' +
      '        }\n',
  });
  patch({
    file: svc('company', 'app/Services/Tenant/TenantMysqlMigrationService.php'),
    marker: 'jdy2-audit: Z-126 schema marker (mark)',
    anchor: "            '--force' => true,\n        ]);\n",
    insert:
      '        \\App\\Support\\Jdy2\\TenantSchemaMarker::mark($companyId); // jdy2-audit: Z-126 schema marker (mark)\n',
  });

  // Z-118：席位 / 系统数配额在持锁事务里向 rules-service 发 HTTP 取套餐。
  // fetchPlan 是唯一的出口：入口先看 60 秒缓存，成功取到之后写缓存（PlanCache）。
  patch({
    file: svc('company', 'app/Domain/Plans/RulesPlanClient.php'),
    marker: 'jdy2-audit: Z-118 plan cache (read)',
    anchor:
      '    private function fetchPlan(int $planId): ?array\n' +
      '    {\n' +
      '        if ($planId <= 0) {\n' +
      '            return null;\n' +
      '        }\n',
    insert:
      '        $jdy2CachedPlan = \\App\\Support\\Jdy2\\PlanCache::get($planId); // jdy2-audit: Z-118 plan cache (read)\n' +
      '        if ($jdy2CachedPlan !== null) {\n' +
      '            return $jdy2CachedPlan;\n' +
      '        }\n',
  });
  patch({
    file: svc('company', 'app/Domain/Plans/RulesPlanClient.php'),
    marker: 'jdy2-audit: Z-118 plan cache (write)',
    anchor:
      "        if (! is_array($plan) || (int) ($plan['id'] ?? 0) !== $planId) {\n" +
      '            return null;\n' +
      '        }\n',
    insert:
      '        \\App\\Support\\Jdy2\\PlanCache::put($planId, $plan); // jdy2-audit: Z-118 plan cache (write)\n',
  });
}
