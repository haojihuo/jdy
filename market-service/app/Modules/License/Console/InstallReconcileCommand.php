<?php

namespace App\Modules\License\Console;

use App\Modules\Core\Services\InstallerClient;
use App\Modules\License\Services\Installations;
use App\Modules\License\Services\InstallRecovery;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * 人工处理早期卡住的安装（定时任务只管最近几天的）：默认只看不改，加 --apply 才改。
 *   php artisan market:install-reconcile --order=MO…          这张订单里停在「安装中」的行
 *   php artisan market:install-reconcile --task=27            没有订单行、只有任务行卡住的
 * 对完账变成「安装失败」的行：不自动重试（客户没在等），重新给足 48 小时并通知客户去点重试；加 --retry 则马上替客户重试一次。
 */
final class InstallReconcileCommand extends Command
{
    protected $signature = 'market:install-reconcile {--order= : 市场订单号} {--task=* : installer 任务号} {--apply : 真正修改} {--retry : 对账后立即重试一次}';

    protected $description = '核对卡在「安装中」的安装任务（默认只看不改）';

    public function handle(InstallerClient $installer, InstallRecovery $recovery, Installations $installations): int
    {
        $tasks = array_map('strval', (array) $this->option('task'));
        if ($no = (string) $this->option('order')) {
            $tasks = array_merge($tasks, DB::table('mkt_order_lines')->where('order_no', $no)->where('status', 'INSTALLING')->whereNotNull('task_id')->pluck('task_id')->all());
        }
        $tasks = array_values(array_unique($tasks));
        if ($tasks === []) {
            $this->warn('没有找到停在「安装中」的任务');

            return self::SUCCESS;
        }
        foreach ($tasks as $id) {
            $this->show($installer, $id);
            if (! $this->option('apply')) {
                continue;
            }
            $before = DB::table('mkt_order_lines')->where('task_id', $id)->where('status', 'INSTALLING')->pluck('id')->all();
            $this->line('  installer 结果：'.$recovery->reconcile($id));
            $failed = DB::table('mkt_order_lines')->whereIn('id', $before)->where('status', 'INSTALL_FAILED')->get();
            foreach ($failed as $l) {
                DB::table('mkt_order_lines')->where('id', $l->id)->update(['next_retry_at' => null, 'failed_at' => Clock::ts(), 'updated_at' => now()]);
            }
            if ($failed->isNotEmpty() && $this->option('retry')) {
                $this->line('  已重试，新任务：'.$recovery->retry($id, 0, '平台修复数据后重试')['task_id']);
            } else {
                foreach ($failed as $l) {
                    $reason = (string) DB::table('mkt_order_logs')->where('order_no', $l->order_no)->where('line_no', $l->line_no)->where('to', 'INSTALL_FAILED')->orderByDesc('id')->value('reason');
                    $installations->notifyFailed(DB::table('mkt_order_lines')->where('id', $l->id)->first(), $reason, true);
                }
            }
            $this->show($installer, $id, '改后');
        }
        $this->option('apply') || $this->info('以上只是查看，没有修改。确认后加 --apply');

        return self::SUCCESS;
    }

    private function show(InstallerClient $installer, string $id, string $when = '现在'): void
    {
        try {
            $t = $installer->task($id);
            $st = ($t['status'] ?? '?').' / '.($t['error'] ?? '-');
        } catch (MarketException $e) {
            $st = $e->errorCode;
        }
        $this->line("[{$when}] 任务 {$id}：market=".(DB::table('lic_tasks')->where('task_id', $id)->value('status') ?? '无').'，installer='.$st);
        foreach (DB::table('mkt_order_lines')->where('task_id', $id)->get() as $l) {
            $this->line("  订单 {$l->order_no} 第 {$l->line_no} 行 {$l->status}，重试 {$l->retry_count} 次，失败于 ".($l->failed_at ?? '-').'，下次自动重试 '.($l->next_retry_at ?? '-'));
        }
    }
}
