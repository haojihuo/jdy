<?php

namespace App\Market;

/**
 * jdy2-market: MG —— 市场内部口拒绝一次写入时抛的异常（overlay 新增文件）。带 HTTP 状态、契约错误码和 data，控制器原样回给 installer。
 */
class MarketRejected extends \RuntimeException
{
    /** @param array<string, mixed>|null $data */
    public function __construct(public readonly int $status, public readonly string $errorCode, string $message, public readonly ?array $data = null)
    {
        parent::__construct($message);
    }
}
