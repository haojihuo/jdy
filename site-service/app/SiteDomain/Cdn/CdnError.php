<?php

namespace App\SiteDomain\Cdn;

use RuntimeException;

/** CDN 调用失败。message 已脱敏，不含密钥和请求头；给客户看的话由 Texts 按 code 另给。 */
class CdnError extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly bool $retryable = false,
        public readonly int $httpStatus = 0,
        public readonly int $retryAfter = 0,
        /** 写请求发出去了但不知道成没成（超时 / 5xx）：下次先查再决定 */
        public readonly bool $uncertain = false,
        public readonly int $upstreamCode = 0,
    ) {
        parent::__construct($message);
    }
}
