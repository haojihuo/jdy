<?php

namespace App\Market\Console;

use App\Market\Support\ClosedForms;
use App\Market\Support\MarketClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * installer:market-events（cron 每分钟，MD 加）：冲刷事件外发箱（market 暂时不可用时留下的）+ 清过期的导出文件 / 升级快照 + 放回没放成的填写权限。
 */
final class MarketEvents extends Command
{
    protected $signature = 'installer:market-events {--limit=200}';

    protected $description = '投递待发的市场安装事件，清理过期导出与快照';

    public function handle(MarketClient $market, ClosedForms $forms): int
    {
        $sent = $market->flush((int) $this->option('limit'));
        $purged = 0;
        $keep = (int) config('installer_market.export_keep_days');
        foreach ([(string) config('installer_market.export_dir') => $keep, (string) config('installer_market.snapshot_dir') => max($keep, (int) config('installer_market.upgrade_rollback_days'))] as $dir => $days) {
            foreach (glob($dir.'/*.{zip,jdpkg}', GLOB_BRACE) ?: [] as $f) {
                if (filemtime($f) < time() - $days * 86400) {
                    @unlink($f);
                    $purged++;
                }
            }
        }
        DB::table('ins_snapshots')->whereNull('used_at')->where('expires_at', '<', now())->update(['used_at' => now()]);
        try {
            $forms->retryDue(); // 卸载没做完、填写权限还没放回去的，接着放
        } catch (\Throwable $e) {
            report($e);
        }
        $this->line('sent='.$sent.' purged='.$purged);

        return self::SUCCESS;
    }
}
