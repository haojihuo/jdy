<?php

namespace App\Modules\Pricing;

use App\Modules\Core\Contracts\PricingResolver;
use App\Modules\Core\Services\DualReview;
use App\Modules\Core\Services\MarketEvents;
use App\Modules\Pricing\Services\PolicyResolver;
use App\Modules\Pricing\Services\PricingEngine;
use App\Modules\Pricing\Services\RuleStore;
use Illuminate\Support\ServiceProvider;

/**
 * MB · Pricing：用 bind（不是 bindIf）覆盖 MA 在 Core 里 bindIf 挂的 ListPricePricingResolver——Core 永远先注册，所以这里后注册的生效。
 * 规则发布走双人审核执行器 PRICE_RULE_PUBLISH；审核单被驳回时规则退回草稿。
 */
final class PricingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        PolicyResolver::flush(); // 静态缓存：每次建应用（每个请求 / 每个测试）重新加载生效规则
        $this->app->bind(PricingResolver::class, PricingEngine::class);
    }

    public function boot(): void
    {
        DualReview::executor(RuleStore::PUBLISH_ACTION, static fn (array $payload, object $req) => app(RuleStore::class)->publish($payload, $req));
        MarketEvents::on('core.dual_review.rejected', static function (string $type, array $p) {
            if (($p['action'] ?? '') === RuleStore::PUBLISH_ACTION) {
                app(RuleStore::class)->onReviewRejected((int) ($p['payload']['rule_id'] ?? 0));
            }
        });
    }
}
