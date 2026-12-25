<?php

namespace App\Modules\Refund\Console;

use App\Modules\Refund\Services\RefundPrep;
use Illuminate\Console\Command;

final class RefundPrepCommand extends Command
{
    protected $signature = 'market:refund-prep';

    protected $description = '退款前的停用和卸载：没做完的接着做，卸干净的特批单送去退钱';

    public function handle(RefundPrep $svc): int
    {
        $this->line(json_encode($svc->sweep(), JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
