<?php

namespace App\Insight\Agent;

use App\Infrastructure\DeepSeek\ChatResult;
use App\Infrastructure\Llm\ModelGateway;
use App\Infrastructure\DeepSeek\DeepSeekException;
use App\Infrastructure\DeepSeek\TokenUsage;
use App\Insight\Tools\InsightToolbox;
use App\Insight\Tools\ToolContext;
use App\Insight\Tools\ToolException;
use App\Billing\Points;
use App\Billing\UsageContext;
use App\Models\AiInsightTurn;
use Illuminate\Support\Facades\Log;

/**
 * 问数 Agent 的一轮：模型思考 → 调工具 → 再思考 → … → 最终回答。
 *
 * 事件通过 $emit(event, payload) 往外推（SSE 或测试收集）：
 *   thinking {delta}                         深度思考逐字
 *   step {index, tool, title, status, …}     每次工具调用的开始 / 完成 / 失败
 *   answer {delta} / answer_reset {}         最终回答逐字；若该轮其实在调工具则让前端清掉
 *   evidence {steps}                         本轮全部查询步骤（回答的依据）
 *
 * 消息回传规则（DeepSeek 要求）：同一轮内 assistant 消息必须带 reasoning_content 原样回传；
 * 跨轮历史只保留 user 与最终 assistant（含 reasoning_content），中间的 tool 往返不进历史。
 */
class InsightAgent
{
    public const MAX_ROUNDS = 12;

    public const MAX_TOOL_RESULT_CHARS = 12000;

    public const TOTAL_TIME_LIMIT = 150;

