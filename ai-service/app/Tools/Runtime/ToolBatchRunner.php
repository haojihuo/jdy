<?php

namespace App\Tools\Runtime;

use App\Models\AiTool;
use App\Models\AiToolBatch;
use App\Models\AiToolBatchItem;
use App\Models\AiToolRun;
use App\Tools\Access\ExternalAiConsent;
use App\Tools\Definition\ToolDefinition;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 列表批量跑工具：先估点、再逐条调用 ToolRunner，进度写在 ai_tool_batches / items。
 * 不负责写回表单——结果由前端拿 outputs 按绑定规则填字段（判断类仍须人确认）。
 */
class ToolBatchRunner
{
    public function __construct(
        private readonly ToolRunner $runner,
        private readonly ExternalAiConsent $consent,
    ) {}

    /**
     * @param  list<array{record_id?: string, inputs: array<string, mixed>}>  $items
     * @return array{count: int, total_points: float, items: list<array<string, mixed>>, truncated: bool}
     */
    public function estimate(ToolDefinition $def, array $items): array
    {
        $max = max(1, (int) config('tools.batch.max_items', 50));
        $truncated = count($items) > $max;
        $slice = array_slice($items, 0, $max);
        $out = [];
        $total = 0.0;
        foreach ($slice as $i => $row) {
            $recordId = (string) ($row['record_id'] ?? '');
            $inputs = is_array($row['inputs'] ?? null) ? $row['inputs'] : [];
            try {
                $est = $this->runner->estimate($def, $inputs, true); // G2：批量里一条（点数模式下问答按条扣）
                $points = (float) ($est['points'] ?? 0);
                $total += $points;
                $out[] = [
                    'index' => $i,
                    'record_id' => $recordId,
                    'points' => $points,
                    'model' => $est['model'] ?? null,
                    'tier' => $est['tier'] ?? null,
                ];
            } catch (ToolException $e) {
                $out[] = [
                    'index' => $i,
                    'record_id' => $recordId,
                    'points' => 0,
                    'error' => ErrorText::show($e),
                    'code' => $e->errorCode,
                ];
            }
        }

        return [
            'count' => count($slice),
            'total_points' => round($total, 4),
            'items' => $out,
            'truncated' => $truncated,
            'max_items' => $max,
        ];
    }

    /**
     * @param  list<array{record_id?: string, inputs: array<string, mixed>}>  $items
     * @param  array<string, mixed>  $context
     */
    public function create(AiTool $tool, int $version, ToolDefinition $def, int $companyId, int $userId, array $items, array $context): AiToolBatch
    {
        $max = max(1, (int) config('tools.batch.max_items', 50));
        $slice = array_slice($items, 0, $max);
        if ($slice === []) {
            throw ToolException::badRequest('请至少选一行');
        }

        \App\Market\MarketToolPolicy::assertModuleOpen($tool, $companyId); // 市场工具：所属功能没开通的，不留批次记录

        // 开跑前先核授权（用第一条入参判断要不要图片 / 文件）
        $sample = is_array($slice[0]['inputs'] ?? null) ? $slice[0]['inputs'] : [];
        $this->consent->assertAllowed($companyId, $def, $this->runner->providersFor($def, $sample));

        $batch = AiToolBatch::query()->create([
            'company_id' => $companyId,
            'user_id' => $userId,
            'tool_id' => $tool->id,
            'tool_version' => $version,
            'status' => AiToolBatch::STATUS_QUEUED,
            'total' => count($slice),
            'done' => 0,
            'succeeded_count' => 0,
            'failed_count' => 0,
            'points' => 0,
            'context' => $context,
        ]);

        foreach ($slice as $i => $row) {
            AiToolBatchItem::query()->create([
                'batch_id' => $batch->id,
                'seq' => $i,
                'record_id' => (string) ($row['record_id'] ?? ''),
                'inputs' => is_array($row['inputs'] ?? null) ? $row['inputs'] : [],
                'status' => AiToolBatchItem::STATUS_QUEUED,
            ]);
        }

        return $batch->fresh(['items']) ?? $batch;
    }

