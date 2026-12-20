<?php

namespace Tests\Fakes;

use App\Infrastructure\DeepSeek\ChatResult;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Infrastructure\DeepSeek\DeepSeekException;
use App\Infrastructure\DeepSeek\TokenUsage;
use RuntimeException;

/**
 * 按队列返回预设结果的 DeepSeek 客户端。
 *
 * 只覆盖 chatJson / chatJsonConcurrent，其余行为继承真实类 —— 这样
 * buildPayload、重试等逻辑一旦改签名，测试会立刻编译不过而不是静默失效。
 */
class FakeDeepSeekClient extends DeepSeekClient
{
    /** @var array<int, ChatResult|DeepSeekException> */
    private array $queue = [];

    /** @var array<int, array{messages: array, options: array}> 记录每次调用，便于断言回灌内容 */
    public array $calls = [];

    /** @var (callable(array): (array|string|null))|null 队列空时的兜底应答 */
    private $responder = null;

    public function __construct(array $overrides = [])
    {
        parent::__construct($overrides + [
            'api_key' => 'test-key',
            'base_url' => 'https://api.deepseek.test',
            'model' => 'deepseek-chat',
            'reasoner_model' => 'deepseek-reasoner',
            'timeout' => 5,
            'connect_timeout' => 2,
            'request_time_limit' => 60,
            'max_tokens' => 8192,
            'temperature' => 0.2,
            'max_attempts' => 1,
            'max_repair_rounds' => 2,
            'fields_concurrency' => 2,
            'session_token_budget' => 0,
        ]);
    }

    public function pushJson(array $payload, int $totalTokens = 100): self
    {
        return $this->pushRaw(json_encode($payload, JSON_UNESCAPED_UNICODE), null, $totalTokens);
    }

    public function pushRaw(string $content, ?string $finishReason = null, int $totalTokens = 100): self
    {
        $this->queue[] = $this->result($content, $finishReason, $totalTokens);

        return $this;
    }

    private function result(string $content, ?string $finishReason = null, int $totalTokens = 100): ChatResult
    {
        return new ChatResult(
            content: $content,
            usage: new TokenUsage(
                promptTokens: (int) floor($totalTokens / 2),
                completionTokens: (int) ceil($totalTokens / 2),
                totalTokens: $totalTokens,
            ),
            model: 'deepseek-chat',
            finishReason: $finishReason,
        );
    }

    /**
     * 按请求内容现场编一个应答。
     *
     * 队列适合「我要精确控制这三次调用」，端到端跑一整条流水线时不适用 ——
     * 一趟下来几十次调用，逐条摆出来只会把测试写成一份无人看得懂的数据堆。
     * 回调拿到 messages 自己判断该答什么；返回 null 表示这一次仍走队列。
     *
     * @param  callable(array): (array|string|null)  $responder
     */
    public function respondWith(callable $responder): self
    {
        $this->responder = $responder;

        return $this;
    }

    public function pushError(DeepSeekException $error): self
    {
        $this->queue[] = $error;

        return $this;
    }

    public function isConfigured(): bool
    {
        return true;
    }

    /** 非 JSON 模式（AI 小工具的视觉 / 思考档走这里），同一条队列 */
    public function chat(array $messages, array $options = []): ChatResult
    {
        return $this->chatJson($messages, $options);
    }

    public function chatJson(array $messages, array $options = []): ChatResult
    {
        $this->calls[] = ['messages' => $messages, 'options' => $options];

        $next = array_shift($this->queue);

        if ($next === null && $this->responder !== null) {
            $answer = ($this->responder)($messages);

            if ($answer !== null) {
                return $this->result(is_array($answer) ? json_encode($answer, JSON_UNESCAPED_UNICODE) : $answer);
            }
        }

        if ($next === null) {
            throw new RuntimeException('FakeDeepSeekClient 的队列已空，但还有第 '.count($this->calls).' 次调用。');
        }

        if ($next instanceof DeepSeekException) {
            throw $next;
        }

        return $next;
    }

    /** @var (callable(string): void)|null 并发批次里每一项交付（onFulfilled 跑完）之后调一下，测「中途能看到什么」 */
    public $afterFulfilled = null;

    public function chatJsonConcurrent(array $requests, ?int $concurrency = null, ?callable $onFulfilled = null): array
    {
        $results = [];

        foreach ($requests as $key => $request) {
            if (\App\Infrastructure\Llm\DispatchGate::closed()) {
                $results[$key] = DeepSeekException::notDispatched(); // 和真实客户端一样：没派的不回调

                continue;
            }
            try {
                $results[$key] = $this->chatJson($request['messages'], $request['options'] ?? []);
            } catch (DeepSeekException $e) {
                $results[$key] = $e;
            }

            if ($onFulfilled !== null) {
                $onFulfilled((string) $key, $results[$key]);
            }

            if ($this->afterFulfilled !== null) {
                ($this->afterFulfilled)((string) $key);
            }
        }

        return $results;
    }

    /** 每个增量多少个字符。小一点才能测到 \uXXXX、引号这些跨块边界 */
    public int $streamChunkChars = 5;

    /** @var array<int, array{key: string|null, chunks: int}> 记录流式调用被切成了几块 */
    public array $streamCalls = [];

