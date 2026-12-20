<?php

namespace App\Billing\Payments;

use App\Billing\Launch\LaunchService;
use App\Billing\Support\BillingException;

class ChannelRegistry
{
    /** @var array<string, PaymentChannel> */
    private array $channels = [];

    public function __construct(LaunchService $launch)
    {
        foreach ([new AdminCreditChannel, new BankTransferChannel($launch), new WechatPayChannel($launch), new AlipayChannel($launch), new HuifuChannel($launch)] as $c) {
            $this->channels[$c->code()] = $c;
        }
    }

    public function get(string $code): PaymentChannel
    {
        $c = $this->channels[strtoupper($code)] ?? null;
        if ($c === null) {
            throw BillingException::channelNotEnabled(strtoupper($code));
        }

        return $c;
    }

    /** 已开通的渠道（会抛 CHANNEL_NOT_ENABLED） */
    public function enabled(string $code): PaymentChannel
    {
        $c = $this->get($code);
        if (! $c->enabled()) {
            throw BillingException::channelNotEnabled($c->code());
        }

        return $c;
    }

    /** 在线扫码渠道的代码（补查、轮询、充值校验都从这里读，加渠道不用再改各处的写死列表） @return list<string> */
    public function onlineCodes(): array
    {
        return array_keys(array_filter($this->channels, static fn (PaymentChannel $c) => $c instanceof OnlineChannel));
    }

    /** 客户可以选来充值的渠道代码（后台入账除外） @return list<string> */
    public function rechargeCodes(): array
    {
        return array_values(array_filter(array_keys($this->channels), static fn (string $c) => $c !== 'ADMIN_CREDIT'));
    }

    /** @return array<string, bool> */
    public function status(): array
    {
        return array_map(static fn (PaymentChannel $c) => $c->enabled(), $this->channels);
    }
}
