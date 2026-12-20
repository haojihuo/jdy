/**
 * 套餐钱包 C 包：上游服务接 billing-service（契约 product/10-套餐钱包研发契约.md §3、§5、§7 C 行）。
 * 由 overlay/patch-upstream.mjs 末尾的分文件加载器按文件名顺序执行。
 *
 * 原则同审计各包：逻辑全在 overlay 新增文件里（各服务 app/Jdy2Billing/*、Provider、中间件），
 * 上游文件只插「注册 Provider 的一行」和「必须落在上游函数体里的一行调用」。
 * 每处插入都带 `jdy2-billing:` 前缀的 marker；锚点取自干净上游原文，并且与 patches.d 里其他包的锚点不重叠。
 * billing 没配置（BILLING_INTERNAL_TOKEN 为空）或不可用时，插进去的调用一律返回「回落」，上游原逻辑照常执行。
 *
 * 改动清单（「C 包动了上游哪里」的权威答案）：
 *   —— company-service ——
 *   bootstrap/providers.php                                   +1 行：注册 Jdy2BillingServiceProvider
 *   app/Domain/Org/CompanyRoleQuotaService.php                2 处：assertCanOccupyRole、importSeatBudget 开头先按 billing 权益判（冻结成员不计）
 *   app/Domain/SystemApps/CompanyCubeSystemQuotaService.php   1 处：assertCanCreateSystemApp 开头先按 billing 权益判
 *   —— forms-service ——
 *   bootstrap/providers.php                                   +1 行：注册 Jdy2BillingServiceProvider（按路径给新增记录、保存表单定义挂中间件）
 *   —— oss-service ——
 *   bootstrap/providers.php                                   +1 行：注册 Jdy2BillingServiceProvider（按路径给上传挂中间件）
 *   —— datafactory-service ——
 *   bootstrap/providers.php                                   +1 行：注册 Jdy2BillingServiceProvider
 *   app/Services/Plan/DataFactoryCardQuotaService.php         2 处：usage()、assertCanCreateCard() 开头先按 billing 权益判
 *   app/Services/DataFactory/FlowRunnerService.php            1 处：newRunRecord() 生成运行号后记一次 df_runs
 *   app/Services/DataFactory/FlowScheduleService.php          1 处：save() 算下次运行时间前检查最短调度间隔
 *   —— users-service ——
 *   bootstrap/providers.php                                   +1 行：注册 Jdy2BillingServiceProvider（给 SmsSender 包一层计数）
 *
 * crontab（独立上游，不在 overlay 体系里）的补丁在 server/crontab-patches/billing-apply-patches.php。
 */
