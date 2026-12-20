<?php

namespace App\Domain\Forms\MessagePush;

use Illuminate\Support\Facades\Log;
use Psr\Log\LoggerInterface;

/**
 * 消息推送专用日志，写入 storage/logs/form-message-push-YYYY-MM-DD.log，不混入 laravel.log。
 */
final class FormMessagePushLog
{
    /**
     * @param  array<string, mixed>  $context
     */
    public static function info(string $message, array $context = []): void
    {
        self::logger()->info($message, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public static function warning(string $message, array $context = []): void
    {
        self::logger()->warning($message, $context);
    }

    private static function logger(): LoggerInterface
    {
        return Log::channel('form_message_push');
    }
}
