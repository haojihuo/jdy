<?php

namespace App\Infrastructure\Llm;

use App\Infrastructure\DeepSeek\ChatResult;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Infrastructure\DeepSeek\DeepSeekException;
use App\Domain\Generation\Turn\ReasoningRelay;
use App\Domain\Generation\Turn\TurnContext;
use Illuminate\Support\Facades\Log;

/**
 * 统一模型入口（契约 17 · A1）：按用途路由，主模型不行了自动换备用，并记下实际用了谁。
 *
 * 对外的方法与 DeepSeekClient 同名同参（chat / chatJson / chatJsonConcurrent / stream / streamJsonConcurrent /
 * streamWithTools / isConfigured / defaultModel / reasonerModel / agentModel / provider / providerLabel），
 * 原调用方只把构造参数的类型从 DeepSeekClient 换成 ModelGateway，调用行一个字不改。
 *
 * 用途：
 *   - $gateway->purpose('fast')->chatJson(...)   绑定用途的副本（推荐）
 *   - $gateway->chatJson($messages, ['purpose' => 'fast', ...])   单次指定
 *   - 都不写 = chat
 *
 * 切换规则：
 *   - 只有一个可用端点（没配 Kimi 时就是 legacy）→ 原样转给它，不捕获、不改参数：与接入前逐字节一致；
 *   - 端点调用最终失败（客户端内部已按 max_attempts 重试过）且属于「该换」的错：超时、连不上、5xx、429、
 *     401/402/403、型号不存在、余额不足 / 欠费、Kimi 的参数类 400 → 换下一个；其它供应商的 400、内容被拦 → 原样抛，不换
 *     （见 FailoverPolicy；切换与熔断日志带 reason / reason_text）；
 *   - 流式调用已经吐过字就不换（前端会收到重复内容），原样抛；
 *   - 并发批量：整批先在第一个端点跑，失败且该换的那几条再交给下一个端点；
 *   - 用户在工作台里选了模型 / 打开了深度思考（ModelScope，只影响 chat 用途）：选的端点排最前，失败照样往后换；
 *     深度思考给请求加 deep，并把模型的 reasoning 流经 ReasoningRelay 过滤后推给当前回合；
 *   - 调用方写死的 model（例如 'model' => $gateway->defaultModel()）换到别的端点时自动换成那个端点自己的型号。
 */
class ModelGateway
{
    private ?string $bound = null;

    public function __construct(
        private readonly ModelRegistry $registry,
        private readonly ModelHealth $health,
    ) {}

    /** 绑定用途的副本 */
    public function purpose(string $purpose): static
    {
        $copy = clone $this;
        $copy->bound = in_array($purpose, ModelRegistry::PURPOSES, true) ? $purpose : 'chat';

        return $copy;
    }

    public function registry(): ModelRegistry
    {
        return $this->registry;
    }

    public function health(): ModelHealth
    {
        return $this->health;
    }

    // ---------- 与 DeepSeekClient 同名的查询方法 ----------

    public function isConfigured(?string $purpose = null): bool
    {
        foreach ($this->registry->chain($purpose ?? $this->bound ?? 'chat') as $e) {
            if ($this->registry->hasKey($e)) {
                return true;
            }
        }

        return false;
    }

    /** 下一次调用会先用的端点 */
    public function activeEndpoint(?string $purpose = null): ?Endpoint
    {
        $p = $purpose ?? $this->bound ?? 'chat';

        return $this->endpoints($p)[0] ?? null;
    }

    public function defaultModel(): string
    {
        $e = $this->activeEndpoint();

        return $e === null ? $this->registry->legacy()->defaultModel() : $this->registry->client($e)->defaultModel();
    }

    public function reasonerModel(): string
    {
        $e = $this->activeEndpoint();

        return $e === null ? $this->registry->legacy()->reasonerModel() : $this->registry->client($e)->reasonerModel();
    }

    public function agentModel(): string
    {
        $e = $this->activeEndpoint('agent');

        return $e === null ? $this->registry->legacy()->agentModel() : $this->registry->client($e)->agentModel();
    }

    public function provider(): string
    {
        $e = $this->activeEndpoint();

        return $e === null || $e->isLegacy() ? $this->registry->legacy()->provider() : $e->provider;
    }

    public function providerLabel(): string
    {
        $e = $this->activeEndpoint();

        return $e === null || $e->isLegacy() ? $this->registry->legacy()->providerLabel() : $e->label;
    }

    // ---------- 调用 ----------

