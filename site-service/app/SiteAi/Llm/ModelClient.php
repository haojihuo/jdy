<?php

namespace App\SiteAi\Llm;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 调模型（OpenAI Chat Completions 兼容口，非流式）。模型链、密钥都在 config/site_ai.php（密钥来自 .env）。
 *
 * 用工具调用约束输出：给一个函数（参数 = JSON Schema），要求模型调它；模型不调、把 JSON 写在正文里也收。
 * DeepSeek 指定 tool_choice 到这个函数；Kimi / 千问 / 智谱带思考时指定会 400（page-service PayloadShaper 的结论），用 auto + 提示词。
 * 一家不行（连不上、5xx、限流、被拒）换下一家；全不行抛 LlmFailure。不记点数（定额扣点由 PointsLedger 在成功后做）。
 */
class ModelClient
{
    /**
     * @param  list<array<string, mixed>>  $messages
     * @param  array<string, mixed>  $parameters  函数参数的 JSON Schema
     * @return array{data: array<string, mixed>, model: string, usage: array{prompt_tokens: int, completion_tokens: int}}
     *
     * @throws LlmFailure
     */
    public function callTool(array $messages, string $toolName, string $toolDescription, array $parameters, int $timeout): array
    {
        $chain = $this->chain();
        if ($chain === []) {
            throw new LlmFailure('NO_MODEL', '没有可用的模型（密钥没配）');
        }
        $last = null;
        foreach ($chain as $model => $spec) {
            try {
                return $this->once($model, $spec, $messages, $toolName, $toolDescription, $parameters, $timeout);
            } catch (LlmFailure $e) {
                $last = $e;
                Log::warning('site-ai: 模型调用没成，换下一个', ['model' => $model, 'code' => $e->reason, 'message' => mb_substr($e->getMessage(), 0, 200)]);
                if ($e->reason === 'BAD_OUTPUT') {
                    // 输出不是 JSON：同一份提示换一家也可能一样，但值得一试
                    continue;
                }
            }
        }

        throw $last ?? new LlmFailure('NO_MODEL', '没有可用的模型');
    }

    /** @return array<string, array{provider: string, base_url: string, key: string, style: string, max_tokens: int, effort: ?string}> */
    public function chain(): array
    {
        $out = [];
        $providers = (array) config('site_ai.providers', []);
        $models = (array) config('site_ai.models', []);
        foreach ((array) config('site_ai.chain', []) as $model) {
            $m = $models[$model] ?? null;
            $p = is_array($m) ? ($providers[$m['provider'] ?? ''] ?? null) : null;
            if (! is_array($p) || trim((string) ($p['key'] ?? '')) === '') {
                continue;
            }
            $out[$model] = [
                'provider' => (string) $m['provider'], 'base_url' => (string) $p['base_url'], 'key' => (string) $p['key'],
                'style' => (string) ($p['style'] ?? 'openai'), 'max_tokens' => (int) ($m['max_tokens'] ?? 8192),
                'effort' => isset($m['effort']) ? (string) $m['effort'] : null,
            ];
        }

        return $out;
    }

    public function available(): bool
    {
        return $this->chain() !== [];
    }

