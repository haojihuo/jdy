<?php

namespace App\Domain\Generation;

use App\Domain\Generation\Contract\ValidationIssue;
use App\Domain\Generation\Contract\ValidationResult;
use App\Domain\Generation\Turn\TurnContext;
use App\Domain\Generation\Turn\TurnStream;
use App\Infrastructure\DeepSeek\ChatResult;
use App\Infrastructure\Llm\DispatchGate;
use App\Infrastructure\Llm\ModelGateway;
use App\Infrastructure\DeepSeek\DeepSeekException;
use App\Infrastructure\DeepSeek\ThinkingSplitter;
use App\Infrastructure\DeepSeek\TokenUsage;
use App\Models\AiGenSession;
use Illuminate\Support\Facades\Log;

/**
 * 「调用 → 校验 → 回灌修正」的执行器，所有阶段共用。
 *
 * 三级容错：
 *  1. 传输层失败（超时 / 429 / 5xx）→ DeepSeekClient 内部退避重试
 *  2. 输出不合契约 → 把 validator 的错误原文回灌给模型，要求它改（默认最多 2 轮）
 *  3. 仍然不合格 → 抛 GenerationFailedException，由阶段服务决定降级到模式库默认值
 *     还是直接标红等人工处理。绝不把带 error 的结果当成功返回。
 *
 * 有回合在跑（TurnContext::current() 不为 null）时可以走流式：模型输出的 JSON 边收
 * 边拆成「开头的 thinking」和「其余 JSON」两股推给浏览器；修正轮也会推一条状态行。
 * 没有回合（老向导、测试、同步调用）时行为与以前一字不差。
 *
 * options 里与流式有关的键：
 *  - stream        bool   有回合时是否流式（run 默认 true，runBatch 默认 false）
 *  - scope / scope_label  thinking 的分组（并行多条时按 key 分组）
 *  - json_key      string 设了就把 JSON 部分也逐字推出去（目录阶段）
 *  - on_item       callable(key, outcome|GenerationFailedException)  runBatch 每项完成即回调
 *  - labels        array<key, string>  runBatch 每项的显示名
 *  - concurrency   int    runBatch 并发数
 */
class GenerationRunner
{
    /** 模型这么多秒还没开始吐字，就在状态行上提示「排队中」 */
    public const QUEUE_HINT_AFTER_SECONDS = 15;

    public function __construct(
        private readonly ModelGateway $client,
        private readonly SessionService $sessions,
    ) {}

    /**
     * @template T
     *
     * @param  callable(array): array{value: mixed, validation: ValidationResult}  $interpret
     *                                                                                         把模型的 JSON 解释成业务对象并给出校验结果
     * @return array{value: mixed, validation: ValidationResult, usage: TokenUsage, rounds: int, thinking: string}
     *
     * @throws GenerationFailedException
     */
    public function run(
        AiGenSession $session,
        Stage $stage,
        string $systemPrompt,
        string $userPrompt,
        callable $interpret,
        array $options = [],
    ): array {
        $this->sessions->assertWithinBudget($session);

        $maxRounds = (int) ($options['max_repair_rounds'] ?? config('deepseek.max_repair_rounds'));
        $turn = TurnContext::current();
        $streaming = $turn !== null && (bool) ($options['stream'] ?? true);

        $messages = [
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'user', 'content' => $userPrompt],
        ];

        $this->sessions->recordMessage($session, $stage, 'user', $userPrompt);

        $totalUsage = TokenUsage::zero();
        $lastValidation = null;
        $lastResult = null;
        $firstMessageId = null;
        $thinking = '';

