<?php

namespace App\SiteDelegate\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** 代建访问记录只留 access_log_days 天（审计正本在 log-service）；每天 03:40 跑一次（SiteDelegateServiceProvider 登记） */
class PruneDelegateLogs extends Command
{
    protected $signature = 'site-delegate:prune';

    protected $description = '清理过期的代建访问记录';

    public function handle(): int
    {
        $before = now()->subDays((int) config('site_delegate.access_log_days', 180));
        $n = 0;
        do {
            $ids = DB::table('site_delegate_access_logs')->where('created_at', '<', $before)->orderBy('id')->limit(2000)->pluck('id');
            if ($ids->isNotEmpty()) {
                $n += DB::table('site_delegate_access_logs')->whereIn('id', $ids)->delete();
            }
        } while ($ids->count() === 2000);
        $this->info('pruned '.$n);

        return self::SUCCESS;
    }
}
