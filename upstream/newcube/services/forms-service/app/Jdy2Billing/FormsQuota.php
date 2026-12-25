<?php

namespace App\Jdy2Billing;

use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * jdy2 overlay 新增文件（套餐钱包 C 包）：forms-service 的两个计量项（契约 §3）。
 *   - max_records（STOCK）：企业全部系统的表单记录数；
 *   - max_forms_per_system（CAP）：单个系统里的表单数。
 *
 * 记录数口径：租户库里所有 *form_instances_index 表的行数之和（主单一行一条，子表行不算）。
 * 每次都数一遍太贵（每个系统一张表），所以「计数异步汇总」（契约 09 §3）：汇总值缓存 5 分钟，
 * 期间每放行一条就在缓存上 +1；误差只有缓存期内的删除，偏严一点点，可以接受。
 */
final class FormsQuota
{
    private const RECORD_CACHE_SECONDS = 300;

    /** true / 抛 BillingDenied / null（null 时放行：上游没有记录数限制，单条记录属于契约 D11 的小额即时操作） */
    public static function checkNewRecord(int $companyId, int $userId = 0): ?bool
    {
        $limit = BillingGate::effectiveLimit($companyId, 'max_records');
        if ($limit === null) {
            return null;
        }
        if ($limit < 0) {
            return true;
        }
        $current = self::recordCount($companyId);
        if ($current === null) {
            return null; // 数不出来：不拦
        }
        $ok = BillingGate::stock($companyId, 'max_records', $current, 1, $userId);
        if ($ok === true) {
            try {
                Cache::increment(self::recordKey($companyId));
            } catch (Throwable) {
            }
        }

        return $ok;
    }

    /**
     * 新建表单（这个系统里还没有这个 column 的定义）时检查单系统表单数；保存已有表单的新版本不检查。
     */
    public static function checkNewForm(int $companyId, int $systemId, int $columnId, int $userId = 0): ?bool
    {
        if ($systemId <= 0 || $columnId <= 0) {
            return null;
        }
        $limit = BillingGate::effectiveLimit($companyId, 'max_forms_per_system');
        if ($limit === null) {
            return null;
        }
        if ($limit < 0) {
            return true;
        }
        $state = self::formState($companyId, $systemId, $columnId);
        if ($state === null) {
            return null;
        }
        if ($state['exists']) {
            return true;
        }

        // CAP：值 = 建完之后这个系统里的表单数
        return BillingGate::cap($companyId, 'max_forms_per_system', $state['count'] + 1, $userId);
    }

    /** 记录数（带缓存）。数不出来返回 null。 */
    public static function recordCount(int $companyId): ?int
    {
        $key = self::recordKey($companyId);
        try {
            $cached = Cache::get($key);
            if (is_numeric($cached)) {
                return (int) $cached;
            }
        } catch (Throwable) {
        }
        $n = self::countRecordsNow($companyId);
        if ($n !== null) {
            try {
                Cache::put($key, $n, self::RECORD_CACHE_SECONDS);
            } catch (Throwable) {
            }
        }

        return $n;
    }

    /** 实数一遍（每晚上报存量也用这个）。 */
    public static function countRecordsNow(int $companyId): ?int
    {
        $tm = app(TenantConnectionManager::class);
        $db = $tm->tenantMysqlDatabaseName($companyId);
        try {
            $tables = DB::connection((string) config('tenant.mysql_template_connection', 'mysql'))
                ->table('information_schema.TABLES')
                ->where('TABLE_SCHEMA', $db)
                ->where('TABLE_NAME', 'like', '%form\_instances\_index')
                ->pluck('TABLE_NAME')
                ->all();
            $total = 0;
            if ($tables !== []) {
                $tm->configureMysql($companyId);
                $gone = array_keys(\App\Support\Jdy2\SystemState::shut(TenantConnectionManager::MYSQL_CONNECTION), 'gone', true); // jdy2-close: gone systems
                $conn = DB::connection(TenantConnectionManager::MYSQL_CONNECTION);
                foreach ($tables as $t) {
                    $t = (string) $t;
                    if (preg_match('/^[A-Za-z0-9_]+$/', $t) !== 1) {
                        continue;
                    }
                    $total += (int) $conn->table($t)->when($gone !== [], static fn ($q) => $q->whereNotIn('system_id', $gone))->count();
                }
            }

            return $total;
        } catch (Throwable $e) {
            Log::warning('jdy2_billing.record_count_failed', ['company_id' => $companyId, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * @return array{exists: bool, count: int}|null
     */
    private static function formState(int $companyId, int $systemId, int $columnId): ?array
    {
        try {
            app(TenantConnectionManager::class)->configureMysql($companyId);
            $conn = DB::connection(TenantConnectionManager::MYSQL_CONNECTION);
            $table = app(AppObjectNames::class)->formDefinitions($systemId);
            if (! $conn->getSchemaBuilder()->hasTable($table)) {
                return ['exists' => false, 'count' => 0];
            }
            $exists = $conn->table($table)->where('system_id', $systemId)->where('column_id', $columnId)->exists();
            $count = (int) $conn->table($table)->where('system_id', $systemId)->distinct()->count('column_id');

            return ['exists' => $exists, 'count' => $count];
        } catch (Throwable $e) {
            Log::warning('jdy2_billing.form_count_failed', ['company_id' => $companyId, 'system_id' => $systemId, 'error' => $e->getMessage()]);

            return null;
        } finally {
            DB::purge(TenantConnectionManager::MYSQL_CONNECTION);
        }
    }

    private static function recordKey(int $companyId): string
    {
        return 'jdy2_billing:records:'.$companyId;
    }
}