    public function chatJson(array $messages, array $options = []): ChatResult
    {
        return $this->chat($messages, $options + ['json' => true]);
    }

    public function chat(array $messages, array $options = []): ChatResult
    {
        if (($m = \App\Domain\Composer\MentionPrompt::open($messages)) !== null) { // E4：配上 @ 的人是谁；没授权外发个人信息时名字换成占位
            return $m->result($this->chat($m->messages, $options));
        }
        $messages = self::scrub($messages);
        [$purpose, $options] = $this->takePurpose($options);
        [$options, $relay] = $this->deepen($purpose, $messages, $options);

        $result = $this->run($purpose, fn (DeepSeekClient $c, Endpoint $e, bool $adapt): ChatResult => $c->chat($messages, $adapt ? $this->adapt($options, $e) : $options));
        // 非流式调用：思考过程是随结果一次拿到的，过滤后一次推给回合（前端自己逐字放）
        $relay?->push((string) $result->reasoningContent);
        $relay?->finish();

        return $result;
    }

    /**
     * 看图（A5）：images 是 data URL（data:image/png;base64,...）列表，走 vision 用途。
     */
    public function vision(array $images, string $prompt, array $options = [], ?string $system = null): ChatResult
    {
        $content = [];
        foreach ($images as $url) {
            $content[] = ['type' => 'image_url', 'image_url' => ['url' => (string) $url]];
        }
        $content[] = ['type' => 'text', 'text' => $prompt];
        $messages = [];
        if ($system !== null && $system !== '') {
            $messages[] = ['role' => 'system', 'content' => $system];
        }
        $messages[] = ['role' => 'user', 'content' => $content];

        return $this->purpose('vision')->chat($messages, $options);
    }

    /**
     * @param  array<string, array{messages: array, options?: array}>  $requests
     * @return array<string, ChatResult|DeepSeekException>
     */
    public function chatJsonConcurrent(array $requests, ?int $concurrency = null, ?callable $onFulfilled = null): array
    {
        if (($m = \App\Domain\Composer\MentionBatch::open($requests)) !== null) { // E4：同 chat()
            return $m->results($this->chatJsonConcurrent($m->requests, $concurrency, $m->fulfilled($onFulfilled)));
        }
        foreach ($requests as $key => $r) {
            $requests[$key]['messages'] = $r['messages'] = self::scrub((array) ($r['messages'] ?? []));
            $purpose = (string) (($r['options'] ?? [])['purpose'] ?? $this->bound ?? 'chat');
            [$options] = $this->deepen($purpose, $r['messages'], (array) ($r['options'] ?? []), count($requests), false);
            if ($options !== [] || isset($r['options'])) {
                $requests[$key]['options'] = $options;
            }
        }

        return $this->batch($requests, $onFulfilled, false, fn (DeepSeekClient $c, array $reqs, ?callable $done): array => $c->chatJsonConcurrent($reqs, $concurrency, $done));
    }

    /**
     * @param  array<string, array{messages: array, options?: array}>  $requests
     * @return array<string, ChatResult|DeepSeekException>
     */
    public function streamJsonConcurrent(
        array $requests,
        callable $onDelta,
        ?callable $onFulfilled = null,
        ?int $concurrency = null,
        ?callable $onTick = null,
    ): array {
        if (($m = \App\Domain\Composer\MentionBatch::open($requests)) !== null) { // E4：同 chat()
            return $m->results($this->streamJsonConcurrent($m->requests, $m->delta($onDelta), $m->fulfilled($onFulfilled), $concurrency, $onTick));
        }
        $relays = [];
        foreach ($requests as $key => $r) {
            $requests[$key]['messages'] = $r['messages'] = self::scrub((array) ($r['messages'] ?? []));
            $purpose = (string) (($r['options'] ?? [])['purpose'] ?? $this->bound ?? 'chat');
            [$options, $relay] = $this->deepen($purpose, $r['messages'], (array) ($r['options'] ?? []), count($requests));
            if ($relay !== null) {
                $options['on_reasoning'] = $relay->push(...);
                $relays[$key] = $relay;
            }
            if ($options !== [] || isset($r['options'])) {
                $requests[$key]['options'] = $options;
            }
        }
        if ($relays !== []) {
            $settled = $onFulfilled;
            $onFulfilled = static function (string $key, ChatResult|DeepSeekException $outcome) use ($settled, $relays): void {
                ($relays[$key] ?? null)?->finish();
                if ($settled !== null) {
                    $settled($key, $outcome);
                }
            };
        }

        $emitted = [];
        $wrappedDelta = static function (string $key, string $delta) use ($onDelta, &$emitted): void {
            $emitted[$key] = true;
            $onDelta($key, $delta);
        };

        return $this->batch(
            $requests,
            $onFulfilled,
            true,
            fn (DeepSeekClient $c, array $reqs, ?callable $done): array => $c->streamJsonConcurrent($reqs, $wrappedDelta, $done, $concurrency, $onTick),
            static function (string $key) use (&$emitted): bool {
                return ! isset($emitted[$key]);
            },
        );
    }

