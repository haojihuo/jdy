<?php

namespace App\Http\Middleware;

use App\Domain\Workflow\Runtime\ApprovalRuntimeSchema;
use App\Services\Tenant\TenantConnectionManager;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * jdy2 overlay 新增文件（FD8 修复 E03 P2-6）：首页「我发起的 / 我的已办 / 抄送我的」三个数字的真实条数。
 *
 * 问题：首页拿列表接口的 items.length 当总数，而上游列表每个接口最多 200 条（ApprovalRuntimeService::LIST_LIMIT），
 * 发起过 200 条以上的人首页永远显示 200。
 *
 * 做法：挂在 GET /api/v1/approval-runtime/tasks/mine/count 上（上游只数待办）。带 kind 参数时由这里直接 COUNT：
 *   kind=initiated  我发起的实例（全部状态）      ← 对应 instances/mine?status=all
 *   kind=done       我处理完的审批任务            ← 对应 tasks/mine?status=done&task_type=approve
 *   kind=cc         抄送给我的任务（全部状态）    ← 对应 tasks/mine?status=all&task_type=cc
 * 回 {count, kind}；前端只在回包带同一个 kind 时才用（老版本会忽略 kind 回待办数，前端据此退回旧算法）。
 * 不带 kind 原样交给上游。只读，不建表；system_ids 为空时按租户库里已有的审批表发现系统（和上游待办计数同一口径）。
 */
class Jdy2ApprovalKindCount
{
    private const KINDS = ['initiated', 'done', 'cc'];

    public function __construct(private readonly TenantConnectionManager $connections) {}

    public function handle(Request $request, Closure $next): Response
    {
        $kind = (string) $request->query('kind', '');
        if (! in_array($kind, self::KINDS, true) || ! config('tenant.enabled')) {
            return $next($request);
        }
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $userId = (int) $request->headers->get('X-User-Id', 0);
        if ($companyId <= 0 || $userId <= 0) {
            return response()->json(['code' => 'MISSING_CONTEXT', 'message' => 'company and user are required'], 422);
        }
        $systemIds = ApprovalRuntimeSchema::normalizeSystemIds($request->query('system_ids'), (int) $request->query('system_id', 0));

        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        try {
            $this->connections->configureMysql($companyId);
            if ($systemIds === []) {
                $systemIds = $this->discover($conn, $companyId);
            }
            $systemIds = \App\Support\Jdy2\SystemState::open($conn, $systemIds); // jdy2-close: kind count
            $count = 0;
            foreach ($systemIds as $sid) {
                $count += $this->countOne($conn, $sid, $userId, $kind);
            }
        } catch (Throwable $e) {
            Log::warning('jdy2.approval_kind_count.failed', ['company_id' => $companyId, 'kind' => $kind, 'error' => $e->getMessage()]);

            return response()->json(['code' => 'COUNT_FAILED', 'message' => 'count failed'], 503);
        } finally {
            DB::purge($conn);
        }

        return response()->json(['count' => $count, 'kind' => $kind]);
    }

    private function countOne(string $conn, int $systemId, int $userId, string $kind): int
    {
        if ($kind === 'initiated') {
            $t = ApprovalRuntimeSchema::instancesTable($systemId);

            return Schema::connection($conn)->hasTable($t)
                ? DB::connection($conn)->table($t)->where('initiator_id', $userId)->count()
                : 0;
        }
        $tasks = ApprovalRuntimeSchema::tasksTable($systemId);
        $instances = ApprovalRuntimeSchema::instancesTable($systemId);
        if (! Schema::connection($conn)->hasTable($tasks) || ! Schema::connection($conn)->hasTable($instances)) {
            return 0;
        }
        // 和列表一样联实例表（实例被清掉的孤儿任务列表里看不到，这里也不数）
        $q = DB::connection($conn)->table($tasks.' as t')
            ->join($instances.' as i', 'i.id', '=', 't.instance_id')
            ->where('t.assignee_id', $userId);
        if ($kind === 'done') {
            $q->where('t.task_type', 'approve')->where('t.status', 'done');
        } else {
            $q->where('t.task_type', 'cc');
        }

        return $q->count();
    }

    /** @return list<int> */
    private function discover(string $conn, int $companyId): array
    {
        $prefix = ApprovalRuntimeSchema::tablePrefix();
        $rows = DB::connection($conn)->select(
            'select TABLE_NAME as name from information_schema.TABLES where TABLE_SCHEMA = ? and TABLE_NAME like ?',
            [$this->connections->tenantMysqlDatabaseName($companyId), $prefix.'%_approval_instances']
        );
        $ids = [];
        $pattern = '/^'.preg_quote($prefix, '/').'(\d+)_approval_instances$/';
        foreach ($rows as $row) {
            if (preg_match($pattern, (string) ($row->name ?? ''), $m) === 1) {
                $ids[] = (int) $m[1];
            }
        }

        return $ids;
    }
}
