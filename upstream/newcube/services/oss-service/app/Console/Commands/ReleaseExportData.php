<?php

namespace App\Console\Commands;

use App\Release\ExportFiles;
use Jdy2\Release\Export\ExportCommand;
use Jdy2\Release\Export\Job;

if (! class_exists(ExportCommand::class) && is_file($jdyRelease = dirname(__DIR__, 6).'/packages/jdy-release/load.php')) {
    require_once $jdyRelease;
}
if (! class_exists(ExportCommand::class)) {
    return; // 共用包不在：没有这个命令，服务照常
}

/** 客户整包导出（契约 product/67 §18）：附件 */
class ReleaseExportData extends ExportCommand
{
    protected function steps(): array
    {
        return [
            'resolve' => static fn (Job $job) => app(ExportFiles::class)->run($job),
            'fetch' => fn (Job $job) => app(ExportFiles::class)->fetch($job, (array) $this->option('base')),
        ];
    }

    protected function estimate(Job $job): int
    {
        return app(ExportFiles::class)->estimate($job);
    }
}
