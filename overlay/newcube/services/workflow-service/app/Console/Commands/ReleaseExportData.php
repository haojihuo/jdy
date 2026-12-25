<?php

namespace App\Console\Commands;

use App\Release\ExportDesigns;
use App\Release\ExportFlows;
use Jdy2\Release\Export\ExportCommand;
use Jdy2\Release\Export\Job;

if (! class_exists(ExportCommand::class) && is_file($jdyRelease = dirname(__DIR__, 6).'/packages/jdy-release/load.php')) {
    require_once $jdyRelease;
}
if (! class_exists(ExportCommand::class)) {
    return; // 共用包不在：没有这个命令，服务照常
}

/** 客户整包导出（契约 product/67 §18）：审批记录、流程设计 */
class ReleaseExportData extends ExportCommand
{
    protected function steps(): array
    {
        return [
            'flows' => static fn (Job $job) => app(ExportFlows::class)->run($job),
            'designs' => static fn (Job $job) => app(ExportDesigns::class)->run($job),
        ];
    }

    protected function estimate(Job $job): int
    {
        return app(ExportFlows::class)->estimate($job);
    }
}
