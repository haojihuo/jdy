<?php

namespace App\Llm;

use RuntimeException;

/**
 * 一次模型请求没成。kind 决定接下来怎么办（App\Llm\ModelGateway）：
 *   refused         账户 / 密钥 / 型号不让用（401、403、型号不存在、欠费）→ 不重试，马上换下一个型号
 *   rate_limit      被限流 → 等一会儿同一家再试，试完还不行换
 *   transient       过载、5xx、连不上、流空转、流没收到结束标志就断了 → 同一家再试，试完还不行换
 *   bad_request     我们自己的请求写错了（400）→ 不换、不重试
 *   content_filter  内容被拦 → 不换、不重试，告诉用户换个说法
 *   aborted         我们自己掐的（用户点了停止）
 *   down            能用的型号都试过了
 */
class LlmException extends RuntimeException
{
    public const REFUSED = 'refused';

    public const RATE_LIMIT = 'rate_limit';

    public const TRANSIENT = 'transient';

    public const BAD_REQUEST = 'bad_request';

    public const CONTENT_FILTER = 'content_filter';

    public const ABORTED = 'aborted';

    public const DOWN = 'down';

    public function __construct(
        string $message,
        public readonly string $kind,
        public readonly string $provider = '',
        public readonly string $model = '',
        public readonly ?int $httpStatus = null,
        public readonly ?string $errorCode = null,
        /** 被限流时对方让等几秒（没说是 null） */
        public readonly ?int $retryAfter = null,
        public readonly int $durationMs = 0,
    ) {
        parent::__construct($message);
    }
}
