<?php

namespace App\Console\Commands;

use App\Release\ExportBoards;
use App\Release\ExportForms;
use App\Release\ExportMaps;
use App\Release\ExportOrg;
use App\Release\ExportQrCodes;
use Jdy2\Release\Export\ExportCommand;
use Jdy2\Release\Export\Job;

if (! class_exists(ExportCommand::class) && is_file($jdyRelease = dirname(__DIR__, 6).'/packages/jdy-release/load.php')) {
    require_once $jdyRelease;
}
if (! class_exists(ExportCommand::class)) {
    return; // 共用包不在：没有这个命令，服务照常
}

/** 客户整包导出（契约 product/67 §18）：组织人员、表单数据、看板、二维码、地图 */
class ReleaseExportData extends ExportCommand
{
    protected function steps(): array
    {
        return [
            'org' => static fn (Job $job) => app(ExportOrg::class)->run($job),
            'forms' => static fn (Job $job) => app(ExportForms::class)->run($job),
            'boards' => static fn (Job $job) => app(ExportBoards::class)->run($job),
            'qrcodes' => static fn (Job $job) => app(ExportQrCodes::class)->run($job),
            'maps' => static fn (Job $job) => app(ExportMaps::class)->run($job),
        ];
    }

    protected function estimate(Job $job): int
    {
        return app(ExportForms::class)->estimate($job);
    }
}
