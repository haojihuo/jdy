<?php

namespace App\Http\Middleware;

use App\Models\Tenant\SystemColumn;
use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（P4 系统搭建权限）：/system-apps/{系统}/columns/{栏目}/… 的写操作，栏目必须真属于路径里的系统。
 *
 * 上游 SystemColumnService::lockForUpdate / restore 只按栏目编号查，没有比对 system_app_id。没开应用分表时所有系统的栏目
 * 在同一张表里，路径写 A、编号写 B 的栏目，就能改名、移动、删除、恢复 B 的栏目，网关按路径核对范围也拦不住。
 * 这里只比对归属，不看是谁；AI 发布、应用安装等内部调用路径和栏目本来就一致，不受影响。
 */
class Jdy2ColumnOwnerGuard
{
    public function __construct(
        private readonly TenantConnectionManager $connections,
        private readonly AppObjectNames $names,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $companyId = (int) $request->header('X-Company-Id', 0);
        $systemId = (int) $request->route('systemAppId');
        $columnId = (int) ($request->route('id') ?? $request->route('columnId'));
        if ($request->isMethodSafe() || $this->names->appDbEnabled() || $companyId <= 0 || $systemId <= 0 || $columnId <= 0) {
            return $next($request);
        }

        try {
            $this->connections->configureMysql($companyId);
            $conn = TenantConnectionManager::MYSQL_CONNECTION;
            $table = (new SystemColumn)->getTable();
            // 含已删除的：恢复栏目时也要核对
            $owner = Schema::connection($conn)->hasTable($table)
                ? DB::connection($conn)->table($table)->where('id', $columnId)->value('system_app_id')
                : null;
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => '暂时无法核对栏目归属，请稍后重试'], 503);
        }
        if ($owner !== null && (int) $owner !== $systemId) {
            return response()->json(['message' => 'column not found'], 404);
        }

        return $next($request); // 栏目不存在：由控制器照原样回 404
    }
}
