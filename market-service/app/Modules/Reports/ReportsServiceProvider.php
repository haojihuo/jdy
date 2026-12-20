<?php

namespace App\Modules\Reports;

use App\Modules\Core\Services\MarketEvents;
use App\Modules\Reports\Services\Reports;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;

final class ReportsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        MarketEvents::on('market.order.paid', static function (string $type, array $p) {
            foreach (DB::table('mkt_order_lines')->where('order_no', (string) $p['order_no'])->get(['id', 'company_id', 'product_id']) as $l) {
                app(Reports::class)->track('PAY', (int) $l->company_id, (int) $l->product_id, 'line:'.$l->id);
            }
        });
    }
}
