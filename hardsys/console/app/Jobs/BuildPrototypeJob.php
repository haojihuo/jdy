<?php

namespace App\Jobs;

use App\Models\HsPmSession;
use App\Models\HsPrototype;
use App\Proto\ProtoOrchestrator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * 生成一版设计级原型（规格 → 页面 → 构建 → 截图 → 打分 → 自修正）。
 * 实测 8 页首轮约 35 分钟、每轮修正约 25 分钟；超时按 2 小时给（worker --timeout / DB_QUEUE_RETRY_AFTER 同步放大），
 * 编排器自己按 hardsys.proto.time_budget 决定要不要再开一轮修正，不靠这里的超时兜底。
 */
class BuildPrototypeJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 7200;

    public int $tries = 1;

    public function __construct(public readonly int $prototypeId) {}

    public function handle(ProtoOrchestrator $proto): void
    {
        $p = HsPrototype::query()->find($this->prototypeId);
        if ($p !== null) {
            $proto->run($p);
        }
    }

    public function failed(Throwable $e): void
    {
        $p = HsPrototype::query()->find($this->prototypeId);
        $s = $p ? HsPmSession::query()->find($p->session_id) : null;
        if ($p !== null && $s !== null && $p->isBusy()) {
            app(ProtoOrchestrator::class)->fail($s, $p, '原型任务失败：'.$e->getMessage());
        }
    }
}
