<?php

namespace App\Billing\Payments;

use App\Billing\Launch\LaunchService;
use App\Billing\Support\BillingException;

/**
 * BANK_TRANSFER：对公转账。企业下充值单 → 看到收款账户（平台端「上线准备」填写并核对过的）→ 线下转账 → 上传回单 → 平台审核入账。
 * 收款账户没配（或停用）= 未开通，客户侧不显示：以前没配也能下单，客户会看到一张没有账号的转账单。
 */
class BankTransferChannel extends OfflineChannel
{
    public function __construct(private readonly LaunchService $launch) {}

    public function code(): string
    {
        return 'BANK_TRANSFER';
    }

    public function enabled(): bool
    {
        return $this->launch->active('BANK_TRANSFER') !== null;
    }

    public function create(array $payment): array
    {
        $cfg = $this->launch->active('BANK_TRANSFER')['values'] ?? throw BillingException::channelNotEnabled('BANK_TRANSFER');

        return [
            'mode' => 'BANK_TRANSFER',
            'payee' => [
                'name' => (string) ($cfg['payee_name'] ?? ''),
                'account' => (string) ($cfg['payee_account'] ?? ''),
                'bank' => (string) ($cfg['payee_bank'] ?? ''),
                'branch' => (string) ($cfg['payee_branch'] ?? ''),
            ],
            'payee_configured' => true,
            'amount_cents' => $payment['amount_cents'],
            // 附言：用付款单号（PY 开头）对账；页面、平台审核框都叫「付款单号」
            'remark' => $payment['pay_no'],
            'remark_hint' => (string) (config('billing.channels.BANK_TRANSFER.remark_hint', '') ?: '转账时请在附言里填写付款单号'),
        ];
    }
}
