<?php

namespace App\Jobs;

use App\Models\HsPmSession;
use App\Pm\Emitter;
use App\Pm\PmOrchestrator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * AI 产品经理的一步（研究 / 思考 / 计划书）。长任务：worker 以 --timeout=3600 跑；研究保险丝 60 分钟在 Budget 里。
 */
class RunPmJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 3600;

    public int $tries = 1;

    public function __construct(public readonly int $sessionId) {}

    public function handle(PmOrchestrator $pm): void
    {
        $s = HsPmSession::query()->find($this->sessionId);
        if ($s === null) {
            return;
        }
        $pm->run($s);
    }

    public function failed(Throwable $e): void
    {
        $s = HsPmSession::query()->find($this->sessionId);
        if ($s !== null) {
            app(Emitter::class)->fail($s, 'PM 任务失败：'.$e->getMessage());
        }
    }
}
