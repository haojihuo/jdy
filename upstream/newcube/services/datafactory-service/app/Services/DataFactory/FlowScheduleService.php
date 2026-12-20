<?php

namespace App\Services\DataFactory;

use App\Models\DfFlow;
use App\Support\CompanyScope;
use App\Models\DfFlowSchedule;
use App\Services\Audit\DataFactoryAuditLogger;
use App\Services\DataFactory\Cron\CronServerClient;
use App\Services\DataFactory\Cron\CronTaskPayloadFactory;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * 数据流自动更新规则：读取、保存与计算下次调度时间。
 */
class FlowScheduleService
{
    public function __construct(
        private readonly DataFactoryAuditLogger $auditLogger,
        private readonly CronServerClient $cronServerClient,
        private readonly CronTaskPayloadFactory $cronTaskPayloadFactory,
    ) {}

    /** 与前端快捷选项一致的预设编码 */
    public const PRESETS = [
        'every_5m',
        'every_10m',
        'every_30m',
        'hourly',
        'daily_1',
        'daily_2',
        'weekly_mon_1',
        'custom',
    ];

    /**
     * @return array<string, mixed>|null 无配置时返回 null（前端可展示默认表单）
     */
    public function getForFlow(int $appId, int $flowId, ?int $companyId): ?array
    {
        $this->assertFlowExists($appId, $flowId, $companyId);

        $q = DfFlowSchedule::query()->where('app_id', $appId)->where('flow_id', $flowId);
        if ($companyId !== null) {
            $q->where(function ($w) use ($companyId) {
                $w->where('company_id', $companyId); // jdy2-audit: Z-081 strict company
            });
        }
        $row = $q->first();
        if (! $row) {
            return null;
        }

        return $this->serialize($row);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  string|null  $authorization  Current login Bearer header for cron server sync
     */
    public function save(
        int $appId,
        int $flowId,
        ?int $companyId,
        ?int $operatorUserId,
        array $payload,
        ?string $requestIp = null,
        ?string $authorization = null,
    ): array {
        $flow = CompanyScope::findFlowOrFail($appId, $flowId, $companyId);

        $validated = validator($payload, [
            'is_enabled' => ['required', 'boolean'],
            'preset_key' => ['nullable', 'string', 'max:64'],
            'cron_expression' => ['nullable', 'string', 'max:128'],
            'max_retry' => ['nullable', 'integer', 'min:0', 'max:20'],
            'retry_on_fail' => ['nullable', 'boolean'],
            'log_retention_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
        ])->validate();

        $enabled = (bool) $validated['is_enabled'];
        $preset = isset($validated['preset_key']) ? trim((string) $validated['preset_key']) : '';
        if ($preset !== '' && ! in_array($preset, self::PRESETS, true)) {
            throw ValidationException::withMessages(['preset_key' => '不支持的调度预设']);
        }
        $cron = isset($validated['cron_expression']) ? trim((string) $validated['cron_expression']) : '';
        \App\Support\Jdy2DataFactoryLimits::assertCronAllowed($preset, $cron); // jdy2-audit: Z-085 validate cron

        if ($enabled && ($preset === null || $preset === '') && ($cron === null || $cron === '')) {
            throw ValidationException::withMessages([
                'preset_key' => '启用自动运行时请选择更新频率或填写 Cron（自定义）',
            ]);
        }

        \App\Jdy2Billing\DataFactoryQuota::assertScheduleInterval($companyId, $enabled, $preset, $cron, $operatorUserId); // jdy2-billing: df_min_schedule_minutes

        $next = $this->computeNextRunAt($enabled, $preset !== '' ? $preset : null, $cron !== '' ? $cron : null, Carbon::now());

        $syncEnabled = (bool) config('datafactory.cron.sync_enabled', false);
        $cronPayload = null;
        if ($syncEnabled) {
            $cronPayload = $this->cronTaskPayloadFactory->make(
                $flow,
                $enabled,
                $preset !== '' ? $preset : null,
                $cron !== '' ? $cron : null,
                $companyId,
            );
        }

        $attrs = [
            'tenant_id' => null,
            'company_id' => $companyId,
            'app_id' => $appId,
            'flow_id' => $flowId,
            'is_enabled' => $enabled ? 1 : 0,
            'preset_key' => $preset !== '' ? $preset : null,
            'cron_expression' => $cron !== '' ? Str::limit($cron, 128, '') : null,
            'max_retry' => (int) ($validated['max_retry'] ?? 0),
            'retry_on_fail' => ! empty($validated['retry_on_fail']) ? 1 : 0,
            'log_retention_days' => (int) ($validated['log_retention_days'] ?? 30),
            'next_run_at' => $next,
            'updated_by' => $operatorUserId,
        ];

        $row = DB::transaction(function () use (
            $appId,
            $flowId,
            $flow,
            $operatorUserId,
            $requestIp,
            $attrs,
            $enabled,
            $preset,
            $cron,
            $next,
            $cronPayload,
            $authorization,
        ): DfFlowSchedule {
            $row = DfFlowSchedule::query()->firstOrNew([
                'app_id' => $appId,
                'flow_id' => $flowId,
            ]);
            if (! $row->exists) {
                $row->created_by = $operatorUserId;
            }
            $row->fill($attrs);
            $row->save();

            if ($cronPayload !== null) {
                $this->cronServerClient->upsertFactoryTasks($cronPayload, (string) $authorization);
            }

            $this->auditLogger->log(
                $appId,
                'flow.schedule.update',
                'flow',
                $flowId,
                $flow->tenant_id !== null ? (int) $flow->tenant_id : null,
                $operatorUserId,
                $requestIp,
                [
                    'schedule_id' => (int) $row->id,
                    'is_enabled' => $enabled,
                    'preset_key' => $preset !== '' ? $preset : null,
                    'cron_expression' => $cron !== '' ? $cron : null,
                    'next_run_at' => $next?->toIso8601String(),
                ],
            );

            return $row;
        });

        return $this->serialize($row);
    }

    /** 调度守护进程：拉取到期任务（company 维度可选） */
    public function listDueSchedules(?int $limit = 50): \Illuminate\Support\Collection
    {
        $q = DfFlowSchedule::query()
            ->where('is_enabled', 1)
            ->whereNotNull('next_run_at')
            ->where('next_run_at', '<=', Carbon::now())
            ->orderBy('next_run_at');

        return $q->limit($limit)->get();
    }

    public function markScheduledRun(DfFlowSchedule $schedule, Carbon $ranAt, ?Carbon $next): void
    {
        $schedule->last_scheduled_at = $ranAt;
        $schedule->next_run_at = $next;
        $schedule->save();
    }

    /**
     * 计算下次调度时间；未启用或无法解析时返回 null。
     */
    public function computeNextRunAt(bool $enabled, ?string $preset, ?string $cron, Carbon $from): ?Carbon
    {
        if (! $enabled) {
            return null;
        }
        $preset = $preset !== null && $preset !== '' ? $preset : null;
        $cron = $cron !== null && $cron !== '' ? $cron : null;

        if ($preset === 'custom' && $cron !== null) {
            if (preg_match('#^\*/(\d+)\s+#', $cron, $m)) {
                $min = max(\App\Support\Jdy2DataFactoryLimits::minScheduleMinutes(), min(1440, (int) $m[1])); // jdy2-audit: Z-085 min interval

                return $from->copy()->addMinutes($min);
            }
        }

        return match ($preset) {
            'every_5m' => $from->copy()->addMinutes(5),
            'every_10m' => $from->copy()->addMinutes(10),
            'every_30m' => $from->copy()->addMinutes(30),
            'hourly' => $from->copy()->addHour(),
            'daily_1' => $this->nextDailyAt($from, 1, 0),
            'daily_2' => $this->nextDailyAt($from, 2, 0),
            'weekly_mon_1' => $this->nextWeeklyMondayAt($from, 1, 0),
            default => $preset === 'custom' && $cron
                ? \App\Support\Jdy2DataFactoryLimits::nextCronRun($cron, $from) /* jdy2-audit: Z-085 real cron */
                : $from->copy()->addMinutes(5),
        };
    }

    private function nextDailyAt(Carbon $from, int $hour, int $minute): Carbon
    {
        $n = $from->copy()->setTime($hour, $minute, 0);
        if ($n->lessThanOrEqualTo($from)) {
            $n->addDay();
        }

        return $n;
    }

    private function nextWeeklyMondayAt(Carbon $from, int $hour, int $minute): Carbon
    {
        $n = $from->copy()->modify('next monday')->setTime($hour, $minute, 0);
        if ($n->lessThanOrEqualTo($from)) {
            $n->modify('next monday')->setTime($hour, $minute, 0);
        }

        return $n;
    }

    private function assertFlowExists(int $appId, int $flowId, ?int $companyId = null): void
    {
        if (! CompanyScope::flowExists($appId, $flowId, $companyId)) {
            throw (new ModelNotFoundException)->setModel(DfFlow::class, [$flowId]);
        }
    }

    private function serialize(DfFlowSchedule $row): array
    {
        return [
            'id' => (int) $row->id,
            'app_id' => (int) $row->app_id,
            'flow_id' => (int) $row->flow_id,
            'company_id' => $row->company_id !== null ? (int) $row->company_id : null,
            'is_enabled' => (bool) ((int) ($row->is_enabled ?? 0) === 1),
            'preset_key' => $row->preset_key,
            'cron_expression' => $row->cron_expression,
            'max_retry' => (int) ($row->max_retry ?? 0),
            'retry_on_fail' => (bool) ((int) ($row->retry_on_fail ?? 0) === 1),
            'log_retention_days' => (int) ($row->log_retention_days ?? 30),
            'last_scheduled_at' => $row->last_scheduled_at?->toIso8601String(),
            'next_run_at' => $row->next_run_at?->toIso8601String(),
            'updated_at' => $row->updated_at?->toIso8601String(),
        ];
    }
}
