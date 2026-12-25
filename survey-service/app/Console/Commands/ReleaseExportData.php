<?php

namespace App\Console\Commands;

use App\Release\ExportQrImages;
use App\Release\ExportSurveys;
use Jdy2\Release\Export\ExportCommand;
use Jdy2\Release\Export\Job;

if (! class_exists(ExportCommand::class) && is_file($jdyRelease = dirname(__DIR__, 4).'/packages/jdy-release/load.php')) {
    require_once $jdyRelease;
}
if (! class_exists(ExportCommand::class)) {
    return; // 共用包不在：没有这个命令，服务照常
}

/** 客户整包导出（契约 product/67 §18）：问卷和答卷；二维码图片也在这里画（只有这个服务装了画二维码的程序） */
class ReleaseExportData extends ExportCommand
{
    protected function steps(): array
    {
        return [
            'survey' => static fn (Job $job) => app(ExportSurveys::class)->run($job),
            'qrimages' => static fn (Job $job) => app(ExportQrImages::class)->run($job),
        ];
    }

    protected function estimate(Job $job): int
    {
        return app(ExportSurveys::class)->estimate($job);
    }
}