        for ($round = 0; $round <= $maxRounds; $round++) {
            if ($round > 0 && $turn !== null) {
                $turn->status('repair', '检查出几处不对，正在改');
            }

            try {
                if ($streaming) {
                    [$result, $roundThinking] = $this->streamOnce($turn, $messages, $options);
                    $thinking = $roundThinking !== '' ? $roundThinking : $thinking;
                } else {
                    $result = $this->client->chatJson($messages, $this->clientOptions($options));
                }
            } catch (DeepSeekException $e) {
                throw GenerationFailedException::transport($stage, $e);
            }

            $totalUsage = $totalUsage->plus($result->usage);

            $message = $this->sessions->recordMessage(
                $session,
                $stage,
                'assistant',
                $result->content,
                $result->usage,
                $result->model,
                $result->reasoningContent,
                $round > 0 ? $firstMessageId : null,
                $round,
            );

            $firstMessageId ??= $message->id;

            // 被 max_tokens 截断的 JSON 一定残缺，与其解析失败不如直接当作可修正错误
            if ($result->wasTruncated()) {
                $lastValidation = (new ValidationResult)->add(
                    ValidationIssue::error(
                        'output.truncated',
                        '输出被长度限制截断，JSON 不完整。',
                        null,
                        '精简描述性文字，只输出必要字段；如内容确实过多，请减少单次输出的条目数量。',
                    ),
                );
            } else {
                try {
                    $decoded = $result->json();
                } catch (DeepSeekException $e) {
                    $lastValidation = (new ValidationResult)->add(
                        ValidationIssue::error(
                            'output.not_json',
                            '输出不是合法 JSON 对象。',
                            null,
                            '只输出一个 JSON 对象，不要包含 Markdown 代码块标记或任何解释文字。',
                        ),
                    );
                    $decoded = null;
                }

                if ($decoded !== null) {
                    if ($thinking === '' && is_string($decoded['thinking'] ?? null)) {
                        $thinking = $decoded['thinking'];
                    }

                    $interpreted = $interpret(self::withoutThinking($decoded));
                    $lastValidation = $interpreted['validation'];
                    $lastResult = $interpreted['value'];

                    if ($lastValidation->passed()) {
                        if ($round > 0) {
                            $turn?->statusDone('repair', '检查修改完成');
                        }

                        return [
                            'value' => $lastResult,
                            'validation' => $lastValidation,
                            'usage' => $totalUsage,
                            'rounds' => $round,
                            'thinking' => $thinking,
                        ];
                    }
                }
            }

            if ($round === $maxRounds) {
                // 最后一轮为什么还是不行也要留底：以前只记前几轮的 repair，放弃那一轮的原因查不到（会话 35）
                Log::info('ai.generation.gave_up', [
                    'session_id' => $session->id,
                    'stage' => $stage->value,
                    'round' => $round,
                    'errors' => array_map(
                        fn ($i): array => $i->toArray(),
                        $lastValidation?->errors() ?? [],
                    ),
                ]);

                break;
            }

            Log::info('ai.generation.repair', [
                'session_id' => $session->id,
                'stage' => $stage->value,
                'round' => $round + 1,
                'errors' => array_map(
                    fn ($i): array => $i->toArray(),
                    $lastValidation?->errors() ?? [],
                ),
            ]);

            // 把模型自己的输出和错误清单一起回灌，让它在原基础上改而不是重新编
            $messages[] = ['role' => 'assistant', 'content' => $result->content];
            $messages[] = ['role' => 'user', 'content' => $lastValidation->toRepairInstruction()];
        }

