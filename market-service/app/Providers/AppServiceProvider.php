<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use ReflectionClass;

/**
 * 市场契约 §4.1：自动发现各模块（照 partner-service）。
 *   - app/Modules/<M>/<M>ServiceProvider.php 存在就注册（模块自己的绑定、事件订阅、执行器）；
 *   - app/Modules/<M>/Console/*.php 里的 Artisan 命令自动注册。
 * 模块按目录名排序注册，所以 Core 的默认实现（bindIf）先挂，后面 MB / MS2 的模块用 bind 覆盖即可。
 * 第 2 波各包只在自己目录里加文件，不改这里。
 */
class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach ($this->moduleDirs() as $dir) {
            $m = basename($dir);
            $class = 'App\\Modules\\'.$m.'\\'.$m.'ServiceProvider';
            if (is_file($dir.'/'.$m.'ServiceProvider.php') && class_exists($class)) {
                $this->app->register($class);
            }
        }
    }

    public function boot(): void
    {
        // 企业 / 伙伴 / 平台端按 (企业, 用户) 限流；内部调用按「调用方服务名 + 企业」限流，一家刷不掉别家的额度
        RateLimiter::for('market-api', fn (Request $r) => Limit::perMinute((int) config('market.rate.api', 300))
            ->by('u:'.$r->attributes->get('company_id', 0).':'.$r->attributes->get('user_id', $r->ip())));
        RateLimiter::for('market-internal', fn (Request $r) => Limit::perMinute((int) config('market.rate.internal', 12000))
            ->by('s:'.($r->attributes->get('service') ?: $r->ip()).':'.(int) ($r->headers->get('X-Company-Id') ?: $r->input('company_id', 0))));

        if ($this->app->runningInConsole()) {
            $this->commands($this->moduleCommands());
        }
    }

    /** @return list<string> */
    private function moduleDirs(): array
    {
        $dirs = glob(app_path('Modules/*'), GLOB_ONLYDIR) ?: [];
        // Core 永远第一个注册（其他模块依赖它的静态注册表与默认绑定），其余按名字排序
        usort($dirs, static fn (string $a, string $b) => [basename($a) !== 'Core', $a] <=> [basename($b) !== 'Core', $b]);

        return $dirs;
    }

    /** @return list<class-string> */
    private function moduleCommands(): array
    {
        $out = [];
        foreach ($this->moduleDirs() as $dir) {
            foreach (glob($dir.'/Console/*.php') ?: [] as $file) {
                $class = 'App\\Modules\\'.basename($dir).'\\Console\\'.basename($file, '.php');
                if (class_exists($class) && is_subclass_of($class, Command::class) && ! (new ReflectionClass($class))->isAbstract()) {
                    $out[] = $class;
                }
            }
        }

        return $out;
    }
}
