<?php

namespace App\Console\Commands;

use App\Domain\Workflow\Runtime\ApprovalRuntimeService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * jdy2 overlay 新增文件（需求 4 流转设置）：处理到点的告知确认 / 下发办理节点（提醒、自动确认、升级）。
 * cron 每 5 分钟跑一次（/etc/cron.d/jdy2-flow-deadlines）。--company 只跑一家；--dry 只数不处理。
 */
class Jdy2FlowDeadlinesCommand extends Command
{
    protected $signature = 'jdy2:flow-deadlines {--company=* : 只处理这些企业} {--dry : 只列出企业，不处理}';

    protected $description = '流转设置：处理超时的告知确认 / 下发办理节点';

    public function handle(ApprovalRuntimeService $runtime): int
    {
        if (! config('tenant.enabled')) {
            $this->warn('tenant mode disabled');

            return self::SUCCESS;
        }

        $ids = array_values(array_filter(array_map('intval', (array) $this->option('company')), static fn (int $id): bool => $id > 0));
        if ($ids === []) {
            $prefix = (string) config('tenant.db_prefix', 'company_');
            $rows = DB::select(
                'select SCHEMA_NAME as name from information_schema.SCHEMATA where SCHEMA_NAME like ?',
                [str_replace(['\\', '_', '%'], ['\\\\', '\\_', '\\%'], $prefix).'%']
            );
            foreach ($rows as $row) {
                $suffix = substr((string) $row->name, strlen($prefix));
                if (ctype_digit($suffix)) {
                    $ids[] = (int) $suffix;
                }
            }
            sort($ids);
        }

        if ($this->option('dry')) {
            $this->line('companies: '.implode(',', $ids));

            return self::SUCCESS;
        }

        $sum = ['companies' => 0, 'systems' => 0, 'checked' => 0, 'due' => 0, 'reminded' => 0, 'auto_passed' => 0, 'escalated' => 0];
        foreach ($ids as $companyId) {
            try {
                $stats = $runtime->jdy2SweepCompany($companyId);
            } catch (\Throwable $e) {
                report($e);
                $this->warn("company {$companyId}: ".$e->getMessage());

                continue;
            }
            $sum['companies']++;
            foreach ($stats as $k => $v) {
                $sum[$k] = ($sum[$k] ?? 0) + $v;
            }
        }
        $this->line(json_encode($sum, JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
