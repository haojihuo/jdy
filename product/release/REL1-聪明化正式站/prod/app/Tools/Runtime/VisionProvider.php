<?php

namespace App\Tools\Runtime;

use App\Billing\UsageRecorder;
use App\Infrastructure\DeepSeek\ChatResult;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use Illuminate\Contracts\Foundation\Application;

/**
 * 看图的模型客户端。
 *
 * 主供应商是 DeepSeek 时没有多模态模型，带图的小工具借智谱 glm-4.6v（config/tools.php 的 vision 段）。
 * 与主供应商相同（或没单独配 key）就直接复用主客户端，这样测试里的 FakeDeepSeekClient 也能接到视觉调用。
 * 单独建的客户端同样挂 UsageRecorder，照常记账。
 */
class VisionProvider
{
    private ?DeepSeekClient $client = null;

    public function __construct(private readonly Application $app) {}

    public function model(): string
    {
        return trim((string) config('tools.vision_model', ''));
    }

    public function available(): bool
    {
        return $this->model() !== '';
    }

    public function client(): DeepSeekClient
    {
        if ($this->client !== null) {
            return $this->client;
        }
        $vision = (array) config('tools.vision', []);
        $main = $this->app->make(DeepSeekClient::class);
        $separate = ($vision['provider'] ?? '') !== ($vision['main_provider'] ?? '')
            && trim((string) ($vision['api_key'] ?? '')) !== '';
        if (! $separate) {
            return $this->client = $main;
        }

        $cfg = array_merge((array) config('deepseek'), [
            'provider' => $vision['provider'],
            'label' => $vision['label'] ?? $vision['provider'],
            'api_key' => $vision['api_key'],
            'base_url' => $vision['base_url'] ?? '',
            'api_prefix' => $vision['api_prefix'] ?? '',
            'model' => $this->model(),
            'reasoner_model' => $this->model(),
        ]);
        $client = new DeepSeekClient($cfg);
        $client->onUsage(fn (ChatResult $r) => $this->app->make(UsageRecorder::class)->record($r));
        $client->beforeCall(fn () => $this->app->make(\App\Billing\QuotaGuard::class)->beforeModelCall());

        return $this->client = $client;
    }
}
