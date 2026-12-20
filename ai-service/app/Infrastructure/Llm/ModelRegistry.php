<?php

namespace App\Infrastructure\Llm;

use App\Billing\QuotaGuard;
use App\Billing\UsageRecorder;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use Illuminate\Contracts\Container\Container;

/**
 * 读 config/ai_models.php：每个用途有哪些端点、端点配没配好，并给每个端点一个客户端。
 *
 * legacy 每次都从容器现取 DeepSeekClient（测试里 app->instance() 换成假客户端也能接上，且挂着原来的记账 / 判额钩子）；
 * 其它端点按 id 各建一个 DeepSeekClient（同一套 OpenAI 兼容实现，供应商差异在 buildPayload 里），挂上同样的钩子。
 */
class ModelRegistry
{
    public const PURPOSES = ['chat', 'fast', 'vision', 'file', 'search', 'agent', 'guide'];

    /** @var array<string, DeepSeekClient> */
    private array $clients = [];

    public function __construct(private readonly Container $app) {}

    /** @return array<string, mixed> */
    public function cfg(): array
    {
        return (array) config('ai_models', []);
    }

    /** @return array<string, array<string, mixed>> */
    public function providers(): array
    {
        return (array) ($this->cfg()['providers'] ?? []);
    }

    /** @return array<string, mixed> */
    public function provider(string $name): array
    {
        return (array) ($this->providers()[$name] ?? []);
    }

    /**
     * 这个用途在配置里写的全部端点（不管配没配密钥），按先后。
     *
     * @return list<Endpoint>
     */
    public function declared(string $purpose): array
    {
        $raw = (array) (($this->cfg()['purposes'] ?? [])[$purpose] ?? ($purpose === 'agent' ? ['legacy'] : []));
        $legacyLabel = (string) config('deepseek.label', 'DeepSeek');
        $out = [];
        $seen = [];
        foreach ($raw as $item) {
            $ep = Endpoint::parse((string) $item, $this->providers(), $legacyLabel);
            if ($ep !== null && ! isset($seen[$ep->id])) {
                $seen[$ep->id] = true;
                $out[] = $ep;
            }
        }

        return $out;
    }

    /**
     * 能用的端点：没配密钥的跳过。legacy 总是留着（它没配 key 时由它自己报「未配置」，与接入前一致）。
     *
     * @return list<Endpoint>
     */
    public function chain(string $purpose): array
    {
        return array_values(array_filter($this->declared($purpose), fn (Endpoint $e): bool => $e->isLegacy() || $this->hasKey($e)));
    }

    /**
     * 工作台对话框能选的模型（契约 30 · 2.3）：对外别名 → 内部端点。没配密钥的、平台没放开的不出现；
     * 两个别名落到同一个端点时只留第一个。
     *
     * @return array<string, array{key: string, label: string, hint: string, endpoint: Endpoint}>
     */
    public function studioModels(): array
    {
        $cfg = (array) ($this->cfg()['studio'] ?? []);
        $models = (array) ($cfg['models'] ?? []);
        $legacyProvider = $this->legacy()->provider();
        $out = [];
        $seen = [];

        foreach ((array) ($cfg['enabled'] ?? []) as $key) {
            $m = $models[$key] ?? null;
            if (! is_array($m)) {
                continue;
            }
            $raw = ($m['provider'] ?? '') === $legacyProvider ? 'legacy' : (string) ($m['endpoint'] ?? '');
            $e = Endpoint::parse($raw, $this->providers(), (string) config('deepseek.label', 'DeepSeek'));
            if ($e === null || isset($seen[$e->id]) || ! $this->hasKey($e)) {
                continue;
            }
            $seen[$e->id] = true;
            $out[(string) $key] = ['key' => (string) $key, 'label' => (string) ($m['label'] ?? $key), 'hint' => (string) ($m['hint'] ?? ''), 'endpoint' => $e];
        }

        return $out;
    }

