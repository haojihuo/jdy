<?php

namespace App\Services\DataFactory;

use App\Models\DfFlowRun;
use App\Models\DfFlowRunLog;
use App\Services\Mongo\FlowRunDetailMongoRepository;
use App\Services\Mongo\FlowRunLogMongoRepository;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * 运行日志：列表/详情基于 df_flow_runs；明细行可关联 MongoDB（run_id）。
 */
final class FlowRunLogService
{
    public function __construct(
        private readonly FlowRunLogMongoRepository $logMongo,
        private readonly FlowRunDetailMongoRepository $detailMongo,
    ) {}

    /**
     * @return LengthAwarePaginator<int, DfFlowRun>
     */
    public function paginateRuns(
        int $appId,
        int $flowId,
        ?int $companyId,
        ?string $status,
        int $perPage,
    ): LengthAwarePaginator {
        $q = DfFlowRun::query()
            ->where('app_id', $appId)
            ->where('flow_id', $flowId);
        if ($companyId !== null) {
            $q->where(function ($w) use ($companyId) {
                $w->where('company_id', $companyId); // jdy2-audit: Z-081 strict company
            });
        }
        if (is_string($status) && $status !== '') {
            $q->where('status', $status);
        }

        return $q->orderByDesc('id')->paginate($perPage);
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(int $appId, int $flowId, int $runId, ?int $companyId): array
    {
        $run = DfFlowRun::query()
            ->where('id', $runId)
            ->where('app_id', $appId)
            ->where('flow_id', $flowId)
            ->when($companyId !== null, function ($q) use ($companyId) {
                $q->where(function ($w) use ($companyId) {
                    $w->where('company_id', $companyId); // jdy2-audit: Z-081 strict company
                });
            })
            ->first();
        if (! $run) {
            throw (new ModelNotFoundException)->setModel(DfFlowRun::class, [$runId]);
        }

        $lines = $this->loadRunLogLines($appId, $runId);

        return [
            'run' => $this->serializeRun($run),
            'lines' => $lines,
        ];
    }

    /**
     * Load run log lines: try MongoDB first, fall back to MySQL for historical data.
     *
     * @return list<array<string, mixed>>
     */
    private function loadRunLogLines(int $appId, int $runId): array
    {
        try {
            $mongoLines = $this->logMongo->findByRunId($runId, 500);
            if ($mongoLines !== []) {
                return $mongoLines;
            }
        } catch (\Throwable) {
            // MongoDB unavailable, fall back to MySQL
        }

        $lines = DfFlowRunLog::query()
            ->where('app_id', $appId)
            ->where('run_id', $runId)
            ->orderBy('log_time')
            ->orderBy('id')
            ->limit(500)
            ->get();

        return $lines->map(fn (DfFlowRunLog $l) => [
            'log_level' => $l->log_level,
            'log_time' => $l->log_time?->toIso8601String(),
            'message' => $l->message,
            'detail_json' => $l->detail_json,
        ])->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeRun(DfFlowRun $r): array
    {
        $base = [
            'id' => (int) $r->id,
            'run_no' => $r->run_no,
            'run_type' => $r->run_type,
            'trigger_source' => $r->trigger_source,
            'status' => $r->status,
            'start_time' => $r->start_time?->toIso8601String(),
            'end_time' => $r->end_time?->toIso8601String(),
            'duration_ms' => $r->duration !== null ? (int) $r->duration : null,
            'input_row_count' => $r->input_row_count !== null ? (int) $r->input_row_count : null,
            'output_row_count' => $r->output_row_count !== null ? (int) $r->output_row_count : null,
            'affected_row_count' => $r->affected_row_count !== null ? (int) $r->affected_row_count : null,
            'output_table_name' => $r->output_table_name,
            'parent_run_id' => $r->parent_run_id !== null ? (int) $r->parent_run_id : null,
        ];

        $mongoDetail = null;
        try {
            $mongoDetail = $this->detailMongo->findByRunId((int) $r->id);
        } catch (\Throwable) {
            // MongoDB unavailable
        }

        if ($mongoDetail !== null) {
            $base['error_message'] = $mongoDetail['error_message'] ?? null;
            $base['sql_snapshot'] = $mongoDetail['sql_snapshot'] ?? null;
            $base['error_stack'] = null; // jdy2-audit: Z-004 no stack (mongo)
            $base['input_summary_json'] = $mongoDetail['input_summary'] ?? null;
            $base['output_summary_json'] = $mongoDetail['output_summary'] ?? null;
        } else {
            $base['error_message'] = $r->error_message;
            $base['sql_snapshot'] = $r->sql_snapshot;
            $base['error_stack'] = null; // jdy2-audit: Z-004 no stack (mysql)
            $base['input_summary_json'] = $r->input_summary_json;
            $base['output_summary_json'] = $r->output_summary_json;
        }

        return $base;
    }
}
