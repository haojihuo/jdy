<?php

namespace App\Services\DataFactory\Cron;

use App\Models\DfFlow;
use Illuminate\Validation\ValidationException;

/**
 * Build the JSON object body expected by POST /Api.addfactorymessage.
 */
final class CronTaskPayloadFactory
{
    public function __construct(
        private readonly CronScheduleMapper $mapper,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function make(DfFlow $flow, bool $enabled, ?string $preset, ?string $cron, ?int $companyId = null): array
    {
        $resolvedCompanyId = $companyId !== null && $companyId > 0
            ? $companyId
            : (is_numeric($flow->company_id ?? null) ? (int) $flow->company_id : 0);
        if ($resolvedCompanyId <= 0) {
            throw ValidationException::withMessages([
                'company_id' => "\u{7f3a}\u{5c11}\u{4f01}\u{4e1a} ID\u{ff0c}\u{65e0}\u{6cd5}\u{540c}\u{6b65}\u{5b9a}\u{65f6}\u{4efb}\u{52a1}",
            ]);
        }

        $callbackBase = rtrim((string) config('datafactory.cron.callback_base_url', ''), '/');
        if ($callbackBase === '') {
            throw new CronServerSyncException("\u{5b9a}\u{65f6}\u{4efb}\u{52a1}\u{540c}\u{6b65}\u{5931}\u{8d25}");
        }

        $freq = $this->mapper->mapForSync($preset, $cron, $enabled);
        $title = (string) ($flow->flow_name ?? '');
        $flowId = (int) $flow->id;
        $appId = (int) $flow->app_id;
        $task = $callbackBase.'/api/v1/data-factory/flows/'.$flowId.'/scheduled-run?app_id='.$appId;

        return [
            'cid' => (string) $resolvedCompanyId,
            'taskid' => (string) $flowId,
            'title' => $title,
            'tasktitle' => $title,
            'task' => $task,
            'status' => $enabled ? CronScheduleMapper::STATUS_ENABLED : CronScheduleMapper::STATUS_DISABLED,
            'type' => $freq['type'],
            'month' => $freq['month'],
            'day' => $freq['day'],
            'hour' => $freq['hour'],
            'minute' => $freq['minute'],
            'week' => $freq['week'],
        ];
    }
}
