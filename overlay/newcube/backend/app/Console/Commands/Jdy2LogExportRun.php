<?php

namespace App\Console\Commands;

use App\Support\Jdy2\LogCenterExport;
use Illuminate\Console\Command;

/**
 * 平台后台 X2（overlay 新增文件）：补跑日志导出任务。正常情况下任务在建任务请求结束后的 terminating 回调里跑完，
 * 这个命令只用于 php-fpm 中途被杀、任务卡在 pending / running 的情况（查状态接口也会自动重拉，见 LogCenterExport）。
 *   php artisan jdy2:log-export-run            跑所有卡住超过 stale_seconds 的任务，并清理过期文件
 *   php artisan jdy2:log-export-run lx...      只跑这一个
 */
class Jdy2LogExportRun extends Command
{
    protected $signature = 'jdy2:log-export-run {id? : 任务号 lx…}';

    protected $description = '补跑卡住的日志中心导出任务、清理过期导出文件';

    public function handle(): int
    {
        $id = (string) ($this->argument('id') ?? '');
        if ($id !== '') {
            if (! LogCenterExport::validId($id)) {
                $this->error('任务号格式不对');

                return self::FAILURE;
            }
            LogCenterExport::run($id);
            $job = LogCenterExport::find($id);
            $this->line($id.' '.($job['status'] ?? 'missing').' rows='.($job['rows'] ?? 0));

            return self::SUCCESS;
        }
        LogCenterExport::cleanup();
        $n = 0;
        foreach (glob(LogCenterExport::dir().'/lx*.json') ?: [] as $f) {
            $job = LogCenterExport::find(basename($f, '.json'));
            if ($job !== null && LogCenterExport::isStale($job)) {
                LogCenterExport::run($job['id']);
                $n++;
            }
        }
        $this->line('reran '.$n);

        return self::SUCCESS;
    }
}
