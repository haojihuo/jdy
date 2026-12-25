<?php

namespace App\Http\Controllers;

use App\Jdy2Automation\RecordEvents;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * jdy2 overlay 新增文件：docgen-service 取「哪些普通表单刚提交」。只认内部口令（RequireDocgenToken）。
 *
 * GET /api/v1/internal/docgen/record-events?company_id=24&sources=4:188,4:190&after_id=0&limit=200
 * settled_id：这个编号以前（含）的记录都已经落定，取数方取完以后可以把游标挪到这里。
 * sources 是「系统号:栏目号」。只回编号和时间，不回表单内容。now_ts 是这台机器的时间，取数方按它判断哪些记录已经稳定。
 */
class Jdy2RecordEventsController extends Controller
{
    public function index(Request $request, TenantConnectionManager $connections): JsonResponse
    {
        $v = Validator::make($request->query(), [
            'company_id' => 'required|integer|min:1',
            'sources' => ['required', 'string', 'max:20000', 'regex:/^\d+:\d+(,\d+:\d+)*$/'],
            'after_id' => 'sometimes|integer|min:0',
            'limit' => 'sometimes|integer|min:1|max:500',
        ]);
        if ($v->fails()) {
            return response()->json(['code' => 'VALIDATION_FAILED', 'message' => $v->errors()->first()], 422);
        }
        $companyId = (int) $request->query('company_id');
        $body = ['enabled' => RecordEvents::enabledFor($companyId), 'now_ts' => time(), 'items' => []];
        if (! $body['enabled']) {
            return response()->json($body);
        }
        $columns = [];
        foreach (explode(',', (string) $request->query('sources')) as $pair) {
            [$system, $column] = array_map('intval', explode(':', $pair));
            $columns[$system][$column] = $column;
        }

        $connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        try {
            $body['settled_id'] = self::settledId($conn);   // 先算它再取记录：它以前的都已经看得见了
            $body['items'] = DB::connection($conn)->table(RecordEvents::TABLE)
                ->where('id', '>', (int) $request->query('after_id', 0))
                ->where('event', RecordEvents::SUBMITTED)
                ->where(static function ($q) use ($columns): void {
                    foreach ($columns as $system => $ids) {
                        $q->orWhere(static fn ($w) => $w->where('system_id', $system)->whereIn('column_id', array_values($ids)));
                    }
                })
                ->orderBy('id')->limit((int) $request->query('limit', 200))
                ->get(['id', 'system_id', 'column_id', 'record_id', 'event', 'source', 'actor_id', 'occurred_ts', 'created_ts'])
                ->map(static fn (object $r): array => [
                    'id' => (int) $r->id, 'system_id' => (int) $r->system_id, 'column_id' => (int) $r->column_id,
                    'record_id' => (string) $r->record_id, 'event' => (string) $r->event, 'source' => (string) $r->source,
                    'actor_id' => (int) $r->actor_id, 'occurred_ts' => (int) $r->occurred_ts, 'created_ts' => (int) $r->created_ts,
                ])->all();
            if (random_int(1, 500) === 1) {
                RecordEvents::prune($conn, 5000);
            }
        } catch (QueryException $e) {
            // 表还没建：这家企业开了以后还没有人提交过
            if ((string) $e->getCode() !== '42S02') {
                throw $e;
            }
        } finally {
            DB::purge($conn);
        }

        return response()->json($body);
    }

    /**
     * 这个编号以前（含）的都已经落定：写进去超过一分钟，不会再冒出编号更小、提交得更晚的。
     * 取数方的游标可以直接挪到这里，不用等「自己要的那几张表单」有新记录。
     */
    private static function settledId(string $conn): int
    {
        $table = static fn () => DB::connection($conn)->table(RecordEvents::TABLE);
        $fresh = $table()->where('created_ts', '>', time() - 60)->min('id');

        // 只认看得见的最后一条，不能用「最早的新记录减一」：中间空着的编号可能是还没提交的
        return (int) $table()->when($fresh !== null, static fn ($q) => $q->where('id', '<', $fresh))->max('id');
    }
}
