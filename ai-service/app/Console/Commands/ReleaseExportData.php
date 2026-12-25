<?php

namespace App\Console\Commands;

use App\Release\ExportAiDocs;
use App\Release\ExportHardsys;
use Jdy2\Release\Export\ExportCommand;
use Jdy2\Release\Export\Job;

if (! class_exists(ExportCommand::class) && is_file($jdyRelease = dirname(__DIR__, 4).'/packages/jdy-release/load.php')) {
    require_once $jdyRelease;
}
if (! class_exists(ExportCommand::class)) {
    return; // 共用包不在：没有这个命令，服务照常
}

/** 客户整包导出（契约 product/67 §18）：AI 报告和资料、AI 写程序做的系统 */
class ReleaseExportData extends ExportCommand
{
    protected function steps(): array
    {
        return [
            'aidocs' => static fn (Job $job) => app(ExportAiDocs::class)->run($job),
            'hardsys' => static fn (Job $job) => app(ExportHardsys::class)->run($job),
        ];
    }

    protected function estimate(Job $job): int
    {
        return app(ExportAiDocs::class)->estimate($job) + app(ExportHardsys::class)->estimate($job);
    }
}
