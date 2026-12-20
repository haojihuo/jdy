<?php

namespace App\Pm;

use App\Llm\ChatMessage;
use App\Llm\ChatRequest;
use App\Llm\ChatResponse;
use App\Llm\LlmGateway;
use App\Models\HsPmSession;

/**
 * PM 侧的模型调用薄封装：统一带 system_id / run_id(=session) / purpose=research，并把 token 与「思考时长」累计到会话 stats。
 */
final class Llm
{
    public function __construct(private readonly LlmGateway $gateway) {}

    public function gateway(): LlmGateway
    {
        return $this->gateway;
    }

    public function chat(HsPmSession $s, string $stage, ChatRequest $req, string $role = 'primary', string $step = ''): ChatResponse
    {
        $resp = $this->gateway->chat($stage, $req, $role, [
            'purpose' => 'research',
            'system_id' => $s->system_id,
            'run_id' => $s->id,
            'step' => $step !== '' ? $step : $stage,
        ] + self::billingCtx($s));
        $s->bumpStats([
            'prompt_tokens' => $resp->usage['prompt_tokens'],
            'completion_tokens' => $resp->usage['completion_tokens'],
            'thinking_ms' => $resp->durationMs,
        ]);

        return $resp;
    }

    /** 指定模型直连（回修逐级升级用），同样记账、同样累计到会话 stats。 */
    public function chatWith(HsPmSession $s, string $model, string $stage, ChatRequest $req, string $step = ''): ChatResponse
    {
        $resp = $this->gateway->chatWith($model, $req, [
            'purpose' => 'research', 'stage' => $stage,
            'system_id' => $s->system_id, 'run_id' => $s->id, 'step' => $step !== '' ? $step : $stage,
        ] + self::billingCtx($s));
        $s->bumpStats(['prompt_tokens' => $resp->usage['prompt_tokens'], 'completion_tokens' => $resp->usage['completion_tokens'], 'thinking_ms' => $resp->durationMs]);

        return $resp;
    }

    /** 指定模型要 JSON；解析失败再要一次。 @return array<string, mixed> */
    public function jsonWith(HsPmSession $s, string $model, string $stage, ChatRequest $req, string $step = ''): array
    {
        $resp = $this->chatWith($s, $model, $stage, $req->with(['jsonMode' => true]), $step);
        $j = $resp->json();
        if ($j !== null) {
            return $j;
        }
        $retry = $req->with(['jsonMode' => true, 'messages' => array_merge($req->messages, [$resp->toAssistantMessage(), ChatMessage::user('上面的输出不是合法 JSON。请只输出一个 JSON 对象，不要任何解释或 Markdown 围栏。')])]);

        return $this->chatWith($s, $model, $stage, $retry, $step.':retry')->json() ?? [];
    }

    /** 记账上下文（企业 AI 额度账本）：企业 = 会话企业，用户 = 发起会话的人 @return array{company_id:int, user_id:?int} */
    public static function billingCtx(HsPmSession $s): array
    {
        $actor = (int) (($s->context ?? [])['actor_user_id'] ?? 0);

        return ['company_id' => (int) $s->company_id, 'user_id' => $actor > 0 ? $actor : null];
    }

    /** 要 JSON 的调用：jsonMode + 解析失败时再试一次「只输出 JSON」。 @return array<string, mixed> */
    public function json(HsPmSession $s, string $stage, ChatRequest $req, string $role = 'primary', string $step = ''): array
    {
        $resp = $this->chat($s, $stage, $req->with(['jsonMode' => true]), $role, $step);
        $j = $resp->json();
        if ($j !== null) {
            return $j;
        }
        if ($resp->finishReason === 'length') {
            // 输出被截断：不要把截断的半截再喂回去（白白翻倍 prompt），直接要求精简重写，同时把正文预算翻倍（思考型模型的推理也占这份额度）
            $retry = $req->with(['jsonMode' => true, 'maxTokens' => min(60000, ($req->maxTokens ?? 8000) * 2), 'messages' => array_merge($req->messages, [
                ChatMessage::user('上一次输出因过长被截断。请把内容精简到一半以内：每条只保留最关键的信息与 [S#] 引用，去掉展开说明；只输出一个完整的 JSON 对象。'),
            ])]);
        } else {
            $retry = $req->with(['jsonMode' => true, 'messages' => array_merge($req->messages, [
                $resp->toAssistantMessage(),
                ChatMessage::user('上面的输出不是合法 JSON。请只输出一个 JSON 对象，不要任何解释或 Markdown 围栏。'),
            ])]);
        }
        $resp2 = $this->chat($s, $stage, $retry, $role, $step.':retry');

        return $resp2->json() ?? [];
    }
}
