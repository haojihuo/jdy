<?php

namespace App\Domain\Generation;

use App\Domain\Generation\Contract\ValidationResult;
use App\Infrastructure\DeepSeek\DeepSeekException;
use App\Infrastructure\DeepSeek\TokenUsage;
use RuntimeException;

/**
 * 生成失败（传输层重试与回灌修正都用尽之后）。
 *
 * 带上最后一次的产出与校验结果：阶段服务可以据此降级 —— 例如打印模板
 * 直接换成模式库骨架，而不是让整个流程卡死。
 */
class GenerationFailedException extends RuntimeException
{
    public bool $stopped = false;

    public function __construct(
        string $message,
        public readonly Stage $stage,
        public readonly ?ValidationResult $validation = null,
        public readonly mixed $partialValue = null,
        public readonly ?TokenUsage $usage = null,
        public readonly bool $isTransport = false,
    ) {
        parent::__construct($message);
    }

    public static function transport(Stage $stage, DeepSeekException $e): self
    {
        // 这句话会原样显示在对话里：供应商名称和接口报错只进日志
        \Illuminate\Support\Facades\Log::warning('ai.generation.transport_failed', ['stage' => $stage->value, 'error' => $e->getMessage()]);

        return new self(
            'AI 暂时没有回应，请稍后再试一次。',
            $stage,
            isTransport: true,
        );
    }

    public static function validation(
        Stage $stage,
        ValidationResult $validation,
        mixed $partialValue = null,
        ?TokenUsage $usage = null,
    ): self {
        return new self(
            'AI 试了几次都没做对。可以再试一次，或者换个说法、说得更具体一点。',
            $stage,
            $validation,
            $partialValue,
            $usage,
        );
    }

    public static function missing(Stage $stage, string $key): self
    {
        return new self('AI 这次有内容没做出来，请再试一次。', $stage);
    }

    /** 用户点了停止，还没开始做：不算失败，下次接着做 */
    public static function stopped(Stage $stage): self
    {
        $e = new self('已停止，还没有开始做。', $stage);
        $e->stopped = true;

        return $e;
    }

    /** 可降级的前提是拿到了部分结果，纯传输失败只能重试 */
    public function canDegrade(): bool
    {
        return ! $this->isTransport && $this->partialValue !== null;
    }
}
