<?php

namespace App\Llm;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * 对单个模型发一次 chat.completions（带重试）。
 * 重试：连接 / DNS / 超时、429、5xx；不重试：4xx（参数错、未开通、余额不足）。
 */
final class OpenAiCompatibleClient
{
    public function __construct(
        private readonly ModelRegistry $registry,
        private readonly PayloadShaper $shaper = new PayloadShaper,
    ) {}

    public function chat(string $model, ChatRequest $req, string $purpose = 'pipeline'): ChatResponse
    {
        $spec = $this->registry->spec($model);
        $provider = $this->registry->provider($spec->provider);
        $key = $this->registry->apiKey($spec->provider, $purpose);
        if ($key === null) {
            throw new LlmException("厂商 {$spec->provider} 未配置密钥", $spec->provider, $model, false);
        }

        $payload = $this->shaper->shape($spec, (string) ($provider['thinking_style'] ?? ''), $req);
        $url = rtrim((string) $provider['base_url'], '/').(string) ($provider['chat_path'] ?? '/chat/completions');
        $http = $this->registry->http();
        $maxAttempts = max(1, (int) ($http['max_attempts'] ?? 3));
        $backoff = (int) ($http['backoff_ms'] ?? 1500);

        $started = hrtime(true);
        $last = null;
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                $resp = Http::withToken($key)
                    ->acceptJson()
                    ->connectTimeout((int) ($http['connect_timeout'] ?? 10))
                    ->timeout((int) ($http['timeout'] ?? 600))
                    ->post($url, $payload);
            } catch (ConnectionException $e) {
                $last = new LlmException("连接失败：{$e->getMessage()}", $spec->provider, $model, true);
                $this->sleep($backoff * $attempt, $attempt, $maxAttempts);

                continue;
            } catch (Throwable $e) {
                throw new LlmException("请求异常：{$e->getMessage()}", $spec->provider, $model, false);
            }

            if ($resp->successful()) {
                return $this->parse($spec, $resp, (int) ((hrtime(true) - $started) / 1e6), $attempt);
            }

            $status = $resp->status();
            $err = $this->errorOf($resp);
            $retryable = $status === 429 || $status >= 500;
            $last = new LlmException("HTTP {$status} {$err['code']}: {$err['message']}", $spec->provider, $model, $retryable, $status, $err['code']);
            if (! $retryable) {
                throw $last;
            }
            $this->sleep($backoff * $attempt, $attempt, $maxAttempts);
        }

        throw $last ?? new LlmException('未知错误', $spec->provider, $model, true);
    }

    private function sleep(int $ms, int $attempt, int $max): void
    {
        if ($attempt < $max && $ms > 0 && ! app()->runningUnitTests()) {
            usleep($ms * 1000);
        }
    }

    /** @return array{code:string,message:string} */
    private function errorOf(Response $resp): array
    {
        $j = $resp->json();
        $e = is_array($j) ? ($j['error'] ?? $j) : [];
        $code = (string) ($e['code'] ?? $e['type'] ?? '');
        $msg = (string) ($e['message'] ?? $e['msg'] ?? mb_substr($resp->body(), 0, 200));

        return ['code' => $code, 'message' => $msg];
    }

    private function parse(ModelSpec $spec, Response $resp, int $durationMs, int $attempts): ChatResponse
    {
        $j = $resp->json();
        if (! is_array($j) || ! isset($j['choices'][0])) {
            throw new LlmException('响应里没有 choices：'.mb_substr($resp->body(), 0, 200), $spec->provider, $spec->id, true, $resp->status());
        }
        $choice = $j['choices'][0];
        $msg = (array) ($choice['message'] ?? []);
        $content = $msg['content'] ?? '';
        if (is_array($content)) {
            // 个别厂商可能返回内容块数组
            $content = implode('', array_map(fn ($b) => (string) ($b['text'] ?? ''), $content));
        }
        $usage = (array) ($j['usage'] ?? []);
        $details = (array) ($usage['completion_tokens_details'] ?? []);
        $promptDetails = (array) ($usage['prompt_tokens_details'] ?? []);

        return new ChatResponse(
            provider: $spec->provider,
            model: (string) ($j['model'] ?? $spec->id),
            content: (string) $content,
            reasoning: isset($msg['reasoning_content']) ? (string) $msg['reasoning_content'] : null,
            toolCalls: array_values((array) ($msg['tool_calls'] ?? [])),
            finishReason: (string) ($choice['finish_reason'] ?? ''),
            usage: [
                'prompt_tokens' => (int) ($usage['prompt_tokens'] ?? 0),
                'completion_tokens' => (int) ($usage['completion_tokens'] ?? 0),
                'reasoning_tokens' => (int) ($details['reasoning_tokens'] ?? 0),
                'cached_tokens' => (int) ($promptDetails['cached_tokens'] ?? $usage['prompt_cache_hit_tokens'] ?? 0),
            ],
            durationMs: $durationMs,
            attempts: $attempts,
        );
    }
}
