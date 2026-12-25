<?php

namespace App\Domain\Companies;

use App\Domain\Menus\MenuEnableService;
use App\Domain\Org\OrgProvisionService;
use App\Models\Company;
use App\Services\Tenant\TenantMysqlMigrationService;
use App\Support\Jdy2\Sandbox\SandboxCompanies;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProvisionDatabaseService
{
    public function __construct(
        private readonly TenantMysqlMigrationService $tenantMysqlMigrationService,
        private readonly OrgProvisionService $orgProvisionService,
        private readonly MenuEnableService $menuEnableService
    ) {}

    /**
     * 为指定公司同步准备租户库（MySQL + MongoDB）。
     *
     * 说明：
     * - 该方法是幂等的：ready 状态重复调用会直接返回 ready。
     * - 该方法带公司级互斥锁，避免同公司并发重复建库。
     *
     * @return array{
     *   status: 'ready'|'creating'|'failed',
     *   http_status: int,
     *   message: string,
     *   company_id: int,
     *   mysql_database: string,
     *   mongodb_database: string,
     *   error?: string
     * }
     */
    public function provision(Company $company): array
    {
        $companyId = (int) $company->id;
        $dbNames = $this->tenantDatabaseNames($companyId);
        $lockKey = "tenant:provision:{$companyId}";
        $lockTtl = max(5, (int) config('tenant.lock_ttl', 60));

        $lock = Cache::lock($lockKey, $lockTtl);

        try {
            // block(0) 代表不等待，抢不到锁就立即返回 creating（避免请求长时间阻塞）。
            $lock->block(0);
        } catch (LockTimeoutException) {
            $fresh = $company->fresh();
            $status = $fresh?->provision_status ?? 'creating';

            return [
                'status' => $status === 'ready' ? 'ready' : 'creating',
                'http_status' => $status === 'ready' ? 200 : 202,
                'message' => $status === 'ready'
                    ? 'tenant database is already ready'
                    : 'tenant database is creating by another request',
                'company_id' => $companyId,
                'mysql_database' => $dbNames['mysql_database'],
                'mongodb_database' => $dbNames['mongodb_database'],
            ];
        }

        $startedAt = microtime(true);

        try {
            // 重新读取最新状态，避免拿到旧快照。
            $company = $company->fresh() ?? $company;

            // jdy2：已拆（或正在拆）的沙箱一律不建库。放在拿到锁之后现查，定时重试、开通接口都走这里。
            if ($this->sandboxGone($company)) {
                return $this->sandboxGoneResult($companyId, $dbNames);
            }

            if ($company->provision_status === 'ready') {
                $this->tenantMysqlMigrationService->ensureSchema($companyId);
                $this->orgProvisionService->seedIfMissing($company);
                $this->menuEnableService->seedIfNeeded($company);

                return [
                    'status' => 'ready',
                    'http_status' => 200,
                    'message' => 'tenant database is already ready',
                    'company_id' => $companyId,
                    'mysql_database' => (string) ($company->mysql_database ?: $dbNames['mysql_database']),
                    'mongodb_database' => (string) ($company->mongodb_database ?: $dbNames['mongodb_database']),
                ];
            }

            // 标记 creating，表示流程已开始。
            $company->forceFill([
                'provision_status' => 'creating',
                'mysql_database' => $dbNames['mysql_database'],
                'mongodb_database' => $dbNames['mongodb_database'],
                'provision_error' => null,
            ])->save();
            // jdy2：重试时状态本来就是 creating，上面没有改动就不会更新时间；拆沙箱靠这个时间判断「还在建」
            $company->touch();

            $this->createMysqlDatabaseIfNotExists($dbNames['mysql_database']);
            $this->tenantMysqlMigrationService->ensureSchema($companyId);
            $this->orgProvisionService->seedIfNeeded($company);
            $this->menuEnableService->seedIfNeeded($company);
            $this->createMongoDatabaseIfNotExists($dbNames['mongodb_database']);

            // jdy2：建得太久、锁已过期时，可能中途被拆。收尾前再查一次，不能把已拆的标成 ready。
            if ($this->sandboxGone($company)) {
                Log::error('jdy2.sandbox.rebuilt_after_destroy', ['company_id' => $companyId, 'mysql_database' => $dbNames['mysql_database']]);
                Company::query()->where('id', $companyId)->update(['status' => 'cancelled', 'provision_status' => 'failed', 'provision_error' => 'jdy2 sandbox destroyed']);

                return $this->sandboxGoneResult($companyId, $dbNames);
            }

            $company->forceFill([
                'provision_status' => 'ready',
                'mysql_database' => $dbNames['mysql_database'],
                'mongodb_database' => $dbNames['mongodb_database'],
                'provision_error' => null,
                'provisioned_at' => now(),
            ])->save();

            Log::info('tenant.provision.success', [
                'company_id' => $companyId,
                'mysql_database' => $dbNames['mysql_database'],
                'mongodb_database' => $dbNames['mongodb_database'],
                'duration_ms' => (int) ((microtime(true) - $startedAt) * 1000),
            ]);

            return [
                'status' => 'ready',
                'http_status' => 200,
                'message' => 'tenant database is ready',
                'company_id' => $companyId,
                'mysql_database' => $dbNames['mysql_database'],
                'mongodb_database' => $dbNames['mongodb_database'],
            ];
        } catch (\Throwable $e) {
            // 失败状态必须落库，便于后续人工排障与重试策略判断。
            $company->forceFill([
                'provision_status' => 'failed',
                'mysql_database' => $dbNames['mysql_database'],
                'mongodb_database' => $dbNames['mongodb_database'],
                'provision_error' => $e->getMessage(),
            ])->save();

            Log::warning('tenant.provision.failed', [
                'company_id' => $companyId,
                'mysql_database' => $dbNames['mysql_database'],
                'mongodb_database' => $dbNames['mongodb_database'],
                'error' => $e->getMessage(),
                'duration_ms' => (int) ((microtime(true) - $startedAt) * 1000),
            ]);

            return [
                'status' => 'failed',
                'http_status' => 409,
                'message' => 'tenant database create failed',
                'company_id' => $companyId,
                'mysql_database' => $dbNames['mysql_database'],
                'mongodb_database' => $dbNames['mongodb_database'],
                'error' => $e->getMessage(),
            ];
        } finally {
            // 无论成功失败都释放锁，避免后续请求被长期阻塞。
            optional($lock)->release();
        }
    }

    /**
     * jdy2：是不是已拆 / 正在拆的沙箱。
     * 登记表读不到时不能挡住真企业开通：只有编码是沙箱前缀的才按「已拆」处理，其余照常建，并告警。
     */
    private function sandboxGone(Company $company): bool
    {
        $gone = SandboxCompanies::isGone((int) $company->id);
        if ($gone === null) {
            $gone = str_starts_with((string) $company->code, SandboxCompanies::CODE_PREFIX);
            Log::warning('jdy2.sandbox.registry_unreadable', ['company_id' => (int) $company->id, 'refused' => $gone]);
        }

        return $gone;
    }

    /** @param array{mysql_database: string, mongodb_database: string} $dbNames */
    private function sandboxGoneResult(int $companyId, array $dbNames): array
    {
        return [
            'status' => 'failed',
            'http_status' => 409,
            'message' => 'sandbox company has been destroyed',
            'company_id' => $companyId,
            'mysql_database' => $dbNames['mysql_database'],
            'mongodb_database' => $dbNames['mongodb_database'],
            'error' => 'jdy2 sandbox destroyed',
        ];
    }

    /**
     * 统一计算租户数据库名。
     *
     * @return array{mysql_database: string, mongodb_database: string}
     */
    private function tenantDatabaseNames(int $companyId): array
    {
        $prefix = (string) config('tenant.db_prefix', 'company_');
        $dbName = $prefix.$companyId;

        return [
            'mysql_database' => $dbName,
            'mongodb_database' => $dbName,
        ];
    }

    /**
     * MySQL 建库（幂等）。
     * 使用 CREATE DATABASE IF NOT EXISTS，避免重复调用报错。
     */
    private function createMysqlDatabaseIfNotExists(string $databaseName): void
    {
        $templateConnection = (string) config('tenant.mysql_template_connection', 'mysql');

        // 库名来源受控（前缀+数字 id），但仍进行简单转义防御。
        $safeName = str_replace('`', '``', $databaseName);

        DB::connection($templateConnection)->statement(
            "CREATE DATABASE IF NOT EXISTS `{$safeName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
        );
    }

    /**
     * Mongo 建库（幂等）。
     *
     * MongoDB 本身没有显式 CREATE DATABASE 语句，通常在首次写入时创建库。
     * 这里通过向 __tenant_init 写入探针文档来触发建库，并保持该文档存在，
     * 用于后续判断库是否已存在。
     */
    private function createMongoDatabaseIfNotExists(string $databaseName): void
    {
        if (! (bool) config('tenant.mongodb_enabled', true)) {
            return;
        }

        $manager = $this->buildMongoManager();

        if ($this->mongoDatabaseExists($manager, $databaseName)) {
            return;
        }

        $bulkClass = 'MongoDB\\Driver\\BulkWrite';
        $bulk = new $bulkClass();
        $bulk->insert([
            '_id' => 'tenant_init',
            'created_at' => now()->toDateTimeString(),
            'note' => 'tenant bootstrap marker',
        ]);

        $writeConcernClass = 'MongoDB\\Driver\\WriteConcern';
        $writeConcern = new $writeConcernClass($writeConcernClass::MAJORITY, 5000);

        $namespace = $databaseName.'.__tenant_init';
        // executeBulkWrite 第三个参数要求为 options 数组，而不是直接传 WriteConcern 对象。
        // 这里按驱动规范通过 ['writeConcern' => ...] 传入，确保在不同扩展版本下兼容。
        $manager->executeBulkWrite($namespace, $bulk, ['writeConcern' => $writeConcern]);
    }

    /**
     * 通过 listDatabases 判断目标库是否存在。
     */
    private function mongoDatabaseExists(object $manager, string $databaseName): bool
    {
        $commandClass = 'MongoDB\\Driver\\Command';
        $cursor = $manager->executeCommand('admin', new $commandClass([
            'listDatabases' => 1,
            'nameOnly' => true,
            'filter' => ['name' => $databaseName],
        ]));

        $result = current($cursor->toArray());
        $databases = $result->databases ?? [];

        return is_array($databases) && count($databases) > 0;
    }

    /**
     * 构造 MongoDB 驱动 Manager。
     * 使用 DSN 形式便于后续迁移到外部配置中心。
     */
    private function buildMongoManager(): object
    {
        $cfg = (array) config('tenant.mongodb', []);

        $host = (string) ($cfg['host'] ?? '127.0.0.1');
        $port = (int) ($cfg['port'] ?? 27017);
        $username = (string) ($cfg['username'] ?? '');
        $password = (string) ($cfg['password'] ?? '');
        $authDb = (string) ($cfg['auth_db'] ?? 'admin');

        if (! class_exists('MongoDB\\Driver\\Manager')) {
            throw new \RuntimeException('mongodb extension is not installed');
        }

        if ($username !== '' && $password !== '') {
            $dsn = sprintf(
                'mongodb://%s:%s@%s:%d/?authSource=%s',
                rawurlencode($username),
                rawurlencode($password),
                $host,
                $port,
                rawurlencode($authDb)
            );
        } else {
            $dsn = sprintf('mongodb://%s:%d/', $host, $port);
        }

        $managerClass = 'MongoDB\\Driver\\Manager';

        return new $managerClass($dsn);
    }
}