    public function stream(array $messages, callable $onDelta, array $options = []): ChatResult
    {
        if (($m = \App\Domain\Composer\MentionPrompt::open($messages)) !== null) { // E4：同 chat()
            [$push, $finish] = $m->relay($onDelta);
            $result = $this->stream($m->messages, $push, $options);
            $finish();

            return $m->result($result);
        }
        $messages = self::scrub($messages);
        [$purpose, $options] = $this->takePurpose($options);
        [$options, $relay] = $this->deepen($purpose, $messages, $options);
        if ($relay !== null) {
            $options['on_reasoning'] = $relay->push(...);
            // 正文一开口，思考就算说完了：把过滤器里压着的最后半句先放出去
            $inner = $onDelta;
            $onDelta = static function (string $delta) use ($inner, $relay): void {
                $relay->finish();
                $inner($delta);
            };
        }
        $emitted = false;
        $wrapped = static function (string $delta) use ($onDelta, &$emitted): void {
            $emitted = true;
            $onDelta($delta);
        };

        try {
            return $this->run(
                $purpose,
                fn (DeepSeekClient $c, Endpoint $e, bool $adapt): ChatResult => $adapt ? $c->stream($messages, $wrapped, $this->adapt($options, $e)) : $c->stream($messages, $onDelta, $options),
                // 只吐过思考、还没开始正文时可以换备用：正文不会重复，思考接着往下写
                static function () use (&$emitted): bool {
                    return ! $emitted;
                },
            );
        } finally {
            $relay?->finish();
        }
    }

    /**
     * 问数 Agent（默认 agent 用途只配 legacy）。
     */
    public function streamWithTools(array $messages, array $tools, array $callbacks = [], array $options = []): ChatResult
    {
        $messages = self::scrub($messages);
        $purpose = (string) ($options['purpose'] ?? $this->bound ?? 'agent');
        unset($options['purpose']);
        $emitted = false;
        $wrapped = $callbacks;
        foreach (['on_reasoning', 'on_content'] as $k) {
            if (isset($callbacks[$k]) && is_callable($callbacks[$k])) {
                $fn = $callbacks[$k];
                $wrapped[$k] = static function (string $t) use ($fn, &$emitted): void {
                    $emitted = true;
                    $fn($t);
                };
            }
        }

        return $this->run(
            $purpose,
            fn (DeepSeekClient $c, Endpoint $e, bool $adapt): ChatResult => $adapt ? $c->streamWithTools($messages, $tools, $wrapped, $this->adapt($options, $e)) : $c->streamWithTools($messages, $tools, $callbacks, $options),
            static function () use (&$emitted): bool {
                return ! $emitted;
            },
        );
    }

    // ---------- 内部 ----------

    /**
     * 这个用途现在按什么顺序试：平台的主备次序（含手动切换、熔断）→ 用户在工作台里选的排最前。
     *
     * @return list<Endpoint>
     */
    private function endpoints(string $purpose): array
    {
        return ModelScope::order($purpose, $this->health->order($purpose, $this->registry->chain($purpose)));
    }

    /**
     * 用户打开了深度思考：给 chat 用途的请求加 deep；有回合在跑时另给一个把 reasoning 推给回合的中转。
     * 没打开（或老会话）时 options 原样返回，只去掉 reasoning_scope / reasoning_label 这两个本层的键。
     *
     * @param  int  $batch  同一批有几项。项数多（几十张表单逐张生成）时逐项深度思考会把任务拖到超时，按普通方式跑
     * @return array{0: array, 1: ?ReasoningRelay}
     */
    private function deepen(string $purpose, array $messages, array $options, int $batch = 1, bool $relay = true): array
    {
        $scope = isset($options['reasoning_scope']) ? (string) $options['reasoning_scope'] : null;
        $label = isset($options['reasoning_label']) ? (string) $options['reasoning_label'] : null;
        unset($options['reasoning_scope'], $options['reasoning_label']);
        if ($purpose === 'chat' && ModelScope::deepThink() !== null) {
            TurnContext::current()?->expectThinking($scope);
        }

        if ($purpose !== 'chat' || ModelScope::deepThink() !== true || $batch > (int) config('ai_models.studio.deep_batch_max', 12)) {
            return [$options, null];
        }
        $options['deep'] = true;
        $options['max_tokens'] = (int) ($options['max_tokens'] ?? config('deepseek.max_tokens', 8192)) + (int) config('ai_models.studio.deep_extra_tokens', 12000);
        $turn = $relay ? TurnContext::current() : null;

        return [$options, $turn === null ? null : new ReasoningRelay($turn, $messages, $scope, $label)];
    }

