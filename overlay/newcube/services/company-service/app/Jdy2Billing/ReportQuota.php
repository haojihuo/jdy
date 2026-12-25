<?php

namespace App\Jdy2Billing;

use App\Services\Tenant\TenantConnectionManager;
use App\Services\Tenant\TenantMysqlMigrationService;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * jdy2 overlay 新增文件（应用商店用量自检）：报表张数（计量项 max_reports）。
 *
 * 一张报表 = 一个还在用的仪表盘 / 聚合表栏目，而且设计过内容（第一次保存定义时才算占用）。
 * 已有的报表照常打开、修改、发布；只拦「第一次保存」和「从回收站恢复」。应用商店安装、AI 搭系统走的是同一个保存接口，一样会拦。
 * 与 installer-service 的 UsageCheck::reports() 同口径。
 */
final class ReportQuota
{
    private const TABLES = ['dashboard' => 'dashboard_definitions', 'aggregate' => 'aggregate_definitions'];

    /** 放得下才往下走；放不下抛 BillingDenied。数不出来或 billing 不可用时放行（契约 D11） */
    public static function guard(int $companyId, int $systemId, int $columnId, int $userId, Closure $next): Response
    {
        $limit = BillingGate::effectiveLimit($companyId, 'max_reports');
        if ($limit === null || $limit < 0) {
            return $next();
        }
        // 企业级的库锁（默认连接，多台机器共用）：两个人同时各建一张，不会一起挤过上限
        $lock = 'jdy2:reports:'.$companyId;
        $db = DB::connection();
        $mysql = $db->getDriverName() === 'mysql';
        if ($mysql && (int) ($db->selectOne('SELECT GET_LOCK(?, 10) AS ok', [$lock])->ok ?? 0) !== 1) {
            return response()->json(['code' => 'REPORT_BUSY', 'message' => '有人正在新建报表，请稍后再试'], 409);
        }
        try {
            try {
                app(TenantMysqlMigrationService::class)->ensureSchema($companyId);
                $isNew = self::isNew($systemId, $columnId);
                $count = $isNew ? self::count() : 0;
            } catch (Throwable $e) {
                Log::warning('jdy2_billing.report_count_failed', ['company_id' => $companyId, 'error' => mb_substr($e->getMessage(), 0, 200)]);
                $isNew = false;
                $count = 0;
            }
            if ($isNew) {
                BillingGate::stock($companyId, 'max_reports', $count, 1, $userId);
            }

            return $next();
        } finally {
            if ($mysql) {
                $db->select('SELECT RELEASE_LOCK(?)', [$lock]);
            }
        }
    }

    /** 这次会不会多占一张：栏目是仪表盘 / 聚合表，而且现在没算在内 */
    private static function isNew(int $systemId, int $columnId): bool
    {
        $c = self::db()->table('system_columns')->where('id', $columnId)->where('system_app_id', $systemId)->first(['node_type', 'deleted_at']);
        $table = self::TABLES[$c->node_type ?? ''] ?? null;
        if ($table === null) {
            return false; // 栏目不对，控制器自己会报
        }

        return $c->deleted_at !== null || ! self::db()->table($table)->where('column_id', $columnId)->where('system_app_id', $systemId)->exists();
    }

    public static function count(): int
    {
        $n = 0;
        foreach (self::TABLES as $type => $table) {
            $n += (int) self::db()->table('system_columns as c')->join($table.' as d', function ($j): void {
                $j->on('d.column_id', '=', 'c.id')->on('d.system_app_id', '=', 'c.system_app_id');
            })->whereNull('c.deleted_at')->where('c.node_type', $type)->distinct()->count('c.id');
        }

        return $n;
    }

    private static function db()
    {
        return DB::connection(TenantConnectionManager::MYSQL_CONNECTION);
    }
}
