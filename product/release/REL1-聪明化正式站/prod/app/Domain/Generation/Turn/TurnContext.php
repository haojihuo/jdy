<?php

namespace App\Domain\Generation\Turn;

use Throwable;

/**
 * 「当前正在写的回合」。
 *
 * 澄清、目录、字段这些服务层层嵌套，把 TurnStream 一路当参数传下去会碰到十几个签名；
 * 这里用一个进程内的静态槽位代替：Job 进来时 enter()，服务与 GenerationRunner 需要时
 * current() 取；没有回合（老向导、同步调用、测试）时拿到 null，一切照旧。
 *
 * worker 一次只跑一个 Job，sync 队列下是嵌套调用，try/finally 保证退出时还原。
 */
final class TurnContext
{
    private static ?TurnStream $current = null;

    public static function current(): ?TurnStream
    {
        return self::$current;
    }

    /**
     * 在某个回合的上下文里跑一段代码。回调抛错时回合标记失败并把异常继续往上抛。
     *
     * @template T
     *
     * @param  callable(TurnStream): T  $fn
     * @return T
     */
    public static function run(TurnStream $stream, callable $fn): mixed
    {
        $previous = self::$current;
        self::$current = $stream;

        try {
            return $fn($stream);
        } catch (Throwable $e) {
            $stream->fail(self::friendlyReason($e));

            throw $e;
        } finally {
            self::$current = $previous;
        }
    }

    /** 没有回合就什么都不做的几个便捷转发 */
    public static function status(string $key, string $text, string $state = 'running'): void
    {
        self::$current?->status($key, $text, $state);
    }

    public static function statusDone(string $key, ?string $text = null): void
    {
        self::$current?->statusDone($key, $text);
    }

    public static function thinking(string $text, ?string $scope = null): void
    {
        self::$current?->thinking($text, $scope);
    }

    public static function say(string $text, array $extra = []): void
    {
        self::$current?->say($text, $extra);
    }

    public static function agent(?int $expertId, string $name, string $role, ?string $scope = null, string $state = TurnStream::AGENT_WORKING): void
    {
        self::$current?->agent($expertId, $name, $role, $scope, $state);
    }

    private static function friendlyReason(Throwable $e): string
    {
        $message = trim($e->getMessage());

        return $message !== '' ? mb_substr($message, 0, 500) : '生成失败，请重试';
    }
}
