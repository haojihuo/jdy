<?php

namespace App\Modules\Coop\Console;

use App\Modules\Coop\Services\ChatService;
use App\Modules\Coop\Services\CoopService;
use App\Modules\Coop\Services\DirectoryService;
use App\Modules\Coop\Services\NewLeadService;
use App\Modules\Coop\Services\OutreachService;
use App\Modules\Coop\Services\PoolService;
use Illuminate\Console\Command;

/** D 模块的定时任务入口（Schedule.php 调；也可手工跑：php artisan coop:run sla） */
final class CoopRun extends Command
{
    protected $signature = 'coop:run {job : sla|nc-scan|offline-notify|daily|retention}';

    protected $description = 'D 模块定时任务：合作时限 / 新客扫描 / 离线提醒 / 名录全量重算 / 会话留存';

    public function handle(): int
    {
        $job = (string) $this->argument('job');
        $out = match ($job) {
            // 每分钟：合作答复时限、邀约过期、公海跟进、新客首次联系
            'sla' => ['coop' => app(CoopService::class)->tick(), 'outreach' => app(OutreachService::class)->tick(),
                'pool' => app(PoolService::class)->tick(), 'nc' => app(NewLeadService::class)->tick()],
            'nc-scan' => ['created' => app(NewLeadService::class)->scan()],
            'offline-notify' => ['notified' => app(ChatService::class)->offlineNotify()],
            'daily' => ['qualifications' => app(DirectoryService::class)->qualificationSweep(), 'recomputed' => app(DirectoryService::class)->recomputeAll()],
            'retention' => app(ChatService::class)->retention(),
            default => null,
        };
        if ($out === null) {
            $this->error('未知任务 '.$job);

            return self::FAILURE;
        }
        $this->line(json_encode($out, JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
