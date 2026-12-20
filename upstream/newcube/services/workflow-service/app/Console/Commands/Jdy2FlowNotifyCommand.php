<?php

namespace App\Console\Commands;

use App\Jdy2\FlowNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * jdy2 overlay 新增文件（G7 2026-12-19）：补发最近 N 分钟审批相关的站内信（待办、结果、催办、超时、暂停）。
 * 同一件事不会重复发（按任务号 / 流水号去重）。平时不用跑：写接口结束后和超时命令跑完后会自动发。
 */
class Jdy2FlowNotifyCommand extends Command
{
    protected $signature = 'jdy2:flow-notify {--minutes=10 : 补发最近多少分钟} {--company=* : 只处理这些企业}';

    protected $description = '审批通知：补发最近 N 分钟的站内信';

    public function handle(FlowNotifier $notifier): int
    {
        if (! config('tenant.enabled')) {
            $this->warn('tenant mode disabled');

            return self::SUCCESS;
        }
        $minutes = max(1, min(7 * 24 * 60, (int) $this->option('minutes')));
        $since = now()->subMinutes($minutes)->format('Y-m-d H:i:s');
        $ids = array_values(array_filter(array_map('intval', (array) $this->option('company'))));
        $total = 0;
        foreach ($ids !== [] ? $ids : self::companyIds() as $cid) {
            $total += $notifier->notifyCompanySince($cid, $since);
        }
        $this->line(json_encode(['since' => $since, 'notified' => $total]));

        return self::SUCCESS;
    }

    /** @return list<int> */
    public static function companyIds(): array
    {
        $prefix = (string) config('tenant.db_prefix', 'company_');
        $rows = DB::select(
            'select SCHEMA_NAME as name from information_schema.SCHEMATA where SCHEMA_NAME like ?',
            [str_replace(['\\', '_', '%'], ['\\\\', '\\_', '\\%'], $prefix).'%']
        );
        $ids = [];
        foreach ($rows as $row) {
            $suffix = substr((string) $row->name, strlen($prefix));
            if (ctype_digit($suffix)) {
                $ids[] = (int) $suffix;
            }
        }
        sort($ids);

        return $ids;
    }
}
