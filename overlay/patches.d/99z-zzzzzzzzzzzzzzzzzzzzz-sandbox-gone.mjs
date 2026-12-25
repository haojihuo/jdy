/**
 * 分文件补丁 · 已拆的沙箱不再被重新建库（2026-12-25）
 *   services/company-service/app/Domain/Companies/ProvisionDatabaseService.php   5 处：开头挡、刷新「还在建」的时间、收尾再查
 *   services/company-service/app/Services/Tenant/TenantMysqlMigrationService.php   1 处：库不存在时 migrate --force 会自己建库，也要挡
 * 判定在 app/Support/Jdy2/Sandbox/SandboxCompanies.php（overlay 直接复制）。跑几遍结果一样。
 */
const FILE = 'services/company-service/app/Domain/Companies/ProvisionDatabaseService.php';
const OPS = [
  [
    "use App\\Support\\Jdy2\\Sandbox\\SandboxCompanies;",
    "use Illuminate\\Contracts\\Cache\\LockTimeoutException;\n",
    "use App\\Support\\Jdy2\\Sandbox\\SandboxCompanies;\n",
    true
  ],
  [
    "// jdy2：已拆（或正在拆）的沙箱一律不建库。放在拿到锁之后现查，定时重试、开通接口都走这里。",
    "            if ($company->provision_status === 'ready') {\n",
    "            // jdy2：已拆（或正在拆）的沙箱一律不建库。放在拿到锁之后现查，定时重试、开通接口都走这里。\n            if ($this->sandboxGone($company)) {\n                return $this->sandboxGoneResult($companyId, $dbNames);\n            }\n\n",
    true
  ],
  [
    "// jdy2：重试时状态本来就是 creating，上面没有改动就不会更新时间；拆沙箱靠这个时间判断「还在建」",
    "\n            $this->createMysqlDatabaseIfNotExists($dbNames['mysql_database']);\n",
    "            // jdy2：重试时状态本来就是 creating，上面没有改动就不会更新时间；拆沙箱靠这个时间判断「还在建」\n            $company->touch();\n",
    true
  ],
  [
    "// jdy2：建得太久、锁已过期时，可能中途被拆。收尾前再查一次，不能把已拆的标成 ready。",
    "\n            $company->forceFill([\n                'provision_status' => 'ready',\n",
    "\n            // jdy2：建得太久、锁已过期时，可能中途被拆。收尾前再查一次，不能把已拆的标成 ready。\n            if ($this->sandboxGone($company)) {\n                Log::error('jdy2.sandbox.rebuilt_after_destroy', ['company_id' => $companyId, 'mysql_database' => $dbNames['mysql_database']]);\n                Company::query()->where('id', $companyId)->update(['status' => 'cancelled', 'provision_status' => 'failed', 'provision_error' => 'jdy2 sandbox destroyed']);\n\n                return $this->sandboxGoneResult($companyId, $dbNames);\n            }\n",
    true
  ],
  [
    "* jdy2：是不是已拆 / 正在拆的沙箱。",
    "    }\n\n    /**\n     * 统一计算租户数据库名。\n",
    "    }\n\n    /**\n     * jdy2：是不是已拆 / 正在拆的沙箱。\n     * 登记表读不到时不能挡住真企业开通：只有编码是沙箱前缀的才按「已拆」处理，其余照常建，并告警。\n     */\n    private function sandboxGone(Company $company): bool\n    {\n        $gone = SandboxCompanies::isGone((int) $company->id);\n        if ($gone === null) {\n            $gone = str_starts_with((string) $company->code, SandboxCompanies::CODE_PREFIX);\n            Log::warning('jdy2.sandbox.registry_unreadable', ['company_id' => (int) $company->id, 'refused' => $gone]);\n        }\n\n        return $gone;\n    }\n\n    /** @param array{mysql_database: string, mongodb_database: string} $dbNames */\n    private function sandboxGoneResult(int $companyId, array $dbNames): array\n    {\n        return [\n            'status' => 'failed',\n            'http_status' => 409,\n            'message' => 'sandbox company has been destroyed',\n            'company_id' => $companyId,\n            'mysql_database' => $dbNames['mysql_database'],\n            'mongodb_database' => $dbNames['mongodb_database'],\n            'error' => 'jdy2 sandbox destroyed',\n        ];\n",
    true
  ]
];

const SCHEMA = 'services/company-service/app/Services/Tenant/TenantMysqlMigrationService.php';
const SCHEMA_OP = [
  "SandboxCompanies::assertBuildable($companyId);",
  "        Artisan::call('migrate', [\n",
  "        // jdy2：库不存在时 migrate --force 会自己建库，所以已拆（或正在拆）的沙箱在这里也要挡\n        \\App\\Support\\Jdy2\\Sandbox\\SandboxCompanies::assertBuildable($companyId);\n\n",
  true
];

export default function sandboxGone({ newcube, path, patch }) {
  if (!newcube) return;
  for (const [marker, anchor, insert, before] of OPS) patch({ file: path.join(newcube, FILE), marker, anchor, insert, before });
  const [marker, anchor, insert, before] = SCHEMA_OP;
  patch({ file: path.join(newcube, SCHEMA), marker, anchor, insert, before });
}