export default function billing_services({ newcube, path, patch }) {
  if (!newcube) return;

  const svc = (name, p) => path.join(newcube, 'services', name, p);
  const PROVIDER_ANCHOR = 'App\\Providers\\AppServiceProvider::class,';

  for (const name of ['company-service', 'forms-service', 'oss-service', 'datafactory-service', 'users-service']) {
    patch({
      file: svc(name, 'bootstrap/providers.php'),
      marker: 'jdy2-billing: C provider',
      anchor: PROVIDER_ANCHOR,
      insert: '\n    App\\Providers\\Jdy2BillingServiceProvider::class, // jdy2-billing: C provider',
    });
  }

  // ---------------------------------------------------------------- company-service ----------------------------------------------------------------
  // 成员 / 管理员 / 超管名额：billing 给了结论就不再走 rules 套餐；返回 false（没配置 / 不可用）时继续走下面的上游原逻辑。
  // 两个方法开头的平台企业判断只差 `return;` / `return null;`，各自唯一。
  const roleQuota = svc('company-service', 'app/Domain/Org/CompanyRoleQuotaService.php');
  patch({
    file: roleQuota,
    marker: 'jdy2-billing: seat quota',
    anchor: '        if (PlatformCompany::matches($companyId)) {\n            return;\n        }\n',
    insert:
      '\n        // jdy2-billing: seat quota —— 先按 billing 权益判（冻结成员不计）；billing 不可用时返回 false，继续走下面的套餐判断\n' +
      '        if (\\App\\Jdy2Billing\\SeatQuota::allows($companyId, $permissionLevel, $excludeIamUserId)) {\n' +
      '            return;\n' +
      '        }\n',
  });
  patch({
    file: roleQuota,
    marker: 'jdy2-billing: seat budget',
    anchor: '        if (PlatformCompany::matches($companyId)) {\n            return null;\n        }\n',
    insert:
      '\n        // jdy2-billing: seat budget —— false = billing 不可用，走下面的套餐判断\n' +
      '        $jdy2Budget = \\App\\Jdy2Billing\\SeatQuota::budget($companyId, $permissionLevel);\n' +
      '        if ($jdy2Budget !== false) {\n' +
      '            return $jdy2Budget;\n' +
      '        }\n',
  });
  patch({
    file: svc('company-service', 'app/Domain/SystemApps/CompanyCubeSystemQuotaService.php'),
    marker: 'jdy2-billing: cube system quota',
    anchor: '        if (PlatformCompany::matches($companyId)) {\n            return;\n        }\n',
    insert:
      '\n        // jdy2-billing: cube system quota —— 先按 billing 权益判；billing 不可用时继续走下面的套餐判断\n' +
      '        if (\\App\\Jdy2Billing\\CubeSystemQuota::allows($companyId)) {\n' +
      '            return;\n' +
      '        }\n',
  });

  // ---------------------------------------------------------------- datafactory-service ----------------------------------------------------------------
  const cardQuota = svc('datafactory-service', 'app/Services/Plan/DataFactoryCardQuotaService.php');
  patch({
    file: cardQuota,
    marker: 'jdy2-billing: card usage',
    anchor: '    public function usage(int $companyId): array\n    {\n',
    insert:
      '        // jdy2-billing: card usage —— 上限改读 billing 权益；null = billing 不可用，走下面的上游逻辑\n' +
      '        $jdy2Usage = \\App\\Jdy2Billing\\DataFactoryQuota::cardUsage($companyId);\n' +
      '        if ($jdy2Usage !== null) {\n' +
      '            return $jdy2Usage;\n' +
      '        }\n\n',
  });
  patch({
    file: cardQuota,
    marker: 'jdy2-billing: card quota',
    anchor: '        if ($companyId === null || $companyId <= 0) {\n            return;\n        }\n',
    insert:
      '\n        // jdy2-billing: card quota —— 先按 billing 权益判；billing 不可用时继续走下面的上游逻辑\n' +
      '        if (\\App\\Jdy2Billing\\DataFactoryQuota::allowsNewCard($companyId)) {\n' +
      '            return;\n' +
      '        }\n',
  });
  // 运行次数：所有运行记录都经 newRunRecord（手动排队、定时、重跑），在这里记一次；运行号做幂等键。被拦下的 failed 记录不算。
  patch({
    file: svc('datafactory-service', 'app/Services/DataFactory/FlowRunnerService.php'),
    marker: 'jdy2-billing: df_runs',
    anchor: "        $runNo = 'run_'.Str::lower(Str::random(24));\n",
    insert:
      '        \\App\\Jdy2Billing\\DataFactoryQuota::consumeRun($companyId, $flowId, $runNo, $initialStatus, $operatorUserId); // jdy2-billing: df_runs\n',
  });
  patch({
    file: svc('datafactory-service', 'app/Services/DataFactory/FlowScheduleService.php'),
    marker: 'jdy2-billing: df_min_schedule_minutes',
    anchor:
      "        $next = $this->computeNextRunAt($enabled, $preset !== '' ? $preset : null, $cron !== '' ? $cron : null, Carbon::now());",
    before: true,
    insert:
      '        \\App\\Jdy2Billing\\DataFactoryQuota::assertScheduleInterval($companyId, $enabled, $preset, $cron, $operatorUserId); // jdy2-billing: df_min_schedule_minutes\n\n',
  });
}