    /**
     * 流式：把预设应答按固定大小切块回调，模拟模型逐字吐出。
     */
    public function stream(array $messages, callable $onDelta, array $options = []): ChatResult
    {
        $result = $this->chatJson($messages, $options);
        $chunks = 0;

        foreach (mb_str_split($result->content, max(1, $this->streamChunkChars)) as $piece) {
            $onDelta($piece);
            $chunks++;
        }

        $this->streamCalls[] = ['key' => null, 'chunks' => $chunks];

        return $result;
    }

    /**
     * 预置一次 Agent 应答：先吐 reasoning，再要么发工具调用、要么给最终内容。
     *
     * @param  list<array{name: string, arguments: array|string, id?: string}>  $toolCalls
     */
    public function pushAgentTurn(string $reasoning, array $toolCalls = [], string $content = '', int $totalTokens = 100): self
    {
        $calls = [];
        foreach ($toolCalls as $i => $call) {
            $calls[] = [
                'id' => $call['id'] ?? ('call_'.count($this->queue).'_'.$i),
                'type' => 'function',
                'function' => [
                    'name' => $call['name'],
                    'arguments' => is_string($call['arguments']) ? $call['arguments'] : json_encode($call['arguments'], JSON_UNESCAPED_UNICODE),
                ],
            ];
        }

        $this->queue[] = new ChatResult(
            content: $content,
            usage: new TokenUsage(promptTokens: (int) floor($totalTokens / 2), completionTokens: (int) ceil($totalTokens / 2), totalTokens: $totalTokens),
            model: 'deepseek-v4-flash',
            reasoningContent: $reasoning,
            finishReason: $calls === [] ? 'stop' : 'tool_calls',
            toolCalls: $calls,
        );

        return $this;
    }

    /** @var array<int, array{messages: array, tools: array, options: array}> */
    public array $agentCalls = [];

    public function streamWithTools(array $messages, array $tools, array $callbacks = [], array $options = []): ChatResult
    {
        $this->agentCalls[] = ['messages' => $messages, 'tools' => $tools, 'options' => $options];
        $this->calls[] = ['messages' => $messages, 'options' => $options];

        $next = array_shift($this->queue);

        if ($next === null && $this->responder !== null) {
            $answer = ($this->responder)($messages);
            if ($answer !== null) {
                $next = $this->result(is_array($answer) ? json_encode($answer, JSON_UNESCAPED_UNICODE) : $answer);
            }
        }

        if ($next === null) {
            throw new RuntimeException('FakeDeepSeekClient 的队列已空，但还有第 '.count($this->calls).' 次调用。');
        }

        if ($next instanceof DeepSeekException) {
            throw $next;
        }

        if (($next->reasoningContent ?? '') !== '' && isset($callbacks['on_reasoning'])) {
            foreach (mb_str_split($next->reasoningContent, max(1, $this->streamChunkChars)) as $piece) {
                ($callbacks['on_reasoning'])($piece);
            }
        }
        if ($next->content !== '' && isset($callbacks['on_content'])) {
            foreach (mb_str_split($next->content, max(1, $this->streamChunkChars)) as $piece) {
                ($callbacks['on_content'])($piece);
            }
        }

        return $next;
    }

    /**
     * 并发流式：逐条模拟。为了测到「几条流交错到达」，先把所有流各推一块，再轮着推完。
     */
    public function streamJsonConcurrent(array $requests, callable $onDelta, ?callable $onFulfilled = null, ?int $concurrency = null, ?callable $onTick = null): array
    {
        $results = [];
        $pieces = [];

        foreach ($requests as $key => $request) {
            if (\App\Infrastructure\Llm\DispatchGate::closed()) {
                $results[$key] = DeepSeekException::notDispatched(); // 和真实客户端一样：没派的不回调

                continue;
            }
            try {
                $results[$key] = $this->chatJson($request['messages'], $request['options'] ?? []);
                $pieces[$key] = mb_str_split($results[$key]->content, max(1, $this->streamChunkChars));
            } catch (DeepSeekException $e) {
                $results[$key] = $e;
                $pieces[$key] = [];
            }
        }

        // 轮转推送，模拟真实并发时几条流交错到达
        $remaining = array_filter($pieces, static fn (array $p): bool => $p !== []);

        while ($remaining !== []) {
            foreach (array_keys($remaining) as $key) {
                $onDelta((string) $key, array_shift($remaining[$key]));

                if ($remaining[$key] === []) {
                    unset($remaining[$key]);
                }
            }
        }

        foreach ($results as $key => $result) {
            $this->streamCalls[] = ['key' => (string) $key, 'chunks' => count($pieces[$key])];

            if ($onFulfilled !== null) {
                $onFulfilled((string) $key, $result);
            }
        }

        return $results;
    }

    public function remaining(): int
    {
        return count($this->queue);
    }

    /** 最近一次调用里回灌给模型的修正指令 */
    public function lastRepairInstruction(): ?string
    {
        $last = $this->calls[count($this->calls) - 1] ?? null;

        if ($last === null) {
            return null;
        }

        $messages = $last['messages'];
        $tail = $messages[count($messages) - 1] ?? null;

        return ($tail['role'] ?? '') === 'user' ? (string) $tail['content'] : null;
    }
}
