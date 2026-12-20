<?php

namespace App\Http\Controllers;

use App\Models\Task;
use App\Support\InstallerException;
use App\Tasks\Dispatcher;
use App\Tasks\TaskRegistry;
use App\Tasks\TaskRunner;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * 安装器任务接口（只给 partner-service 调）。建任务只入表，真正执行在 installer:work，所以接口永远很快返回；
 * 调用方轮询 GET tasks/{id}?after_seq= 取增量日志。
 * W1：入表后立即在后台拉起该通道的 worker（Dispatcher），不等下一分钟的 cron；cron 只兜底。
 */
class TaskController
{
    public function __construct(private readonly TaskRegistry $registry, private readonly TaskRunner $runner, private readonly Dispatcher $dispatcher) {}

    public function store(Request $request): JsonResponse
    {
        $v = $request->validate([
            'kind' => ['required', 'string', Rule::in($this->registry->kinds())],
            'idempotency_key' => ['required', 'string', 'max:128'],
            'payload' => ['required', 'array'],
            'run_now' => ['sometimes', 'boolean'],
        ]);
        // 幂等：同一个 key 重放直接返回原任务（不管当时的 payload）；调用方用 "kind:业务号:序号" 作 key
        $existing = Task::query()->where('idempotency_key', $v['idempotency_key'])->first();
        if ($existing) {
            return $this->ok($this->detail($existing, 0) + ['replayed' => true]);
        }
        if ($this->registry->handler($v['kind']) instanceof \App\Market\Tasks\MarketHandler) { // 市场任务只走 /market/tasks（MI，总控批准）
            throw new InstallerException('VALIDATION_FAILED', '市场任务请走 market/tasks', 422);
        }
        $payload = $this->registry->handler($v['kind'])->validate($v['payload']);

        try {
            $task = DB::transaction(fn () => Task::query()->create([
                'kind' => $v['kind'],
                'lane' => $this->registry->lane($v['kind']),
                'lock_company_id' => $this->registry->writeCompanyId($v['kind'], $payload),
                'status' => 'PENDING',
                'idempotency_key' => $v['idempotency_key'],
                'company_id' => (int) ($payload['origin_company_id'] ?? 0),
                'sandbox_company_id' => (int) ($payload['sandbox_company_id'] ?? 0),
                'delegation_id' => (int) ($payload['delegation_id'] ?? $request->input('delegation_id', 0)),
                'payload' => $payload,
                'requested_by' => mb_substr((string) $request->headers->get('X-Service-Name', ''), 0, 64) ?: null,
            ]));
        } catch (QueryException) {
            // 并发重放撞唯一键：返回先到的那条
            $task = Task::query()->where('idempotency_key', $v['idempotency_key'])->firstOrFail();

            return $this->ok($this->detail($task, 0) + ['replayed' => true]);
        }

        // 只读任务（提交审核时的差异计算）：调用方要同步拿结果，就在本请求里执行，不等 cron worker
        if (($v['run_now'] ?? false) && in_array($task->kind, TaskRunner::RUN_NOW_KINDS, true) && $this->runner->claim($task, 'http')) {
            $this->runner->run($task);
        } elseif ($task->refresh()->status === 'PENDING') {
            $this->dispatcher->kick((string) $task->lane);
        }

        return $this->ok($this->detail($task->refresh(), 0) + ['replayed' => false], 201);
    }

    public function index(Request $request): JsonResponse
    {
        $q = Task::query()->orderByDesc('id');
        foreach (['delegation_id', 'company_id', 'sandbox_company_id'] as $k) {
            if ($request->filled($k)) {
                $q->where($k, (int) $request->query($k));
            }
        }
        foreach (['kind', 'lane', 'status'] as $k) {
            if ($request->filled($k)) {
                $q->where($k, (string) $request->query($k));
            }
        }
        $limit = max(1, min(100, (int) $request->query('limit', 20)));

        return $this->ok(['items' => $q->limit($limit)->get()->map(fn (Task $t) => $t->brief())->all()]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $task = Task::query()->find($id);
        if (! $task) {
            throw new InstallerException('NOT_FOUND', '任务不存在', 404);
        }

        return $this->ok($this->detail($task, max(0, (int) $request->query('after_seq', 0))));
    }

    public function cancel(int $id): JsonResponse
    {
        $done = DB::transaction(function () use ($id) {
            $t = Task::query()->lockForUpdate()->find($id);
            if (! $t) {
                throw new InstallerException('NOT_FOUND', '任务不存在', 404);
            }
            if ($t->status !== 'PENDING') {
                // 执行中的发布不能中途取消（取消 = 半合并），只能等结束后回滚
                throw new InstallerException('STATE_CONFLICT', '只有排队中的任务能取消', 409, ['state' => $t->status, 'allowed' => ['PENDING']]);
            }
            $t->forceFill(['status' => 'CANCELLED', 'finished_at' => now()])->save();

            return $t;
        });

        return $this->ok($done->brief());
    }

    /** 读取任务产生的逻辑包（审核页的差异明细由 partner-service 落库，这里只供排查） */
    public function artifact(int $id, string $name): JsonResponse
    {
        $task = Task::query()->find($id);
        $ref = $task?->result[$name] ?? null;
        if (! is_array($ref) || empty($ref['path'])) {
            throw new InstallerException('NOT_FOUND', '产物不存在', 404);
        }
        $pkg = app(\App\Tenant\PackageStore::class)->load((string) $ref['path'], (string) ($ref['hash'] ?? ''));

        return $this->ok($pkg->toArray());
    }

    private function detail(Task $t, int $afterSeq): array
    {
        $logs = DB::table('installer_task_logs')->where('task_id', $t->id)->where('seq', '>', $afterSeq)->orderBy('seq')->limit(500)->get()
            ->map(fn ($l) => ['seq' => (int) $l->seq, 'level' => $l->level, 'step' => $l->step, 'msg' => $l->msg, 'at' => (string) $l->created_at])->all();

        return $t->brief() + [
            'logs' => $logs,
            'next_seq' => $logs === [] ? $afterSeq : (int) end($logs)['seq'],
            'result' => $t->result,
            'attempts' => (int) $t->attempts,
        ];
    }

    private function ok(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => $data], $status, [], JSON_UNESCAPED_UNICODE);
    }
}
