<?php

namespace App\Modules\Govern;

use App\Modules\Core\Services\DualReview;
use App\Modules\Govern\Services\Actions;
use App\Modules\Govern\Services\Disposals;
use App\Modules\Govern\Services\ProductBoard;
use Illuminate\Support\ServiceProvider;

/** 商品处理类动作的执行器。召回在 Catalog 注册、终止联合协议在 Joint 注册；强制下架（旧动作）由这里接管，等于「下架 + 一般违规」 */
final class GovernServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        ProductBoard::forget();
        foreach ([Actions::OFF_SHELF => 'offShelf', Actions::FORCE_DELIST => 'offShelf', Actions::PAUSE => 'pause', Actions::RELIST => 'relist', Actions::FORCE_DELETE => 'forceDelete', Actions::RESTORE => 'restore'] as $action => $method) {
            DualReview::executor($action, static fn (array $payload, object $req): array => app(Disposals::class)->{$method}($payload, $req));
        }
    }
}
