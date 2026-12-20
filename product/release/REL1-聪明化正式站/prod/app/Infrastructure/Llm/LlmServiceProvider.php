<?php

namespace App\Infrastructure\Llm;

use App\Domain\Generation\Chat\IntentRouter;
use Illuminate\Support\ServiceProvider;

/**
 * 模型层的容器注册（契约 17 · A1，AG1）。bootstrap/providers.php 末尾追加一行注册它。
 *
 *  - ModelRegistry / ModelHealth 单例：非 legacy 端点的客户端按 id 缓存在 registry 里；
 *  - ModelGateway 不做单例（purpose() 返回副本，本身无状态，状态都在 registry / health / 缓存里）；
 *  - IntentRouter 的 $client 参数是 DeepSeekClient|ModelGateway 联合类型（单元测试直接传假客户端），
 *    容器解析联合类型要靠上下文绑定，这里给它 ModelGateway。
 */
class LlmServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ModelRegistry::class, fn ($app): ModelRegistry => new ModelRegistry($app));
        $this->app->singleton(ModelHealth::class, fn ($app): ModelHealth => new ModelHealth($app->make(ModelRegistry::class)));
        $this->app->when(IntentRouter::class)->needs('$client')->give(fn ($app) => $app->make(ModelGateway::class));
    }
}
