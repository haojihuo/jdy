<?php

namespace App\Market;

use App\Market\Console\MarketEvents;
use App\Market\Console\StoreFitReady;
use App\Market\Console\UndoHeal;
use App\Market\Http\RequireMarketToken;
use App\Market\Ports\PortFactory;
use App\Market\Services\DataExporter;
use App\Market\Services\Installations;
use App\Market\Services\InstallService;
use App\Market\Services\Lifecycle;
use App\Market\Services\MarketTasks;
use App\Market\Services\ReviewGates;
use App\Market\Services\ReviewSandbox;
use App\Market\Support\MarketClient;
use App\Market\Support\PackageRepository;
use App\Market\Support\SandboxRegistry;
use App\Market\Tasks;
use App\Tasks\LaneRegistry;
use App\Tasks\TaskRegistry;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

/**
 * 应用市场安装器增量（MI）。W1 的 AppServiceProvider 发现本文件就注册；routes/market.php 由 W1 的 bootstrap 加载。
 * 通道（契约 §5.3）：market（企业安装类 8 种，加企业写锁）、review（上架审核 5 种）。通道名额以 W1 的 config('installer.lanes') 为准。
 */
final class MarketServiceProvider extends ServiceProvider
{
    public const MARKET_KINDS = [
        'install' => Tasks\InstallHandler::class,
        'bundle_install' => Tasks\BundleInstallHandler::class,
        'upgrade' => Tasks\UpgradeHandler::class,
        'upgrade_rollback' => Tasks\UpgradeRollbackHandler::class,
        'repair' => Tasks\RepairHandler::class,
        'uninstall' => Tasks\UninstallHandler::class,
        'license_enforce' => Tasks\LicenseEnforceHandler::class,
        'data_export' => Tasks\DataExportHandler::class,
    ];

    public const REVIEW_KINDS = [
        'package_export' => Tasks\PackageExportHandler::class,
        'package_verify' => Tasks\PackageVerifyHandler::class,
        'smoke_install' => Tasks\SmokeInstallHandler::class,
        'upgrade_drill' => Tasks\UpgradeDrillHandler::class,
        'package_sign' => Tasks\PackageSignHandler::class,
    ];

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config/market.php', 'installer_market');
        foreach ([PackageRepository::class, MarketClient::class, SandboxRegistry::class, PortFactory::class, Installations::class, InstallService::class, Lifecycle::class,
            DataExporter::class, ReviewGates::class, ReviewSandbox::class, MarketTasks::class] as $c) {
            $this->app->singleton($c);
        }
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->app->make(Router::class)->aliasMiddleware('installer.market_token', RequireMarketToken::class);

        /** @var TaskRegistry $reg */
        $reg = $this->app->make(TaskRegistry::class);
        foreach (self::MARKET_KINDS as $kind => $class) {
            $reg->registerKind($kind, $class, 'market');
        }
        foreach (self::REVIEW_KINDS as $kind => $class) {
            $reg->registerKind($kind, $class, 'review');
        }
        $lanes = (array) config('installer.lanes', []);
        /** @var LaneRegistry $lr */
        $lr = $this->app->make(LaneRegistry::class);
        $lr->register('market', (int) ($lanes['market'] ?? config('installer_market.lanes.market', 2)), array_keys(self::MARKET_KINDS), true);
        // review：export / verify / sign 只读（处理器 writeCompanyId=0）；smoke / drill 锁沙箱企业
        $lr->register('review', (int) ($lanes['review'] ?? config('installer_market.lanes.review', 1)), array_keys(self::REVIEW_KINDS), true);

        if ($this->app->runningInConsole()) {
            $this->commands([MarketEvents::class, StoreFitReady::class, UndoHeal::class]);
        }
    }
}
