<?php

namespace App\Billing\Payments;

/**
 * 线下渠道的公共部分：不能主动查单、没有回调、没有渠道对账单，退款由平台财务人工原路退回。
 */
abstract class OfflineChannel implements PaymentChannel
{
    public function query(string $payNo): array
    {
        return ['paid' => false, 'channel_trade_no' => null, 'amount_cents' => null, 'manual' => true];
    }

    public function verifyNotify(array $headers, string $body): ?array
    {
        return null;
    }

    public function close(string $payNo): bool
    {
        return true;
    }

    public function refund(string $payNo, string $refundNo, int $amountCents, string $reason): array
    {
        return ['mode' => 'MANUAL', 'refund_no' => $refundNo, 'amount_cents' => $amountCents];
    }

    public function downloadBill(string $date): array
    {
        return [];
    }
}
