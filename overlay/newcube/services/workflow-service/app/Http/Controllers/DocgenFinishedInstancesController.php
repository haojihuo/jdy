<?php

namespace App\Http\Controllers;

use App\Domain\Workflow\Runtime\ApprovalRuntimeSchema;
use App\Services\Tenant\TenantConnectionManager;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * jdy2 overlay 新增文件：单据生成（docgen-service）来问「最近有哪些审批流程结束了」。只读。
 *
 *  GET /api/v1/internal/docgen/finished-instances    Header X-Docgen-Internal-Token
 *      company_id   企业号
 *      system_id    系统号（实例表按系统分表）
 *      column_ids   栏目号，逗号隔开，最多 200 个
 *      statuses     approved,rejected 里的一个或两个
 *      lookback     往回看多少秒（1 ～ 691200）。用的是本服务自己的时钟和时区，调用方不用管两边的时区
 *      limit        一页多少条（1 ～ 500，缺省 200）
 *      after_updated_at / after_id    上一页最后一条的 updated_at 和 id（原样传回来），接着往后取
 *
 *  回：{ "now_ts": 1790000000, "items": [ { "id", "column_id", "form_instance_id", "form_definition_id",
 *        "status", "initiator_id", "finisher_id", "ended_ts", "updated_at" } ], "next": { "after_updated_at", "after_id" } | null }
 *      finisher_id = 流程最后是谁办的（平台用户号，最后一条办完的审批任务的办理人）；取不到是 0
 *
 * 依据（上游 ApprovalRuntimeEngine::finishInstance）：流程结束时同一条 UPDATE 里写 status、ended_at、updated_at，
 * 同一个实例可能被取到不止一次（调用方每轮都往回看一段；结束以后这一行要是又被改过，updated_at 也会变），
 * 调用方按「规则 + 实例号」记账，重复的不会再生成。查询走实例表已有的索引 (status, updated_at)。
 *
 * 只有 docgen-service 调（内部口令）；企业号是请求参数——调用方是受信的内部服务，
 * 它自己的企业隔离见 docgen-service 的 TriggerScanner（一家企业一家企业地问，结果只记在那家企业名下）。
 * 这里不建表（ApprovalRuntimeSchema::ensureAll 不调）：这个系统还没有发起过审批、表不在，就回空。
 */
class DocgenFinishedInstancesController extends Controller
{
    private const STATUSES = ['approved', 'rejected'];

    private const MAX_LOOKBACK = 691200; // 8 天

    public function __construct(private readonly TenantConnectionManager $connections) {}

    public function index(Request $request): JsonResponse
    {
        if (! config('tenant.enabled')) {
            return response()->json(['code' => 'TENANT_DISABLED', 'message' => 'tenant mode disabled for this service'], 503);
        }

        $companyId = (int) $request->query('company_id', 0);
        $systemId = (int) $request->query('system_id', 0);
        $lookback = (int) $request->query('lookback', 0);
        $limit = (int) $request->query('limit', 200);
        $columnIds = $this->intList((string) $request->query('column_ids', ''));
        $statuses = array_values(array_intersect(
            self::STATUSES,
            array_map('trim', explode(',', (string) $request->query('statuses', '')))
        ));
        if ($companyId <= 0 || $systemId <= 0 || $columnIds === [] || count($columnIds) > 200 || $statuses === []
            || $lookback < 1 || $lookback > self::MAX_LOOKBACK || $limit < 1 || $limit > 500) {
            return response()->json(['code' => 'INVALID', 'message' => 'company_id, system_id, column_ids, statuses, lookback are required'], 422);
        }
        $afterAt = trim((string) $request->query('after_updated_at', ''));
        $afterId = (int) $request->query('after_id', 0);
        if ($afterAt !== '' && (! preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $afterAt) || $afterId <= 0)) {
            return response()->json(['code' => 'INVALID', 'message' => 'after_updated_at / after_id are malformed'], 422);
        }

        $now = CarbonImmutable::now();
        $since = $now->subSeconds($lookback)->format('Y-m-d H:i:s');
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $table = ApprovalRuntimeSchema::instancesTable($systemId);

