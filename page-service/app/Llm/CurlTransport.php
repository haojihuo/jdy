<?php

namespace App\Llm;

/**
 * 真的发请求：原生 curl、流式（探查文档 §8.1 第 6 条：空转超时得自己计）。
 *   - 写回调：状态码 200 时把数据交给 StreamAccumulator；不是 200 时把回答的开头收下来（那是一段报错的 JSON）。
 *   - 进度回调（没有数据的时候也会被叫）：等第一块数据、两块之间空转、总时长三个超时都在这里计；
 *     顺带问一句 sink「还要不要等」（用户点了停止就掐掉）。
 * 密钥只进请求头，不进日志、不进异常信息。
 */
final class CurlTransport implements ChatTransport
{
    public function __construct(private readonly ModelRegistry $registry) {}

    public function send(ModelSpec $spec, array $payload, StreamSink $sink): ChatResult
    {
        $http = $this->registry->http();
        $firstTimeout = max(5, (int) ($http['first_chunk_timeout'] ?? 60));
        $idleTimeout = max(5, (int) ($http['idle_timeout'] ?? 60));
        $totalTimeout = max(30, (int) ($http['total_timeout'] ?? 600));

        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($body === false) {
            throw new LlmException('请求拼不出来', LlmException::BAD_REQUEST, $spec->provider, $spec->id);
        }

        $acc = new StreamAccumulator($sink);
        $started = microtime(true);
        $lastData = null;
        $firstChunkMs = null;
        $status = 0;
        $retryAfter = null;
        $errorBody = '';
        $abort = '';
        $lastAsk = 0.0;

        $ch = curl_init($spec->url());
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer '.$spec->key,
                'Content-Type: application/json',
                'Accept: text/event-stream',
            ],
            CURLOPT_CONNECTTIMEOUT => max(1, (int) ($http['connect_timeout'] ?? 10)),
            CURLOPT_TIMEOUT => $totalTimeout + 5,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TCP_KEEPALIVE => 1,
            CURLOPT_NOPROGRESS => false,
            CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$status, &$retryAfter): int {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                    $status = (int) $m[1];
                } elseif (preg_match('/^retry-after:\s*(\d+)/i', $line, $m) === 1) {
                    $retryAfter = (int) $m[1];
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => function ($ch, string $data) use (&$status, &$errorBody, &$lastData, &$firstChunkMs, $acc, $started): int {
                $now = microtime(true);
                $lastData = $now;
                if ($status !== 200) {
                    if (strlen($errorBody) < 8192) {
                        $errorBody .= $data;
                    }

                    return strlen($data);
                }
                $firstChunkMs ??= (int) (($now - $started) * 1000);
                $acc->feed($data);

                return strlen($data);
            },
            CURLOPT_XFERINFOFUNCTION => function () use (&$abort, &$lastData, &$lastAsk, $started, $firstTimeout, $idleTimeout, $totalTimeout, $sink): int {
                $now = microtime(true);
                if ($now - $started > $totalTimeout) {
                    $abort = 'total';

                    return 1;
                }
                if ($lastData === null && $now - $started > $firstTimeout) {
                    $abort = 'first';

                    return 1;
                }
                if ($lastData !== null && $now - $lastData > $idleTimeout) {
                    $abort = 'idle';

                    return 1;
                }
                if ($now - $lastAsk >= 1.0) {
                    $lastAsk = $now;
                    if (! $sink->alive()) {
                        $abort = 'stop';

                        return 1;
                    }
                }

                return 0;
            },
        ]);

        curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        curl_close($ch);
        $acc->end();
        $ms = (int) ((microtime(true) - $started) * 1000);

        if ($abort === 'stop') {
            throw new LlmException('已停止', LlmException::ABORTED, $spec->provider, $spec->id, durationMs: $ms);
        }
        if ($abort !== '') {
            $why = ['total' => "一次请求超过 {$totalTimeout} 秒", 'first' => "{$firstTimeout} 秒没等到第一块数据", 'idle' => "流空转超过 {$idleTimeout} 秒"][$abort];
            throw new LlmException($why, LlmException::TRANSIENT, $spec->provider, $spec->id, $status ?: null, 'timeout_'.$abort, durationMs: $ms);
        }
        if ($errno !== 0) {
            throw new LlmException('连接失败：'.mb_substr($error, 0, 200), LlmException::TRANSIENT, $spec->provider, $spec->id, $status ?: null, 'curl_'.$errno, durationMs: $ms);
        }
        if ($status !== 200) {
            $e = ErrorClassifier::classify($spec->style, $status, $errorBody);
            throw new LlmException("HTTP {$status} {$e['code']}：{$e['message']}", $e['kind'], $spec->provider, $spec->id, $status, $e['code'], $retryAfter, $ms);
        }
        if (! $acc->done()) {
            throw new LlmException('流没收到结束标志就断了', LlmException::TRANSIENT, $spec->provider, $spec->id, $status, 'stream_cut', durationMs: $ms);
        }
        if ($acc->isEmpty()) {
            throw new LlmException('模型回了一段空的', LlmException::TRANSIENT, $spec->provider, $spec->id, $status, 'empty', durationMs: $ms);
        }

        return new ChatResult($acc->message(), $acc->finishReason(), $acc->usage(), $ms, $firstChunkMs, $spec->provider, $spec->id);
    }
}