    /** @return array{0: string, 1: array} */
    private function takePurpose(array $options): array
    {
        $purpose = (string) ($options['purpose'] ?? $this->bound ?? 'chat');
        unset($options['purpose']);

        return [in_array($purpose, ModelRegistry::PURPOSES, true) ? $purpose : 'chat', $options];
    }

    /**
     * @template T
     *
     * @param  callable(DeepSeekClient, Endpoint, bool): T  $call  第三个参数：要不要改写 options（单端点直通时 false）
     * @param  (callable(): bool)|null  $mayFailover
     * @return T
     */
    private function run(string $purpose, callable $call, ?callable $mayFailover = null): mixed
    {
        $chain = $this->endpoints($purpose);
        if ($chain === []) {
            throw new DeepSeekException("没有可用的模型（用途 {$purpose}）：请配置 KIMI_API_KEY 或对应供应商的密钥。");
        }
        if (count($chain) === 1) {
            // 直通：与接入模型层之前完全一致（不捕获、不改参数）
            $result = $call($this->registry->client($chain[0]), $chain[0], ! $chain[0]->isLegacy());
            // 只剩 legacy（没配 Kimi）时连「最近一次用了谁」都不记：零副作用
            if ($result instanceof ChatResult && ! $chain[0]->isLegacy()) {
                $this->health->used($purpose, $chain[0], $result->model);
            }

            return $result;
        }

        $declaredPrimary = $this->registry->chain($purpose)[0]->id;
        $last = null;
        foreach ($chain as $i => $e) {
            try {
                $result = $call($this->registry->client($e), $e, true);
                $this->health->succeeded($purpose, $e);
                $this->health->used($purpose, $e, $result instanceof ChatResult ? $result->model : null);
                if ($i > 0) {
                    Log::warning('ai.llm.served_by_backup', ['purpose' => $purpose, 'endpoint' => $e->id]);
                }

                return $result;
            } catch (DeepSeekException $ex) {
                $last = $ex;
                $why = FailoverPolicy::classify($ex, $e->provider);
                $this->health->failed($purpose, $e, $ex->getMessage(), $e->id === $declaredPrimary, $why['code']);
                $isLast = $i === count($chain) - 1;
                if ($isLast || ! $why['switch'] || ($mayFailover !== null && ! $mayFailover())) {
                    throw $ex;
                }
                ModelScope::failedOver($purpose, $e);
                Log::warning('ai.llm.failover', [
                    'purpose' => $purpose,
                    'from' => $e->id,
                    'to' => $chain[$i + 1]->id,
                    'status' => $ex->httpStatus,
                    'reason' => $why['code'],
                    'reason_text' => $why['text'],
                    'error' => ModelHealth::scrub($ex->getMessage()),
                ]);
            }
        }

        throw $last ?? new DeepSeekException('模型调用失败');
    }

    /**
     * @param  array<string, array{messages: array, options?: array}>  $requests
     * @param  callable(DeepSeekClient, array, ?callable): array  $call
     * @param  (callable(string): bool)|null  $keyMayFailover
     * @return array<string, ChatResult|DeepSeekException>
     */
    /**
     * 出口兜底：提示词里混进坏 UTF-8（字节切坏的汉字）时 json_encode 会让整次调用失败、会话卡死（会话 63 / 复测 B1）。
     * 坏字节换成「?」照常发，同时记一条日志好找源头。
     */
    public static function scrub(array $messages): array
    {
        $bad = false;
        array_walk_recursive($messages, static function (mixed &$v) use (&$bad): void {
            if (is_string($v) && ! mb_check_encoding($v, 'UTF-8')) {
                $v = mb_scrub($v, 'UTF-8');
                $bad = true;
            }
        });
        if ($bad) {
            \Illuminate\Support\Facades\Log::warning('ai.model.prompt_scrubbed', ['trace' => mb_substr((new \RuntimeException)->getTraceAsString(), 0, 1500)]);
        }

        return $messages;
    }

