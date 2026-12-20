<?php

namespace App\Modules\Quote\Console;

use App\Modules\Quote\Services\Quotes;
use Illuminate\Console\Command;

final class QuoteSweepCommand extends Command
{
    protected $signature = 'market:quote-sweep';

    protected $description = '询价：报价与需求单到期失效';

    public function handle(Quotes $svc): int
    {
        $this->line(json_encode($svc->sweep()));

        return self::SUCCESS;
    }
}