    public function __construct(
        private readonly ModelGateway $client,
        private readonly InsightToolbox $tools,
        private readonly AnswerBlocks $blocks = new AnswerBlocks,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $history  之前几轮的 user / assistant 消息（已含 reasoning_content）
     * @param  callable(string, array): void  $emit
     * @param  array{is_cancelled?: callable(): bool, intent?: Intent, model?: string}  $options
     * @return array{answer: string, reasoning: string, steps: list<array>, messages: list<array>, usage: TokenUsage, rounds: int, duration_ms: int, verification: array<string, mixed>, intent: array<string, mixed>, follow_ups: list<string>}
     *
     * @throws DeepSeekException
     * @throws TurnCancelled
     */
    public function run(string $question, ToolContext $ctx, array $history, callable $emit, array $options = []): array
    {
        $started = microtime(true);
        $now = new \DateTimeImmutable('now', new \DateTimeZone('Asia/Shanghai'));
        $weekday = ['日', '一', '二', '三', '四', '五', '六'][(int) $now->format('w')];

        $intent = $options['intent'] ?? Intent::classify($question, (bool) config('deepseek.agent_fast_thinking', false));
        $emit('intent', $intent->toArray());

        $isCancelled = isset($options['is_cancelled']) && is_callable($options['is_cancelled']) ? $options['is_cancelled'] : static fn (): bool => false;
        $usage = TokenUsage::zero();
        $reasoningAll = '';
        $answer = '';
        $contentBuffer = '';
        // 取消检查点：每个事件、模型流式期间每 3 秒、每轮开始
        $checkCancel = function () use ($isCancelled, $ctx, &$reasoningAll, &$contentBuffer, &$usage, $started): void {
            if (! $isCancelled()) {
                return;
            }
            $e = new TurnCancelled;
            $e->steps = $ctx->steps();
            $e->partialAnswer = trim(AnswerLinks::strip($contentBuffer));
            $e->reasoning = $reasoningAll;
            $e->usage = $usage;
            $e->durationMs = (int) round((microtime(true) - $started) * 1000);
            throw $e;
        };
        $rawEmit = $emit;
        $emit = static function (string $event, array $payload) use ($rawEmit, $checkCancel): void {
            $rawEmit($event, $payload);
            $checkCancel();
        };

        // 报告生成这类调用方自己定模式（hint=false 且显式给 reasoning_effort / max_tokens）；对话走意图分类
        $system = InsightPrompt::system($ctx, $now->format('Y年n月j日'), '星期'.$weekday);
        if (($options['hint'] ?? true) !== false) {
            $system .= "\n\n".$intent->hint();
        }
        $messages = [['role' => 'system', 'content' => $system]];
        foreach ($this->trimHistory($history) as $m) {
            $messages[] = $m;
        }
        $messages[] = ['role' => 'user', 'content' => $question];

        $toolDefs = $this->tools->definitions();
        $guardUsed = false;
        $silentRounds = 0;
        $stepIndex = 0;
        $rounds = 0;
        $modelOptions = array_merge(
            ['thinking' => $intent->thinking, 'reasoning_effort' => $intent->effort, 'max_tokens' => $intent->maxTokens],
            array_intersect_key($options, array_flip(['model', 'thinking', 'reasoning_effort', 'max_tokens', 'temperature'])),
        );

        for ($round = 1; $round <= self::MAX_ROUNDS; $round++) {
            $rounds = $round;
            $contentBuffer = '';
            $emittedContent = false;
            $answerStream = new AnswerStream;
            $checkCancel();
            // 这次调用最多能花多少点，交给这一轮的预算：不够就先补占，补不到就不调（RT4-2 复测：一次调用用掉的比剩下的多）
            $budget = UsageContext::current()->round();
            if ($budget !== null) {
                $budget->nextCallCap = $this->callCap($messages, $toolDefs, $modelOptions);
            }

            $result = $this->client->streamWithTools(
                $messages,
                $toolDefs,
                [
                    'on_reasoning' => function (string $delta) use ($emit, &$reasoningAll): void {
                        $reasoningAll .= $delta;
                        $emit('thinking', ['delta' => $delta]);
                    },
                    'on_content' => function (string $delta) use ($emit, &$contentBuffer, &$emittedContent, $answerStream): void {
                        $contentBuffer .= $delta;
                        $emittedContent = true;
                        // 逐字推送也不把模型写的外链、图片原样推出去（RT4-5 复测）：只推过滤后、已经定下来的部分
                        $safe = $answerStream->push($delta);
                        if ($safe !== '') {
                            $emit('answer', ['delta' => $safe]);
                        }
                    },
                    // 每 3 秒一个心跳：快速通道没有思考流，等首 token 时链路上不能一直没字节；同时顺便查取消
                    'on_tick' => static function (float $elapsed, bool $firstToken) use ($rawEmit, $checkCancel): void {
                        $rawEmit('ping', ['elapsed' => (int) round($elapsed), 'waiting' => ! $firstToken]);
                        $checkCancel();
                    },
                ],
                $modelOptions,
            );

            $usage = $usage->plus($result->usage);
            $messages[] = $result->toAssistantMessage();
            if (! $result->hasToolCalls()) {
                $rest = $answerStream->flush();
                if ($rest !== '') {
                    $emit('answer', ['delta' => $rest]);
                }
            }

            if ($result->hasToolCalls()) {
                // 这一轮的 content 只是过渡语，不是最终回答
                if ($emittedContent) {
                    $emit('answer_reset', []);
                }
                if ($reasoningAll !== '' && ! str_ends_with($reasoningAll, "\n")) {
                    $reasoningAll .= "\n\n";
                    $emit('thinking', ['delta' => "\n\n"]);
                }

                foreach ($result->toolCalls as $call) {
                    $messages[] = $this->runTool($call, $ctx, $emit, $stepIndex);
                    $stepIndex++;
                }

                if ($ctx->callsLeft() === 0) {
                    $messages[] = ['role' => 'user', 'content' => InsightPrompt::budgetExhausted()];
                }

                if (microtime(true) - $started > self::TOTAL_TIME_LIMIT) {
                    $messages[] = ['role' => 'user', 'content' => '时间已经不多了，请基于已有数据直接给出最终回答。'];
                }

                continue;
            }

            $answer = trim($result->content !== '' ? $result->content : $contentBuffer);

            // 想了半天一个字没说（思考把 max_tokens 用完了）：催它直接作答，最多催两次
            if ($answer === '' && $silentRounds < 2) {
                $silentRounds++;
                Log::info('ai-insight: 模型只有思考没有回答，催促作答', ['round' => $round, 'finish' => $result->finishReason]);
                $messages[] = ['role' => 'user', 'content' => InsightPrompt::answerNow()];

                continue;
            }

            // 数字守卫：一次工具没调却给了带数字的回答 → 让它回去查（只纠正一次）
            if (! $guardUsed && $ctx->callsUsed() === 0 && $this->looksNumeric($answer, $question)) {
                $guardUsed = true;
                $emit('answer_reset', []);
                $messages[] = ['role' => 'user', 'content' => InsightPrompt::numericGuard()];

                continue;
            }

            break;
        }

        if ($answer === '') {
            $answer = '抱歉，这个问题我没能在限定次数内查清楚。你可以换个说法再问一次，或者把时间范围说得更具体一些。';
            $emit('answer', ['delta' => $answer]);
        }

        // 结构化块回填真实数据 + 叙述数字核对。前端在 done 事件里拿到的是回填后的回答
        $verified = $this->blocks->verify($answer, $ctx->results(), $question);
        // 模型自己写的链接、图片不原样给出去（RT4-5）
        $answer = AnswerLinks::strip($verified['answer']);
        $verification = $verified['report'];
        if (($verification['fixed_cells'] ?? 0) > 0 || ($verification['unverified_numbers'] ?? []) !== []) {
            Log::info('ai-insight: 回答数字核对', [
                'fixed_cells' => $verification['fixed_cells'] ?? 0,
                'unverified' => $verification['unverified_numbers'] ?? [],
                'blocks' => count($verification['blocks'] ?? []),
            ]);
        }

        $steps = $ctx->steps();
        $rawEmit('evidence', ['steps' => $steps]);

        $followUps = FollowUps::suggest($question, $intent, $ctx);
        if ($followUps !== []) {
            $rawEmit('follow_ups', ['items' => $followUps]);
        }

        return [
            'answer' => $answer,
            'reasoning' => $reasoningAll,
            'steps' => $steps,
            'messages' => $this->historyMessages($question, $answer, $reasoningAll),
            'usage' => $usage,
            'rounds' => $rounds,
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            'verification' => $verification,
            'intent' => $intent->toArray(),
            'follow_ups' => $followUps,
        ];
    }

    /**
     * 执行一个 tool_call，返回要回灌给模型的 tool 消息。
     *
     * @param  array{id: string, function: array{name: string, arguments: string}}  $call
     */
    private function runTool(array $call, ToolContext $ctx, callable $emit, int $index): array
    {
        $name = (string) ($call['function']['name'] ?? '');
        $rawArgs = $call['function']['arguments'] ?? '{}';
        $args = is_array($rawArgs) ? $rawArgs : (json_decode((string) $rawArgs, true) ?: []);
        if (! is_array($args)) {
            $args = [];
        }

        $title = $this->tools->stepTitle($name, $args, $ctx);
        $emit('step', ['index' => $index, 'tool' => $name, 'title' => $title, 'status' => 'running', 'args' => $this->publicArgs($args)]);

        $started = microtime(true);

        try {
            $result = $this->tools->execute($name, $args, $ctx);
            if (in_array($name, ToolContext::DATA_TOOLS, true)) {
                // 步骤号（1 起）放在结果最前面：回答里的 jdy:table / jdy:chart 块用 "step": N 引用这一步的数据
                $result = ['step' => $index + 1] + $result;
                $ctx->attachResult($index + 1, $name, $result);
            }
            // 表单清单是模型选表的依据，截掉一半它就只看得见前一半的表；清单本身已经压缩过，放宽到 3 倍
            $content = $this->encodeResult($result, $name === 'list_forms' ? self::MAX_TOOL_RESULT_CHARS * 3 : self::MAX_TOOL_RESULT_CHARS);
            $last = $ctx->steps()[count($ctx->steps()) - 1] ?? [];

            $emit('step', [
                'index' => $index,
                'tool' => $name,
                'title' => $title,
                'status' => 'done',
                'summary' => $last['summary'] ?? null,
                'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            ]);
        } catch (ToolException $e) {
            $content = json_encode(['error' => $e->getMessage(), 'code' => $e->toolCode], JSON_UNESCAPED_UNICODE);
            $emit('step', [
                'index' => $index,
                'tool' => $name,
                'title' => $title,
                'status' => 'failed',
                'error' => $e->getMessage(),
                'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            ]);
        } catch (\Throwable $e) {
            Log::error('ai-insight: 工具执行异常', ['tool' => $name, 'error' => $e->getMessage()]);
            $content = json_encode(['error' => '工具内部错误：'.$e->getMessage()], JSON_UNESCAPED_UNICODE);
            $emit('step', ['index' => $index, 'tool' => $name, 'title' => $title, 'status' => 'failed', 'error' => '内部错误']);
        }

        return [
            'role' => 'tool',
            'tool_call_id' => (string) ($call['id'] ?? 'call_'.$index),
            'content' => $content,
        ];
    }

    private function encodeResult(array $result, int $maxChars = self::MAX_TOOL_RESULT_CHARS): string
    {
        $json = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        if ($json === false) {
            return '{"error":"结果无法序列化"}';
        }
        if (mb_strlen($json) > $maxChars) {
            $kept = mb_substr($json, 0, $maxChars);

            return $kept.InsightPrompt::truncatedNote($maxChars, mb_strlen($json));
        }

        return $json;
    }

    /**
     * 回答里有没有「像是数据」的数字。
     * 过滤掉问题里本来就有的数字（如「10月」）和日期 / 序号这类格式，避免误伤寒暄。
     */
    /**
     * 一次模型调用最多能花的点数：发出去的内容（按 3 字节算 1 个 token，中文约 1 字 1 token、英文和 JSON 约 4 字符 1 token，
     * 两头都只会估多）+ 最多输出的 token（max_tokens，含思考），乘这个模型的点数系数。缓存命中的折扣不算（只会估多）。
     *
     * @param  list<array<string, mixed>>  $messages
     * @param  list<array<string, mixed>>  $tools
     * @param  array<string, mixed>  $options
     */
    private function callCap(array $messages, array $tools, array $options): float
    {
        $sent = strlen((string) json_encode([$messages, $tools], JSON_UNESCAPED_UNICODE));
        $tokens = (int) ceil($sent / 3) + max(0, (int) ($options['max_tokens'] ?? 0));
        $points = app(Points::class);
        $model = (string) ($options['model'] ?? $this->client->agentModel());
        // 不按「模型名不认时退回的推理模型」算（那个系数是 4，按它算每次要多占几倍，余额不多的企业会问不了）；残留风险写在交接单
        $multiplier = $points->multiplier($model);

        return (float) ceil($tokens * $multiplier / max(1, $points->tokensPerPoint()));
    }

    private function looksNumeric(string $answer, string $question): bool
    {
        // 打招呼 / 寒暄：回答里出现「最近 7 天」「1～3 条建议」这类举例数字不算编数
        if (preg_match('/^\s*(你好|您好|hi|hello|嗨|在吗|在不在|谢谢|多谢|辛苦了|早上好|下午好|晚上好|你是谁|你能做什么|你会什么)[\s!！?？。~～]*$/iu', $question) === 1) {
            return false;
        }

        $stripped = preg_replace('/\d{4}[-\/年]\d{1,2}([-\/月]\d{1,2}日?)?/u', '', $answer) ?? $answer;
        $stripped = preg_replace('/^\s*\d+[.、)]\s/mu', '', $stripped) ?? $stripped;
        $stripped = preg_replace('/#+\s*\d+/u', '', $stripped) ?? $stripped;

        preg_match_all('/\d+(?:[.,]\d+)?/u', $stripped, $m);
        $numbers = array_unique($m[0]);
        preg_match_all('/\d+(?:[.,]\d+)?/u', $question, $q);
        $numbers = array_diff($numbers, $q[0]);

        return $numbers !== [];
    }

    /**
     * 跨轮历史：只留 user 与 assistant 最终回答（带 reasoning_content），最多 6 轮。
     *
     * @param  list<array<string, mixed>>  $history
     * @return list<array<string, mixed>>
     */
    private function trimHistory(array $history): array
    {
        $kept = [];
        foreach ($history as $m) {
            if (! is_array($m) || ! in_array($m['role'] ?? '', ['user', 'assistant'], true)) {
                continue;
            }
            $entry = ['role' => $m['role'], 'content' => (string) ($m['content'] ?? '')];
            if ($m['role'] === 'assistant' && ! empty($m['reasoning_content'])) {
                $entry['reasoning_content'] = mb_substr((string) $m['reasoning_content'], 0, 4000);
            }
            $kept[] = $entry;
        }

        return array_slice($kept, -12);
    }

    /** @return list<array<string, mixed>> */
    private function historyMessages(string $question, string $answer, string $reasoning): array
    {
        $assistant = ['role' => 'assistant', 'content' => AnswerBlocks::compactForHistory($answer)];
        if ($reasoning !== '') {
            $assistant['reasoning_content'] = $reasoning;
        }

        return [
            ['role' => 'user', 'content' => $question],
            $assistant,
        ];
    }

    private function publicArgs(array $args): array
    {
        return array_intersect_key($args, array_flip(['form_key', 'metrics', 'dimensions', 'filters', 'time', 'fields', 'phrase', 'metric', 'mode', 'dimension']));
    }
}