    private function batch(array $requests, ?callable $onFulfilled, bool $streaming, callable $call, ?callable $keyMayFailover = null): array
    {
        $purpose = 'chat';
        foreach ($requests as $r) {
            $purpose = (string) (($r['options'] ?? [])['purpose'] ?? $this->bound ?? 'chat');
            break;
        }
        $purpose = in_array($purpose, ModelRegistry::PURPOSES, true) ? $purpose : 'chat';
        $strip = static function (array $reqs): array {
            foreach ($reqs as $k => $r) {
                if (isset($r['options']['purpose'])) {
                    unset($reqs[$k]['options']['purpose']);
                }
            }

            return $reqs;
        };
        $requests = $strip($requests);

        $chain = $this->endpoints($purpose);
        if ($chain === []) {
            throw new DeepSeekException("没有可用的模型（用途 {$purpose}）");
        }
        if (count($chain) === 1) {
            $e = $chain[0];
            $reqs = $e->isLegacy() ? $requests : $this->adaptRequests($requests, $e);
            $out = $call($this->registry->client($e), $reqs, $onFulfilled);
            if (! $e->isLegacy()) {
                $this->health->used($purpose, $e);
            }

            return $out;
        }

        $declaredPrimary = $this->registry->chain($purpose)[0]->id;
        $results = [];
        $pending = $requests;
        foreach ($chain as $i => $e) {
            $isLast = $i === count($chain) - 1;
            $deferred = [];
            $provider = $e->provider;
            $done = static function (string $key, ChatResult|DeepSeekException $outcome) use ($onFulfilled, $isLast, $keyMayFailover, $provider, &$deferred): void {
                if (! $isLast && $outcome instanceof DeepSeekException && FailoverPolicy::shouldSwitch($outcome, $provider)
                    && ($keyMayFailover === null || $keyMayFailover($key))) {
                    $deferred[$key] = true;

                    return;
                }
                if ($onFulfilled !== null) {
                    $onFulfilled($key, $outcome);
                }
            };
            $out = $call($this->registry->client($e), $this->adaptRequests($pending, $e), $done);

            $retry = [];
            $anyOk = false;
            $firstError = null;
            foreach ($out as $key => $outcome) {
                if ($outcome instanceof ChatResult) {
                    $anyOk = true;
                }
                if (isset($deferred[$key])) {
                    $retry[$key] = $pending[$key];
                    $firstError ??= $outcome;

                    continue;
                }
                $results[$key] = $outcome;
            }
            if ($anyOk) {
                $this->health->succeeded($purpose, $e);
                $this->health->used($purpose, $e);
            }
            if ($retry === []) {
                break;
            }
            $why = $firstError instanceof DeepSeekException ? FailoverPolicy::classify($firstError, $e->provider) : ['code' => 'other', 'text' => FailoverPolicy::REASONS['other']];
            $this->health->failed($purpose, $e, $firstError instanceof DeepSeekException ? $firstError->getMessage() : 'batch failure', $e->id === $declaredPrimary, $why['code']);
            Log::warning('ai.llm.failover', ['purpose' => $purpose, 'from' => $e->id, 'to' => $chain[$i + 1]->id, 'keys' => count($retry), 'reason' => $why['code'], 'reason_text' => $why['text']]);
            ModelScope::failedOver($purpose, $e);
            $pending = $retry;
        }

        // 保持入参顺序
        $ordered = [];
        foreach (array_keys($requests) as $key) {
            $ordered[$key] = $results[$key] ?? new DeepSeekException('并发请求未返回结果', null, null, true);
        }

        return $ordered;
    }

    private function adaptRequests(array $requests, Endpoint $e): array
    {
        foreach ($requests as $k => $r) {
            $requests[$k]['options'] = $this->adapt((array) ($r['options'] ?? []), $e);
        }

        return $requests;
    }

    /** 调用方写死的 model 不属于目标端点时，换成目标端点自己的（推理型号对推理型号） */
    private function adapt(array $options, Endpoint $e): array
    {
        if (! isset($options['model']) || ! is_string($options['model']) || $options['model'] === '') {
            return $options;
        }
        $client = $this->registry->client($e);
        if (in_array($options['model'], $this->registry->modelsOf($e), true)) {
            return $options;
        }
        $looksReasoner = (bool) preg_match('/reason|think/i', $options['model']);
        $options['model'] = $looksReasoner ? $client->reasonerModel() : $client->defaultModel();

        return $options;
    }
}
