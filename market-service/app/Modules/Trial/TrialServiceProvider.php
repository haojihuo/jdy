<?php

namespace App\Modules\Trial;

use App\Modules\Core\Services\MarketEvents;
use App\Modules\Core\Services\Outbox;
use App\Modules\Trial\Services\Trials;
use Illuminate\Support\ServiceProvider;

final class TrialServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // 开关 MARKET_DEMO_TRIAL_ENABLED（默认关）并进契约 §0.2 的开关表：Features::on('demo_trial')、menu-context 都能看到
        $this->mergeConfigFrom(__DIR__.'/../Service/config.php', 'market_ms2');
        config(['market.features.demo_trial' => (bool) config('market_ms2.trial.enabled', false)]);
    }

    public function boot(): void
    {
        Outbox::handler('MS2_TRIAL', static fn (array $p) => app(Trials::class)->provision((string) $p['trial_no']));
        MarketEvents::on('installer.installation.*', static fn (string $type, array $p) => app(Trials::class)->onInstallerEvent($type, $p));
    }
}
