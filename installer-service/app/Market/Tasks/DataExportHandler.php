<?php

namespace App\Market\Tasks;

use App\Market\Ports\PortContext;
use App\Market\Services\DataExporter;
use App\Tasks\TaskContext;

/**
 * data_export：把实例的业务数据（每表一个 CSV）+ 配置快照打成 zip，放 MARKET_EXPORT_DIR 保留 30 天。
 * 只读，不占企业锁。下载：GET /api/v1/internal/installer/market/exports/{task_id}（market 代理给企业端）。
 */
final class DataExportHandler extends MarketHandler
{
    public function writeCompanyId(array $payload): int
    {
        return 0;
    }

    public function validate(array $payload): array
    {
        $this->requireInt($payload, 'company_id');
        $this->requireInt($payload, 'installation_id');

        return $payload;
    }

    public function handle(TaskContext $ctx): array
    {
        $this->guardOrigin($ctx);
        $p = (array) $ctx->task->payload;
        $inst = $this->installations->forCompany((int) $p['installation_id'], (int) $p['company_id']);
        $pc = new PortContext((int) $p['company_id'], (int) ($p['operator_id'] ?? 0), (int) $ctx->task->id, (int) $inst->id, (bool) $inst->sandbox);
        $ex = $this->step($ctx, 'export', fn () => app(DataExporter::class)->export($inst, $pc, (int) $ctx->task->id,
            fn (int $i, int $n) => $ctx->progress(10 + (int) (85 * $i / max(1, $n)), '导出表单 '.$i.'/'.$n)));
        $ctx->log('导出完成：'.$ex['forms'].' 张表、'.$ex['rows'].' 行', 'info', 'done');
        unset($ex['path']);

        return $this->done($ctx, 'SUCCEEDED', ['outcome' => 'succeeded', 'installation_id' => (string) $inst->id, 'export' => $ex + ['task_id' => (string) $ctx->task->id]]);
    }
}
