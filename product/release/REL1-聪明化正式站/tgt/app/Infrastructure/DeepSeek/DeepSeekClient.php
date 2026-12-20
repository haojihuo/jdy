<?php

namespace App\Infrastructure\DeepSeek;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Pool;
use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\ResponseInterface;

/**
 * DeepSeek 官方 API 客户端（OpenAI 兼容协议）。
 *
 * 只在服务端使用：API Key 不出现在任何下发给浏览器的响应里。
 */
class DeepSeekClient
{
    // 不能带前导斜杠：Guzzle 会把绝对路径当成替换 base_uri 的整个 path，/v1/ 前缀就丢了
    private const ENDPOINT = 'chat/completions';

    /** 非阻塞读没读到东西时歇多久（微秒）。模型逐字输出大约几十毫秒一个 token，60ms 够细 */
    private const POLL_INTERVAL_US = 60_000;

    private ?Client $http = null;

    /**
     * @param  HandlerStack|null  $handler  测试用：注入 Guzzle handler 拦截真实请求
     */
    public function __construct(private readonly array $config, private readonly ?HandlerStack $handler = null)
    {
        // 报错文案里的供应商名是全局的：模型层（App\Infrastructure\Llm）额外建的 Kimi / 智谱客户端传 register_label=false，
        // 不去改它，原来那个客户端的报错照旧
        if (($config['register_label'] ?? true) !== false) {
            DeepSeekException::useProvider(
                $this->providerLabel(),
                $this->provider() === 'zhipu' ? 'ZHIPU_API_KEY' : 'DEEPSEEK_API_KEY',
            );
        }
    }

    /** @var (callable(ChatResult): void)|null 每拿到一次带 usage 的结果就回调（记账用，见 Billing\UsageRecorder） */
    private $usageListener = null;

    /** @param  (callable(ChatResult): void)|null  $listener */
    public function onUsage(?callable $listener): void
    {
        $this->usageListener = $listener;
    }

    /** @var (callable(): void)|null 每次对外调用开始前回调；抛异常 = 不许调（额度用完，见 Billing\QuotaGuard） */
    private $beforeCallListener = null;

    /** @param  (callable(): void)|null  $listener */
    public function beforeCall(?callable $listener): void
    {
        $this->beforeCallListener = $listener;
    }

    private function notifyUsage(ChatResult $result): ChatResult
    {
        if ($this->usageListener !== null) {
            try {
                ($this->usageListener)($result);
            } catch (\Throwable $e) {
                // 记账出错不能影响生成
                \Illuminate\Support\Facades\Log::error('ai.usage.listener_failed', ['error' => $e->getMessage()]);
            }
        }

        return $result;
    }

    public function isConfigured(): bool
    {
        return $this->config['api_key'] !== '';
    }

    public function defaultModel(): string
    {
        return $this->config['model'];
    }

    public function reasonerModel(): string
    {
        return $this->config['reasoner_model'];
    }

    /**
     * 给这一次模型调用重新起算执行时限。
     *
     * PHP 的 max_execution_time 是按「一个网页应该几秒内画完」定的，默认 30~60 秒；
     * 而生成一套 90 张表单的系统，光字段那一步就要几十次调用、十几分钟。超时的
     * 后果比慢更糟：进程被 FatalError 打断，completeGeneration 和 failGeneration
     * 都来不及跑，会话就永远停在「生成中」，用户既看不到结果也没法重试。
     *
     * 每次调用前重新起算而不是一次性设成 0：单次调用有 Guzzle 自己的超时兜底，
     * 真卡住了还是会死；不至于让一个挂掉的请求把进程占到天荒地老。
     */
    private function refreshTimeLimit(): void
    {
        // CLI 下本来就是无限制，set_time_limit 是空操作；被 safe_mode 之类禁用时会警告
        if (function_exists('set_time_limit') && ! in_array('set_time_limit', explode(',', (string) ini_get('disable_functions')), true)) {
            @set_time_limit((int) $this->config['request_time_limit']);
        }
    }

    /**
     * JSON Mode 单次调用。强制模型只输出一个 JSON 对象。
     *
     * @param  array<int, array{role: string, content: string}>  $messages
     *
     * @throws DeepSeekException
     */
    public function chatJson(array $messages, array $options = []): ChatResult
    {
        return $this->chat($messages, $options + ['json' => true]);
    }

    /**
     * @param  array<int, array{role: string, content: string}>  $messages
     *
     * @throws DeepSeekException
     */
    public function chat(array $messages, array $options = []): ChatResult
    {
        $this->assertConfigured();
        $this->refreshTimeLimit();

        $payload = $this->buildPayload($messages, $options);
        $attempts = max(1, (int) $this->config['max_attempts']);

        $lastError = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $response = $this->client()->post(self::ENDPOINT, ['json' => $payload] + $this->deepTimeout($options));

                return $this->parseResponse($response, $payload['model']);
            } catch (DeepSeekException $e) {
                $lastError = $e;

                if (! $e->retryable || $attempt === $attempts) {
                    throw $e;
                }
            } catch (ConnectException|RequestException $e) {
                $lastError = $this->wrapGuzzle($e);

                if (! $lastError->retryable || $attempt === $attempts) {
                    throw $lastError;
                }
            } catch (TransferException $e) {
                $lastError = DeepSeekException::transport($e->getMessage());

                if ($attempt === $attempts) {
                    throw $lastError;
                }
            }

