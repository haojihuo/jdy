<?php

namespace App\Jdy2Weixin;

use RuntimeException;

/**
 * jdy2 overlay 新增文件（契约 product/31）：向导里所有「没成功」都抛它，控制器统一转成 {code, message, action, …}。
 * message / action 是给不懂技术的企业管理员看的；不许出现微信的英文术语（Jdy2WeixinErrorsTest 会查）。
 */
final class BindException extends RuntimeException
{
    /** @param array<string, mixed> $extra 额外字段：ip（要加白名单的地址）、retryable、current（现有菜单）等 */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly string $action,
        public readonly int $status = 422,
        public readonly array $extra = [],
    ) {
        parent::__construct($message);
    }

    /** @return array<string, mixed> */
    public function body(): array
    {
        return ['code' => $this->errorCode, 'message' => $this->getMessage(), 'action' => $this->action] + $this->extra;
    }
}
