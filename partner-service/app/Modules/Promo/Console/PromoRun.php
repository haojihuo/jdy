<?php

namespace App\Modules\Promo\Console;

use App\Modules\Promo\Renders\RenderService;
use App\Modules\Promo\Support\PromoGate;
use Illuminate\Console\Command;

/** promo:run poll|cleanup|batch —— 开关关着时什么都不做（只打一行） */
final class PromoRun extends Command
{
    protected $signature = 'promo:run {job : poll|cleanup|batch}';

    protected $description = 'PV 推广视频定时任务：poll 轮询兜底 / cleanup 过期清理 / batch 夜间批量预生成';

    public function handle(RenderService $renders): int
    {
        if (! PromoGate::enabled()) {
            $this->line('promo disabled');

            return self::SUCCESS;
        }
        $job = (string) $this->argument('job');
        $out = match ($job) {
            'poll' => $renders->poll(),
            'cleanup' => $renders->cleanup(),
            'batch' => $renders->batch(),
            default => null,
        };
        if ($out === null) {
            $this->error('unknown job: '.$job);

            return self::INVALID;
        }
        $this->line(json_encode(['job' => $job] + $out, JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