    /** 队列 worker 调：逐条跑完并更新进度 */
    public function process(AiToolBatch $batch, AiTool $tool, ToolDefinition $def): void
    {
        if (in_array($batch->status, [AiToolBatch::STATUS_SUCCEEDED, AiToolBatch::STATUS_FAILED, AiToolBatch::STATUS_CANCELLED], true)) {
            return;
        }

        $batch->status = AiToolBatch::STATUS_RUNNING;
        $batch->started_at = $batch->started_at ?? now();
        $batch->save();

        $items = AiToolBatchItem::query()
            ->where('batch_id', $batch->id)
            ->where('status', AiToolBatchItem::STATUS_QUEUED)
            ->orderBy('seq')
            ->get();

        $context = is_array($batch->context) ? $batch->context : [];
        $closed = null; // 跑到一半功能锁上（或查不到）时的那句话

        foreach ($items as $item) {
            $batch->refresh();
            if ($batch->status === AiToolBatch::STATUS_CANCELLED) {
                break;
            }

            $item->status = AiToolBatchItem::STATUS_RUNNING;
            $item->save();

            $form = $context;
            $form['record_id'] = $item->record_id;
            $form['trigger'] = 'batch';
            $form['batch_id'] = $batch->id;
            $ctx = new RunContext((int) $batch->company_id, (int) $batch->user_id, 'batch', $form);

            try {
                $this->consent->assertAllowed((int) $batch->company_id, $def, $this->runner->providersFor($def, $item->inputs ?? []));
                $result = $this->runner->run($tool, (int) $batch->tool_version, $def, $item->inputs ?? [], $ctx);
                $item->fill([
                    'status' => AiToolBatchItem::STATUS_SUCCEEDED,
                    'run_id' => $result->runId,
                    'outputs' => $result->outputs,
                    'confidence' => $result->confidence,
                    'evidence' => $result->evidence,
                    'warnings' => $result->warnings,
                    'must_confirm' => $def->hasJudgementOutput(),
                    'points' => $result->points,
                    'duration_ms' => $result->durationMs,
                    'error' => null,
                ])->save();
                $batch->succeeded_count = (int) $batch->succeeded_count + 1;
                $batch->points = (float) $batch->points + $result->points;
            } catch (ToolException $e) {
                $item->fill([
                    'status' => AiToolBatchItem::STATUS_FAILED,
                    'error' => ErrorText::show($e),
                ])->save();
                $batch->failed_count = (int) $batch->failed_count + 1;
                $closed = \App\Market\ModuleWire::refused($e) ? ErrorText::show($e) : null;
            } catch (Throwable $e) {
                Log::error('ai_tool.batch_item_failed', ['batch_id' => $batch->id, 'item_id' => $item->id, 'error' => ErrorText::log($e)]);
                $item->fill([
                    'status' => AiToolBatchItem::STATUS_FAILED,
                    'error' => ErrorText::show($e, '运行出错：'),
                ])->save();
                $batch->failed_count = (int) $batch->failed_count + 1;
            }

            $batch->done = (int) $batch->done + 1;
            $batch->save();
            if ($closed !== null) {
                break;
            }
        }

        $batch->refresh();
        if ($batch->status === AiToolBatch::STATUS_CANCELLED) {
            return;
        }
        if ($closed !== null) {
            // 剩下的不再一条条试，都标成同一句话；已经做成的照旧算
            $n = AiToolBatchItem::query()->where('batch_id', $batch->id)->where('status', AiToolBatchItem::STATUS_QUEUED)
                ->update(['status' => AiToolBatchItem::STATUS_FAILED, 'error' => $closed]);
            $batch->done = (int) $batch->done + $n;
            $batch->failed_count = (int) $batch->failed_count + $n;
        }
        $batch->status = ((int) $batch->succeeded_count) > 0 || ((int) $batch->failed_count) === 0
            ? AiToolBatch::STATUS_SUCCEEDED
            : AiToolBatch::STATUS_FAILED;
        if ((int) $batch->succeeded_count === 0 && (int) $batch->failed_count > 0) {
            $batch->status = AiToolBatch::STATUS_FAILED;
            $batch->error = $closed ?? '全部失败';
        }
        $batch->finished_at = now();
        $batch->save();
    }

    /** @return array<string, mixed> */
    public function present(AiToolBatch $batch): array
    {
        $items = $batch->relationLoaded('items')
            ? $batch->items
            : AiToolBatchItem::query()->where('batch_id', $batch->id)->orderBy('seq')->get();
        // 每项可不可靠记在运行记录里，这里按运行号取回来
        $checks = null;
        if (ResultChecks::on()) {
            $checks = [];
            foreach (AiToolRun::query()->whereIn('id', $items->pluck('run_id')->filter()->all())->get(['id', 'outputs']) as $run) {
                $checks[(int) $run->id] = is_array($run->outputs['checks'] ?? null) ? $run->outputs['checks'] : [];
            }
        }

        return [
            'id' => (int) $batch->id,
            'tool_id' => (int) $batch->tool_id,
            'tool_version' => (int) $batch->tool_version,
            'status' => $batch->status,
            'total' => (int) $batch->total,
            'done' => (int) $batch->done,
            'succeeded_count' => (int) $batch->succeeded_count,
            'failed_count' => (int) $batch->failed_count,
            'points' => (float) $batch->points,
            'context' => $batch->context,
            'error' => $batch->error,
            'started_at' => $batch->started_at?->toDateTimeString(),
            'finished_at' => $batch->finished_at?->toDateTimeString(),
            'created_at' => $batch->created_at?->toDateTimeString(),
            'items' => $items->map(static fn (AiToolBatchItem $it): array => [
                'id' => (int) $it->id,
                'seq' => (int) $it->seq,
                'record_id' => $it->record_id,
                'status' => $it->status,
                'run_id' => $it->run_id,
                'outputs' => $it->outputs,
                'confidence' => $it->confidence,
            ] + ($checks === null ? [] : ['checks' => (object) ($checks[(int) $it->run_id] ?? [])]) + [
                'evidence' => $it->evidence,
                'warnings' => $it->warnings ?? [],
                'must_confirm' => (bool) $it->must_confirm,
                'points' => (float) $it->points,
                'duration_ms' => (int) $it->duration_ms,
                'error' => $it->error,
            ])->all(),
        ];
    }
}
