<?php

namespace App\Modules\Promo\Console;

use App\Modules\Promo\Services\PromoEngine;
use Illuminate\Console\Command;

final class PromoSweepCommand extends Command
{
    protected $signature = 'market:promo-sweep';

    protected $description = '活动到期结束、过期券作废';

    public function handle(PromoEngine $promo): int
    {
        $this->line(json_encode($promo->sweep()));

        return self::SUCCESS;
    }
}
