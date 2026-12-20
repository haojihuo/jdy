<?php

namespace App\Providers;

use App\Billing\Points;
use App\Billing\QuotaGuard;
use App\Billing\UsageContext;
use App\Billing\UsageRecorder;
use App\Infrastructure\DeepSeek\ChatResult;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(UsageContext::class, fn (): UsageContext => new UsageContext);
        $this->app->singleton(Points::class, fn (): Points => Points::fromConfig());

        $this->app->singleton(DeepSeekClient::class, function (): DeepSeekClient {
            $client = new DeepSeekClient(config('deepseek'));
            // 每次模型调用落一行账（谁的、哪个场景由 UsageContext 决定；没有企业上下文就不记）
            $client->onUsage(fn (ChatResult $result) => $this->app->make(UsageRecorder::class)->record($result));
            // 调模型之前在执行层再判一次额度（门禁清单漏掉的入口也拦得住，见 QuotaGuard）
            $client->beforeCall(fn () => $this->app->make(QuotaGuard::class)->beforeModelCall());

            return $client;
        });
        // 契约 37：规划方（D2）的实现；类不在时不绑，接口回「还没有准备好」
        if (class_exists($planner = 'App\\Domain\\CubeBuild\\Plan\\BlueprintCubePlanner')) {
            $this->app->bind(\App\Domain\CubeBuild\Contracts\CubePlanner::class, $planner);
        }
        // 小工具看图用的客户端（主供应商是 DeepSeek 时借智谱 glm-4.6v），见 config/tools.php 的 vision 段
        $this->app->singleton(\App\Tools\Runtime\VisionProvider::class, fn (): \App\Tools\Runtime\VisionProvider => new \App\Tools\Runtime\VisionProvider($this->app));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // 队列 worker 是常驻进程：每个任务开跑前清掉上一任务留下的记账上下文，由任务自己重新设置
        Queue::before(function (): void {
            $this->app->make(UsageContext::class)->clear();
            // Y4（契约 24；A4 C7）：常驻 worker 每个任务开跑前同步一次平台库里的额度 / 限流 / SSE 设置（缓存 30 秒；读不到 = 用 env）
            \App\Domain\PlatformSettings\AiPlatformSettings::apply();
        });
        Queue::after(fn () => $this->app->make(UsageContext::class)->clear());

        // 复测 F15（HK15 · S-A3）：JSON 列存库前兜底。某处把中文切坏了半个字时，以前整条记录存不进去
        // （「Unable to encode attribute [analysis_json]… Malformed UTF-8」），整回合失败、客户没有回复。
        // 现在：正常编码失败且是坏 UTF-8 时，坏字节换成 U+FFFD 再存，并记一条日志方便追源头；其他编码错误照旧失败。
        \Illuminate\Database\Eloquent\Casts\Json::encodeUsing(static function (mixed $value): mixed {
            $json = json_encode($value);
            if ($json === false && json_last_error() === JSON_ERROR_UTF8) {
                \Illuminate\Support\Facades\Log::warning('ai.json.invalid_utf8_scrubbed', ['sample' => mb_substr(mb_scrub((string) json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE), 'UTF-8'), 0, 300)]);
                $json = json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE);
            }

            return $json;
        });
    }
}