    /**
     * @param  array{provider: string, base_url: string, key: string, style: string, max_tokens: int, effort: ?string}  $spec
     * @param  list<array<string, mixed>>  $messages
     * @param  array<string, mixed>  $parameters
     * @return array{data: array<string, mixed>, model: string, usage: array{prompt_tokens: int, completion_tokens: int}}
     */
    private function once(string $model, array $spec, array $messages, string $toolName, string $toolDescription, array $parameters, int $timeout): array
    {
        $payload = [
            'model' => $model,
            'messages' => $messages,
            'tools' => [['type' => 'function', 'function' => ['name' => $toolName, 'description' => $toolDescription, 'parameters' => $parameters]]],
            'stream' => false,
        ];
        switch ($spec['style']) {
            case 'deepseek':
                $payload['max_tokens'] = $spec['max_tokens'];
                $payload['tool_choice'] = ['type' => 'function', 'function' => ['name' => $toolName]];
                $payload['temperature'] = 0.7;
                break;
            case 'kimi':
                $payload['max_completion_tokens'] = $spec['max_tokens'];
                if ($spec['effort']) {
                    $payload['reasoning_effort'] = $spec['effort'];
                }
                break;
            case 'qwen':
                $payload['max_tokens'] = $spec['max_tokens'];
                $payload['enable_thinking'] = false;
                break;
            case 'zhipu':
                $payload['max_tokens'] = min($spec['max_tokens'], 16384);
                $payload['thinking'] = ['type' => 'disabled'];
                break;
            default:
                $payload['max_tokens'] = $spec['max_tokens'];
        }

        try {
            $r = Http::withToken($spec['key'])
                ->acceptJson()
                ->connectTimeout((int) config('site_ai.http.connect_timeout', 10))
                ->timeout($timeout)
                ->post($spec['base_url'].'/chat/completions', $payload);
        } catch (Throwable $e) {
            throw new LlmFailure('TRANSIENT', '连不上模型服务：'.self::scrub($e->getMessage()));
        }
        if (! $r->successful()) {
            $code = match (true) {
                $r->status() === 429 => 'RATE_LIMIT',
                $r->status() >= 500 => 'TRANSIENT',
                in_array($r->status(), [401, 402, 403, 404], true) => 'REFUSED',
                default => 'BAD_REQUEST',
            };

            throw new LlmFailure($code, '模型服务回 '.$r->status().'：'.self::scrub(mb_substr((string) $r->body(), 0, 300)));
        }
        $json = $r->json();
        $msg = is_array($json) ? ($json['choices'][0]['message'] ?? null) : null;
        if (! is_array($msg)) {
            throw new LlmFailure('BAD_OUTPUT', '模型回答格式不对');
        }
        $raw = null;
        foreach ((array) ($msg['tool_calls'] ?? []) as $call) {
            if (is_array($call) && (($call['function']['name'] ?? '') === $toolName)) {
                $raw = (string) ($call['function']['arguments'] ?? '');
                break;
            }
        }
        if ($raw === null) {
            $raw = (string) ($msg['content'] ?? '');
        }
        $data = self::decode($raw);
        if ($data === null) {
            throw new LlmFailure('BAD_OUTPUT', '模型没有按格式输出 JSON');
        }
        $usage = is_array($json['usage'] ?? null) ? $json['usage'] : [];

        return ['data' => $data, 'model' => $model, 'usage' => [
            'prompt_tokens' => (int) ($usage['prompt_tokens'] ?? 0),
            'completion_tokens' => (int) ($usage['completion_tokens'] ?? 0),
        ]];
    }

    /** 从模型回答里取出 JSON 对象（容忍 ```json 包裹、前后有说明文字） @return array<string, mixed>|null */
    public static function decode(string $raw): ?array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/s', $raw, $m)) {
            $raw = $m[1];
        }
        $data = json_decode($raw, true);
        if (! is_array($data)) {
            $start = strpos($raw, '{');
            $end = strrpos($raw, '}');
            if ($start !== false && $end !== false && $end > $start) {
                $data = json_decode(substr($raw, $start, $end - $start + 1), true);
            }
        }

        return is_array($data) && ($data === [] || ! array_is_list($data)) ? $data : null;
    }

    /** 报错里可能带密钥片段：抹掉再进日志 */
    public static function scrub(string $s): string
    {
        return preg_replace(['/\b(sk-|Bearer\s+)[A-Za-z0-9._\-]{6,}/i', '/\b[A-Fa-f0-9]{32}\.[A-Za-z0-9]{8,}\b/'], ['$1***', '***'], $s) ?? $s;
    }
}
