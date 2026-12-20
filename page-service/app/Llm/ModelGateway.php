<?php

namespace App\Llm;

use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * 发一次模型请求，带重试和换型号（探查文档 §5.4）。
 *
 *   账户 / 密钥 / 型号不让用（refused）      不重试，马上换下一个型号
 *   被限流（rate_limit）                      照 Retry-After 等（没有就等 10 秒，最多 30 秒），同一家再试 2 次，还不行换
 *   过载、5xx、连不上、流断了（transient）    丢掉收到一半的，隔 2 秒、6 秒各再试一次，还不行换
 *   请求写错了（bad_request）、内容被拦       不换、不重试，原样抛给上面（换一家也过不了，白花钱）
 *
 * 只往后换、不往回换：一轮任务换到备用以后剩下的请求都用备用（调用方把 index 记在任务上，下次带回来）——
 * 来回换缓存全失效，行为也不一致。下一轮任务再从主力试起；主力 5 分钟里不行了 3 次就歇 10 分钟，这期间新任务直接从备用开始。
 */
final class ModelGateway
{
    private const BREAKER_KEY = 'pg:llm:primary-failures';

    private const REST_KEY = 'pg:llm:primary-rest';

    /** @var Closure(int): void */
    private Closure $sleep;

    public function __construct(
        private readonly ModelRegistry $registry,
        private readonly ChatTransport $transport,
        private readonly PayloadShaper $shaper,
    ) {
        $this->sleep = static function (int $seconds): void {
            sleep($seconds);
        };
    }

    /** 自动测试里换成不真睡的 */
    public function sleepUsing(Closure $sleep): void
    {
        $this->sleep = $sleep;
    }

    public function configured(): bool
    {
        return $this->registry->chain() !== [];
    }

    /** 新的一轮任务从第几个型号开始：手动钉了就从钉的那个开始；主力在歇着就从 1 开始 */
    public function startIndex(): int
    {
        $pinned = $this->registry->pinnedIndex();
        if ($pinned !== null) {
            return $pinned;
        }
        $chain = $this->registry->chain();

        return count($chain) > 1 && Cache::get(self::REST_KEY) ? 1 : 0;
    }

    public function specAt(int $index): ?ModelSpec
    {
        return $this->registry->chain()[$index] ?? null;
    }

    /**
     * @param  list<array<string, mixed>>  $messages
     * @param  list<array<string, mixed>>  $tools
     * @param  (Closure(ModelSpec): bool)|null  $mayFallBackTo  换备用型号之前问一句「这段对话能不能发给它」，回 false 就跳过它。
     *                                                            对话里带着企业的数据时用：只换到企业授权了的服务商。起头的那个型号不问（数据就是在它手上看的）
     * @return array{result: ChatResult, index: int}
     *
     * @throws LlmException
     */
    public function chat(int $index, array $messages, array $tools, StreamSink $sink, CallObserver $observer, ?Closure $mayFallBackTo = null): array
    {
        $chain = $this->registry->chain();
        if ($chain === []) {
            throw new LlmException('没有配置可用的模型', LlmException::DOWN, errorCode: 'not_configured');
        }
        $index = max(0, min($index, count($chain) - 1));
        $start = $index;
        $last = null;
        $usable = static fn (int $i): bool => $i === $start || $mayFallBackTo === null || $mayFallBackTo($chain[$i]);

        for (; $index < count($chain); $index++) {
            $spec = $chain[$index];
            if (! $usable($index)) {
                continue;
            }
            try {
                $result = $this->attempt($spec, $index, $messages, $tools, $sink, $observer);
                if ($index === 0) {
                    Cache::forget(self::BREAKER_KEY);
                }

                return ['result' => $result, 'index' => $index];
            } catch (LlmException $e) {
                if (in_array($e->kind, [LlmException::BAD_REQUEST, LlmException::CONTENT_FILTER, LlmException::ABORTED], true)) {
                    throw $e;
                }
                $last = $e;
                if ($index === 0) {
                    $this->primaryFailed();
                }
                for ($next = $index + 1; $next < count($chain); $next++) {
                    if ($usable($next)) {
                        $observer->switched($spec, $chain[$next], $e);
                        break;
                    }
                }
            }
        }

        throw new LlmException(
            '能用的模型都试过了，都没成：'.($last?->getMessage() ?? ''),
            LlmException::DOWN,
            $last?->provider ?? '',
            $last?->model ?? '',
            $last?->httpStatus,
            $last?->errorCode,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $messages
     * @param  list<array<string, mixed>>  $tools
     */
    private function attempt(ModelSpec $spec, int $index, array $messages, array $tools, StreamSink $sink, CallObserver $observer): ChatResult
    {
        $retry = $this->registry->retry();
        $delays = array_values(array_map('intval', (array) ($retry['delays'] ?? [2, 6])));
        $rateLeft = 2;
        $attempt = 0;
        $payload = $this->shaper->shape($spec, $messages, $tools);

        while (true) {
            $attempt++;
            $row = ['provider' => $spec->provider, 'model' => $spec->id, 'attempt' => $attempt, 'fallback' => $index > 0];
            try {
                $result = $this->transport->send($spec, $payload, $sink);
                $result->provider = $spec->provider;
                $result->model = $spec->id;
                $observer->attempt($row + [
                    'status' => 'ok',
                    'prompt_tokens' => $result->usage['prompt_tokens'],
                    'completion_tokens' => $result->usage['completion_tokens'],
                    'reasoning_tokens' => $result->usage['reasoning_tokens'],
                    'cached_tokens' => $result->usage['cached_tokens'],
                    'first_chunk_ms' => $result->firstChunkMs,
                    'duration_ms' => $result->durationMs,
                    'finish_reason' => $result->finishReason,
                ]);

                return $result;
            } catch (LlmException $e) {
                $observer->attempt($row + [
                    'status' => 'error',
                    'error_kind' => $e->kind,
                    'error_code' => $e->errorCode,
                    'http_status' => $e->httpStatus,
                    'error' => $e->getMessage(),
                    'duration_ms' => $e->durationMs,
                ]);
                // 收到一半的不要了（半截的工具调用参数不能用）
                $sink->discard();

                if ($e->kind === LlmException::RATE_LIMIT) {
                    if ($rateLeft-- <= 0) {
                        throw $e;
                    }
                    $wait = min(max(1, $e->retryAfter ?? (int) ($retry['rate_limit_wait'] ?? 10)), (int) ($retry['rate_limit_max_wait'] ?? 30));
                } elseif ($e->kind === LlmException::TRANSIENT) {
                    if ($delays === []) {
                        throw $e;
                    }
                    $wait = array_shift($delays);
                } else {
                    throw $e;
                }

                $observer->waiting($spec, $wait, $e);
                for ($i = 0; $i < $wait; $i++) {
                    ($this->sleep)(1);
                    if (! $sink->alive()) {
                        throw new LlmException('已停止', LlmException::ABORTED, $spec->provider, $spec->id);
                    }
                }
            }
        }
    }

    private function primaryFailed(): void
    {
        $b = $this->registry->breaker();
        $window = (int) ($b['window'] ?? 300);
        $now = time();
        $times = array_values(array_filter((array) Cache::get(self::BREAKER_KEY, []), fn ($t): bool => is_int($t) && $t > $now - $window));
        $times[] = $now;
        Cache::put(self::BREAKER_KEY, $times, $window);
        if (count($times) >= (int) ($b['failures'] ?? 3)) {
            Cache::put(self::REST_KEY, 1, (int) ($b['rest'] ?? 600));
            Cache::forget(self::BREAKER_KEY);
        }
    }
}
