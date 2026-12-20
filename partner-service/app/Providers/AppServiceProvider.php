<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use ReflectionClass;

/**
 * 契约 §4：自动发现各模块。
 *   - app/Modules/<M>/<M>ServiceProvider.php 存在就注册（模块自己的绑定、事件订阅、配置）；
 *   - app/Modules/<M>/Console/*.php 里的 Artisan 命令自动注册（模块不必自己写 commands()）。
 * 这样后续各包只在自己目录里加文件，不用改这里。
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
        // 企业 / 伙伴 / 平台端：按 (企业, 用户) 限流；内部调用按「调用方服务名 + 企业」限流，额度大得多
        RateLimiter::for('partner-api', fn (Request $r) => Limit::perMinute((int) config('partner.rate.api', 240))
            ->by('u:'.$r->attributes->get('company_id', 0).':'.$r->attributes->get('user_id', $r->ip())));
        RateLimiter::for('partner-internal', fn (Request $r) => Limit::perMinute((int) config('partner.rate.internal', 6000))
            ->by('s:'.($r->attributes->get('service') ?: $r->ip()).':'.(int) ($r->headers->get('X-Company-Id') ?: $r->input('company_id', 0))));

        if ($this->app->runningInConsole()) {
            $this->commands($this->moduleCommands());
        }
    }

    /** @return list<string> */
    private function moduleDirs(): array
    {
        $dirs = glob(app_path('Modules/*'), GLOB_ONLYDIR) ?: [];
        sort($dirs, SORT_STRING);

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
