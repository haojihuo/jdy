<?php

namespace App\Billing\Payments;

use RuntimeException;

/**
 * 支付渠道调用失败。message 是给人看的中文，不带请求内容和密钥。
 * rejected=true：对方明确拒绝（密钥不对、没开通……），再试也没用；false：连不上 / 对方忙，可以再试。
 */
class ChannelException extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message, public readonly bool $rejected = false)
    {
        parent::__construct($message);
    }
}