        try {
            $this->connections->configureMysql($companyId);
            if (! Schema::connection($conn)->hasTable($table)) {
                return response()->json(['now_ts' => $now->getTimestamp(), 'items' => [], 'next' => null]);
            }
            $query = DB::connection($conn)->table($table)
                ->whereIn('status', $statuses)
                ->where('updated_at', '>=', $since)
                ->whereIn('column_id', $columnIds);
            if ($afterAt !== '') {
                $query->where(function ($q) use ($afterAt, $afterId): void {
                    $q->where('updated_at', '>', $afterAt)
                        ->orWhere(fn ($q2) => $q2->where('updated_at', $afterAt)->where('id', '>', $afterId));
                });
            }
            $rows = $query->orderBy('updated_at')->orderBy('id')->limit($limit + 1)
                ->get(['id', 'column_id', 'form_instance_id', 'form_definition_id', 'status', 'initiator_id', 'ended_at', 'updated_at'])
                ->all();

            // 每个流程最后是谁办的：它名下最后一条办完的审批任务（同意 / 拒绝）的办理人。
            // 依据（上游 ApprovalRuntimeSchema::ensureTasks、ApprovalRuntimeEngine::act）：任务办完时写 status=done、action、completed_at；
            // 抄送（task_type=cc）、被取消和跳过的不算。发起人自动通过这类没有人点的，取不到就是 0。
            $finishers = [];
            $tasks = ApprovalRuntimeSchema::tasksTable($systemId);
            $ids = array_map(static fn ($r): int => (int) $r->id, array_slice($rows, 0, $limit));
            if ($ids !== [] && Schema::connection($conn)->hasTable($tasks)) {
                $done = DB::connection($conn)->table($tasks)
                    ->whereIn('instance_id', $ids)->where('task_type', 'approve')->where('status', 'done')
                    ->whereIn('action', ['approve', 'reject'])
                    ->orderBy('completed_at')->orderBy('id')
                    ->get(['instance_id', 'assignee_id']);
                foreach ($done as $task) {
                    $finishers[(int) $task->instance_id] = (int) $task->assignee_id; // 后面的盖前面的，留下最后一条
                }
            }
        } catch (Throwable $e) {
            // 企业库不存在（企业没开通完）、连不上：按「问不到」回，调用方下一轮再问
            return response()->json(['code' => 'QUERY_FAILED', 'message' => 'query failed'], 503);
        } finally {
            DB::purge($conn);
        }

        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $timezone = (string) config('app.timezone', 'UTC');
        $items = [];
        foreach ($rows as $row) {
            // 库里的时间是本服务按自己的时区写进去的字符串，照同一个时区读回来才是对的时刻
            $ended = (string) ($row->ended_at ?? '') !== '' ? (string) $row->ended_at : (string) $row->updated_at;
            try {
                $endedTs = CarbonImmutable::parse($ended, $timezone)->getTimestamp();
            } catch (Throwable) {
                $endedTs = $now->getTimestamp();
            }
            $items[] = [
                'id' => (int) $row->id,
                'column_id' => (int) $row->column_id,
                'form_instance_id' => (string) $row->form_instance_id,
                'form_definition_id' => $row->form_definition_id !== null ? (int) $row->form_definition_id : null,
                'status' => (string) $row->status,
                'initiator_id' => (int) $row->initiator_id,
                'finisher_id' => $finishers[(int) $row->id] ?? 0,
                'ended_ts' => $endedTs,
                'updated_at' => (string) $row->updated_at,
            ];
        }
        $last = $items === [] ? null : $items[count($items) - 1];

        return response()->json([
            'now_ts' => $now->getTimestamp(),
            'items' => $items,
            'next' => $more && $last !== null ? ['after_updated_at' => $last['updated_at'], 'after_id' => $last['id']] : null,
        ]);
    }

    /** @return list<int> */
    private function intList(string $raw): array
    {
        $out = [];
        foreach (explode(',', $raw) as $part) {
            $part = trim($part);
            if ($part !== '' && ctype_digit($part) && (int) $part > 0) {
                $out[(int) $part] = (int) $part;
            }
        }

        return array_values($out);
    }
}
