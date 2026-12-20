<?php

namespace App\Infrastructure\DeepSeek;

use RuntimeException;

class DeepSeekException extends RuntimeException
{
    /** 当前供应商显示名；报错文案里用，由 DeepSeekClient 构造时按配置设置 */
    private static string $label = 'DeepSeek';

    /** 当前供应商的 API Key 环境变量名 */
    private static string $apiKeyEnv = 'DEEPSEEK_API_KEY';

    public function __construct(
        string $message,
        public readonly ?int $httpStatus = null,
        public readonly ?string $responseBody = null,
        public readonly bool $retryable = false,
    ) {
        parent::__construct($message);
    }

    public static function useProvider(string $label, string $apiKeyEnv): void
    {
        self::$label = $label;
        self::$apiKeyEnv = $apiKeyEnv;
    }

    public static function missingApiKey(): self
    {
        return new self(self::$apiKeyEnv.' 未配置，无法调用 '.self::$label.' API。');
    }

    public static function transport(string $message): self
    {
        return new self(self::$label.' 请求失败：'.$message, null, null, true);
    }

    /** 用户点了停止，这一个没有派出去：不是失败，不重试也不换模型 */
    public static function notDispatched(): self
    {
        return new self('已停止，这一项没有开始。');
    }

    public static function http(int $status, string $body): self
    {
        // 429 / 5xx 是可重试的；4xx（除 429）是请求本身有问题，重试无意义
        $retryable = $status === 429 || $status >= 500;

        return new self(self::$label." 返回 HTTP {$status}", $status, $body, $retryable);
    }

    public static function emptyContent(): self
    {
        return new self(self::$label.' 返回内容为空。', null, null, true);
    }

    public static function notJson(string $raw): self
    {
        $preview = mb_substr($raw, 0, 500);

        return new self(self::$label.' 返回内容不是合法 JSON：'.$preview, null, $raw);
    }

    public static function budgetExceeded(int $used, int $budget): self
    {
        return new self("本次会话累计 token 已达 {$used}，超过预算 {$budget}，已停止调用。");
    }
}
