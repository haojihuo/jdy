<?php

namespace App\Insight\Tools;

use App\Insight\Access\FormAccess;
use App\Insight\Access\LocalAggregator;
use App\Insight\Access\ScopeResolver;
use App\Models\AiFormSemantic;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * 一轮问答里工具共享的状态：谁在问、问哪套系统、有哪些表单卡、每张表的数据范围、
 * 已经调了几次工具、查询结果缓存。
 */
class ToolContext
{
    public const MAX_TOOL_CALLS = 10;

    public const CACHE_SECONDS = 60;

    /** @var array<string, FormAccess> */
    private array $access = [];

    private int $calls = 0;

    /** @var list<array<string, mixed>> 本轮每次工具调用的摘要（给前端步骤卡与「依据」） */
    private array $steps = [];

    /** @var array<int, array{tool: string, result: array<string, mixed>}> 取数类工具的完整结果，按「步骤号」（1 起）存，回答里的结构化块据此校验 / 回填 */
    private array $results = [];

    /**
     * @param  Collection<int, AiFormSemantic>  $cards
     */
    public function __construct(
        public readonly int $companyId,
        public readonly int $userId,
        public readonly int $systemAppId,
        public readonly string $systemName,
        public readonly Collection $cards,
        private readonly ScopeResolver $scopes,
        public readonly FormsQueryClient $forms,
        public readonly LocalAggregator $aggregator,
        public readonly TimeResolver $time,
    ) {}

    public static function make(int $companyId, int $userId, int $systemAppId, string $systemName, Collection $cards): self
    {
        return new self(
            $companyId,
            $userId,
            $systemAppId,
            $systemName,
            $cards,
            app(ScopeResolver::class),
            new FormsQueryClient($companyId, $userId, $systemAppId),
            new LocalAggregator,
            new TimeResolver,
        );
    }

    public function card(string $formKey): ?AiFormSemantic
    {
        $formKey = trim($formKey);
        foreach ($this->cards as $card) {
            if ($card->formKey() === $formKey || $card->column_key === $formKey) {
                return $card;
            }
        }
        // 容错：模型有时会直接用表单名
        foreach ($this->cards as $card) {
            if ($card->name === $formKey) {
                return $card;
            }
        }

        return null;
    }

    public function accessFor(AiFormSemantic $card): FormAccess
    {
        $key = (string) $card->column_id;

        return $this->access[$key] ??= $this->scopes->resolve($this->companyId, $this->userId, $this->systemAppId, (int) $card->column_id);
    }

    public function registerCall(): void
    {
        $this->calls++;
        if ($this->calls > self::MAX_TOOL_CALLS) {
            throw new ToolException('本轮查询次数已达上限（'.self::MAX_TOOL_CALLS.' 次），请基于已拿到的数据直接作答。', 'call_limit');
        }
    }

    public function callsUsed(): int
    {
        return $this->calls;
    }

    public function callsLeft(): int
    {
        return max(0, self::MAX_TOOL_CALLS - $this->calls);
    }

    /** @param  array<string, mixed>  $step */
    public function addStep(array $step): void
    {
        $this->steps[] = $step;
    }

    /** @return list<array<string, mixed>> */
    public function steps(): array
    {
        return $this->steps;
    }

    /** 取数类工具：aggregate / compare_periods / query_rows / distinct_values 的结果可以被回答里的块引用 */
    public const DATA_TOOLS = ['aggregate', 'compare_periods', 'query_rows', 'distinct_values'];

    /** @param  array<string, mixed>  $result */
    public function attachResult(int $step, string $tool, array $result): void
    {
        if (in_array($tool, self::DATA_TOOLS, true)) {
            $this->results[$step] = ['tool' => $tool, 'result' => $result];
        }
    }

    /** @return array<int, array{tool: string, result: array<string, mixed>}> */
    public function results(): array
    {
        return $this->results;
    }

    /**
     * 查询结果缓存：同一个人、同一张表、同样的查询参数，60 秒内不重复打表单服务。
     *
     * @template T
     *
     * @param  callable(): T  $compute
     * @return T
     */
    public function remember(string $kind, int $definitionId, array $payload, callable $compute): mixed
    {
        $key = 'ai-insight:q:'.sha1(json_encode([$this->companyId, $this->userId, $this->systemAppId, $kind, $definitionId, $payload]));

        $hit = Cache::get($key);
        if (is_array($hit) && array_key_exists('v', $hit)) {
            return $hit['v'];
        }

        $value = $compute();
        Cache::put($key, ['v' => $value], self::CACHE_SECONDS);

        return $value;
    }
}
