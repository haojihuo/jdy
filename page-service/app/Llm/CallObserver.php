<?php

namespace App\Llm;

/** 模型请求的旁听：每试一次记一笔；换型号、等着重试时说一声。 */
interface CallObserver
{
    /**
     * 试了一次（成了或者没成）。
     *
     * @param  array<string, mixed>  $row  provider, model, attempt, fallback, status(ok|error), error_kind, error_code, http_status, error,
     *                                     prompt_tokens, completion_tokens, reasoning_tokens, cached_tokens, first_chunk_ms, duration_ms, finish_reason
     */
    public function attempt(array $row): void;

    /** 这个型号不行了，换下一个 */
    public function switched(ModelSpec $from, ModelSpec $to, LlmException $why): void;

    /** 要等几秒再试同一个型号 */
    public function waiting(ModelSpec $spec, int $seconds, LlmException $why): void;
}