        throw GenerationFailedException::validation(
            $stage,
            $lastValidation ?? ValidationResult::ok(),
            $lastResult,
            $totalUsage,
        );
    }

    /**
     * 并发跑一批同构生成（逐表单字段就走这条路）。
     *
     * 单个失败不影响整批：失败项返回 GenerationFailedException，调用方逐个决定降级策略。
     * 需要修正的项会在并发结束后串行补一轮，避免修正风暴把限流打满。
     *
     * 每一项一有结论（合格 / 彻底失败）就回调 on_item，调用方可以立刻把它落地展示；
     * 需要修正的项要等修正轮有结论才回调。
     *
     * @param  array<string, array{system: string, user: string, options?: array}>  $requests
     * @param  callable(string, array): array{value: mixed, validation: ValidationResult}  $interpret
     * @return array{results: array<string, array{value: mixed, validation: ValidationResult}|GenerationFailedException>, usage: TokenUsage, thinking: array<string, string>}
     */
    public function runBatch(
        AiGenSession $session,
        Stage $stage,
        array $requests,
        callable $interpret,
        array $sharedOptions = [],
    ): array {
        $this->sessions->assertWithinBudget($session);

        if ($requests === []) {
            return ['results' => [], 'usage' => TokenUsage::zero(), 'thinking' => []];
        }

        $turn = TurnContext::current();
        $streaming = $turn !== null && (bool) ($sharedOptions['stream'] ?? false);
        $onItem = $sharedOptions['on_item'] ?? null;
        $labels = is_array($sharedOptions['labels'] ?? null) ? $sharedOptions['labels'] : [];
        $jsonStream = $streaming && (bool) ($sharedOptions['json_key'] ?? false);
        $concurrency = isset($sharedOptions['concurrency']) ? (int) $sharedOptions['concurrency'] : null;
        $maxRounds = (int) ($sharedOptions['max_repair_rounds'] ?? config('deepseek.max_repair_rounds'));

        $payloads = [];

        foreach ($requests as $key => $request) {
            $payloads[$key] = [
                'messages' => [
                    ['role' => 'system', 'content' => $request['system']],
                    ['role' => 'user', 'content' => $request['user']],
                ],
                'options' => $this->clientOptions(($request['options'] ?? []) + $sharedOptions),
            ];
        }

        $totalUsage = TokenUsage::zero();
        $results = [];
        $needsRepair = [];
        $thinking = [];

        $settle = function (string $key, array|GenerationFailedException $outcome) use (&$results, $onItem): void {
            $results[$key] = $outcome;

            if ($onItem !== null) {
                $onItem($key, $outcome);
            }
        };

        $handle = function (string $key, ChatResult|DeepSeekException $response, int $round, array $pending) use (
            $session, $stage, $interpret, $maxRounds, $settle, &$totalUsage, &$needsRepair, &$thinking,
        ): void {
            if ($response instanceof DeepSeekException) {
                $settle($key, GenerationFailedException::transport($stage, $response));

                return;
            }

            $totalUsage = $totalUsage->plus($response->usage);
            $this->recordBatchMessage($session, $stage, $key, $response, $round);

            $outcome = $this->interpretResponse($response, function (array $json) use ($interpret, $key, &$thinking): array {
                if (! isset($thinking[$key]) && is_string($json['thinking'] ?? null)) {
                    $thinking[$key] = $json['thinking'];
                }

                return $interpret($key, self::withoutThinking($json));
            });

            if ($outcome['validation']->passed()) {
                $settle($key, $outcome);

                return;
            }

            if ($round >= $maxRounds) {
                $settle($key, GenerationFailedException::validation($stage, $outcome['validation'], $outcome['value'], $totalUsage));

                return;
            }

            $needsRepair[$key] = [
                'messages' => array_merge($pending['messages'], [
                    ['role' => 'assistant', 'content' => $response->content],
                    ['role' => 'user', 'content' => $outcome['validation']->toRepairInstruction()],
                ]),
                'options' => $pending['options'],
                'last' => $outcome,
            ];
        };

        $dispatch = function (array $batch, int $round) use ($turn, $streaming, $jsonStream, $labels, $concurrency, $sharedOptions, $handle, &$thinking): void {
            $requests = array_map(
                static fn (array $r): array => ['messages' => $r['messages'], 'options' => $r['options']],
                $batch,
            );

            if (! $streaming) {
                $this->client->chatJsonConcurrent(
                    $requests,
                    $concurrency,
                    static fn (string $key, ChatResult|DeepSeekException $response) => $handle($key, $response, $round, $batch[$key]),
                );

                return;
            }

            /** @var array<string, ThinkingSplitter> $splitters */
            $splitters = [];

            foreach (array_keys($batch) as $key) {
                $label = (string) ($labels[$key] ?? $key);
                $splitters[$key] = new ThinkingSplitter(
                    static fn (string $text) => $turn->thinkingDelta($text, (string) $key, $label),
                    $jsonStream ? static fn (string $text) => $turn->jsonDelta((string) $key, $text) : static fn (string $text) => null,
                );

                $requests[$key]['options'] += ['reasoning_scope' => (string) $key, 'reasoning_label' => $label];

                if ($jsonStream) {
                    $turn->jsonStart((string) $key, $label);
                }
            }

            $this->client->streamJsonConcurrent(
                $requests,
                static fn (string $key, string $text) => $splitters[$key]->push($text),
                function (string $key, ChatResult|DeepSeekException $response) use ($turn, $jsonStream, $splitters, $handle, $round, $batch, &$thinking): void {
                    $splitters[$key]->finish();

                    if (! $response instanceof DeepSeekException) {
                        $turn->hint(null);
                    }

                    // 只收这一个模块的尾巴：别的模块还在说
                    $turn->flush((string) $key);

                    if ($splitters[$key]->hadThinking()) {
                        $thinking[$key] = $splitters[$key]->thinking();
                    }

                    if ($jsonStream) {
                        $turn->jsonEnd((string) $key, ! $response instanceof DeepSeekException, $response instanceof DeepSeekException ? $response->getMessage() : null);
                    }

                    $handle($key, $response, $round, $batch[$key]);
                },
                $concurrency,
                self::tickHandler($turn),
            );
        };

        $dispatch($payloads, 0);

        for ($round = 1; $round <= $maxRounds && $needsRepair !== [] && ! DispatchGate::closed(); $round++) {
            $batch = $needsRepair;
            $needsRepair = [];

            $turn?->status('repair', sprintf('检查出 %d 项不对，正在改', count($batch)));
            $dispatch($batch, $round);
        }

        if ($turn !== null) {
            $turn->statusDone('repair', '检查修改完成');
        }

        // 修正轮数用尽仍未处理的（例如 maxRounds=0）统一落成失败
        foreach ($needsRepair as $key => $pending) {
            if (DispatchGate::closed()) {
                continue; // 停在修正之前：当作没做完，下次接着做
            }
            $settle($key, GenerationFailedException::validation(
                $stage,
                $pending['last']['validation'],
                $pending['last']['value'],
                $totalUsage,
            ));
        }

        $this->sessions->addUsage($session, $totalUsage);

        // 保持入参顺序
        $ordered = [];
        foreach (array_keys($requests) as $key) {
            $ordered[$key] = $results[$key] ?? (DispatchGate::closed() ? GenerationFailedException::stopped($stage) : GenerationFailedException::missing($stage, $key));
        }

        return ['results' => $ordered, 'usage' => $totalUsage, 'thinking' => $thinking];
    }

    /**
     * 一次流式调用：thinking 推给回合，JSON 按需推给回合。
     *
     * @return array{0: ChatResult, 1: string}
     *
     * @throws DeepSeekException
     */
    private function streamOnce(TurnStream $turn, array $messages, array $options): array
    {
        $scope = isset($options['scope']) ? (string) $options['scope'] : null;
        $scopeLabel = isset($options['scope_label']) ? (string) $options['scope_label'] : null;
        $jsonKey = isset($options['json_key']) ? (string) $options['json_key'] : null;

        $splitter = new ThinkingSplitter(
            static fn (string $text) => $turn->thinkingDelta($text, $scope, $scopeLabel),
            $jsonKey !== null ? static fn (string $text) => $turn->jsonDelta($jsonKey, $text) : static fn (string $text) => null,
        );

        if ($jsonKey !== null) {
            $turn->jsonStart($jsonKey, (string) ($options['json_label'] ?? ''));
        }

        try {
            $result = $this->client->stream(
                $messages,
                static fn (string $delta) => $splitter->push($delta),
                // 打开深度思考时，真实思考由 ModelGateway 推给回合；分组与这里的 thinking 一致
                $this->clientOptions($options) + ['json' => true, 'on_tick' => self::tickHandler($turn)]
                    + ($scope !== null ? ['reasoning_scope' => $scope, 'reasoning_label' => $scopeLabel] : []),
            );
        } catch (DeepSeekException $e) {
            // 失败时不去掉「模型排队中」的括注：那正是失败的原因，留着给用户看
            $splitter->finish();
            $turn->flush();

            if ($jsonKey !== null) {
                $turn->jsonEnd($jsonKey, false, $e->getMessage());
            }

            throw $e;
        }

        $splitter->finish();
        $turn->hint(null);
        $turn->flush();

        if ($jsonKey !== null) {
            $turn->jsonEnd($jsonKey, true);
        }

        return [$result, $splitter->thinking()];
    }

    /** 只把模型认识的键传给客户端，流式相关的控制键留在这一层 */
    private function clientOptions(array $options): array
    {
        unset(
            $options['stream'], $options['scope'], $options['scope_label'], $options['json_key'], $options['json_label'],
            $options['on_item'], $options['labels'], $options['concurrency'], $options['max_repair_rounds'],
        );

        return $options;
    }

    /**
     * 模型还没吐字时客户端每隔几秒回调一次：续心跳免得被当成失联；
     * 排队超过十几秒就在状态行上括注一句，让用户知道慢在模型那头。
     *
     * @return callable(float, bool): void
     */
    public static function tickHandler(TurnStream $turn): callable
    {
        $hinted = false;

        return static function (float $waited, bool $started) use ($turn, &$hinted): void {
            $turn->heartbeat();

            if (! $started && ! $hinted && $waited >= self::QUEUE_HINT_AFTER_SECONDS) {
                $hinted = true;
                $turn->hint('模型排队中，请稍候');
            } elseif ($started && $hinted) {
                $hinted = false;
                $turn->hint(null);
            }
        };
    }

    /** @param array<string, mixed> $json */
    public static function withoutThinking(array $json): array
    {
        unset($json['thinking']);

        return $json;
    }

    /**
     * @param  callable(array): array{value: mixed, validation: ValidationResult}  $interpret
     * @return array{value: mixed, validation: ValidationResult}
     */
    private function interpretResponse(ChatResult $response, callable $interpret): array
    {
        if ($response->wasTruncated()) {
            return [
                'value' => null,
                'validation' => (new ValidationResult)->add(
                    ValidationIssue::error(
                        'output.truncated',
                        '输出被长度限制截断，JSON 不完整。',
                        null,
                        '精简描述性文字，减少字段数量后重新输出完整 JSON。',
                    ),
                ),
            ];
        }

        try {
            $decoded = $response->json();
        } catch (DeepSeekException) {
            return [
                'value' => null,
                'validation' => (new ValidationResult)->add(
                    ValidationIssue::error(
                        'output.not_json',
                        '输出不是合法 JSON 对象。',
                        null,
                        '只输出一个 JSON 对象，不要带 Markdown 代码块标记。',
                    ),
                ),
            ];
        }

        return $interpret($decoded);
    }

    private function recordBatchMessage(
        AiGenSession $session,
        Stage $stage,
        string $key,
        ChatResult $response,
        int $round,
    ): void {
        // 并发批次里用 key 标注是哪张表单，便于复盘某张表单为什么生成失败
        $this->sessions->recordMessage(
            $session,
            $stage,
            'assistant',
            "[{$key}] ".$response->content,
            null, // 用量在批次结束后统一累计，避免每条都写一次 session
            $response->model,
            $response->reasoningContent,
            null,
            $round,
        );
    }
}
