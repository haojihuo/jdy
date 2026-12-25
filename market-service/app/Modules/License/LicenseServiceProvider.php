<?php

namespace App\Modules\License;

use App\Modules\Core\Services\DualReview;
use App\Modules\Core\Services\MarketEvents;
use App\Modules\License\Fulfillers\EntitleFulfiller;
use App\Modules\License\Fulfillers\InstallFulfiller;
use App\Modules\License\Listeners\PartnerLifecycle;
use App\Modules\License\Services\Installations;
use App\Modules\License\Services\Licenses;
use App\Modules\Trade\Services\Fulfillers;
use Illuminate\Support\ServiceProvider;

final class LicenseServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Licenses::class);
    }

    public function boot(): void
    {
        Fulfillers::register('INSTALL', InstallFulfiller::class);
        Fulfillers::register('ENTITLE', EntitleFulfiller::class);

        // installer 投进来的安装事件（installer-events 统一加了 installer. 前缀）
        MarketEvents::on('installer.installation.*', static fn (string $type, array $p) => app(Installations::class)->onInstallerEvent(substr($type, strlen('installer.')), $p));
        // 整行退款且需要卸载 → 派卸载（导出保留 30 天）
        MarketEvents::on('trade.line.refunded', static function (string $type, array $p) {
            if (! empty($p['full']) && ($p['uninstall'] ?? true)) {
                $line = \Illuminate\Support\Facades\DB::table('mkt_order_lines')->where('id', (int) $p['line_id'])->first(['license_id', 'fulfill_type']);
                if ($line?->license_id && \App\Modules\Refund\Services\RefundPrep::ownsWholeLicense($line)) { // 续费、单个功能的退款不能把整个应用卸掉
                    app(Installations::class)->uninstallForRefund((int) $line->license_id, '订单退款');
                }
            }
        });
        MarketEvents::on('partner.membership.*', [PartnerLifecycle::class, 'handle']);

        DualReview::executor('LICENSE_GRANT', static function (array $p, object $req) {
            $id = app(Licenses::class)->grant(['company_id' => (int) $p['company_id'], 'product_id' => (int) $p['product_id'], 'sku_id' => $p['sku_id'] ?? null,
                'type' => $p['type'], 'mode' => $p['mode'], 'source' => 'ADMIN', 'source_ref' => 'admin:'.$req->id, 'expires_at' => $p['expires_at'] ?? null,
                'seats' => $p['seats'] ?? null, 'meta' => ['review_id' => (int) $req->id, 'reason' => $req->reason]]);

            return ['license_id' => $id];
        });
        DualReview::executor('LICENSE_REVOKE', static function (array $p, object $req) {
            app(Licenses::class)->revoke((int) $p['license_id'], 'REVOKED', (string) $req->reason, (int) $req->reviewer_id);
            app(Installations::class)->uninstallForRefund((int) $p['license_id'], '平台撤销授权');

            return ['license_id' => (int) $p['license_id'], 'state' => 'REVOKED'];
        });
    }
}