            $this->backoff($attempt, $lastError);
        }

        throw $lastError ?? DeepSeekException::transport('未知错误');
    }

    /**
     * 并发 JSON Mode 调用。逐表单生成字段时用它，避免串行等待。
     *
     * 单个请求失败不影响其他请求：失败的键返回 DeepSeekException 实例，
     * 由调用方决定是重试还是降级。
     *
     * 每个请求一有结果就回调一次 $onFulfilled(key, ChatResult|DeepSeekException)：
     * 逐表单生成时据此把先完成的那张立刻展示出来，不必等整批。
     *
     * @param  array<string, array{messages: array, options?: array}>  $requests
     * @param  (callable(string, ChatResult|DeepSeekException): void)|null  $onFulfilled
     * @return array<string, ChatResult|DeepSeekException>
     */
    public function chatJsonConcurrent(array $requests, ?int $concurrency = null, ?callable $onFulfilled = null): array
    {
        $this->assertConfigured();
        $this->refreshTimeLimit();

        if ($requests === []) {
            return [];
        }

        $keys = array_keys($requests);
        $payloads = [];

        foreach ($requests as $key => $request) {
            $payloads[$key] = $this->buildPayload(
                $request['messages'],
                ($request['options'] ?? []) + ['json' => true],
            );
        }

        $results = [];
        $settle = function (string $key, ChatResult|DeepSeekException $outcome) use (&$results, $onFulfilled): void {
            $results[$key] = $outcome;

            if ($onFulfilled !== null) {
                $onFulfilled($key, $outcome);
            }
        };

        // 生成器保留键名，Pool 会把键回传给 fulfilled/rejected 回调
        $requestGenerator = function () use ($keys, $payloads) {
            foreach ($keys as $key) {
                if (\App\Infrastructure\Llm\DispatchGate::closed()) {
                    return; // 用户点了停止：派出去的等它结束，没派的不再派
                }
                yield $key => new Request(
                    'POST',
                    self::ENDPOINT,
                    ['Content-Type' => 'application/json'],
                    json_encode($payloads[$key], JSON_UNESCAPED_UNICODE),
                );
            }
        };

        $deep = array_filter($requests, static fn (array $r): bool => (bool) ($r['options']['deep'] ?? false)) !== [];
        $pool = new Pool($this->client(), $requestGenerator(), [
            'options' => $this->deepTimeout(['deep' => $deep]),
            'concurrency' => $concurrency ?? max(1, (int) $this->config['fields_concurrency']),
            'fulfilled' => function (ResponseInterface $response, string $key) use ($settle, $payloads): void {
                try {
                    $settle($key, $this->parseResponse($response, $payloads[$key]['model']));
                } catch (DeepSeekException $e) {
                    $settle($key, $e);
                }
            },
            'rejected' => function (mixed $reason, string $key) use ($settle): void {
                $settle($key, $reason instanceof ConnectException || $reason instanceof RequestException
                    ? $this->wrapGuzzle($reason)
                    : DeepSeekException::transport($reason instanceof \Throwable ? $reason->getMessage() : 'unknown'));
            },
        ]);

        $pool->promise()->wait();

        // 保持与入参一致的键顺序，方便调用方按原顺序取
        $ordered = [];
        foreach ($keys as $key) {
            $ordered[$key] = $results[$key] ?? (\App\Infrastructure\Llm\DispatchGate::closed() ? DeepSeekException::notDispatched() : DeepSeekException::transport('并发请求未返回结果'));
        }

        return $ordered;
    }

    /**
     * 流式调用。每个增量片段回调一次 $onDelta，用于前端 SSE 对话。
     *
     * @param  callable(string): void  $onDelta
     *
     * @throws DeepSeekException
     */
    public function stream(array $messages, callable $onDelta, array $options = []): ChatResult
    {
        $this->assertConfigured();

        $onTick = isset($options['on_tick']) && is_callable($options['on_tick']) ? $options['on_tick'] : null;
        // 思考过程的增量（工作台打开「深度思考」时由 ModelGateway 传进来）；不传就只累积在结果里
        $onReasoning = isset($options['on_reasoning']) && is_callable($options['on_reasoning']) ? $options['on_reasoning'] : null;
        unset($options['on_tick'], $options['on_reasoning']);

        $payload = $this->buildStreamPayload($messages, $options);

        try {
            $response = $this->client()->post(self::ENDPOINT, [
                'json' => $payload,
                'stream' => true,
                // 不让服务端压缩：压缩流拿不到裸 socket，就做不了非阻塞读
                'decode_content' => false,
                'headers' => ['Accept-Encoding' => 'identity'],
            ]);
        } catch (ConnectException|RequestException $e) {
            throw $this->wrapGuzzle($e);
        } catch (TransferException $e) {
            throw DeepSeekException::transport($e->getMessage());
        }

        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            throw DeepSeekException::http($response->getStatusCode(), (string) $response->getBody());
        }

        $state = $this->newStreamState($payload['model']);
        $resource = $response->getBody()->detach();

        if (! is_resource($resource)) {
            // 拿不到裸 socket（极少见）：退化成阻塞读
            $outcome = $this->drainBlocking($response->getBody(), $payload['model'], '', static fn (string $key, string $text) => $onDelta($text), $onReasoning);

            if ($outcome instanceof DeepSeekException) {
                throw $outcome;
            }

            return $outcome;
        }

        // PHP 的 http 流挂着 dechunk 过滤器时，阻塞的 fread(8192) 要攒够 8KB 才返回，
        // 模型逐字吐出来的 thinking 会被攒成一大块；非阻塞读才是真流式
        stream_set_blocking($resource, false);

        $startedAt = microtime(true);
        $lastDataAt = $startedAt;
        $lastTickAt = $startedAt;
        $firstToken = false;
        $idleTimeout = max(30, (int) $this->config['timeout']);
        $firstTokenTimeout = max(30, (int) ($this->config['first_token_timeout'] ?? 180));
        $finished = false;

        try {
            while (! $finished) {
                // 不能用 stream_select：HTTP/1.1 分块响应会被 PHP 自动挂上 dechunk 过滤器，
                // 带过滤器的流没法 cast 成 fd（"Cannot cast a filtered stream"）。
                // 非阻塞 fread 本身就只返回已到的字节，没数据就歇一下再读。
                $chunk = @fread($resource, 16384);

                if (! is_string($chunk) || $chunk === '') {
                    usleep(self::POLL_INTERVAL_US);
                }

                if (is_string($chunk) && $chunk !== '') {
                    $lastDataAt = microtime(true);
                    $before = $this->streamedLength($state);
                    $finished = $this->consumeSse($state, $chunk, $onDelta, $onReasoning);

                    // 思考模式下先到的是 reasoning，不能只盯 content，否则长思考会被误判成「没开口」
                    if (! $firstToken && $this->streamedLength($state) > $before) {
                        $firstToken = true;
                    }
                }

                if (! $finished && feof($resource)) {
                    break;
                }

                $now = microtime(true);

                if (! $firstToken && $now - $startedAt > $firstTokenTimeout) {
                    throw DeepSeekException::transport(sprintf('模型 %ds 内没有开始输出（服务端排队中），请稍后重试', $firstTokenTimeout));
                }

                if ($now - $lastDataAt > $idleTimeout) {
                    throw DeepSeekException::transport("流式响应 {$idleTimeout}s 内没有新数据");
                }

                // 每隔几秒告诉调用方「还活着」：回合据此续心跳、给用户提示模型在排队
                if ($onTick !== null && $now - $lastTickAt >= 3) {
                    $lastTickAt = $now;
                    $onTick($now - $startedAt, $firstToken);
                }
            }
        } finally {
            @fclose($resource);
        }

        return $this->finishStream($state);
    }

    /**
     * Agent 流式调用：思考模式 + 工具调用。
     *
     * 与 stream() 的差别：
     *  - 请求带 tools / tool_choice，开启服务端思考（DeepSeek V4 用 thinking + reasoning_effort，智谱用 thinking）；
     *  - reasoning_content 逐字回调 on_reasoning（前端据此画「深度思考」），content 逐字回调 on_content；
     *  - delta.tool_calls 按 index 增量拼装；content 为空但有 tool_calls 是正常结束，不算 emptyContent。
     *
     * 模型名不存在（400/404 且报错提到 model）时自动退回 reasoner_model 再试一次：
     * 供应商改名不该让整个问数功能停摆。
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @param  list<array<string, mixed>>  $tools  OpenAI 兼容的 function 定义
     * @param  array{on_reasoning?: callable(string): void, on_content?: callable(string): void, on_tick?: callable(float, bool): void}  $callbacks
     *
     * @throws DeepSeekException
     */
    public function streamWithTools(array $messages, array $tools, array $callbacks = [], array $options = []): ChatResult
    {
        $this->assertConfigured();
        $this->refreshTimeLimit();

        $onReasoning = isset($callbacks['on_reasoning']) && is_callable($callbacks['on_reasoning']) ? $callbacks['on_reasoning'] : static fn (string $t) => null;
        $onContent = isset($callbacks['on_content']) && is_callable($callbacks['on_content']) ? $callbacks['on_content'] : static fn (string $t) => null;
        $onTick = isset($callbacks['on_tick']) && is_callable($callbacks['on_tick']) ? $callbacks['on_tick'] : null;

        $payload = $this->buildAgentPayload($messages, $tools, $options);

        // 还没收到任何输出就断了（连接被拒 / 建连超时 / 429）才重试；已经开始流了不能重放，前端会收到重复的字
        $emitted = false;
        $onReasoning = static function (string $t) use ($onReasoning, &$emitted): void { $emitted = true; $onReasoning($t); };
        $onContent = static function (string $t) use ($onContent, &$emitted): void { $emitted = true; $onContent($t); };

        try {
            $attemptStarted = microtime(true);
            try {
                return $this->runAgentStream($payload, $onReasoning, $onContent, $onTick);
            } catch (DeepSeekException $e) {
                // 排队超时这种慢失败不重试（否则一轮能卡 6 分钟）；但建连级错误（连接被拒 / 解析失败 / 被重置）
                // 说明模型根本没开始，无论耗时多久重试一次都安全
                $quickFailure = microtime(true) - $attemptStarted < 20;
                $connectionLevel = $e->httpStatus === null && preg_match('/Connection refused|Could not resolve|Connection reset|cURL error (6|7|28|35|56)\b|SSL/i', $e->getMessage()) === 1;
                $statusOk = $e->httpStatus === null || in_array($e->httpStatus, [429, 502, 503, 504], true);
                if ($emitted || ! $e->retryable || ! $statusOk || (! $quickFailure && ! $connectionLevel)) {
                    throw $e;
                }
                Log::warning('deepseek.agent_retry', ['status' => $e->httpStatus, 'message' => $e->getMessage()]);
                usleep(2_000_000);

                return $this->runAgentStream($payload, $onReasoning, $onContent, $onTick);
            }
        } catch (DeepSeekException $e) {
            $fallback = $this->agentFallbackModel();
            $looksLikeModelProblem = in_array($e->httpStatus, [400, 404], true)
                && preg_match('/model/i', $e->getMessage().' '.(string) $e->responseBody) === 1;

            if (! $looksLikeModelProblem || $fallback === '' || $fallback === $payload['model']) {
                throw $e;
            }

            Log::warning('deepseek.agent_model_fallback', ['from' => $payload['model'], 'to' => $fallback, 'error' => $e->getMessage()]);
            $payload['model'] = $fallback;

            return $this->runAgentStream($payload, $onReasoning, $onContent, $onTick);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  callable(string): void  $onReasoning
     * @param  callable(string): void  $onContent
     * @param  (callable(float, bool): void)|null  $onTick
     *
     * @throws DeepSeekException
     */
    private function runAgentStream(array $payload, callable $onReasoning, callable $onContent, ?callable $onTick): ChatResult
    {
        try {
            $response = $this->client()->post(self::ENDPOINT, [
                'json' => $payload,
                'stream' => true,
                'decode_content' => false,
                'headers' => ['Accept-Encoding' => 'identity'],
            ]);
        } catch (ConnectException|RequestException $e) {
            throw $this->wrapGuzzle($e);
        } catch (TransferException $e) {
            throw DeepSeekException::transport($e->getMessage());
        }

        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            throw DeepSeekException::http($response->getStatusCode(), (string) $response->getBody());
        }

        $state = $this->newStreamState($payload['model']);
        $resource = $response->getBody()->detach();

        if (! is_resource($resource)) {
            $body = $response->getBody();

            while (! $body->eof()) {
                if ($this->consumeSse($state, $body->read(8192), $onContent, $onReasoning)) {
                    break;
                }
            }

            return $this->finishStream($state, allowEmptyContent: true);
        }

        stream_set_blocking($resource, false);

        $startedAt = microtime(true);
        $lastDataAt = $startedAt;
        $lastTickAt = $startedAt;
        $firstToken = false;
        $idleTimeout = max(30, (int) $this->config['timeout']);
        $firstTokenTimeout = max(30, (int) ($this->config['first_token_timeout'] ?? 180));
        $finished = false;

        try {
            while (! $finished) {
                $chunk = @fread($resource, 16384);

                if (! is_string($chunk) || $chunk === '') {
                    usleep(self::POLL_INTERVAL_US);
                }

                if (is_string($chunk) && $chunk !== '') {
                    $lastDataAt = microtime(true);
                    $before = $this->streamedLength($state);
                    $finished = $this->consumeSse($state, $chunk, $onContent, $onReasoning);

                    if (! $firstToken && $this->streamedLength($state) > $before) {
                        $firstToken = true;
                    }
                }

                if (! $finished && feof($resource)) {
                    break;
                }

                $now = microtime(true);

                if (! $firstToken && $now - $startedAt > $firstTokenTimeout) {
                    throw DeepSeekException::transport(sprintf('模型 %ds 内没有开始输出（服务端排队中），请稍后重试', $firstTokenTimeout));
                }

                if ($now - $lastDataAt > $idleTimeout) {
                    throw DeepSeekException::transport("流式响应 {$idleTimeout}s 内没有新数据");
                }

                if ($onTick !== null && $now - $lastTickAt >= 3) {
                    $lastTickAt = $now;
                    $onTick($now - $startedAt, $firstToken);
                }
            }
        } finally {
            @fclose($resource);
        }

        return $this->finishStream($state, allowEmptyContent: true);
    }

    /** 已经收到的所有输出长度（content + reasoning + tool_calls 参数），判断「模型开口了没」 */
    private function streamedLength(array $state): int
    {
        $length = strlen($state['content']) + strlen($state['reasoning']);

        foreach ($state['tool_calls'] as $call) {
            $length += strlen((string) ($call['function']['arguments'] ?? '')) + strlen((string) ($call['function']['name'] ?? ''));
        }

        return $length;
    }

    /** 问数 Agent 用的模型名 */
    public function agentModel(): string
    {
        $model = trim((string) ($this->config['agent_model'] ?? ''));

        return $model !== '' ? $model : $this->reasonerModel();
    }

    private function agentFallbackModel(): string
    {
        return trim((string) ($this->config['agent_fallback_model'] ?? $this->reasonerModel()));
    }

    /**
     * @param  array<int, array<string, mixed>>  $messages
     * @param  list<array<string, mixed>>  $tools
     * @return array<string, mixed>
     */
    private function buildAgentPayload(array $messages, array $tools, array $options): array
    {
        $model = (string) ($options['model'] ?? $this->agentModel());
        $thinking = (bool) ($options['thinking'] ?? $this->config['agent_thinking'] ?? true);

        $payload = [
            'model' => $model,
            'messages' => array_values($messages),
            'max_tokens' => (int) ($options['max_tokens'] ?? $this->config['agent_max_tokens'] ?? $this->config['max_tokens']),
            'stream' => true,
        ];

        if ($tools !== []) {
            $payload['tools'] = array_values($tools);
            $payload['tool_choice'] = $options['tool_choice'] ?? 'auto';
        }

        if ($this->provider() === 'zhipu') {
            if (preg_match('/^glm-(4\.[5-9]|[5-9])/i', $model) === 1) {
                $payload['thinking'] = ['type' => $thinking ? 'enabled' : 'disabled'];
            }

            if (! $thinking) {
                $payload['temperature'] = (float) ($options['temperature'] ?? $this->config['temperature']);
            }

            return $payload;
        }

        $payload['stream_options'] = ['include_usage' => true];

        if ($thinking) {
            // V4 起思考是请求参数而不是单独的模型；旧名 deepseek-reasoner 会忽略这两个键
            $payload['thinking'] = ['type' => 'enabled'];
            $effort = (string) ($options['reasoning_effort'] ?? $this->config['agent_reasoning_effort'] ?? 'high');
            if (in_array($effort, ['low', 'high', 'max'], true)) {
                $payload['reasoning_effort'] = $effort;
            }
        } else {
            // V4 系列不传 thinking 时默认是开着的，快速通道要显式关掉；旧名 deepseek-chat / deepseek-reasoner 不认这个键
            if (preg_match('/^deepseek-(chat|reasoner)$/i', $model) !== 1) {
                $payload['thinking'] = ['type' => 'disabled'];
            }
            $payload['temperature'] = (float) ($options['temperature'] ?? $this->config['temperature']);
        }

        return $payload;
    }

    /**
     * 并发的流式 JSON 调用。专家模式规划目录时一模块一条流，几条流同时逐字打印。
     *
     * Guzzle 的 curl 处理器不支持真流式（stream=true 会切到 PHP 自带的 http 流），
     * 而 PHP http 流是阻塞读的；这里把每条响应的底层 socket 拿出来设成非阻塞，
     * 自己轮询读取，才做到几条流一起往前走。
     *
     * 每条流完成就回调一次 $onFulfilled(key, ChatResult|DeepSeekException)；单条失败
     * 不影响其他流。
     *
     * @param  array<string, array{messages: array, options?: array}>  $requests
     * @param  callable(string, string): void  $onDelta  (key, 增量文本)
     * @param  (callable(string, ChatResult|DeepSeekException): void)|null  $onFulfilled
     * @param  (callable(float, bool): void)|null  $onTick  每隔几秒调一次：(已等待秒数, 是否已有任一条流开始输出)
     * @return array<string, ChatResult|DeepSeekException>
     */
    public function streamJsonConcurrent(
        array $requests,
        callable $onDelta,
        ?callable $onFulfilled = null,
        ?int $concurrency = null,
        ?callable $onTick = null,
    ): array {
        $this->assertConfigured();
        $this->refreshTimeLimit();

        if ($requests === []) {
            return [];
        }

        $keys = array_keys($requests);
        $pending = $keys;
        $limit = $concurrency ?? max(1, (int) $this->config['fields_concurrency']);
        $idleTimeout = max(30, (int) $this->config['timeout']);
        $firstTokenTimeout = max(30, (int) ($this->config['first_token_timeout'] ?? 180));
        $batchStartedAt = microtime(true);
        $lastTickAt = $batchStartedAt;
        $anyStarted = false;

        /** @var array<string, array<string, mixed>> $active */
        $active = [];
        $results = [];

        $settle = function (string $key, ChatResult|DeepSeekException $outcome) use (&$results, $onFulfilled): void {
            $results[$key] = $outcome;

            if ($onFulfilled !== null) {
                $onFulfilled($key, $outcome);
            }
        };

        while ($pending !== [] || $active !== []) {
            // 补位：保持 limit 条流同时在跑
            while (count($active) < $limit && $pending !== []) {
                if (\App\Infrastructure\Llm\DispatchGate::closed()) {
                    $pending = []; // 用户点了停止
                    break;
                }
                $key = array_shift($pending);
                $options = ($requests[$key]['options'] ?? []) + ['json' => true];
                $onReasoning = isset($options['on_reasoning']) && is_callable($options['on_reasoning']) ? $options['on_reasoning'] : null;
                $payload = $this->buildStreamPayload($requests[$key]['messages'], $options);

                try {
                    $response = $this->client()->post(self::ENDPOINT, [
                        'json' => $payload,
                        'stream' => true,
                        // 不让服务端压缩：压缩流拿不到裸 socket，就做不了非阻塞读
                        'decode_content' => false,
                        'headers' => ['Accept-Encoding' => 'identity'],
                    ]);
                } catch (ConnectException|RequestException $e) {
                    $settle($key, $this->wrapGuzzle($e));

                    continue;
                } catch (TransferException $e) {
                    $settle($key, DeepSeekException::transport($e->getMessage()));

                    continue;
                }

                if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
                    $settle($key, DeepSeekException::http($response->getStatusCode(), (string) $response->getBody()));

                    continue;
                }

                $resource = $response->getBody()->detach();

                if (! is_resource($resource)) {
                    // 拿不到裸 socket（极少见）：退化成阻塞读完这一条
                    $settle($key, $this->drainBlocking($response->getBody(), $payload['model'], $key, $onDelta, $onReasoning));

                    continue;
                }

                stream_set_blocking($resource, false);

                $active[$key] = [
                    'resource' => $resource,
                    'state' => $this->newStreamState($payload['model']),
                    'started_at' => microtime(true),
                    'last_data_at' => microtime(true),
                    'first_token' => false,
                    'on_reasoning' => $onReasoning,
                ];
            }

            if ($active === []) {
                continue;
            }

            if ($onTick !== null && microtime(true) - $lastTickAt >= 3) {
                $lastTickAt = microtime(true);
                $onTick($lastTickAt - $batchStartedAt, $anyStarted);
            }

            // 不能用 stream_select（分块响应带 dechunk 过滤器，cast 不成 fd），
            // 每条流非阻塞试读一次，这一轮谁都没数据就歇一下
            $gotAny = false;

            foreach ($active as $key => $entry) {
                $resource = $entry['resource'];
                $chunk = @fread($resource, 16384);
                $finished = false;

                if (is_string($chunk) && $chunk !== '') {
                    $gotAny = true;
                    $active[$key]['last_data_at'] = microtime(true);
                    $before = $this->streamedLength($active[$key]['state']);
                    $finished = $this->consumeSse(
                        $active[$key]['state'],
                        $chunk,
                        static fn (string $text) => $onDelta($key, $text),
                        $active[$key]['on_reasoning'],
                    );

                    // 先到的是思考过程也算「开口了」，否则长思考会被误判成没响应
                    if (! $active[$key]['first_token'] && $this->streamedLength($active[$key]['state']) > $before) {
                        $active[$key]['first_token'] = true;
                        $anyStarted = true;
                    }
                }

                if (! $finished && feof($resource)) {
                    $finished = true;
                }

                // 服务端排队时只发 keep-alive 不发内容：空等十几分钟不如早点失败重试
                if (! $finished && ! $active[$key]['first_token'] && microtime(true) - $active[$key]['started_at'] > $firstTokenTimeout) {
                    @fclose($resource);
                    unset($active[$key]);
                    $settle($key, DeepSeekException::transport(sprintf('模型 %ds 内没有开始输出（服务端排队中），请稍后重试', $firstTokenTimeout)));

                    continue;
                }

                if (! $finished && microtime(true) - $active[$key]['last_data_at'] > $idleTimeout) {
                    @fclose($resource);
                    unset($active[$key]);
                    $settle($key, DeepSeekException::transport("流式响应 {$idleTimeout}s 内没有新数据"));

                    continue;
                }

                if ($finished) {
                    @fclose($resource);
                    $state = $active[$key]['state'];
                    unset($active[$key]);

                    try {
                        $settle($key, $this->finishStream($state));
                    } catch (DeepSeekException $e) {
                        $settle($key, $e);
                    }
                }
            }

            if (! $gotAny && $active !== []) {
                usleep(self::POLL_INTERVAL_US);
            }
        }

        $ordered = [];
        foreach ($keys as $key) {
            $ordered[$key] = $results[$key] ?? (\App\Infrastructure\Llm\DispatchGate::closed() ? DeepSeekException::notDispatched() : DeepSeekException::transport('并发流式请求未返回结果'));
        }

        return $ordered;
    }

    /** @param callable(string, string): void $onDelta */
    private function drainBlocking(\Psr\Http\Message\StreamInterface $body, string $model, string $key, callable $onDelta, ?callable $onReasoning = null): ChatResult|DeepSeekException
    {
        $state = $this->newStreamState($model);

        try {
            while (! $body->eof()) {
                if ($this->consumeSse($state, $body->read(8192), static fn (string $text) => $onDelta($key, $text), $onReasoning)) {
                    break;
                }
            }

            return $this->finishStream($state);
        } catch (DeepSeekException $e) {
            return $e;
        } catch (\Throwable $e) {
            return DeepSeekException::transport($e->getMessage());
        }
    }

    /** @return array<string, mixed> */
    private function newStreamState(string $model): array
    {
        return [
            'buffer' => '',
            'content' => '',
            'reasoning' => '',
            'tool_calls' => [],
            'usage' => TokenUsage::zero(),
            'finish_reason' => null,
            'model' => $model,
        ];
    }

    /**
     * 把一段 SSE 字节喂进状态机。返回 true 表示看到了 [DONE]。
     *
     * @param  array<string, mixed>  $state
     * @param  callable(string): void  $onDelta  content 增量
     * @param  (callable(string): void)|null  $onReasoning  reasoning_content 增量（不传则只累积）
     */
    private function consumeSse(array &$state, string $bytes, callable $onDelta, ?callable $onReasoning = null): bool
    {
        $state['buffer'] .= $bytes;

        // SSE 以空行分隔事件；最后一段可能不完整，留在 buffer 里等下次
        while (($pos = strpos($state['buffer'], "\n")) !== false) {
            $line = trim(substr($state['buffer'], 0, $pos));
            $state['buffer'] = substr($state['buffer'], $pos + 1);

            if ($line === '' || ! str_starts_with($line, 'data:')) {
                continue;
            }

            $data = trim(substr($line, 5));

            if ($data === '[DONE]') {
                return true;
            }

            $chunk = json_decode($data, true);

            if (! is_array($chunk)) {
                continue;
            }

            if (isset($chunk['usage']) && is_array($chunk['usage'])) {
                $state['usage'] = TokenUsage::fromResponse($chunk['usage']);
            }

            $delta = $chunk['choices'][0]['delta'] ?? [];
            $state['finish_reason'] = $chunk['choices'][0]['finish_reason'] ?? $state['finish_reason'];

            if (is_string($delta['reasoning_content'] ?? null) && $delta['reasoning_content'] !== '') {
                $state['reasoning'] .= $delta['reasoning_content'];

                if ($onReasoning !== null) {
                    $onReasoning($delta['reasoning_content']);
                }
            }

            if (is_string($delta['content'] ?? null) && $delta['content'] !== '') {
                $state['content'] .= $delta['content'];
                $onDelta($delta['content']);
            }

            if (is_array($delta['tool_calls'] ?? null)) {
                $this->mergeToolCallDeltas($state['tool_calls'], $delta['tool_calls']);
            }
        }

        return false;
    }

    /**
     * OpenAI 兼容流里 tool_calls 是按 index 增量下发的：第一帧带 id / name，后续帧只带 arguments 片段。
     *
     * @param  array<int, array<string, mixed>>  $calls
     * @param  array<int, mixed>  $deltas
     */
    private function mergeToolCallDeltas(array &$calls, array $deltas): void
    {
        foreach ($deltas as $position => $delta) {
            if (! is_array($delta)) {
                continue;
            }

            $index = (int) ($delta['index'] ?? $position);

            if (! isset($calls[$index])) {
                $calls[$index] = [
                    'id' => '',
                    'type' => 'function',
                    'function' => ['name' => '', 'arguments' => ''],
                ];
            }

            if (is_string($delta['id'] ?? null) && $delta['id'] !== '') {
                $calls[$index]['id'] = $delta['id'];
            }

            if (is_string($delta['type'] ?? null) && $delta['type'] !== '') {
                $calls[$index]['type'] = $delta['type'];
            }

            $function = is_array($delta['function'] ?? null) ? $delta['function'] : [];

            if (is_string($function['name'] ?? null) && $function['name'] !== '') {
                $calls[$index]['function']['name'] .= $function['name'];
            }

            if (is_string($function['arguments'] ?? null) && $function['arguments'] !== '') {
                $calls[$index]['function']['arguments'] .= $function['arguments'];
            }
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $calls
     * @return list<array{id: string, type: string, function: array{name: string, arguments: string}}>
     */
    private function normalizeToolCalls(array $calls): array
    {
        ksort($calls);
        $out = [];

        foreach ($calls as $index => $call) {
            $name = trim((string) ($call['function']['name'] ?? ''));

            if ($name === '') {
                continue;
            }

            $id = (string) ($call['id'] ?? '');

            $out[] = [
                'id' => $id !== '' ? $id : 'call_'.$index,
                'type' => (string) ($call['type'] ?? 'function'),
                'function' => [
                    'name' => $name,
                    'arguments' => (string) ($call['function']['arguments'] ?? ''),
                ],
            ];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $state
     *
     * @throws DeepSeekException
     */
    private function finishStream(array $state, bool $allowEmptyContent = false): ChatResult
    {
        $toolCalls = $this->normalizeToolCalls($state['tool_calls'] ?? []);

        // Agent 流里 content 为空有两种正常情况：这一轮只发了 tool_calls；或者模型把 max_tokens 全花在思考上
        // （finish_reason=length，reasoning 有内容）。后者交给调用方补一句「直接作答」再来一轮，而不是整轮报错。
        $thoughtButSilent = trim((string) ($state['reasoning'] ?? '')) !== '';
        if (trim($state['content']) === '' && ! ($allowEmptyContent && ($toolCalls !== [] || $thoughtButSilent))) {
            throw DeepSeekException::emptyContent();
        }

        return $this->notifyUsage(new ChatResult(
            content: $state['content'],
            usage: $state['usage'],
            model: $state['model'],
            reasoningContent: $state['reasoning'] !== '' ? $state['reasoning'] : null,
            finishReason: $state['finish_reason'],
            toolCalls: $toolCalls,
        ));
    }

    /** 当前供应商：deepseek | zhipu */
    public function provider(): string
    {
        return (string) ($this->config['provider'] ?? 'deepseek');
    }

    /** 供应商的显示名，给报错和命令行用 */
    public function providerLabel(): string
    {
        return (string) ($this->config['label'] ?? 'DeepSeek');
    }

    private function buildStreamPayload(array $messages, array $options): array
    {
        $payload = $this->buildPayload($messages, $options) + ['stream' => true];

        // 让最后一个 chunk 带 usage。智谱默认就带，而且不认识这个键；Kimi 要显式要
        if ($this->provider() === 'deepseek' || $this->provider() === 'kimi') {
            $payload['stream_options'] = ['include_usage' => true];
        }

        return $payload;
    }

    private function buildPayload(array $messages, array $options): array
    {
        $useReasoner = (bool) ($options['reasoner'] ?? false);
        $wantJson = (bool) ($options['json'] ?? false);
        // 工作台打开「深度思考」：各家都换成自己带思考过程的那一档（见下面三处 $deep）
        $deep = (bool) ($options['deep'] ?? false);
        $model = (string) ($options['model'] ?? ($useReasoner ? $this->reasonerModel() : $this->defaultModel()));

        $payload = [
            'model' => $model,
            'messages' => array_values($messages),
            'max_tokens' => (int) ($options['max_tokens'] ?? $this->config['max_tokens']),
        ];

        if ($this->provider() === 'kimi') {
            return $this->shapeKimi($payload, $options, $useReasoner || $deep, $wantJson);
        }

        if ($this->provider() === 'zhipu') {
            // 智谱同一个模型靠 thinking 开关切「推理 / 直出」：
            // reasoner 一档开思考，日常一档关掉 —— 日常的 thinking 已经写进提示词里要模型按键输出了，
            // 再开服务端思考等于每次调用多等几十秒。老的 glm-4-* 不认识这个参数，只对 4.5 及以上传
            if (preg_match('/^glm-(4\.[5-9]|[5-9])/i', $model) === 1) {
                $payload['thinking'] = ['type' => $useReasoner || $deep ? 'enabled' : 'disabled'];
            }

            $payload['temperature'] = (float) ($options['temperature'] ?? $this->config['temperature']);

            if ($wantJson) {
                $payload['response_format'] = ['type' => 'json_object'];
            }

            return $payload;
        }

        if ($deep) {
            return $this->shapeDeepSeekThinking($payload, $wantJson);
        }

        // DeepSeek 的 reasoner 不接受 temperature / response_format，传了会 400
        if (! $useReasoner) {
            $payload['temperature'] = (float) ($options['temperature'] ?? $this->config['temperature']);

            if ($wantJson) {
                $payload['response_format'] = ['type' => 'json_object'];
            }
        }

        return $payload;
    }

    /**
     * DeepSeek 的深度思考。V4 起思考是请求参数，不是单独的型号；deepseek-chat 这类旧名换成 agent_model
     * （问数一直在用的那个带思考的型号）。只配了旧名时退回 reasoner_model，它不认 response_format / temperature。
     */
    private function shapeDeepSeekThinking(array $payload, bool $wantJson): array
    {
        $legacyName = static fn (string $m): bool => preg_match('/^deepseek-(chat|reasoner)$/i', $m) === 1;
        if ($legacyName($payload['model'])) {
            $agent = trim((string) ($this->config['agent_model'] ?? ''));
            $payload['model'] = $agent !== '' && ! $legacyName($agent) ? $agent : $this->reasonerModel();
        }
        if ($legacyName($payload['model'])) {
            return $payload;
        }

        $payload['thinking'] = ['type' => 'enabled'];
        $payload['reasoning_effort'] = 'high';
        if ($wantJson) {
            $payload['response_format'] = ['type' => 'json_object'];
        }

        return $payload;
    }

    /** 深度思考的非流式请求要等更久：默认的单次超时（120 秒）会在还没想完时就掐断 */
    private function deepTimeout(array $options): array
    {
        return ($options['deep'] ?? false) ? ['timeout' => max((int) $this->config['timeout'], (int) config('ai_models.studio.deep_timeout', 300))] : [];
    }

    /**
     * Kimi（Moonshot 开放平台，OpenAI 兼容）：
     *   - 上限用 max_completion_tokens（缺省值会被算进限流，所以总是显式给）；
     *   - kimi-k3.x 是常开思考的型号，力度用顶层 reasoning_effort（low | high | max），日常档 / reasoner 档各一个配置；
     *   - 不传 temperature（kimi-k3.x 不让传，可用 allow_temperature 打开）；
     *   - JSON 模式 response_format=json_object（json_mode=false 时不传）。
     * 视觉输入：messages[].content 是数组，图片用 {type: image_url, image_url: {url: data:image/png;base64,...}}，原样透传。
     */
    private function shapeKimi(array $payload, array $options, bool $useReasoner, bool $wantJson): array
    {
        $payload['max_completion_tokens'] = $payload['max_tokens'];
        unset($payload['max_tokens']);

        $effort = (string) ($useReasoner ? ($this->config['reasoner_effort'] ?? '') : ($this->config['effort'] ?? ''));
        if (isset($options['effort']) && is_string($options['effort'])) {
            $effort = $options['effort'];
        }
        if ($effort !== '') {
            $payload['reasoning_effort'] = $effort;
        }

        if (($this->config['allow_temperature'] ?? false) === true) {
            $payload['temperature'] = (float) ($options['temperature'] ?? $this->config['temperature']);
        }

        if ($wantJson && ($this->config['json_mode'] ?? true) !== false) {
            $payload['response_format'] = ['type' => 'json_object'];
        }

        if (isset($options['tools']) && is_array($options['tools']) && $options['tools'] !== []) {
            $payload['tools'] = array_values($options['tools']);
        }

        return $payload;
    }

    private function parseResponse(ResponseInterface $response, string $model): ChatResult
    {
        $status = $response->getStatusCode();
        $raw = (string) $response->getBody();

        if ($status < 200 || $status >= 300) {
            throw DeepSeekException::http($status, $raw);
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            throw DeepSeekException::notJson($raw);
        }

        $message = $decoded['choices'][0]['message'] ?? [];
        $content = is_string($message['content'] ?? null) ? $message['content'] : '';
        $toolCalls = is_array($message['tool_calls'] ?? null) ? $this->normalizeToolCalls($message['tool_calls']) : [];

        if (trim($content) === '' && $toolCalls === []) {
            throw DeepSeekException::emptyContent();
        }

        return $this->notifyUsage(new ChatResult(
            content: $content,
            usage: TokenUsage::fromResponse($decoded['usage'] ?? []),
            model: (string) ($decoded['model'] ?? $model),
            reasoningContent: is_string($message['reasoning_content'] ?? null) ? $message['reasoning_content'] : null,
            finishReason: $decoded['choices'][0]['finish_reason'] ?? null,
            toolCalls: $toolCalls,
        ));
    }

    private function wrapGuzzle(TransferException $e): DeepSeekException
    {
        if ($e instanceof RequestException && $e->hasResponse()) {
            $response = $e->getResponse();

            return DeepSeekException::http(
                $response->getStatusCode(),
                (string) $response->getBody(),
            );
        }

        return DeepSeekException::transport($e->getMessage());
    }

    private function backoff(int $attempt, ?DeepSeekException $error): void
    {
        // 1s, 2s, 4s… 429 起步等久一点，避免继续撞限流
        $base = $error?->httpStatus === 429 ? 3 : 1;
        $seconds = $base * (2 ** ($attempt - 1));

        Log::warning('deepseek.retry', [
            'attempt' => $attempt,
            'sleep_seconds' => $seconds,
            'status' => $error?->httpStatus,
            'message' => $error?->getMessage(),
        ]);

        sleep($seconds);
    }

    /**
     * 所有对外调用（chat / stream / 并发批量 / 带工具）的共同入口检查：
     * 先看 key 配了没有，再过执行层的额度检查。放在这里是因为它是唯一一处每个公开方法都会经过的地方。
     */
    private function assertConfigured(): void
    {
        if (! $this->isConfigured()) {
            throw DeepSeekException::missingApiKey();
        }

        if ($this->beforeCallListener !== null) {
            ($this->beforeCallListener)();
        }
    }

    private function client(): Client
    {
        // DeepSeek 要 /v1/ 前缀，智谱的 base_url 本身已经到 /v4，前缀为空
        $prefix = trim((string) ($this->config['api_prefix'] ?? 'v1'), '/');

        return $this->http ??= new Client([
            ...($this->handler !== null ? ['handler' => $this->handler] : []),
            'base_uri' => $this->config['base_url'].'/'.($prefix !== '' ? $prefix.'/' : ''),
            'timeout' => (int) $this->config['timeout'],
            'connect_timeout' => (int) $this->config['connect_timeout'],
            'http_errors' => false,
            'headers' => [
                'Authorization' => 'Bearer '.$this->config['api_key'],
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
        ]);
    }
}
