<?php

namespace App\Console\Commands;

use App\Log\Partitions;
use Illuminate\Console\Command;

/** 补建未来几个月的月分区（MySQL 才做；幂等）。每天由 schedule 跑一次，部署脚本也会跑一次。 */
class LogPartitions extends Command
{
    protected $signature = 'log:partitions {--months= : 提前建几个月（默认 config logcenter.partition_months_ahead）}';

    protected $description = '日志中心：保证 login_logs / audit_logs / event_index 的月分区覆盖到未来几个月';

    public function handle(): int
    {
        $months = $this->option('months') !== null ? (int) $this->option('months') : (int) config('logcenter.partition_months_ahead', 3);
        foreach (Partitions::ensure(max(1, min(24, $months))) as $table => $what) {
            $this->line("{$table}: {$what}");
        }

        return self::SUCCESS;
    }
}
