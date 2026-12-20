<?php

namespace App\Modules\Coop;

use App\Modules\Coop\Console\CoopRun;
use App\Modules\Coop\Listeners\CoopEventListener;
use App\Modules\Coop\Ports\BillingPort;
use App\Modules\Coop\Ports\CompanyPort;
use App\Modules\Coop\Ports\CoreEventPort;
use App\Modules\Coop\Ports\CoreNotifyPort;
use App\Modules\Coop\Ports\CorePartnerPort;
use App\Modules\Coop\Ports\DefaultScorePort;
use App\Modules\Coop\Ports\EventPort;
use App\Modules\Coop\Ports\HttpBillingPort;
use App\Modules\Coop\Ports\NotifyPort;
use App\Modules\Coop\Ports\PartnerPort;
use App\Modules\Coop\Ports\RoCompanyPort;
use App\Modules\Coop\Ports\ScorePort;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * D 模块注册：配置、只读库连接、依赖端口、事件订阅、命令。
 * A 的 AppServiceProvider 自动注册本类；routes/modules/coop.php、控制器构造、Schedule 里的 ensureRegistered() 只是兜底（幂等）。
 */
final class CoopServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config.php', 'coop');
        // 端口用 bind（每次解析新实例），测试里用 instance() 换成假实现
        foreach ([
            PartnerPort::class => CorePartnerPort::class, ScorePort::class => DefaultScorePort::class, BillingPort::class => HttpBillingPort::class,
            NotifyPort::class => CoreNotifyPort::class, EventPort::class => CoreEventPort::class, CompanyPort::class => RoCompanyPort::class,
        ] as $abs => $impl) {
            if (! $this->app->bound($abs)) {
                $this->app->scoped($abs, $impl);
            }
        }
        $this->registerRoConnection();
    }

    private function registerRoConnection(): void
    {
        $cfg = $this->app['config'];
        if ($cfg->get('database.connections.coop_ro')) {
            return;
        }
        $ro = (array) $cfg->get('coop.ro');
        $cfg->set('database.connections.coop_ro', [
            'driver' => 'mysql', 'host' => $ro['host'] ?? '127.0.0.1', 'port' => $ro['port'] ?? '3306', 'unix_socket' => $ro['socket'] ?? '',
            'database' => $ro['central_db'] ?? 'jdy2_newcube_company', 'username' => $ro['username'] ?? '', 'password' => $ro['password'] ?? '',
            'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true, 'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? [\PDO::ATTR_TIMEOUT => 3] : [],
        ]);
    }

    public function boot(): void
    {
        // A 的进程内事件（契约 §4）：优先用 PartnerEvents::on（失败会标 FAILED 并由 A 重派）；A 未交付时退回直接监听事件类
        $bus = 'App\\Modules\\Core\\Events\\PartnerEvents';
        if (class_exists($bus) && method_exists($bus, 'on')) {
            foreach (['membership.*', 'score.*', 'partner.score*', 'partner.band*', 'partner.tag*', 'partner.plan*', 'penalty.*', 'flow.action.homepage_draft'] as $pattern) {
                $bus::on($pattern, [CoopEventListener::class, 'handle']);
            }
        } else {
            Event::listen('App\\Modules\\Core\\Events\\PartnerEvent', [CoopEventListener::class, 'handle']);
        }
        // 命令由 A 的 AppServiceProvider 自动注册（app/Modules/<M>/Console）；A 未注册时（兜底注册路径）这里补
        if ($this->app->runningInConsole() && ! class_exists('App\\Providers\\AppServiceProvider')) {
            $this->commands([CoopRun::class]);
        }
        // 平台伙伴报表（A：PartnerAdminController::report）
        $admin = 'App\\Modules\\Core\\Http\\Controllers\\Admin\\PartnerAdminController';
        if (class_exists($admin) && method_exists($admin, 'report')) {
            $admin::report('coop', [\App\Modules\Coop\Services\CoopReports::class, 'coop']);
            $admin::report('directory', [\App\Modules\Coop\Services\CoopReports::class, 'directory']);
        }
    }

    /** routes/modules/coop.php 调用：A 没自动注册本模块时补注册 */
    public static function ensureRegistered(): void
    {
        $app = app();
        if (! $app->getProvider(self::class)) {
            $app->register(self::class);
        }
    }
}
