<?php

namespace App\Domain\CubeBuild;

use App\Domain\CubeBuild\Models\CubeEvent;
use App\Domain\CubeBuild\Models\CubeRun;

/** 搭建事件（契约 37 · 6.10）：写一行，前端按游标来取 */
final class CubeEvents
{
    /** @param array<string, mixed> $data */
    public static function emit(CubeRun $run, string $type, array $data = []): void
    {
        CubeEvent::query()->create(['company_id' => $run->company_id, 'run_id' => $run->id, 'type' => $type, 'data_json' => $data, 'created_at' => now()]);
    }

    public static function status(CubeRun $run): void
    {
        self::emit($run, 'run.status', ['status' => $run->status, 'pause_reason' => $run->pause_reason, 'pause_text' => $run->pause_text]);
    }
}
