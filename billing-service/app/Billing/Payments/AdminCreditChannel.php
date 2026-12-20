<?php

namespace App\Billing\Payments;

/**
 * ADMIN_CREDIT：平台后台入账（线下收款、赠送）。只在平台端发起，双人审核通过后入账。
 */
class AdminCreditChannel extends OfflineChannel
{
    public function code(): string
    {
        return 'ADMIN_CREDIT';
    }

    public function enabled(): bool
    {
        return true;
    }

    public function create(array $payment): array
    {
        return ['mode' => 'ADMIN_CREDIT', 'pay_no' => $payment['pay_no']];
    }
}
