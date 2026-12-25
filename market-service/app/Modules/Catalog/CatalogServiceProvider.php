<?php

namespace App\Modules\Catalog;

use App\Modules\Catalog\Services\ProductStateMachine;
use App\Modules\Catalog\Services\VersionRecall;
use App\Modules\Core\Services\DualReview;
use App\Modules\Core\Services\MarketEvents;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;

final class CatalogServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // MI sign.done：签名会改字节 → 版本的 package_sha256 换成签名包的 sha（MI.md §3 ③）。按未签名 sha 匹配，重放幂等
        MarketEvents::on('installer.sign.done', static function (string $type, array $p): void {
            $d = (array) ($p['data'] ?? []);
            $old = (string) ($d['unsigned_sha256'] ?? '');
            $new = (string) ($d['package_sha256'] ?? '');
            if (! preg_match('/^[a-f0-9]{64}$/', $old) || ! preg_match('/^[a-f0-9]{64}$/', $new) || $old === $new) {
                return;
            }
            DB::table('mkt_product_versions')->where('package_sha256', $old)->update(['package_sha256' => $new, 'signed_at' => now(), 'updated_at' => now()]);
        });
        DualReview::executor('PRODUCT_FORCE_DELIST', static function (array $p, object $req) {
            app(ProductStateMachine::class)->transition((int) $p['product_id'], 'FORCE_DELISTED', (string) $req->reason, (int) $req->reviewer_id, ['review_id' => (int) $req->id]);

            return ['product_id' => (int) $p['product_id'], 'status' => 'FORCE_DELISTED'];
        });
        DualReview::executor('PRODUCT_RECALL', static function (array $p, object $req) {
            return app(VersionRecall::class)->run((int) $p['product_id'], (int) $p['version_id'], (string) $req->reason, (int) $req->reviewer_id, ['review_id' => (int) $req->id],
                ! empty($p['stop_sale']), isset($p['public_reason']) ? (string) $p['public_reason'] : null);
        });
    }
}