    public function hasKey(Endpoint $e): bool
    {
        if ($e->isLegacy()) {
            return $this->legacy()->isConfigured();
        }

        return trim((string) ($this->provider($e->provider)['api_key'] ?? '')) !== '';
    }

    public function legacy(): DeepSeekClient
    {
        return $this->app->make(DeepSeekClient::class);
    }

    /** 端点对应的客户端（legacy 现取；其余按 id 缓存） */
    public function client(Endpoint $e): DeepSeekClient
    {
        if ($e->isLegacy()) {
            return $this->legacy();
        }

        return $this->clients[$e->id] ??= $this->build($e);
    }

    /** 测试用：给某个端点塞一个客户端（比如带 MockHandler 的真客户端，或假客户端） */
    public function useClient(string $endpointId, DeepSeekClient $client): void
    {
        $this->clients[$endpointId] = $client;
    }

    /** 端点的「日常型号 / 推理型号」，用来把调用方写死的 model 换成目标端点自己的 */
    public function modelsOf(Endpoint $e): array
    {
        $client = $this->client($e);

        return array_values(array_unique(array_filter([$client->defaultModel(), $client->reasonerModel(), $client->agentModel()])));
    }

    /** 端点的连接配置（给文件 / 搜索这类非 chat 接口用） */
    public function connection(Endpoint $e): array
    {
        $p = $this->provider($e->provider);
        $prefix = trim((string) ($p['api_prefix'] ?? ''), '/');

        return [
            'base' => rtrim((string) ($p['base_url'] ?? ''), '/').($prefix !== '' ? '/'.$prefix : ''),
            'api_key' => (string) ($p['api_key'] ?? ''),
            'timeout' => (int) ($p['timeout'] ?? config('deepseek.timeout', 120)),
            'connect_timeout' => (int) config('deepseek.connect_timeout', 10),
        ];
    }

    private function build(Endpoint $e): DeepSeekClient
    {
        $p = $this->provider($e->provider);
        $base = (array) config('deepseek', []);
        $cfg = [
            'provider' => $e->provider,
            'label' => (string) ($p['label'] ?? $e->provider),
            'api_key' => (string) ($p['api_key'] ?? ''),
            'base_url' => rtrim((string) ($p['base_url'] ?? ''), '/'),
            'api_prefix' => (string) ($p['api_prefix'] ?? ''),
            'model' => $e->model,
            'reasoner_model' => (string) (($p['reasoner_model'] ?? '') ?: $e->model),
            'agent_model' => $e->model,
            'agent_fallback_model' => $e->model,
            'register_label' => false,
            'effort' => (string) ($p['effort'] ?? ''),
            'reasoner_effort' => (string) ($p['reasoner_effort'] ?? ''),
            'json_mode' => (bool) ($p['json_mode'] ?? true),
            'allow_temperature' => (bool) ($p['allow_temperature'] ?? false),
        ];
        foreach (['timeout', 'connect_timeout', 'first_token_timeout', 'request_time_limit', 'max_tokens', 'temperature', 'max_attempts', 'fields_concurrency', 'agent_thinking', 'agent_reasoning_effort', 'agent_max_tokens', 'agent_fast_thinking'] as $k) {
            $cfg[$k] = $p[$k] ?? $base[$k] ?? null;
        }
        $cfg['timeout'] ??= 120;
        $cfg['connect_timeout'] ??= 10;
        $cfg['request_time_limit'] ??= 600;
        $cfg['max_tokens'] ??= 8192;
        $cfg['temperature'] ??= 0.2;
        $cfg['max_attempts'] ??= 2;
        $cfg['fields_concurrency'] ??= 4;

        $client = new DeepSeekClient($cfg);
        // 与 AppServiceProvider 给原客户端挂的一样：每次调用落账（按实际型号的系数），调用前在执行层判额
        $client->onUsage(fn ($result) => $this->app->make(UsageRecorder::class)->record($result));
        $client->beforeCall(fn () => $this->app->make(QuotaGuard::class)->beforeModelCall());

        return $client;
    }
}
