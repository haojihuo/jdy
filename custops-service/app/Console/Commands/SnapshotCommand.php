<?php

namespace App\Console\Commands;

use App\Scoring\HealthStore;
use App\Snapshot\Collector;
use App\Support\Times;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** 夜间快照：php artisan custops:snapshot [--company=12 --company=13] */
class SnapshotCommand extends Command
{
    protected $signature = 'custops:snapshot {--company=* : 只跑这些企业号}';

    protected $description = '客户中心：向各服务批量采集 customer-stats，生成每日快照与评分';

    public function handle(Collector $collector, HealthStore $health): int
    {
        $only = array_values(array_filter(array_map('intval', (array) $this->option('company')), fn ($x) => $x > 0));
        $r = $collector->run($only === [] ? 'nightly' : 'manual', $only === [] ? null : $only);
        $keep = (int) config('custops.snapshot.metric_keep_days', 400);
        $purged = DB::table('cs_metric_daily')->where('day', '<', Times::now()->subDays($keep)->toDateString())->delete();
        $purged += $health->purge();
        $failed = $r['failed_sources'] === [] ? '无' : implode(',', array_map(fn ($k, $v) => "{$k}×{$v}", array_keys($r['failed_sources']), $r['failed_sources']));
        $this->line(sprintf('custops:snapshot run=%d companies=%d failed_sources=%s note=%s metric_purged=%d',
            $r['run_id'], $r['companies'], $failed, $r['note'] ?? '-', $purged));

        return self::SUCCESS;
    }
}
