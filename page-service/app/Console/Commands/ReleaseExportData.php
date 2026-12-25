<?php

namespace App\Console\Commands;

use App\Release\ExportPages;
use Jdy2\Release\Export\ExportCommand;
use Jdy2\Release\Export\Job;

if (! class_exists(ExportCommand::class) && is_file($jdyRelease = dirname(__DIR__, 4).'/packages/jdy-release/load.php')) {
    require_once $jdyRelease;
}
if (! class_exists(ExportCommand::class)) {
    return; // 共用包不在：没有这个命令，服务照常
}

/** 客户整包导出（契约 product/67 §18）：自定义页面 */
class ReleaseExportData extends ExportCommand
{
    protected function steps(): array
    {
        return ['pages' => static fn (Job $job) => app(ExportPages::class)->run($job)];
    }

    protected function estimate(Job $job): int
    {
        return app(ExportPages::class)->estimate($job);
    }
}
